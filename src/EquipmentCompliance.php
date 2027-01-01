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
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Location;
use Session;
use User;

/**
 * Issue #611 : compare le matériel des personnes, ou des lieux, au profil de dotation choisi pour eux.
 *
 * Matériel d'une personne : ce dont elle est l'utilisateur dans GLPI (`users_id`). Matériel d'un lieu : ce
 * qui est placé exactement dans ce lieu (`locations_id`), sans utilisateur, sauf si le profil le demande
 * (`count_assigned`). Corbeille, gabarits et statuts sortis du parc (Config::getRetiredStates()) exclus.
 * Un type absent du profil ne compte, en surplus, que s'il est géré par AssetSign dans l'entité du matériel.
 *
 * Tout le matériel est compté, même hors des droits de la personne connectée : sinon un ordinateur d'une
 * autre entité serait déclaré manquant. Il n'est alors jamais nommé, et `hidden` le signale.
 *
 * Issue #652 : une dérogation en cours donne « Conforme (avec exception) » ; ce qui manque et ce qui est en
 * trop restent dans la ligne. C'est le seul calcul : page, compteurs, export, onglet et libre-service.
 *
 * Issue #695 : pour un lieu, les personnes qui y sont affectées dans GLPI et l'écart avec le nombre que prévoit
 * le profil. Comme le matériel, une personne que l'on ne peut pas lire est comptée, jamais nommée. L'écart est
 * à part : le résultat reste celui du matériel.
 *
 * Le nombre de requêtes ne dépend pas du nombre de personnes, de lieux ni de matériels.
 *
 * @phpstan-type Item array{itemtype: string, types_id: int, id: int, name: string, visible: bool}
 * @phpstan-type People array{visible: list<array{id: int, name: string}>, hidden: int, total: int, expected: int|null, gap: int}
 * @phpstan-type Row array{id: int, name: string, login: string, sort: string, profile_id: int, profile: string,
 *     note: string, status: string, lines: list<array<string, mixed>>, missing: list<array<string, mixed>>,
 *     surplus: list<array<string, mixed>>, items: list<Item>, hidden: int,
 *     exemption: array<string, mixed>|null, exemption_max: int, people: People}
 */
final class EquipmentCompliance
{
   public const OK      = 'ok';
   /** Dérogation en cours : conforme, distinct du conforme simple. */
   public const EXEMPT  = 'exempt';
   public const MISSING = 'missing';
   public const SURPLUS = 'surplus';
   public const BOTH    = 'both';
   /** Sans profil : compté à part, jamais « non conforme ». */
   public const NONE    = 'none';

   /** Filtre « non conforme », quelle qu'en soit la raison. */
   public const NOT_OK = 'ko';

   /** Résultats « non conforme ». */
   public const GAPS = [self::MISSING, self::SURPLUS, self::BOTH];

   /** Filtre « Sans regroupement » (issue #711). */
   public const WITHOUT_GROUPING = -1;

   /** @var array<int, Row>|null */
   private ?array $rows = null;

   /** @var array<string, string> */
   private array $labels = [];

   /**
    * @param class-string<CommonDBTM> $target User ou Location
    * @param list<int> $onlyIds fiches déjà vérifiées lisibles par l'appelant ; vide : toutes celles des entités actives
    */
   public function __construct(private readonly string $target, private readonly array $onlyIds = []) {
   }

   /** @return array<string, string> */
   public static function statusLabels(): array {
      return [
         self::OK      => __('Conforme', 'assetsign'),
         self::EXEMPT  => __('Conforme (avec exception)', 'assetsign'),
         self::NOT_OK  => __('Non conforme', 'assetsign'),
         self::MISSING => __('Il manque du matériel', 'assetsign'),
         self::SURPLUS => __('Il y a du matériel en trop', 'assetsign'),
         self::BOTH    => __('Il manque du matériel, et il y en a en trop', 'assetsign'),
         self::NONE    => __('Sans profil', 'assetsign'),
      ];
   }

   /**
    * Personnes ou lieux visibles, par nom, avec leur résultat.
    *
    * @return array<int, Row>
    */
   public function rows(): array {
      if ($this->rows !== null) {
         return $this->rows;
      }
      $rows = $this->withPeople($this->targets());
      $profiles = $this->profiles();
      $chosen = [];
      foreach ($this->allocations() as $id => $profileId) {
         if (!isset($rows[$id])) {
            continue;
         }
         $profile = $profiles[$profileId] ?? null;
         if ($profile === null || !$profile['visible']) {
            $rows[$id]['note'] = __('Profil d\'une entité que vous ne voyez pas', 'assetsign');
         } else if (!$profile['active']) {
            $rows[$id]['note'] = sprintf(__('Profil désactivé : %s', 'assetsign'), $profile['name']);
         } else {
            $rows[$id]['profile_id'] = $profileId;
            $rows[$id]['profile'] = $profile['name'];
            $rows[$id]['exemption_max'] = $profile['exemption_max'];
            if ($profile['expected_people'] !== null) {
               $rows[$id]['people']['expected'] = $profile['expected_people'];
               $rows[$id]['people']['gap'] = $rows[$id]['people']['total'] - $profile['expected_people'];
            }
            $chosen[$id] = $profile;
         }
      }
      $items = $chosen === [] ? [] : $this->items($chosen);
      $exemptions = $chosen === [] ? [] : EquipmentExemption::running($this->target, $this->onlyIds);
      foreach ($chosen as $id => $profile) {
         $rows[$id] = $this->compare($profile['lines'], $items[$id] ?? []) + $rows[$id];
         $exemption = $exemptions[$id][$rows[$id]['profile_id']] ?? null;
         if ($exemption !== null) {
            $rows[$id]['status'] = self::EXEMPT;
            $rows[$id]['exemption'] = $exemption;
         }
      }

      return $this->rows = $rows;
   }

   /** @return Row|null résultat d'une seule personne ou d'un seul lieu, déjà vérifié lisible par l'appelant */
   public static function forTarget(CommonDBTM $target): ?array {
      return (new self($target::class, [$target->getID()]))->rows()[$target->getID()] ?? null;
   }

   /**
    * @param list<array{itemtype: string, types_id: int, quantity: int}> $lines
    * @param list<Item> $items
    * @return array<string, mixed>
    */
   private function compare(array $lines, array $items): array {
      $match = EquipmentMatch::compute($lines, $items);
      $all = [];
      $missing = [];
      foreach ($match['lines'] as $line) {
         $line['label'] = $this->label($line['itemtype'], $line['types_id']);
         $all[] = $line;
         if ($line['found'] < $line['quantity']) {
            $missing[] = ['quantity' => $line['quantity'] - $line['found']] + $line;
         }
      }
      $surplus = [];
      foreach ($match['surplus'] as $group) {
         $visible = array_values(array_filter($group['items'], static fn (array $item): bool => $item['visible']));
         $hidden = count($group['items']) - count($visible);
         $surplus[] = [
            'quantity' => $group['quantity'],
            // Rien de visible : même le type n'est pas dit.
            'label'    => $visible === [] ? '' : $this->surplusLabel($group['itemtype'], $group['types_id']),
            'items'    => $visible,
            'hidden'   => $hidden,
            'choice'   => $group['quantity'] < count($group['items']),
         ];
      }

      return [
         'status'  => match (true) {
            $missing !== [] && $surplus !== [] => self::BOTH,
            $missing !== []                    => self::MISSING,
            $surplus !== []                    => self::SURPLUS,
            default                            => self::OK,
         },
         'lines'   => $all,
         'missing' => $missing,
         'surplus' => $surplus,
         'items'   => $items,
         'hidden'  => count(array_filter($items, static fn (array $item): bool => !$item['visible'])),
      ];
   }

   private function label(string $itemtype, int $typesId): string {
      return $this->labels[$itemtype . ':' . $typesId] ??= EquipmentProfile::lineLabel($itemtype, $typesId);
   }

   private function surplusLabel(string $itemtype, int $typesId): string {
      return $typesId > 0 ? $this->label($itemtype, $typesId) : (string) $itemtype::getTypeName(1);
   }

   // ----------------------------------------------------------------------------------- Lecture

   /**
    * Comptes actifs, ou lieux, des entités actives de la session.
    *
    * @return array<int, Row>
    */
   private function targets(): array {
      global $DB;

      $entities = array_map('intval', array_values((array) ($_SESSION['glpiactiveentities'] ?? [])));
      if ($this->target === User::class) {
         $criteria = ['FROM' => 'glpi_users', 'WHERE' => ['glpi_users.id' => $this->onlyIds]];
         if ($this->onlyIds === []) {
            if ($entities === []) {
               return [];
            }
            $criteria = Campaign::memberCriteria($entities);
         }
         $criteria['SELECT'] = ['glpi_users.id', 'glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname'];
      } else {
         $criteria = [
            'SELECT' => ['id', 'completename AS name'],
            'FROM'   => Location::getTable(),
            'WHERE'  => $this->onlyIds !== [] ? ['id' => $this->onlyIds] : getEntitiesRestrictCriteria(Location::getTable(), '', '', true),
         ];
      }
      $rows = [];
      foreach ($DB->request($criteria) as $row) {
         $id = (int) $row['id'];
         $name = $this->target === User::class
            ? (string) formatUserName(0, $row['name'], $row['realname'], $row['firstname'])
            : (string) $row['name'];
         $rows[$id] = [
            'id' => $id, 'name' => $name, 'login' => $this->target === User::class ? (string) $row['name'] : '',
            'sort' => self::searchKey($name . ' ' . $row['name'] . ' ' . ($row['firstname'] ?? '') . ' ' . ($row['realname'] ?? '')),
            'profile_id' => 0, 'profile' => '', 'note' => '', 'status' => self::NONE,
            'lines' => [], 'missing' => [], 'surplus' => [], 'items' => [], 'hidden' => 0,
            'exemption' => null, 'exemption_max' => 0,
            'people' => ['visible' => [], 'hidden' => 0, 'total' => 0, 'expected' => null, 'gap' => 0],
         ];
      }
      uasort($rows, static fn (array $a, array $b): int => [$a['sort'], $a['id']] <=> [$b['sort'], $b['id']]);

      return $rows;
   }

   /**
    * Issue #695 : personnes affectées à chaque lieu (comptes actifs, lieu de leur fiche GLPI), par nom.
    *
    * @param array<int, Row> $rows
    * @return array<int, Row>
    */
   private function withPeople(array $rows): array {
      global $DB;

      if ($this->target === User::class || $rows === []) {
         return $rows;
      }
      $active = ['glpi_users.is_active' => 1, 'glpi_users.is_deleted' => 0];
      $active['glpi_users.locations_id'] = $this->onlyIds !== [] ? $this->onlyIds : ['>', 0];
      $readable = self::readablePeople($active);
      foreach ($DB->request([
         'SELECT' => ['id', 'name', 'realname', 'firstname', 'locations_id'],
         'FROM'   => 'glpi_users',
         'WHERE'  => $active,
         'ORDER'  => ['realname', 'firstname', 'name', 'id'],
      ]) as $user) {
         $location = (int) $user['locations_id'];
         if (!isset($rows[$location])) {
            continue;
         }
         $people = &$rows[$location]['people'];
         $people['total']++;
         if (isset($readable[(int) $user['id']])) {
            $people['visible'][] = [
               'id'   => (int) $user['id'],
               'name' => (string) formatUserName(0, $user['name'], $user['realname'], $user['firstname']),
            ];
         } else {
            $people['hidden']++;
         }
         unset($people);
      }

      return $rows;
   }

   /**
    * Personnes que la personne connectée peut lire, en une requête : mêmes règles que User::canViewItem().
    *
    * @param array<string, mixed> $where
    * @return array<int, true>
    */
   private static function readablePeople(array $where): array {
      global $DB;

      $entities = array_map('intval', array_values((array) ($_SESSION['glpiactiveentities'] ?? [])));
      if (!User::canView() || $entities === []) {
         return [];
      }
      $criteria = ['SELECT' => ['glpi_users.id'], 'FROM' => 'glpi_users', 'WHERE' => $where];
      if (count($entities) < countElementsInTable('glpi_entities')) {
         $criteria['DISTINCT'] = true;
         $criteria['INNER JOIN'] = ['glpi_profiles_users' => ['ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']]];
         $criteria['WHERE'][] = Campaign::authorizationCriteria($entities);
      }
      $ids = [];
      foreach ($DB->request($criteria) as $row) {
         $ids[(int) $row['id']] = true;
      }

      return $ids;
   }

   /** Texte comparé sans accent ni majuscule. */
   private static function searchKey(string $text): string {
      return (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
   }

   /** @return array<int, array{name: string, visible: bool, active: bool, count_assigned: bool, expected_people: int|null, exemption_max: int, lines: list<array{itemtype: string, types_id: int, quantity: int}>}> */
   private function profiles(): array {
      global $DB;

      $profiles = [];
      foreach ($DB->request(['FROM' => EquipmentProfile::getTable(), 'WHERE' => ['target_itemtype' => $this->target]]) as $row) {
         $profiles[(int) $row['id']] = [
            'name'           => (string) $row['name'],
            'visible'        => (bool) Session::haveAccessToEntity((int) $row['entities_id'], (bool) $row['is_recursive']),
            'active'         => (bool) $row['is_active'],
            'count_assigned' => (bool) $row['count_assigned'],
            'expected_people' => $row['expected_people'] === null ? null : (int) $row['expected_people'],
            'exemption_max'  => (int) $row['max_exemption_days'],
            'lines'          => EquipmentProfile::decodeLines((string) $row['item_lines']),
         ];
      }

      return $profiles;
   }

   /** @return array<int, int> personne ou lieu => profil */
   private function allocations(): array {
      global $DB;

      $where = ['itemtype' => $this->target] + ($this->onlyIds !== [] ? ['items_id' => $this->onlyIds] : []);
      $allocations = [];
      foreach ($DB->request(['FROM' => EquipmentAllocation::TABLE, 'WHERE' => $where]) as $row) {
         $allocations[(int) $row['items_id']] = (int) $row[EquipmentAllocation::PROFILE_FIELD];
      }

      return $allocations;
   }

   /**
    * Matériel compté, par personne ou par lieu.
    *
    * @param array<int, array{count_assigned: bool, lines: list<array{itemtype: string, types_id: int, quantity: int}>}> $chosen
    * @return array<int, list<Item>>
    */
   private function items(array $chosen): array {
      global $DB;

      $owner = $this->target === User::class ? 'users_id' : 'locations_id';
      $found = [];
      foreach (Config::getAllManageableItemtypes() as $itemtype) {
         if (!is_a($itemtype, CommonDBTM::class, true) || !(new $itemtype())->isField($owner)) {
            continue;
         }
         $item = new $itemtype();
         $table = $itemtype::getTable();
         $where = [
            ["$table.$owner" => $this->onlyIds !== [] ? $this->onlyIds : new QuerySubQuery([
               'SELECT' => ['items_id'],
               'FROM'   => EquipmentAllocation::TABLE,
               'WHERE'  => ['itemtype' => $this->target],
            ])],
         ];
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
         $visible = self::visibleIds($item, $where);
         $typeField = $item->getTypeForeignKeyField();
         $fields = array_filter(['id', 'name', $owner, 'entities_id', $typeField, 'states_id', 'users_id'], static fn (?string $field): bool => $field !== null && $item->isField($field));
         foreach ($DB->request([
            'SELECT' => array_values(array_unique(array_map(static fn (string $field): string => "$table.$field", $fields))),
            'FROM'   => $table,
            'WHERE'  => $where,
            'ORDER'  => ["$table.name", "$table.id"],
         ]) as $row) {
            $profile = $chosen[(int) $row[$owner]] ?? null;
            if ($profile === null || ($this->target === Location::class && !$profile['count_assigned'] && (int) ($row['users_id'] ?? 0) > 0)) {
               continue;
            }
            $id = (int) $row['id'];
            $found[] = [
               'owner'       => (int) $row[$owner],
               'entities_id' => (int) $row['entities_id'],
               'states_id'   => (int) ($row['states_id'] ?? 0),
               'expected'    => in_array($itemtype, array_column($profile['lines'], 'itemtype'), true),
               'item'        => [
                  'itemtype' => $itemtype,
                  'types_id' => $typeField === null ? 0 : (int) ($row[$typeField] ?? 0),
                  'id'       => $id,
                  'name'     => (string) $row['name'] !== '' ? (string) $row['name'] : '#' . $id,
                  'visible'  => isset($visible[$id]),
               ],
            ];
         }
      }

      return self::keepCounted($found);
   }

   /**
    * Matériels que la personne connectée peut ouvrir, avec les critères de GLPI (droit du type, entités,
    * matériel attribué ou possédé seulement).
    *
    * @param list<array<int|string, mixed>> $where
    * @return array<int, true>
    */
   private static function visibleIds(CommonDBTM $item, array $where): array {
      global $DB;

      if (!(bool) $item::canView()) {
         return [];
      }
      $table = $item::getTable();
      $where[] = getEntitiesRestrictCriteria($table, '', '', $item->maybeRecursive());
      $class = $item::class;
      if (method_exists($class, 'getAssignableVisiblityCriteria')) {
         $where[] = $class::getAssignableVisiblityCriteria();
      }
      $ids = [];
      foreach ($DB->request(['SELECT' => ["$table.id"], 'FROM' => $table, 'WHERE' => $where]) as $row) {
         $ids[(int) $row['id']] = true;
      }

      return $ids;
   }

   /**
    * Retire les statuts sortis du parc, et les types ni attendus ni gérés, selon les réglages de l'entité
    * de chaque matériel.
    *
    * @param list<array{owner: int, entities_id: int, states_id: int, expected: bool, item: Item}> $found
    * @return array<int, list<Item>>
    */
   private static function keepCounted(array $found): array {
      $settings = [];
      foreach (StockCount::groupByConfig(array_values(array_unique(array_column($found, 'entities_id')))) as $group) {
         $setting = ['retired' => $group['config']->getRetiredStates(), 'managed' => $group['config']->getManagedItemtypes()];
         $settings += array_fill_keys($group['entities'], $setting);
      }
      $kept = [];
      foreach ($found as $row) {
         $setting = $settings[$row['entities_id']];
         if (!in_array($row['states_id'], $setting['retired'], true)
            && ($row['expected'] || in_array($row['item']['itemtype'], $setting['managed'], true))
         ) {
            $kept[$row['owner']][] = $row['item'];
         }
      }

      return $kept;
   }

   // ----------------------------------------------------------------------------------- Page

   /**
    * Filtres reçus de la page ; une valeur inconnue est ignorée.
    *
    * @param array<string, mixed> $input
    * @return array{profile: int, grouping: int, status: string, name: string, groups_id: int}
    */
   public static function readFilters(array $input): array {
      $status = is_string($input['status'] ?? null) ? $input['status'] : '';
      $grouping = is_scalar($input['grouping'] ?? null) ? (int) $input['grouping'] : 0;
      $number = static fn (string $key): int => is_scalar($input[$key] ?? null) ? max(0, (int) $input[$key]) : 0;

      return [
         'profile'   => $number('profile'),
         'grouping'  => isset(self::groupingChoices()[$grouping]) ? $grouping : 0,
         'status'    => isset(self::statusLabels()[$status]) && $status !== self::BOTH ? $status : '',
         'name'      => is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 255) : '',
         'groups_id' => $number('groups_id'),
      ];
   }

   /**
    * Issue #711 : choix du filtre « Regroupement » ; vide, et le filtre absent, si aucune entité affichée
    * n'utilise les regroupements. Un regroupement que l'on ne voit pas n'y est pas.
    *
    * @return array<int, string>
    */
   public static function groupingChoices(): array {
      $choices = Grouping::activeEntities() === [] ? [] : Grouping::choices();

      return $choices === [] ? [] : [self::WITHOUT_GROUPING => __('Sans regroupement', 'assetsign')] + $choices;
   }

   /**
    * @param array<int, Row> $rows
    * @return array<int, Row> personnes ou lieux de ce regroupement et de ceux qu'il contient, ou d'aucun
    */
   private function inGrouping(array $rows, int $grouping): array {
      $groupings = GroupingAllocation::groupingsOf($this->target);
      if ($grouping === self::WITHOUT_GROUPING) {
         return array_diff_key($rows, $groupings);
      }
      // Les seuls regroupements visibles, comme sur la page Regroupements.
      $scope = array_intersect(array_map('intval', getSonsOf(Grouping::getTable(), $grouping)), array_keys(Grouping::choices()));

      return array_intersect_key($rows, array_intersect($groupings, $scope));
   }

   /**
    * Sans résultat choisi, les personnes ou lieux sans profil ne sont pas dans la liste : ils ont leur
    * propre filtre.
    *
    * @param array{profile: int, grouping: int, status: string, name: string, groups_id: int} $filters
    * @return list<Row>
    */
   public function filter(array $filters): array {
      global $DB;

      $rows = $this->rows();
      if ($filters['groups_id'] > 0 && $this->target === User::class) {
         $members = [];
         foreach ($DB->request([
            'SELECT' => ['users_id'],
            'FROM'   => 'glpi_groups_users',
            'WHERE'  => ['groups_id' => CharterScope::withDescendants([$filters['groups_id']])],
         ]) as $row) {
            $members[(int) $row['users_id']] = true;
         }
         $rows = array_intersect_key($rows, $members);
      }
      if ($filters['grouping'] !== 0) {
         $rows = $this->inGrouping($rows, $filters['grouping']);
      }
      $accepted = match ($filters['status']) {
         self::OK      => [self::OK],
         self::EXEMPT  => [self::EXEMPT],
         self::NOT_OK  => self::GAPS,
         self::MISSING => [self::MISSING, self::BOTH],
         self::SURPLUS => [self::SURPLUS, self::BOTH],
         self::NONE    => [self::NONE],
         default       => [self::OK, self::EXEMPT, ...self::GAPS],
      };
      $words = array_filter(explode(' ', self::searchKey($filters['name'])));

      return array_values(array_filter($rows, static function (array $row) use ($filters, $accepted, $words): bool {
         foreach ($words as $word) {
            if (!str_contains($row['sort'], $word)) {
               return false;
            }
         }

         return in_array($row['status'], $accepted, true)
            && ($filters['profile'] === 0 || $row['profile_id'] === $filters['profile']);
      }));
   }

   /**
    * Résultat de chaque profil utilisé, et nombre de personnes ou de lieux sans profil. Le taux compte les
    * dérogations en cours comme conformes.
    *
    * @return array{profiles: list<array{id: int, name: string, total: int, ok: int, exempt: int, missing: int, surplus: int, rate: int}>, none: int}
    */
   public function stats(): array {
      $profiles = [];
      $none = 0;
      foreach ($this->rows() as $row) {
         if ($row['status'] === self::NONE) {
            $none++;
            continue;
         }
         $profiles[$row['profile_id']] ??= ['id' => $row['profile_id'], 'name' => $row['profile'], 'total' => 0, 'ok' => 0, 'exempt' => 0, 'missing' => 0, 'surplus' => 0, 'rate' => 0];
         $stats = &$profiles[$row['profile_id']];
         $stats['total']++;
         $stats['ok'] += (int) ($row['status'] === self::OK);
         $stats['exempt'] += (int) ($row['status'] === self::EXEMPT);
         $stats['missing'] += (int) in_array($row['status'], [self::MISSING, self::BOTH], true);
         $stats['surplus'] += (int) in_array($row['status'], [self::SURPLUS, self::BOTH], true);
         unset($stats);
      }
      foreach ($profiles as &$stats) {
         // Arrondi vers le bas : jamais 100 % tant qu'il reste un écart sans dérogation.
         $stats['rate'] = intdiv(100 * ($stats['ok'] + $stats['exempt']), $stats['total']);
      }
      unset($stats);
      usort($profiles, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

      return ['profiles' => $profiles, 'none' => $none];
   }

   /**
    * Export CSV, avec le même calcul et la même retenue qu'à l'écran.
    *
    * @param list<Row> $rows
    */
   public function toCsv(array $rows): string {
      $labels = self::statusLabels();
      $withLogin = $this->target === User::class;
      $lines = [[
         EquipmentProfile::targetLabels()[$this->target],
         ...($withLogin ? [__('Identifiant', 'assetsign')] : []),
         EquipmentProfile::getTypeName(1),
         __('Résultat', 'assetsign'),
         __('Il manque', 'assetsign'),
         __('En trop', 'assetsign'),
         __('Matériels comptés que vous ne pouvez pas voir', 'assetsign'),
         __('Date limite de la dérogation', 'assetsign'),
         __('Justificatif', 'assetsign'),
         __('Accordée par', 'assetsign'),
         ...($withLogin ? [] : [
            __('Personnes affectées', 'assetsign'),
            __('Personnes prévues', 'assetsign'),
            __('Écart', 'assetsign'),
            __('Noms des personnes affectées', 'assetsign'),
         ]),
      ]];
      $authors = EquipmentExemption::userNames(array_column(array_filter(array_column($rows, 'exemption')), 'users_id'));
      foreach ($rows as $row) {
         $lines[] = [
            $row['name'],
            ...($withLogin ? [$row['login']] : []),
            $row['profile'] !== '' ? $row['profile'] : $row['note'],
            $labels[$row['status']],
            implode(', ', array_map(static fn (array $line): string => $line['quantity'] . ' × ' . $line['label'], $row['missing'])),
            implode(', ', array_map(self::surplusText(...), $row['surplus'])),
            $row['hidden'],
            ...($row['exemption'] === null ? ['', '', ''] : [
               \Html::convDateTime($row['exemption']['date_end']),
               $row['exemption']['justification'],
               $authors[$row['exemption']['users_id']],
            ]),
            ...($withLogin ? [] : self::peopleCells($row['people'])),
         ];
      }
      $out = fopen('php://temp', 'r+');
      foreach ($lines as $line) {
         fputcsv($out, CsvCell::neutralizeRow($line), ';', '"', '');
      }
      rewind($out);

      return "\xEF\xBB\xBF" . stream_get_contents($out);
   }

   /** @param array<string, mixed> $group */
   private static function surplusText(array $group): string {
      $names = array_column($group['items'], 'name');
      if ($group['hidden'] > 0) {
         $names[] = self::hiddenText($group['hidden']);
      }

      return $group['quantity'] . ' × ' . ($group['label'] !== '' ? $group['label'] . ' ' : '') . '(' . implode(', ', $names) . ')';
   }

   /**
    * @param People $people
    * @return list<int|string>
    */
   private static function peopleCells(array $people): array {
      $names = array_column($people['visible'], 'name');
      if ($people['hidden'] > 0) {
         $names[] = self::hiddenPeopleText($people['hidden']);
      }

      return [
         $people['total'],
         $people['expected'] ?? '',
         $people['expected'] === null ? '' : $people['gap'],
         implode(', ', $names),
      ];
   }

   public static function hiddenPeopleText(int $count): string {
      return sprintf(_n('%d personne que vous ne pouvez pas voir', '%d personnes que vous ne pouvez pas voir', $count, 'assetsign'), $count);
   }

   public static function hiddenText(int $count): string {
      return sprintf(_n('%d matériel que vous ne pouvez pas voir', '%d matériels que vous ne pouvez pas voir', $count, 'assetsign'), $count);
   }

   // ----------------------------------------------------------------------- Préparer une attribution

   /**
    * Matériel en stock des types qui manquent, pour la page « Nouvelle attribution ».
    *
    * @param list<array<string, mixed>> $missing lignes manquantes d'un résultat
    * @return list<array<string, string|int>> même forme qu'Assetsign::searchItems()
    */
   public static function availableFor(array $missing, int $limit = 20): array {
      global $DB;

      $counter = StockOverview::counter();
      $itemtypes = $counter->getItemtypes();
      $results = [];
      foreach ($missing as $line) {
         $itemtype = (string) $line['itemtype'];
         $where = in_array($itemtype, $itemtypes, true) ? $counter->where($itemtype, StockCount::STOCK) : null;
         if ($where === null) {
            continue;
         }
         $table = $itemtype::getTable();
         $typeField = (new $itemtype())->getTypeForeignKeyField();
         if ($line['types_id'] > 0 && $typeField !== null) {
            $where[] = ["$table.$typeField" => $line['types_id']];
         }
         foreach ($DB->request(['SELECT' => ["$table.id"], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => ["$table.name", "$table.id"], 'LIMIT' => $limit]) as $row) {
            $item = new $itemtype();
            if ($item->can((int) $row['id'], READ)) {
               $results[$itemtype . ':' . $row['id']] = ['itemtype' => $itemtype, 'id' => (int) $row['id']] + Assetsign::itemSummary($item);
            }
         }
      }

      return array_values($results);
   }
}
