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
use Document;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ConfigTransfer;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\FloorPlanAssets;
use GlpiPlugin\Assetsign\Image\SafeImage;
use GlpiPlugin\Assetsign\Image\SafeImageException;
use GlpiPlugin\Assetsign\Profile;
use Location;
use Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use Printer;
use Ticket;
use User;

/**
 * Issue #270 : plan d'un lieu, position du matériel, lien « Situer sur le plan », fichiers refusés et droits.
 */
final class FloorPlanTest extends AssetsignTestCase
{
   private int $entityId;

   private Location $floor;

   private Location $office;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   /** @var list<string> */
   private array $files = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['glpigroups'] ??= [];
      $this->entityId = $this->createTestEntity(0, 'PHPUnit plans ' . random_int(1, mt_getrandmax()));
      $this->activate([$this->entityId]);
      $this->settings(['enable_floor_plans' => 1]);
      $this->floor = $this->location('PHPUnit etage');
      $this->office = $this->location('PHPUnit bureau', $this->floor->getID());
   }

   protected function tearDown(): void {
      foreach ($this->files as $file) {
         @unlink($file);
      }
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   /** @param array<string, mixed> $values */
   private function settings(array $values, ?int $entityId = null): void {
      global $DB;
      $entityId ??= $this->entityId;
      $DB->updateOrInsert(Config::getTable(), $values + ['entities_id' => $entityId], ['entities_id' => $entityId]);
   }

   private function location(string $name, int $parent = 0, ?int $entityId = null): Location {
      $location = new Location();
      $id = (int) $location->add(['name' => $name, 'locations_id' => $parent, 'entities_id' => $entityId ?? $this->entityId]);
      self::assertGreaterThan(0, $id);
      $location->getFromDB($id);

      return $location;
   }

   /**
    * @template T of CommonDBTM
    * @param class-string<T> $class
    * @param array<string, mixed> $fields
    * @return T
    */
   private function asset(string $class, string $name, array $fields = []): CommonDBTM {
      global $DB;
      $DB->insert($class::getTable(), $fields + ['name' => $name, 'entities_id' => $this->entityId, 'locations_id' => $this->office->getID()]);
      $item = new $class();
      $item->getFromDB((int) $DB->insertId());

      return $item;
   }

   private function file(string $content): string {
      $path = (string) tempnam(sys_get_temp_dir(), 'phpunit-plan-');
      file_put_contents($path, $content);
      $this->files[] = $path;

      return $path;
   }

   private static function image(int $width, int $height, string $format = 'png'): string {
      $image = imagecreatetruecolor($width, $height);
      imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 210, 220));
      ob_start();
      $format === 'png' ? imagepng($image) : imagejpeg($image);

      return (string) ob_get_clean();
   }

   private function plan(?Location $location = null): FloorPlan {
      $location ??= $this->floor;
      FloorPlan::store($location, $this->file(self::image(400, 200)));
      $plan = FloorPlan::forLocation($location->getID());
      self::assertNotNull($plan);

      return $plan;
   }

   /** @return array<string, array<string, mixed>> matériel affiché, par nom */
   private function shown(FloorPlan $plan): array {
      return array_column(FloorPlanAssets::load($plan)['assets'], null, 'name');
   }

   public function testDisabledByDefault(): void {
      $entity = $this->createTestEntity(0, 'PHPUnit plans sans reglage');
      self::assertFalse(FloorPlan::isEnabled($entity) && !FloorPlan::isEnabled(0));
      $plan = $this->plan();
      $this->settings(['enable_floor_plans' => 0]);
      self::assertSame('', (new FloorPlan())->getTabNameForItem($this->floor));
      self::assertFalse(FloorPlan::displayTabContentForItem($this->floor));
      self::assertNull(FloorPlan::readable($plan->getID()));
      self::assertFalse(FloorPlan::canManage($this->floor));
   }

   public function testSettingsKeepOnlyKnownItemtypes(): void {
      self::assertSame(['Computer', 'NetworkEquipment', 'Phone', 'Printer'], FloorPlan::itemtypesFor($this->entityId));
      Config::upsertForEntity($this->entityId, ['enable_floor_plans' => '1', 'floor_plan_itemtypes' => ['', 'Printer', 'User', ['x']]]);
      self::assertTrue(FloorPlan::isEnabled($this->entityId));
      self::assertSame(['Printer'], FloorPlan::itemtypesFor($this->entityId));
      self::assertSame('[]', FloorPlan::encodeItemtypes('Printer'));
      self::assertArrayHasKey('Monitor', FloorPlan::itemtypeLabels());

      $current = Config::getForEntity($this->entityId)->fields;
      self::assertSame(['Printer'], ConfigTransfer::buildFormInput($current, [])['floor_plan_itemtypes']);
   }

   public function testPlanIsAReencodedDocumentOfTheLocationEntity(): void {
      $payload = '<?php echo "PLAN"; ?>';
      FloorPlan::store($this->floor, $this->file(self::image(400, 200) . $payload));
      $plan = FloorPlan::forLocation($this->floor->getID());
      self::assertNotNull($plan);
      self::assertSame([400, 200], [(int) $plan->fields['width'], (int) $plan->fields['height']]);
      $document = new Document();
      self::assertTrue($document->getFromDB((int) $plan->fields['documents_id']));
      self::assertSame($this->entityId, (int) $document->fields['entities_id']);
      $path = SafeImage::pathOf($document->getID());
      self::assertNotNull($path);
      self::assertStringNotContainsString($payload, (string) file_get_contents($path));
      self::assertSame($plan->fields['sha256'], hash_file('sha256', $path));

      ob_start();
      $plan->send();
      self::assertSame(file_get_contents($path), ob_get_clean());
   }

   public function testLargePlanIsReducedAndOtherFormatsBecomeJpeg(): void {
      FloorPlan::store($this->floor, $this->file(self::image(FloorPlan::MAX_SIDE + 1000, 400, 'jpeg')));
      $plan = FloorPlan::forLocation($this->floor->getID());
      self::assertSame([FloorPlan::MAX_SIDE, 300], [(int) $plan?->fields['width'], (int) $plan?->fields['height']]);
      $path = SafeImage::pathOf((int) $plan?->fields['documents_id']);
      self::assertSame('image/jpeg', SafeImage::mimeOf((string) $path));
   }

   /** L'image Docker officielle de GLPI ne lit pas le WebP : message clair, format non proposé. */
   public function testWebpDependsOnTheServer(): void {
      $webp = $this->file((string) base64_decode('UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA='));
      self::assertSame(SafeImage::readsWebp(), in_array('image/webp', SafeImage::readableTypes(), true));
      if (SafeImage::readsWebp()) {
         FloorPlan::store($this->office, $webp);
         self::assertNotNull(FloorPlan::forLocation($this->office->getID()));
         return;
      }
      $this->expectExceptionMessage(SafeImageException::noWebpMessage());
      FloorPlan::store($this->office, $webp);
   }

   /** @return array<string, array{string, int}> */
   public static function refusedFiles(): array {
      $png = self::image(10, 10);
      // Dimensions annoncées énormes, données minuscules : image « bombe ».
      $header = 'IHDR' . pack('N', 30000) . pack('N', 30000) . substr($png, 24, 5);

      return [
         'vide'        => ['', SafeImageException::EMPTY],
         'SVG'         => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', SafeImageException::TYPE],
         'PHP'         => ['<?php echo 1;', SafeImageException::TYPE],
         'PNG tronqué' => [substr($png, 0, 12), SafeImageException::CONTENT],
         'bombe'       => [substr($png, 0, 12) . $header . pack('N', crc32($header)) . substr($png, 33), SafeImageException::PIXELS],
         'trop lourd'  => [$png . str_repeat('x', FloorPlan::MAX_BYTES), SafeImageException::SIZE],
      ];
   }

   #[DataProvider('refusedFiles')]
   public function testRefusedFiles(string $content, int $reason): void {
      $documents = countElementsInTable('glpi_documents');
      try {
         FloorPlan::store($this->floor, $this->file($content));
         self::fail('fichier accepté');
      } catch (\RuntimeException $e) {
         self::assertNotSame('', $e->getMessage());
         self::assertInstanceOf(SafeImageException::class, $e->getPrevious());
         self::assertContains($e->getPrevious()->getCode(), $reason === SafeImageException::CONTENT ? [$reason, SafeImageException::TYPE] : [$reason]);
      }
      self::assertNull(FloorPlan::forLocation($this->floor->getID()));
      self::assertSame($documents, countElementsInTable('glpi_documents'));
   }

   public function testUploadErrorsHaveAMessage(): void {
      $messages = [];
      foreach ([[], ['error' => UPLOAD_ERR_INI_SIZE], ['error' => UPLOAD_ERR_PARTIAL], ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__]] as $file) {
         try {
            FloorPlan::uploadedPath($file);
            self::fail('fichier accepté');
         } catch (\RuntimeException $e) {
            $messages[] = $e->getMessage();
         }
      }
      self::assertCount(3, array_unique($messages));
      self::assertGreaterThan(0, FloorPlan::maxUploadBytes());
   }

   public function testReplacingKeepsPositionsAndDropsTheOldDocument(): void {
      $plan = $this->plan();
      $old = (int) $plan->fields['documents_id'];
      $pc = $this->asset(Computer::class, 'PC replace');
      FloorPlanAssets::place($plan, $pc, 12.5, 40.0);
      $same = FloorPlan::store($this->floor, $this->file(self::image(800, 400)));
      $other = FloorPlan::store($this->floor, $this->file(self::image(300, 500)));
      self::assertNotSame($same, $other);
      self::assertFalse((new Document())->getFromDB($old));
      $current = FloorPlan::forLocation($this->floor->getID());
      self::assertSame($plan->getID(), $current?->getID());
      self::assertSame([12.5, 40.0], [$this->shown($current)['PC replace']['x'], $this->shown($current)['PC replace']['y']]);
   }

   public function testAssetsOfTheLocationAndItsChildrenOnly(): void {
      $plan = $this->plan();
      $elsewhere = $this->location('PHPUnit autre etage');
      $pc = $this->asset(Computer::class, 'PC bureau');
      $this->asset(Printer::class, 'IMP etage', ['locations_id' => $this->floor->getID()]);
      $this->asset(Computer::class, 'PC ailleurs', ['locations_id' => $elsewhere->getID()]);
      $this->asset(Computer::class, 'PC gabarit', ['is_template' => 1]);
      $this->asset(\Monitor::class, 'ECRAN non choisi');
      FloorPlanAssets::place($plan, $pc, 1.0, 2.0);
      $shown = $this->shown($plan);
      self::assertEqualsCanonicalizing(['PC bureau', 'IMP etage'], array_keys($shown));
      self::assertTrue($shown['PC bureau']['placed']);
      self::assertFalse($shown['IMP etage']['placed']);
      self::assertTrue($shown['PC bureau']['can_place']);

      // Corbeille, puis déplacement : le repère disparaît, et revient avec le matériel.
      global $DB;
      foreach ([['is_deleted' => 1], ['locations_id' => $elsewhere->getID()]] as $change) {
         $DB->update('glpi_computers', $change, ['id' => $pc->getID()]);
         self::assertArrayNotHasKey('PC bureau', $this->shown($plan));
         $DB->update('glpi_computers', ['is_deleted' => 0, 'locations_id' => $this->office->getID()], ['id' => $pc->getID()]);
      }
      self::assertTrue($this->shown($plan)['PC bureau']['placed']);
   }

   public function testPurgesRemovePositionsPlanAndDocument(): void {
      $plan = $this->plan();
      $documentId = (int) $plan->fields['documents_id'];
      $pc = $this->asset(Computer::class, 'PC purge');
      $phone = $this->asset(Phone::class, 'TEL purge');
      FloorPlanAssets::place($plan, $pc, 1.0, 2.0);
      FloorPlanAssets::place($plan, $phone, 3.0, 4.0);
      FloorPlanAssets::onAssetPurge($pc);
      self::assertSame(1, countElementsInTable(FloorPlanAssets::TABLE, [FloorPlanAssets::PLAN_FIELD => $plan->getID()]));
      plugin_assetsign_location_purge($this->floor);
      self::assertNull(FloorPlan::forLocation($this->floor->getID()));
      self::assertSame(0, countElementsInTable(FloorPlanAssets::TABLE, [FloorPlanAssets::PLAN_FIELD => $plan->getID()]));
      self::assertFalse((new Document())->getFromDB($documentId));
      self::assertSame(0, countElementsInTable(EquipmentAllocation::TABLE, ['itemtype' => Location::class, 'items_id' => $this->floor->getID()]));
   }

   public function testRemovedPlanIsLoggedOnTheLocation(): void {
      $this->plan()->remove();
      self::assertNull(FloorPlan::forLocation($this->floor->getID()));
      self::assertGreaterThanOrEqual(2, countElementsInTable('glpi_logs', ['itemtype' => Location::class, 'items_id' => $this->floor->getID()]));
   }

   public function testOtherEntityIsNeitherShownNorPlaceable(): void {
      $plan = $this->plan();
      $other = $this->createTestEntity(0, 'PHPUnit plans B');
      $this->settings(['enable_floor_plans' => 1], $other);
      $this->activate([$this->entityId, $other]);
      $foreign = $this->asset(Computer::class, 'PC entite B', ['entities_id' => $other]);
      $planB = $this->plan($this->location('PHPUnit etage B', 0, $other));
      self::assertArrayHasKey('PC entite B', $this->shown($plan));

      $this->activate([$this->entityId]);
      self::assertArrayNotHasKey('PC entite B', $this->shown($plan));
      self::assertNull(FloorPlan::readable($planB->getID()));
      self::assertNotNull(FloorPlan::readable($plan->getID()));
      $this->expectException(NotFoundHttpException::class);
      FloorPlanAssets::placeable($plan, Computer::class, $foreign->getID());
   }

   public function testPlacingNeedsTheRightToUpdateTheAsset(): void {
      $plan = $this->plan();
      $pc = $this->asset(Computer::class, 'PC droits');
      self::assertSame($pc->getID(), FloorPlanAssets::placeable($plan, Computer::class, $pc->getID())->getID());
      $_SESSION['glpiactiveprofile']['computer'] = READ;
      self::assertFalse($this->shown($plan)['PC droits']['can_place']);
      try {
         FloorPlanAssets::placeable($plan, Computer::class, $pc->getID());
         self::fail('position acceptée');
      } catch (AccessDeniedHttpException) {
         self::assertNull(FloorPlan::linkFor($pc));
      }
      $_SESSION['glpiactiveprofile']['computer'] = 0;
      self::assertSame([], $this->shown($plan));
      $_SESSION['glpiactiveprofile']['location'] = READ;
      self::assertFalse(FloorPlan::canManage($this->floor));
      self::assertFalse((new FloorPlan())->can($plan->getID(), UPDATE));
      self::assertFalse((new FloorPlan())->can($plan->getID(), PURGE));
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
      self::assertSame('', (new FloorPlan())->getTabNameForItem($this->floor));
      self::assertNull(FloorPlan::readable($plan->getID()));
   }

   public function testPositionStaysInsideTheImage(): void {
      self::assertSame([0.0, 100.0, 12.35, null, null, null], array_map(
         FloorPlanAssets::position(...),
         ['-3', 250, '12,349', 'abc', [], 'INF']
      ));
      $plan = $this->plan();
      $pc = $this->asset(Computer::class, 'PC position');
      FloorPlanAssets::place($plan, $pc, 10.0, 20.0);
      FloorPlanAssets::place($plan, $pc, 100.0, 0.0);
      self::assertSame([100.0, 0.0], [$this->shown($plan)['PC position']['x'], $this->shown($plan)['PC position']['y']]);
      FloorPlanAssets::unplace($plan, $pc);
      self::assertFalse($this->shown($plan)['PC position']['placed']);
   }

   public function testOnlyOpenAndReadableTicketsAreShown(): void {
      global $DB;
      $plan = $this->plan();
      $pc = $this->asset(Computer::class, 'PC tickets');
      foreach (['ouvert' => [], 'clos' => ['status' => Ticket::CLOSED], 'corbeille' => ['is_deleted' => 1]] as $name => $fields) {
         $DB->insert('glpi_tickets', $fields + ['name' => $name, 'status' => Ticket::INCOMING, 'entities_id' => $this->entityId]);
         $DB->insert('glpi_items_tickets', ['itemtype' => Computer::class, 'items_id' => $pc->getID(), 'tickets_id' => $DB->insertId()]);
      }
      self::assertSame(['ouvert'], array_column($this->shown($plan)['PC tickets']['tickets'], 'name'));
      $_SESSION['glpiactiveprofile']['ticket'] = Ticket::READMY;
      self::assertSame([], $this->shown($plan)['PC tickets']['tickets']);
   }

   public function testLinkFromTheAssetAndFromThePerson(): void {
      $user = new User();
      $user->getFromDB($this->createTestUser('Claire', 'Plan', ['entities_id' => $this->entityId]));
      $pc = $this->asset(Computer::class, 'PC lien', ['users_id' => $user->getID()]);
      self::assertNull(FloorPlan::linkFor($pc));
      $plan = $this->plan();
      self::assertFalse(FloorPlan::locate($pc)['placed'] ?? null);
      self::assertNull(FloorPlan::linkFor($user));
      $toPlace = FloorPlan::linkFor($pc);
      FloorPlanAssets::place($plan, $pc, 5.0, 5.0);
      $toFind = FloorPlan::linkFor($pc);
      self::assertNotNull($toPlace);
      self::assertNotNull($toFind);
      self::assertNotSame($toPlace['label'], $toFind['label']);
      self::assertNotNull(FloorPlan::linkFor($user));
      self::assertStringContainsString('data-assetsign-plan-link', TemplateRenderer::getInstance()->render('@assetsign/_floorplan_link.html.twig', $toFind));
      self::assertNull(FloorPlan::linkFor(new Computer()));
      self::assertNull(FloorPlan::locate($this->floor));

      // Le plan du bureau, plus proche, ne cache pas le repère posé sur celui de l'étage.
      $this->plan($this->office);
      self::assertSame($plan->getID(), FloorPlan::locate($pc)['plan']->getID());

      FloorPlan::setFocus($plan, $user);
      self::assertSame('', FloorPlan::tabData($this->office)['focus']['search']);
      self::assertStringContainsString('Plan', FloorPlan::tabData($this->floor)['focus']['search']);
      self::assertSame('', FloorPlan::tabData($this->floor)['focus']['search']);
      FloorPlan::setFocus($plan, $pc);
      self::assertSame(FloorPlanAssets::key(Computer::class, $pc->getID()), FloorPlan::tabData($this->floor)['focus']['key']);
   }

   public function testTabShowsMarkersAndEscapesNames(): void {
      self::assertNotSame('', (new FloorPlan())->getTabNameForItem($this->floor));
      self::assertStringContainsString('data-assetsign-plan="empty"', $this->tab($this->floor));
      $plan = $this->plan();
      $pc = $this->asset(Computer::class, '<img src=x onerror=alert(1)>');
      FloorPlanAssets::place($plan, $pc, 33.0, 44.0);
      $html = $this->tab($this->floor);
      self::assertStringContainsString('data-plan-marker="Computer:' . $pc->getID() . '"', $html);
      self::assertStringContainsString('left: 33%; top: 44%', $html);
      self::assertStringNotContainsString('<img src=x', $html);
      self::assertStringContainsString('name="delete_plan"', $html);
      // Un bureau sans plan renvoie à celui de l'étage.
      self::assertStringContainsString('id=' . $this->floor->getID(), $this->tab($this->office));

      // Document supprimé à la main : la page le dit, rien n'est servi.
      SafeImage::deleteDocument((int) $plan->fields['documents_id']);
      self::assertStringContainsString('data-assetsign-plan="empty"', $this->tab($this->floor));
      $this->expectException(NotFoundHttpException::class);
      $plan->send();
   }

   private function tab(Location $location): string {
      ob_start();
      self::assertTrue(FloorPlan::displayTabContentForItem($location));

      return (string) ob_get_clean();
   }
}
