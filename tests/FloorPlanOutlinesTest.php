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

use Computer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\FloorPlanAssets;
use GlpiPlugin\Assetsign\FloorPlanOutlines;
use GlpiPlugin\Assetsign\Image\SafeImage;
use GlpiPlugin\Assetsign\Install\Backup;
use GlpiPlugin\Assetsign\Profile;
use Location;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #657 : plan hérité d'un lieu parent, contour des lieux contenus, cas limites et droits.
 */
final class FloorPlanOutlinesTest extends AssetsignTestCase
{
   private const SQUARE = [[10.0, 10.0], [30.0, 10.0], [30.0, 30.0], [10.0, 30.0]];
   private const LARGE = [[5.0, 5.0], [60.0, 5.0], [60.0, 60.0], [5.0, 60.0]];

   private int $entityId;

   private Location $building;

   private Location $floor;

   private Location $area;

   private Location $office;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['glpigroups'] ??= [];
      $this->entityId = $this->newEntity();
      $this->activate([$this->entityId]);
      $this->building = $this->location('Batiment');
      $this->floor = $this->location('Etage', $this->building);
      $this->area = $this->location('Secteur', $this->floor);
      $this->office = $this->location('Bureau', $this->area);
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function newEntity(): int {
      global $DB;
      $id = $this->createTestEntity(0, 'PHPUnit contours ' . random_int(1, mt_getrandmax()));
      $DB->updateOrInsert(Config::getTable(), ['enable_floor_plans' => 1, 'entities_id' => $id], ['entities_id' => $id]);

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

   private function plan(Location $location): FloorPlan {
      $path = (string) tempnam(sys_get_temp_dir(), 'phpunit-contour-');
      imagepng(imagecreatetruecolor(400, 200), $path);
      try {
         FloorPlan::store($location, $path);
      } finally {
         @unlink($path);
      }
      $plan = FloorPlan::forLocation($location->getID());
      self::assertNotNull($plan);

      return $plan;
   }

   /** @return array<string, array<string, mixed>> contours visibles, par nom de lieu */
   private function shown(FloorPlan $plan, ?Location $current = null): array {
      return array_column(FloorPlanOutlines::load($plan, $current), null, 'name');
   }

   private static function stored(FloorPlan $plan): int {
      return countElementsInTable(FloorPlanOutlines::TABLE, [FloorPlanOutlines::PLAN_FIELD => $plan->getID()]);
   }

   private static function html(Location $location): string {
      ob_start();
      self::assertTrue(FloorPlan::displayTabContentForItem($location));

      return (string) ob_get_clean();
   }

   public function testNearestParentPlanIsInheritedAtAnyDepth(): void {
      self::assertNull(FloorPlan::tabData($this->office)['source']);
      self::assertNull(FloorPlan::tabData($this->office)['plan']);

      $building = $this->plan($this->building);
      self::assertSame($building->getID(), FloorPlan::tabData($this->office)['plan']['id']);
      $floor = $this->plan($this->floor);
      $data = FloorPlan::tabData($this->office);
      self::assertSame($floor->getID(), $data['plan']['id']);
      self::assertTrue($data['has_file']);
      self::assertSame($this->floor->fields['completename'], $data['source']['name']);
      self::assertStringContainsString('id=' . $this->floor->getID(), $data['source']['url']);

      // Le plan du lieu passe devant ; le retirer fait revenir le plan hérité.
      $own = $this->plan($this->office);
      self::assertSame($own->getID(), FloorPlan::tabData($this->office)['plan']['id']);
      self::assertNull(FloorPlan::tabData($this->office)['source']);
      $own->remove();
      self::assertSame($floor->getID(), FloorPlan::tabData($this->office)['plan']['id']);

      $html = self::html($this->office);
      self::assertStringContainsString('data-plan-source', $html);
      self::assertStringContainsString('data-outline-edit="' . $this->office->getID() . '"', $html);
      self::assertStringNotContainsString('name="delete_plan"', $html);
      self::assertStringContainsString('name="upload"', $html);
      self::assertStringNotContainsString('data-plan-source', self::html($this->floor));
   }

   public function testMissingImageOfTheParentIsSaid(): void {
      $plan = $this->plan($this->floor);
      SafeImage::deleteDocument((int) $plan->fields['documents_id']);
      $html = self::html($this->office);
      self::assertStringContainsString('data-assetsign-plan="empty"', $html);
      self::assertStringContainsString('id=' . $this->floor->getID(), $html);
   }

   public function testInheritedPlanShowsOnlyTheEquipmentOfTheOpenLocation(): void {
      global $DB;
      $plan = $this->plan($this->floor);
      $ids = [];
      foreach (['PC etage' => $this->floor, 'PC secteur' => $this->area, 'PC bureau' => $this->office] as $name => $place) {
         $DB->insert('glpi_computers', ['name' => $name, 'entities_id' => $this->entityId, 'locations_id' => $place->getID()]);
         $ids[$name] = (int) $DB->insertId();
      }
      $names = static fn (Location $location): array => array_column(FloorPlan::tabData($location)['assets'], 'name');
      self::assertEqualsCanonicalizing(['PC etage', 'PC secteur', 'PC bureau'], $names($this->floor));
      self::assertEqualsCanonicalizing(['PC secteur', 'PC bureau'], $names($this->area));
      self::assertSame(['PC bureau'], $names($this->office));

      // Placé depuis le bureau, il est au même endroit sur le plan de l'étage.
      FloorPlanAssets::place($plan, FloorPlanAssets::placeable($plan, Computer::class, $ids['PC bureau']), 12.0, 34.0);
      foreach ([$this->office, $this->floor] as $place) {
         $asset = array_column(FloorPlan::tabData($place)['assets'], null, 'name')['PC bureau'];
         self::assertSame([12.0, 34.0], [$asset['x'], $asset['y']]);
      }
   }

   public function testOneOutlinePerLocationAndPlan(): void {
      $floor = $this->plan($this->floor);
      $building = $this->plan($this->building);
      FloorPlanOutlines::save($floor, $this->office, self::LARGE);
      FloorPlanOutlines::save($floor, $this->office, self::SQUARE);
      FloorPlanOutlines::save($building, $this->office, self::LARGE);
      self::assertSame([1, 1], [self::stored($floor), self::stored($building)]);
      self::assertSame('10,10 30,10 30,30 10,30', $this->shown($floor)['Bureau']['points']);
      self::assertSame([20.0, 20.0], $this->shown($floor)['Bureau']['label']);

      $before = countElementsInTable('glpi_logs', ['itemtype' => Location::class, 'items_id' => $this->office->getID()]);
      FloorPlanOutlines::erase($floor, $this->office);
      FloorPlanOutlines::erase($floor, $this->office);
      self::assertSame([0, 1], [self::stored($floor), self::stored($building)]);
      self::assertSame($before + 1, countElementsInTable('glpi_logs', ['itemtype' => Location::class, 'items_id' => $this->office->getID()]));
   }

   public function testSmallestOutlineIsOnTopAndTheOpenLocationIsAlwaysListed(): void {
      $plan = $this->plan($this->floor);
      FloorPlanOutlines::save($plan, $this->office, self::SQUARE);
      FloorPlanOutlines::save($plan, $this->area, self::LARGE);
      $other = $this->location('Autre bureau', $this->floor);
      $shown = $this->shown($plan, $other);
      self::assertSame(['Secteur', 'Bureau', 'Autre bureau'], array_keys($shown));
      self::assertSame(['', 'Secteur', ''], array_column($shown, 'parents'));
      self::assertSame([false, false, true], array_column($shown, 'current'));
      self::assertSame('', $shown['Autre bureau']['points']);
      self::assertSame(['Secteur', 'Bureau'], array_keys($this->shown($plan)));
      self::assertTrue($shown['Bureau']['can_edit']);
      self::assertStringContainsString('id=' . $this->office->getID(), $shown['Bureau']['url']);
   }

   /** @return array<string, array{mixed, list<array{float, float}>|null}> */
   public static function receivedPoints(): array {
      return [
         'triangle'           => ['[[0,0],[50,0],[0,50]]', [[0.0, 0.0], [50.0, 0.0], [0.0, 50.0]]],
         'ramené dans l\'image' => ['[[-20,0],[150.123,0],[0,50.126]]', [[0.0, 0.0], [100.0, 0.0], [0.0, 50.13]]],
         'point répété'       => ['[[0,0],[0,0],[50,0],[0,50]]', [[0.0, 0.0], [50.0, 0.0], [0.0, 50.0]]],
         'deux points'        => ['[[0,0],[50,50]]', null],
         'aplati'             => ['[[0,0],[20,20],[50,50]]', null],
         'trop de points'     => [(string) json_encode(array_map(static fn (int $i): array => [$i % 100, $i], range(0, FloorPlanOutlines::MAX_POINTS))), null],
         'trop long'          => [str_repeat(' ', 100_000) . '[[0,0],[50,0],[0,50]]', null],
         'texte'              => ['[["a",0],[50,0],[0,50]]', null],
         'trois valeurs'      => ['[[0,0,1],[50,0,1],[0,50,1]]', null],
         'clés'               => ['{"a":[0,0],"b":[50,0],"c":[0,50]}', null],
         'coordonnées nommées' => ['[{"x":0,"y":0},{"x":50,"y":0},{"x":0,"y":50}]', null],
         'pas du JSON'        => ['0,0 50,0 0,50', null],
         'tableau'            => [[[0, 0], [50, 0], [0, 50]], null],
         'absent'             => [null, null],
      ];
   }

   /** @param list<array{float, float}>|null $expected */
   #[DataProvider('receivedPoints')]
   public function testReceivedPointsAreCheckedAndBounded(mixed $received, ?array $expected): void {
      self::assertSame($expected, FloorPlanOutlines::points($received));
   }

   public function testNameStaysInsideAnLShape(): void {
      $shape = FloorPlanOutlines::shape([[0.0, 0.0], [10.0, 0.0], [10.0, 90.0], [100.0, 90.0], [100.0, 100.0], [0.0, 100.0]]);
      self::assertSame([5.0, 50.0], $shape['label']);
   }

   public function testMovedLocationLeavesThePlanAndComesBack(): void {
      $plan = $this->plan($this->floor);
      FloorPlanOutlines::save($plan, $this->office, self::SQUARE);
      $elsewhere = $this->location('Autre etage', $this->building);
      foreach ([[$elsewhere, []], [$this->floor, ['Bureau']]] as [$parent, $expected]) {
         self::assertTrue($this->office->update(['id' => $this->office->getID(), 'locations_id' => $parent->getID()]));
         self::assertSame($expected, array_keys($this->shown($plan)));
         self::assertSame(1, self::stored($plan));
      }
      $this->office->update(['id' => $this->office->getID(), 'locations_id' => $elsewhere->getID()]);
      $this->expectException(NotFoundHttpException::class);
      FloorPlanOutlines::drawable($plan, $this->office->getID());
   }

   public function testReplacedPlanKeepsOutlinesAndDeletionsRemoveThem(): void {
      $plan = $this->plan($this->floor);
      FloorPlanOutlines::save($plan, $this->office, self::SQUARE);
      FloorPlanOutlines::save($plan, $this->area, self::LARGE);
      self::assertSame($plan->getID(), $this->plan($this->floor)->getID());
      self::assertSame(2, self::stored($plan));
      plugin_assetsign_location_purge($this->office);
      self::assertSame(['Secteur'], array_keys($this->shown($plan)));
      self::assertSame(1, self::stored($plan));
      $plan->remove();
      self::assertSame(0, self::stored($plan));
   }

   public function testLocationOfAnotherEntityIsHidden(): void {
      $other = $this->newEntity();
      $this->activate([$this->entityId, $other]);
      $plan = $this->plan($this->floor);
      $foreignArea = $this->location('Secteur B', $this->floor, $other);
      $foreign = $this->location('Bureau B', $foreignArea, $other);
      $mine = $this->location('Bureau A', $foreignArea);
      foreach ([$foreignArea, $foreign, $mine] as $place) {
         FloorPlanOutlines::save($plan, $place, self::SQUARE);
      }
      self::assertSame('Secteur B', $this->shown($plan)['Bureau A']['parents']);

      $this->activate([$this->entityId]);
      $shown = $this->shown($plan);
      self::assertSame(['Bureau A'], array_keys($shown));
      self::assertSame('', $shown['Bureau A']['parents']);
      self::assertStringNotContainsString('Bureau B', self::html($this->floor));
      try {
         FloorPlanOutlines::drawable($plan, $foreign->getID());
         self::fail('contour accepté');
      } catch (NotFoundHttpException) {
         self::assertSame(3, self::stored($plan));
      }

      // Du lieu de l'autre entité : le plan du parent illisible n'est ni montré ni nommé.
      $this->activate([$other]);
      $data = FloorPlan::tabData($foreign);
      self::assertNull($data['source']);
      self::assertNull($data['plan']);
      self::assertSame([], $data['outlines']);
      $html = self::html($foreign);
      self::assertStringNotContainsString('id=' . $this->floor->getID(), $html);
      self::assertStringNotContainsString('Etage', $html);
   }

   public function testDrawingFollowsTheRightsOfThePlan(): void {
      $plan = $this->plan($this->floor);
      self::assertSame($this->office->getID(), FloorPlanOutlines::drawable($plan, $this->office->getID())->getID());
      foreach ([0, $this->floor->getID(), $this->building->getID()] as $outside) {
         try {
            FloorPlanOutlines::drawable($plan, $outside);
            self::fail('lieu accepté');
         } catch (NotFoundHttpException) {
            self::assertSame(0, self::stored($plan));
         }
      }
      $_SESSION['glpiactiveprofile']['location'] = READ;
      self::assertFalse($this->shown($plan, $this->office)['Bureau']['can_edit']);
      self::assertStringNotContainsString('data-outline-edit=', self::html($this->office));
      $this->expectException(AccessDeniedHttpException::class);
      FloorPlanOutlines::drawable($plan, $this->office->getID());
   }

   public function testPlanOwnerOffersThePlacesToDraw(): void {
      $plan = $this->plan($this->floor);
      FloorPlanOutlines::save($plan, $this->area, self::LARGE);
      $this->location('Hors du plan', $this->building);
      $toDraw = FloorPlanOutlines::toDraw($plan, FloorPlanOutlines::load($plan));
      self::assertSame([['Bureau', 'Secteur', '']], array_map(static fn (array $p): array => [$p['name'], $p['parents'], $p['points']], $toDraw['places']));
      self::assertFalse($toDraw['truncated']);
      self::assertSame(['Secteur', 'Bureau'], array_column(FloorPlan::tabData($this->floor)['outlines'], 'name'));
      self::assertSame(['Secteur', 'Bureau'], array_column(FloorPlan::tabData($this->office)['outlines'], 'name'));

      $html = self::html($this->floor);
      self::assertStringContainsString('data-pick="' . $this->office->getID() . '"', $html);
      self::assertStringContainsString('data-pick="' . $this->area->getID() . '"', $html);
      self::assertStringNotContainsString('data-pick=', self::html($this->office));

      // Lieu lisible mais pas modifiable : rien à dessiner.
      $_SESSION['glpiactiveprofile']['location'] = READ;
      self::assertSame([], FloorPlanOutlines::toDraw($plan, [])['places']);
      self::assertStringNotContainsString('data-pick', self::html($this->floor));
      $_SESSION['glpiactiveprofile']['location'] = ALLSTANDARDRIGHT;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      self::assertSame([], FloorPlanOutlines::toDraw($plan, [])['places']);
   }

   public function testPlanOpensWhenEveryPlaceIsDrawn(): void {
      $plan = $this->plan($this->area);
      FloorPlanOutlines::save($plan, $this->office, [[10, 10], [30, 10], [30, 30]]);

      self::assertSame(['places' => [], 'truncated' => false], FloorPlanOutlines::toDraw($plan, FloorPlanOutlines::load($plan)));
      self::assertStringContainsString('assetsign-plan-stage', self::html($this->area));
   }

   public function testPlacesToDrawStayInTheEntityAndAreLimited(): void {
      global $DB;
      $other = $this->newEntity();
      $this->activate([$this->entityId, $other]);
      $plan = $this->plan($this->floor);
      $this->location('Bureau B', $this->floor, $other);
      self::assertContains('Bureau B', array_column(FloorPlanOutlines::toDraw($plan, [])['places'], 'name'));
      $this->activate([$this->entityId]);
      self::assertSame(['Secteur', 'Bureau'], array_column(FloorPlanOutlines::toDraw($plan, [])['places'], 'name'));
      self::assertStringNotContainsString('Bureau B', self::html($this->floor));

      // Fonction désactivée dans l'entité du lieu contenu : il n'est pas proposé.
      $DB->update(Config::getTable(), ['enable_floor_plans' => 0], ['entities_id' => $other]);
      $this->activate([$this->entityId, $other]);
      self::assertNotContains('Bureau B', array_column(FloorPlanOutlines::toDraw($plan, [])['places'], 'name'));
   }

   public function testListOfPlacesToDrawIsLimited(): void {
      global $DB;
      // Lieux créés avant toute lecture de l'arborescence de cet étage, que GLPI garde en cache.
      $large = $this->location('Grand etage', $this->building);
      for ($i = 0; $i <= FloorPlanOutlines::MAX_TO_DRAW; $i++) {
         $DB->insert('glpi_locations', ['name' => "S$i", 'completename' => "S$i", 'entities_id' => $this->entityId, 'locations_id' => $large->getID(), 'level' => 3]);
      }
      $toDraw = FloorPlanOutlines::toDraw($this->plan($large), []);
      self::assertTrue($toDraw['truncated']);
      self::assertCount(FloorPlanOutlines::MAX_TO_DRAW, $toDraw['places']);
      self::assertSame(FloorPlanOutlines::MAX_TO_DRAW, FloorPlan::tabData($large)['draw_limit']);
      self::assertSame(FloorPlanOutlines::MAX_TO_DRAW, substr_count(self::html($large), 'data-pick="'));
   }

   public function testNamesAreEscaped(): void {
      $plan = $this->plan($this->floor);
      $office = $this->location('x"><img src=x onerror=alert(1)>', $this->floor);
      FloorPlanOutlines::save($plan, $office, self::SQUARE);
      foreach ([$this->floor, $office] as $place) {
         $html = self::html($place);
         self::assertStringNotContainsString('<img src=x', $html);
         self::assertStringContainsString('points="10,10 30,10 30,30 10,30"', $html);
      }
   }

   public function testTableIsPartOfTheBackup(): void {
      self::assertContains(FloorPlanOutlines::TABLE, Backup::TABLES);
   }
}
