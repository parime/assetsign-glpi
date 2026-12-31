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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\BeneficiaryService;
use GlpiPlugin\Assetsign\BudgetAllocation;
use GlpiPlugin\Assetsign\BudgetSettings;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\PaperSignature;
use GlpiPlugin\Assetsign\Replacement;
use GlpiPlugin\Assetsign\Retention;
use GlpiPlugin\Assetsign\ReturnShipment;
use GlpiPlugin\Assetsign\UsageReport;
use GlpiPlugin\Assetsign\UsageReportLogic;

/**
 * Issue #509 : budget du service posé à l'attribution signée, budget de stock à la restitution signée,
 * d'après les droits de la personne qui envoie la fiche.
 */
final class BudgetAllocationTest extends AssetsignTestCase
{
   private int $entity;
   private int $group;
   private int $person;
   private int $budget;
   private int $stock;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $this->entity = $this->createTestEntity(0, 'PHPUnit Budgets');
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $this->seeEntities($this->entity);
      Config::upsertForEntity($this->entity, ['sign_on_reassignment' => 1, 'confirm_before_sending' => Config::SENDING_IMMEDIATE]);
      $this->group = $this->group('PHPUnit Ventes');
      $this->person = $this->person($this->group);
      $this->budget = $this->budget('PHPUnit Budget ventes');
      $this->stock = $this->budget('PHPUnit Budget stock');
      $this->configure(BeneficiaryService::SOURCE_GROUP);
      $this->assertNull(BudgetSettings::addMapping($this->entity, ['service_id' => $this->group, 'budgets_id' => $this->budget]));
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function seeEntities(int ...$entities): void {
      $_SESSION['glpiactiveentities'] = [0, ...$entities];
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $_SESSION['glpiactiveentities']) . "'";
   }

   private function configure(string $source, int $active = 1): void {
      $this->assertNull(BudgetSettings::save($this->entity, ['is_active' => $active, 'service_source' => $source, 'stock_budgets_id' => $this->stock]));
   }

   private function group(string $name): int {
      global $DB;
      $DB->insert('glpi_groups', ['name' => $name, 'completename' => $name, 'entities_id' => 0, 'is_recursive' => 1, 'level' => 1]);

      return (int) $DB->insertId();
   }

   private function budget(string $name, ?int $entity = null, int $recursive = 0): int {
      global $DB;
      $DB->insert('glpi_budgets', ['name' => $name, 'entities_id' => $entity ?? $this->entity, 'is_recursive' => $recursive]);

      return (int) $DB->insertId();
   }

   /** @param array<string, mixed> $fields */
   private function person(int $group, array $fields = []): int {
      global $DB;
      $id = $this->createTestUser('Alex', 'Budget');
      $DB->update('glpi_users', ['groups_id' => $group] + $fields, ['id' => $id]);

      return $id;
   }

   private function monitor(string $name): \Monitor {
      $monitor = new \Monitor();
      $this->assertTrue($monitor->getFromDB((int) $monitor->add(['name' => $name, 'entities_id' => $this->entity])));

      return $monitor;
   }

   /** Fiche envoyée pour de vrai par la personne connectée. */
   private function send(\CommonDBTM $item, int $type = Assetsign::TYPE_HANDOVER, ?int $person = null, \CommonDBTM ...$with): Assetsign {
      $sheet = new Assetsign();
      $this->assertTrue($sheet->getFromDB((int) $sheet->add([
         'entities_id' => $this->entity, 'itemtype' => $item->getType(), 'items_id' => $item->getID(),
         'users_id' => $person ?? $this->person, 'type' => $type, 'status' => Assetsign::STATUS_PENDING,
      ])));
      foreach ($with as $extra) {
         $this->assertNull(AssetsignItem::attach($sheet, $extra->getType(), $extra->getID()));
      }
      $sheet->launchWorkflow();

      return $sheet;
   }

   /** Signature par une personne sans aucun droit sur le parc. */
   private function sign(Assetsign $sheet): Assetsign {
      $profile = $_SESSION['glpiactiveprofile'];
      $_SESSION['glpiactiveprofile'] = ['interface' => 'helpdesk', 'computer' => 0, 'monitor' => 0, 'infocom' => 0];
      try {
         $this->assertTrue($sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED, 'date_signed' => date('Y-m-d H:i:s')]));
      } finally {
         $_SESSION['glpiactiveprofile'] = $profile;
      }
      $sheet->getFromDB($sheet->getID());

      return $sheet;
   }

   private function budgetOf(\CommonDBTM $item): int {
      $infocom = new \Infocom();

      return $infocom->getFromDBforDevice($item->getType(), $item->getID()) ? (int) $infocom->fields['budgets_id'] : 0;
   }

   private function setBudget(\CommonDBTM $item, int $budget): void {
      $this->assertGreaterThan(0, (int) (new \Infocom())->add(['itemtype' => $item->getType(), 'items_id' => $item->getID(), 'budgets_id' => $budget]));
   }

   private function resultOf(Assetsign $sheet, \CommonDBTM $item): string {
      global $DB;

      return (string) ($DB->request(['FROM' => BudgetAllocation::TABLE, 'WHERE' => [
         'plugin_assetsign_assetsigns_id' => $sheet->getID(), 'itemtype' => $item->getType(), 'items_id' => $item->getID(),
      ]])->current()['result'] ?? '-');
   }

   public function testSignedHandoverSetsTheBudgetOfEveryItemAndFreezesTheService(): void {
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-1');
      $monitor = $this->monitor('PHPUNIT-BUDGET-1-ECRAN');
      $this->setBudget($monitor, $this->stock);
      $sheet = $this->send($computer, Assetsign::TYPE_HANDOVER, null, $monitor);
      $this->assertSame([0, $this->stock], [$this->budgetOf($computer), $this->budgetOf($monitor)], 'rien avant la signature');
      $planned = BudgetAllocation::getDisplayData($sheet);
      $this->assertSame(['PHPUnit Budget ventes', 'PHPUnit Budget ventes'], array_column($planned['rows'], 'budget'));
      $this->assertFalse($planned['is_done']);

      $this->sign($sheet);

      $this->assertSame([$this->budget, $this->budget], [$this->budgetOf($computer), $this->budgetOf($monitor)]);
      $this->assertSame(['group', $this->group, 'PHPUnit Ventes'], [$sheet->fields['service_source'], (int) $sheet->fields['service_id'], $sheet->fields['service_label']]);
      $history = countElementsInTable('glpi_logs', ['itemtype' => 'Computer', 'items_id' => $computer->getID(), 'new_value' => ['LIKE', '%PHPUnit Budget ventes%']]);
      $this->assertSame(1, $history, 'GLPI trace le nouveau budget dans l\'historique du matériel');

      // Le service change ensuite : la fiche garde celui du jour de la signature.
      global $DB;
      $DB->update('glpi_users', ['groups_id' => $this->group('PHPUnit Achats')], ['id' => $this->person]);
      $DB->update('glpi_infocoms', ['budgets_id' => 0], ['itemtype' => 'Computer', 'items_id' => $computer->getID()]);
      BudgetAllocation::onSigned($sheet);
      $this->assertSame(0, $this->budgetOf($computer), 'une fiche déjà traitée ne rejoue rien');
      $data = BudgetAllocation::getDisplayData($sheet);
      $this->assertSame('PHPUnit Ventes', $data['service']);
      $html = TemplateRenderer::getInstance()->render('@assetsign/_sheet_budget.html.twig', ['budget' => $data]);
      $this->assertStringContainsString('PHPUnit Budget ventes', $html);

      $sheet->update(['id' => $sheet->getID(), 'service_label' => 'Autre']);
      $sheet->getFromDB($sheet->getID());
      $this->assertSame('PHPUnit Ventes', $sheet->fields['service_label']);
      Retention::anonymizeSheet($sheet->getID(), $this->entity, 1, false);
      $sheet->getFromDB($sheet->getID());
      $this->assertSame(['', ''], [$sheet->fields['service_source'], $sheet->fields['service_label']]);
   }

   public function testSignedReturnGoesBackToStockExceptMissingItems(): void {
      global $DB;
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-2');
      [$returned, $missing] = [$this->monitor('PHPUNIT-BUDGET-2-RENDU'), $this->monitor('PHPUNIT-BUDGET-2-MANQUANT')];
      foreach ([$computer, $returned, $missing] as $item) {
         $this->setBudget($item, $this->budget);
      }
      $sheet = $this->send($computer, Assetsign::TYPE_RETURN, null, $returned, $missing);
      $DB->update(AssetsignItem::getTable(), ['return_state' => AssetsignItem::RETURN_MISSING], ['plugin_assetsign_assetsigns_id' => $sheet->getID(), 'items_id' => $missing->getID()]);

      $this->sign($sheet);

      $this->assertSame([$this->stock, $this->stock, $this->budget], array_map($this->budgetOf(...), [$computer, $returned, $missing]));
      $this->assertSame(BudgetAllocation::MISSING, $this->resultOf($sheet, $missing));
      $this->assertSame('', $sheet->fields['service_source']);
   }

   public function testReturnOfAnAssetNowHeldBySomeoneElseIsLeftAlone(): void {
      global $DB;
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-3');
      $this->setBudget($computer, $this->budget);
      $sheet = $this->send($computer, Assetsign::TYPE_RETURN);
      $DB->update('glpi_computers', ['users_id' => $this->person(0)], ['id' => $computer->getID()]);
      $this->sign($sheet);
      $this->assertSame($this->budget, $this->budgetOf($computer));
      $this->assertSame(BudgetAllocation::OTHER_HOLDER, $this->resultOf($sheet, $computer));
   }

   public function testNoServiceNoMappingAndNoStockChangeNothing(): void {
      $noService = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-4A');
      $sheet = $this->sign($this->send($noService, Assetsign::TYPE_HANDOVER, $this->person(0)));
      $this->assertSame(BudgetAllocation::NO_SERVICE, $this->resultOf($sheet, $noService));
      $this->assertSame('', BudgetAllocation::getDisplayData($sheet)['service']);

      $noMapping = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-4B');
      $this->setBudget($noMapping, $this->stock);
      $sheet = $this->send($noMapping, Assetsign::TYPE_HANDOVER, $this->person($this->group('PHPUnit Sans budget')));
      $planned = BudgetAllocation::getDisplayData($sheet);
      $this->assertSame([''], array_column($planned['rows'], 'budget'));
      $this->sign($sheet);
      $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status'], 'la signature n\'est pas bloquée');
      $this->assertSame(BudgetAllocation::NO_MAPPING, $this->resultOf($sheet, $noMapping));
      $this->assertSame($this->stock, $this->budgetOf($noMapping));
      $this->assertSame('PHPUnit Sans budget', $sheet->fields['service_label']);

      $this->stock = 0;
      $this->configure(BeneficiaryService::SOURCE_GROUP);
      $sheet = $this->sign($this->send($noService, Assetsign::TYPE_RETURN));
      $this->assertSame(BudgetAllocation::NO_STOCK, $this->resultOf($sheet, $noService));
   }

   public function testCancelledSheetAndDisabledOptionChangeNothing(): void {
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-5');
      $sheet = $this->send($computer);
      $sheet->cancelRequest();
      $this->assertSame(0, $this->budgetOf($computer));
      $this->assertSame('', $this->resultOf($sheet, $computer));
      $this->assertNull(BudgetAllocation::getDisplayData($sheet));

      $this->configure(BeneficiaryService::SOURCE_GROUP, 0);
      $sheet = $this->sign($this->send($computer));
      $this->assertSame(0, $this->budgetOf($computer));
      $this->assertSame('-', $this->resultOf($sheet, $computer));
      $this->assertSame('', $sheet->fields['service_source']);
      $this->assertNull(BudgetAllocation::getDisplayData($sheet));
      $this->assertFalse(BudgetSettings::summary($this->createTestEntity(0, 'PHPUnit Budgets neuve'))['is_active']);
   }

   /** Le droit est celui de la personne qui envoie, vérifié matériel par matériel. */
   public function testOnlyWhatTheSenderMayModifyIsWritten(): void {
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-6');
      $monitor = $this->monitor('PHPUNIT-BUDGET-6-ECRAN');
      $right = $_SESSION['glpiactiveprofile']['monitor'];
      $_SESSION['glpiactiveprofile']['monitor'] = READ;
      $sheet = $this->send($computer, Assetsign::TYPE_HANDOVER, null, $monitor);
      $_SESSION['glpiactiveprofile']['monitor'] = $right;
      // La signature se fait ici avec tous les droits : ils ne comptent pas.
      $this->assertTrue($sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]));
      $this->assertSame([$this->budget, 0], [$this->budgetOf($computer), $this->budgetOf($monitor)]);
      $this->assertSame(BudgetAllocation::NO_RIGHT, $this->resultOf($sheet, $monitor));

      $right = $_SESSION['glpiactiveprofile']['infocom'];
      $_SESSION['glpiactiveprofile']['infocom'] = READ;
      $other = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-6B');
      $sheet = $this->send($other);
      $_SESSION['glpiactiveprofile']['infocom'] = $right;
      $this->sign($sheet);
      $this->assertSame(BudgetAllocation::NO_RIGHT, $this->resultOf($sheet, $other));
   }

   public function testNobodyLoggedInAtSendingGivesNoRight(): void {
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-7');
      unset($_SESSION['glpiID']);
      $sheet = $this->send($computer);
      $_SESSION['glpiID'] = 2;
      $this->sign($sheet);
      $this->assertSame(BudgetAllocation::NOT_CHECKED, $this->resultOf($sheet, $computer));
      $this->assertSame(0, $this->budgetOf($computer));
   }

   /** Brouillon jamais envoyé, signé sur papier : la personne qui joint le scan émet la fiche. */
   public function testPaperSignatureOfADraftUsesTheRightsOfWhoeverAttachesTheScan(): void {
      global $DB;
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-7B');
      $sheet = new Assetsign();
      $this->assertTrue($sheet->getFromDB((int) $sheet->add([
         'entities_id' => $this->entity, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
         'users_id' => $this->person, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_DRAFT,
      ])));
      $yesterday = date('Y-m-d', strtotime('-1 day'));
      $DB->update(Assetsign::getTable(), ['date_creation' => $yesterday . ' 08:00:00'], ['id' => $sheet->getID()]);
      $sheet->getFromDB($sheet->getID());
      // Changement de service aujourd'hui, signature portée sur le papier hier : l'ancien service compte.
      $new = $this->group('PHPUnit Nouveau service');
      $DB->update('glpi_users', ['groups_id' => $new], ['id' => $this->person]);
      $DB->insert('glpi_logs', [
         'itemtype' => 'User', 'items_id' => $this->person, 'id_search_option' => 13, 'linked_action' => 0,
         'date_mod' => date('Y-m-d H:i:s'), 'old_id' => $this->group, 'new_id' => $new,
      ]);
      $scan = (string) tempnam(sys_get_temp_dir(), 'budget509');
      file_put_contents($scan, "%PDF-1.4\n% papier\n%%EOF\n");
      try {
         PaperSignature::attachScan($sheet, $scan, 'scan.pdf', 2, $yesterday);
      } finally {
         @unlink($scan);
      }
      $this->assertSame('PHPUnit Ventes', $sheet->fields['service_label']);
      $this->assertSame($this->budget, $this->budgetOf($computer));
   }

   public function testItemAddedAfterSendingIsCheckedForThePersonWhoAddsIt(): void {
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-8');
      $monitor = $this->monitor('PHPUNIT-BUDGET-8-ECRAN');
      $sheet = $this->send($computer);
      $this->assertNull($sheet->addInventoriedItem('Monitor', $monitor->getID()));
      $this->sign($sheet);
      $this->assertSame($this->budget, $this->budgetOf($monitor));
   }

   public function testAssetMovedToAnotherEntityOrDeletedBudgetIsLeftAlone(): void {
      global $DB;
      $moved = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-9A');
      $sheet = $this->send($moved);
      $DB->update('glpi_computers', ['entities_id' => $this->createTestEntity(0, 'PHPUnit Budgets ailleurs')], ['id' => $moved->getID()]);
      $this->sign($sheet);
      $this->assertSame(BudgetAllocation::MOVED, $this->resultOf($sheet, $moved));

      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-9B');
      $sheet = $this->send($computer);
      $DB->update('glpi_budgets', ['is_deleted' => 1], ['id' => $this->budget]);
      $this->sign($sheet);
      $this->assertSame(BudgetAllocation::BUDGET_UNUSABLE, $this->resultOf($sheet, $computer));
      $this->assertSame(0, $this->budgetOf($computer));
      $this->assertFalse(BudgetSettings::display($this->entity)['mappings'][0]['usable']);
   }

   public function testReplacementSendsTheOldAssetBackToStock(): void {
      global $DB;
      $old = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-10-ANCIEN');
      $new = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-10-NOUVEAU');
      $DB->update('glpi_computers', ['users_id' => $this->person], ['id' => $old->getID()]);
      $old->getFromDB($old->getID());
      $this->setBudget($old, $this->budget);
      $this->sign(Replacement::create($old, $new, ['reason' => Replacement::REASON_FAILURE]));
      $this->assertSame([$this->stock, $this->budget], [$this->budgetOf($old), $this->budgetOf($new)]);
   }

   /** Passation : jamais de passage par le stock, quel que soit l'ordre des signatures. */
   public function testTransferFollowsTheNewHolderAfterBothSignatures(): void {
      global $DB;
      foreach (['return', 'handover'] as $index => $first) {
         $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-11-' . $index);
         $DB->update('glpi_computers', ['users_id' => $this->person(0)], ['id' => $computer->getID()]);
         $sheets = Assetsign::createTransfer('Computer', $computer->getID(), $this->person);
         $this->sign($sheets[$first]);
         $this->assertSame(0, $this->budgetOf($computer), 'rien après une seule signature');
         $this->assertNull(BudgetAllocation::getDisplayData($sheets['return']));
         $this->assertFalse(BudgetAllocation::getDisplayData($sheets['handover'])['is_done']);
         $this->sign($sheets[$first === 'return' ? 'handover' : 'return']);
         $this->assertSame($this->budget, $this->budgetOf($computer));
      }
   }

   /** Colis : le budget attend le contrôle, qui peut déclarer un élément manquant. */
   public function testParcelReturnWaitsForTheCheck(): void {
      Config::upsertForEntity($this->entity, ['enable_return_tracking' => 1]);
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-12');
      $monitor = $this->monitor('PHPUNIT-BUDGET-12-ECRAN');
      foreach ([$computer, $monitor] as $item) {
         $this->setBudget($item, $this->budget);
      }
      $sheet = $this->send($computer, Assetsign::TYPE_RETURN, null, $monitor);
      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $this->sign($sheet);
      $this->assertSame($this->budget, $this->budgetOf($computer));
      $this->assertFalse(BudgetAllocation::getDisplayData($sheet)['is_done']);

      $shipment->receive();
      $line = AssetsignItem::getForAssetsign($sheet->getID())[0];
      $sheet->saveReturnCheck([(int) $line['id'] => AssetsignItem::RETURN_MISSING]);
      $shipment->completeCheck();
      $this->assertSame([$this->stock, $this->budget], [$this->budgetOf($computer), $this->budgetOf($monitor)]);
   }

   public function testServiceReadInAnAccountFieldIsAlsoTheOneOfTheUsageReport(): void {
      $this->configure(BeneficiaryService::SOURCE_CODE);
      $this->assertNotNull(BudgetSettings::addMapping($this->entity, ['code' => ' ', 'budgets_id' => $this->budget]));
      $this->assertNull(BudgetSettings::addMapping($this->entity, ['code' => 'ANA-42', 'budgets_id' => $this->budget]));
      $this->assertNull(BudgetSettings::addMapping($this->entity, ['code' => 'ANA-43', 'budgets_id' => $this->budget]), 'plusieurs services, un budget');
      $display = BudgetSettings::display($this->entity);
      $this->assertSame(['ANA-42', 'ANA-43'], array_column($display['mappings'], 'service'));
      $this->assertSame(1, $display['others'], 'la correspondance des groupes est conservée');

      $person = $this->person($this->group, ['registration_number' => 'ANA-42']);
      $first = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-13A');
      $this->sign($this->send($first, Assetsign::TYPE_HANDOVER, $person));
      $this->assertSame($this->budget, $this->budgetOf($first));
      $second = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-13B');
      $this->sign($this->send($second, Assetsign::TYPE_HANDOVER, $this->person($this->group)));

      $today = date('Y-m-d');
      $rows = UsageReport::collect($today, $today, [$this->entity], $today);
      $this->assertSame(['ANA-42', 1], [$rows[0]['service'], $rows[0]['days']]);
      $this->assertSame([UsageReportLogic::FROM_ACCOUNT, 0], array_column($rows, 'group'));
      $this->assertSame(['ANA-42', $rows[1]['service']], array_column(UsageReportLogic::totals($rows), 'service'));
   }

   public function testCategoryOfTheAccount(): void {
      global $DB;
      $DB->insert('glpi_usercategories', ['name' => 'PHPUnit Compta']);
      $category = (int) $DB->insertId();
      $this->configure(BeneficiaryService::SOURCE_CATEGORY);
      $this->assertNull(BudgetSettings::addMapping($this->entity, ['service_id' => $category, 'budgets_id' => $this->budget]));
      $computer = $this->createTestComputer($this->entity, 'PHPUNIT-BUDGET-14');
      $sheet = $this->sign($this->send($computer, Assetsign::TYPE_HANDOVER, $this->person(0, ['usercategories_id' => $category])));
      $this->assertSame($this->budget, $this->budgetOf($computer));
      $this->assertSame('PHPUnit Compta', $sheet->fields['service_label']);
   }

   public function testOnlyBudgetsVisibleToTheAdministratorCanBeChosen(): void {
      $hiddenEntity = $this->createTestEntity(0, 'PHPUnit Budgets cachée');
      $hidden = $this->budget('PHPUnit Budget caché', $hiddenEntity);
      $this->assertNotNull(BudgetSettings::addMapping($this->entity, ['service_id' => $this->group, 'budgets_id' => $hidden]));
      $this->assertNotNull(BudgetSettings::save($this->entity, ['service_source' => 'group', 'stock_budgets_id' => $hidden]));
      // Visible, mais d'une entité sans lien avec celle que l'on règle.
      $this->seeEntities($this->entity, $hiddenEntity);
      $this->assertNotNull(BudgetSettings::addMapping($this->entity, ['service_id' => $this->group, 'budgets_id' => $hidden]));
      $this->assertNull(BudgetSettings::addMapping($this->entity, ['service_id' => $this->group, 'budgets_id' => $this->budget('PHPUnit Budget commun', 0, 1)]));
      $this->assertNotNull(BudgetSettings::save($this->entity, ['service_source' => 'inconnu']));
      $this->assertNotNull(BudgetSettings::addMapping($this->entity, ['service_id' => 0, 'budgets_id' => $this->budget]));

      // Un autre administrateur, sans cette entité : ni le nom du budget, ni sa perte à l'enregistrement.
      $this->seeEntities();
      $display = BudgetSettings::display($this->entity);
      $this->assertTrue($display['stock_locked']);
      $this->assertStringNotContainsString('PHPUnit Budget stock', $display['stock_name']);
      $this->assertNull(BudgetSettings::save($this->entity, ['is_active' => 1, 'service_source' => 'group']));
      $this->assertSame($this->stock, (int) BudgetSettings::getForEntity($this->entity)['stock_budgets_id']);
   }

   public function testChildEntityInheritsThenHasItsOwnSettings(): void {
      $child = $this->createTestEntity($this->entity, 'PHPUnit Budgets fille');
      $this->seeEntities($this->entity, $child);
      $this->assertSame($this->entity, (int) BudgetSettings::getActive($child)['entities_id']);
      $this->assertNotSame('', BudgetSettings::display($child)['inherited_from']);
      $this->assertNotNull(BudgetSettings::addMapping($child, ['service_id' => $this->group, 'budgets_id' => $this->budget]));

      $this->assertNull(BudgetSettings::save($child, ['service_source' => 'group']));
      $this->assertNull(BudgetSettings::getActive($child));
      $this->assertSame([], BudgetSettings::display($child)['mappings']);
      BudgetSettings::deleteForEntity($child);
      $this->assertNotNull(BudgetSettings::getActive($child));

      $id = BudgetSettings::display($this->entity)['mappings'][0]['id'];
      BudgetSettings::deleteMapping($child, $id);
      $this->assertCount(1, BudgetSettings::display($this->entity)['mappings'], 'une autre entité ne retire rien');
      BudgetSettings::deleteMapping($this->entity, $id);
      $this->assertSame([], BudgetSettings::display($this->entity)['mappings']);
   }

   public function testSettingsPageAndSummaryRender(): void {
      foreach ([true, false] as $canEdit) {
         $html = TemplateRenderer::getInstance()->render('@assetsign/budget_settings.html.twig', [
            'budget' => BudgetSettings::display($this->entity), 'entity_id' => $this->entity, 'entity_name' => 'PHPUnit',
            'can_edit' => $canEdit, 'action' => '/x', 'config_url' => '/y',
         ]);
         $this->assertStringContainsString('PHPUnit Budget ventes', $html);
         $this->assertSame($canEdit, str_contains($html, 'name="add_mapping"'));
      }
      $html = TemplateRenderer::getInstance()->render('@assetsign/_budget_summary.html.twig', ['budget' => BudgetSettings::summary($this->entity), 'entity_id' => $this->entity]);
      $this->assertStringContainsString('budgetsettings.php?entities_id=' . $this->entity, $html);
   }
}
