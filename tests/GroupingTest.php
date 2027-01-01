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

namespace GlpiPlugin\Assetsign\Tests;

use CommonDBTM;
use Computer;
use Glpi\Search\SearchOption;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentCompliance;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\Grouping;
use GlpiPlugin\Assetsign\GroupingAllocation;
use GlpiPlugin\Assetsign\GroupingReport;
use GlpiPlugin\Assetsign\GroupingStats;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\ResidualValue;
use GlpiPlugin\Assetsign\StockCount;
use Infocom;
use Location;
use MassiveAction;
use Monitor;
use Transfer;
use User;

/**
 * Issue #673 : regroupements : choix, héritage, comptage, droits et vie des fiches.
 */
final class GroupingTest extends AssetsignTestCase
{
   private int $entityId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      global $DB;
      parent::setUp();
      // Ni les lieux ni les regroupements de l'instance ; annulé avec la transaction du test.
      foreach ([GroupingAllocation::TABLE, Grouping::getTable(), Location::getTable()] as $table) {
         $DB->delete($table, ['id' => ['>', 0]]);
      }
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
      $this->entityId = $this->entity('PHPUnit Regroupement');
      $this->activate([$this->entityId]);
      SearchOption::clearSearchOptionCache();
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      SearchOption::clearSearchOptionCache();
      parent::tearDown();
   }

   /** @param array<string, mixed> $settings */
   private function entity(string $name, array $settings = []): int {
      global $DB;
      $id = $this->createTestEntity(0, $name . ' ' . random_int(1, mt_getrandmax()));
      $DB->insert(Config::getTable(), $settings + [
         'entities_id' => $id, 'enable_groupings' => 1, 'managed_itemtypes' => json_encode(['Computer', 'Monitor']),
         'currency_symbol' => 'EUR', 'enable_residual_value' => 0, 'currency_before' => 0, 'retired_states' => '[]',
      ]);

      return $id;
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   private function right(string $name, int $value): void {
      $_SESSION['glpiactiveprofile'][$name] = $value;
   }

   /** @param array<string, mixed> $fields */
   private function insert(string $table, array $fields): int {
      global $DB;
      $DB->insert($table, $fields);

      return (int) $DB->insertId();
   }

   /** @param array<string, mixed> $extra */
   private function grouping(string $name, int $parent = 0, array $extra = []): int {
      $id = (new Grouping())->add($extra + [
         'name' => $name, GroupingAllocation::FIELD => $parent, 'entities_id' => $this->entityId, 'is_recursive' => 0,
      ]);
      self::assertIsInt($id);

      return $id;
   }

   private function person(string $name, int $grouping = 0, ?int $entity = null): User {
      global $DB;
      $entity ??= $this->entityId;
      $id = $this->createTestUser('Test', 'Regroupement', ['entities_id' => $entity]);
      $DB->update('glpi_users', ['realname' => $name], ['id' => $id]);
      $this->insert('glpi_profiles_users', ['users_id' => $id, 'profiles_id' => 1, 'entities_id' => $entity]);

      return $this->attached(User::class, $id, $grouping);
   }

   private function place(string $name, int $grouping = 0, int $parent = 0): Location {
      $id = (int) (new Location())->add(['name' => $name, 'entities_id' => $this->entityId, 'locations_id' => $parent, 'is_recursive' => 0]);

      return $this->attached(Location::class, $id, $grouping);
   }

   /**
    * @template T of CommonDBTM
    * @param class-string<T> $itemtype
    * @return T
    */
   private function attached(string $itemtype, int $id, int $grouping): CommonDBTM {
      $item = new $itemtype();
      self::assertTrue($item->getFromDB($id));
      if ($grouping > 0) {
         self::assertTrue($item->update(['id' => $id, GroupingAllocation::FIELD => (string) $grouping]));
      }

      return $item;
   }

   /** @param array<string, mixed> $fields */
   private function asset(string $name, array $fields = [], float $price = 0, string $itemtype = Computer::class): int {
      $id = $this->insert($itemtype::getTable(), $fields + ['name' => $name, 'entities_id' => $this->entityId]);
      if ($price > 0) {
         $this->insert(Infocom::getTable(), [
            'itemtype' => $itemtype, 'items_id' => $id, 'entities_id' => $this->entityId, 'value' => $price, 'buy_date' => date('Y-m-d'),
         ]);
      }

      return $id;
   }

   /** @return array<int, array<string, mixed>> lignes par regroupement */
   private function rows(string $itemtype = ''): array {
      return array_column((new GroupingStats(Grouping::activeEntities(), $itemtype))->rows(), null, 'id');
   }

   /** @return list<string> */
   private function names(string $kind, int $grouping, bool $children = false): array {
      return array_column((new GroupingStats(Grouping::activeEntities()))->items($kind, $grouping, $children, 0, 100)['rows'] ?? ['refus'], 'name');
   }

   private function lastError(): string {
      $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [];
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

      return (string) end($messages);
   }

   // --------------------------------------------------------------------------------- Option

   public function testEverythingIsHiddenUntilAnEntityEnablesIt(): void {
      global $DB;
      $person = $this->person('Option');
      $DB->update(Config::getTable(), ['enable_groupings' => 0], ['id' => ['>', 0]]);

      self::assertFalse(Grouping::isUsedAnywhere());
      self::assertFalse(GroupingReport::getMenuContent());
      self::assertNull(GroupingAllocation::formField($person));
      self::assertSame([], GroupingAllocation::searchOptionsFor(User::class));
      self::assertArrayNotHasKey(Grouping::class, plugin_assetsign_getDropdown());
      self::assertNull(Grouping::configLinks(Config::getForEntity($this->entityId)));

      Config::upsertForEntity($this->entityId, ['managed_itemtypes' => ['Computer'], 'enable_groupings' => '1']);
      self::assertSame([$this->entityId], Grouping::activeEntities());
      self::assertIsArray(GroupingReport::getMenuContent());
      self::assertArrayHasKey(Grouping::class, plugin_assetsign_getDropdown());
      self::assertStringContainsString('groupingstats.php', Grouping::configLinks(Config::getForEntity($this->entityId))['stats_url'] ?? '');
      $this->right(Profile::RIGHT_ASSETSIGN, 0);
      self::assertFalse(GroupingReport::getMenuContent());
      self::assertNull(GroupingAllocation::formField($person));
   }

   public function testTheSectionIsNamedAfterItsPages(): void {
      global $DB;
      $DB->delete(EquipmentProfile::getTable(), ['id' => ['>', 0]]);
      self::assertSame(Grouping::getTypeName(2), MenuSection::groups()['equipment']['label']);
      self::assertLessThanOrEqual(7, max(array_map(static fn (array $group): int => count($group['pages']), MenuSection::groups())));
      (new EquipmentProfile())->add(['name' => 'PHPUnit', 'entities_id' => $this->entityId, 'is_active' => 1]);
      self::assertNotSame(Grouping::getTypeName(2), MenuSection::groups()['equipment']['label']);
      self::assertArrayHasKey(GroupingReport::class, MenuSection::visiblePages());
   }

   // ---------------------------------------------------------------------------------- Choix

   public function testAPersonAndAPlaceHaveOneGroupingOnly(): void {
      global $DB;
      $first = $this->grouping('Informatique');
      $second = $this->grouping('Projets', $first);
      foreach ([$this->person('Unique', $first), $this->place('PHPUnit unique', $first)] as $item) {
         $item->update(['id' => $item->getID(), GroupingAllocation::FIELD => $second]);
         self::assertSame($second, GroupingAllocation::chosenFor($item));
         $where = ['itemtype' => $item::class, 'items_id' => $item->getID()];
         self::assertSame(1, countElementsInTable(GroupingAllocation::TABLE, $where));
         self::assertSame(2, countElementsInTable('glpi_logs', $where + ['new_value' => ['LIKE', '%Informatique%']]));
         $keys = [];
         foreach ($DB->doQuery('SHOW INDEX FROM ' . GroupingAllocation::TABLE) as $index) {
            $keys[$index['Key_name']][] = [$index['Column_name'], (int) $index['Non_unique']];
         }
         self::assertSame([['itemtype', 0], ['items_id', 0]], $keys['item']);
         $item->update(['id' => $item->getID(), GroupingAllocation::FIELD => '0']);
         self::assertSame(0, countElementsInTable(GroupingAllocation::TABLE, $where));
      }
   }

   public function testInvalidOrForbiddenChoicesAreRefused(): void {
      $grouping = $this->grouping('Direction');
      $elsewhere = $this->entity('PHPUnit ailleurs');
      $foreign = $this->grouping('Secret', 0, ['entities_id' => $elsewhere]);
      $this->activate([$this->entityId]);
      $person = $this->person('<b>Refus</b>', $grouping);

      foreach (['', 'abc', '-1', ['1'], '999999999', (string) $foreign] as $value) {
         self::assertFalse($person->update(['id' => $person->getID(), GroupingAllocation::FIELD => $value]));
         $error = $this->lastError();
         self::assertNotSame('', $error);
         self::assertStringNotContainsString('<b>', $error);
         self::assertSame($grouping, GroupingAllocation::chosenFor($person));
      }
      foreach ([Profile::RIGHT_ASSETSIGN, 'user'] as $right) {
         $saved = $_SESSION['glpiactiveprofile'][$right];
         $this->right($right, READ);
         self::assertFalse($person->update(['id' => $person->getID(), GroupingAllocation::FIELD => '0']));
         self::assertFalse(GroupingAllocation::formField($person)['can_edit']);
         // Même valeur : le reste de la fiche s'enregistre.
         self::assertTrue($person->update(['id' => $person->getID(), GroupingAllocation::FIELD => (string) $grouping, 'comment' => 'x']));
         $this->right($right, $saved);
      }
      self::assertSame($grouping, GroupingAllocation::chosenFor($person));
   }

   public function testAGroupingOfAnotherEntityIsNeitherNamedNorReplaced(): void {
      $elsewhere = $this->entity('PHPUnit ailleurs');
      $this->activate([$this->entityId, $elsewhere]);
      $secret = $this->grouping('Regroupement secret', 0, ['entities_id' => $elsewhere]);
      $mine = $this->grouping('Le mien');
      $person = $this->person('Partage');
      $this->insert('glpi_profiles_users', ['users_id' => $person->getID(), 'profiles_id' => 1, 'entities_id' => $elsewhere]);
      self::assertTrue($person->update(['id' => $person->getID(), GroupingAllocation::FIELD => $secret]));
      $this->asset('PC partage', ['users_id' => $person->getID()], 10);
      $this->activate([$this->entityId]);

      $field = GroupingAllocation::formField($person);
      self::assertTrue($field['is_hidden']);
      self::assertFalse($field['can_edit']);
      self::assertStringNotContainsString('secret', (string) json_encode($field));
      self::assertFalse($person->update(['id' => $person->getID(), GroupingAllocation::FIELD => $mine]));

      $stats = new GroupingStats([$this->entityId]);
      self::assertNull($stats->label($secret));
      self::assertNull($stats->items(GroupingStats::PEOPLE, $secret, false, 0, 10));
      $rows = $stats->rows();
      self::assertStringNotContainsString('secret', (string) json_encode($rows));
      $hidden = array_column($rows, null, 'id')[GroupingStats::HIDDEN];
      self::assertSame([1, 1], [$hidden['own']['people'], $hidden['own']['assets']]);
      self::assertSame(['PC partage'], $this->names(GroupingStats::ASSETS, GroupingStats::HIDDEN));

      // La colonne des listes ne le nomme pas non plus.
      $_SESSION['glpilist_limit'] = 100;
      $data = \Search::getDatas(User::class, ['criteria' => [['field' => 2, 'searchtype' => 'equals', 'value' => $person->getID()]]], [GroupingAllocation::SEARCH_OPTION]);
      self::assertStringNotContainsString('secret', (string) json_encode($data['data']['rows'] ?? []));
   }

   public function testTheListShowsAndFiltersTheGrouping(): void {
      $grouping = $this->grouping('Finances');
      $inside = $this->person('Dedans', $grouping);
      $outside = $this->person('Dehors');
      $data = \Search::getDatas(User::class, [
         'criteria' => [['field' => GroupingAllocation::SEARCH_OPTION, 'searchtype' => 'equals', 'value' => $grouping]],
      ], [GroupingAllocation::SEARCH_OPTION]);
      $ids = array_map(static fn (array $row): int => (int) $row['id'], $data['data']['rows']);
      self::assertSame([$inside->getID()], $ids);
      self::assertNotContains($outside->getID(), $ids);
      self::assertStringContainsString('Finances', (string) json_encode($data['data']['rows']));
   }

   public function testTheMassiveActionSetsSeveralAtOnce(): void {
      $grouping = $this->grouping('Masse');
      foreach ([[$this->person('M1'), $this->person('M2'), $this->person('M3')], [$this->place('L1'), $this->place('L2'), $this->place('L3')]] as $items) {
         $itemtype = $items[0]::class;
         $ids = [$items[0]->getID(), $items[1]->getID()];
         $result = (new MassiveAction([
            'items'                   => [$itemtype => array_combine($ids, $ids)],
            'action'                  => 'update',
            'processor'               => MassiveAction::class,
            'action_name'             => 'update',
            'search_options'          => [$itemtype => GroupingAllocation::SEARCH_OPTION],
            'field'                   => GroupingAllocation::FIELD,
            GroupingAllocation::FIELD => (string) $grouping,
         ], [], 'process'))->process();
         self::assertSame(2, $result['ok']);
         self::assertSame([$grouping, $grouping, 0], array_map(GroupingAllocation::chosenFor(...), $items));
      }
      ob_start();
      $handled = plugin_assetsign_MassiveActionsFieldsDisplay(['itemtype' => User::class, 'options' => ['table' => Grouping::getTable()]]);
      $html = (string) ob_get_clean();
      self::assertTrue($handled);
      self::assertStringContainsString('Masse', $html);
      self::assertFalse(plugin_assetsign_MassiveActionsFieldsDisplay(['itemtype' => User::class, 'options' => ['table' => 'glpi_users']]));
      $this->right(Profile::RIGHT_ASSETSIGN, READ);
      self::assertFalse(GroupingAllocation::searchOptionsFor(User::class)[0]['massiveaction']);
   }

   // -------------------------------------------------------------------------------- Héritage

   public function testAPlaceInheritsFromTheNearestPlaceAndSaysSo(): void {
      $it = $this->grouping('Informatique');
      $finance = $this->grouping('Finances');
      $building = $this->place('Batiment', $it);
      $floor = $this->place('Etage', 0, $building->getID());
      $office = $this->place('Bureau', 0, $floor->getID());
      $other = $this->place('Bureau compta', $finance, $floor->getID());
      $alone = $this->place('Accueil');

      $field = GroupingAllocation::formField($office);
      self::assertSame([0, 'Informatique', 'Batiment'], [$field['current'], $field['inherited'], $field['origin']]);
      self::assertSame('', GroupingAllocation::formField($other)['inherited']);
      self::assertSame('', GroupingAllocation::formField($alone)['inherited']);
      $rows = $this->rows();
      self::assertSame([3, 2], [$rows[$it]['own']['locations'], $rows[$it]['own']['inherited']]);
      self::assertSame(1, $rows[$finance]['own']['locations']);
      self::assertSame(['Accueil'], $this->names(GroupingStats::LOCATIONS, GroupingStats::NONE));
      $items = (new GroupingStats([$this->entityId]))->items(GroupingStats::LOCATIONS, $it, false, 0, 10);
      self::assertSame(['', 'Batiment', 'Batiment'], array_column($items['rows'], 'origin'));

      // Rien n'est recopié : changer le bâtiment change ce qu'il contient.
      $building->update(['id' => $building->getID(), GroupingAllocation::FIELD => $finance]);
      self::assertSame(4, $this->rows()[$finance]['own']['locations']);
   }

   public function testInheritanceStopsOnALoop(): void {
      $none = ['grouping' => 0, 'origin' => 0];
      self::assertSame([1 => $none, 2 => $none], GroupingAllocation::resolveLocations([1 => 2, 2 => 1], []));
      self::assertSame(['grouping' => 7, 'origin' => 1], GroupingAllocation::resolveLocations([3 => 2, 2 => 1, 1 => 0], [1 => 7])[3]);
   }

   // -------------------------------------------------------------------------------- Comptage

   public function testAnAssetCountsOnceByItsUserThenByItsPlace(): void {
      $it = $this->grouping('Informatique');
      $projects = $this->grouping('Projets', $it);
      $finance = $this->grouping('Finances');
      $member = $this->person('Projet', $projects);
      $free = $this->person('Libre');
      $room = $this->place('Salle', $finance);
      $this->asset('par utilisateur', ['users_id' => $member->getID(), 'locations_id' => $room->getID()], 100);
      $this->asset('par lieu', ['locations_id' => $room->getID()], 40);
      $this->asset('utilisateur libre', ['users_id' => $free->getID(), 'locations_id' => $room->getID()]);
      $this->asset('nulle part', [], 5);
      $this->asset('ecran', ['users_id' => $member->getID()], 20, Monitor::class);
      $this->asset('corbeille', ['users_id' => $member->getID(), 'is_deleted' => 1], 1000);
      $this->asset('gabarit', ['users_id' => $member->getID(), 'is_template' => 1], 1000);

      $rows = $this->rows();
      self::assertSame(['Informatique', 'Informatique > Projets'], [$rows[$it]['path'], $rows[$projects]['path']]);
      self::assertSame([0, 1], [$rows[$it]['depth'], $rows[$projects]['depth']]);
      self::assertSame([0, 2], [$rows[$it]['own']['assets'], $rows[$it]['total']['assets']]);
      self::assertSame([[], ['EUR' => 120.0]], [$rows[$it]['own']['amounts'], $rows[$it]['total']['amounts']]);
      self::assertSame([0, 1], [$rows[$it]['own']['people'], $rows[$it]['total']['people']]);
      self::assertSame(['EUR' => 100.0], $rows[$it]['types'][Computer::class]['total']['amounts']);
      self::assertSame(0, $rows[$it]['types'][Computer::class]['own']['assets']);
      self::assertSame([2, 1, ['EUR' => 40.0]], [$rows[$finance]['own']['assets'], $rows[$finance]['own']['unpriced'], $rows[$finance]['own']['amounts']]);
      self::assertSame([1, ['EUR' => 5.0]], [$rows[0]['own']['assets'], $rows[0]['own']['amounts']]);
      self::assertArrayNotHasKey(GroupingStats::HIDDEN, $rows);

      $total = GroupingStats::grandTotal(array_values($rows));
      self::assertSame([5, ['EUR' => 165.0]], [$total['assets'], $total['amounts']]);
      self::assertSame(1, $this->rows(Monitor::class)[$projects]['own']['assets']);

      // Derrière chaque nombre, sa liste.
      self::assertSame(['ecran', 'par utilisateur'], $this->names(GroupingStats::ASSETS, $it, true));
      self::assertSame([], $this->names(GroupingStats::ASSETS, $it));
      self::assertSame(['utilisateur libre'], $this->names(GroupingStats::UNPRICED, $finance));
      self::assertCount(5, $this->names(GroupingStats::ASSETS, GroupingStats::ALL));
      self::assertCount(1, $this->names(GroupingStats::PEOPLE, $it, true));
      self::assertNull((new GroupingStats([$this->entityId]))->items('x', $it, false, 0, 9));
   }

   public function testAmountsAreAddedByCurrency(): void {
      $swiss = $this->entity('PHPUnit Suisse', ['currency_symbol' => 'CHF']);
      $this->activate([$this->entityId, $swiss]);
      $grouping = $this->grouping('Commun');
      $person = $this->person('Devises', $grouping);
      $this->asset('en euros', ['users_id' => $person->getID()], 10);
      $this->asset('en francs', ['users_id' => $person->getID(), 'entities_id' => $swiss], 7);

      $stats = new GroupingStats(Grouping::activeEntities());
      $row = array_column($stats->rows(), null, 'id')[$grouping];
      self::assertSame(['EUR' => 10.0, 'CHF' => 7.0], $row['own']['amounts']);
      self::assertCount(2, $stats->labels($row['own']['amounts']));
      $csv = array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), explode("\n", trim(GroupingReport::toCsv($stats, [$row]))));
      self::assertCount(3, $csv, 'en-tête, tous les types, ordinateurs');
      self::assertContains('10,00', $csv[1]);
      self::assertContains('7,00', $csv[1]);
      self::assertCount(count($csv[0]), $csv[1]);
   }

   public function testTheResidualValueFollowsTheEntityOption(): void {
      global $DB;
      $grouping = $this->grouping('Valeur');
      $person = $this->person('Valeur', $grouping);
      $id = $this->asset('manuel', ['users_id' => $person->getID()]);
      $this->asset('neuf', ['users_id' => $person->getID()], 100);
      $this->asset('inconnu', ['users_id' => $person->getID()]);
      ResidualValue::upsertForItem(Computer::class, $id, 30.0);
      self::assertFalse((new GroupingStats([$this->entityId]))->showsResidual());
      $DB->update(Config::getTable(), ['enable_residual_value' => 1, 'residual_value_duration_months' => 48], ['entities_id' => $this->entityId]);

      $own = $this->rows()[$grouping]['own'];
      self::assertSame([['EUR' => 130.0], 1, 2], [$own['residuals'], $own['unvalued'], $own['unpriced']]);
      self::assertSame(['inconnu'], $this->names(GroupingStats::UNVALUED, $grouping));
      self::assertNull(ResidualValue::compute(null, null, 100, 48));
      self::assertNull(ResidualValue::compute(null, date('Y-m-d'), 100, 0));
      self::assertSame(0.0, ResidualValue::compute(null, '2000-01-01', 100, 48));
   }

   public function testNumbersFollowTheRights(): void {
      $grouping = $this->grouping('Droits');
      $person = $this->person('Droits', $grouping);
      $this->place('Droits', $grouping);
      $this->asset('PC', ['users_id' => $person->getID()], 100);
      $this->asset('Ecran', ['users_id' => $person->getID()], 50, Monitor::class);
      foreach (['infocom', 'user', 'location', 'monitor'] as $right) {
         $this->right($right, 0);
      }

      $stats = new GroupingStats([$this->entityId]);
      self::assertSame([false, false, false, false], [$stats->showsValue(), $stats->showsResidual(), $stats->showsPeople(), $stats->showsLocations()]);
      $row = array_column($stats->rows(), null, 'id')[$grouping];
      self::assertSame([0, 0, 1, []], [$row['own']['locations'], $row['own']['people'], $row['own']['assets'], $row['own']['amounts']]);
      foreach ([GroupingStats::PEOPLE, GroupingStats::LOCATIONS, GroupingStats::UNPRICED, GroupingStats::UNVALUED] as $kind) {
         self::assertNull($stats->items($kind, $grouping, false, 0, 10), $kind);
      }
      self::assertStringNotContainsString('EUR', GroupingReport::toCsv($stats, [$row]));
   }

   public function testOnlyTheEntitiesOfTheSessionThatUseItAreCounted(): void {
      $without = $this->entity('PHPUnit sans', ['enable_groupings' => 0]);
      $other = $this->entity('PHPUnit autre');
      $this->activate([$this->entityId, $without, $other]);
      $grouping = $this->grouping('Perimetre', 0, ['is_recursive' => 1]);
      $person = $this->person('Perimetre', $grouping);
      foreach ([$this->entityId, $without, $other] as $entity) {
         $this->asset('PC ' . $entity, ['users_id' => $person->getID(), 'entities_id' => $entity]);
      }
      self::assertSame(2, $this->rows()[$grouping]['own']['assets']);

      $enabled = Grouping::activeEntities();
      $filters = GroupingReport::filters(['entities_id' => (string) $other, 'itemtype' => 'User'], $enabled);
      self::assertSame([$other, '', [$other]], [$filters['entities_id'], $filters['itemtype'], $filters['entities']]);
      $filters = GroupingReport::filters(['entities_id' => '0', 'itemtype' => 'Computer'], $enabled);
      self::assertSame([-1, 'Computer', $enabled], [$filters['entities_id'], $filters['itemtype'], $filters['entities']]);

      $this->activate([$this->entityId]);
      self::assertSame(['PC ' . $this->entityId], $this->names(GroupingStats::ASSETS, $grouping));
      self::assertSame([], (new GroupingStats([]))->items(GroupingStats::PEOPLE, 0, false, 0, 10)['rows']);
   }

   public function testAHiddenParentIsNotNamed(): void {
      $elsewhere = $this->entity('PHPUnit parent');
      $this->activate([$this->entityId, $elsewhere]);
      $parent = $this->grouping('Parent secret', 0, ['entities_id' => $elsewhere]);
      $child = $this->grouping('Enfant', $parent);
      $this->activate([$this->entityId]);
      $row = $this->rows()[$child];
      self::assertSame(['Enfant', 0], [$row['path'], $row['depth']]);
   }

   /** Mêmes règles que « Quantités et stock ». */
   public function testTheTotalMatchesTheStockPage(): void {
      global $DB;
      $retired = $this->insert('glpi_states', ['name' => 'PHPUnit retire', 'completename' => 'PHPUnit retire']);
      $DB->update(Config::getTable(), ['retired_states' => json_encode([$retired])], ['entities_id' => $this->entityId]);
      $this->asset('present');
      $this->asset('retire', ['states_id' => $retired]);
      $counter = new StockCount([$this->entityId]);
      $stock = array_sum(array_map($counter->total(...), StockCount::CATEGORIES));
      self::assertSame([1, 1], [$stock, GroupingStats::grandTotal(array_values($this->rows()))['assets']]);
   }

   public function testTheNumberOfQueriesIsConstant(): void {
      $add = function (int $count): void {
         for ($i = 0; $i < $count; $i++) {
            $grouping = $this->grouping('G' . $i . '-' . $count);
            $person = $this->person('Q' . $i, $grouping);
            $place = $this->place('L' . $i . '-' . $count, $grouping);
            $this->asset('PC', ['users_id' => $person->getID(), 'locations_id' => $place->getID()], 5);
         }
      };
      $queries = function (): int {
         global $DB;
         $read = static fn (): int => (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetch_assoc()['Value'];
         $before = $read();
         $this->rows();

         return $read() - $before;
      };
      $add(2);
      $queries();
      $first = $queries();
      $add(10);
      self::assertSame($first, $queries());
   }

   // --------------------------------------------------------------------------- Vie des fiches

   public function testDeletingAGroupingFreesItsMembersAndMovesItsChildrenUp(): void {
      $top = $this->grouping('Haut');
      $middle = $this->grouping('Milieu', $top);
      $leaf = $this->grouping('Bas', $middle);
      $person = $this->person('Milieu', $middle);
      $grouping = new Grouping();
      self::assertTrue($grouping->getFromDB($middle));
      self::assertTrue($grouping->isUsed());
      self::assertTrue($grouping->delete(['id' => $middle], true));

      self::assertSame(0, GroupingAllocation::chosenFor($person));
      self::assertTrue($grouping->getFromDB($leaf));
      self::assertSame([$top, 'Haut > Bas'], [(int) $grouping->fields[GroupingAllocation::FIELD], $grouping->fields['completename']]);
      self::assertFalse($grouping->isUsed());
   }

   public function testMergingAGroupingMovesItsMembersAndChildren(): void {
      $old = $this->grouping('Ancien');
      $child = $this->grouping('Enfant', $old);
      $new = $this->grouping('Nouveau');
      $person = $this->person('Fusion', $old);
      $place = $this->place('Fusion', $old);
      self::assertTrue((new Grouping())->delete(['id' => $old, '_replace_by' => $new], true));

      self::assertSame([$new, $new], [GroupingAllocation::chosenFor($person), GroupingAllocation::chosenFor($place)]);
      $grouping = new Grouping();
      $grouping->getFromDB($child);
      self::assertSame('Nouveau > Enfant', $grouping->fields['completename']);
   }

   public function testPurgingAPersonOrAPlaceLeavesNothing(): void {
      $boss = $this->person('Chef');
      $grouping = $this->grouping('Purge', 0, ['users_id' => $boss->getID()]);
      $boss->update(['id' => $boss->getID(), GroupingAllocation::FIELD => $grouping]);
      $place = $this->place('Purge', $grouping);
      self::assertSame($boss->getID(), $this->rows()[$grouping]['manager']);
      // À la corbeille, le compte garde son regroupement mais n'est plus une personne active.
      $boss->delete(['id' => $boss->getID()]);
      self::assertSame(0, $this->rows()[$grouping]['own']['people']);
      self::assertSame($grouping, GroupingAllocation::chosenFor($boss));

      self::assertTrue($boss->delete(['id' => $boss->getID()], true));
      self::assertTrue($place->delete(['id' => $place->getID()], true));
      self::assertSame(0, GroupingAllocation::countUses($grouping));
      self::assertSame(0, $this->rows()[$grouping]['manager']);
   }

   /** Le matériel transféré suit sa personne ; le lieu recopié dans l'autre entité est à régler là-bas. */
   public function testAnAssetTransferredToAnotherEntityIsCountedThere(): void {
      $target = $this->entity('PHPUnit cible');
      $this->activate([$this->entityId, $target]);
      $grouping = $this->grouping('Transfert', 0, ['is_recursive' => 1]);
      $person = $this->person('Transfert', $grouping);
      $place = $this->place('Transfert', $grouping);
      $withUser = $this->asset('avec détenteur', ['users_id' => $person->getID()]);
      $withPlace = $this->asset('avec lieu', ['locations_id' => $place->getID()]);
      self::assertCount(2, $this->names(GroupingStats::ASSETS, $grouping));

      (new Transfer())->moveItems([Computer::class => [$withUser => $withUser, $withPlace => $withPlace]], $target, ['keep_location' => 1]);

      $stats = new GroupingStats([$target]);
      self::assertSame(['avec détenteur'], array_column($stats->items(GroupingStats::ASSETS, $grouping, false, 0, 9)['rows'], 'name'));
      self::assertSame(['avec lieu'], array_column($stats->items(GroupingStats::ASSETS, GroupingStats::NONE, false, 0, 9)['rows'], 'name'));
      self::assertSame($grouping, GroupingAllocation::chosenFor($place), 'le lieu d\'origine ne change pas');
   }

   // -------------------------------------------------------------------------------- Affichage

   public function testThePagesEscapeNamesAndLinkEachNumber(): void {
      $boss = $this->person('<i>Chef</i>');
      $grouping = $this->grouping('<b>Direction</b>', 0, ['users_id' => $boss->getID(), 'comment' => '<u>Note</u>']);
      $child = $this->grouping('Service', $grouping);
      $person = $this->person('<b>Agent</b>', $child);
      $this->asset('<b>PC</b>', ['users_id' => $person->getID()]);
      $stats = new GroupingStats([$this->entityId]);
      $rows = GroupingReport::forDisplay($stats, $stats->rows(), true);
      self::assertCount(3, $rows);
      $shared = ['self_url' => '/page', 'query' => ['entities_id' => -1, 'itemtype' => ''],
         'shows' => ['locations' => true, 'people' => true, 'value' => true, 'residual' => true]];
      $twig = \Glpi\Application\View\TemplateRenderer::getInstance();
      $common = $shared + ['rows' => $rows, 'total' => GroupingReport::cell($stats, GroupingStats::grandTotal($stats->rows())), 'all' => GroupingStats::ALL,
         'enabled' => true, 'has_groupings' => true, 'ignored' => 1, 'entity_choices' => [], 'itemtypes' => $stats->itemtypes(),
         'can_open_form' => true, 'form_url' => '/f', 'groupings_url' => '/g', 'add_url' => '/a'];
      $html = $twig->render('@assetsign/grouping_stats.html.twig', $common)
         . $twig->render('@assetsign/grouping_detail.html.twig', $common)
         . $twig->render('@assetsign/grouping_items.html.twig', $shared + [
            'items' => $stats->items(GroupingStats::ASSETS, $grouping, true, 0, 10), 'kind' => 'assets', 'children' => true,
            'params' => ['grouping' => $grouping], 'start' => 0, 'limit' => 10,
         ])
         . $twig->render('@assetsign/_grouping_field.html.twig', GroupingAllocation::formField($person));
      self::assertStringContainsString('&lt;b&gt;Direction', $html);
      self::assertStringNotContainsString('<b>', $html);
      self::assertStringNotContainsString('<i>Chef', $html);
      self::assertStringNotContainsString('<u>', $html);
      self::assertStringContainsString('list=assets&amp;grouping=' . $grouping . '&amp;children=1', $html);
      self::assertStringContainsString('list=unpriced&amp;grouping=' . $child, $html);
   }

   public function testTheExportIsLoggedAndNeutralizesFormulas(): void {
      $grouping = $this->grouping('=1+1');
      $stats = new GroupingStats([$this->entityId]);
      self::assertStringContainsString("'=1+1", GroupingReport::toCsv($stats, [$this->rows()[$grouping]]));
      $before = countElementsInTable('glpi_events');
      GroupingReport::logExport(1);
      self::assertSame($before + 1, countElementsInTable('glpi_events'));
   }

   // --------------------------------------------------------- Filtre de la page Dotations (issue #711)

   /** @var list<int> comptes de l'instance, hors du test */
   private array $others = [];

   /** @return list<int> personnes ou lieux du test listés par la page Dotations */
   private function listed(string $target, mixed $grouping): array {
      $compliance = new EquipmentCompliance($target);
      $ids = array_column($compliance->filter(EquipmentCompliance::readFilters(['grouping' => $grouping, 'status' => EquipmentCompliance::NONE])), 'id');
      sort($ids);

      return array_values(array_diff($ids, $this->others));
   }

   public function testTheExpectedEquipmentPageFiltersPeopleAndPlacesByGrouping(): void {
      $this->others = $this->listed(User::class, 0);
      $direction = $this->grouping('Direction');
      $service = $this->grouping('Service', $direction);
      $other = $this->grouping('Autre');
      $boss = $this->person('Chef', $direction)->getID();
      $agent = $this->person('Agent', $service)->getID();
      $stranger = $this->person('Ailleurs', $other)->getID();
      $nobody = $this->person('Sans')->getID();
      $building = $this->place('Batiment', $direction);
      $office = $this->place('Bureau', 0, $building->getID())->getID();
      $room = $this->place('Salle', $service)->getID();
      $outside = $this->place('Dehors')->getID();

      self::assertSame([$boss, $agent], $this->listed(User::class, $direction), 'Enfants compris, pas les autres.');
      self::assertSame([$agent], $this->listed(User::class, (string) $service));
      self::assertSame([$stranger], $this->listed(User::class, $other));
      self::assertSame([$nobody], $this->listed(User::class, EquipmentCompliance::WITHOUT_GROUPING));
      self::assertSame([$building->getID(), $office, $room], $this->listed(Location::class, $direction), 'Héritage du bâtiment compris.');
      self::assertSame([$outside], $this->listed(Location::class, EquipmentCompliance::WITHOUT_GROUPING));
      self::assertSame([$boss, $agent, $stranger, $nobody], $this->listed(User::class, 0));
   }

   public function testTheGroupingFilterIgnoresWhatCannotBeSeen(): void {
      $this->others = $this->listed(User::class, 0);
      $mine = $this->grouping('Visible');
      $elsewhere = $this->entity('PHPUnit ailleurs');
      $this->activate([$this->entityId, $elsewhere]);
      $hidden = $this->grouping('Cache', 0, ['entities_id' => $elsewhere]);
      $this->activate([$this->entityId]);
      $person = $this->person('Rattachee', $mine)->getID();
      $odd = $this->person('Cachee')->getID();
      $this->insert(GroupingAllocation::TABLE, ['itemtype' => User::class, 'items_id' => $odd, GroupingAllocation::FIELD => $hidden]);

      self::assertSame([EquipmentCompliance::WITHOUT_GROUPING, $mine], array_keys(EquipmentCompliance::groupingChoices()));
      foreach ([$hidden, 999999999, 'x', ['a']] as $forged) {
         self::assertSame(0, EquipmentCompliance::readFilters(['grouping' => $forged])['grouping']);
      }
      self::assertSame([$person, $odd], $this->listed(User::class, $hidden), 'Un filtre inconnu est ignoré.');
      self::assertSame([], $this->listed(User::class, EquipmentCompliance::WITHOUT_GROUPING), 'Un regroupement masqué n\'est pas « aucun ».');

      global $DB;
      $DB->update(Config::getTable(), ['enable_groupings' => 0], ['enable_groupings' => 1]);
      self::assertSame([], EquipmentCompliance::groupingChoices());
      self::assertSame(0, EquipmentCompliance::readFilters(['grouping' => $mine])['grouping']);
   }

   public function testTheGroupingFilterStaysOnEveryPageAndInTheExport(): void {
      $grouping = $this->grouping('<b>Direction</b>');
      foreach (['Un', 'Deux'] as $name) {
         $this->person($name, $grouping);
      }
      $this->person('Exclue');
      $filters = EquipmentCompliance::readFilters(['grouping' => $grouping, 'status' => EquipmentCompliance::NONE]);
      foreach ([User::class, Location::class] as $target) {
         $compliance = new EquipmentCompliance($target);
         $rows = $compliance->filter($filters);
         $html = \Glpi\Application\View\TemplateRenderer::getInstance()->render('@assetsign/equipment_compliance.html.twig', [
            'target' => $target, 'target_labels' => [], 'is_user' => $target === User::class, 'stats' => $compliance->stats(),
            'status_labels' => EquipmentCompliance::statusLabels(), 'filters' => $filters, 'groupings' => EquipmentCompliance::groupingChoices(),
            'rows' => EquipmentAllocation::forDisplay($target === User::class ? array_slice($rows, 0, 1) : $rows, $target),
            'count' => count($rows), 'start' => 0, 'limit' => 1, 'self_url' => '/x', 'profiles_url' => '', 'search_url' => '/y',
            'group_dropdown_safe_html' => '',
         ]);
         self::assertMatchesRegularExpression('/<option value="' . $grouping . '" selected>&lt;b&gt;Direction/', $html);
         self::assertStringNotContainsString('<b>Direction', $html);
         if ($target === User::class) {
            self::assertCount(2, $rows);
            self::assertStringContainsString('grouping=' . $grouping, $html, 'Le filtre est gardé par la pagination.');
            self::assertStringNotContainsString('Exclue', $compliance->toCsv($rows));
         }
      }
   }
}
