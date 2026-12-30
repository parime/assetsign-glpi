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

use Document;
use Session;

/**
 * Issue #494 : documents signés d'une personne, tous types confondus (feuilles de remise, de
 * restitution, de don..., attestations de détention, chartes informatiques, récapitulatifs de
 * départ), pour le libre-service (« Mes documents signés ») et la fiche Utilisateur côté technicien.
 *
 * Téléchargement : la personne elle-même, ou un utilisateur qui a le droit de lecture du plugin
 * sur l'entité du document. Tout autre cas est traité comme un document inexistant.
 */
final class SignedDocuments
{
   public const KIND_SHEET       = 'sheet';
   public const KIND_ATTESTATION = 'attestation';
   public const KIND_DEPARTURE   = 'departure';

   private const SIGNED_SHEET_STATUSES = [Assetsign::STATUS_SIGNED, Assetsign::STATUS_AWAITING_COSIGNATURE, Assetsign::STATUS_SIGNED_ON_PAPER, Assetsign::STATUS_AWAITING_TECHNICIAN];

   /**
    * Issue #517 : page de lecture d'une charte saisie dans le plugin, dans « Mon matériel et mes
    * documents » (interface simplifiée comprise).
    */
   public static function charterReadUrl(int $chartersId): string {
       global $CFG_GLPI;

       return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/mysignatures.php?charter=' . $chartersId;
   }

   /**
    * Documents signés de $usersId, du plus récent au plus ancien.
    *
    * @param bool $restrictToActiveEntities vrai côté technicien ou responsable : seulement les entités qu'il voit
    * @param bool $withInterventions faux côté responsable (#569) : un compte rendu d'intervention
    *                                raconte un ticket, que le responsable n'a pas le droit de lire
    * @return list<array{kind: string, id: int, label: string, detail: string, date: string, on_paper: bool}>
    */
   public static function forUser(int $usersId, bool $restrictToActiveEntities = false, bool $withInterventions = true): array {
      if ($usersId <= 0) {
         return [];
      }
      $rows = array_merge(
         self::sheets($usersId, $restrictToActiveEntities, $withInterventions),
         self::attestations($usersId, $restrictToActiveEntities),
         self::departures($usersId, $restrictToActiveEntities)
      );
      usort($rows, static fn (array $a, array $b): int => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);

      return $rows;
   }

   /** Natures de document reconnues. */
   public static function isKnownKind(string $kind): bool {
      return in_array($kind, [self::KIND_SHEET, self::KIND_ATTESTATION, self::KIND_DEPARTURE], true);
   }

   /**
    * Document GLPI signé, si $viewerId peut le voir : c'est le sien, ou il a le droit de lecture
    * du plugin sur l'entité du document. Null sinon (document absent, non signé ou interdit).
    */
   public static function documentFor(string $kind, int $id, int $viewerId): ?Document {
      $record = self::signedRecord($kind, $id);
      if ($record === null || $viewerId <= 0) {
         return null;
      }
      $isOwner = $record['users_id'] === $viewerId && $record['internal'];
      $isAllowedTechnician = Session::haveRight(Assetsign::$rightname, READ)
         && Session::haveAccessToEntity($record['entities_id']);
      if (!$isOwner && !$isAllowedTechnician) {
         return null;
      }

      return self::load($record['documents_id']);
   }

   /**
    * Document GLPI signé de $ownerId, sans contrôle de lecture : l'appelant a déjà vérifié que ce
    * document figure dans la liste que le compte connecté peut voir (TeamSpace, #569).
    */
   public static function documentOwnedBy(string $kind, int $id, int $ownerId): ?Document {
      $record = self::signedRecord($kind, $id);

      return $record !== null && $ownerId > 0 && $record['users_id'] === $ownerId && $record['internal']
         ? self::load($record['documents_id'])
         : null;
   }

   private static function load(int $documentsId): ?Document {
      $document = new Document();

      return $documentsId > 0 && $document->getFromDB($documentsId) ? $document : null;
   }

   /** Envoie le document au navigateur, sinon « introuvable » (jamais « interdit » : rien ne fuit). */
   public static function send(string $kind, int $id, int $viewerId): void {
      self::stream(self::isKnownKind($kind) ? self::documentFor($kind, $id, $viewerId) : null);
   }

   /** Envoie le fichier d'un document GLPI, contrôlé dans le dossier des documents. */
   public static function stream(?Document $document): void {
      $root = realpath(GLPI_DOC_DIR);
      $path = $document !== null ? realpath(GLPI_DOC_DIR . '/' . $document->fields['filepath']) : false;
      if ($document === null || $root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
         throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
      // Issue #276 : un scan signé sur papier peut être une image (types contrôlés à l'envoi).
      $mime = in_array((string) $document->fields['mime'], PaperSignature::ALLOWED_SCAN_TYPES, true) ? (string) $document->fields['mime'] : 'application/pdf';
      header('Content-Type: ' . $mime);
      header('Content-Disposition: inline; filename="' . basename((string) $document->fields['filename']) . '"');
      readfile($path);
   }

   /**
    * @return array{users_id: int, entities_id: int, documents_id: int, internal: bool}|null
    */
   private static function signedRecord(string $kind, int $id): ?array {
      global $DB;

      if ($id <= 0) {
         return null;
      }
      $row = match ($kind) {
         self::KIND_SHEET       => $DB->request(['FROM' => Assetsign::getTable(), 'WHERE' => ['id' => $id, 'is_deleted' => 0, 'status' => self::SIGNED_SHEET_STATUSES]])->current(),
         self::KIND_ATTESTATION => $DB->request(['FROM' => Attestation::getTable(), 'WHERE' => ['id' => $id, 'status' => CampaignLogic::ATTESTATION_CONFIRMED]])->current(),
         self::KIND_DEPARTURE   => $DB->request(['FROM' => Departure::getTable(), 'WHERE' => ['id' => $id, 'status' => DepartureLogic::STATUS_SIGNED]])->current(),
         default                => null,
      };
      if (!is_array($row)) {
         return null;
      }
      $documentsId = match ($kind) {
         self::KIND_SHEET       => (int) $row['status'] === Assetsign::STATUS_SIGNED_ON_PAPER ? (int) $row['document_id_paper_scan'] : TechnicianSignature::signedDocumentId($row),
         self::KIND_ATTESTATION => (int) $row['documents_id'],
         default                => (int) $row['document_id_summary'],
      };

      return [
         'users_id'     => (int) $row['users_id'],
         'entities_id'  => (int) $row['entities_id'],
         'documents_id' => $documentsId,
         // Un bénéficiaire externe n'a pas de compte : la feuille ne lui est jamais servie ici.
         'internal'     => $kind !== self::KIND_SHEET
            || (int) ($row['beneficiary_type'] ?? Assetsign::BENEFICIARY_INTERNAL) === Assetsign::BENEFICIARY_INTERNAL,
      ];
   }

   /**
    * Entités visibles du technicien. Seules les feuilles ont une colonne is_recursive.
    *
    * @return array<int|string, mixed>
    */
   private static function entityCriteria(string $table, bool $restrict, bool $hasRecursive = false): array {
      return $restrict ? getEntitiesRestrictCriteria($table, '', '', $hasRecursive) : [];
   }

   /** @return list<array{kind: string, id: int, label: string, detail: string, date: string, on_paper: bool}> */
   private static function sheets(int $usersId, bool $restrict, bool $withInterventions): array {
      global $DB;

      $table = Assetsign::getTable();
      $types = Assetsign::getTypes();
      $rows = [];
      foreach ($DB->request([
         'FROM'  => $table,
         'WHERE' => [
            'users_id'         => $usersId,
            'beneficiary_type' => Assetsign::BENEFICIARY_INTERNAL,
            'is_deleted'       => 0,
            'status'           => self::SIGNED_SHEET_STATUSES,
            ['OR' => ['document_id_signed' => ['>', 0], 'document_id_paper_scan' => ['>', 0]]],
         ] + self::entityCriteria($table, $restrict, true),
      ]) as $row) {
         if (!$withInterventions && (int) $row['type'] === Assetsign::TYPE_INTERVENTION) {
            continue;
         }
         $onPaper = (int) $row['status'] === Assetsign::STATUS_SIGNED_ON_PAPER;
         if (($onPaper ? (int) $row['document_id_paper_scan'] : TechnicianSignature::signedDocumentId($row)) <= 0) {
            continue;
         }
         $rows[] = [
            'kind'     => self::KIND_SHEET,
            'id'       => (int) $row['id'],
            'label'    => (string) ($types[(int) $row['type']] ?? ''),
            'detail'   => (string) $row['itemtype'] !== '' ? Assetsign::resolveItemDisplayName((string) $row['itemtype'], (int) $row['items_id']) : '',
            'date'     => (string) $row['date_signed'],
            // Issue #276 : signée à la main, le document est le scan joint par le technicien.
            'on_paper' => $onPaper,
         ];
      }

      return $rows;
   }

   /** @return list<array{kind: string, id: int, label: string, detail: string, date: string, on_paper: bool}> */
   private static function attestations(int $usersId, bool $restrict): array {
      global $DB;

      $table = Attestation::getTable();
      $rows = [];
      foreach ($DB->request([
         'FROM'  => $table,
         'WHERE' => [
            'users_id'     => $usersId,
            'status'       => CampaignLogic::ATTESTATION_CONFIRMED,
            'documents_id' => ['>', 0],
         ] + self::entityCriteria($table, $restrict),
      ]) as $row) {
         $campaign = new Campaign();
         $hasCampaign = $campaign->getFromDB((int) $row['plugin_assetsign_campaigns_id']);
         $isCharter = $hasCampaign && $campaign->isCharter();
         $rows[] = [
            'kind'     => self::KIND_ATTESTATION,
            'id'       => (int) $row['id'],
            // Issue #517 : nom de la charte signée quand elle a une fiche.
            'label'    => $isCharter
               ? (string) ($campaign->getCharter()?->fields['name'] ?? __('Charte informatique', 'assetsign'))
               : _n('Attestation de détention', 'Attestations de détention', 1, 'assetsign'),
            'detail'   => $hasCampaign ? (string) $campaign->fields['name'] : '',
            'date'     => (string) $row['date_answered'],
            'on_paper' => false,
         ];
      }

      return $rows;
   }

   /** @return list<array{kind: string, id: int, label: string, detail: string, date: string, on_paper: bool}> */
   private static function departures(int $usersId, bool $restrict): array {
      global $DB;

      $table = Departure::getTable();
      $rows = [];
      foreach ($DB->request([
         'FROM'  => $table,
         'WHERE' => [
            'users_id'            => $usersId,
            'status'              => DepartureLogic::STATUS_SIGNED,
            'document_id_summary' => ['>', 0],
         ] + self::entityCriteria($table, $restrict),
      ]) as $row) {
         $rows[] = [
            'kind'     => self::KIND_DEPARTURE,
            'id'       => (int) $row['id'],
            'label'    => __('Récapitulatif de départ', 'assetsign'),
            'detail'   => '',
            'date'     => (string) $row['date_signed'],
            'on_paper' => false,
         ];
      }

      return $rows;
   }
}
