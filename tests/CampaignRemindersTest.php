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

use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;

/**
 * Campagnes d'attestation (issue #158) : relance manuelle des seules réponses en attente,
 * relances automatiques selon les délais de l'entité et jusqu'à la date limite, périmètre
 * restreint à un profil.
 */
final class CampaignRemindersTest extends AssetsignTestCase
{
   public function testManualReminderTargetsOnlyPendingAnswers(): void {
       global $DB;
       $entityId = $this->entityWithConfig('PHPUnit Campagne relance manuelle');
       $pending = $this->holder($entityId, 'Alice', 1);
       $answered = $this->holder($entityId, 'Bruno', 1);
       $campaign = $this->launch($entityId);
       $DB->update(Attestation::getTable(), ['status' => CampaignLogic::ATTESTATION_CONFIRMED], ['id' => $this->attestationFor($campaign, $answered)->getID()]);

       $this->assertSame(1, $campaign->remindPending());

       $this->assertSame(1, (int) $this->attestationFor($campaign, $pending)->fields['reminder_count']);
       $this->assertSame(0, (int) $this->attestationFor($campaign, $answered)->fields['reminder_count']);
   }

   public function testAutomaticRemindersFollowTheDelaysOfTheEntity(): void {
       global $DB;
       $entityId = $this->entityWithConfig('PHPUnit Campagne relance auto', ['reminder_delays' => '3,7']);
       $old = $this->holder($entityId, 'Chloe', 1);
       $fresh = $this->holder($entityId, 'David', 1);
       $campaign = $this->launch($entityId);
       $DB->update(Attestation::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-4 days'))], ['id' => $this->attestationFor($campaign, $old)->getID()]);

       $this->assertGreaterThanOrEqual(1, Campaign::runReminders());

       $this->assertSame(1, (int) $this->attestationFor($campaign, $old)->fields['reminder_count']);
       $this->assertSame(0, (int) $this->attestationFor($campaign, $fresh)->fields['reminder_count']);
   }

   public function testNoAutomaticReminderAfterTheDeadline(): void {
       global $DB;
       $entityId = $this->entityWithConfig('PHPUnit Campagne echue', ['reminder_delays' => '1']);
       $holder = $this->holder($entityId, 'Elise', 1);
       $campaign = $this->launch($entityId);
       $DB->update(Campaign::getTable(), ['date_deadline' => date('Y-m-d', strtotime('-2 days'))], ['id' => $campaign->getID()]);
       $DB->update(Attestation::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-10 days'))], ['id' => $this->attestationFor($campaign, $holder)->getID()]);

       Campaign::runReminders();

       $this->assertSame(0, (int) $this->attestationFor($campaign, $holder)->fields['reminder_count']);
   }

   public function testCronTaskRunsTheReminders(): void {
       global $DB;
       $entityId = $this->entityWithConfig('PHPUnit Campagne tache', ['reminder_delays' => '1']);
       $holder = $this->holder($entityId, 'Fabien', 1);
       $campaign = $this->launch($entityId);
       $DB->update(Attestation::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-2 days'))], ['id' => $this->attestationFor($campaign, $holder)->getID()]);

       $this->assertSame(1, Campaign::cronAssetsignCampaigns(new \CronTask()));

       $this->assertSame(1, (int) $this->attestationFor($campaign, $holder)->fields['reminder_count']);
       $this->assertArrayHasKey('description', Campaign::cronInfo('assetsignCampaigns'));
       $this->assertSame([], Campaign::cronInfo('autre'));
   }

   public function testProfileFilterRestrictsTheHolders(): void {
       global $DB;
       $entityId = $this->entityWithConfig('PHPUnit Campagne profil');
       $selfService = $this->holder($entityId, 'Gael', 1);
       $technician = $this->holder($entityId, 'Hana', 1);
       $DB->update('glpi_profiles_users', ['profiles_id' => 6], ['users_id' => $technician, 'entities_id' => $entityId]);

       $campaign = Campaign::launch([
           'name'          => 'PHPUnit campagne profil',
           'entities_id'   => $entityId,
           'is_recursive'  => false,
           'groups_id'     => 0,
           'profiles_id'   => 6,
           'date_deadline' => date('Y-m-d', strtotime('+30 days')),
       ]);

       $users = array_map('intval', array_column($campaign->getAttestations(), 'users_id'));
       $this->assertSame([$technician], $users);
       $this->assertNotContains($selfService, $users);
   }

   private function entityWithConfig(string $name, array $config = []): int {
       global $DB;
       $entityId = $this->createTestEntity(0, $name);
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $entityId] + $config);
       return $entityId;
   }

   /** Même préparation que CampaignTest : personne habilitée sur l'entité, matériel affecté. */
   private function holder(int $entityId, string $name, int $count): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Detenteur', ['entities_id' => $entityId]);
      if (countElementsInTable('glpi_profiles_users', ['users_id' => $usersId, 'entities_id' => $entityId]) === 0) {
          $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
      }
      for ($i = 1; $i <= $count; $i++) {
          $computer = $this->createTestComputer($entityId, "PHPUnit PC campagne $name $i");
          $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
      }
       return $usersId;
   }

   private function launch(int $entityId): Campaign {
       return Campaign::launch([
           'name'          => 'PHPUnit campagne relances',
           'entities_id'   => $entityId,
           'is_recursive'  => false,
           'groups_id'     => 0,
           'profiles_id'   => 0,
           'date_deadline' => date('Y-m-d', strtotime('+30 days')),
       ]);
   }

   private function attestationFor(Campaign $campaign, int $usersId): Attestation {
       $attestation = new Attestation();
       $attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]);
       return $attestation;
   }
}
