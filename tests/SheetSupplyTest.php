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

use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\PassportEvent;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\SheetSupply;

/**
 * Issue #557 : licences logicielles et consommables sur les fiches de remise et de restitution.
 */
final class SheetSupplyTest extends AssetsignTestCase
{
   private const KEY = 'CLE-SECRETE-PHPUNIT-557';

   private int $entity;
   private int $person;
   private \Computer $computer;
   private array $savedSession;

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $this->entity = $this->createTestEntity(0, 'PHPUnit Licences');
       $this->person = $this->createTestUser('Licence', 'Personne');
       $this->computer = $this->createTestComputer($this->entity, 'PHPUNIT-557');
       $this->settings();
       // Technicien connecte : ses droits sont relus dans ses profils a la signature.
       $_SESSION['glpiID'] = $this->technician(READ | UPDATE);
       $_SESSION['glpiactive_entity'] = $this->entity;
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

   private function settings(array $settings = []): void {
       Config::upsertForEntity($this->entity, $settings + ['enable_license_lines' => 1, 'enable_consumable_lines' => 1, 'departure_check_licenses' => 1, 'enable_passport' => 1, 'passport_visible_types' => range(0, 7)]);
   }

   private function technician(int $licenseRight): int {
       global $DB;
       $DB->insert('glpi_profiles', ['name' => 'PHPUnit licences', 'interface' => 'central']);
       $profileId = (int) $DB->insertId();
       $DB->insert('glpi_profilerights', ['profiles_id' => $profileId, 'name' => 'license', 'rights' => $licenseRight]);
       $userId = $this->createTestUser('Technicien', 'Licence');
       $DB->delete('glpi_profiles_users', ['users_id' => $userId]);
       $DB->insert('glpi_profiles_users', ['users_id' => $userId, 'profiles_id' => $profileId, 'entities_id' => $this->entity, 'is_recursive' => 0]);
       return $userId;
   }

   private function license(int $number = 1, array $extra = []): int {
       $softwareId = (int) (new \Software())->add(['name' => 'PHPUnit CAO', 'entities_id' => $this->entity]);
       $versionId = (int) (new \SoftwareVersion())->add(['name' => '2026.1', 'softwares_id' => $softwareId, 'entities_id' => $this->entity]);
       $id = (int) (new \SoftwareLicense())->add($extra + [
           'name' => 'PHPUnit licence CAO', 'softwares_id' => $softwareId, 'softwareversions_id_use' => $versionId,
           'entities_id' => $this->entity, 'number' => $number, 'serial' => self::KEY,
       ]);
       $this->assertGreaterThan(0, $id);
       return $id;
   }

   private function consumable(int $units): int {
       $id = (int) (new \ConsumableItem())->add(['name' => 'PHPUnit badge', 'ref' => 'BDG-1', 'entities_id' => $this->entity]);
      for ($i = 0; $i < $units; $i++) {
          (new \Consumable())->add(['consumableitems_id' => $id]);
      }
       return $id;
   }

   private function sheet(int $type = Assetsign::TYPE_HANDOVER, int $status = Assetsign::STATUS_SENT, array $extra = []): Assetsign {
       $sheet = new Assetsign();
       $this->assertTrue($sheet->getFromDB((int) $sheet->add($extra + [
           'entities_id' => $this->entity, 'itemtype' => 'Computer', 'items_id' => $this->computer->getID(),
           'users_id' => $this->person, 'type' => $type, 'status' => $status,
       ])));
       return $sheet;
   }

   private function sign(Assetsign $sheet): void {
       $this->assertTrue($sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]));
   }

   private function holders(int $licenseId, ?int $usersId = null): int {
       return countElementsInTable('glpi_softwarelicenses_users', ['softwarelicenses_id' => $licenseId] + ($usersId === null ? [] : ['users_id' => $usersId]));
   }

   private function given(int $consumableItemId): int {
       return countElementsInTable('glpi_consumables', ['consumableitems_id' => $consumableItemId, 'itemtype' => 'User', 'items_id' => $this->person, ['NOT' => ['date_out' => null]]]);
   }

   private function states(Assetsign $sheet): array {
       return array_map('intval', array_column(SheetSupply::getForSheet($sheet->getID()), 'assign_state'));
   }

   public function testNothingIsOfferedByDefault(): void {
       $defaults = Config::getForEntity($this->createTestEntity(0, 'PHPUnit Licences sans reglage'))->fields;
      foreach (['enable_license_lines', 'enable_consumable_lines', 'departure_check_licenses'] as $setting) {
          $this->assertSame(0, (int) $defaults[$setting]);
      }
       $this->settings(['enable_license_lines' => 0, 'enable_consumable_lines' => 0]);
       $sheet = $this->sheet();
       $this->assertFalse(SheetSupply::getDisplayData($sheet)['enabled']);
       $this->assertNotNull($sheet->addSupply('SoftwareLicense', $this->license(), 1));
       $this->assertSame([], SheetSupply::getForSheet($sheet->getID()));
   }

   public function testDraftAssignsNothingAndSendingAssignsOnce(): void {
       $license = $this->license();
       $consumable = $this->consumable(3);
       $sheet = $this->sheet(Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT);
       $this->assertNull($sheet->addSupply('SoftwareLicense', $license, 5));
       $this->assertNull($sheet->addSupply('ConsumableItem', $consumable, 2));
       $this->assertNotNull($sheet->addSupply('SoftwareLicense', $license, 1), 'pas de doublon');
       $this->assertSame(0, $this->holders($license));
       $this->assertSame(0, $this->given($consumable));

       $sheet->sendDraft();
       $sheet->getFromDB($sheet->getID());
       SheetSupply::assign($sheet);
       SheetSupply::assign($sheet);

       $this->assertSame(1, $this->holders($license, $this->person));
       $this->assertSame(2, $this->given($consumable));
       $this->assertSame(1, \Consumable::getUnusedNumber($consumable));
       $this->assertSame([SheetSupply::STATE_ASSIGNED, SheetSupply::STATE_ASSIGNED], $this->states($sheet));
       $this->assertSame([1, 2], array_map('intval', array_column(SheetSupply::getForSheet($sheet->getID()), 'quantity')));
   }

   public function testStockIsNeverExceeded(): void {
       $license = $this->license(1);
       $consumable = $this->consumable(1);
       $this->assertStringContainsString('2', (string) $this->sheet()->addSupply('ConsumableItem', $consumable, 2));

       $draft = $this->sheet(Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT);
       $this->assertNull($draft->addSupply('SoftwareLicense', $license, 1));
       $this->assertNull($draft->addSupply('ConsumableItem', $consumable, 1));
       // Entre-temps, une autre personne prend la licence et la derniere unite.
       $other = $this->createTestUser('Autre', 'Personne');
       $this->assertGreaterThan(0, (int) (new \SoftwareLicense_User())->add(['softwarelicenses_id' => $license, 'users_id' => $other]));
       $unit = new \Consumable();
       $unit->getFromDBByCrit(['consumableitems_id' => $consumable]);
       $unit->out($unit->getID(), 'User', $other);

       $draft->sendDraft();
       $this->assertSame([SheetSupply::STATE_NO_STOCK, SheetSupply::STATE_NO_STOCK], $this->states($draft));
       $this->assertCount(2, SheetSupply::getWarnings($draft));
       $this->assertSame(1, $this->holders($license));
       $this->assertSame(0, $this->given($consumable));
       $this->assertSame([], SheetSupply::getCandidates($this->sheet(), 'SoftwareLicense'));
   }

    /** GLPI ne compte que les materiels des entites de la session : la fiche compte tout. */
   public function testLicenceUsedByAnAssetOfAnotherEntityCounts(): void {
       $license = $this->license(1);
       $draft = $this->sheet(Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT);
       $this->assertNull($draft->addSupply('SoftwareLicense', $license, 1));
       $hidden = $this->createTestEntity(0, 'PHPUnit Licences cachee');
       $computer = $this->createTestComputer($hidden, 'PHPUNIT-557-B');
       (new \Item_SoftwareLicense())->add(['softwarelicenses_id' => $license, 'itemtype' => 'Computer', 'items_id' => $computer->getID()]);
       $_SESSION['glpiactiveentities'] = [$this->entity => $this->entity];
       $_SESSION['glpiactiveentities_string'] = "'" . $this->entity . "'";

       $draft->sendDraft();
       $this->assertSame([SheetSupply::STATE_NO_STOCK], $this->states($draft));
       $this->assertSame(0, $this->holders($license));
   }

   public function testWithoutNativeRightTheSheetStaysPossible(): void {
       $license = $this->license();
       $consumable = $this->consumable(1);
       $all = [$_SESSION['glpiactiveprofile']['license'], $_SESSION['glpiactiveprofile']['consumable']];
       $_SESSION['glpiactiveprofile']['license'] = READ;
       $_SESSION['glpiactiveprofile']['consumable'] = READ;
       $sheet = $this->sheet();
       $this->assertNull($sheet->addSupply('SoftwareLicense', $license, 1));
       $this->assertNull($sheet->addSupply('ConsumableItem', $consumable, 1));
       $this->assertSame([SheetSupply::STATE_NO_RIGHT, SheetSupply::STATE_NO_RIGHT], $this->states($sheet));
       $this->assertSame([0, 0], [$this->holders($license), $this->given($consumable)]);
       $this->assertTrue(SheetSupply::getDisplayData($sheet)['can_assign']);

       // Une personne qui a les droits relance l'affectation depuis la fiche.
       [$_SESSION['glpiactiveprofile']['license'], $_SESSION['glpiactiveprofile']['consumable']] = $all;
       (new AssetsignFormController())->assignSupplies($sheet);
       $this->assertSame([1, 1], [$this->holders($license), $this->given($consumable)]);
       $this->assertFalse(SheetSupply::getDisplayData($sheet)['can_assign']);

       // Sans droit de lecture : rien n'est propose, et l'ecran le dit.
       $_SESSION['glpiactiveprofile']['license'] = 0;
       $other = $this->sheet();
       $this->assertCount(1, SheetSupply::getDisplayData($other)['hidden_types']);
       $this->assertNotNull($other->addSupply('SoftwareLicense', $this->licenseAsAdmin($all[0]), 1));
   }

   private function licenseAsAdmin(int $right): int {
       $saved = $_SESSION['glpiactiveprofile']['license'];
       $_SESSION['glpiactiveprofile']['license'] = $right;
       $id = $this->license(5);
       $_SESSION['glpiactiveprofile']['license'] = $saved;
       return $id;
   }

   public function testOnlyUsableElementsAreAccepted(): void {
       $sheet = $this->sheet();
       $foreign = $this->createTestEntity(0, 'PHPUnit Licences autre');
      foreach ([$this->license(1, ['expire' => '2020-01-01']), $this->license(1, ['entities_id' => $foreign]), 0] as $id) {
          $this->assertNotNull($sheet->addSupply('SoftwareLicense', $id, 1));
      }
       $this->assertNotNull($sheet->addSupply('Computer', $this->computer->getID(), 1));
       $this->assertNull($sheet->addSupply('SoftwareLicense', $this->license(-1), 1), 'illimitee');
       $this->assertSame([], SheetSupply::getAddableTypes($this->sheet(Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT, ['transfer_peer_id' => 1])));
       $this->assertSame([], SheetSupply::getAddableTypes($this->sheet(Assetsign::TYPE_DON)));

       $signed = $this->sheet(Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED);
       $this->assertNotNull($signed->addSupply('SoftwareLicense', $this->license(), 1), 'une fiche signee ne change pas');
   }

   public function testRemovingOrCancellingUndoesOnlyWhatTheSheetDid(): void {
       $given = $this->license();
       $already = $this->license();
       (new \SoftwareLicense_User())->add(['softwarelicenses_id' => $already, 'users_id' => $this->person]);
       $consumable = $this->consumable(2);
       $sheet = $this->sheet();
       $sheet->addSupply('SoftwareLicense', $given, 1);
       $sheet->addSupply('SoftwareLicense', $already, 1);
       $sheet->addSupply('ConsumableItem', $consumable, 2);
       $this->assertSame([1, 1, 2], [$this->holders($given), $this->holders($already), $this->given($consumable)]);

       [$message, $isWarning] = (new AssetsignFormController())->removeSupply($sheet, ['supply_id' => SheetSupply::getForSheet($sheet->getID())[0]['id']]);
       $this->assertFalse($isWarning, $message);
       $this->assertSame(0, $this->holders($given));

       $right = $_SESSION['glpiactiveprofile']['consumable'];
       $_SESSION['glpiactiveprofile']['consumable'] = READ;
       $this->assertFalse(SheetSupply::undoAll($sheet), 'sans droit, GLPI garde l\'affectation');
       $this->assertSame(2, $this->given($consumable));
       $_SESSION['glpiactiveprofile']['consumable'] = $right;

       $sheet->cancelRequest();
       $this->assertSame(2, \Consumable::getUnusedNumber($consumable));
       $this->assertSame(1, $this->holders($already), 'affectation anterieure a la fiche');
   }

   public function testReturnedLicenceIsReleasedOnlyAfterTheSignature(): void {
       $license = $this->license();
       $kept = $this->license();
       $consumable = $this->consumable(1);
       $handover = $this->sheet();
       $handover->addSupply('SoftwareLicense', $license, 1);
       $handover->addSupply('SoftwareLicense', $kept, 1);
       $handover->addSupply('ConsumableItem', $consumable, 1);
       $this->sign($handover);

       $return = $this->sheet(Assetsign::TYPE_RETURN);
       $return->copyHandedItemsFromLastHandover();
       SheetSupply::copyFromHandover($return, $handover->getID());
       $lines = SheetSupply::getForSheet($return->getID());
       $this->assertSame([$license, $kept], array_map('intval', array_column($lines, 'items_id')), 'licences seulement, sans doublon');
       $this->assertNotNull($return->addSupply('ConsumableItem', $consumable, 1));
       $this->assertNotNull($return->addSupply('SoftwareLicense', $this->license(), 1), 'licence que la personne n\'a pas');

       (new AssetsignFormController())->saveSupplyReturn($return, ['returned_supplies' => [$lines[0]['id']]]);
       $this->assertSame(1, $this->holders($license, $this->person), 'rien avant la signature');

       // Le signataire est en libre-service, sans aucun droit.
       $_SESSION['glpiactiveprofile'] = ['interface' => 'helpdesk'];
       $_SESSION['glpiID'] = $this->person;
       $this->sign($return);
       $this->assertSame(0, $this->holders($license));
       $this->assertSame(1, $this->holders($kept, $this->person), 'retour non confirme');
       $this->assertSame(1, $this->given($consumable), 'un consommable ne se restitue pas');
       $this->assertNotEmpty(SheetSupply::getForSheet($return->getID())[0]['date_released']);
       $this->assertSame(0, SheetSupply::onSigned($return), 'relance sans effet');
   }

   public function testReleaseNeedsTheRightOfTheConfirmingPerson(): void {
       $license = $this->license();
       (new \SoftwareLicense_User())->add(['softwarelicenses_id' => $license, 'users_id' => $this->person]);
       $return = $this->sheet(Assetsign::TYPE_RETURN);
       $this->assertNull($return->addSupply('SoftwareLicense', $license, 1));
       $line = (int) SheetSupply::getForSheet($return->getID())[0]['id'];

       $right = $_SESSION['glpiactiveprofile']['license'];
       $_SESSION['glpiactiveprofile']['license'] = READ;
       $this->assertCount(1, $return->saveSupplyReturn([$line]));
       (new AssetsignFormController())->saveSupplyReturn($return, ['returned_supplies' => [$line]]);
       $this->assertSame(0, SheetSupply::onSigned($return));

       // Droit perdu entre la confirmation et la signature.
       $_SESSION['glpiactiveprofile']['license'] = $right;
       $_SESSION['glpiID'] = $this->technician(READ);
       $this->assertSame([], $return->saveSupplyReturn([$line]));
       $this->sign($return);
       $this->assertSame(1, $this->holders($license, $this->person));

       $this->expectException(\RuntimeException::class);
       $return->saveSupplyReturn([$line]);
   }

   public function testDocumentsListTheLinesWithoutTheLicenceKey(): void {
       $sheet = $this->sheet();
       $builder = new HandoverPdfBuilder();
       $this->assertStringNotContainsString('PHPUnit licence CAO', $builder->renderHtml($sheet));
       $sheet->addSupply('SoftwareLicense', $this->license(), 1);
       $sheet->addSupply('ConsumableItem', $this->consumable(4), 3);
       $html = $builder->renderHtml($sheet);
      foreach (['PHPUnit licence CAO', 'PHPUnit CAO 2026.1', 'PHPUnit badge', 'BDG-1'] as $expected) {
          $this->assertStringContainsString($expected, $html);
      }
       $this->assertStringNotContainsString(self::KEY, $html);
       $this->assertStringNotContainsString(self::KEY, (string) json_encode(SheetSupply::getForSheet($sheet->getID())));

       $this->assertStringNotContainsString(self::KEY, $this->render(static fn () => $sheet->showForm($sheet->getID())));
       PassportEvent::recordForAssetsign($sheet);
       $user = new \User();
       $user->getFromDB($this->person);
      foreach ([fn () => PassportEvent::showForItem($this->computer), static fn () => PassportEvent::showForUser($user)] as $show) {
          $page = $this->render($show);
          $this->assertStringContainsString('PHPUnit licence CAO', $page);
          $this->assertStringNotContainsString(self::KEY, $page);
      }
   }

   private function render(callable $show): string {
       ob_start();
      try {
          $show();
      } finally {
          $html = (string) ob_get_clean();
      }
       return $html;
   }

   public function testDepartureListsReturnedAndRemainingLicences(): void {
       $license = $this->license();
       (new \SoftwareLicense_User())->add(['softwarelicenses_id' => $license, 'users_id' => $this->person]);
       $departure = new Departure();
       $departure->getFromDB((int) $departure->add(['entities_id' => $this->entity, 'users_id' => $this->person, 'status' => DepartureLogic::STATUS_OPEN]));
       $return = $this->sheet(Assetsign::TYPE_RETURN, Assetsign::STATUS_SENT, ['plugin_assetsign_departures_id' => $departure->getID()]);
       $this->assertSame(['PHPUnit licence CAO'], SheetSupply::getForDeparture($departure)['remaining']);

       $return->addSupply('SoftwareLicense', $license, 1);
       $return->saveSupplyReturn([(int) SheetSupply::getForSheet($return->getID())[0]['id']]);
       $this->sign($return);
       $data = SheetSupply::getForDeparture($departure);
       $this->assertCount(1, $data['lines']);
       $this->assertSame([], $data['remaining']);

       $this->settings(['departure_check_licenses' => 0]);
       $this->assertNull(SheetSupply::getForDeparture($departure)['remaining']);
   }

   public function testControllerReportsErrors(): void {
       $sheet = $this->sheet();
       $controller = new AssetsignFormController();
       $this->assertTrue($controller->addSupply($sheet, ['supply' => 'rien'])[1]);
       $this->assertFalse($controller->addSupply($sheet, ['supply' => 'SoftwareLicense:' . $this->license()])[1]);
       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
       $this->expectException(\RuntimeException::class);
       $controller->addSupply($sheet, ['supply' => 'SoftwareLicense:' . $this->license()]);
   }
}
