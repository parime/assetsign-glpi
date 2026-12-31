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
use DBmysql;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;

/**
 * Issue #554 : comptage du matériel géré par AssetSign, par type (modèle en option) et par lieu ou
 * entité. Tout est compté en base (COUNT et GROUP BY), jamais matériel par matériel.
 *
 * Chaque matériel est compté dans une seule colonne, la première qui convient :
 * 1. en réparation : son État est un de ceux réglés comme « en réparation »
 *    (Config::stock_repair_states) ;
 * 2. en prêt : une attribution avec une date de retour est en cours et non rendue (même règle que
 *    Loan::isReturned(), appliquée en une requête), comme matériel principal ou remis avec lui ;
 * 3. en stock : son État est un des « Statuts considérés comme en stock » (issue #206) ou, si aucun
 *    n'est réglé, il n'a pas d'utilisateur ;
 * 4. attribué : il a un utilisateur ;
 * 5. autre : ni l'un ni l'autre.
 * La corbeille, les gabarits et les matériels retirés du parc (Config::getRetiredStates()) ne sont
 * jamais comptés.
 *
 * Le périmètre (entités) est toujours donné par l'appelant : entités actives de la session pour les
 * écrans, entité du seuil et ses sous-entités pour la tâche planifiée. Avec $checkRights, le droit
 * de lecture de chaque type de matériel est appliqué dans la requête (tout, attribués ou possédés).
 */
final class StockCount
{
   public const STOCK    = 'stock';
   public const ASSIGNED = 'assigned';
   public const LOAN     = 'loan';
   public const OVERDUE  = 'overdue';
   public const REPAIR   = 'repair';
   public const OTHER    = 'other';
   /** Issue #673 : tout le matériel compté, quelle que soit sa colonne. */
   public const ANY      = 'any';

   /** Colonnes exclusives : leur somme est le total. OVERDUE est une part de LOAN. */
   public const CATEGORIES = [self::STOCK, self::ASSIGNED, self::LOAN, self::REPAIR, self::OTHER];

   public const GROUP_LOCATION = 'location';
   public const GROUP_ENTITY   = 'entity';

   /** @var list<array{config: Config, entities: list<int>}> entités groupées par configuration */
   private array $groups;

   /**
    * @param list<int> $entities
    */
   public function __construct(array $entities, private readonly bool $checkRights = true) {
      $this->groups = self::groupByConfig($entities);
   }

   /**
    * Entités regroupées par configuration effective (la leur, sinon celle de l'ancêtre le plus
    * proche, comme Config::getForEntity()), sans requête par entité.
    *
    * @param list<int> $entities
    * @return list<array{config: Config, entities: list<int>}>
    */
   public static function groupByConfig(array $entities): array {
      global $DB;

      if ($entities === []) {
         return [];
      }
      $owners = [];
      foreach ($DB->request(['SELECT' => ['entities_id'], 'FROM' => Config::getTable()]) as $row) {
         $owners[(int) $row['entities_id']] = true;
      }
      $parents = [];
      foreach ($DB->request(['SELECT' => ['id', 'entities_id'], 'FROM' => 'glpi_entities']) as $row) {
         $parents[(int) $row['id']] = $row['entities_id'] === null ? -1 : (int) $row['entities_id'];
      }
      $byOwner = [];
      foreach (array_unique(array_map('intval', $entities)) as $entity) {
         $owner = $entity;
         $seen = [];
         while (!isset($owners[$owner]) && ($parents[$owner] ?? -1) >= 0 && !isset($seen[$owner])) {
            $seen[$owner] = true;
            $owner = $parents[$owner];
         }
         $byOwner[$owner][] = $entity;
      }
      $groups = [];
      foreach ($byOwner as $owner => $members) {
         $groups[] = ['config' => Config::getForEntity($owner), 'entities' => $members];
      }

      return $groups;
   }

   /** @return array<int, Config> configuration de chaque entité du périmètre */
   public function configs(): array {
      $configs = [];
      foreach ($this->groups as $group) {
         $configs += array_fill_keys($group['entities'], $group['config']);
      }

      return $configs;
   }

   /**
    * Types de matériel comptés : gérés par AssetSign dans au moins une des entités, avec un champ
    * Utilisateur, et lisibles par la personne.
    *
    * @return list<class-string<CommonDBTM>>
    */
   public function getItemtypes(): array {
      $itemtypes = [];
      foreach (Config::getAllManageableItemtypes() as $itemtype) {
         if (!is_a($itemtype, CommonDBTM::class, true)
            || ($this->checkRights && !(bool) $itemtype::canView())
            || !(new $itemtype())->isField('users_id')
         ) {
            continue;
         }
         foreach ($this->groups as $group) {
            if (in_array($itemtype, $group['config']->getManagedItemtypes(), true)) {
               $itemtypes[] = $itemtype;
               break;
            }
         }
      }

      return $itemtypes;
   }

   /**
    * Critères de la requête qui sélectionne les matériels d'une colonne, ou null si aucun ne peut
    * convenir. Les mêmes servent au comptage et à la liste détaillée : les nombres concordent.
    *
    * @param class-string<CommonDBTM> $itemtype
    * @return array<int|string, mixed>|null
    */
   public function where(string $itemtype, string $category): ?array {
      $item = new $itemtype();
      $table = $itemtype::getTable();
      $perGroup = [];
      foreach ($this->groups as $group) {
         if (!in_array($itemtype, $group['config']->getManagedItemtypes(), true)) {
            continue;
         }
         $criteria = self::categoryCriteria($item, $category, $group['config']);
         if ($criteria !== null) {
            $perGroup[] = array_merge([["$table.entities_id" => $group['entities']]], $criteria);
         }
      }
      if ($perGroup === []) {
         return null;
      }
      $where = [['OR' => $perGroup]];
      foreach (['is_deleted', 'is_template'] as $flag) {
         if ($item->isField($flag)) {
            $where[] = ["$table.$flag" => 0];
         }
      }
      // Actifs personnalisés : tous dans la même table, distingués par leur définition.
      $system = $itemtype::getSystemSQLCriteria($table);
      if ($system !== []) {
         $where[] = $system;
      }
      if ($this->checkRights && method_exists($itemtype, 'getAssignableVisiblityCriteria')) {
         $where[] = $itemtype::getAssignableVisiblityCriteria();
      }

      return $where;
   }

   /**
    * @return list<array<int|string, mixed>>|null
    */
   private static function categoryCriteria(CommonDBTM $item, string $category, Config $config): ?array {
      $table = $item::getTable();
      $hasState = $item->isField('states_id');
      $stock = $hasState ? $config->getStockStates() : [];
      $repair = $hasState ? $config->getRepairStates() : [];
      $retired = $hasState ? $config->getRetiredStates() : [];

      $criteria = $retired !== [] ? [['NOT' => ["$table.states_id" => $retired]]] : [];
      if ($category === self::ANY) {
         return $criteria;
      }
      if ($category === self::REPAIR) {
         return $repair === [] ? null : [...$criteria, ["$table.states_id" => $repair]];
      }
      if ($repair !== []) {
         $criteria[] = ['NOT' => ["$table.states_id" => $repair]];
      }

      $loaned = self::loanedCriteria($item, $category === self::OVERDUE);
      if ($category === self::LOAN || $category === self::OVERDUE) {
         return [...$criteria, $loaned];
      }
      $criteria[] = ['NOT' => $loaned];

      $available = $stock !== [] ? ["$table.states_id" => $stock] : ["$table.users_id" => 0];
      if ($category === self::STOCK) {
         return [...$criteria, $available];
      }
      $criteria[] = ['NOT' => $available];
      if ($category === self::ASSIGNED) {
         return [...$criteria, ["$table.users_id" => ['>', 0]]];
      }

      // Sans statut « en stock » réglé, un matériel sans utilisateur est en stock : rien d'autre.
      return $stock === [] ? null : [...$criteria, ["$table.users_id" => 0]];
   }

   /**
    * Matériels d'un type en prêt : ceux des attributions avec une date de retour, non rendus.
    *
    * @return array<string, mixed>
    */
   private static function loanedCriteria(CommonDBTM $item, bool $overdueOnly): array {
      $table = $item::getTable();

      return ['OR' => [
         ["$table.id" => new QuerySubQuery(['SELECT' => ['s.items_id']] + self::loanQuery($item, $overdueOnly))],
         ["$table.id" => new QuerySubQuery(['SELECT' => ['i.items_id']] + self::handedLoanQuery($item, $overdueOnly))],
      ]];
   }

   /**
    * @return array<int|string, mixed>
    */
   private static function activeLoan(CommonDBTM $item, bool $overdueOnly): array {
      $where = [
         's.type'       => Assetsign::TYPE_HANDOVER,
         's.status'     => Loan::ACTIVE_STATUSES,
         's.is_deleted' => 0,
         ['NOT' => ['s.loan_until' => null]],
         // Rendu dès que le matériel n'est plus affecté à l'emprunteur (bénéficiaire interne).
         ['OR' => [
            ['NOT' => ['s.beneficiary_type' => Assetsign::BENEFICIARY_INTERNAL]],
            ['a.users_id' => self::column('s.users_id')],
         ]],
      ];
      if ($overdueOnly) {
         $where[] = ['s.loan_until' => ['<', date('Y-m-d')]];
      }

      return $where;
   }

   /** Restitution signée d'un matériel après le prêt $loan (alias de table). */
   private static function returnedAfter(string $return, string $loan): array {
      return [
         "$return.type"          => Assetsign::TYPE_RETURN,
         "$return.status"        => [...Assetsign::STATUSES_SIGNED, Assetsign::STATUS_COMPLETED_NO_SIGNATURE],
         "$return.is_deleted"    => 0,
         "$return.date_creation" => ['>=', self::column("$loan.date_creation")],
      ];
   }

   /**
    * Prêts dont le matériel est l'objet principal de la fiche (s : fiche, a : matériel).
    *
    * @return array<string, mixed>
    */
   private static function loanQuery(CommonDBTM $item, bool $overdueOnly): array {
      $sheets = Assetsign::getTable();

      return [
         'FROM'       => "$sheets AS s",
         'INNER JOIN' => [$item::getTable() . ' AS a' => ['ON' => ['a' => 'id', 's' => 'items_id']]],
         'LEFT JOIN'  => ["$sheets AS r" => ['ON' => [
            'r' => 'items_id',
            's' => 'items_id',
            ['AND' => ['r.itemtype' => $item::class] + self::returnedAfter('r', 's')],
         ]]],
         'WHERE'      => ['s.itemtype' => $item::class, 'r.id' => null] + self::activeLoan($item, $overdueOnly),
      ];
   }

   /**
    * Prêts dont le matériel a été remis avec l'objet principal (i : ligne de la fiche s).
    *
    * @return array<string, mixed>
    */
   private static function handedLoanQuery(CommonDBTM $item, bool $overdueOnly): array {
      $sheets = Assetsign::getTable();
      $lines = AssetsignItem::getTable();
      $returnedLines = new QuerySubQuery([
         'SELECT'     => ['l.id'],
         'FROM'       => "$lines AS l",
         'INNER JOIN' => [
            "$sheets AS ls" => ['ON' => ['ls' => 'id', 'l' => 'plugin_assetsign_assetsigns_id']],
            "$lines AS b"   => ['ON' => ['b' => 'items_id', 'l' => 'items_id', ['AND' => ['b.itemtype' => $item::class]]]],
            "$sheets AS bs" => ['ON' => ['bs' => 'id', 'b' => 'plugin_assetsign_assetsigns_id']],
         ],
         'WHERE'      => [
            'l.itemtype' => $item::class,
            ['NOT' => ['b.return_state' => AssetsignItem::RETURN_MISSING]],
         ] + self::returnedAfter('bs', 'ls'),
      ]);

      return [
         'FROM'       => "$lines AS i",
         'INNER JOIN' => [
            "$sheets AS s"               => ['ON' => ['s' => 'id', 'i' => 'plugin_assetsign_assetsigns_id']],
            $item::getTable() . ' AS a' => ['ON' => ['a' => 'id', 'i' => 'items_id']],
         ],
         'LEFT JOIN'  => ["$sheets AS r" => ['ON' => [
            'r' => 'items_id',
            'i' => 'items_id',
            ['AND' => ['r.itemtype' => $item::class] + self::returnedAfter('r', 's')],
         ]]],
         // array_merge et non « + » : les deux tableaux ont des clés numériques.
         'WHERE'      => array_merge(
            ['i.itemtype' => $item::class, 'r.id' => null, ['NOT' => ['i.id' => $returnedLines]]],
            self::activeLoan($item, $overdueOnly)
         ),
      ];
   }

   private static function column(string $name): QueryExpression {
      return new QueryExpression(DBmysql::quoteName($name));
   }

   /**
    * Prêt en cours de chaque matériel donné : date de retour la plus proche et fiche.
    *
    * @param class-string<CommonDBTM> $itemtype
    * @param list<int> $itemIds
    * @return array<int, array{until: string, assetsigns_id: int}>
    */
   public static function loansOf(string $itemtype, array $itemIds): array {
      global $DB;

      if ($itemIds === []) {
         return [];
      }
      $item = new $itemtype();
      $loans = [];
      foreach (['s' => self::loanQuery($item, false), 'i' => self::handedLoanQuery($item, false)] as $alias => $query) {
         $query['WHERE'][] = ["$alias.items_id" => $itemIds];
         foreach ($DB->request(['SELECT' => ["$alias.items_id", 's.id', 's.loan_until']] + $query) as $row) {
            $id = (int) $row['items_id'];
            if (!isset($loans[$id]) || (string) $row['loan_until'] < $loans[$id]['until']) {
               $loans[$id] = ['until' => (string) $row['loan_until'], 'assetsigns_id' => (int) $row['id']];
            }
         }
      }

      return $loans;
   }

   /**
    * Nombre de matériels d'une colonne, tous types et lieux confondus (cartes du tableau de bord).
    */
   public function total(string $category): int {
      global $DB;

      $total = 0;
      foreach ($this->getItemtypes() as $itemtype) {
         $where = $this->where($itemtype, $category);
         if ($where !== null) {
            $total += (int) $DB->request(['COUNT' => 'nb', 'FROM' => $itemtype::getTable(), 'WHERE' => $where])->current()['nb'];
         }
      }

      return $total;
   }

   /**
    * Matériels en stock d'un type GLPI (Ordinateur, Périphérique...), par type précis (Souris...).
    *
    * @param class-string<CommonDBTM> $itemtype
    * @return array<int, int> identifiant du type précis => quantité
    */
   public function stockByType(string $itemtype): array {
      $quantities = [];
      foreach ($this->countBy($itemtype, self::STOCK, array_filter(['types_id' => (new $itemtype())->getTypeForeignKeyField()])) as $row) {
         $quantities[(int) ($row['types_id'] ?? 0)] = (int) $row['nb'];
      }

      return $quantities;
   }

   /**
    * @param class-string<CommonDBTM> $itemtype
    * @param array<string, string> $dimensions alias => champ du matériel
    * @return iterable<array<string, mixed>>
    */
   private function countBy(string $itemtype, string $category, array $dimensions): iterable {
      global $DB;

      $where = $this->where($itemtype, $category);
      if ($where === null) {
         return [];
      }
      $table = $itemtype::getTable();
      $query = [
         'SELECT' => ['COUNT' => "$table.id AS nb"],
         'FROM'   => $table,
         'WHERE'  => $where,
      ];
      foreach ($dimensions as $alias => $field) {
         $query['SELECT'][] = "$table.$field AS $alias";
         $query['GROUPBY'][] = "$table.$field";
      }

      return $DB->request($query);
   }

   /**
    * Quantités de chaque colonne, une ligne par type de matériel (et modèle), et par lieu ou entité.
    *
    * @return list<array<string, int|string>> itemtype, types_id, models_id, group_id, une clé par
    *     colonne (CATEGORIES et OVERDUE) et total
    */
   public function rows(string $groupBy, bool $withModels, ?string $onlyItemtype = null): array {
      $rows = [];
      foreach ($this->getItemtypes() as $itemtype) {
         if ($onlyItemtype !== null && $itemtype !== $onlyItemtype) {
            continue;
         }
         $dimensions = self::dimensions($itemtype, $groupBy, $withModels);
         foreach ([...self::CATEGORIES, self::OVERDUE] as $category) {
            foreach ($this->countBy($itemtype, $category, $dimensions) as $row) {
               $ids = [
                  'types_id'  => (int) ($row['types_id'] ?? 0),
                  'models_id' => (int) ($row['models_id'] ?? 0),
                  'group_id'  => (int) ($row['group_id'] ?? 0),
               ];
               $key = $itemtype . ':' . implode(':', $ids);
               $rows[$key] ??= ['itemtype' => $itemtype] + $ids
                  + array_fill_keys([...self::CATEGORIES, self::OVERDUE, 'total'], 0);
               $rows[$key][$category] += (int) $row['nb'];
               if ($category !== self::OVERDUE) {
                  $rows[$key]['total'] += (int) $row['nb'];
               }
            }
         }
      }

      return array_values($rows);
   }

   /**
    * Champs du matériel selon lesquels compter ; un type sans lieu, type ou modèle n'a pas ce champ.
    *
    * @param class-string<CommonDBTM> $itemtype
    * @return array<string, string>
    */
   public static function dimensions(string $itemtype, string $groupBy, bool $withModels): array {
      $item = new $itemtype();
      $group = $groupBy === self::GROUP_ENTITY ? 'entities_id' : 'locations_id';

      return array_filter([
         'types_id'  => $item->getTypeForeignKeyField(),
         'models_id' => $withModels ? $item->getModelForeignKeyField() : null,
         'group_id'  => $item->isField($group) ? $group : null,
      ]);
   }
}
