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

use CommonDBTM;
use CommonGLPI;
use CronTask;
use Document;
use GlpiPlugin\Assetsign\Pdf\PdfLanguage;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Migration;
use Session;
use User;
use ZipArchive;

/**
 * Issue #555 : export en lot des documents signes (fiches, attestations de detention, chartes,
 * recapitulatifs de depart, effacements) en une archive ZIP accompagnee d'un index CSV des preuves.
 *
 * Les fichiers signes sont copies tels quels (jamais regeneres) ; l'empreinte de l'index est
 * calculee sur le fichier relu DANS l'archive. Chaque enregistrement est verifie par can($id, READ)
 * au moment de la demande, et de nouveau au telechargement d'une archive preparee : la tache en
 * arriere-plan, qui tourne sans session, ne traite que la liste figee a la demande.
 *
 * Petits volumes : archive construite dans le dossier temporaire de GLPI, envoyee puis supprimee.
 * Gros volumes : archive preparee par la tache « assetsignProofExport » dans le dossier des
 * plugins (hors racine web), telechargeable par son demandeur seulement, supprimee apres le delai
 * regle (getRetentionDays()).
 */
class ProofExport extends CommonGLPI
{
   public const TABLE = 'glpi_plugin_assetsign_proofexports';

   public const KIND_SHEET       = 'sheet';
   public const KIND_ATTESTATION = 'attestation';
   public const KIND_CHARTER     = 'charter';
   public const KIND_DEPARTURE   = 'departure';
   public const KIND_WIPE        = 'wipe';

   public const STATUS_PENDING = 0;
   public const STATUS_READY   = 1;
   public const STATUS_FAILED  = 2;
   public const STATUS_RUNNING = 3;

    /** Au-dela de l'une de ces deux valeurs, l'archive est preparee en arriere-plan. */
   public const IMMEDIATE_MAX_FILES = 50;
   public const IMMEDIATE_MAX_BYTES = 52428800;

    /** Limites d'un export : au-dela, il faut resserrer les filtres. */
   public const MAX_FILES = 2000;
   public const MAX_BYTES = 1073741824;

    /** Archives en attente ou pretes au plus par personne. */
   public const MAX_ARCHIVES_PER_USER = 3;

   public const DAYS_KEY     = 'proof_export_days';
   public const DEFAULT_DAYS = 7;
   public const MAX_DAYS     = 90;

   public const INDEX_NAME = 'index-des-preuves.csv';

    /** Debut du nom des archives temporaires (envoi immediat), dans GLPI_TMP_DIR. */
   public const TEMPORARY_PREFIX = 'assetsign_export_';

   public static function getTypeName($nb = 0): string {
       return __('Export des documents signés', 'assetsign');
   }

   public static function getMenuName(): string {
       return self::getTypeName();
   }

   public static function getIcon(): string {
       return 'ti ti-file-zip';
   }

    /**
     * @return array{title: string, page: string, icon: string}|false
     */
   public static function getMenuContent() {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)) {
          return false;
      }
       return [
           'title' => self::getMenuName(),
           'page'  => '/plugins/assetsign/front/proofexport.php',
           'icon'  => self::getIcon(),
       ];
   }

    /** @return array<string, string> */
   public static function getKindLabels(): array {
       return [
           self::KIND_SHEET       => __('Fiches signées (remises, restitutions, dons, ventes, destructions...)', 'assetsign'),
           self::KIND_ATTESTATION => __('Attestations de détention', 'assetsign'),
           self::KIND_CHARTER     => __('Chartes informatiques', 'assetsign'),
           self::KIND_DEPARTURE   => __('Récapitulatifs de départ', 'assetsign'),
           self::KIND_WIPE        => __('Attestations d\'effacement', 'assetsign'),
       ];
   }

    // ------------------------------------------------------------------ Selection

    /**
     * Filtres du formulaire, ramenes a des valeurs sures.
     *
     * @param array<string, mixed> $input
     * @return array{date_from: string, date_to: string, kinds: list<string>, sheet_type: int, mode: string,
     *               entities_id: int, sons: bool, users_id: int, itemtype: string, item: string}
     */
   public static function normalizeFilters(array $input): array {
       $date = static function (mixed $value): string {
           $value = is_string($value) ? $value : '';
           $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
           return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : '';
       };
       $kinds = array_values(array_intersect(array_keys(self::getKindLabels()), array_map('strval', (array) ($input['kinds'] ?? []))));
       $mode = (string) ($input['mode'] ?? 'all');
       $itemtype = (string) ($input['itemtype'] ?? '');

       return [
           'date_from'   => $date($input['date_from'] ?? ''),
           'date_to'     => $date($input['date_to'] ?? ''),
           'kinds'       => $kinds,
           'sheet_type'  => isset($input['sheet_type']) && $input['sheet_type'] !== '' ? (int) $input['sheet_type'] : -1,
           'mode'        => in_array($mode, ['signed', 'paper'], true) ? $mode : 'all',
           'entities_id' => isset($input['entities_id']) && $input['entities_id'] !== '' ? (int) $input['entities_id'] : -1,
           'sons'        => !empty($input['sons']),
           'users_id'    => max(0, (int) ($input['users_id'] ?? 0)),
           'itemtype'    => in_array($itemtype, Config::getAllManageableItemtypes(), true) ? $itemtype : '',
           'item'        => mb_substr(trim((string) ($input['item'] ?? '')), 0, 100),
       ];
   }

    /**
     * Enregistrements correspondant aux filtres que l'utilisateur connecte peut lire, verifies un
     * par un.
     *
     * @param array<string, mixed> $filters voir normalizeFilters()
     * @return list<array{k: string, i: int}>
     * @throws \RuntimeException au-dela de MAX_FILES enregistrements
     */
   public static function select(array $filters): array {
       global $DB;

       $entities = array_map('intval', array_values((array) ($_SESSION['glpiactiveentities'] ?? [])));
      if ($filters['entities_id'] >= 0) {
          $chosen = $filters['sons']
              ? array_map('intval', array_values(getSonsOf('glpi_entities', $filters['entities_id'])))
              : [$filters['entities_id']];
          $entities = array_values(array_intersect($entities, $chosen));
      }
      if ($entities === []) {
          return [];
      }

       $found = [];
      foreach ($filters['kinds'] as $kind) {
          $query = self::kindQuery($kind, $filters, $entities);
         if ($query === null) {
             continue;
         }
          $query['SELECT'] = ['id'];
          $query['ORDER'] = 'id';
          $query['LIMIT'] = self::MAX_FILES + 1;
         foreach ($DB->request($query) as $row) {
             $found[] = ['k' => $kind, 'i' => (int) $row['id']];
         }
         if (count($found) > self::MAX_FILES) {
             throw new \RuntimeException(self::tooManyMessage());
         }
      }

       return self::readable($found);
   }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>            $entities
     * @return array<string, mixed>|null null : ce type de document ne peut pas correspondre
     */
   private static function kindQuery(string $kind, array $filters, array $entities): ?array {
       global $DB;

       // Filtres propres aux fiches : les autres documents sont alors ecartes.
      if (($filters['sheet_type'] >= 0 && $kind !== self::KIND_SHEET) || ($filters['mode'] === 'paper' && $kind !== self::KIND_SHEET)) {
          return null;
      }
       $hasItemFilter = $filters['itemtype'] !== '' || $filters['item'] !== '';
      if ($hasItemFilter && !in_array($kind, [self::KIND_SHEET, self::KIND_WIPE], true)) {
          return null;
      }

       [$table, $dateField, $where] = match ($kind) {
           self::KIND_SHEET => [Assetsign::getTable(), 'date_signed', [
               'is_deleted' => 0,
               'status'     => match ($filters['mode']) {
                   'signed' => [Assetsign::STATUS_SIGNED],
                   'paper'  => [Assetsign::STATUS_SIGNED_ON_PAPER],
                   default  => Assetsign::STATUSES_SIGNED,
               },
           ]],
           self::KIND_DEPARTURE => [Departure::getTable(), 'date_signed', ['status' => DepartureLogic::STATUS_SIGNED]],
           self::KIND_WIPE => [WipeAttestation::getTable(), 'signed_at', ['is_cancelled' => 0]],
           default => [Attestation::getTable(), 'date_answered', ['status' => CampaignLogic::ATTESTATION_CONFIRMED]],
       };

       $and = [[$table . '.entities_id' => $entities]];
      if (in_array($kind, [self::KIND_ATTESTATION, self::KIND_CHARTER], true)) {
          // Issue #670 : une confirmation de bureau n'a pas de PDF, elle n'est ni l'un ni l'autre.
          $campaigns = new \Glpi\DBAL\QuerySubQuery([
              'SELECT' => 'id',
              'FROM'   => Campaign::getTable(),
              'WHERE'  => ['type' => $kind === self::KIND_CHARTER ? CampaignLogic::TEXT_TYPES : [...CampaignLogic::TEXT_TYPES, CampaignLogic::TYPE_OFFICE]],
          ]);
          $and[] = $kind === self::KIND_CHARTER
              ? ['plugin_assetsign_campaigns_id' => $campaigns]
              : ['NOT' => ['plugin_assetsign_campaigns_id' => $campaigns]];
      }
      if ($filters['date_from'] !== '') {
          $and[] = [$dateField => ['>=', $filters['date_from'] . ' 00:00:00']];
      }
      if ($filters['date_to'] !== '') {
          $and[] = [$dateField => ['<=', $filters['date_to'] . ' 23:59:59']];
      }
      if ($filters['sheet_type'] >= 0) {
          $and[] = ['type' => $filters['sheet_type']];
      }
      if ($filters['users_id'] > 0) {
          // Effacement : pas de beneficiaire, la personne est le technicien qui a signe.
          $and[] = [$kind === self::KIND_WIPE ? 'users_id_tech' : 'users_id' => $filters['users_id']];
      }
      if ($hasItemFilter) {
          $or = [];
          $types = $filters['itemtype'] !== '' ? [$filters['itemtype']] : Config::getAllManageableItemtypes();
         foreach ($types as $itemtype) {
            if ($filters['item'] === '') {
                $or[] = ['itemtype' => $itemtype];
                continue;
            }
             $itemTable = getTableForItemType($itemtype);
            if ($itemTable === '' || !$DB->tableExists($itemTable)) {
                continue;
            }
             $like = [];
            foreach (['name', 'serial', 'otherserial'] as $field) {
               if ($DB->fieldExists($itemTable, $field)) {
                   $like[] = [$field => ['LIKE', '%' . $filters['item'] . '%']];
               }
            }
            if ($like === []) {
                continue;
            }
             $ids = [];
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => $itemTable, 'WHERE' => ['OR' => $like]]) as $row) {
                $ids[] = (int) $row['id'];
            }
            if ($ids !== []) {
                $or[] = ['AND' => ['itemtype' => $itemtype, 'items_id' => $ids]];
            }
         }
         if ($or === []) {
             return null;
         }
          $and[] = ['OR' => $or];
      }

       return ['FROM' => $table, 'WHERE' => $where + ['AND' => $and]];
   }

    /** Objet GLPI d'un type de document. */
   private static function newRecord(string $kind): ?CommonDBTM {
       return match ($kind) {
           self::KIND_SHEET                             => new Assetsign(),
           self::KIND_ATTESTATION, self::KIND_CHARTER   => new Attestation(),
           self::KIND_DEPARTURE                         => new Departure(),
           self::KIND_WIPE                              => new WipeAttestation(),
           default                                      => null,
       };
   }

    /**
     * Ne garde que les enregistrements que la session courante peut lire (droit et entite).
     *
     * @param list<array{k: string, i: int}> $items
     * @return list<array{k: string, i: int}>
     */
   public static function readable(array $items): array {
       $kept = [];
      foreach ($items as $item) {
          $record = self::newRecord($item['k']);
         if ($record !== null && $record->can($item['i'], READ)) {
             $kept[] = $item;
         }
      }

       return $kept;
   }

    /**
     * Fiches cochees dans la liste (action de masse) : signees et lisibles seulement.
     *
     * @param list<int> $ids
     * @return list<array{k: string, i: int}>
     */
   public static function selectSheets(array $ids): array {
       $items = [];
      foreach ($ids as $id) {
          $sheet = new Assetsign();
         if ($sheet->can((int) $id, READ) && in_array((int) $sheet->fields['status'], Assetsign::STATUSES_SIGNED, true)
              && (int) ($sheet->fields['is_deleted'] ?? 0) === 0
          ) {
             $items[] = ['k' => self::KIND_SHEET, 'i' => (int) $id];
         }
      }

       return $items;
   }

    /**
     * Action de masse de la liste des fiches : une archive ne peut pas etre envoyee depuis
     * l'action, elle est rangee avec les archives preparees (supprimee apres telechargement pour
     * un petit volume, construite aussitot).
     *
     * @param list<int> $ids
     */
   public static function fromMassiveAction(\MassiveAction $ma, CommonDBTM $item, array $ids): void {
       $items = self::selectSheets($ids);
       $kept = array_column($items, 'i');
      foreach (array_diff($ids, $kept) as $id) {
          $sheet = new Assetsign();
          $ma->itemDone($item->getType(), $id, $sheet->can($id, READ) ? \MassiveAction::ACTION_KO : \MassiveAction::ACTION_NORIGHT);
      }
      if ($items === []) {
          $ma->addMessage(__('Aucune fiche signée dans la sélection.', 'assetsign'));
          return;
      }
      try {
          $immediate = self::isImmediate(count($items), self::measure($items));
          $exportId = self::queue($items, (int) Session::getLoginUserID(), $immediate);
          self::log(count($items), null, 'demande, fiches cochées dans la liste');
         if ($immediate) {
             self::process($exportId);
         }
          $ma->itemDone($item->getType(), $kept, \MassiveAction::ACTION_OK);
          global $CFG_GLPI;
          Session::addMessageAfterRedirect(TwigBlocks::fragment('components/underlined_link.html.twig', [
              'url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/proofexport.php',
              'label' => __('Archive demandée : la télécharger depuis « Export des documents signés »', 'assetsign'),
          ]), false, INFO);
      } catch (\RuntimeException $e) {
          $ma->itemDone($item->getType(), $kept, \MassiveAction::ACTION_KO);
          $ma->addMessage($e->getMessage());
      }
   }

    // ------------------------------------------------------------------ Fichiers et index

    /**
     * Donnees d'index d'un enregistrement, sans dependre de la session (tache planifiee).
     *
     * @return array{reference: string, type: string, person: string, object: string, entities_id: int,
     *               date: string, method: string, documents_id: int, hashes: list<string>, anomalies: list<array{0: int, 1: string}>}|null
     */
   private static function describe(string $kind, int $id, bool $check = true): ?array {
       $record = self::newRecord($kind);
      if ($record === null || !$record->getFromDB($id)) {
          return null;
      }
       $fields = $record->fields;
       $onScreen = __('Signature à l\'écran', 'assetsign');
       $entry = [
           'entities_id' => (int) $fields['entities_id'],
           'object'      => '',
           'method'      => $onScreen,
           'hashes'      => [],
           'anomalies'   => [],
       ];
       $personName = static function (int $usersId): string {
           $user = new User();
           return $usersId > 0 && $user->getFromDB($usersId) ? (string) $user->getFriendlyName() : '';
       };
       $itemName = static function () use ($fields): string {
           $itemtype = (string) $fields['itemtype'];
         if ($itemtype === '' || !class_exists($itemtype)) {
             return '';
         }
           return Assetsign::getItemtypeLabel($itemtype) . ' : ' . Assetsign::resolveItemDisplayName($itemtype, (int) $fields['items_id']);
       };

      if ($record instanceof Assetsign) {
          $onPaper = (int) $fields['status'] === Assetsign::STATUS_SIGNED_ON_PAPER;
          $documentsId = $onPaper
              ? (int) $fields['document_id_paper_scan']
              : (int) (($fields['document_id_techsigned'] ?? 0) ?: (($fields['document_id_cosigned'] ?? 0) ?: $fields['document_id_signed']));
          $methods = [];
         foreach (Signature::getAllForAssetsign($id) as $proof) {
             $hash = strtolower((string) ($proof['document_hash'] ?? ''));
            if ($hash !== '') {
                $entry['hashes'][] = $hash;
            }
            if (($proof['identity_check'] ?? '') !== '') { // issue #553
                $methods['external'] = __('Lien externe avec code', 'assetsign');
            }
            if (($proof['signature_method'] ?? '') === Signature::METHOD_TYPED) {
                $methods['typed'] = __('Nom saisi au clavier', 'assetsign');
            } else if ((int) ($proof['witness_users_id'] ?? 0) > 0) {
                $methods['in_person'] = __('Signature sur place', 'assetsign');
            }
         }
          $types = Assetsign::getTypes();

          return [
              'reference'    => Assetsign::displayReference($fields),
              'type'         => (string) ($types[(int) $fields['type']] ?? $fields['type']),
              'person'       => (string) $record->getBeneficiaryDisplayName(),
              'object'       => $itemName(),
              'date'         => (string) $fields['date_signed'],
              'method'       => $onPaper ? __('Signature sur papier (scan)', 'assetsign') : ($methods === [] ? $onScreen : implode(', ', $methods)),
              'documents_id' => $documentsId,
              'anomalies'    => $check ? IntegrityCheck::checkSheet($fields) : [],
          ] + $entry;
      }

      if ($record instanceof Attestation) {
          $campaign = $record->getCampaign();
          $hash = strtolower((string) $fields['signature_hash']);

          return [
              'reference'    => 'ATT-' . $id,
              'type'         => match (true) {
                  $campaign?->isTerms() ?? false => __('Conditions particulières', 'assetsign'),
                  $record->isCharter()           => __('Charte informatique', 'assetsign'),
                  default                        => __('Attestation de détention', 'assetsign'),
              },
              'person'       => $personName((int) $fields['users_id']),
              'object'       => (string) ($campaign?->fields['name'] ?? ''),
              'date'         => (string) $fields['date_answered'],
              'documents_id' => (int) $fields['documents_id'],
              'hashes'       => $hash !== '' ? [$hash] : [],
          ] + $entry;
      }

      if ($record instanceof Departure) {
          return [
              'reference'    => 'DEP-' . $id,
              'type'         => __('Récapitulatif de départ', 'assetsign'),
              'person'       => $personName((int) $fields['users_id']),
              'date'         => (string) $fields['date_signed'],
              'documents_id' => (int) $fields['document_id_summary'],
          ] + $entry;
      }

       $hash = strtolower((string) $fields['pdf_hash']);

       return [
           'reference'    => 'EFF-' . $id,
           'type'         => __('Attestation d\'effacement', 'assetsign'),
           'person'       => (string) $fields['signer_name'],
           'object'       => $itemName(),
           'date'         => (string) $fields['signed_at'],
           'documents_id' => (int) $fields['documents_id'],
           'hashes'       => $hash !== '' ? [$hash] : [],
       ] + $entry;
   }

    /**
     * Fichier d'un document GLPI, seulement s'il est lisible et dans le dossier des documents.
     *
     * @return array{path: string, extension: string}|null
     */
   private static function documentFile(int $documentsId): ?array {
       $document = new Document();
      if ($documentsId <= 0 || !$document->getFromDB($documentsId) || (int) ($document->fields['is_deleted'] ?? 0) === 1) {
          return null;
      }
       $root = realpath(GLPI_DOC_DIR);
       $path = realpath(GLPI_DOC_DIR . '/' . $document->fields['filepath']);
      if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path) || !is_readable($path)) {
          return null;
      }
       $extension = match ((string) $document->fields['mime']) {
           'image/png'  => 'png',
           'image/jpeg' => 'jpg',
           default      => 'pdf',
       };

       return ['path' => $path, 'extension' => $extension];
   }

    /**
     * Taille totale des fichiers d'une selection ; refuse un export trop volumineux.
     *
     * @param list<array{k: string, i: int}> $items
     */
   public static function measure(array $items): int {
      if (count($items) > self::MAX_FILES) {
          throw new \RuntimeException(self::tooManyMessage());
      }
       $bytes = 0;
      foreach ($items as $item) {
          $entry = self::describe($item['k'], $item['i'], false);
          $file = $entry !== null ? self::documentFile($entry['documents_id']) : null;
          $bytes += $file !== null ? (int) filesize($file['path']) : 0;
         if ($bytes > self::MAX_BYTES) {
             throw new \RuntimeException(self::tooManyMessage());
         }
      }

       return $bytes;
   }

   public static function isImmediate(int $count, int $bytes): bool {
       return $count <= self::IMMEDIATE_MAX_FILES && $bytes <= self::IMMEDIATE_MAX_BYTES;
   }

   public static function tooManyMessage(): string {
       return sprintf(
           __('Export trop volumineux : %1$d documents et %2$d Mo au plus. Resserrez la période ou les filtres, et faites plusieurs exports.', 'assetsign'),
           self::MAX_FILES,
           intdiv(self::MAX_BYTES, 1048576)
       );
   }

    /**
     * Nom de fichier sans chemin, sans point et sans collision (la casse ne distingue pas deux noms).
     *
     * @param array<string, true> $used noms deja pris, en minuscules
     */
   public static function safeName(string $label, string $extension, array &$used): string {
       $base = trim((string) preg_replace('/[^\p{L}\p{N}_-]+/u', '-', mb_scrub($label)), '-_');
       $base = $base === '' ? 'document' : mb_substr($base, 0, 80);
       $name = $base . '.' . $extension;
      for ($n = 2; isset($used[mb_strtolower($name)]); $n++) {
          $name = $base . '_' . $n . '.' . $extension;
      }
       $used[mb_strtolower($name)] = true;

       return $name;
   }

    /**
     * Construit l'archive dans la langue du demandeur. Les droits ont ete verifies par l'appelant.
     *
     * @param list<array{k: string, i: int}> $items
     * @return array{files: int, missing: int}
     */
   public static function build(array $items, string $zipPath, int $usersId): array {
       return PdfLanguage::run(PdfLanguage::forUser($usersId), static fn (): array => self::doBuild($items, $zipPath));
   }

    /**
     * @param list<array{k: string, i: int}> $items
     * @return array{files: int, missing: int}
     */
   private static function doBuild(array $items, string $zipPath): array {
      if (!class_exists(ZipArchive::class)) {
          throw new \RuntimeException(__('L\'extension PHP zip est absente du serveur.', 'assetsign'));
      }
       $zip = new ZipArchive();
      if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
          throw new \RuntimeException(__('Impossible de créer l\'archive.', 'assetsign'));
      }

       $used = [mb_strtolower(self::INDEX_NAME) => true];
       $entries = [];
       $files = 0;
      foreach ($items as $item) {
          $entry = self::describe($item['k'], $item['i']);
         if ($entry === null) {
             $entry = ['reference' => $item['k'] . ' #' . $item['i'], 'type' => '', 'person' => '', 'object' => '', 'entities_id' => -1,
                 'date' => '', 'method' => '', 'documents_id' => 0, 'hashes' => [], 'anomalies' => []];
         }
          $file = self::documentFile($entry['documents_id']);
          $name = '';
         if ($file !== null) {
             $name = self::safeName($entry['reference'] . ' ' . $entry['type'], $file['extension'], $used);
            if (!$zip->addFile($file['path'], $name)) {
                $name = '';
            } else {
                // Deja compresses : copies tels quels.
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
                $files++;
            }
         }
          $entries[] = $entry + ['file' => $name];
      }
       // Une archive sans fichier ne serait pas ecrite : l'index y est ajoute d'abord.
       $zip->addFromString(self::INDEX_NAME, '');
      if (!self::closeArchive($zip)) {
          throw new \RuntimeException(__('Impossible de créer l\'archive.', 'assetsign'));
      }

       // Empreintes calculees sur les fichiers relus dans l'archive, puis index.
      if ($zip->open($zipPath) !== true) {
          throw new \RuntimeException(__('Impossible de créer l\'archive.', 'assetsign'));
      }
       $csv = tmpfile();
      if ($csv === false) {
          throw new \RuntimeException(__('Impossible de créer l\'archive.', 'assetsign'));
      }
       fwrite($csv, "\xEF\xBB\xBF");
       fputcsv($csv, CsvCell::neutralizeRow([
           __('Fichier dans l\'archive', 'assetsign'), __('Référence', 'assetsign'), __('Type', 'assetsign'),
           __('Bénéficiaire', 'assetsign'), __('Matériel ou campagne', 'assetsign'), __('Entité', 'assetsign'),
           __('Date de signature', 'assetsign'), __('Méthode', 'assetsign'), __('Empreinte SHA-256 enregistrée', 'assetsign'),
           __('Empreinte SHA-256 du fichier exporté', 'assetsign'), __('Contrôle d\'intégrité', 'assetsign'),
       ]), ';', '"', '\\');
       $missing = 0;
      foreach ($entries as $entry) {
          $actual = '';
         if ($entry['file'] !== '') {
             $stream = $zip->getStream($entry['file']);
            if ($stream !== false) {
                $context = hash_init('sha256');
                hash_update_stream($context, $stream);
                fclose($stream);
                $actual = hash_final($context);
            }
         }
         if ($actual === '') {
             $missing++;
         }
          $recorded = in_array($actual, $entry['hashes'], true) ? $actual : (string) (end($entry['hashes']) ?: '');
          fputcsv($csv, CsvCell::neutralizeRow([
              $entry['file'], $entry['reference'], $entry['type'], $entry['person'], $entry['object'],
              $entry['entities_id'] >= 0 ? (string) \Dropdown::getDropdownName('glpi_entities', $entry['entities_id']) : '',
              $entry['date'], $entry['method'], $recorded, $actual, self::verdict($entry, $actual),
          ]), ';', '"', '\\');
      }
       fflush($csv);
       $zip->addFile((string) stream_get_meta_data($csv)['uri'], self::INDEX_NAME);
       $closed = self::closeArchive($zip);
       fclose($csv);
      if (!$closed) {
          throw new \RuntimeException(__('Impossible de créer l\'archive.', 'assetsign'));
      }

       return ['files' => $files, 'missing' => $missing];
   }

    /** @phpstan-impure ecriture de l'archive sur le disque : deux appels peuvent differer. */
   private static function closeArchive(ZipArchive $zip): bool {
       return $zip->close();
   }

    /**
     * @param array{documents_id: int, hashes: list<string>, anomalies: list<array{0: int, 1: string}>} $entry
     */
   private static function verdict(array $entry, string $actual): string {
       $labels = IntegrityCheck::getAnomalyLabels();
       $found = [];
      if ($actual === '') {
          $found['missing'] = __('Fichier absent ou illisible : non joint à l\'archive', 'assetsign');
      }
      foreach ($entry['anomalies'] as [$documentsId, $code]) {
         if ($documentsId === 0 || $documentsId === $entry['documents_id']) {
             $found[$code] = $labels[$code] ?? $code;
         }
      }
      if ($actual !== '' && $entry['hashes'] !== [] && !in_array($actual, $entry['hashes'], true)) {
          $found[IntegrityCheck::ANOMALY_HASH_MISMATCH] = $labels[IntegrityCheck::ANOMALY_HASH_MISMATCH];
      }
      if ($found !== []) {
          return implode(', ', $found);
      }

       return $entry['hashes'] === []
           ? __('Aucune empreinte enregistrée', 'assetsign')
           : __('Conforme', 'assetsign');
   }

    // ------------------------------------------------------------------ Archives preparees

   public static function getDirectory(): string {
       return GLPI_PLUGIN_DOC_DIR . '/assetsign/exports';
   }

   public static function getRetentionDays(): int {
       $values = \Config::getConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::DAYS_KEY]);

       return self::clampDays((int) ($values[self::DAYS_KEY] ?? self::DEFAULT_DAYS));
   }

   public static function setRetentionDays(int $days): void {
       \Config::setConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::DAYS_KEY => (string) self::clampDays($days)]);
   }

   public static function clampDays(int $days): int {
       return max(1, min(self::MAX_DAYS, $days));
   }

    /**
     * Enregistre une archive a preparer pour $usersId, avec la liste figee de ce qu'il peut lire.
     *
     * @param list<array{k: string, i: int}> $items
     * @throws \RuntimeException trop d'archives en cours
     */
   public static function queue(array $items, int $usersId, bool $deleteAfterDownload = false): int {
       global $DB;

      if (countElementsInTable(self::TABLE, ['users_id' => $usersId, 'status' => [self::STATUS_PENDING, self::STATUS_RUNNING, self::STATUS_READY]])
           >= self::MAX_ARCHIVES_PER_USER
       ) {
          throw new \RuntimeException(sprintf(
              __('Vous avez déjà %d archives en attente ou prêtes : téléchargez-en ou supprimez-en une avant d\'en demander une autre.', 'assetsign'),
              self::MAX_ARCHIVES_PER_USER
          ));
      }
       $DB->insert(self::TABLE, [
           'users_id'              => $usersId,
           'status'                => self::STATUS_PENDING,
           'delete_after_download' => $deleteAfterDownload ? 1 : 0,
           'items'                 => json_encode($items),
           'nb_items'              => count($items),
           'date_creation'         => date('Y-m-d H:i:s'),
       ]);

       return (int) $DB->insertId();
   }

    /** Prepare une archive en attente. Faux si elle n'est plus a preparer ou si elle echoue. */
   public static function process(int $id): bool {
       global $DB;

       $DB->update(self::TABLE, ['status' => self::STATUS_RUNNING, 'date_started' => date('Y-m-d H:i:s')], ['id' => $id, 'status' => self::STATUS_PENDING]);
      if ($DB->affectedRows() !== 1) {
          return false;
      }
       $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current();
       $path = '';
      try {
          $directory = self::getDirectory();
         if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
             throw new \RuntimeException('Dossier des exports impossible à créer : ' . $directory);
         }
          $name = bin2hex(random_bytes(24)) . '.zip';
          $path = $directory . '/' . $name;
          $result = self::build((array) json_decode((string) $row['items'], true), $path, (int) $row['users_id']);
          $DB->update(self::TABLE, [
              'status'     => self::STATUS_READY,
              'file_name'  => $name,
              'file_size'  => (int) filesize($path),
              'nb_files'   => $result['files'],
              'nb_missing' => $result['missing'],
              'date_ready' => date('Y-m-d H:i:s'),
          ], ['id' => $id]);

          return true;
      } catch (\Throwable $e) {
          self::removeArchive($path);
          $DB->update(self::TABLE, ['status' => self::STATUS_FAILED], ['id' => $id]);
          \Toolbox::logInFile('assetsign', sprintf("Export des documents signes #%d : %s\n", $id, $e->getMessage()), true);

          return false;
      }
   }

    /**
     * Archives du demandeur, les plus recentes d'abord.
     *
     * @return list<array<string, mixed>>
     */
   public static function listFor(int $usersId): array {
       global $DB;

       $days = self::getRetentionDays();
       $rows = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['users_id' => $usersId], 'ORDER' => 'id DESC']) as $row) {
          $rows[] = $row + ['date_expiry' => date('Y-m-d H:i:s', strtotime($row['date_creation'] . ' +' . $days . ' days'))];
      }

       return $rows;
   }

    /**
     * Chemin de l'archive $id, si la session courante peut la telecharger : elle est prete, c'est
     * la sienne, et elle peut toujours lire chacun des enregistrements qu'elle contient. Null :
     * introuvable.
     *
     * @return array{path: string, row: array<string, mixed>}|null
     * @throws \RuntimeException droits perdus sur une partie du contenu
     */
   public static function downloadable(int $id): ?array {
       global $DB;

       $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current();
      if (!is_array($row) || (int) $row['users_id'] !== (int) Session::getLoginUserID() || (int) $row['status'] !== self::STATUS_READY) {
          return null;
      }
       $path = self::getDirectory() . '/' . basename((string) $row['file_name']);
      if ((string) $row['file_name'] === '' || !is_file($path)) {
          return null;
      }
       $items = (array) json_decode((string) $row['items'], true);
      if (count(self::readable($items)) !== count($items)) {
          throw new \RuntimeException(__('Vous n\'avez plus accès à tous les documents de cette archive. Revenez sur les mêmes entités, ou refaites un export.', 'assetsign'));
      }

       return ['path' => $path, 'row' => $row];
   }

    /**
     * Supprime le fichier d'une archive. Seuls un ZIP du dossier des exports et une archive
     * temporaire de cette classe sont acceptes : tout autre chemin est ignore.
     */
   public static function removeArchive(string $path): void {
       $real = $path !== '' ? realpath($path) : false;
      if ($real === false || !is_file($real) || !str_ends_with($real, '.zip')) {
          return;
      }
       $isPrepared = dirname($real) === realpath(self::getDirectory());
       $isTemporary = dirname($real) === realpath(GLPI_TMP_DIR) && str_starts_with(basename($real), self::TEMPORARY_PREFIX);
      if ($isPrepared || $isTemporary) {
          // Chemin construit par le serveur et controle ci-dessus, jamais issu d'une saisie.
          unlink($real); // nosemgrep: php.lang.security.unlink-use.unlink-use
      }
   }

    /** Supprime une archive et son fichier ; $usersId limite au demandeur. */
   public static function delete(int $id, ?int $usersId = null): void {
       global $DB;

       $where = ['id' => $id] + ($usersId !== null ? ['users_id' => $usersId] : []);
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where]) as $row) {
          $path = self::getDirectory() . '/' . basename((string) $row['file_name']);
          self::removeArchive($path);
          $DB->delete(self::TABLE, ['id' => (int) $row['id']]);
      }
   }

    /** Supprime les archives expirees et marque en echec les preparations interrompues. */
   public static function purge(?int $now = null): int {
       global $DB;

       $now ??= time();
       $DB->update(self::TABLE, ['status' => self::STATUS_FAILED], [
           'status'       => self::STATUS_RUNNING,
           'date_started' => ['<', date('Y-m-d H:i:s', $now - 6 * HOUR_TIMESTAMP)],
       ]);
       $count = 0;
       $limit = date('Y-m-d H:i:s', $now - self::getRetentionDays() * DAY_TIMESTAMP);
      foreach ($DB->request(['SELECT' => 'id', 'FROM' => self::TABLE, 'WHERE' => ['date_creation' => ['<', $limit]]]) as $row) {
          self::delete((int) $row['id']);
          $count++;
      }
       // Fichiers sans ligne (ligne disparue avec une restauration, arret brutal).
      foreach (glob(self::getDirectory() . '/*.zip') ?: [] as $path) {
         if ((int) filemtime($path) < $now - DAY_TIMESTAMP && countElementsInTable(self::TABLE, ['file_name' => basename($path)]) === 0) {
             self::removeArchive($path);
         }
      }

       return $count;
   }

    /**
     * Trace dans le journal de GLPI : qui, combien, quels filtres (aucun nom ni texte saisi).
     *
     * @param array<string, mixed>|null $filters
     */
   public static function log(int $count, ?array $filters, string $action = 'demande'): void {
       $parts = [];
      foreach ($filters ?? [] as $key => $value) {
         if ($value === '' || $value === -1 || $value === 0 || $value === false || $value === 'all' || $value === []) {
             continue;
         }
          $value = $key === 'item' ? '(texte)' : (is_array($value) ? implode('+', $value) : (string) $value);
          $parts[] = $key . '=' . $value;
      }
       \Glpi\Event::log((int) ($_SESSION['glpiactive_entity'] ?? 0), 'entity', 4, 'setup', sprintf(
           'AssetSign, export des documents signés (%s) par %s : %d document(s)%s',
           $action,
           (string) ($_SESSION['glpiname'] ?? ''),
           $count,
           $parts === [] ? '' : ' ; ' . implode(', ', $parts)
       ));
   }

    /** @return array{description: string}|array{} */
   public static function cronInfo(string $name): array {
       return $name === 'assetsignProofExport'
           ? ['description' => __('Prépare les archives de documents signés demandées et supprime les archives expirées', 'assetsign')]
           : [];
   }

   public static function cronAssetsignProofExport(CronTask $task): int {
       global $DB;

       $done = self::purge();
       $pending = [];
      foreach ($DB->request(['SELECT' => 'id', 'FROM' => self::TABLE, 'WHERE' => ['status' => self::STATUS_PENDING], 'ORDER' => 'id', 'LIMIT' => 3]) as $row) {
          $pending[] = (int) $row['id'];
      }
      foreach ($pending as $id) {
          $done += self::process($id) ? 1 : 0;
      }
       $task->addVolume($done);

       return $done > 0 ? 1 : 0;
   }

   public static function install(Migration $migration): void {
       global $DB;

      if (!$DB->tableExists(self::TABLE)) {
          $migration->displayMessage('Création de la table ' . self::TABLE);
          $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `status` tinyint NOT NULL DEFAULT 0,
                `delete_after_download` tinyint NOT NULL DEFAULT 0,
                `items` longtext,
                `nb_items` int unsigned NOT NULL DEFAULT 0,
                `nb_files` int unsigned NOT NULL DEFAULT 0,
                `nb_missing` int unsigned NOT NULL DEFAULT 0,
                `file_name` varchar(100) NOT NULL DEFAULT \'\',
                `file_size` bigint unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_started` timestamp NULL DEFAULT NULL,
                `date_ready` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `users_id` (`users_id`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }

    /** Archives en attente supprimees a la desinstallation (la table l'est avec les autres). */
   public static function removeFiles(): void {
      foreach (glob(self::getDirectory() . '/*.zip') ?: [] as $path) {
          self::removeArchive($path);
      }
      if (is_dir(self::getDirectory())) {
          @rmdir(self::getDirectory());
      }
   }
}
