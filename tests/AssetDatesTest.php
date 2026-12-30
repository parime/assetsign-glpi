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

use GlpiPlugin\Assetsign\AssetDates;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\PhysicalInventory;
use GlpiPlugin\Assetsign\Replacement;

/**
 * Issue #508 : dates de mise en service et du dernier inventaire physique, posees a la signature et au
 * scan selon deux reglages par entite.
 */
final class AssetDatesTest extends AssetsignTestCase
{
   private int $entity;
   private array $savedProfile;

   protected function setUp(): void {
       parent::setUp();
       $this->savedProfile = $_SESSION['glpiactiveprofile'];
       $this->entity = $this->createTestEntity(0, 'PHPUnit Dates du parc');
       $this->settings(1, 1);
   }

   protected function tearDown(): void {
       $_SESSION['glpiactiveprofile'] = $this->savedProfile;
       parent::tearDown();
   }

   private function settings(int $useDate, int $inventoryDate): void {
       Config::upsertForEntity($this->entity, ['fill_use_date' => $useDate, 'fill_inventory_date' => $inventoryDate]);
   }

    /** @return array{0: ?string, 1: ?string}|null mise en service et dernier inventaire ; null sans ligne Infocom */
   private function dates(\CommonDBTM $item): ?array {
       $rows = array_values((new \Infocom())->find(['itemtype' => $item->getType(), 'items_id' => $item->getID()]));
       $this->assertLessThanOrEqual(1, count($rows), 'jamais de ligne Infocom en double');
       return $rows === [] ? null : [$rows[0]['use_date'], $rows[0]['inventory_date']];
   }

   private function sheet(\CommonDBTM $item, int $type, int $technicianId = 0): Assetsign {
       $sheet = new Assetsign();
       $this->assertTrue($sheet->getFromDB((int) $sheet->add([
           'entities_id' => $this->entity, 'itemtype' => $item->getType(), 'items_id' => $item->getID(),
           'users_id' => $this->createTestUser('Dates', 'Parc'), 'users_id_tech' => $technicianId,
           'type' => $type, 'status' => Assetsign::STATUS_SENT,
       ])));
       return $sheet;
   }

   private function sign(Assetsign $sheet): void {
       $this->assertTrue($sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]));
   }

   private function monitor(string $name): \Monitor {
       $monitor = new \Monitor();
       $this->assertTrue($monitor->getFromDB((int) $monitor->add(['name' => $name, 'entities_id' => $this->entity])));
       return $monitor;
   }

    /** Session du signataire en libre-service : aucun droit sur le materiel ni sur l'onglet Gestion. */
   private function actAsSelfService(): void {
       $_SESSION['glpiactiveprofile'] = ['interface' => 'helpdesk', 'computer' => 0, 'monitor' => 0, 'infocom' => 0];
   }

    /** Technicien dont le profil a les droits donnes, dans l'entite donnee. */
   private function technician(int $computerRight, int $infocomRight, int $entityId): int {
       global $DB;
       $DB->insert('glpi_profiles', ['name' => 'PHPUnit dates du parc', 'interface' => 'central']);
       $profileId = (int) $DB->insertId();
      foreach (['computer' => $computerRight, 'infocom' => $infocomRight] as $name => $rights) {
          $DB->insert('glpi_profilerights', ['profiles_id' => $profileId, 'name' => $name, 'rights' => $rights]);
      }
       $userId = $this->createTestUser('Technicien', 'Dates');
       $DB->delete('glpi_profiles_users', ['users_id' => $userId]);
       $DB->insert('glpi_profiles_users', ['users_id' => $userId, 'profiles_id' => $profileId, 'entities_id' => $entityId, 'is_recursive' => 0]);
       return $userId;
   }

   public function testNothingIsWrittenByDefault(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Dates sans reglage');
       $this->assertSame(0, (int) Config::getForEntity($entity)->fields['fill_use_date']);
       $this->assertSame(0, (int) Config::getForEntity($entity)->fields['fill_inventory_date']);

       $this->settings(0, 0);
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-0');
       $this->sign($this->sheet($computer, Assetsign::TYPE_HANDOVER));
       AssetDates::onScan('Computer', $computer->getID());
       $this->assertNull($this->dates($computer));
   }

   public function testSignedHandoverWritesBothDatesAndTheAssetHistory(): void {
       global $DB;
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-1');
       $monitor = $this->monitor('PHPUNIT-DATES-1-ECRAN');
       $sheet = $this->sheet($computer, Assetsign::TYPE_HANDOVER);
       $this->assertNull(AssetsignItem::attach($sheet, 'Monitor', $monitor->getID()));
       $this->assertNull($this->dates($computer), 'rien avant la signature');

       $this->sign($sheet);

       $today = date('Y-m-d');
       $this->assertSame([$today, $today], $this->dates($computer));
       $this->assertSame([$today, $today], $this->dates($monitor));
       $logged = $DB->request(['FROM' => 'glpi_logs', 'WHERE' => [
           'itemtype' => 'Computer', 'items_id' => $computer->getID(), 'itemtype_link' => 'Infocom', 'new_value' => ['LIKE', $today . '%'],
       ]]);
       $this->assertCount(2, $logged, 'une ligne d\'historique par date');

       // Relance de la meme action : ni doublon, ni nouvelle ligne d'historique.
       $before = countElementsInTable('glpi_logs', ['itemtype' => 'Computer', 'items_id' => $computer->getID()]);
       AssetDates::onSigned($sheet);
       $this->assertSame([$today, $today], $this->dates($computer));
       $this->assertSame($before, countElementsInTable('glpi_logs', ['itemtype' => 'Computer', 'items_id' => $computer->getID()]));
   }

   public function testEachSettingWorksAlone(): void {
       $this->settings(1, 0);
       $first = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-2A');
       $this->sign($this->sheet($first, Assetsign::TYPE_HANDOVER));
       $this->assertSame([date('Y-m-d'), null], $this->dates($first));

       $this->settings(0, 1);
       $second = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-2B');
       $this->sign($this->sheet($second, Assetsign::TYPE_HANDOVER));
       $this->assertSame([null, date('Y-m-d')], $this->dates($second));
   }

   public function testExistingUseDateIsKeptAndInventoryDateOnlyMovesForward(): void {
       $past = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-3A');
       (new \Infocom())->add(['itemtype' => 'Computer', 'items_id' => $past->getID(), 'use_date' => '2020-01-15', 'inventory_date' => '2021-02-03']);
       $this->sign($this->sheet($past, Assetsign::TYPE_HANDOVER));
       $this->assertSame(['2020-01-15', date('Y-m-d')], $this->dates($past));

       $future = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-3B');
       (new \Infocom())->add(['itemtype' => 'Computer', 'items_id' => $future->getID(), 'inventory_date' => '2099-01-01']);
       AssetDates::onScan('Computer', $future->getID());
       $this->assertSame([null, '2099-01-01'], $this->dates($future));
   }

   public function testSignedReturnSkipsMissingItems(): void {
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-4');
       $returned = $this->monitor('PHPUNIT-DATES-4-RENDU');
       $missing = $this->monitor('PHPUNIT-DATES-4-MANQUANT');
       $sheet = $this->sheet($computer, Assetsign::TYPE_RETURN);
       $states = [];
      foreach ([[$returned, AssetsignItem::RETURN_RETURNED], [$missing, AssetsignItem::RETURN_MISSING]] as [$item, $state]) {
          $this->assertNull(AssetsignItem::attach($sheet, 'Monitor', $item->getID()));
          $states[$item->getID()] = $state;
      }
       global $DB;
      foreach ($states as $itemsId => $state) {
          $DB->update(AssetsignItem::getTable(), ['return_state' => $state], ['itemtype' => 'Monitor', 'items_id' => $itemsId]);
      }

       $this->sign($sheet);

       $this->assertSame([null, date('Y-m-d')], $this->dates($computer), 'une restitution ne met pas en service');
       $this->assertSame([null, date('Y-m-d')], $this->dates($returned));
       $this->assertNull($this->dates($missing));
   }

   public function testPaperSignatureUsesTheDateOnThePaper(): void {
       $other = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-5B');
       $sheet = $this->sheet($other, Assetsign::TYPE_HANDOVER);
       $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED_ON_PAPER, 'paper_signature_date' => '2024-03-04']);
       $this->assertSame(['2024-03-04', '2024-03-04'], $this->dates($other));
   }

   public function testReplacementAlsoDatesTheReturnedAsset(): void {
       $old = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-6-ANCIEN');
       $new = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-6-NOUVEAU');
       global $DB;
       $sheet = $this->sheet($new, Assetsign::TYPE_HANDOVER);
       $DB->insert(Replacement::TABLE, [
           'plugin_assetsign_assetsigns_id' => $sheet->getID(), 'old_itemtype' => 'Computer', 'old_items_id' => $old->getID(),
           'reason' => Replacement::REASON_FAILURE, 'carry' => '[]',
       ]);
       $this->sign($sheet);
       $this->assertSame([date('Y-m-d'), date('Y-m-d')], $this->dates($new));
       $this->assertSame([null, date('Y-m-d')], $this->dates($old));
   }

    /** Signataire en libre-service : les droits verifies sont ceux du technicien de la fiche. */
   public function testSelfServiceSignerReliesOnTheTechnicianRights(): void {
       $other = $this->createTestEntity(0, 'PHPUnit Dates autre entite');
       $full = READ | UPDATE | CREATE;
       $today = date('Y-m-d');
      foreach ([
          'droits complets'          => [$this->technician($full, $full, $this->entity), [$today, $today]],
          'sans droit sur Gestion'   => [$this->technician($full, READ, $this->entity), null],
          'sans droit sur materiel'  => [$this->technician(READ, $full, $this->entity), null],
          'droits dans une autre entite' => [$this->technician($full, $full, $other), null],
          'aucun technicien'         => [0, null],
      ] as $case => [$technicianId, $expected]) {
          $computer = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-7 ' . $case);
          $sheet = $this->sheet($computer, Assetsign::TYPE_HANDOVER, $technicianId);
          $profile = $_SESSION['glpiactiveprofile'];
          $this->actAsSelfService();
          $this->sign($sheet);
          $_SESSION['glpiactiveprofile'] = $profile;
          $this->assertSame($expected, $this->dates($computer), $case);
      }
   }

   public function testDisabledTechnicianGivesNoRight(): void {
       global $DB;
       $technicianId = $this->technician(READ | UPDATE | CREATE, READ | UPDATE | CREATE, $this->entity);
       $DB->update('glpi_users', ['is_active' => 0], ['id' => $technicianId]);
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-8');
       $sheet = $this->sheet($computer, Assetsign::TYPE_HANDOVER, $technicianId);
       $this->actAsSelfService();
       $this->sign($sheet);
       $this->assertNull($this->dates($computer));
   }

   public function testAssetsWithoutManagementTabDeletedOrPurgedAreSkipped(): void {
       global $CFG_GLPI, $DB;
       $saved = $CFG_GLPI['infocom_types'];
       $noTab = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-9A');
       $CFG_GLPI['infocom_types'] = array_values(array_diff($saved, ['Computer']));
      try {
          $this->sign($this->sheet($noTab, Assetsign::TYPE_HANDOVER));
      } finally {
          $CFG_GLPI['infocom_types'] = $saved;
      }
       $this->assertNull($this->dates($noTab));

       $deleted = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-9B');
       $sheet = $this->sheet($deleted, Assetsign::TYPE_HANDOVER);
       $DB->update('glpi_computers', ['is_deleted' => 1], ['id' => $deleted->getID()]);
       $this->sign($sheet);
       $this->assertNull($this->dates($deleted));

       $purged = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-9C');
       $sheet = $this->sheet($purged, Assetsign::TYPE_RETURN);
       $DB->delete('glpi_computers', ['id' => $purged->getID()]);
       $this->sign($sheet);
       $this->assertNull($this->dates($purged));
       $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status'], 'la signature aboutit');
   }

   public function testOtherSheetTypesWriteNothing(): void {
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-DATES-10');
       $this->sign($this->sheet($computer, Assetsign::TYPE_DON));
       $this->assertNull($this->dates($computer));
   }

   public function testInventoryScanDatesTheScannedAssetOnly(): void {
       $room = $this->createTestLocation('PHPUnit salle dates');
       $items = [];
      foreach (['SN-DATES-1', 'SN-DATES-2', 'SN-DATES-3'] as $serial) {
          $items[$serial] = $this->createTestComputer($this->entity, 'PHPUNIT-' . $serial);
          $items[$serial]->update(['id' => $items[$serial]->getID(), 'serial' => $serial, 'locations_id' => $room]);
      }
       $campaign = new PhysicalInventory();
       $campaign->getFromDB((int) $campaign->add(['name' => 'PHPUnit dates', 'entities_id' => $this->entity, 'locations_id' => $room, 'users_id' => 2]));

       $this->assertSame('recorded', $campaign->recordScan('SN-DATES-1', 2, [$this->entity])['result']);
       $this->assertSame('duplicate', $campaign->recordScan('SN-DATES-1', 2, [$this->entity])['result']);
       $this->assertSame('recorded', $campaign->recordScan('CODE-INCONNU-DATES', 2, [$this->entity])['result']);
       $this->assertSame([null, date('Y-m-d')], $this->dates($items['SN-DATES-1']));
       $this->assertNull($this->dates($items['SN-DATES-2']), 'attendu mais non scanne : rien');

       // Droit de scanner sans droit sur l'onglet Gestion : le scan compte, la date n'est pas posee.
       $_SESSION['glpiactiveprofile']['infocom'] = READ;
       $this->assertSame('recorded', $campaign->recordScan('SN-DATES-3', 2, [$this->entity])['result']);
       $this->assertNull($this->dates($items['SN-DATES-3']));
   }
}
