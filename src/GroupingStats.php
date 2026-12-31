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
use Entity;
use Infocom;
use Location;
use User;

/**
 * Issue #673 : lieux, personnes et matériel de chaque regroupement, avec la valeur du matériel.
 *
 * Un matériel compte une seule fois : dans le regroupement de son utilisateur, à défaut dans celui de son lieu
 * (héritage compris, GroupingAllocation::resolveLocations()), sinon dans « Sans regroupement ». Les règles de
 * comptage du matériel sont celles de « Quantités et stock » (StockCount) : types gérés, ni corbeille, ni
 * gabarit, ni matériel retiré du parc, et le droit de lecture de chaque type appliqué dans la requête.
 *
 * Tout nombre ne porte que sur ce que la personne connectée peut voir : entités données (déjà limitées à celles
 * de sa session), droit de lecture des lieux, des utilisateurs, des informations financières. Sans ce droit,
 * la colonne n'existe pas. Un regroupement que l'on ne voit pas n'est pas nommé : ce qu'il contient est compté
 * dans la ligne HIDDEN, pour que le total reste juste.
 *
 * Les montants sont additionnés par devise. Un matériel sans prix est compté à part, jamais à zéro.
 *
 * Les listes détaillées passent par le même parcours que les nombres : ils concordent. Le nombre de requêtes ne
 * dépend ni du nombre de regroupements, ni de lieux, ni de personnes, ni de matériels.
 *
 * @phpstan-type Cell array{locations: int, inherited: int, people: int, assets: int, unpriced: int, unvalued: int,
 *     amounts: array<string, float>, residuals: array<string, float>}
 * @phpstan-type Row array{id: int, name: string, path: string, depth: int, manager: int, comment: string,
 *     has_children: bool, own: Cell, total: Cell, types: array<string, array{own: Cell, total: Cell}>}
 * @phpstan-type Asset array{itemtype: class-string<CommonDBTM>, id: int, name: string, users_id: int, locations_id: int,
 *     entities_id: int, grouping: int, by_user: bool, price: float|null, residual: float|null}
 */
final class GroupingStats
{
   /** Sans regroupement. */
   public const NONE = 0;
   /** Regroupement d'une entité que la personne connectée n'affiche pas. */
   public const HIDDEN = -1;
   /** Toutes les lignes (ligne « Total »). */
   public const ALL = -2;

   public const LOCATIONS = 'locations';
   public const PEOPLE    = 'people';
   public const ASSETS    = 'assets';
   /** Matériel sans prix d'achat, puis sans valeur résiduelle connue. */
   public const UNPRICED  = 'unpriced';
   public const UNVALUED  = 'unvalued';

   public const EMPTY_CELL = [
      'locations' => 0, 'inherited' => 0, 'people' => 0, 'assets' => 0, 'unpriced' => 0, 'unvalued' => 0,
      'amounts' => [], 'residuals' => [],
   ];

   private readonly StockCount $counter;

   /** @var array<int, Config> configuration de chaque entité */
   private readonly array $configs;

   /** @var array<string, Config> une configuration par devise, pour écrire les montants */
   private array $currencies = [];

   /** @var array<int, array{name: string, path: string, depth: int, parent: int, manager: int, comment: string}>|null */
   private ?array $nodes = null;

   /** @var array<int, array{grouping: int, origin: int}>|null */
   private ?array $places = null;

   /** @param list<int> $entities entités comptées */
   public function __construct(private readonly array $entities, private readonly string $itemtype = '') {
      $this->counter = new StockCount($entities);
      $this->configs = $this->counter->configs();
      foreach ($this->configs as $config) {
         $this->currencies[$config->getCurrencySymbol()] ??= $config;
      }
   }

   public function showsLocations(): bool {
      return (bool) Location::canView();
   }

   public function showsPeople(): bool {
      return (bool) User::canView();
   }

   public function showsValue(): bool {
      return (bool) Infocom::canView();
   }

   /** Valeur résiduelle : même option que dans le passeport du matériel. */
   public function showsResidual(): bool {
      foreach ($this->showsValue() ? $this->configs : [] as $config) {
         if (!empty($config->fields['enable_residual_value'])) {
            return true;
         }
      }

      return false;
   }

   /** @return array<string, string> types de matériel comptés */
   public function itemtypes(): array {
      $labels = [];
      foreach ($this->counter->getItemtypes() as $itemtype) {
         $labels[$itemtype] = (string) $itemtype::getTypeName(2);
      }

      return $labels;
   }

   /** @return list<string> devises des entités comptées */
   public function currencies(): array {
      return array_map('strval', array_keys($this->currencies));
   }

   /**
    * Montants avec leur devise, un par devise.
    *
    * @param array<string, float> $amounts
    * @return list<string>
    */
   public function labels(array $amounts): array {
      $labels = [];
      foreach ($this->currencies as $symbol => $config) {
         if (isset($amounts[$symbol])) {
            $labels[] = $config->formatAmount($amounts[$symbol]);
         }
      }

      return $labels;
   }

   // --------------------------------------------------------------------------- Regroupements

   /**
    * Regroupements visibles, dans l'ordre de l'arbre. Un parent que l'on ne voit pas n'est pas nommé : son
    * enfant est alors au premier niveau.
    *
    * @return array<int, array{name: string, path: string, depth: int, parent: int, manager: int, comment: string}>
    */
   private function nodes(): array {
      global $DB;

      if ($this->nodes !== null) {
         return $this->nodes;
      }
      $found = [];
      $table = Grouping::getTable();
      foreach ($DB->request([
         'SELECT' => ['id', 'name', 'comment', 'users_id', GroupingAllocation::FIELD],
         'FROM'   => $table,
         'WHERE'  => [getEntitiesRestrictCriteria($table, '', '', true)],
      ]) as $row) {
         $found[(int) $row['id']] = $row;
      }
      uasort($found, static fn (array $a, array $b): int => [strnatcasecmp((string) $a['name'], (string) $b['name']), $a['id']] <=> [0, $b['id']]);
      $children = [];
      foreach ($found as $id => $row) {
         $parent = (int) $row[GroupingAllocation::FIELD];
         $children[isset($found[$parent]) ? $parent : 0][] = $id;
      }
      $this->nodes = [];
      $stack = array_reverse($children[0] ?? []);
      while ($stack !== []) {
         $id = array_pop($stack);
         $row = $found[$id];
         $parent = $this->nodes[(int) $row[GroupingAllocation::FIELD]] ?? null;
         $this->nodes[$id] = [
            'name'    => (string) $row['name'],
            'path'    => ($parent === null ? '' : $parent['path'] . ' > ') . $row['name'],
            'depth'   => $parent === null ? 0 : $parent['depth'] + 1,
            'parent'  => $parent === null ? 0 : (int) $row[GroupingAllocation::FIELD],
            'manager' => (int) $row['users_id'],
            'comment' => (string) $row['comment'],
         ];
         array_push($stack, ...array_reverse($children[$id] ?? []));
      }

      return $this->nodes;
   }

   /** Ligne où compter : regroupement visible, HIDDEN ou NONE. */
   private function place(int $groupingId): int {
      return $groupingId === self::NONE || isset($this->nodes()[$groupingId]) ? $groupingId : self::HIDDEN;
   }

   /** Libellé d'une ligne, null si elle n'existe pas ou ne se voit pas. */
   public function label(int $groupingId): ?string {
      return match ($groupingId) {
         self::NONE   => __('Sans regroupement', 'assetsign'),
         self::HIDDEN => __('Regroupement d\'une entité que vous n\'affichez pas', 'assetsign'),
         self::ALL    => __('Total', 'assetsign'),
         default      => $this->nodes()[$groupingId]['path'] ?? null,
      };
   }

   /** @return array<int, true>|null lignes retenues par une liste ; null pour toutes */
   private function scope(int $groupingId, bool $children): ?array {
      if ($groupingId === self::ALL) {
         return null;
      }
      $scope = [$groupingId => true];
      // Un parent est toujours avant ses enfants dans l'ordre de l'arbre.
      foreach ($children ? $this->nodes() : [] as $id => $node) {
         if (isset($scope[$node['parent']]) && $node['parent'] > 0) {
            $scope[$id] = true;
         }
      }

      return $scope;
   }

   // --------------------------------------------------------------------------------- Calcul

   /**
    * Une ligne par regroupement visible, puis « Sans regroupement » et, s'il y a lieu, HIDDEN.
    *
    * @return list<Row>
    */
   public function rows(): array {
      $own = [];
      $types = [];
      foreach ($this->locations() ?? [] as $location) {
         $own[$location['grouping']] ??= self::EMPTY_CELL;
         $own[$location['grouping']]['locations']++;
         $own[$location['grouping']]['inherited'] += $location['origin'] !== $location['id'] && $location['origin'] > 0 ? 1 : 0;
      }
      foreach ($this->people() ?? [] as $person) {
         $own[$person['grouping']] ??= self::EMPTY_CELL;
         $own[$person['grouping']]['people']++;
      }
      foreach ($this->assets() as $asset) {
         $cell = $types[$asset['grouping']][$asset['itemtype']] ?? self::EMPTY_CELL;
         $types[$asset['grouping']][$asset['itemtype']] = $this->count($cell, $asset);
      }
      $rows = [];
      foreach ($this->nodes() as $id => $node) {
         $rows[$id] = $this->row($id, $node, $own[$id] ?? self::EMPTY_CELL, $types[$id] ?? []);
      }
      // Du plus profond vers la racine : chaque total rejoint celui de son parent.
      foreach (array_reverse(array_keys($rows)) as $id) {
         $parent = $this->nodes()[$id]['parent'];
         if ($parent === 0) {
            continue;
         }
         $rows[$parent]['has_children'] = true;
         $rows[$parent]['total'] = self::sum($rows[$parent]['total'], $rows[$id]['total']);
         foreach ($rows[$id]['types'] as $itemtype => $cells) {
            $current = $rows[$parent]['types'][$itemtype] ?? ['own' => self::EMPTY_CELL, 'total' => self::EMPTY_CELL];
            $rows[$parent]['types'][$itemtype] = ['own' => $current['own'], 'total' => self::sum($current['total'], $cells['total'])];
         }
      }
      foreach ([self::NONE, self::HIDDEN] as $id) {
         if ($id === self::NONE || isset($own[$id]) || isset($types[$id])) {
            $label = (string) $this->label($id);
            $rows[$id] = $this->row(
               $id,
               ['name' => $label, 'path' => $label, 'depth' => 0, 'parent' => 0, 'manager' => 0, 'comment' => ''],
               $own[$id] ?? self::EMPTY_CELL,
               $types[$id] ?? []
            );
         }
      }

      return array_values($rows);
   }

   /**
    * @param array{name: string, path: string, depth: int, parent: int, manager: int, comment: string} $node
    * @param Cell $own lieux et personnes
    * @param array<string, Cell> $types matériel par type
    * @return Row
    */
   private function row(int $id, array $node, array $own, array $types): array {
      $byType = [];
      foreach ($types as $itemtype => $cell) {
         $own = self::sum($own, $cell);
         $byType[$itemtype] = ['own' => $cell, 'total' => $cell];
      }

      return [
         'id' => $id, 'name' => $node['name'], 'path' => $node['path'], 'depth' => $node['depth'], 'manager' => $node['manager'],
         'comment' => $node['comment'], 'has_children' => false, 'own' => $own, 'total' => $own, 'types' => $byType,
      ];
   }

   /**
    * Total de toutes les lignes, chacune comptée une fois.
    *
    * @param list<Row> $rows
    * @return Cell
    */
   public static function grandTotal(array $rows): array {
      return array_reduce(array_column($rows, 'own'), self::sum(...), self::EMPTY_CELL);
   }

   /**
    * @param Cell $a
    * @param Cell $b
    * @return Cell
    */
   public static function sum(array $a, array $b): array {
      foreach (['locations', 'inherited', 'people', 'assets', 'unpriced', 'unvalued'] as $key) {
         $a[$key] += $b[$key];
      }
      foreach (['amounts', 'residuals'] as $key) {
         foreach ($b[$key] as $symbol => $amount) {
            $a[$key][$symbol] = ($a[$key][$symbol] ?? 0.0) + $amount;
         }
      }

      return $a;
   }

   /**
    * @param Cell $cell
    * @param Asset $asset
    * @return Cell
    */
   private function count(array $cell, array $asset): array {
      $symbol = $this->configs[$asset['entities_id']]->getCurrencySymbol();
      $cell['assets']++;
      foreach (['price' => ['amounts', 'unpriced'], 'residual' => ['residuals', 'unvalued']] as $value => [$sum, $missing]) {
         if ($asset[$value] === null) {
            $cell[$missing]++;
         } else {
            $cell[$sum][$symbol] = ($cell[$sum][$symbol] ?? 0.0) + $asset[$value];
         }
      }

      return $cell;
   }

   // -------------------------------------------------------------------------------- Lecture

   /** @return array<int, array{grouping: int, origin: int}> regroupement de chaque lieu de GLPI */
   private function places(): array {
      global $DB;

      if ($this->places === null) {
         $parents = [];
         foreach ($DB->request(['SELECT' => ['id', 'locations_id'], 'FROM' => Location::getTable()]) as $row) {
            $parents[(int) $row['id']] = (int) $row['locations_id'];
         }
         $this->places = GroupingAllocation::resolveLocations($parents, GroupingAllocation::chosen(Location::class));
      }

      return $this->places;
   }

   /**
    * Lieux des entités comptées, et lieux partagés par une entité parente.
    *
    * @return list<array{id: int, name: string, entities_id: int, grouping: int, origin: int}>|null null sans le droit
    */
   private function locations(): ?array {
      global $DB;

      if (!$this->showsLocations()) {
         return null;
      }
      $table = Location::getTable();
      $locations = [];
      foreach ($this->entities === [] ? [] : $DB->request([
         'SELECT' => ['id', 'completename', 'entities_id'],
         'FROM'   => $table,
         'WHERE'  => [getEntitiesRestrictCriteria($table, '', $this->entities, true)],
      ]) as $row) {
         $id = (int) $row['id'];
         $place = $this->places()[$id] ?? ['grouping' => 0, 'origin' => 0];
         $locations[] = [
            'id' => $id, 'name' => (string) $row['completename'], 'entities_id' => (int) $row['entities_id'],
            'grouping' => $this->place($place['grouping']), 'origin' => $place['origin'],
         ];
      }

      return $locations;
   }

   /**
    * Comptes actifs habilités dans les entités comptées, une fois chacun.
    *
    * @return list<array{id: int, name: string, grouping: int}>|null null sans le droit
    */
   private function people(): ?array {
      global $DB;

      if (!$this->showsPeople()) {
         return null;
      }
      $people = [];
      $chosen = GroupingAllocation::chosen(User::class);
      $columns = ['SELECT' => ['glpi_users.id', 'glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname']];
      foreach ($this->entities === [] ? [] : $DB->request($columns + Campaign::memberCriteria($this->entities)) as $row) {
         $people[] = [
            'id'       => (int) $row['id'],
            'name'     => (string) formatUserName(0, $row['name'], $row['realname'], $row['firstname']),
            'grouping' => $this->place($chosen[(int) $row['id']] ?? 0),
         ];
      }

      return $people;
   }

   /** @return \Generator<int, Asset> matériel compté, un par un */
   private function assets(): \Generator {
      global $DB;

      $chosen = GroupingAllocation::chosen(User::class);
      $places = $this->places();
      foreach ($this->counter->getItemtypes() as $itemtype) {
         $where = $this->itemtype === '' || $this->itemtype === $itemtype ? $this->counter->where($itemtype, StockCount::ANY) : null;
         if ($where === null) {
            continue;
         }
         foreach ($DB->request($this->assetQuery($itemtype) + ['WHERE' => $where]) as $row) {
            $byUser = $this->place($chosen[(int) $row['users_id']] ?? 0);
            $locationId = (int) ($row['locations_id'] ?? 0);
            $id = (int) $row['id'];
            yield [
               'itemtype'     => $itemtype,
               'id'           => $id,
               'name'         => (string) $row['name'] !== '' ? (string) $row['name'] : '#' . $id,
               'users_id'     => (int) $row['users_id'],
               'locations_id' => $locationId,
               'entities_id'  => (int) $row['entities_id'],
               'grouping'     => $byUser !== self::NONE ? $byUser : $this->place($places[$locationId]['grouping'] ?? 0),
               'by_user'      => $byUser !== self::NONE,
            ] + $this->values($row);
         }
      }
   }

   /**
    * @param class-string<CommonDBTM> $itemtype
    * @return array<string, mixed>
    */
   private function assetQuery(string $itemtype): array {
      $table = $itemtype::getTable();
      $query = ['SELECT' => ["$table.id", "$table.name", "$table.users_id", "$table.entities_id"], 'FROM' => $table];
      if ((new $itemtype())->isField('locations_id')) {
         $query['SELECT'][] = "$table.locations_id";
      }
      $joins = [];
      if ($this->showsValue() && Infocom::canApplyOn($itemtype)) {
         $joins[Infocom::getTable()] = ['value', 'buy_date'];
      }
      if ($this->showsResidual()) {
         $joins[ResidualValue::getTable()] = ['manual_value'];
      }
      foreach ($joins as $joined => $columns) {
         $query['LEFT JOIN'][$joined] = ['ON' => [$joined => 'items_id', $table => 'id', ['AND' => ["$joined.itemtype" => $itemtype]]]];
         array_push($query['SELECT'], ...array_map(static fn (string $column): string => "$joined.$column", $columns));
      }

      return $query;
   }

   /**
    * @param array<string, mixed> $row
    * @return array{price: float|null, residual: float|null}
    */
   private function values(array $row): array {
      $price = (float) ($row['value'] ?? 0);
      $config = $this->configs[(int) $row['entities_id']]->fields;

      return [
         'price'    => $price > 0 ? $price : null,
         'residual' => empty($config['enable_residual_value']) ? null : ResidualValue::compute(
            isset($row['manual_value']) ? (float) $row['manual_value'] : null,
            $row['buy_date'] ?? null,
            $price,
            (int) $config['residual_value_duration_months']
         ),
      ];
   }

   // --------------------------------------------------------------------------------- Listes

   /**
    * Éléments comptés dans un nombre. Null si la demande n'est pas valable ou pas permise.
    *
    * @return array{title: string, count: int, rows: list<array<string, mixed>>}|null
    */
   public function items(string $kind, int $groupingId, bool $children, int $start, int $limit): ?array {
      $label = $this->label($groupingId);
      $titles = [
         self::LOCATIONS => Location::getTypeName(2),
         self::PEOPLE    => __('Personnes', 'assetsign'),
         self::ASSETS    => $this->itemtypes()[$this->itemtype] ?? __('Matériels', 'assetsign'),
      ] + ($this->showsValue() ? [self::UNPRICED => __('Matériels sans prix d\'achat', 'assetsign')] : [])
        + ($this->showsResidual() ? [self::UNVALUED => __('Matériels sans valeur résiduelle connue', 'assetsign')] : []);
      $found = match ($kind) {
         self::LOCATIONS => $this->locations(),
         self::PEOPLE    => $this->people(),
         default         => $this->assets(),
      };
      if ($label === null || !isset($titles[$kind]) || $found === null) {
         return null;
      }
      $scope = $this->scope($groupingId, $children);
      $missing = [self::UNPRICED => 'price', self::UNVALUED => 'residual'][$kind] ?? null;
      $kept = [];
      foreach ($found as $item) {
         if (($scope === null || isset($scope[$item['grouping']])) && ($missing === null || ($item[$missing] ?? null) === null)) {
            $kept[] = $item;
         }
      }
      usort($kept, static fn (array $a, array $b): int => [strnatcasecmp($a['name'], $b['name']), $a['id']] <=> [0, $b['id']]);
      $page = array_slice($kept, $start, $limit);

      return [
         'title' => $titles[$kind] . ' : ' . $label,
         'count' => count($kept),
         'rows'  => match ($kind) {
            self::LOCATIONS => $this->locationLines($page),
            self::PEOPLE    => $this->peopleLines($page),
            default         => $this->assetLines($page),
         },
      ];
   }

   /**
    * @param list<array<string, mixed>> $page
    * @return list<array<string, mixed>>
    */
   private function locationLines(array $page): array {
      $origins = self::names(Location::getTable(), array_column($page, 'origin'));
      $entities = self::names(Entity::getTable(), array_column($page, 'entities_id'));

      return array_map(fn (array $item): array => [
         'name'     => $item['name'],
         'url'      => Location::getFormURLWithID($item['id']),
         'grouping' => $this->label($item['grouping']),
         'entity'   => $entities[$item['entities_id']] ?? '',
         'origin'   => $item['origin'] > 0 && $item['origin'] !== $item['id'] ? ($origins[$item['origin']] ?? '') : '',
      ], $page);
   }

   /**
    * @param list<array<string, mixed>> $page
    * @return list<array<string, mixed>>
    */
   private function peopleLines(array $page): array {
      return array_map(fn (array $item): array => [
         'name'     => $item['name'],
         'url'      => User::getFormURLWithID($item['id']),
         'grouping' => $this->label($item['grouping']),
      ], $page);
   }

   /**
    * @param list<array<string, mixed>> $page
    * @return list<array<string, mixed>>
    */
   private function assetLines(array $page): array {
      $locations = self::names(Location::getTable(), array_column($page, 'locations_id'));
      $entities = self::names(Entity::getTable(), array_column($page, 'entities_id'));
      $users = EquipmentExemption::userNames(array_filter(array_column($page, 'users_id')));

      return array_map(function (array $item) use ($locations, $entities, $users): array {
         $itemtype = $item['itemtype'];
         $config = $this->configs[$item['entities_id']];

         return [
            'name'     => $item['name'],
            'url'      => (new $itemtype())->can($item['id'], READ) ? $itemtype::getFormURLWithID($item['id']) : '',
            'type'     => $itemtype::getTypeName(1),
            'grouping' => $this->label($item['grouping']),
            'reason'   => match (true) {
               $item['grouping'] === self::NONE => '',
               $item['by_user']                 => __('par son utilisateur', 'assetsign'),
               default                          => __('par son lieu', 'assetsign'),
            },
            'user'     => $users[$item['users_id']] ?? '',
            'location' => $locations[$item['locations_id']] ?? '',
            'entity'   => $entities[$item['entities_id']] ?? '',
            'price'    => $item['price'] === null ? '' : $config->formatAmount($item['price']),
            'residual' => $item['residual'] === null ? '' : $config->formatAmount($item['residual']),
         ];
      }, $page);
   }

   /**
    * Noms complets, en une requête.
    *
    * @param list<int> $ids
    * @return array<int, string>
    */
   public static function names(string $table, array $ids): array {
      global $DB;

      $names = [];
      foreach ($ids === [] ? [] : $DB->request(['SELECT' => ['id', 'completename'], 'FROM' => $table, 'WHERE' => ['id' => array_unique($ids)]]) as $row) {
         $names[(int) $row['id']] = (string) $row['completename'];
      }

      return $names;
   }
}
