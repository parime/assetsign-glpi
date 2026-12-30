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

use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Signature;

/**
 * Dossier de départ (issue #157) : relances, déclencheur « date de fin du compte », tâche
 * automatique et signature en présence d'un témoin.
 */
final class DepartureFollowUpTest extends AssetsignTestCase
{
   public function testEveryTriggerAndStatusHasALabel(): void {
       $this->assertSame(
           [DepartureLogic::TRIGGER_MANUAL, DepartureLogic::TRIGGER_DEACTIVATION, DepartureLogic::TRIGGER_END_DATE, DepartureLogic::TRIGGER_SUPERVISOR],
           array_keys(Departure::getTriggerLabels())
       );
       $this->assertSame(
           [DepartureLogic::STATUS_OPEN, DepartureLogic::STATUS_SIGNED, DepartureLogic::STATUS_CANCELLED],
           array_keys(Departure::getStatusLabels())
       );
       $this->assertNotContains('', Departure::getStatusLabels());
   }

   public function testSignUrlPointsToTheDepartureForm(): void {
       [, $usersId] = $this->personWithComputers('Hugo', 1);
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);

       $this->assertStringEndsWith('/plugins/assetsign/front/departure.form.php?id=' . $departure->getID(), $departure->getSignUrl());
   }

   public function testManualReminderIsCountedAndDated(): void {
       [, $usersId] = $this->personWithComputers('Ines', 1);
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);

       $departure->sendReminderNow();

       $departure->getFromDB($departure->getID());
       $this->assertSame(1, (int) $departure->fields['reminder_count']);
       $this->assertNotEmpty($departure->fields['date_last_reminder']);
   }

   public function testAClosedDepartureIsNeverReminded(): void {
       [, $usersId] = $this->personWithComputers('Jules', 1);
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);
       $departure->cancel();
       $departure->getFromDB($departure->getID());

       $this->expectException(\RuntimeException::class);
       $departure->sendReminderNow();
   }

   public function testSigningAClosedDepartureIsRefused(): void {
       [, $usersId] = $this->personWithComputers('Karim', 1);
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);
       $departure->cancel();
       $departure->getFromDB($departure->getID());

       $this->expectException(\RuntimeException::class);
       $departure->sign(self::fakeSignaturePng(), []);
   }

   public function testAutomaticRemindersFollowTheConfiguredDelays(): void {
       global $DB;
       [$entityId, $usersId] = $this->personWithComputers('Lea', 1);
       $DB->update('glpi_plugin_assetsign_configs', ['reminder_delays' => '3,7', 'max_reminders' => 0], ['entities_id' => $entityId]);
       $due = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);
       $DB->update(Departure::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-4 days'))], ['id' => $due->getID()]);

       [, $otherUsersId] = $this->personWithComputers('Marc', 1);
       $fresh = Departure::prepareFor($otherUsersId, DepartureLogic::TRIGGER_MANUAL);

       $this->assertGreaterThanOrEqual(1, Departure::runReminders());

       $due->getFromDB($due->getID());
       $fresh->getFromDB($fresh->getID());
       $this->assertSame(1, (int) $due->fields['reminder_count'], 'Créé il y a 4 jours, premier délai de 3 jours : relancé.');
       $this->assertSame(0, (int) $fresh->fields['reminder_count'], 'Créé aujourd\'hui : pas encore de relance.');

       // Juste relancé : le délai suivant (7 jours) n'est pas écoulé.
       Departure::runReminders();
       $due->getFromDB($due->getID());
       $this->assertSame(1, (int) $due->fields['reminder_count']);
   }

   public function testMaximumNumberOfRemindersIsRespected(): void {
       global $DB;
       [$entityId, $usersId] = $this->personWithComputers('Nina', 1);
       $DB->update('glpi_plugin_assetsign_configs', ['reminder_delays' => '1', 'max_reminders' => 1], ['entities_id' => $entityId]);
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);
       $DB->update(Departure::getTable(), [
           'date_creation'      => date('Y-m-d H:i:s', strtotime('-30 days')),
           'reminder_count'     => 1,
           'date_last_reminder' => date('Y-m-d H:i:s', strtotime('-20 days')),
       ], ['id' => $departure->getID()]);

       Departure::runReminders();

       $departure->getFromDB($departure->getID());
       $this->assertSame(1, (int) $departure->fields['reminder_count']);
   }

   public function testEndDateTriggerPreparesTheDepartureOnceWhenEnabled(): void {
       global $DB;
       [$entityId, $usersId] = $this->personWithComputers('Oscar', 1);
       $DB->update('glpi_users', ['end_date' => date('Y-m-d H:i:s', strtotime('+2 days'))], ['id' => $usersId]);

       Departure::runEndDateTriggers();
       $this->assertNull(Departure::findOpenFor($usersId), 'Déclencheur désactivé par défaut.');

       $DB->update('glpi_plugin_assetsign_configs', ['departure_on_end_date' => 1, 'departure_end_date_days' => 7], ['entities_id' => $entityId]);
       $this->assertGreaterThanOrEqual(1, Departure::runEndDateTriggers());

       $departure = Departure::findOpenFor($usersId);
       $this->assertNotNull($departure);
       $this->assertSame(DepartureLogic::TRIGGER_END_DATE, (int) $departure->fields['trigger_type']);
       $this->assertSame(substr(date('Y-m-d', strtotime('+2 days')), 0, 10), (string) $departure->fields['date_departure']);

       // Annulé puis nouveau passage de la tâche : pas de second dossier dans les 30 jours.
       $departure->cancel();
       Departure::runEndDateTriggers();
       $this->assertNull(Departure::findOpenFor($usersId));
   }

   public function testEndDateOutsideTheWindowTriggersNothing(): void {
       global $DB;
       [$entityId, $usersId] = $this->personWithComputers('Paula', 1);
       $DB->update('glpi_users', ['end_date' => date('Y-m-d H:i:s', strtotime('+40 days'))], ['id' => $usersId]);
       $DB->update('glpi_plugin_assetsign_configs', ['departure_on_end_date' => 1, 'departure_end_date_days' => 7], ['entities_id' => $entityId]);

       Departure::runEndDateTriggers();

       $this->assertNull(Departure::findOpenFor($usersId));
   }

   public function testCronTaskCountsItsWork(): void {
       global $DB;
       [$entityId, $usersId] = $this->personWithComputers('Quentin', 1);
       $DB->update('glpi_plugin_assetsign_configs', ['reminder_delays' => '1'], ['entities_id' => $entityId]);
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);
       $DB->update(Departure::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-2 days'))], ['id' => $departure->getID()]);

       $task = new \CronTask();
       $this->assertSame(1, Departure::cronAssetsignDepartures($task));
       $departure->getFromDB($departure->getID());
       $this->assertSame(1, (int) $departure->fields['reminder_count'], 'La tâche passe par les relances.');
       $this->assertArrayHasKey('description', Departure::cronInfo('assetsignDepartures'));
       $this->assertSame([], Departure::cronInfo('autre'));
   }

   public function testSignatureInFrontOfATechnicianNamesTheWitness(): void {
       [, $usersId] = $this->personWithComputers('Rose', 1);
       $witnessId = $this->createTestUser('Sacha', 'Temoin');
       $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);

       $departure->sign(self::fakeSignaturePng(), ['ip' => '192.0.2.2'], $witnessId);

       $children = $departure->getChildren();
       $this->assertNotEmpty($children);
       $proof = Signature::getForAssetsign((int) $children[0]['id']);
       $this->assertNotNull($proof);
       $this->assertStringContainsString('Sacha', (string) $proof['witness_name']);
   }

   private static function fakeSignaturePng(): string {
       $image = imagecreatetruecolor(200, 80);
       imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
       $ink = imagecolorallocate($image, 0, 0, 0);
       imageline($image, 20, 40, 180, 40, $ink);
       imageline($image, 66, 15, 100, 65, $ink);
       ob_start();
       imagepng($image);
       $binary = ob_get_clean();
       imagedestroy($image);

       return 'data:image/png;base64,' . base64_encode($binary);
   }

   /** Même préparation que DepartureTest : personne et matériels affectés par écriture directe. */
   private function personWithComputers(string $name, int $count): array {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit Depart suivi ' . $name);
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $entityId]);
       $usersId = $this->createTestUser($name, 'Partant', ['entities_id' => $entityId]);
       for ($i = 1; $i <= $count; $i++) {
           $computer = $this->createTestComputer($entityId, "PHPUnit PC depart suivi $name $i");
           $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
       }
       return [$entityId, $usersId];
   }
}
