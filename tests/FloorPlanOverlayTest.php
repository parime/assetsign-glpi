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

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentCompliance;
use GlpiPlugin\Assetsign\EquipmentExemption;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\FloorPlanOutlines;
use GlpiPlugin\Assetsign\FloorPlanOverlay;
use GlpiPlugin\Assetsign\Grouping;
use GlpiPlugin\Assetsign\GroupingAllocation;
use GlpiPlugin\Assetsign\Profile;
use Location;
use Migration;

/**
 * Issues #701 et #703 : dotation et regroupement des lieux sur un plan.
 */
final class FloorPlanOverlayTest extends AssetsignTestCase
{
   private const SQUARE = [[10.0, 10.0], [30.0, 10.0], [30.0, 30.0], [10.0, 30.0]];

   private int $entityId;

   private Location $floor;

   private FloorPlan $plan;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      global $DB;
      parent::setUp();
      // Ni les profils ni les regroupements de l'instance ; annulé avec la transaction du test.
      foreach ([EquipmentAllocation::TABLE, EquipmentProfile::getTable(), GroupingAllocation::TABLE, Grouping::getTable()] as $table) {
         $DB->delete($table, ['id' => ['>', 0]]);
      }
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['glpigroups'] ??= [];
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
      $this->entityId = $this->newEntity();
      $this->activate([$this->entityId]);
      $this->floor = $this->location('Etage');
      $path = (string) tempnam(sys_get_temp_dir(), 'phpunit-calque-');
      imagepng(imagecreatetruecolor(400, 200), $path);
      FloorPlan::store($this->floor, $path);
      @unlink($path);
      $plan = FloorPlan::forLocation($this->floor->getID());
      self::assertNotNull($plan);
      $this->plan = $plan;
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function newEntity(int $groupings = 1): int {
      global $DB;
      $id = $this->createTestEntity(0, 'PHPUnit calque ' . random_int(1, mt_getrandmax()));
      $DB->updateOrInsert(Config::getTable(), [
         'enable_floor_plans' => 1, 'enable_groupings' => $groupings, 'managed_itemtypes' => '["Computer"]', 'entities_id' => $id,
      ], ['entities_id' => $id]);

      return $id;
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   private function location(string $name, ?Location $parent = null, ?int $entityId = null): Location {
      $location = new Location();
      $id = (int) $location->add(['name' => $name, 'locations_id' => $parent?->getID() ?? 0, 'entities_id' => $entityId ?? $this->entityId]);
      self::assertGreaterThan(0, $id);
      $location->getFromDB($id);

      return $location;
   }

   /** Bureau dessiné sur le plan, avec ce profil et ce regroupement s'il y en a. */
   private function office(string $name, int $profile = 0, int $grouping = 0, ?Location $parent = null, ?int $entityId = null): Location {
      global $DB;
      $office = $this->location($name, $parent ?? $this->floor, $entityId);
      FloorPlanOutlines::save($this->plan, $office, self::SQUARE);
      $key = ['itemtype' => Location::class, 'items_id' => $office->getID()];
      if ($profile > 0) {
         $DB->insert(EquipmentAllocation::TABLE, $key + [EquipmentAllocation::PROFILE_FIELD => $profile]);
      }
      if ($grouping > 0) {
         $DB->insert(GroupingAllocation::TABLE, $key + [GroupingAllocation::FIELD => $grouping]);
      }

      return $office;
   }

   /**
    * @param array<string, int> $lines
    * @param array<string, mixed> $extra
    */
   private function profile(array $lines = [], array $extra = []): int {
      $id = (new EquipmentProfile())->add($extra + [
         'name' => 'PHPUnit salle', 'entities_id' => $this->entityId, 'is_recursive' => 0, 'is_active' => 1,
         'target_itemtype' => Location::class, 'max_exemption_days' => 90,
         '_lines_type' => array_keys($lines), '_lines_quantity' => array_values($lines),
      ]);
      self::assertIsInt($id);

      return $id;
   }

   /** @param array<string, mixed> $extra */
   private function grouping(string $name, string $color = '', array $extra = []): int {
      $id = (new Grouping())->add($extra + ['name' => $name, 'color' => $color, 'entities_id' => $this->entityId, 'is_recursive' => 0]);
      self::assertIsInt($id);

      return $id;
   }

   private function show(string ...$options): void {
      FloorPlanOverlay::save($this->plan, array_fill_keys($options, '1'));
      $this->plan->getFromDB($this->plan->getID());
   }

   /** @return array<string, array<string, mixed>> lieux du plan, par nom */
   private function places(?Location $tab = null): array {
      return array_column(FloorPlan::tabData($tab ?? $this->floor)['outlines'], null, 'name');
   }

   /** @return array<string, int> légende : clé => nombre de lieux */
   private function legend(): array {
      return array_column(FloorPlan::tabData($this->floor)['legend'], 'count', 'key');
   }

   private static function html(Location $location): string {
      ob_start();
      self::assertTrue(FloorPlan::displayTabContentForItem($location));

      return (string) ob_get_clean();
   }

   // --------------------------------------------------------------------------------- Options

   public function testNothingIsShownByDefault(): void {
      $this->office('Vide', $this->profile(['Phone:0' => 1]), $this->grouping('Service', '#ff0000'));
      foreach (FloorPlanOverlay::OPTIONS as $option) {
         self::assertSame(0, (int) $this->plan->fields[$option]);
      }
      self::assertSame([], $this->legend());
      self::assertSame('', $this->places()['Vide']['compliance']);
      self::assertNull($this->places()['Vide']['grouping']);
      $html = self::html($this->floor);
      foreach (['data-plan-badge', 'data-plan-legend', 'is-grouped', 'floorplan-overlay.js'] as $absent) {
         self::assertStringNotContainsString($absent, $html);
      }
      self::assertStringContainsString('name="plan_options"', $html);
   }

   public function testEachOptionIsSavedForItsPlanAndLoggedOnce(): void {
      $logs = fn (): int => countElementsInTable('glpi_logs', ['itemtype' => Location::class, 'items_id' => $this->floor->getID()]);
      $this->profile();
      $before = $logs();
      $this->show(FloorPlanOverlay::GAPS, FloorPlanOverlay::GROUPINGS);
      self::assertSame([1, 0, 1], array_map(fn (string $option): int => (int) $this->plan->fields[$option], FloorPlanOverlay::OPTIONS));
      $this->show(FloorPlanOverlay::GAPS, FloorPlanOverlay::GROUPINGS);
      self::assertSame($before + 1, $logs());
      $this->show();
      self::assertSame([0, 0, 0], array_map(fn (string $option): int => (int) $this->plan->fields[$option], FloorPlanOverlay::OPTIONS));
   }

   public function testAnOptionWithoutEffectIsExplainedAndKeepsItsValue(): void {
      global $DB;
      $this->profile();
      $this->show(...FloorPlanOverlay::OPTIONS);
      self::assertSame([true, true, true], array_column(FloorPlanOverlay::formOptions($this->plan), 'available'));
      self::assertSame(['', '', ''], array_column(FloorPlanOverlay::formOptions($this->plan), 'help'));

      $DB->delete(EquipmentProfile::getTable(), ['id' => ['>', 0]]);
      $DB->update(Config::getTable(), ['enable_groupings' => 0], ['id' => ['>', 0]]);
      $options = FloorPlanOverlay::formOptions($this->plan);
      self::assertSame([false, false, false], array_column($options, 'available'));
      self::assertNotContains('', array_column($options, 'help'));
      self::assertSame([], $this->legend());
      // Cases grisées : le navigateur ne les envoie pas.
      $this->show();
      self::assertSame([1, 1, 1], array_map(fn (string $option): int => (int) $this->plan->fields[$option], FloorPlanOverlay::OPTIONS));
   }

   public function testOnlyWhoManagesThePlanChoosesOnItsOwnTab(): void {
      $office = $this->office('Bureau', $this->profile(['Phone:0' => 1]));
      $this->show(FloorPlanOverlay::GAPS);
      // Plan hérité : même information, sans les réglages.
      self::assertSame('ko', $this->places($office)['Bureau']['compliance']);
      self::assertStringNotContainsString('name="plan_options"', self::html($office));

      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      $html = self::html($this->floor);
      self::assertStringNotContainsString('name="plan_options"', $html);
      self::assertStringContainsString('data-plan-badge="' . $office->getID() . '"', $html);
   }

   // -------------------------------------------------------------------------------- Dotation

   public function testGapsAndMissingAllocationsAreTwoChoices(): void {
      $expected = $this->profile(['Phone:0' => 1]);
      $this->office('Salle juste', $this->profile());
      $this->office('Ecart', $expected);
      $this->office('Sans profil');
      $off = $this->office('Profil coupe', $this->profile([], ['is_active' => 0]));
      $exempt = $this->office('Derogation', $expected);
      self::assertSame('', EquipmentExemption::grant($exempt, $expected, 10, 'Essai'));

      $seen = fn (): array => array_map(static fn (array $place): string => $place['compliance'], $this->places());
      $this->show(FloorPlanOverlay::GAPS);
      self::assertEquals(['Salle juste' => '', 'Ecart' => 'ko', 'Sans profil' => '', 'Profil coupe' => '', 'Derogation' => ''], $seen());
      self::assertSame(['ko' => 1], $this->legend());
      $this->show(FloorPlanOverlay::WITHOUT);
      self::assertEquals(['Salle juste' => '', 'Ecart' => '', 'Sans profil' => 'none', 'Profil coupe' => 'none', 'Derogation' => ''], $seen());
      self::assertSame(['none' => 2], $this->legend());
      $this->show(FloorPlanOverlay::GAPS, FloorPlanOverlay::WITHOUT);
      self::assertSame(['ko' => 1, 'none' => 2], $this->legend());

      $places = $this->places();
      self::assertSame(EquipmentCompliance::statusLabels()[EquipmentCompliance::MISSING], $places['Ecart']['compliance_text']);
      self::assertStringContainsString('PHPUnit salle', $places['Profil coupe']['compliance_text']);
      self::assertSame('', $places['Sans profil']['compliance_text']);
      self::assertStringContainsString('EquipmentAllocation', $places['Profil coupe']['allocation_url']);
      self::assertStringContainsString('id=' . $off->getID(), $places['Profil coupe']['allocation_url']);
   }

   public function testThePlanSaysTheSameAsTheAllocationsPage(): void {
      $this->office('Ecart', $this->profile(['Phone:0' => 1]));
      $this->office('Salle juste', $this->profile());
      $this->office('Sans profil');
      $all = (new EquipmentCompliance(Location::class))->rows();
      $ids = array_slice(array_keys($all), 0, 3);
      $some = (new EquipmentCompliance(Location::class, $ids))->rows();
      self::assertEqualsCanonicalizing($ids, array_keys($some));
      foreach ($some as $id => $row) {
         self::assertSame($all[$id], $row);
      }
   }

   public function testAPlaceToDrawHasItsIconReadyButIsNotCounted(): void {
      $place = $this->location('A dessiner', $this->floor);
      $this->profile();
      $this->show(FloorPlanOverlay::WITHOUT);
      self::assertSame(['none' => 0], $this->legend());
      self::assertSame('none', $this->places()['A dessiner']['compliance']);
      self::assertMatchesRegularExpression('/is-none d-none"[^>]*data-plan-badge="' . $place->getID() . '"/', self::html($this->floor));
   }

   // ---------------------------------------------------------------------------- Regroupements

   public function testPlacesTakeTheColorOfTheirGrouping(): void {
      $blue = $this->grouping('Informatique', '#3366FF');
      $plain = $this->grouping('Sans teinte');
      $area = $this->office('Secteur', 0, $blue);
      $this->office('Herite', 0, 0, $area);
      $this->office('Autre', 0, $plain);
      $this->office('Libre');
      $this->show(FloorPlanOverlay::GROUPINGS);

      $places = $this->places();
      self::assertSame('#3366ff', $places['Herite']['grouping']['color']);
      self::assertSame('Informatique', $places['Herite']['grouping']['name']);
      self::assertSame([true, false], [$places['Secteur']['is_container'], $places['Herite']['is_container']]);
      self::assertSame('', $places['Autre']['grouping']['color']);
      self::assertNull($places['Libre']['grouping']);
      self::assertSame(['g' . $blue => 2, 'g' . $plain => 1, 'g0' => 1], $this->legend());

      $html = self::html($this->floor);
      // Deux contours, deux lignes de la liste, une ligne de la légende.
      self::assertSame(5, substr_count($html, '--assetsign-grouping: #3366ff;'));
      self::assertStringContainsString('grouping.form.php?id=' . $plain, $html);
      self::assertStringNotContainsString('grouping.form.php?id=' . $blue, $html);
   }

   public function testAGroupingThatCannotBeSeenIsNotNamed(): void {
      $other = $this->newEntity();
      $this->activate([$this->entityId, $other]);
      $secret = $this->grouping('Service secret', '#ff0000', ['entities_id' => $other]);
      $this->office('Bureau', 0, $secret);
      $this->show(FloorPlanOverlay::GROUPINGS);
      self::assertSame('Service secret', $this->places()['Bureau']['grouping']['name']);

      $this->activate([$this->entityId]);
      self::assertNull($this->places()['Bureau']['grouping']);
      self::assertSame(['g-hidden' => 1], $this->legend());
      $html = self::html($this->floor);
      self::assertStringNotContainsString('Service secret', $html);
      self::assertStringNotContainsString('#ff0000', $html);
      self::assertStringNotContainsString('id=' . $secret, $html);
   }

   public function testAnEntityWithoutGroupingsIsNotColored(): void {
      $off = $this->newEntity(0);
      $this->activate([$this->entityId, $off]);
      $grouping = $this->grouping('Commun', '#00aa00');
      $this->office('Avec', 0, $grouping);
      $this->office('Option absente', 0, $grouping, null, $off);
      $this->show(FloorPlanOverlay::GROUPINGS);
      self::assertSame(['g' . $grouping => 1, 'g0' => 1], $this->legend());
   }

   public function testPlacesOfAnotherEntityAreNeitherShownNorCounted(): void {
      $other = $this->newEntity();
      $this->activate([$this->entityId, $other]);
      $this->profile();
      $this->office('Le mien');
      $this->office('Le leur', 0, 0, null, $other);
      $this->show(...FloorPlanOverlay::OPTIONS);
      self::assertSame(['ko' => 0, 'none' => 2, 'g0' => 2], $this->legend());
      $this->activate([$this->entityId]);
      self::assertSame(['ko' => 0, 'none' => 1, 'g0' => 1], $this->legend());
      self::assertStringNotContainsString('Le leur', self::html($this->floor));
   }

   // --------------------------------------------------------------------------------- Ensemble

   public function testBothOptionsTogetherAreWrittenNotOnlyDrawn(): void {
      $grouping = $this->grouping('Direction <b>"x"</b>', '#ffee00');
      $ko = $this->office('Ecart', $this->profile(['Phone:0' => 1]), $grouping);
      $none = $this->office('Sans profil', 0, $grouping);
      $this->show(...FloorPlanOverlay::OPTIONS);

      $html = self::html($this->floor);
      self::assertStringNotContainsString('<b>"x"', $html);
      self::assertMatchesRegularExpression('/class="[^"]*is-without is-grouped[^"]*" data-plan-outline="' . $none->getID() . '"/', $html);
      foreach ($this->places() as $place) {
         self::assertCount(2, $place['details']);
         self::assertStringContainsString(htmlspecialchars(implode('. ', $place['details'])), html_entity_decode($html) . $html);
      }
      foreach ([$ko, $none] as $office) {
         self::assertStringContainsString('data-plan-badge="' . $office->getID() . '"', $html);
      }
      self::assertSame(2, substr_count($html, 'data-plan-compliance='));
      self::assertSame(2, substr_count($html, 'data-plan-grouping'));
   }

   public function testTheNumberOfQueriesDoesNotDependOnThePlaces(): void {
      global $DB;
      $profile = $this->profile(['Phone:0' => 1]);
      $grouping = $this->grouping('Service', '#123456');
      $add = function (int $count) use ($profile, $grouping): void {
         for ($i = 0; $i < $count; $i++) {
            $this->office('Bureau ' . random_int(1, mt_getrandmax()), $i % 2 === 0 ? $profile : 0, $i % 3 === 0 ? $grouping : 0);
         }
      };
      $this->show(...FloorPlanOverlay::OPTIONS);
      $queries = function () use ($DB): int {
         $outlines = FloorPlanOutlines::load($this->plan);
         FloorPlanOverlay::apply($this->plan, $outlines);
         $status = static fn (): int => (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetch_assoc()['Value'];
         $before = $status();
         FloorPlanOverlay::apply($this->plan, $outlines);

         return $status() - $before;
      };
      $add(3);
      $few = $queries();
      $add(30);
      self::assertCount(33, FloorPlanOutlines::load($this->plan));
      self::assertSame($few, $queries());
   }

   // --------------------------------------------------------------------------------- Couleur

   public function testOnlyAColorIsStored(): void {
      foreach (['#AbCdEf' => '#abcdef', 'red' => '', '#fff' => '', '#abcdef;x:y' => '', "#abcdef\n" => ''] as $received => $stored) {
         $grouping = new Grouping();
         $grouping->getFromDB($this->grouping('C' . random_int(1, mt_getrandmax()), $received));
         self::assertSame($stored, $grouping->fields['color']);
      }
      self::assertSame('', Grouping::color(['#abcdef']));

      // Case décochée : la valeur du champ couleur, jamais vide, ne compte pas.
      $grouping = new Grouping();
      $grouping->getFromDB($this->grouping('Case', '#abcdef'));
      $grouping->update(['id' => $grouping->getID(), 'color' => '#112233', '_has_color' => '1']);
      self::assertSame('#112233', $grouping->fields['color']);
      $grouping->update(['id' => $grouping->getID(), 'comment' => 'sans couleur envoyée']);
      self::assertSame('#112233', $grouping->fields['color']);
      $grouping->update(['id' => $grouping->getID(), 'color' => '#112233', '_has_color' => '0']);
      self::assertSame('', $grouping->fields['color']);
   }

   public function testTheGroupingFormOffersTheColor(): void {
      $grouping = new Grouping();
      self::assertContains('color', array_column($grouping->getAdditionalFields(), 'name'));
      self::assertContains('color', array_column($grouping->rawSearchOptions(), 'field'));
      $render = static function (string $color) use ($grouping): string {
         $grouping->fields['color'] = $color;
         ob_start();
         $grouping->displaySpecificTypeField(0, ['type' => 'assetsign_color']);

         return (string) ob_get_clean();
      };
      self::assertStringContainsString('value="#abcdef"', $render('#abcdef'));
      self::assertMatchesRegularExpression('/id="assetsign-grouping-has-color" value="1" checked/', $render('#abcdef'));
      self::assertDoesNotMatchRegularExpression('/id="assetsign-grouping-has-color" value="1" checked/', $render(''));
   }

   // ----------------------------------------------------------------------------- Installation

   /** Base d'une version précédente : mêmes colonnes, aux mêmes places, que dans une installation neuve. */
   public function testUpgradedTablesAreTheSameAsNewOnes(): void {
      global $DB;
      $install = static function (): void {
         ob_start();
         FloorPlan::install(new Migration('test701'));
         Grouping::install(new Migration('test701'));
         ob_end_clean();
      };
      $columns = static fn (string $table): array => array_map(
         static fn (array $column): array => [$column['Field'], $column['Type'], $column['Null'], $column['Default']],
         array_values($DB->listFields($table, false))
      );
      $tables = [FloorPlan::getTable() => FloorPlanOverlay::OPTIONS, Grouping::getTable() => ['color']];
      $new = array_map($columns, array_combine(array_keys($tables), array_keys($tables)));
      // Le schéma ne change pas dans une transaction (validation implicite) : celle du test est annulée, puis
      // rouverte pour tearDown().
      $DB->rollBack();
      $kept = [];
      foreach ($tables as $table => $added) {
         $kept[$table] = iterator_to_array($DB->request(['SELECT' => ['id', ...$added], 'FROM' => $table]), false);
      }
      try {
         $migration = new Migration('test701');
         foreach ($tables as $table => $added) {
            self::assertSame([], array_diff($added, array_column($new[$table], 0)));
            foreach ($added as $column) {
               $migration->dropField($table, $column);
            }
            ob_start();
            $migration->migrationOneTable($table);
            ob_end_clean();
            self::assertFalse($DB->fieldExists($table, $added[0], false));
         }
         $install();
         $install();
         foreach ($new as $table => $expected) {
            self::assertSame($expected, $columns($table));
         }
      } finally {
         // Les colonnes et leurs valeurs restent en place, même si une assertion échoue.
         $install();
         foreach ($kept as $table => $rows) {
            foreach ($rows as $row) {
               $DB->update($table, $row, ['id' => $row['id']]);
            }
         }
         $DB->beginTransaction();
      }
   }
}
