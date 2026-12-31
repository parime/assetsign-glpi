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
use Log;
use Migration;
use Session;

/**
 * Issue #268 : profils d'accès d'un badge, avec une date de fin facultative. Une ligne rattachée à un
 * retrait (BadgeRemoval) n'est plus un accès du badge : elle garde ce qui a été retiré.
 *
 * Copie sur la fiche : comme les textes du gabarit (GeneralTerms), les accès sont figés à l'envoi de la
 * feuille et suivent les changements tant qu'elle n'est pas signée.
 */
final class BadgeAccess
{
   public const TABLE = 'glpi_plugin_assetsign_badgeaccesses';

   public const PROFILE_FIELD = 'plugin_assetsign_accessprofiles_id';

   public const REMOVAL_FIELD = 'plugin_assetsign_badgeremovals_id';

   /** Colonne de la fiche (JSON) : badges de la feuille et leurs accès. NULL tant que rien n'est figé. */
   public const COLUMN = 'badge_accesses';

   // --------------------------------------------------------------------------------- Lecture

   /**
    * Accès en cours de plusieurs badges du même type, en une requête.
    *
    * @param list<int> $itemsIds
    * @return array<int, list<array{id: int, profile: int, name: string, date_end: ?string, is_expired: bool}>>
    */
   public static function activeFor(string $itemtype, array $itemsIds): array {
      global $DB;

      if ($itemsIds === []) {
         return [];
      }
      $profiles = AccessProfile::getTable();
      $today = date('Y-m-d');
      $accesses = [];
      foreach ($DB->request([
         'SELECT'    => [self::TABLE . '.*', "$profiles.name AS profile_name"],
         'FROM'      => self::TABLE,
         'LEFT JOIN' => [$profiles => ['ON' => [self::TABLE => self::PROFILE_FIELD, $profiles => 'id']]],
         'WHERE'     => [
            self::TABLE . '.itemtype'              => $itemtype,
            self::TABLE . '.items_id'              => $itemsIds,
            self::TABLE . '.' . self::REMOVAL_FIELD => 0,
         ],
         'ORDER'     => [self::TABLE . '.name', self::TABLE . '.id'],
      ]) as $row) {
         $accesses[(int) $row['items_id']][] = [
            'id'         => (int) $row['id'],
            'profile'    => (int) $row[self::PROFILE_FIELD],
            'name'       => (string) ($row['profile_name'] ?? $row['name']),
            'date_end'   => $row['date_end'],
            'is_expired' => $row['date_end'] !== null && $row['date_end'] < $today,
         ];
      }

      return $accesses;
   }

   /** @return list<array{id: int, profile: int, name: string, date_end: ?string, is_expired: bool}> */
   public static function forDisplay(CommonDBTM $item): array {
      return self::activeFor($item::class, [$item->getID()])[$item->getID()] ?? [];
   }

   /** @return list<array{name: string, date_end: ?string}> accès retirés par une confirmation */
   public static function removedBy(int $removalId): array {
      global $DB;

      $accesses = [];
      foreach ($DB->request([
         'SELECT' => ['name', 'date_end'],
         'FROM'   => self::TABLE,
         'WHERE'  => [self::REMOVAL_FIELD => $removalId],
         'ORDER'  => ['name', 'id'],
      ]) as $row) {
         $accesses[] = ['name' => (string) $row['name'], 'date_end' => $row['date_end']];
      }

      return $accesses;
   }

   /** @return array<int, string> profils valables dans l'entité du badge et pas encore donnés */
   public static function choicesFor(CommonDBTM $item): array {
      global $DB;

      $given = array_column(self::forDisplay($item), 'profile');
      $choices = [];
      foreach ($DB->request([
         'SELECT' => ['id', 'name'],
         'FROM'   => AccessProfile::getTable(),
         'WHERE'  => getEntitiesRestrictCriteria(AccessProfile::getTable(), '', (int) $item->fields['entities_id'], true),
         'ORDER'  => ['name', 'id'],
      ]) as $row) {
         if (!in_array((int) $row['id'], $given, true)) {
            $choices[(int) $row['id']] = (string) $row['name'];
         }
      }

      return $choices;
   }

   // ------------------------------------------------------------------------------- Écriture

   /** Date de fin saisie : null si vide. */
   public static function parseDate(string $input): ?string {
      $input = trim($input);
      if ($input === '') {
         return null;
      }
      $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);
      if ($date === false || $date->format('Y-m-d') !== $input) {
         throw new \RuntimeException(__('La date de fin n\'est pas valide.', 'assetsign'));
      }

      return $input;
   }

   /**
    * L'appelant a vérifié le droit sur le badge (Badge::editable()).
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function add(CommonDBTM $item, int $profilesId, string $dateEnd): void {
      global $DB;

      $name = self::choicesFor($item)[$profilesId] ?? null;
      if ($name === null) {
         throw new \RuntimeException(__('Choisissez un profil d\'accès que ce badge n\'a pas encore.', 'assetsign'));
      }
      $end = self::parseDate($dateEnd);
      $now = date('Y-m-d H:i:s');
      $DB->insert(self::TABLE, [
         'itemtype'          => $item::class,
         'items_id'          => $item->getID(),
         self::PROFILE_FIELD => $profilesId,
         'name'              => $name,
         'date_end'          => $end,
         'users_id'          => (int) Session::getLoginUserID(),
         'date_creation'     => $now,
         'date_mod'          => $now,
      ]);
      self::log($item, $end === null
         ? sprintf(__('Accès « %s » ajouté au badge', 'assetsign'), $name)
         : sprintf(__('Accès « %1$s » ajouté au badge, jusqu\'au %2$s', 'assetsign'), $name, $end));
      self::refreshOpenSheets($item);
   }

   /** Change la date de fin d'un accès en cours de ce badge. */
   public static function setEnd(CommonDBTM $item, int $id, string $dateEnd): void {
      global $DB;

      $access = self::find($item, $id);
      $end = self::parseDate($dateEnd);
      if ($end === $access['date_end']) {
         return;
      }
      $DB->update(self::TABLE, ['date_end' => $end, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
      self::log($item, $end === null
         ? sprintf(__('Accès « %s » : date de fin retirée', 'assetsign'), $access['name'])
         : sprintf(__('Accès « %1$s » : date de fin au %2$s', 'assetsign'), $access['name'], $end));
      self::refreshOpenSheets($item);
   }

   /** Retire un accès du badge (saisie par erreur, changement de poste). */
   public static function remove(CommonDBTM $item, int $id): void {
      global $DB;

      $access = self::find($item, $id);
      $DB->delete(self::TABLE, ['id' => $id]);
      self::log($item, sprintf(__('Accès « %s » enlevé du badge', 'assetsign'), $access['name']));
      self::refreshOpenSheets($item);
   }

   /** @return array{id: int, profile: int, name: string, date_end: ?string, is_expired: bool} */
   private static function find(CommonDBTM $item, int $id): array {
      foreach (self::forDisplay($item) as $access) {
         if ($access['id'] === $id) {
            return $access;
         }
      }
      throw new \RuntimeException(__('Cet accès n\'est plus sur le badge.', 'assetsign'));
   }

   public static function log(CommonDBTM $item, string $message): void {
      Log::history($item->getID(), $item::class, ['0', '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   // --------------------------------------------------------------------------------- Intitulé

   public static function countUses(int $profilesId): int {
      return countElementsInTable(self::TABLE, [self::PROFILE_FIELD => $profilesId, self::REMOVAL_FIELD => 0]);
   }

   /** Profil supprimé : remplacé par un autre, ou gardé par son nom, car l'accès reste à retirer. */
   public static function replaceProfile(int $oldId, int $newId): void {
      global $DB;

      $new = new AccessProfile();
      $name = $newId > 0 && $new->getFromDB($newId) ? (string) $new->fields['name'] : null;
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => [self::PROFILE_FIELD => $oldId]]) as $row) {
         $isDuplicate = $name !== null && (int) $row[self::REMOVAL_FIELD] === 0 && countElementsInTable(self::TABLE, [
            'itemtype'          => $row['itemtype'],
            'items_id'          => $row['items_id'],
            self::PROFILE_FIELD => $newId,
            self::REMOVAL_FIELD => 0,
         ]) > 0;
         if ($isDuplicate) {
            $DB->delete(self::TABLE, ['id' => $row['id']]);
         } else {
            $DB->update(
               self::TABLE,
               $name !== null ? [self::PROFILE_FIELD => $newId, 'name' => $name] : [self::PROFILE_FIELD => 0],
               ['id' => $row['id']]
            );
         }
      }
   }

   // --------------------------------------------------------------------- Copie sur la feuille

   /**
    * Badges de la feuille et leurs accès : ceux du moment pour un brouillon, la copie ensuite.
    *
    * @return list<array{itemtype: string, items_id: int, name: string, accesses: list<array{name: string, date_end: ?string}>}>
    */
   public static function forSheet(Assetsign $sheet): array {
      if ($sheet->isNewItem()) {
         return [];
      }
      $copy = json_decode((string) ($sheet->fields[self::COLUMN] ?? ''), true);
      if ((int) $sheet->fields['status'] !== Assetsign::STATUS_DRAFT) {
         return is_array($copy) ? $copy : [];
      }

      return self::current($sheet);
   }

   public static function freeze(Assetsign $sheet): void {
      global $DB;

      $json = json_encode(self::current($sheet), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      $DB->update(Assetsign::getTable(), [self::COLUMN => $json], ['id' => $sheet->getID()]);
      $sheet->fields[self::COLUMN] = $json;
   }

   /** Fige les accès si ce n'est pas déjà fait (scan d'une version papier déjà imprimée). */
   public static function freezeIfNeeded(Assetsign $sheet): void {
      if (($sheet->fields[self::COLUMN] ?? null) === null) {
         self::freeze($sheet);
      }
   }

   /** @return list<array{itemtype: string, items_id: int, name: string, accesses: list<array{name: string, date_end: ?string}>}> */
   private static function current(Assetsign $sheet): array {
      $items = [[(string) $sheet->fields['itemtype'], (int) $sheet->fields['items_id']]];
      foreach (AssetsignItem::getForAssetsign($sheet->getID()) as $row) {
         $items[] = [(string) $row['itemtype'], (int) $row['items_id']];
      }
      $badges = [];
      foreach ($items as [$itemtype, $itemsId]) {
         if (Badge::normalizeType($itemtype) === '') {
            continue;
         }
         $item = getItemForItemtype($itemtype);
         if ($item instanceof CommonDBTM && $item->getFromDB($itemsId) && Badge::isBadge($item)) {
            $badges[] = [
               'itemtype' => $itemtype,
               'items_id' => $itemsId,
               'name'     => (string) $item->fields['name'],
               'accesses' => array_map(
                  static fn (array $access): array => ['name' => $access['name'], 'date_end' => $access['date_end']],
                  self::forDisplay($item)
               ),
            ];
         }
      }

      return $badges;
   }

   /** Feuilles envoyées et pas encore signées : le document suit les accès du badge. */
   private static function refreshOpenSheets(CommonDBTM $item): void {
      global $DB;

      $match = ['itemtype' => $item::class, 'items_id' => $item->getID()];
      $sheetIds = [];
      foreach ($DB->request([
         'SELECT' => ['plugin_assetsign_assetsigns_id'],
         'FROM'   => AssetsignItem::getTable(),
         'WHERE'  => $match,
      ]) as $row) {
         $sheetIds[] = (int) $row['plugin_assetsign_assetsigns_id'];
      }
      foreach ($DB->request([
         'SELECT' => ['id'],
         'FROM'   => Assetsign::getTable(),
         'WHERE'  => [
            'is_deleted' => 0,
            'status'     => array_values(array_diff(Assetsign::STATUSES_STILL_EDITABLE, [Assetsign::STATUS_DRAFT])),
            ['OR' => $sheetIds === [] ? [['AND' => $match]] : [['AND' => $match], ['id' => $sheetIds]]],
         ],
      ]) as $row) {
         $sheet = new Assetsign();
         if ($sheet->getFromDB((int) $row['id'])) {
            $sheet->regenerateUnsignedPdf();
         }
      }
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::TABLE;
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(255) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `plugin_assetsign_accessprofiles_id` int unsigned NOT NULL DEFAULT 0,
                `name` varchar(255) NOT NULL DEFAULT '',
                `date_end` date DEFAULT NULL,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `plugin_assetsign_badgeremovals_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `item` (`itemtype`,`items_id`),
                KEY `plugin_assetsign_accessprofiles_id` (`plugin_assetsign_accessprofiles_id`),
                KEY `plugin_assetsign_badgeremovals_id` (`plugin_assetsign_badgeremovals_id`),
                KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
      $sheets = Assetsign::getTable();
      if (!$DB->fieldExists($sheets, self::COLUMN)) {
         $migration->addField($sheets, self::COLUMN, 'longtext');
         $migration->migrationOneTable($sheets);
      }
   }
}
