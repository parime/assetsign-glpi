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
use Entity;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Location;
use Session;

/**
 * Issue #554 : page « Quantités et stock » (Parc > AssetSign > Pilotage du parc) : quantités par
 * type de matériel et par lieu ou entité, liste des matériels de chaque nombre, stock bas,
 * accessoires remis et non rendus, export CSV et cartes du tableau de bord.
 *
 * Tout est limité aux entités actives de la session et au droit de lecture de chaque type de
 * matériel (StockCount). Rien n'est modifié depuis cette page.
 */
class StockOverview extends CommonGLPI
{
   public const PAGE = '/plugins/assetsign/front/stock.php';

   public static function getTypeName($nb = 0): string {
      return __('Quantités et stock', 'assetsign');
   }

   public static function getMenuName(): string {
      return self::getTypeName();
   }

   public static function getIcon(): string {
      return 'ti ti-packages';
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
         'page'  => self::PAGE,
         'icon'  => self::getIcon(),
      ];
   }

   /** @return list<int> entités actives de la session */
   private static function activeEntities(): array {
      return array_map('intval', array_values((array) ($_SESSION['glpiactiveentities'] ?? [])));
   }

   public static function counter(): StockCount {
      return new StockCount(self::activeEntities());
   }

   /** @return array<string, string> intitulé de chaque colonne */
   public static function getCategoryLabels(): array {
      return [
         StockCount::STOCK    => __('En stock', 'assetsign'),
         StockCount::ASSIGNED => __('Attribué', 'assetsign'),
         StockCount::LOAN     => __('En prêt', 'assetsign'),
         StockCount::OVERDUE  => __('Prêt en retard', 'assetsign'),
         StockCount::REPAIR   => __('En réparation', 'assetsign'),
         StockCount::OTHER    => __('Autre', 'assetsign'),
      ];
   }

   /**
    * Choix de la page, remis dans leurs valeurs admises.
    *
    * @param array<string, mixed> $query
    * @return array{by: string, models: bool, itemtype: string}
    */
   public static function filters(array $query): array {
      $itemtype = is_string($query['itemtype'] ?? null) ? $query['itemtype'] : '';

      return [
         'by'       => ($query['by'] ?? '') === StockCount::GROUP_ENTITY ? StockCount::GROUP_ENTITY : StockCount::GROUP_LOCATION,
         'models'   => !empty($query['models']),
         'itemtype' => in_array($itemtype, self::counter()->getItemtypes(), true) ? $itemtype : '',
      ];
   }

   /**
    * Lignes du tableau, avec les noms à afficher, triées par matériel, type, modèle puis lieu.
    *
    * @param array{by: string, models: bool, itemtype: string} $filters
    * @return list<array<string, int|string>>
    */
   public static function rows(array $filters): array {
      $rows = self::counter()->rows($filters['by'], $filters['models'], $filters['itemtype'] !== '' ? $filters['itemtype'] : null);
      $groupTable = $filters['by'] === StockCount::GROUP_ENTITY ? Entity::getTable() : Location::getTable();
      $groups = self::names($groupTable, array_column($rows, 'group_id'), 'completename');
      $types = [];
      $models = [];
      foreach (array_unique(array_column($rows, 'itemtype')) as $itemtype) {
         $item = new $itemtype();
         $own = array_filter($rows, static fn (array $row): bool => $row['itemtype'] === $itemtype);
         $types[$itemtype] = self::names($item->getTypeClass(), array_column($own, 'types_id'));
         $models[$itemtype] = self::names($item->getModelClass(), array_column($own, 'models_id'));
      }
      $named = [];
      foreach ($rows as $row) {
         $itemtype = (string) $row['itemtype'];
         $named[] = $row + [
            'itemtype_label' => (string) $itemtype::getTypeName(1),
            'type_label'     => $types[$itemtype][$row['types_id']] ?? __('Sans type', 'assetsign'),
            'model_label'    => $models[$itemtype][$row['models_id']] ?? __('Sans modèle', 'assetsign'),
            'group_label'    => $groups[$row['group_id']] ?? __('Sans lieu', 'assetsign'),
         ];
      }
      $order = $filters['models']
         ? ['itemtype_label', 'type_label', 'model_label', 'group_label']
         : ['itemtype_label', 'type_label', 'group_label'];
      usort($named, static function (array $a, array $b) use ($order): int {
         foreach ($order as $label) {
            $compared = strnatcasecmp((string) $a[$label], (string) $b[$label]);
            if ($compared !== 0) {
               return $compared;
            }
         }

         return 0;
      });

      return $named;
   }

   /**
    * Noms d'un ensemble d'identifiants, en une seule requête.
    *
    * @param string|null $source table, ou classe de l'intitulé
    * @param array<int, int|string> $ids
    * @return array<int, string>
    */
   private static function names(?string $source, array $ids, string $field = 'name'): array {
      global $DB;

      $ids = array_values(array_unique(array_map('intval', $ids)));
      if ($source === null || $ids === []) {
         return [];
      }
      $names = [];
      foreach ($DB->request([
         'SELECT' => ['id', $field],
         'FROM'   => is_a($source, CommonDBTM::class, true) ? $source::getTable() : $source,
         'WHERE'  => ['id' => $ids],
      ]) as $row) {
         $names[(int) $row['id']] = (string) $row[$field];
      }

      return $names;
   }

   /**
    * @param list<array<string, int|string>> $rows
    * @return array<string, int>
    */
   public static function totals(array $rows): array {
      $totals = [];
      foreach ([...StockCount::CATEGORIES, StockCount::OVERDUE, 'total'] as $column) {
         $totals[$column] = array_sum(array_column($rows, $column));
      }

      return $totals;
   }

   /**
    * Export CSV du tableau (séparateur « ; », comme les exports de GLPI).
    *
    * @param list<array<string, int|string>> $rows
    * @param array{by: string, models: bool, itemtype: string} $filters
    */
   public static function toCsv(array $rows, array $filters): string {
      $labels = self::getCategoryLabels();
      $lines = [[
         __('Matériel', 'assetsign'),
         __('Type', 'assetsign'),
         ...($filters['models'] ? [__('Modèle', 'assetsign')] : []),
         $filters['by'] === StockCount::GROUP_ENTITY ? Entity::getTypeName(1) : Location::getTypeName(1),
         ...array_values($labels),
         __('Total', 'assetsign'),
      ]];
      foreach ($rows as $row) {
         $lines[] = [
            $row['itemtype_label'],
            $row['type_label'],
            ...($filters['models'] ? [$row['model_label']] : []),
            $row['group_label'],
            ...array_map(static fn (string $category): int => (int) $row[$category], array_keys($labels)),
            $row['total'],
         ];
      }

      return self::csv($lines);
   }

   /**
    * @param list<array{name: string, handed: int, returned: int, outstanding: int}> $accessories
    */
   public static function accessoriesToCsv(array $accessories): string {
      $lines = [[
         Accessory::getTypeName(1), __('Remis', 'assetsign'), __('Rendus', 'assetsign'), __('Non rendus', 'assetsign'),
      ]];
      foreach ($accessories as $row) {
         $lines[] = [$row['name'], $row['handed'], $row['returned'], $row['outstanding']];
      }

      return self::csv($lines);
   }

   /** @param list<array<int, mixed>> $lines */
   private static function csv(array $lines): string {
      $out = fopen('php://temp', 'r+');
      foreach ($lines as $line) {
         fputcsv($out, CsvCell::neutralizeRow($line), ';', '"', '');
      }
      rewind($out);

      return "\xEF\xBB\xBF" . stream_get_contents($out);
   }

   // ------------------------------------------------------------------------- Liste détaillée

   /**
    * Matériels comptés dans un nombre du tableau, avec les mêmes critères que le comptage. Null si
    * la demande n'est pas valable (colonne ou type inconnu, type non lisible).
    *
    * @param array<string, mixed> $query list, itemtype, types_id, models_id, group_id, by, models
    * @return array{count: int, rows: list<array<string, mixed>>, title: string, params: array<string, int|string>}|null
    */
   public static function items(array $query, int $start, int $limit): ?array {
      global $DB;

      $filters = self::filters($query);
      $category = is_string($query['list'] ?? null) ? $query['list'] : '';
      $labels = self::getCategoryLabels();
      $itemtype = $filters['itemtype'];
      if (!isset($labels[$category]) || $itemtype === '') {
         return null;
      }
      $counter = self::counter();
      $where = $counter->where($itemtype, $category);
      $possible = $where !== null;
      $table = $itemtype::getTable();
      $params = ['list' => $category, 'itemtype' => $itemtype, 'by' => $filters['by'], 'models' => (int) $filters['models']];
      foreach (StockCount::dimensions($itemtype, $filters['by'], $filters['models']) as $alias => $field) {
         if (isset($query[$alias]) && is_numeric($query[$alias])) {
            $params[$alias] = (int) $query[$alias];
            $where[] = ["$table.$field" => $params[$alias]];
         }
      }
      $types = (new $itemtype())->getTypeClass();
      $title = isset($params['types_id'])
         ? (self::names($types, [$params['types_id']])[$params['types_id']] ?? __('Sans type', 'assetsign'))
         : $itemtype::getTypeName(2);
      $result = ['count' => 0, 'rows' => [], 'title' => $labels[$category] . ' : ' . $title, 'params' => $params];
      if (!$possible) {
         return $result;
      }

      $result['count'] = (int) $DB->request(['COUNT' => 'nb', 'FROM' => $table, 'WHERE' => $where])->current()['nb'];
      $found = array_values(iterator_to_array($DB->request([
         'SELECT' => "$table.*",
         'FROM'   => $table,
         'WHERE'  => $where,
         'ORDER'  => ["$table.name", "$table.id"],
         'START'  => $start,
         'LIMIT'  => $limit,
      ])));
      $loans = StockCount::loansOf($itemtype, array_map('intval', array_column($found, 'id')));
      $locations = self::names(Location::getTable(), array_column($found, 'locations_id'), 'completename');
      $entities = self::names(Entity::getTable(), array_column($found, 'entities_id'), 'completename');
      $states = self::names(\State::getTable(), array_column($found, 'states_id'), 'completename');
      foreach ($found as $row) {
         $id = (int) $row['id'];
         $loan = $loans[$id] ?? null;
         $result['rows'][] = [
            'name'     => (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : '#' . $id,
            'url'      => (new $itemtype())->can($id, READ) ? $itemtype::getFormURLWithID($id) : null,
            'serial'   => Badge::maskUnlessReadable(['serial' => (string) ($row['serial'] ?? '')], $itemtype, $id)['serial'],
            'user'     => (int) ($row['users_id'] ?? 0) > 0 ? getUserName((int) $row['users_id']) : '',
            'location' => $locations[(int) ($row['locations_id'] ?? 0)] ?? '',
            'entity'   => $entities[(int) $row['entities_id']] ?? '',
            'state'    => $states[(int) ($row['states_id'] ?? 0)] ?? '',
            'until'    => $loan['until'] ?? null,
            'overdue'  => $loan !== null && $loan['until'] < date('Y-m-d'),
            'loan_url' => $loan !== null && (new Assetsign())->can($loan['assetsigns_id'], READ)
               ? Assetsign::getFormURLWithID($loan['assetsigns_id'])
               : null,
         ];
      }

      return $result;
   }

   // ----------------------------------------------------------------------------- Accessoires

   /**
    * Accessoires du catalogue (issue #431) des fiches des entités actives : remis (attributions
    * envoyées ou signées), rendus (restitutions, lignes cochées « rendu ») et non rendus. Ils n'ont
    * pas de fiche dans GLPI : ils sont comptés à part du matériel.
    *
    * @return list<array{name: string, handed: int, returned: int, outstanding: int}>
    */
   public static function accessories(): array {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) || self::activeEntities() === []) {
         return [];
      }
      $handed = self::accessoryQuantities(Assetsign::TYPE_HANDOVER, Loan::ACTIVE_STATUSES);
      $returned = self::accessoryQuantities(Assetsign::TYPE_RETURN, AssetsignAccessory::COUNTED_RETURN_STATUSES, ['l.is_returned' => 1]);
      $names = self::names(Accessory::getTable(), array_keys($handed));
      $rows = [];
      foreach ($handed as $id => $quantity) {
         $back = min($quantity, $returned[$id] ?? 0);
         $rows[] = ['name' => $names[$id] ?? '#' . $id, 'handed' => $quantity, 'returned' => $back, 'outstanding' => $quantity - $back];
      }
      usort($rows, static fn (array $a, array $b): int => [$b['outstanding'], $a['name']] <=> [$a['outstanding'], $b['name']]);

      return $rows;
   }

   /**
    * @param list<int> $statuses
    * @param array<string, int> $extra
    * @return array<int, int> accessoire => quantité
    */
   private static function accessoryQuantities(int $type, array $statuses, array $extra = []): array {
      global $DB;

      $quantities = [];
      foreach ($DB->request([
         'SELECT'     => ['l.plugin_assetsign_accessories_id', 'SUM' => 'l.quantity AS quantity'],
         'FROM'       => AssetsignAccessory::getTable() . ' AS l',
         'INNER JOIN' => [Assetsign::getTable() . ' AS s' => ['ON' => ['s' => 'id', 'l' => 'plugin_assetsign_assetsigns_id']]],
         'WHERE'      => [
            's.entities_id' => self::activeEntities(),
            's.type'        => $type,
            's.status'      => $statuses,
            's.is_deleted'  => 0,
         ] + $extra,
         'GROUPBY'    => ['l.plugin_assetsign_accessories_id'],
      ]) as $row) {
         $quantities[(int) $row['plugin_assetsign_accessories_id']] = (int) $row['quantity'];
      }

      return $quantities;
   }

   // ------------------------------------------------------------------------------- Stock bas

   /**
    * Types en stock bas visibles par la personne, le plus vide d'abord.
    *
    * @return list<array<string, mixed>>
    */
   public static function lowStock(): array {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)) {
         return [];
      }
      $rows = [];
      foreach (StockThreshold::situation(true) as $row) {
         if ($row['low']) {
            $rows[] = $row + [
               'label'  => StockThreshold::label($row['itemtype'], $row['types_id']),
               'entity' => (string) \Dropdown::getDropdownName(Entity::getTable(), $row['entities_id']),
            ];
         }
      }
      usort($rows, static fn (array $a, array $b): int => [$a['stock'], $a['label']] <=> [$b['stock'], $b['label']]);

      return $rows;
   }

   // ------------------------------------------------------------------- Cartes du tableau de bord

   /** Nombre d'une carte du tableau de bord : zéro sans le droit de lecture d'AssetSign. */
   public static function cardNumber(string $category): int {
      return Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) ? self::counter()->total($category) : 0;
   }
}
