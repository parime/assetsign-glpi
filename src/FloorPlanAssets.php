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
use Dropdown;
use Item_Ticket;
use Location;
use Migration;
use Session;
use Ticket;

/**
 * Issue #270 : matériel d'un plan (FloorPlan) et sa position, en pourcentage de l'image.
 *
 * Le matériel affiché est relu à chaque fois : il est dans le lieu du plan ou dans un lieu contenu, en
 * service, d'un type choisi dans la configuration, et la personne connectée peut l'ouvrir. Un matériel
 * déplacé, supprimé ou mis à la corbeille disparaît donc du plan sans tâche de nettoyage ; sa position ne
 * resert que s'il revient dans le lieu. Les tickets suivent la même règle : seulement ceux que l'on peut lire.
 *
 * Placer, déplacer ou retirer un matériel : modification des attributions et du matériel. La fiche du
 * matériel n'est jamais modifiée.
 */
final class FloorPlanAssets
{
   public const TABLE = 'glpi_plugin_assetsign_floorplanitems';
   public const PLAN_FIELD = 'plugin_assetsign_floorplans_id';

   /** Au-delà, la page serait trop lente ; le matériel déjà placé passe en premier. */
   public const MAX_ASSETS = 1000;

   public static function key(string $itemtype, int $id): string {
      return $itemtype . ':' . $id;
   }

   public static function personName(int $usersId): string {
      return $usersId > 0 ? PaperSignature::userName($usersId) : '';
   }

   // ----------------------------------------------------------------------------------- Lecture

   /** Ni à la corbeille, ni gabarit. */
   public static function isInUse(CommonDBTM $item): bool {
      return empty($item->fields['is_deleted']) && empty($item->fields['is_template']);
   }

   public static function isPlaced(FloorPlan $plan, CommonDBTM $item): bool {
      return countElementsInTable(self::TABLE, self::criteria($plan, $item)) > 0;
   }

   /** @return array<string, int|string> */
   private static function criteria(FloorPlan $plan, CommonDBTM $item): array {
      return [self::PLAN_FIELD => $plan->getID(), 'itemtype' => $item::class, 'items_id' => $item->getID()];
   }

   /**
    * Matériel du plan que la personne connectée peut ouvrir, placé ou non.
    *
    * @param int $locationsId se limiter à ce lieu et à ceux qu'il contient (plan hérité, issue #657) ; 0 : tout le plan
    * @return array{assets: list<array<string, mixed>>, truncated: bool}
    */
   public static function load(FloorPlan $plan, int $locationsId = 0): array {
      $places = $locationsId > 0 ? array_map('intval', getSonsOf(Location::getTable(), $locationsId)) : [];
      $assets = [];
      $truncated = false;
      foreach (FloorPlan::itemtypesFor((int) $plan->getLocation()->fields['entities_id']) as $itemtype) {
         $rows = self::rows($plan, $itemtype, $places !== [] ? [$itemtype::getTable() . '.locations_id' => array_values($places)] : []);
         $truncated = $truncated || count($rows) > self::MAX_ASSETS;
         array_push($assets, ...self::readAssets($itemtype, array_slice($rows, 0, self::MAX_ASSETS)));
      }
      usort($assets, static fn (array $a, array $b): int => $b['placed'] <=> $a['placed']
         ?: strnatcasecmp($a['name'], $b['name']));
      if (count($assets) > self::MAX_ASSETS) {
         $truncated = true;
         $assets = array_slice($assets, 0, self::MAX_ASSETS);
      }

      return ['assets' => self::withTickets($assets), 'truncated' => $truncated];
   }

   /**
    * @param array<string, mixed> $extra critères de plus
    * @return list<array{id: int, pos_x: ?string, pos_y: ?string}>
    */
   private static function rows(FloorPlan $plan, string $itemtype, array $extra = []): array {
      global $DB;

      $item = getItemForItemtype($itemtype);
      if (!$item instanceof CommonDBTM || !(bool) $item::canView()) {
         return [];
      }
      $table = $item::getTable();
      $where = [["$table.locations_id" => $plan->getScope()], ...self::visibility($item)];
      foreach ($extra as $field => $value) {
         $where[] = [$field => $value];
      }

      return iterator_to_array($DB->request([
         'SELECT'    => ["$table.id", self::TABLE . '.pos_x', self::TABLE . '.pos_y'],
         'FROM'      => $table,
         'LEFT JOIN' => [self::TABLE => ['ON' => [
            self::TABLE => 'items_id',
            $table      => 'id',
            ['AND' => [self::TABLE . '.itemtype' => $itemtype, self::TABLE . '.' . self::PLAN_FIELD => $plan->getID()]],
         ]]],
         'WHERE'     => $where,
         'ORDER'     => [self::TABLE . '.id DESC', "$table.name", "$table.id"],
         'LIMIT'     => self::MAX_ASSETS + 1,
      ]), false);
   }

   /**
    * Critères de GLPI : entités, matériel attribué ou possédé seulement, définition d'un actif personnalisé.
    *
    * @return list<array<int|string, mixed>>
    */
   private static function visibility(CommonDBTM $item): array {
      $table = $item::getTable();
      $where = [];
      foreach (['is_deleted', 'is_template'] as $flag) {
         if ($item->isField($flag)) {
            $where[] = ["$table.$flag" => 0];
         }
      }
      $system = $item::getSystemSQLCriteria($table);
      if ($system !== []) {
         $where[] = $system;
      }
      $where[] = getEntitiesRestrictCriteria($table, '', '', $item->maybeRecursive());
      $class = $item::class;
      if (method_exists($class, 'getAssignableVisiblityCriteria')) {
         $where[] = $class::getAssignableVisiblityCriteria();
      }

      return array_values(array_filter($where));
   }

   /**
    * @param list<array{id: int, pos_x: ?string, pos_y: ?string}> $rows
    * @return list<array<string, mixed>>
    */
   private static function readAssets(string $itemtype, array $rows): array {
      static $people = [];
      static $places = [];

      $canPlace = FloorPlan::canCreate();
      $assets = [];
      foreach ($rows as $row) {
         $id = (int) $row['id'];
         $item = getItemForItemtype($itemtype);
         if (!$item instanceof CommonDBTM || !$item->can($id, READ)) {
            continue;
         }
         $usersId = (int) ($item->fields['users_id'] ?? 0);
         $locationsId = (int) ($item->fields['locations_id'] ?? 0);
         $assets[] = [
            'key'       => self::key($itemtype, $id),
            'itemtype'  => $itemtype,
            'items_id'  => $id,
            'name'      => (string) ($item->fields['name'] ?? '') ?: sprintf('%s (%d)', $item::getTypeName(1), $id),
            'type'      => self::kindOf($item),
            'icon'      => $item::getIcon(),
            'serial'    => (string) ($item->fields['serial'] ?? ''),
            'person'    => $people[$usersId] ??= self::personName($usersId),
            'place'     => $places[$locationsId] ??= (string) Dropdown::getDropdownName(Location::getTable(), $locationsId),
            'url'       => $item->getLinkURL(),
            'placed'    => $row['pos_x'] !== null,
            'x'         => (float) $row['pos_x'],
            'y'         => (float) $row['pos_y'],
            'can_place' => $canPlace && (bool) $item->can($id, UPDATE),
            'tickets'   => [],
         ];
      }

      return $assets;
   }

   /** « Imprimante, multifonction » : type d'élément, et type précis s'il est renseigné. */
   private static function kindOf(CommonDBTM $item): string {
      $field = $item->getTypeForeignKeyField();
      $typeId = $field !== null ? (int) ($item->fields[$field] ?? 0) : 0;
      $kind = $typeId > 0 ? (string) Dropdown::getDropdownName(getTableNameForForeignKeyField($field), $typeId) : '';

      return implode(', ', array_filter([$item::getTypeName(1), $kind]));
   }

   /**
    * Ajoute les tickets ouverts que la personne connectée peut lire.
    *
    * @param list<array<string, mixed>> $assets
    * @return list<array<string, mixed>>
    */
   private static function withTickets(array $assets): array {
      global $DB;

      if ($assets === [] || !(bool) Ticket::canView()) {
         return $assets;
      }
      $ids = [];
      foreach ($assets as $index => $asset) {
         $ids[$asset['itemtype']][$asset['items_id']] = $index;
      }
      $link = Item_Ticket::getTable();
      $table = Ticket::getTable();
      foreach ($ids as $itemtype => $indexes) {
         foreach ($DB->request([
            'SELECT'     => ["$link.items_id", "$link.tickets_id"],
            'FROM'       => $link,
            'INNER JOIN' => [$table => ['ON' => [$link => 'tickets_id', $table => 'id']]],
            'WHERE'      => [
               "$link.itemtype"    => $itemtype,
               "$link.items_id"    => array_keys($indexes),
               "$table.is_deleted" => 0,
               'NOT'               => ["$table.status" => array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray())],
            ],
            'ORDER'      => ["$table.id DESC"],
         ]) as $row) {
            $ticket = new Ticket();
            $ticketId = (int) $row['tickets_id'];
            if ($ticket->can($ticketId, READ)) {
               $assets[$indexes[(int) $row['items_id']]]['tickets'][] = [
                  'id'   => $ticketId,
                  'name' => (string) $ticket->fields['name'],
                  'url'  => $ticket->getLinkURL(),
               ];
            }
         }
      }

      return $assets;
   }

   // --------------------------------------------------------------------- Matériel d'une personne

   /** @return list<int> plans où du matériel de cette personne a une position, sans contrôle de droit */
   public static function plansOfUser(int $usersId): array {
      global $DB;

      $plans = [];
      foreach (FloorPlan::availableItemtypes() as $itemtype) {
         $table = $itemtype::getTable();
         foreach ($DB->request([
            'SELECT'     => [self::TABLE . '.' . self::PLAN_FIELD],
            'DISTINCT'   => true,
            'FROM'       => self::TABLE,
            'INNER JOIN' => [$table => ['ON' => [self::TABLE => 'items_id', $table => 'id']]],
            'WHERE'      => [self::TABLE . '.itemtype' => $itemtype, "$table.users_id" => $usersId],
         ]) as $row) {
            $plans[(int) $row[self::PLAN_FIELD]] = true;
         }
      }

      return array_keys($plans);
   }

   /** Du matériel de cette personne est-il visible sur ce plan pour la personne connectée ? */
   public static function hasPlacedAssetOf(FloorPlan $plan, int $usersId): bool {
      foreach (FloorPlan::itemtypesFor((int) $plan->getLocation()->fields['entities_id']) as $itemtype) {
         $rows = self::rows($plan, $itemtype, [
            $itemtype::getTable() . '.users_id' => $usersId,
            'NOT'                               => [self::TABLE . '.id' => null],
         ]);
         if (self::readAssets($itemtype, $rows) !== []) {
            return true;
         }
      }

      return false;
   }

   // --------------------------------------------------------------------------------- Positions

   /**
    * Matériel que la personne connectée peut placer sur ce plan.
    *
    * @throws \Glpi\Exception\Http\NotFoundHttpException      autre type, matériel illisible ou hors du lieu
    * @throws \Glpi\Exception\Http\AccessDeniedHttpException  matériel lisible mais pas modifiable
    */
   public static function placeable(FloorPlan $plan, string $itemtype, int $id): CommonDBTM {
      $allowed = FloorPlan::itemtypesFor((int) $plan->getLocation()->fields['entities_id']);
      $item = in_array($itemtype, $allowed, true) ? getItemForItemtype($itemtype) : false;
      if (!$item instanceof CommonDBTM || $id <= 0 || !$item->can($id, READ) || !self::isInUse($item)
         || !in_array((int) ($item->fields['locations_id'] ?? 0), $plan->getScope(), true)
      ) {
         throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
      if (!FloorPlan::canCreate() || !$item->can($id, UPDATE)) {
         throw new \Glpi\Exception\Http\AccessDeniedHttpException();
      }

      return $item;
   }

   /** Position saisie, ramenée dans l'image ; null si ce n'est pas un nombre. */
   public static function position(mixed $value): ?float {
      $value = is_string($value) ? str_replace(',', '.', trim($value)) : $value;

      return is_numeric($value) && is_finite((float) $value) ? round(min(100.0, max(0.0, (float) $value)), 2) : null;
   }

   /** L'appelant a obtenu le matériel par placeable(). */
   public static function place(FloorPlan $plan, CommonDBTM $item, float $x, float $y): void {
      global $DB;

      $key = self::criteria($plan, $item);
      $DB->updateOrInsert(self::TABLE, $key + [
         'pos_x'    => $x,
         'pos_y'    => $y,
         'users_id' => (int) Session::getLoginUserID(),
         'date_mod' => date('Y-m-d H:i:s'),
      ], $key);
   }

   /** L'appelant a obtenu le matériel par placeable(). */
   public static function unplace(FloorPlan $plan, CommonDBTM $item): void {
      global $DB;

      $DB->delete(self::TABLE, self::criteria($plan, $item));
   }

   public static function forgetPlan(int $planId): void {
      global $DB;

      $DB->delete(self::TABLE, [self::PLAN_FIELD => $planId]);
   }

   /** Hook de suppression définitive d'un matériel. */
   public static function onAssetPurge(CommonDBTM $item): void {
      global $DB;

      $DB->delete(self::TABLE, ['itemtype' => $item::class, 'items_id' => $item->getID()]);
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `' . self::PLAN_FIELD . '` int unsigned NOT NULL DEFAULT 0,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `pos_x` decimal(5,2) NOT NULL DEFAULT 0,
                `pos_y` decimal(5,2) NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `plan_item` (`' . self::PLAN_FIELD . '`, `itemtype`, `items_id`),
                KEY `item` (`itemtype`, `items_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
