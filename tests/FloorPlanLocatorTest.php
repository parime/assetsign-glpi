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
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\FloorPlanLocator;
use GlpiPlugin\Assetsign\FloorPlanOutlines;
use GlpiPlugin\Assetsign\Image\SafeImage;
use GlpiPlugin\Assetsign\TeamSpace;
use Location;

/**
 * Issue #668 : « Localiser » le matériel ou le bureau d'une personne. Le bouton n'existe que si le contour est
 * visible pour la personne connectée ; un responsable ne reçoit que le bureau de ses subordonnés directs.
 */
final class FloorPlanLocatorTest extends AssetsignTestCase
{
   private const SQUARE = [[10.0, 10.0], [30.0, 10.0], [30.0, 30.0], [10.0, 30.0]];

   private int $entityId;

   private Location $building;

   private Location $floor;

   private Location $office;

   private FloorPlan $plan;

   private int $managerId;

   private int $memberId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['glpigroups'] ??= [];
      $this->entityId = $this->entity();
      $this->activate([$this->entityId]);
      $this->building = $this->location('Batiment');
      $this->floor = $this->location('Etage', $this->building);
      $this->office = $this->location('Bureau', $this->location('Secteur', $this->floor));
      $this->plan = $this->plan($this->floor);
      FloorPlanOutlines::save($this->plan, $this->office, self::SQUARE);
      $this->managerId = $this->createTestUser('Rose', 'Responsable', ['entities_id' => $this->entityId]);
      $this->memberId = $this->person('Alix', $this->managerId, $this->office);
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function entity(): int {
      global $DB;
      $id = $this->createTestEntity(0, 'PHPUnit localiser ' . random_int(1, mt_getrandmax()));
      $DB->updateOrInsert(Config::getTable(), ['enable_floor_plans' => 1, 'enable_team_space' => 1, 'entities_id' => $id], ['entities_id' => $id]);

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
      self::assertTrue($location->getFromDB((int) $location->add([
         'name' => $name, 'locations_id' => $parent?->getID() ?? 0, 'entities_id' => $entityId ?? $this->entityId,
      ])));

      return $location;
   }

   private function plan(Location $location): FloorPlan {
      $path = (string) tempnam(sys_get_temp_dir(), 'phpunit-localiser-');
      imagepng(imagecreatetruecolor(400, 200), $path);
      try {
         FloorPlan::store($location, $path);
      } finally {
         @unlink($path);
      }

      return FloorPlan::forLocation($location->getID()) ?? self::fail('plan absent');
   }

   private function person(string $firstname, int $supervisorId, ?Location $office): int {
      return $this->createTestUser($firstname, 'Equipier', [
         'entities_id' => $this->entityId, 'users_id_supervisor' => $supervisorId, 'locations_id' => $office?->getID() ?? 0,
      ]);
   }

   private function computer(?Location $location, int $usersId = 0): Computer {
      global $DB;
      $computer = $this->createTestComputer($this->entityId, 'PHPUNIT-LOCALISER');
      $DB->update('glpi_computers', ['locations_id' => $location?->getID() ?? 0, 'users_id' => $usersId], ['id' => $computer->getID()]);
      $computer->getFromDB($computer->getID());

      return $computer;
   }

   /** Un responsable en libre-service n'a aucun droit sur les lieux, les comptes ni le plugin. */
   private function asManager(): void {
      foreach ([Assetsign::$rightname, 'user', 'location', 'document', 'computer', 'dropdown'] as $right) {
         $_SESSION['glpiactiveprofile'][$right] = 0;
      }
      $_SESSION['glpiID'] = $this->managerId;
   }

   /** @return array<int, bool> bouton « Localiser », par personne */
   private function team(): array {
      return array_column(TeamSpace::members($this->managerId), 'has_office_plan', 'id');
   }

   private function option(string $name, int $value): void {
      global $DB;
      $DB->update(Config::getTable(), [$name => $value], ['entities_id' => $this->entityId]);
   }

   // -------------------------------------------------------------------------------- Technicien

   public function testAssetGetsOneButtonPerOutlinedLocation(): void {
      $elsewhere = $this->location('Reserve', $this->floor);
      $links = FloorPlanLocator::linksForAsset($this->computer($this->office, $this->memberId));
      self::assertSame(['Bureau', 'Bureau'], array_column($links, 'place'));
      self::assertStringEndsWith('?locate=' . $this->office->getID(), $links[0]['url']);
      self::assertNotSame($links[0]['label'], $links[1]['label']);

      // Lieu sans contour, sans lieu, sans personne : le bouton correspondant n'existe pas.
      self::assertCount(1, FloorPlanLocator::linksForAsset($this->computer($elsewhere, $this->memberId)));
      self::assertCount(1, FloorPlanLocator::linksForAsset($this->computer($this->office, $this->person('Sans', 0, null))));
      self::assertCount(1, FloorPlanLocator::linksForAsset($this->computer($this->office)));
      self::assertSame([], FloorPlanLocator::linksForAsset($this->computer(null)));
   }

   public function testButtonsAreOnTheTabsOfTheAssetAndOfThePerson(): void {
      $url = '?locate=' . $this->office->getID();
      $asset = $this->computer($this->office, $this->memberId);
      ob_start();
      Assetsign::showForItem($asset);
      self::assertSame(2, substr_count((string) ob_get_clean(), $url));
      ob_start();
      Assetsign::showForUser($this->memberId);
      self::assertSame(1, substr_count((string) ob_get_clean(), $url));
      ob_start();
      Assetsign::showForUser($this->managerId);
      self::assertStringNotContainsString('?locate=', (string) ob_get_clean());
   }

   public function testNearestPlanThatShowsTheOutlineIsUsed(): void {
      $id = $this->office->getID();
      self::assertSame($this->plan->getID(), FloorPlanLocator::outlined($id)?->getID());
      // Le bureau a son propre plan, et le bâtiment montre aussi le bureau : l'étage reste le plus proche.
      $this->plan($this->office);
      $building = $this->plan($this->building);
      FloorPlanOutlines::save($building, $this->office, self::SQUARE);
      self::assertSame($this->plan->getID(), FloorPlanLocator::outlined($id)?->getID());
      self::assertSame($this->plan->getID(), FloorPlanLocator::offices([$id])[$id]['plan']->getID());
      FloorPlanOutlines::erase($this->plan, $this->office);
      self::assertSame($building->getID(), FloorPlanLocator::outlined($id)?->getID());
      self::assertSame($building->getID(), FloorPlanLocator::offices([$id])[$id]['plan']->getID());
      FloorPlanOutlines::erase($building, $this->office);
      self::assertNull(FloorPlanLocator::outlined($id));
      self::assertSame([], FloorPlanLocator::offices([$id]));
      self::assertNull(FloorPlanLocator::outlined(0));
   }

   public function testMissingImageMovedOfficeAndDisabledOptionRemoveTheButton(): void {
      $id = $this->office->getID();
      $this->option('enable_floor_plans', 0);
      self::assertNull(FloorPlanLocator::outlined($id));
      self::assertSame([$this->memberId => false], $this->team());
      $this->option('enable_floor_plans', 1);
      self::assertSame([$this->memberId => true], $this->team());

      $origin = (int) $this->office->fields['locations_id'];
      $this->office->update(['id' => $id, 'locations_id' => $this->building->getID()]);
      self::assertNull(FloorPlanLocator::outlined($id));
      self::assertSame([$this->memberId => false], $this->team());
      $this->office->update(['id' => $id, 'locations_id' => $origin]);
      self::assertSame([$this->memberId => true], $this->team());

      SafeImage::deleteDocument((int) $this->plan->fields['documents_id']);
      self::assertNull(FloorPlanLocator::outlined($id));
      self::assertSame([$this->memberId => false], $this->team());
   }

   public function testEachRightIsRequired(): void {
      $asset = $this->computer($this->office, $this->memberId);
      $rights = $_SESSION['glpiactiveprofile'];
      $_SESSION['glpiactiveprofile']['user'] = 0;
      self::assertCount(1, FloorPlanLocator::linksForAsset($asset));
      self::assertNull(FloorPlanLocator::linkForPerson($this->memberId));
      foreach (['location', Assetsign::$rightname] as $right) {
         $_SESSION['glpiactiveprofile'] = [$right => 0] + $rights;
         self::assertSame([], FloorPlanLocator::linksForAsset($asset));
         self::assertNull(FloorPlanLocator::outlined($this->office->getID()));
      }
   }

   public function testOutlineIsHighlightedOnceAndNamedInTheList(): void {
      FloorPlan::setFocusOnOutline($this->plan, $this->office->getID());
      foreach ([1, 0] as $expected) {
         ob_start();
         FloorPlan::displayTabContentForItem($this->floor);
         $html = (string) ob_get_clean();
         self::assertSame($expected, substr_count($html, 'assetsign-plan-outline is-target'));
         self::assertSame($expected, substr_count($html, 'assetsign-plan-label is-target'));
         self::assertSame($expected, substr_count($html, 'data-plan-target='));
         self::assertSame($expected, substr_count($html, 'floorplan-target.js'));
      }
   }

   // ------------------------------------------------------------------------------- Responsable

   public function testManagerWithoutAnyRightSeesOnlyTheOfficeOfDirectReports(): void {
      $noOffice = $this->person('Basile', $this->managerId, null);
      $notDrawn = $this->person('Chloe', $this->managerId, $this->location('Reserve', $this->floor));
      $other = $this->person('Denis', $this->createTestUser('Paul', 'Autre', ['entities_id' => $this->entityId]), $this->office);
      $indirect = $this->person('Emma', $this->memberId, $this->office);
      $this->asManager();
      self::assertNull(FloorPlanLocator::outlined($this->office->getID()));
      self::assertEquals([$this->memberId => true, $noOffice => false, $notDrawn => false], $this->team());

      $office = TeamSpace::office($this->managerId, $this->memberId);
      self::assertNotNull($office);
      self::assertSame($this->plan->getID(), $office['plan']->getID());
      self::assertSame(['Bureau', 'Etage'], [$office['name'], $office['plan_name']]);
      self::assertSame('10,10 30,10 30,30 10,30', $office['points']);
      foreach ([$noOffice, $notDrawn, $other, $indirect, $this->managerId, 0, 999_999_999] as $refused) {
         self::assertNull(TeamSpace::office($this->managerId, $refused));
      }
      $this->option('enable_team_space', 0);
      self::assertNull(TeamSpace::office($this->managerId, $this->memberId));
   }

   public function testManagerNeverSeesAPlaceOfAnEntityHeCannotAccess(): void {
      $foreign = $this->entity();
      $foreignFloor = $this->location('Etage B', null, $foreign);
      $mine = $this->location('Bureau A', $foreignFloor);
      $foreignOffice = $this->location('Bureau B', $this->floor, $foreign);
      $this->activate([$this->entityId, $foreign]);
      FloorPlanOutlines::save($this->plan($foreignFloor), $mine, self::SQUARE);
      FloorPlanOutlines::save($this->plan, $foreignOffice, self::SQUARE);
      $people = [$this->person('Basile', $this->managerId, $mine), $this->person('Chloe', $this->managerId, $foreignOffice)];
      $this->asManager();
      foreach ($people as $person) {
         self::assertNotNull(TeamSpace::office($this->managerId, $person));
      }
      $this->activate([$this->entityId]);
      foreach ($people as $person) {
         self::assertNull(TeamSpace::office($this->managerId, $person));
         self::assertFalse($this->team()[$person]);
      }
      self::assertNotNull(TeamSpace::office($this->managerId, $this->memberId));
   }

   public function testNumberOfQueriesDoesNotDependOnTheTeam(): void {
      $locations = [$this->office->getID()];
      for ($i = 0; $i < 8; $i++) {
         $office = $this->location('Bureau ' . $i, $this->floor);
         FloorPlanOutlines::save($this->plan, $office, self::SQUARE);
         $locations[] = $office->getID();
      }
      self::assertCount(9, FloorPlanLocator::offices($locations));
      $count = static function (array $ids): int {
         $before = $_SESSION['glpi_use_mode'] ?? null;
         $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
         $profile = \Glpi\Debug\Profile::getCurrent();
         $start = count($profile->getDebugInfo()['sql']['queries'] ?? []);
         FloorPlanLocator::offices($ids);
         $total = count($profile->getDebugInfo()['sql']['queries'] ?? []) - $start;
         $_SESSION['glpi_use_mode'] = $before;

         return $total;
      };
      self::assertSame($count(array_slice($locations, 0, 2)), $count($locations));
   }

   public function testPagesShowNothingButTheOfficeAndEscapeNames(): void {
      global $DB;
      $name = '"><img src=x onerror=alert(1)>';
      $DB->update('glpi_locations', ['name' => $name], ['id' => $this->office->getID()]);
      $neighbour = $this->location('Voisin', $this->floor);
      FloorPlanOutlines::save($this->plan, $neighbour, [[50.0, 50.0], [70.0, 50.0], [70.0, 70.0]]);
      $this->computer($this->office, $this->memberId);
      $this->asManager();
      $twig = TemplateRenderer::getInstance();
      $member = TeamSpace::member($this->managerId, $this->memberId);
      self::assertNotNull($member);
      $html = $twig->render('@assetsign/my_team_office.html.twig', [
         'member' => TeamSpace::identity($member), 'office' => TeamSpace::office($this->managerId, $this->memberId),
         'width' => 400, 'height' => 200, 'action' => '/equipe',
      ]);
      self::assertSame(1, substr_count($html, '<polygon'));
      self::assertStringContainsString('/equipe?user=' . $this->memberId . '&amp;office=image', $html);
      foreach ([$name, 'Voisin', 'PHPUNIT-LOCALISER', 'location.form.php'] as $hidden) {
         self::assertStringNotContainsString($hidden, $html);
      }
      $list = $twig->render('@assetsign/my_team.html.twig', [
         'members' => TeamSpace::members($this->managerId), 'help' => \GlpiPlugin\Assetsign\MenuSection::teamHelp(),
         'action' => '/equipe', 'back_url' => '/',
      ]);
      self::assertStringContainsString('user=' . $this->memberId . '&amp;office=1', $list);
   }
}
