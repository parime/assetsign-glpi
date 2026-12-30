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
use Glpi\RichText\RichText;
use Migration;

/**
 * Issue #558 : conditions particulières par type de matériel (véhicule, téléphone, badge...),
 * ajoutées sous les conditions générales des fiches de remise.
 *
 * Un seul mécanisme avec les chartes (#517) : des conditions particulières sont une Charter qui vise
 * un type de matériel (target_itemtype, et target_types_id pour un type précis). Entité et héritage,
 * révision, empreinte et campagnes de nouvelle signature viennent de Charter et de Campaign.
 *
 * Cette classe choisit les conditions qui s'appliquent à une fiche et fige leur texte :
 * - brouillon : conditions en vigueur, lues au moment de l'aperçu ;
 * - envoi à la signature (Assetsign::launchWorkflow()) : texte copié dans la table des fiches
 *   (TABLE). Le PDF signé, reconstruit à chaque signature, et la page de signature ne lisent plus que
 *   cette copie : modifier les conditions ne change ni une fiche envoyée, ni une fiche signée ;
 * - fiche envoyée avant l'installation de cette fonction : pas de conditions particulières.
 */
final class SpecificTerms
{
   /** Texte figé de chaque fiche. */
   public const TABLE = 'glpi_plugin_assetsign_sheetterms';

   /**
    * Colonne de la fiche : conditions retenues pour chaque matériel au moment où il a été figé, par
    * exemple {"Phone:12": 3, "Computer:4": 0} (0 : aucune). NULL tant que rien n'est figé.
    */
   public const MAP_COLUMN = 'specific_terms_items';

   private const TARGET_SEPARATOR = '|';

   // -------------------------------------------------------------------------- Types de matériel

   /**
    * Types de matériel qui peuvent avoir des conditions : ceux que gère le plugin et ceux que l'on
    * peut remettre avec le matériel principal.
    *
    * @return list<class-string<CommonDBTM>>
    */
   public static function getAllowedItemtypes(): array {
      $types = [];
      foreach (array_merge(Security\AssetTypes::getAllowed(), AssetsignItem::getAllowedItemtypes()) as $itemtype) {
         if (is_subclass_of($itemtype, CommonDBTM::class)) {
            $types[$itemtype] = $itemtype;
         }
      }
      return array_values($types);
   }

   /**
    * Choix du formulaire : chaque type d'élément de GLPI, puis ses types de matériel (ComputerType...).
    *
    * @return list<array{label: string, options: array<string, string>}>
    */
   public static function getTargetChoices(): array {
      global $DB;

      $choices = [];
      foreach (self::getAllowedItemtypes() as $itemtype) {
         $label = Assetsign::getItemtypeLabel($itemtype);
         $options = [self::encodeTarget($itemtype, 0) => sprintf(__('%s : tous les types', 'assetsign'), $label)];
         $typeClass = (new $itemtype())->getTypeClass();
         if ($typeClass !== null) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $typeClass::getTable(), 'ORDER' => 'name']) as $row) {
               $options[self::encodeTarget($itemtype, (int) $row['id'])] = sprintf('%s : %s', $label, $row['name']);
            }
         }
         $choices[] = ['label' => $label, 'options' => $options];
      }
      return $choices;
   }

   public static function encodeTarget(string $itemtype, int $typesId): string {
      return $itemtype . self::TARGET_SEPARATOR . $typesId;
   }

   /**
    * Cible reçue d'un formulaire, contrôlée par liste blanche.
    *
    * @return array{itemtype: class-string<CommonDBTM>, types_id: int}|null
    */
   public static function decodeTarget(string $target): ?array {
      $parts = explode(self::TARGET_SEPARATOR, $target);
      return count($parts) === 2 && ctype_digit($parts[1]) ? self::checkTarget($parts[0], (int) $parts[1]) : null;
   }

   /** @return array{itemtype: class-string<CommonDBTM>, types_id: int}|null */
   public static function checkTarget(string $itemtype, int $typesId): ?array {
      foreach (self::getAllowedItemtypes() as $allowed) {
         if ($allowed !== $itemtype) {
            continue;
         }
         if ($typesId > 0) {
            $typeClass = (new $allowed())->getTypeClass();
            if ($typeClass === null || !(new $typeClass())->getFromDB($typesId)) {
               return null;
            }
         }
         return ['itemtype' => $allowed, 'types_id' => max(0, $typesId)];
      }
      return null;
   }

   /** Libellé de la cible, dans la langue de la session (« Téléphone : Smartphone »). */
   public static function targetLabel(string $itemtype, int $typesId): string {
      $label = Assetsign::getItemtypeLabel($itemtype);
      $name = $typesId > 0 ? self::typeName($itemtype, $typesId) : '';
      return $name === '' ? sprintf(__('%s : tous les types', 'assetsign'), $label) : sprintf('%s : %s', $label, $name);
   }

   /** Nom du type de matériel, chaîne vide s'il n'existe plus. */
   public static function typeName(string $itemtype, int $typesId): string {
      $target = self::checkTarget($itemtype, $typesId);
      $typeClass = $target !== null ? (new $target['itemtype']())->getTypeClass() : null;
      $type = $typeClass !== null ? new $typeClass() : null;
      return $type !== null && $typesId > 0 && $type->getFromDB($typesId) ? (string) $type->fields['name'] : '';
   }

   // ------------------------------------------------------------------- Conditions d'un matériel

   /**
    * Conditions en vigueur pour un matériel d'une fiche : celles de son type précis avant celles du
    * type d'élément, et l'entité la plus proche avant ses entités parentes. Une seule réponse : elles
    * ne se cumulent pas.
    */
   public static function resolveForItem(CommonDBTM $item, int $entitiesId): ?Charter {
      $itemtype = $item->getType();
      $typeClass = $item->getTypeClass();
      $typesId = $typeClass !== null ? (int) ($item->fields[$typeClass::getForeignKeyField()] ?? 0) : 0;

      $best = null;
      $bestRank = [];
      foreach (Charter::termsForEntity($entitiesId) as $terms) {
         $target = (int) $terms->fields['target_types_id'];
         if ($terms->fields['target_itemtype'] !== $itemtype || ($target !== 0 && $target !== $typesId) || !$terms->isConfigured($entitiesId)) {
            continue;
         }
         $rank = [$target > 0 ? 1 : 0, self::entityLevel((int) $terms->fields['entities_id'])];
         if ($best === null || $rank > $bestRank) {
            $best = $terms;
            $bestRank = $rank;
         }
      }
      return $best;
   }

   /** Profondeur d'une entité : la plus grande est la plus proche du matériel. */
   public static function entityLevel(int $entitiesId): int {
      global $DB;
      $row = $DB->request(['SELECT' => ['level'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $entitiesId]])->current();
      return (int) ($row['level'] ?? 0);
   }

   // --------------------------------------------------------------------------------- Une fiche

   /**
    * Conditions à montrer sur la fiche (PDF, version papier, page de signature), une seule fois
    * chacune : le texte figé, ou celui en vigueur tant que la fiche est un brouillon.
    *
    * @return list<array{name: string, revision: string, revision_date: string, safe_html: string}>
    */
   public static function forSheet(Assetsign $sheet): array {
      $rows = $sheet->isNewItem() ? [] : self::rowsForSheet($sheet);
      return array_values(array_map(static fn (array $row): array => [
         'name'          => (string) $row['name'],
         'revision'      => (string) $row['revision'],
         'revision_date' => (string) ($row['revision_date'] ?? ''),
         // Assaini de nouveau à l'affichage, comme les conditions générales.
         'safe_html'     => RichText::getSafeHtml((string) $row['content']),
      ], $rows));
   }

   /** @return array<int, array<string, mixed>> */
   private static function rowsForSheet(Assetsign $sheet): array {
      if ((int) $sheet->fields['status'] === Assetsign::STATUS_DRAFT) {
         return self::isConcerned($sheet) ? self::resolveSheet($sheet)['rows'] : [];
      }
      return self::frozenRows($sheet->getID());
   }

   /** Seules les remises engagent la personne sur l'usage du matériel. */
   private static function isConcerned(Assetsign $sheet): bool {
      return (int) $sheet->fields['type'] === Assetsign::TYPE_HANDOVER;
   }

   /**
    * Fige les conditions en vigueur sur la fiche. Appelé à l'envoi à la signature et à l'impression
    * de la version papier d'un brouillon, avant de produire le document.
    */
   public static function freeze(Assetsign $sheet): void {
      if (!self::isConcerned($sheet)) {
         return;
      }
      $resolved = self::resolveSheet($sheet);
      self::store($sheet, $resolved['map'], $resolved['rows']);
   }

   /** Fige les conditions si ce n'est pas déjà fait (scan d'une version papier déjà imprimée). */
   public static function freezeIfNeeded(Assetsign $sheet): void {
      if (self::frozenMap($sheet) === null) {
         self::freeze($sheet);
      }
   }

   /**
    * Liste du matériel modifiée avant la signature : les conditions d'un matériel ajouté s'ajoutent,
    * celles d'un matériel retiré partent, et le texte déjà figé ne change jamais.
    */
   public static function syncItems(Assetsign $sheet): void {
      $map = self::frozenMap($sheet);
      if ($map === null || (int) $sheet->fields['status'] === Assetsign::STATUS_DRAFT) {
         return;
      }
      $resolved = self::resolveSheet($sheet, $map, self::frozenRows($sheet->getID()));
      if ($resolved['map'] !== $map) {
         self::store($sheet, $resolved['map'], $resolved['rows']);
      }
   }

   /**
    * @param array<string, int> $map conditions déjà retenues, par matériel
    * @param array<int, array<string, mixed>> $frozen textes déjà figés, par conditions
    * @return array{map: array<string, int>, rows: array<int, array<string, mixed>>}
    */
   private static function resolveSheet(Assetsign $sheet, array $map = [], array $frozen = []): array {
      $entitiesId = (int) $sheet->fields['entities_id'];
      $newMap = [];
      $rows = [];
      foreach (self::sheetItems($sheet) as $key => [$itemtype, $itemsId]) {
         $termsId = $map[$key] ?? null;
         $terms = null;
         if ($termsId === null) {
            $item = is_subclass_of($itemtype, CommonDBTM::class) ? new $itemtype() : null;
            $terms = $item !== null && $item->getFromDB($itemsId) ? self::resolveForItem($item, $entitiesId) : null;
            $termsId = $terms?->getID() ?? 0;
         }
         $newMap[$key] = $termsId;
         if ($termsId > 0 && !isset($rows[$termsId])) {
            $row = $frozen[$termsId] ?? ($terms !== null ? self::snapshot($terms, $entitiesId) : null);
            if ($row !== null) {
               $rows[$termsId] = $row;
            }
         }
      }
      return ['map' => $newMap, 'rows' => $rows];
   }

   /** @return array<string, array{0: string, 1: int}> matériel principal, puis matériel remis avec */
   private static function sheetItems(Assetsign $sheet): array {
      $items = [[(string) $sheet->fields['itemtype'], (int) $sheet->fields['items_id']]];
      foreach (AssetsignItem::getForAssetsign($sheet->getID()) as $row) {
         $items[] = [(string) $row['itemtype'], (int) $row['items_id']];
      }
      $byKey = [];
      foreach ($items as $item) {
         $byKey[$item[0] . ':' . $item[1]] = $item;
      }
      return $byKey;
   }

   /** @return array<string, mixed> */
   private static function snapshot(Charter $terms, int $entitiesId): array {
      return [
         'plugin_assetsign_charters_id' => $terms->getID(),
         'name'                         => (string) $terms->fields['name'],
         'revision'                     => (string) $terms->fields['revision'],
         'revision_date'                => $terms->fields['revision_date'] ?: null,
         'content'                      => $terms->getContentHtml($entitiesId),
         'content_hash'                 => $terms->getContentHash($entitiesId),
      ];
   }

   /**
    * @param array<string, int> $map
    * @param array<int, array<string, mixed>> $rows
    */
   private static function store(Assetsign $sheet, array $map, array $rows): void {
      global $DB;

      $DB->delete(self::TABLE, ['plugin_assetsign_assetsigns_id' => $sheet->getID()]);
      foreach ($rows as $row) {
         unset($row['id']);
         $DB->insert(self::TABLE, ['plugin_assetsign_assetsigns_id' => $sheet->getID()] + $row);
      }
      $json = (string) json_encode($map);
      $DB->update(Assetsign::getTable(), [self::MAP_COLUMN => $json], ['id' => $sheet->getID()]);
      $sheet->fields[self::MAP_COLUMN] = $json;
   }

   /** @return array<string, int>|null */
   private static function frozenMap(Assetsign $sheet): ?array {
      $map = json_decode((string) ($sheet->fields[self::MAP_COLUMN] ?? ''), true);
      return is_array($map) ? array_map('intval', $map) : null;
   }

   /** @return array<int, array<string, mixed>> par conditions, dans l'ordre de la fiche */
   private static function frozenRows(int $sheetId): array {
      global $DB;

      $rows = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheetId], 'ORDER' => 'id']) as $row) {
         $rows[(int) $row['plugin_assetsign_charters_id']] = $row;
      }
      return $rows;
   }

   // ----------------------------------------------------------------- Versions et signatures

   /** Des fiches portent ces conditions : elles se désactivent, elles ne se suppriment plus. */
   public static function isUsed(int $termsId): bool {
      return countElementsInTable(self::TABLE, ['plugin_assetsign_charters_id' => $termsId]) > 0;
   }

   /** Le texte a changé depuis une fiche qui porte la même révision. */
   public static function contentChangedSinceRevision(Charter $terms, int $entitiesId): bool {
      return countElementsInTable(self::TABLE, [
         'plugin_assetsign_charters_id' => $terms->getID(),
         'revision'                     => (string) $terms->fields['revision'],
         ['NOT' => ['content_hash' => $terms->getContentHash($entitiesId)]],
      ]) > 0;
   }

   /**
    * Fiches de remise signées qui portent ces conditions, de la plus ancienne à la plus récente.
    *
    * @param array<int|string, mixed> $entityCriteria
    * @return iterable<array<string, mixed>>
    */
   private static function signedSheets(int $termsId, array $entityCriteria): iterable {
      global $DB;

      $sheets = Assetsign::getTable();
      return $DB->request([
         'SELECT'     => [
            self::TABLE . '.name', self::TABLE . '.revision', self::TABLE . '.revision_date',
            self::TABLE . '.content', self::TABLE . '.content_hash',
            "$sheets.users_id", "$sheets.date_signed", "$sheets." . self::MAP_COLUMN,
         ],
         'FROM'       => self::TABLE,
         'INNER JOIN' => [
            $sheets => ['FKEY' => [self::TABLE => 'plugin_assetsign_assetsigns_id', $sheets => 'id']],
         ],
         'WHERE'      => [
            self::TABLE . '.plugin_assetsign_charters_id' => $termsId,
            "$sheets.status"                              => Assetsign::STATUSES_SIGNED,
            "$sheets.is_deleted"                          => 0,
            "$sheets.users_id"                            => ['>', 0],
         ] + $entityCriteria,
         'ORDER'      => ["$sheets.date_signed ASC", "$sheets.id ASC"],
      ]);
   }

   /**
    * Version signée en dernier par chaque personne qui détient encore un matériel concerné, sur une
    * fiche de remise ou dans une campagne de nouvelle signature.
    *
    * @return array<int, string> personne => clé de version (CampaignLogic::versionKey())
    */
   public static function lastSignedKeyByHolder(Charter $terms, int $entitiesId): array {
      $signed = [];
      $holders = [];
      $scope = [Assetsign::getTable() . '.entities_id' => array_values(array_map('intval', getSonsOf('glpi_entities', $entitiesId)))];
      foreach (self::signedSheets($terms->getID(), $scope) as $row) {
         $usersId = (int) $row['users_id'];
         $signed[$usersId] = [
            'date' => (string) $row['date_signed'],
            'key'  => CampaignLogic::versionKey((string) $row['revision'], (string) $row['content_hash']),
         ];
         if (!isset($holders[$usersId]) && self::stillHolds($usersId, $terms->getID(), (string) $row[self::MAP_COLUMN])) {
            $holders[$usersId] = true;
         }
      }
      $keys = [];
      foreach (array_intersect_key($signed, $holders) as $usersId => $last) {
         $campaign = Campaign::lastSignatureFor($usersId, $terms->getID());
         $keys[$usersId] = $campaign !== null && $campaign['date'] >= $last['date'] ? $campaign['key'] : $last['key'];
      }
      return $keys;
   }

   private static function stillHolds(int $usersId, int $termsId, string $mapJson): bool {
      foreach ((array) json_decode($mapJson, true) as $key => $id) {
         [$itemtype, $itemsId] = explode(':', (string) $key) + ['', ''];
         if ((int) $id !== $termsId || !in_array($itemtype, self::getAllowedItemtypes(), true)) {
            continue;
         }
         $item = new $itemtype();
         if ($item->getFromDB((int) $itemsId) && empty($item->fields['is_deleted']) && (int) ($item->fields['users_id'] ?? 0) === $usersId) {
            return true;
         }
      }
      return false;
   }

   /**
    * Versions signées sur des fiches de remise, dans les entités visibles de la session.
    *
    * @return array<string, array{hash: string, revision: string, revision_date: string, first_date: string, content: string, users: list<int>}>
    */
   public static function signedVersions(Charter $terms): array {
      $versions = [];
      foreach (self::signedSheets($terms->getID(), getEntitiesRestrictCriteria(Assetsign::getTable())) as $row) {
         $key = CampaignLogic::versionKey((string) $row['revision'], (string) $row['content_hash']);
         $versions[$key] ??= [
            'hash'          => (string) $row['content_hash'],
            'revision'      => (string) $row['revision'],
            'revision_date' => (string) ($row['revision_date'] ?? ''),
            'first_date'    => (string) $row['date_signed'],
            'content'       => (string) $row['content'],
            'users'         => [],
         ];
         $versions[$key]['users'][] = (int) $row['users_id'];
      }
      return $versions;
   }

   // ----------------------------------------------------------------------------------- Exemples

   /**
    * Exemples rédigés pour le plugin, à adapter et à faire valider : point de départ, pas un conseil
    * juridique.
    *
    * @return array<string, string> clé => nom proposé
    */
   public static function getExamples(): array {
      return [
         'vehicle'   => __('Véhicule', 'assetsign'),
         'phone'     => __('Téléphone mobile', 'assetsign'),
         'remote'    => __('Ordinateur en télétravail', 'assetsign'),
         'badge'     => __('Badge d\'accès', 'assetsign'),
         'expensive' => __('Matériel coûteux', 'assetsign'),
      ];
   }

   /** Texte d'un exemple, chaîne vide si la clé est inconnue. */
   public static function getExampleHtml(string $key): string {
      return array_key_exists($key, self::getExamples())
         ? TwigBlocks::fragment('specific_terms_examples.html.twig', ['example' => $key])
         : '';
   }

   // ------------------------------------------------------------------------------- Installation

   public static function install(Migration $migration): void {
      global $DB;

      $sheets = Assetsign::getTable();
      if (!$DB->fieldExists($sheets, self::MAP_COLUMN)) {
         // NULL pour les fiches existantes : elles gardent leur contenu, sans conditions particulières.
         $migration->addField($sheets, self::MAP_COLUMN, 'text');
         $migration->migrationOneTable($sheets);
      }
      $table = self::TABLE;
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
               `plugin_assetsign_charters_id` int unsigned NOT NULL DEFAULT 0,
               `name` varchar(255) NOT NULL DEFAULT '',
               `revision` varchar(50) NOT NULL DEFAULT '',
               `revision_date` date DEFAULT NULL,
               `content` longtext,
               `content_hash` varchar(64) NOT NULL DEFAULT '',
               PRIMARY KEY (`id`),
               UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`,`plugin_assetsign_charters_id`),
               KEY `plugin_assetsign_charters_id` (`plugin_assetsign_charters_id`),
               CONSTRAINT `fk_ast_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
