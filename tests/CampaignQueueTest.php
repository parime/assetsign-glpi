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

use CronTask;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignEquipment;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\CampaignQueue;
use GlpiPlugin\Assetsign\MyEquipment;
use GlpiPlugin\Assetsign\PurchaseValue;

/**
 * Issues #626, #628, #631 et #633 : nom d'une campagne, matériel des personnes en attente, valeur
 * d'achat montrée à la personne, envois par lots. Aucune assertion sur un libellé traduit.
 */
final class CampaignQueueTest extends AssetsignTestCase
{
   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $_SESSION['glpiID'] = 2;
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

    /** @param array<string, mixed> $config */
   private function entity(string $name, array $config = []): int {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit 633 ' . $name);
       $DB->insert('glpi_plugin_assetsign_configs', $config + ['entities_id' => $entityId]);
       $_SESSION['glpiactiveentities'][$entityId] = $entityId;
       return $entityId;
   }

   private function person(int $entityId, string $name): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Campagne633', ['entities_id' => $entityId]);
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
       return $usersId;
   }

   private function computer(int $entityId, int $usersId, string $name): int {
       global $DB;
       $computer = $this->createTestComputer($entityId, $name);
       $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
       return $computer->getID();
   }

   private function holder(int $entityId, string $name): int {
       $usersId = $this->person($entityId, $name);
       $this->computer($entityId, $usersId, 'PC ' . $name);
       return $usersId;
   }

   private function launch(int $entityId): Campaign {
       $campaign = Campaign::launch([
           'name' => 'PHPUnit 633', 'entities_id' => $entityId, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0,
           'date_deadline' => date('Y-m-d', strtotime('+30 days')),
       ]);
       $this->assertNotNull($campaign);
       return $campaign;
   }

   private function of(Campaign $campaign, int $usersId): Attestation {
       $attestation = new Attestation();
       $attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]);
       return $attestation;
   }

   private function signature(): string {
       $image = imagecreatetruecolor(200, 80);
       imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
       $ink = (int) imagecolorallocate($image, 0, 0, 0);
       imageline($image, 20, 40, 180, 40, $ink);
       imageline($image, 66, 15, 100, 65, $ink);
       ob_start();
       imagepng($image);
       return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
   }

   private function assertRefused(callable $action): void {
      try {
          $action();
      } catch (\RuntimeException $e) {
          $this->assertNotSame('', $e->getMessage());
          return;
      }
       $this->fail('Action refusée attendue.');
   }

   /** Une ligne en attente, comme si le premier lot s'était arrêté avant cette personne. */
   private function enqueue(Campaign $campaign, int $usersId, int $kind = CampaignQueue::KIND_INVITE): void {
       $this->assertSame(1, CampaignQueue::add($campaign->getID(), $kind, [$usersId]));
   }

   public function testLaunchLeavesNothingBehindOnceEveryoneIsInvited(): void {
       $entityId = $this->entity('lancement');
       $this->holder($entityId, 'Alice');
       $this->holder($entityId, 'Bruno');
       $this->person($entityId, 'Chloe');

       $campaign = $this->launch($entityId);

       $this->assertSame(2, $campaign->getStats()['total'], 'Sans matériel : rien à attester.');
       $this->assertSame([], CampaignQueue::progress($campaign->getID()));
       $this->assertStringContainsString('2', $campaign->launchMessage());
   }

   public function testBatchesResumeWithoutDuplicate(): void {
       global $DB;
       $entityId = $this->entity('reprise');
       $first = $this->holder($entityId, 'Denis');
       $campaign = $this->launch($entityId);
       $others = [$this->holder($entityId, 'Emma'), $this->holder($entityId, 'Farid'), $this->holder($entityId, 'Gaelle')];
       $this->assertSame(4, CampaignQueue::add($campaign->getID(), CampaignQueue::KIND_INVITE, [$first, ...$others, $first]));
       $this->assertSame(0, CampaignQueue::add($campaign->getID(), CampaignQueue::KIND_INVITE, $others), 'Envoi déjà en cours.');

       // Durée nulle : une seule personne par lot. La première est déjà invitée.
       $this->assertSame(0, CampaignQueue::run(0, $campaign->getID()));
       $this->assertSame(1, CampaignQueue::run(0, $campaign->getID()));
       $this->assertSame(
           [['percent' => 50, 'kind' => 0, 'total' => 4, 'done' => 2, 'failed' => 0, 'remaining' => 2]],
           CampaignQueue::progress($campaign->getID())
       );
       $this->assertStringContainsString('4', $campaign->launchMessage());
       $this->assertFalse($campaign->canBeClosedByManager());
       $this->assertRefused(static fn () => (new CampaignPeople($campaign))->plan());

       $task = new CronTask();
       $this->assertTrue($task->getFromDBbyName(Campaign::class, 'assetsignCampaignQueue'));
       $this->assertArrayHasKey('description', Campaign::cronInfo('assetsignCampaignQueue'));
       $this->assertSame(1, Campaign::cronAssetsignCampaignQueue($task));

       $this->assertSame([], CampaignQueue::progress($campaign->getID()));
       $users = array_map('intval', array_column($campaign->getAttestations(), 'users_id'));
       $this->assertSame([$first, ...$others], $users, 'Une invitation par personne.');
       $this->assertSame(0, countElementsInTable(CampaignQueue::getTable(), ['plugin_assetsign_campaigns_id' => $campaign->getID()]));
   }

   public function testAPersonWhoLeftIsNotInvitedAndAClosedCampaignStops(): void {
       global $DB;
       $entityId = $this->entity('depart');
       $this->holder($entityId, 'Hugo');
       $campaign = $this->launch($entityId);
       $gone = $this->holder($entityId, 'Ines');
       $this->enqueue($campaign, $gone);
       $DB->update('glpi_users', ['is_active' => 0], ['id' => $gone]);
       $this->assertSame(0, CampaignQueue::run(5, $campaign->getID()));
       $this->assertSame(1, $campaign->getStats()['total']);

       $late = $this->holder($entityId, 'Jules');
       $this->enqueue($campaign, $late);
       $campaign->close();
       $this->assertSame([], CampaignQueue::progress($campaign->getID()));
       $this->enqueue($campaign, $late);
       $this->assertSame(0, CampaignQueue::run(5, $campaign->getID()), 'Campagne close.');
       $this->assertSame(0, $campaign->remindPending());
   }

   public function testReminderIsSentOnce(): void {
       global $DB;
       $entityId = $this->entity('relance');
       $people = [$this->holder($entityId, 'Karim'), $this->holder($entityId, 'Lea')];
       $campaign = $this->launch($entityId);

       $this->assertSame(2, $campaign->remindPending());
       $this->assertSame(1, (int) $this->of($campaign, $people[0])->fields['reminder_count']);
       $this->assertStringContainsString('2', $campaign->remindMessage(2));

       // Relance automatique passée entre la mise en file et l'envoi : pas de seconde relance.
       $this->enqueue($campaign, $people[0], CampaignQueue::KIND_REMIND);
       $this->assertNotSame('', $campaign->remindMessage(0));
       $this->assertStringContainsString('3', $campaign->remindMessage(3));
       $DB->update(Attestation::getTable(), ['date_last_reminder' => date('Y-m-d H:i:s', time() + 60)], ['id' => $this->of($campaign, $people[0])->getID()]);
       $this->assertSame(0, CampaignQueue::run(5, $campaign->getID()));
       $this->assertSame(1, (int) $this->of($campaign, $people[0])->fields['reminder_count']);

       $this->assertSame(1, $campaign->remindPending([$people[1]]));
       $this->assertSame(2, (int) $this->of($campaign, $people[1])->fields['reminder_count']);
   }

   public function testAFailureIsRetriedThenSetAsideAndNothingIsHalfDone(): void {
       global $DB;
       $entityId = $this->entity('echec');
       $this->holder($entityId, 'Marc');
       $campaign = $this->launch($entityId);
       $victim = $this->holder($entityId, 'Nina');
       $this->enqueue($campaign, $victim);
       $hooks = $GLOBALS['PLUGIN_HOOKS']['item_add']['assetsign'] ?? null;
       $GLOBALS['PLUGIN_HOOKS']['item_add']['assetsign'] = [Attestation::class => static function (): void {
           throw new \RuntimeException('PHPUnit : envoi impossible');
       }];
      try {
          $this->assertSame(0, CampaignQueue::run(5, $campaign->getID()));
      } finally {
          $GLOBALS['PLUGIN_HOOKS']['item_add']['assetsign'] = $hooks;
      }
       $this->assertSame(1, $campaign->getStats()['total'], 'L\'invitation commencée est annulée.');
       $progress = CampaignQueue::progress($campaign->getID())[0];
       $this->assertSame([1, 0, 0], [$progress['failed'], $progress['remaining'], $progress['done']]);
       $this->assertSame(0, CampaignQueue::run(5, $campaign->getID()), 'Laissée de côté.');

       CampaignQueue::retry($campaign->getID());
       $this->assertSame(1, CampaignQueue::run(5, $campaign->getID()));
       $this->assertSame([], CampaignQueue::progress($campaign->getID()));
       $this->assertSame(2, $campaign->getStats()['total']);
   }

   public function testDeletingACampaignEmptiesItsQueue(): void {
       $entityId = $this->entity('suppression');
       $this->holder($entityId, 'Oscar');
       $campaign = $this->launch($entityId);
       $this->enqueue($campaign, $this->holder($entityId, 'Paula'));
       $this->assertTrue($campaign->delete(['id' => $campaign->getID()], true));
       $this->assertSame([], CampaignQueue::progress($campaign->getID()));
   }

   public function testTaskIsKnownToRunOnlyWhenItDid(): void {
       global $DB;
       $where = ['itemtype' => Campaign::class, 'name' => 'assetsignCampaignQueue'];
       $DB->update(CronTask::getTable(), ['lastrun' => null], $where);
       $this->assertFalse(CampaignQueue::isTaskRunning());
       $DB->update(CronTask::getTable(), ['lastrun' => date('Y-m-d H:i:s'), 'state' => CronTask::STATE_WAITING], $where);
       $this->assertTrue(CampaignQueue::isTaskRunning());
   }

   public function testRename(): void {
       $entityId = $this->entity('nom');
       $this->holder($entityId, 'Quentin');
       $campaign = $this->launch($entityId);

       $this->assertRefused(static fn () => $campaign->rename(" \n "));
       $this->assertRefused(static fn () => $campaign->rename(str_repeat('é', Campaign::NAME_MAX + 1)));
       $this->assertSame('PHPUnit 633', $campaign->fields['name']);
       $before = count((new CampaignPeople($campaign))->history());
       $campaign->rename('PHPUnit 633');
       $this->assertCount($before, (new CampaignPeople($campaign))->history(), 'Même nom : rien à noter.');

       $campaign->rename(" Inventaire\n 2026 ");
       $campaign->getFromDB($campaign->getID());
       $this->assertSame('Inventaire 2026', $campaign->fields['name']);
       $message = (new CampaignPeople($campaign))->history()[0]['message'];
       $this->assertStringContainsString('PHPUnit 633', $message);
       $this->assertStringContainsString('Inventaire 2026', $message);

       $campaign->close();
       $campaign->rename(str_repeat('é', Campaign::NAME_MAX));
       $this->assertSame(Campaign::NAME_MAX, mb_strlen((string) $campaign->fields['name']));
   }

   public function testEquipmentOfPendingPeopleOnly(): void {
       global $DB;
       $entityId = $this->entity('materiel');
       $pending = $this->holder($entityId, 'Rosa');
       $signer = $this->holder($entityId, 'Samir');
       $emptied = $this->holder($entityId, 'Tania');
       $same = $this->holder($entityId, 'Ugo');
       $campaign = $this->launch($entityId);
       $this->of($campaign, $signer)->confirm($this->signature(), []);
       $signed = $this->of($campaign, $signer)->fields;

       $sync = new CampaignEquipment($campaign);
       $this->assertSame([], $sync->plan(), 'Rien n\'a changé.');

       $DB->update('glpi_computers', ['name' => 'PC renommé'], ['users_id' => $pending]);
       $added = $this->computer($entityId, $pending, 'PC ajouté');
       $this->computer($entityId, $signer, 'PC après signature');
       $DB->update('glpi_computers', ['users_id' => 0], ['users_id' => $emptied]);

       $preview = $sync->preview(true);
       $this->assertSame([2, 3, 1, 1, 1, 1, 0], [$preview['count'], $preview['pending'], $preview['added'], $preview['removed'], $preview['changed'], $preview['without'], $preview['more']]);
       $line = array_values(array_filter($preview['people'], static fn (array $p): bool => $p['added'] !== []))[0];
       $this->assertStringContainsString('PC ajouté', $line['added'][0]);
       $this->assertStringContainsString('PC renommé', $line['changed'][0]);
       $numbers = $sync->preview(false)['people'];
       $this->assertSame([], array_merge(...array_column($numbers, 'added')), 'Responsable en libre-service : des nombres.');
       $this->assertSame(3, array_sum(array_column($numbers, 'hidden')));

       $people = new CampaignPeople($campaign);
       $this->assertRefused(static fn () => $people->handle(['people_action' => 'sync_items', 'fingerprint' => 'x']));
       $this->assertNotNull($people->viewData(false, true)['equipment']);
       $stale = CampaignLogic::itemsFingerprint($this->of($campaign, $pending)->getItemsToSign());

       $this->assertNotSame('', $people->handle(['people_action' => 'sync_items', 'fingerprint' => $preview['fingerprint'], 'notify' => '1']));

       $attestation = $this->of($campaign, $pending);
       $this->assertSame(['PC renommé', 'PC ajouté'], array_column($attestation->getItems(), 'name'));
       $this->assertSame($added, $attestation->getItems()[1]['items_id']);
       $this->assertNotNull($attestation->fields['date_items']);
       $this->assertSame(1, (int) $attestation->fields['reminder_count']);
       $this->assertSame(CampaignLogic::ATTESTATION_IGNORED, (int) $this->of($campaign, $emptied)->fields['status']);
       $this->assertSame(0, (int) $this->of($campaign, $same)->fields['reminder_count'], 'Sa liste n\'a pas changé.');
       $this->assertSame($signed, $this->of($campaign, $signer)->fields, 'Une attestation signée ne change jamais.');
       $this->assertSame([], $sync->plan());

       // Page restée ouverte sur l'ancienne liste : ni signature ni écart sans relire la nouvelle.
       $this->assertRefused(fn () => $attestation->confirm($this->signature(), [], $stale));
       $this->assertRefused(static fn () => $attestation->reportDiscrepancy([], 'x', $stale));
       $attestation->confirm($this->signature(), [], CampaignLogic::itemsFingerprint($attestation->getItemsToSign()));
       $this->assertSame(CampaignLogic::ATTESTATION_CONFIRMED, (int) $this->of($campaign, $pending)->fields['status']);

       $campaign->close();
       $this->assertRefused(static fn () => $sync->plan());
       $this->assertFalse($sync->isAvailable());
   }

   public function testEquipmentOutOfTheSessionEntitiesIsCountedNotNamed(): void {
       $entityId = $this->entity('visible');
       $elsewhere = $this->createTestEntity(0, 'PHPUnit 633 ailleurs');
       $usersId = $this->holder($entityId, 'Victor');
       $campaign = $this->launch($entityId);
       $this->computer($elsewhere, $usersId, 'PC confidentiel');
       $_SESSION['glpiactiveentities'] = [$entityId => $entityId];

       $line = (new CampaignEquipment($campaign))->preview(true)['people'][0];
       $this->assertSame([[], 1], [$line['added'], $line['hidden']]);
   }

   public function testPurchaseValueIsAnOptionAndEndsUpInTheProof(): void {
       global $DB;
       $entityId = $this->entity('valeur', ['currency_symbol' => 'CHF']);
       $usersId = $this->holder($entityId, 'Wanda');
       $this->computer($entityId, $usersId, 'PC sans valeur');
       $computer = (int) $DB->request(['FROM' => 'glpi_computers', 'WHERE' => ['users_id' => $usersId], 'ORDER' => 'id'])->current()['id'];
       $DB->insert('glpi_infocoms', ['itemtype' => 'Computer', 'items_id' => $computer, 'entities_id' => $entityId, 'value' => 1234.5]);
       $campaign = $this->launch($entityId);

       $this->assertFalse(PurchaseValue::isShownFor($entityId), 'Désactivée par défaut.');
       $this->assertArrayNotHasKey('purchase_label', $this->of($campaign, $usersId)->getItemsToSign()[0]);
       $this->assertArrayNotHasKey('purchase_label', MyEquipment::forSelfService($usersId)[0]);

       $DB->update('glpi_plugin_assetsign_configs', ['show_purchase_value' => 1], ['entities_id' => $entityId]);
      foreach ([$this->of($campaign, $usersId)->getItemsToSign(), MyEquipment::forSelfService($usersId)] as $items) {
          $labels = array_column($items, 'purchase_label');
          $this->assertStringContainsString('CHF', $labels[0]);
          $this->assertStringContainsString('234', $labels[0]);
          $this->assertSame('', $labels[1], 'Sans valeur : rien d\'affiché.');
      }

       $attestation = $this->of($campaign, $usersId);
       $seen = CampaignLogic::itemsFingerprint($attestation->getItemsToSign());
       $DB->update('glpi_infocoms', ['value' => 900], ['itemtype' => 'Computer', 'items_id' => $computer]);
       $this->assertRefused(fn () => $attestation->confirm($this->signature(), [], $seen));
       $attestation->confirm($this->signature(), [], CampaignLogic::itemsFingerprint($attestation->getItemsToSign()));

       $DB->update('glpi_infocoms', ['value' => 5], ['itemtype' => 'Computer', 'items_id' => $computer]);
       $this->assertStringContainsString('900', $this->of($campaign, $usersId)->getItemsToSign()[0]['purchase_label'], 'Valeur du jour de la signature.');
   }
}
