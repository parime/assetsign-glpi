<?php

/**
 * -------------------------------------------------------------------------
 * AssetSign for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/assetsign-glpi
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetsign;

use CronTask;
use Document;
use Migration;

/**
 * Issue #510 : duree de conservation des fiches terminees.
 *
 * Passe le delai regle par entite (Config::sheet_retention_years), une fiche terminee perd
 * l'identite de son beneficiaire, les traces de sa signature et ses commentaires libres ; le
 * materiel, les dates, le type de fiche, son statut et l'etat des lieux restent. Les PDF signes
 * restent par defaut (ils font preuve) ; leur suppression est un choix explicite de
 * l'administrateur (Config::sheet_retention_delete_pdf).
 *
 * Jamais une fiche en cours, ni la derniere fiche d'un materiel encore attribue. La date de
 * reference d'une fiche est celle de la fin de la detention :
 * - fiche annulee ou expiree : sa date d'expiration ou de derniere modification ;
 * - attribution : la fiche terminee suivante du meme materiel, sinon la derniere modification du
 *   materiel (date posterieure ou egale a la restitution reelle : le delai ne court jamais trop tot),
 *   sinon, materiel supprime de la base, la derniere modification de la fiche ;
 * - restitution, don, vente, destruction : la date de signature de la fiche.
 */
class Retention
{
   public const TABLE = 'glpi_plugin_assetsign_retentions';

   public const MODE_DISABLED   = 0;
   public const MODE_SIMULATION = 1;
   public const MODE_ACTIVE     = 2;

   public const MIN_YEARS = 1;
   public const MAX_YEARS = 100;

    /** Fiches anonymisees au plus par passage de la tache (la suite au passage suivant). */
   public const MAX_PER_RUN = 500;

    /** Fiches terminees : rien ne peut plus y etre signe. */
   public const TERMINAL_STATUSES = [
       Assetsign::STATUS_SIGNED,
       Assetsign::STATUS_SIGNED_ON_PAPER,
       Assetsign::STATUS_COMPLETED_NO_SIGNATURE,
       Assetsign::STATUS_CANCELLED,
       Assetsign::STATUS_EXPIRED,
   ];

    /** Fiches terminees qui ont produit leur effet (le materiel a change de mains). */
   private const EFFECTIVE_STATUSES = [
       Assetsign::STATUS_SIGNED,
       Assetsign::STATUS_SIGNED_ON_PAPER,
       Assetsign::STATUS_COMPLETED_NO_SIGNATURE,
   ];

    /** Colonnes de la fiche qui designent un document GLPI (PDF, scan papier). */
   public const DOCUMENT_COLUMNS = [
       'document_id_unsigned',
       'document_id_signed',
       'document_id_cosigned',
       'document_id_techsigned',
       'document_id_paper_scan',
       'document_id_transfer',
   ];

    /** Valeurs ecrites dans la fiche anonymisee (identite, traces, commentaires libres). */
   private const SHEET_ERASED = [
       'users_id'                     => 0,
       'users_id_previous'            => 0,
       'parties_recorded'             => 0,
       'delegated_users_id'           => 0,
       'delegation_reason'            => null,
       'delegated_by_users_id'        => 0,
       'external_beneficiary_name'    => null,
       'external_beneficiary_contact' => null,
       'cosigner_users_id'            => 0,
       'cosigner_pending_signature'   => null,
       'transfer_signature'           => null,
       'technician_pending_images'    => null,
       'observations'                 => null,
       'beneficiary_comment'          => null,
       'service_source'               => '',
       'service_id'                   => 0,
       'service_label'                => '',
   ];

    /** Traces de signature effacees (l'empreinte du PDF, la date et la methode restent). */
   private const SIGNATURE_ERASED = [
       'signer_name'  => null,
       'signer_email' => null,
       'ip_address'   => null,
       'user_agent'   => null,
       'witness_name' => null,
   ];

    /** @return array<int, string> */
   public static function getModeLabels(): array {
       return [
           self::MODE_DISABLED   => __('Désactivée : rien n\'est anonymisé', 'assetsign'),
           self::MODE_SIMULATION => __('Simulation : la tâche compte les fiches concernées sans rien modifier', 'assetsign'),
           self::MODE_ACTIVE     => __('Active : la tâche anonymise les fiches concernées', 'assetsign'),
       ];
   }

   public static function normalizeMode(int $mode): int {
       return in_array($mode, [self::MODE_DISABLED, self::MODE_SIMULATION, self::MODE_ACTIVE], true) ? $mode : self::MODE_DISABLED;
   }

   public static function clampYears(int $years): int {
       return max(self::MIN_YEARS, min(self::MAX_YEARS, $years));
   }

    /** Limite (timestamp) avant laquelle une fiche depasse un delai de $years annees. */
   public static function threshold(int $years, ?int $now = null): int {
       return (int) strtotime('-' . self::clampYears($years) . ' years', $now ?? time());
   }

    /**
     * Fiches terminees, pas encore anonymisees, des entites donnees, avec leur date de reference
     * (timestamp). Une fiche protegee (en cours, derniere fiche d'un materiel encore attribue) ou
     * terminee depuis moins d'un an n'y figure pas.
     *
     * @param list<int> $entityIds
     * @return array<int, array{entities_id: int, reference: int}> par identifiant de fiche
     */
   public static function findCandidates(array $entityIds, ?int $now = null): array {
       global $DB;

      if ($entityIds === []) {
          return [];
      }
       $now ??= time();
       // Aucune date de reference n'est anterieure a la creation de la fiche : une fiche creee
       // depuis moins que le delai minimal ne peut pas etre concernee.
       $prefilter = date('Y-m-d H:i:s', self::threshold(self::MIN_YEARS, $now));

       $sheets = [];
       $itemIds = [];
      foreach ($DB->request([
           'SELECT' => ['id', 'entities_id', 'itemtype', 'items_id'],
           'FROM'   => Assetsign::getTable(),
           'WHERE'  => [
               'entities_id'   => array_values(array_unique($entityIds)),
               'status'        => self::TERMINAL_STATUSES,
               'date_creation' => ['<', $prefilter],
               'NOT'           => ['id' => new \Glpi\DBAL\QuerySubQuery([
                   'SELECT' => 'plugin_assetsign_assetsigns_id',
                   'FROM'   => self::TABLE,
               ])],
           ],
       ]) as $row) {
          $sheets[(int) $row['id']] = (int) $row['entities_id'];
          $itemIds[(string) $row['itemtype']][(int) $row['items_id']] = true;
      }
      if ($sheets === []) {
          return [];
      }

       $candidates = [];
      foreach ($itemIds as $itemtype => $ids) {
         foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $items = self::loadItems($itemtype, $chunk);
            $history = self::loadHistory($itemtype, $chunk);
            foreach ($history as $itemsId => $rows) {
               foreach (self::referenceDates($rows, $items[$itemsId] ?? null) as $sheetId => $reference) {
                  if (isset($sheets[$sheetId])) {
                     $candidates[$sheetId] = ['entities_id' => $sheets[$sheetId], 'reference' => $reference];
                  }
               }
            }
         }
      }
       ksort($candidates);
       return $candidates;
   }

    /**
     * Dates de reference des fiches terminees d'un materiel (fonction pure, testee seule).
     *
     * @param list<array<string, mixed>> $rows toutes les fiches du materiel, dans l'ordre de creation
     * @param array{users_id: int, date_mod: ?string}|null $item etat actuel du materiel, null s'il n'existe plus
     * @return array<int, int> timestamp par identifiant de fiche (fiches protegees absentes)
     */
   public static function referenceDates(array $rows, ?array $item): array {
       $lastId = 0;
       $lastEffectiveId = 0;
      foreach ($rows as $row) {
          $lastId = (int) $row['id'];
         if (in_array((int) $row['status'], self::EFFECTIVE_STATUSES, true)) {
             $lastEffectiveId = (int) $row['id'];
         }
      }
       $stillAssigned = $item !== null && (int) $item['users_id'] > 0;

       $dates = [];
       $count = count($rows);
      for ($i = 0; $i < $count; $i++) {
          $row = $rows[$i];
          $id = (int) $row['id'];
          $status = (int) $row['status'];
         if (!in_array($status, self::TERMINAL_STATUSES, true)) {
             continue;
         }
         if ($stillAssigned && ($id === $lastId || $id === $lastEffectiveId)) {
             continue;
         }

         if (!in_array($status, self::EFFECTIVE_STATUSES, true)) {
             $reference = self::firstDate($row, ['date_expired', 'date_mod', 'date_creation']);
         } else if ((int) $row['type'] === Assetsign::TYPE_HANDOVER) {
             $reference = null;
            for ($j = $i + 1; $j < $count; $j++) {
               if (in_array((int) $rows[$j]['status'], self::EFFECTIVE_STATUSES, true)) {
                   $reference = self::firstDate($rows[$j], ['date_signed', 'date_mod', 'date_creation']);
                   break;
               }
            }
            if ($reference === null && $item !== null) {
                $reference = self::firstDate($item, ['date_mod']);
            }
             $reference ??= self::firstDate($row, ['date_mod', 'date_creation']);
         } else {
             $reference = self::firstDate($row, ['date_signed', 'date_mod', 'date_creation']);
         }

         if ($reference !== null) {
             $dates[$id] = $reference;
         }
      }
       return $dates;
   }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $columns
     */
   private static function firstDate(array $row, array $columns): ?int {
      foreach ($columns as $column) {
          $value = (string) ($row[$column] ?? '');
         if ($value !== '' && ($timestamp = strtotime($value)) !== false) {
             return $timestamp;
         }
      }
       return null;
   }

    /**
     * @param list<int> $ids
     * @return array<int, array{users_id: int, date_mod: ?string}>
     */
   private static function loadItems(string $itemtype, array $ids): array {
       global $DB;

       $item = getItemForItemtype($itemtype);
      if (!$item instanceof \CommonDBTM) {
          return [];
      }
       $table = $item::getTable();
      if (!$DB->tableExists($table)) {
          return [];
      }
       $hasUser = $DB->fieldExists($table, 'users_id');
       $hasDateMod = $DB->fieldExists($table, 'date_mod');
       $select = array_merge(['id'], $hasUser ? ['users_id'] : [], $hasDateMod ? ['date_mod'] : []);

       $items = [];
      foreach ($DB->request(['SELECT' => $select, 'FROM' => $table, 'WHERE' => ['id' => $ids]]) as $row) {
          $items[(int) $row['id']] = [
              'users_id' => (int) ($row['users_id'] ?? 0),
              'date_mod' => $row['date_mod'] ?? null,
          ];
      }
       return $items;
   }

    /**
     * Toutes les fiches des materiels donnes (toutes entites : un materiel peut avoir change
     * d'entite), dans l'ordre de creation.
     *
     * @param list<int> $ids
     * @return array<int, list<array<string, mixed>>>
     */
   private static function loadHistory(string $itemtype, array $ids): array {
       global $DB;

       $history = [];
      foreach ($DB->request([
           'SELECT' => ['id', 'items_id', 'type', 'status', 'date_creation', 'date_signed', 'date_mod', 'date_expired'],
           'FROM'   => Assetsign::getTable(),
           'WHERE'  => ['itemtype' => $itemtype, 'items_id' => $ids],
           'ORDER'  => ['date_creation ASC', 'id ASC'],
       ]) as $row) {
          $history[(int) $row['items_id']][] = $row;
      }
       return $history;
   }

    /**
     * Entites auxquelles s'appliquent les reglages de $entities_id : elle-meme et ses
     * sous-entites qui n'ont pas leurs propres reglages (ni un parent intermediaire qui en a).
     *
     * @return list<int>
     */
   public static function entitiesGovernedBy(int $entities_id): array {
       global $DB;

       $ownRows = [];
      foreach ($DB->request(['SELECT' => ['entities_id'], 'FROM' => Config::getTable()]) as $row) {
          $ownRows[(int) $row['entities_id']] = true;
      }

       $governed = [];
      foreach (getSonsOf('glpi_entities', $entities_id) as $sonId) {
          $sonId = (int) $sonId;
         if ($sonId === $entities_id) {
             $governed[] = $sonId;
             continue;
         }
          $chain = array_map('intval', getAncestorsOf('glpi_entities', $sonId));
          $chain[] = $sonId;
          $below = array_slice($chain, (int) array_search($entities_id, $chain, true) + 1);
         if (array_filter($below, static fn (int $id): bool => isset($ownRows[$id])) === []) {
             $governed[] = $sonId;
         }
      }
       sort($governed);
       return $governed;
   }

    /**
     * Apercu affiche dans la page du plugin : nombre de fiches concernees pour chaque delai de 1 a
     * MAX_YEARS annees (le formulaire suit la valeur saisie, avant enregistrement).
     *
     * @return array{counts: array<int, int>, documents: array<int, int>, anonymized: int, entities: int}
     */
   public static function preview(int $entities_id, ?int $now = null): array {
       global $DB;

       $now ??= time();
       $entityIds = self::entitiesGovernedBy($entities_id);
       $candidates = self::findCandidates($entityIds, $now);

       $documentsBySheet = self::documentsOf(array_keys($candidates));
       $thresholds = [];
      for ($years = self::MIN_YEARS; $years <= self::MAX_YEARS; $years++) {
          $thresholds[$years] = self::threshold($years, $now);
      }
       $counts = array_fill_keys(array_keys($thresholds), 0);
       $documents = array_fill_keys(array_keys($thresholds), 0);
      foreach ($candidates as $sheetId => $candidate) {
         foreach ($thresholds as $years => $limit) {
            if ($candidate['reference'] >= $limit) {
                break;
            }
             $counts[$years]++;
             $documents[$years] += count($documentsBySheet[$sheetId] ?? []);
         }
      }

       $anonymized = $entityIds === [] ? 0 : count($DB->request([
           'SELECT' => ['id'],
           'FROM'   => self::TABLE,
           'WHERE'  => ['entities_id' => $entityIds],
       ]));

       return ['counts' => $counts, 'documents' => $documents, 'anonymized' => $anonymized, 'entities' => count($entityIds)];
   }

    /**
     * Documents des fiches donnees (PDF, scan papier), par fiche.
     *
     * @param list<int> $sheetIds
     * @return array<int, list<int>>
     */
   private static function documentsOf(array $sheetIds): array {
       global $DB;

       $documents = [];
      foreach (array_chunk($sheetIds, 500) as $chunk) {
         foreach ($DB->request(['SELECT' => array_merge(['id'], self::DOCUMENT_COLUMNS), 'FROM' => Assetsign::getTable(), 'WHERE' => ['id' => $chunk]]) as $row) {
            $ids = array_filter(array_map(static fn (string $column): int => (int) ($row[$column] ?? 0), self::DOCUMENT_COLUMNS));
            $documents[(int) $row['id']] = array_values(array_unique($ids));
         }
      }
       return $documents;
   }

    /**
     * Anonymise une fiche (et, si demande, supprime ses documents). Ecrit directement en base :
     * l'historique natif garderait sinon les anciennes valeurs.
     *
     * @return int nombre de documents supprimes
     */
   public static function anonymizeSheet(int $sheetId, int $entities_id, int $years, bool $deleteDocuments): int {
       global $DB;

       $erase = self::SHEET_ERASED;
       $deleted = 0;
      if ($deleteDocuments) {
         foreach (self::documentsOf([$sheetId])[$sheetId] ?? [] as $documentsId) {
            if (self::isDocumentSharedWithLiveSheet($documentsId, $sheetId)) {
                continue;
            }
             $document = new Document();
            if ($document->getFromDB($documentsId) && $document->delete(['id' => $documentsId], true)) {
                $deleted++;
            }
            foreach (self::DOCUMENT_COLUMNS as $column) {
               $DB->update(Assetsign::getTable(), [$column => 0], ['id' => $sheetId, $column => $documentsId]);
            }
         }
      }

       $DB->update(Assetsign::getTable(), $erase, ['id' => $sheetId]);
       $DB->update(Signature::getTable(), self::SIGNATURE_ERASED, ['plugin_assetsign_assetsigns_id' => $sheetId]);
       $DB->delete(Token::getTable(), ['plugin_assetsign_assetsigns_id' => $sheetId]);
       ReturnShipment::anonymizeForSheet($sheetId);
       DisposalRequest::anonymizeForSheet($sheetId);
       ExternalSignature::anonymizeForSheet($sheetId);
       $DB->update(DamageMarker::getTable(), ['description' => null], ['plugin_assetsign_assetsigns_id' => $sheetId]);
       // Historique propre de la fiche : ses messages citent le beneficiaire ou son delegue.
       $DB->delete('glpi_logs', ['itemtype' => Assetsign::class, 'items_id' => $sheetId]);

       $DB->insert(self::TABLE, [
           'plugin_assetsign_assetsigns_id' => $sheetId,
           'entities_id'                    => $entities_id,
           'retention_years'                => $years,
           'documents_deleted'              => $deleted,
           'date_creation'                  => date('Y-m-d H:i:s'),
       ]);
       \Log::history($sheetId, Assetsign::class, ['0', '', sprintf(
           _n(
               'Fiche anonymisée : durée de conservation de %d an dépassée',
               'Fiche anonymisée : durée de conservation de %d ans dépassée',
               $years,
               'assetsign'
           ),
           $years
       )], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);

       return $deleted;
   }

    /** Un document encore designe par une autre fiche non anonymisee (passation, kit) reste. */
   private static function isDocumentSharedWithLiveSheet(int $documentsId, int $sheetId): bool {
       global $DB;

       $or = [];
      foreach (self::DOCUMENT_COLUMNS as $column) {
          $or[] = [$column => $documentsId];
      }
       return count($DB->request([
           'SELECT' => ['id'],
           'FROM'   => Assetsign::getTable(),
           'WHERE'  => [
               'id'  => ['<>', $sheetId],
               'OR'  => $or,
               'NOT' => ['id' => new \Glpi\DBAL\QuerySubQuery([
                   'SELECT' => 'plugin_assetsign_assetsigns_id',
                   'FROM'   => self::TABLE,
               ])],
           ],
           'LIMIT'  => 1,
       ])) > 0;
   }

    /** Date d'anonymisation d'une fiche, null si elle ne l'est pas. */
   public static function getAnonymizationDate(int $sheetId): ?string {
       global $DB;

       $row = $DB->request([
           'SELECT' => ['date_creation'],
           'FROM'   => self::TABLE,
           'WHERE'  => ['plugin_assetsign_assetsigns_id' => $sheetId],
           'LIMIT'  => 1,
       ])->current();
       return $row === null ? null : (string) $row['date_creation'];
   }

    /**
     * Passage de la tache : pour chaque entite, simulation (comptage seul) ou anonymisation.
     *
     * @return array{anonymized: int, simulated: int, documents: int}
     */
   public static function run(?int $now = null): array {
       global $DB;

       $now ??= time();
       $configs = [];
       $byEntity = [];
      foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_entities']) as $entity) {
          $entityId = (int) $entity['id'];
          $config = Config::getForEntity($entityId);
          $mode = self::normalizeMode((int) ($config->fields['sheet_retention_mode'] ?? self::MODE_DISABLED));
         if ($mode === self::MODE_DISABLED) {
             continue;
         }
          $configs[$entityId] = [
              'mode'   => $mode,
              'years'  => self::clampYears((int) ($config->fields['sheet_retention_years'] ?? 5)),
              'delete' => (int) ($config->fields['sheet_retention_delete_pdf'] ?? 0) === 1,
          ];
      }

       $result = ['anonymized' => 0, 'simulated' => 0, 'documents' => 0];
      foreach (self::findCandidates(array_keys($configs), $now) as $sheetId => $candidate) {
          $settings = $configs[$candidate['entities_id']];
         if ($candidate['reference'] >= self::threshold($settings['years'], $now)) {
             continue;
         }
          $byEntity[$candidate['entities_id']] ??= ['anonymized' => 0, 'simulated' => 0, 'documents' => 0];
         if ($settings['mode'] === self::MODE_SIMULATION) {
             $result['simulated']++;
             $byEntity[$candidate['entities_id']]['simulated']++;
             continue;
         }
         if ($result['anonymized'] >= self::MAX_PER_RUN) {
             continue;
         }
          $deleted = self::anonymizeSheet($sheetId, $candidate['entities_id'], $settings['years'], $settings['delete']);
          $result['anonymized']++;
          $result['documents'] += $deleted;
          $byEntity[$candidate['entities_id']]['anonymized']++;
          $byEntity[$candidate['entities_id']]['documents'] += $deleted;
      }

       // Journal de GLPI (Administration > Journaux), une ligne par entite concernee.
      foreach ($byEntity as $entityId => $counts) {
          \Glpi\Event::log($entityId, 'entity', 4, 'setup', self::summary($counts));
      }
       return $result;
   }

    /** @param array{anonymized: int, simulated: int, documents: int} $counts */
   public static function summary(array $counts): string {
       $parts = [];
      if ($counts['anonymized'] > 0) {
          $parts[] = sprintf(_n('%d fiche anonymisée', '%d fiches anonymisées', $counts['anonymized'], 'assetsign'), $counts['anonymized']);
          $parts[] = sprintf(_n('%d PDF supprimé', '%d PDF supprimés', $counts['documents'], 'assetsign'), $counts['documents']);
      }
      if ($counts['simulated'] > 0) {
          $parts[] = sprintf(_n('simulation : %d fiche serait anonymisée', 'simulation : %d fiches seraient anonymisées', $counts['simulated'], 'assetsign'), $counts['simulated']);
      }
       return __('Durée de conservation des fiches', 'assetsign') . ' : ' . implode(', ', $parts);
   }

    /** @return array{description: string}|array{} */
   public static function cronInfo(string $name): array {
       return $name === 'assetsignRetention'
           ? ['description' => __('Anonymise les fiches terminées au-delà de la durée de conservation (si activée)', 'assetsign')]
           : [];
   }

   public static function cronAssetsignRetention(CronTask $task): int {
       $result = self::run();
       $task->addVolume($result['anonymized'] + $result['simulated']);
      if ($result['anonymized'] > 0 || $result['simulated'] > 0) {
          $task->log(self::summary($result));
      }
       return $result['anonymized'] + $result['simulated'] > 0 ? 1 : 0;
   }

   public static function install(Migration $migration): void {
       global $DB;

      if (!$DB->tableExists(self::TABLE)) {
          $migration->displayMessage('Création de la table ' . self::TABLE);
          $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `retention_years` int unsigned NOT NULL DEFAULT 0,
                `documents_deleted` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`),
                KEY `entities_id` (`entities_id`),
                CONSTRAINT `fk_retention_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
