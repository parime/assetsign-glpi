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
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\Notification\NotificationTexts;
use GlpiPlugin\Assetsign\NotificationTargetReturnShipment;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\ReturnShipment;
use GlpiPlugin\Assetsign\TechnicianSignature;

/**
 * Issue #323 : retour à distance d'un matériel : mode, colis, réception, contrôle, relances.
 * Personnes, transporteur et numéros fictifs.
 */
final class ReturnShipmentTest extends AssetsignTestCase
{
   private const EMAIL_PERSON  = 'personne.colis@example.test';
   private const EMAIL_MANAGER = 'parc.colis@example.test';
   private const EMAIL_TECH    = 'technicien.colis@example.test';

   private const SETTINGS = [
      'enable_return_tracking' => 1,
      'return_address'         => "Service informatique\n1 rue Fictive",
      'return_instructions'    => 'Carton rigide',
      'return_tracking_url'    => 'https://suivi.example/?n={tracking}',
      'return_shipping_days'   => 5,
      'return_reminder_delays' => '2,7',
      'return_escalation_days' => 10,
      'confirm_before_sending' => Config::SENDING_IMMEDIATE,
   ];

   private int $entity;
   private int $person;
   private int $technician;
   private int $manager;
   private mixed $savedRight;
   private mixed $savedUser;
   private mixed $savedNotifications;
   private mixed $savedEntity;

   protected function setUp(): void {
      parent::setUp();
      global $CFG_GLPI;
      $this->savedRight = $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] ?? null;
      $this->savedUser = $_SESSION['glpiID'] ?? null;
      $this->savedEntity = $_SESSION['glpiactive_entity'] ?? null;
      $this->savedNotifications = [$CFG_GLPI['use_notifications'] ?? 0, $CFG_GLPI['notifications_mailing'] ?? 0];
      $CFG_GLPI['use_notifications'] = 1;
      $CFG_GLPI['notifications_mailing'] = 1;
      $this->entity = $this->createTestEntity(0, 'PHPUnit retour colis');
      $this->person = $this->user('Personne', self::EMAIL_PERSON);
      $this->technician = $this->user('Technicien', self::EMAIL_TECH);
      $this->manager = $this->user('Parc', self::EMAIL_MANAGER);
      $this->actAs($this->technician);
   }

   protected function tearDown(): void {
      global $CFG_GLPI;
      [$CFG_GLPI['use_notifications'], $CFG_GLPI['notifications_mailing']] = $this->savedNotifications;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = $this->savedRight;
      if ($this->savedEntity === null) {
         unset($_SESSION['glpiactive_entity']);
      } else {
         $_SESSION['glpiactive_entity'] = $this->savedEntity;
      }
      if ($this->savedUser === null) {
         unset($_SESSION['glpiID']);
      } else {
         $_SESSION['glpiID'] = $this->savedUser;
      }
      parent::tearDown();
   }

   private function user(string $name, string $email): int {
      global $DB;
      $id = $this->createTestUser($name, 'Colis', ['entities_id' => $this->entity, '_useremails' => [-1 => $email]]);
      $profile = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_profiles', 'WHERE' => ['interface' => 'central'], 'LIMIT' => 1])->current();
      (new \Profile_User())->add(['users_id' => $id, 'profiles_id' => (int) $profile['id'], 'entities_id' => $this->entity]);

      return $id;
   }

   private function actAs(int $usersId, int $right = ALLSTANDARDRIGHT): void {
      $_SESSION['glpiID'] = $usersId;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = $right;
   }

   /** @param array<string, mixed> $extra */
   private function settings(array $extra = []): void {
      Config::upsertForEntity($this->entity, $extra + self::SETTINGS + ['return_manager_id' => $this->manager]);
   }

   /** @param array<string, mixed> $extra */
   private function sheet(array $extra = []): Assetsign {
      $computer = $this->createTestComputer($this->entity, 'PHPUnit PC colis');
      $sheet = new Assetsign();
      $sheet->getFromDB((int) $sheet->add($extra + [
         'entities_id'   => $this->entity,
         'itemtype'      => 'Computer',
         'items_id'      => $computer->getID(),
         'users_id'      => $this->person,
         'users_id_tech' => $this->technician,
         'type'          => Assetsign::TYPE_RETURN,
         'status'        => Assetsign::STATUS_SENT,
      ]));

      return $sheet;
   }

   private function reload(\CommonDBTM $item): void {
      $this->assertTrue($item->getFromDB($item->getID()));
   }

   private function assertRefused(callable $action): void {
      try {
         $action();
      } catch (\RuntimeException $e) {
         $this->assertNotSame('', $e->getMessage());
         return;
      }
      $this->fail('Action acceptée au lieu d\'être refusée.');
   }

   private function queued(string $email): int {
      return countElementsInTable(\QueuedNotification::getTable(), ['recipient' => $email, 'itemtype' => ReturnShipment::class]);
   }

   private function runCron(): void {
      $task = new \CronTask();
      $task->getFromDBbyName(Assetsign::class, 'assetsignReminders');
      Assetsign::cronAssetsignReminders($task);
   }

   public function testNothingIsOfferedByDefault(): void {
      $sheet = $this->sheet();

      $this->assertSame(0, (int) Config::getForEntity($this->entity)->fields['enable_return_tracking']);
      $this->assertNull(ReturnShipment::getDisplayData($sheet));
      $this->assertRefused(fn () => ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL));
      $this->assertSame([], ReturnShipment::forBeneficiary($this->person));
   }

   public function testSettingsAreCheckedAndInherited(): void {
      $this->settings(['return_reminder_delays' => '7,2,2', 'return_shipping_days' => 500, 'return_escalation_days' => -1]);
      $child = $this->createTestEntity($this->entity, 'PHPUnit retour colis enfant');
      $config = Config::getForEntity($child)->fields;
      $this->assertSame('2,7', $config['return_reminder_delays']);
      $this->assertSame(90, (int) $config['return_shipping_days']);
      $this->assertSame(0, (int) $config['return_escalation_days']);

      $outsider = $this->createTestUser('Dehors', 'Colis');
      $this->settings(['return_tracking_url' => 'http://suivi.example/{tracking}', 'return_manager_id' => $outsider]);
      $config = Config::getForEntity($this->entity)->fields;
      $this->assertSame(self::SETTINGS['return_tracking_url'], $config['return_tracking_url'], 'modèle refusé : réglage précédent');
      $this->assertSame($this->manager, (int) $config['return_manager_id'], 'responsable refusé : réglage précédent');

      $this->settings(['return_tracking_url' => '', 'return_manager_id' => 0]);
      $config = Config::getForEntity($this->entity)->fields;
      $this->assertSame('', $config['return_tracking_url']);
      $this->assertSame(0, (int) $config['return_manager_id']);
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
   }

   public function testParcelFromRequestToTechnicianSignature(): void {
      $this->settings();
      $sheet = $this->sheet();
      $monitor = (int) (new \Monitor())->add(['name' => 'PHPUnit écran colis', 'entities_id' => $this->entity, 'users_id' => $this->person]);
      AssetsignItem::attach($sheet, 'Monitor', $monitor);

      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $this->reload($sheet);
      $this->assertSame(date('Y-m-d', strtotime('+5 days')), $shipment->fields['date_expected']);
      $this->assertSame(1, (int) $sheet->fields['technician_signature_required']);
      $this->assertSame(1, $this->queued(self::EMAIL_PERSON));
      ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL, date('Y-m-d', strtotime('+9 days')));
      $this->assertSame(1, $this->queued(self::EMAIL_PERSON), 'même mode : pas de second message');

      // La personne indique l'envoi, puis le corrige.
      $this->actAs($this->person, 0);
      $mine = ReturnShipment::forBeneficiary($this->person);
      $this->assertSame([$shipment->getID()], array_column($mine, 'id'));
      $this->assertSame('PHPUnit PC colis', $mine[0]['items'][0]['name']);
      $this->reload($shipment);
      $this->assertRefused(fn () => $shipment->ship('Transport Fictif', '  '));
      $this->assertRefused(fn () => $shipment->ship('Transport Fictif', 'F1', date('Y-m-d', strtotime('+1 day'))));
      $this->assertRefused(fn () => $shipment->receive());
      $shipment->ship('Transport Fictif', 'FICTIF 1');
      $shipment->ship('Transport Fictif', 'FICTIF 2');
      $this->reload($shipment);
      $this->assertSame(ReturnShipment::STATUS_SHIPPED, (int) $shipment->fields['status']);
      $this->assertSame('https://suivi.example/?n=FICTIF%202', $shipment->getTrackingUrl());

      // Elle signe avant l'arrivée : le technicien ne signe qu'après le contrôle.
      global $DB;
      $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_AWAITING_TECHNICIAN], ['id' => $sheet->getID()]);
      $receiver = $this->user('Réception', 'reception.colis@example.test');
      $this->actAs($receiver);
      $this->reload($sheet);
      $this->assertFalse(ReturnShipment::allowsLateCheck($sheet));
      $this->assertTrue(ReturnShipment::blocksTechnicianSignature($sheet));
      $this->assertRefused(fn () => $shipment->completeCheck());
      $shipment->receive();
      $this->assertRefused(fn () => $shipment->receive());
      $this->assertRefused(fn () => $shipment->ship('Transport Fictif', 'FICTIF 3'));
      $this->reload($sheet);
      $this->assertSame($receiver, (int) $sheet->fields['users_id_tech'], 'signe la fiche : qui réceptionne');
      $this->assertRefused(fn () => TechnicianSignature::sign($sheet, '', ['ip' => '192.0.2.1', 'user_agent' => 'PHPUnit']));

      $this->assertTrue(ReturnShipment::allowsLateCheck($sheet));
      $this->assertSame(1, ReturnShipment::getDisplayData($sheet)['unchecked']);
      $this->assertRefused(fn () => $shipment->completeCheck());
      $lines = AssetsignItem::getForAssetsign($sheet->getID());
      $lineId = (int) reset($lines)['id'];
      $summary = $sheet->saveReturnCheck([$lineId => AssetsignItem::RETURN_RETURNED]);
      $this->assertSame(1, $summary['returned']);
      $shipment->completeCheck();
      $this->reload($shipment);
      $this->assertSame(ReturnShipment::STATUS_CHECKED, (int) $shipment->fields['status']);
      $this->assertFalse(ReturnShipment::blocksTechnicianSignature($sheet));
      $this->assertRefused(fn () => $sheet->saveReturnCheck([$lineId => AssetsignItem::RETURN_MISSING]));
   }

   public function testAnItemGivenToSomeoneElseMeanwhileIsLeftAlone(): void {
      $this->settings();
      $sheet = $this->sheet();
      $monitor = new \Monitor();
      $monitorId = (int) $monitor->add(['name' => 'PHPUnit écran réattribué', 'entities_id' => $this->entity, 'users_id' => $this->person]);
      AssetsignItem::attach($sheet, 'Monitor', $monitorId);
      ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL)->receive();
      global $DB;
      $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_SIGNED], ['id' => $sheet->getID()]);
      $DB->update('glpi_monitors', ['users_id' => $this->manager], ['id' => $monitorId]);
      $this->reload($sheet);

      $lines = AssetsignItem::getForAssetsign($sheet->getID());
      $summary = $sheet->saveReturnCheck([(int) reset($lines)['id'] => AssetsignItem::RETURN_RETURNED]);

      $this->assertSame(0, $summary['returned']);
      $monitor->getFromDB($monitorId);
      $this->assertSame($this->manager, (int) $monitor->fields['users_id']);
   }

   public function testOnlyTheRightPeopleChangeAReturn(): void {
      $this->settings();
      $sheet = $this->sheet();
      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);

      $this->actAs($this->manager, READ);
      $this->assertRefused(fn () => $shipment->ship('', 'FICTIF 4'));
      $this->assertRefused(fn () => $shipment->receive());
      $this->assertRefused(fn () => $shipment->stop());
      $this->assertRefused(fn () => ReturnShipment::request($sheet, ReturnShipment::MODE_HAND));
      $this->assertSame([], ReturnShipment::forBeneficiary($this->manager));

      // Autre entité : hors de portée, même avec le droit du plugin.
      $this->actAs($this->manager);
      $entities = $_SESSION['glpiactiveentities'];
      $_SESSION['glpiactiveentities'] = [0];
      try {
         $this->assertRefused(fn () => $shipment->receive());
      } finally {
         $_SESSION['glpiactiveentities'] = $entities;
      }

      // Fiche annulée : plus rien à renvoyer.
      global $DB;
      $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_CANCELLED], ['id' => $sheet->getID()]);
      $this->assertRefused(fn () => $shipment->receive());
      $this->assertSame([], ReturnShipment::forBeneficiary($this->person));
   }

   public function testModeCanChangeUntilTheParcelLeavesThenStop(): void {
      $this->settings();
      $sheet = $this->sheet(['users_id_tech' => 0]);
      $this->assertRefused(fn () => ReturnShipment::request($sheet, 99));
      $this->assertRefused(fn () => ReturnShipment::request($sheet, ReturnShipment::MODE_HAND, '2030-02-31'));
      ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $this->reload($sheet);
      $this->assertSame($this->technician, (int) $sheet->fields['users_id_tech']);

      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_DROPOFF);
      $this->reload($sheet);
      $this->assertSame(0, (int) $sheet->fields['technician_signature_required'], 'réglage de l\'entité rétabli');
      $this->assertFalse(ReturnShipment::blocksTechnicianSignature($sheet));
      $this->assertRefused(fn () => $shipment->ship('', 'FICTIF 5'));
      $shipment->stop();
      $this->assertNull(ReturnShipment::findFor($sheet));

      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $shipment->ship('', 'FICTIF 6');
      $this->assertRefused(fn () => $shipment->stop());
      $this->assertRefused(fn () => ReturnShipment::request($sheet, ReturnShipment::MODE_HAND));

      foreach ([['type' => Assetsign::TYPE_HANDOVER], ['status' => Assetsign::STATUS_DRAFT], ['transfer_peer_id' => 1]] as $extra) {
         $other = $this->sheet($extra);
         $this->assertRefused(fn () => ReturnShipment::request($other, ReturnShipment::MODE_HAND));
      }
   }

   public function testDepartureIsFollowedAsAWhole(): void {
      global $DB;
      $this->settings();
      $computer = $this->createTestComputer($this->entity, 'PHPUnit PC départ colis');
      $DB->update('glpi_computers', ['users_id' => $this->person], ['id' => $computer->getID()]);
      $sheet = $this->sheet(['items_id' => $computer->getID()]);
      $own = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);

      $departure = Departure::prepareFor($this->person, DepartureLogic::TRIGGER_MANUAL);
      $this->assertNotNull($departure);
      $this->reload($sheet);
      $followed = ReturnShipment::findFor($departure);
      $this->assertSame($own->getID(), $followed?->getID(), 'la demande de la fiche passe au dossier');
      $this->assertSame($own->getID(), ReturnShipment::findFor($sheet)?->getID());
      $data = ReturnShipment::getDisplayData($sheet);
      $this->assertFalse($data['can_manage']);
      $this->assertStringContainsString('departure.form.php', $data['departure_url']);
      $this->assertTrue(ReturnShipment::getDisplayData($departure)['can_manage']);

      ReturnShipment::request($departure, ReturnShipment::MODE_PARCEL);
      $this->assertSame(['PHPUnit PC départ colis'], array_column($followed->getItemLines(), 'name'));
      $rows = ReturnShipment::forList(ReturnShipment::pending(0, 1000)['rows']);
      $row = array_values(array_filter($rows, static fn (array $r): bool => $r['id'] === $own->getID()))[0];
      $this->assertTrue($row['is_departure']);
      $this->assertStringContainsString('Colis', $row['person']);

      // Une autre demande rejoint le dossier : le dossier garde la sienne.
      $other = $this->sheet();
      $second = ReturnShipment::request($other, ReturnShipment::MODE_HAND);
      ReturnShipment::joinDeparture($other->getID(), $departure->getID());
      $this->assertFalse((new ReturnShipment())->getFromDB($second->getID()));
   }

   public function testRemindersAndEscalationAreSentOncePerStep(): void {
      global $DB;
      $this->settings();
      $shipment = ReturnShipment::request($this->sheet(), ReturnShipment::MODE_PARCEL);
      $late = function (int $days, array $extra = []) use ($DB, $shipment): void {
         $DB->update(ReturnShipment::getTable(), ['date_expected' => date('Y-m-d', strtotime("-$days days"))] + $extra, ['id' => $shipment->getID()]);
      };

      foreach ([[0, 1, 0], [2, 2, 0], [2, 2, 0], [6, 2, 0], [8, 3, 0], [8, 3, 0], [11, 3, 1], [30, 3, 1]] as [$days, $person, $manager]) {
         $late($days);
         $this->runCron();
         $this->assertSame($person, $this->queued(self::EMAIL_PERSON), "$days jours : personne");
         $this->assertSame($manager, $this->queued(self::EMAIL_MANAGER), "$days jours : responsable");
         $this->assertSame($manager, $this->queued(self::EMAIL_TECH), "$days jours : technicien");
      }

      // Tâche arrêtée longtemps : une seule relance de rattrapage.
      $late(8, ['reminder_count' => 0]);
      $this->runCron();
      $this->assertSame(4, $this->queued(self::EMAIL_PERSON));

      // Colis parti : plus de relance, nouvelle alerte s'il n'arrive jamais.
      $this->reload($shipment);
      $shipment->ship('', 'FICTIF 7', date('Y-m-d', strtotime('-1 day')));
      $this->runCron();
      $this->assertSame(1, $this->queued(self::EMAIL_MANAGER));
      $DB->update(ReturnShipment::getTable(), ['date_shipped' => date('Y-m-d', strtotime('-12 days'))], ['id' => $shipment->getID()]);
      $this->runCron();
      $this->runCron();
      $this->assertSame(4, $this->queued(self::EMAIL_PERSON));
      $this->assertSame(2, $this->queued(self::EMAIL_MANAGER));
      $this->reload($shipment);
      $shipment->receive();
      $DB->update(ReturnShipment::getTable(), ['date_escalated' => null], ['id' => $shipment->getID()]);
      $this->runCron();
      $this->assertSame(2, $this->queued(self::EMAIL_MANAGER), 'reçu : plus rien');
   }

   public function testNoMessageForOtherModesOrWhenSettingsAreEmpty(): void {
      global $DB;
      $this->settings(['return_reminder_delays' => '', 'return_escalation_days' => 0]);
      $parcel = ReturnShipment::request($this->sheet(), ReturnShipment::MODE_PARCEL);
      $hand = ReturnShipment::request($this->sheet(), ReturnShipment::MODE_HAND);
      $DB->update(ReturnShipment::getTable(), ['date_expected' => '2020-01-01'], ['id' => [$parcel->getID(), $hand->getID()]]);
      $this->runCron();
      $this->assertSame(1, $this->queued(self::EMAIL_PERSON), 'seulement la demande par colis');

      $this->settings();
      $this->runCron();
      $this->assertSame(2, $this->queued(self::EMAIL_PERSON), 'main propre jamais relancée');
      $DB->update(ReturnShipment::getTable(), ['reminder_count' => 0], ['id' => $parcel->getID()]);
      $this->settings(['enable_return_tracking' => 0]);
      $this->runCron();
      $this->assertSame(2, $this->queued(self::EMAIL_PERSON), 'fonction désactivée');
   }

   public function testListIsOldestFirstPagedAndLimitedToTheEntities(): void {
      global $DB;
      $this->settings();
      $ids = [];
      foreach ([3, 9, 6] as $age) {
         $shipment = ReturnShipment::request($this->sheet(), ReturnShipment::MODE_HAND);
         $DB->update(ReturnShipment::getTable(), ['date_requested' => date('Y-m-d H:i:s', strtotime("-$age days"))], ['id' => $shipment->getID()]);
         $ids[$age] = $shipment->getID();
      }
      $entities = [$_SESSION['glpiactiveentities'], $_SESSION['glpiactiveentities_string']];
      $_SESSION['glpiactiveentities'] = [$this->entity];
      $_SESSION['glpiactiveentities_string'] = (string) $this->entity;
      try {
         $pending = ReturnShipment::pending(0, 2);
         $this->assertSame(3, $pending['count']);
         $this->assertSame([$ids[9], $ids[6]], array_map('intval', array_column($pending['rows'], 'id')));
         $list = ReturnShipment::forList($pending['rows']);
         $this->assertSame([9, 6], array_column($list, 'age'));
         $html = TemplateRenderer::getInstance()->render('@assetsign/returnshipment_list.html.twig', [
            'returns' => $list, 'count' => 3, 'start' => 0, 'limit' => 2, 'self_url' => '/liste',
         ]);
         $this->assertStringContainsString('data-return-id="' . $ids[9] . '"', $html);
         $this->assertArrayHasKey(ReturnShipment::class, Menu::getMenuContent()['options']);

         $_SESSION['glpiactiveentities'] = [0];
         $_SESSION['glpiactiveentities_string'] = '0';
         $visible = array_column(ReturnShipment::pending(0, 1000)['rows'], 'id');
         $this->assertNotContains($ids[9], array_map('intval', $visible));
         $this->assertSame([], ReturnShipment::forList($pending['rows']), 'fiche illisible : pas de détail');
      } finally {
         [$_SESSION['glpiactiveentities'], $_SESSION['glpiactiveentities_string']] = $entities;
      }
   }

   public function testScreensShowTheStepsAndEscapeInput(): void {
      $this->settings();
      $sheet = $this->sheet();
      $render = static fn (): string => TemplateRenderer::getInstance()->render('@assetsign/_return_shipment.html.twig', ReturnShipment::getDisplayData($sheet));

      $html = $render();
      $this->assertStringContainsString('name="request"', $html);
      $this->assertStringNotContainsString('name="receive"', $html);
      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $shipment->ship('<b>Fictif</b>', '"><script>1</script>');
      $html = $render();
      $this->assertStringContainsString('name="receive"', $html);
      $this->assertStringContainsString('rel="noopener noreferrer"', $html);
      $this->assertStringNotContainsString('<script>1', $html);
      $this->assertStringNotContainsString('<b>Fictif', $html);
      $mine = TemplateRenderer::getInstance()->render('@assetsign/_my_returns.html.twig', [
         'returns' => ReturnShipment::forBeneficiary($this->person), 'action' => ReturnShipment::actionUrl(),
      ]);
      $this->assertStringContainsString('name="ship"', $mine);
      $this->assertStringNotContainsString('name="receive"', $mine);
      $this->assertStringNotContainsString('<script>1', $mine);
      $shipment->receive();
      $this->assertStringContainsString('name="complete"', $render());

      $_SESSION['glpiactive_entity'] = $this->entity;
      $settings = TemplateRenderer::getInstance()->render('@assetsign/_return_tracking_settings.html.twig', [
         'config' => Config::getForEntity($this->entity)->fields, 'entity_id' => $this->entity,
      ]);
      foreach (array_keys(self::SETTINGS) as $name) {
         if ($name !== 'confirm_before_sending') {
            $this->assertStringContainsString('name="' . $name . '"', $settings);
         }
      }
      $this->assertStringContainsString('return_manager_id', $settings);
      $this->assertNoStrayNumericTextNode($settings, 'réglages du retour');
   }

   public function testNotificationTextsAndTags(): void {
      $this->settings();
      $sheet = $this->sheet();
      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $target = new NotificationTargetReturnShipment($this->entity, 'parcel_requested', $shipment);
      $this->assertSame(['parcel_requested', 'parcel_reminder', 'parcel_escalation'], array_keys($target->getEvents()));
      $target->addDataForTemplate('parcel_requested', []);
      $this->assertSame(self::SETTINGS['return_address'], $target->data['##return.address##']);
      $this->assertStringContainsString('assetsign.form.php?id=' . $sheet->getID(), $target->data['##return.url##']);
      $this->assertSame('PHPUnit PC colis', $target->data['items'][0]['##item.name##']);

      foreach (array_keys($target->getEvents()) as $event) {
         $texts = NotificationTexts::load('return_shipment', $event);
         $this->assertSame(NotificationTexts::LANGUAGES, array_keys($texts));
         $this->assertCount(count($texts), array_unique(array_column($texts, 'html')), $event);
         foreach ($texts as $text) {
            preg_match_all('/##(?:lang\.|IF|ENDIF)?(return\.\w+)##/', $text['subject'] . $text['html'], $tags);
            foreach ($tags[1] as $tag) {
               $this->assertArrayHasKey("##$tag##", $target->data, $event);
            }
         }
      }
   }

   public function testAnonymizationClearsTheParcel(): void {
      $this->settings();
      $sheet = $this->sheet();
      $shipment = ReturnShipment::request($sheet, ReturnShipment::MODE_PARCEL);
      $shipment->ship('Transport Fictif', 'FICTIF 8');
      ReturnShipment::anonymizeForSheet($sheet->getID());
      $this->reload($shipment);
      $this->assertSame(['', ''], [$shipment->fields['carrier'], $shipment->fields['tracking_number']]);
   }
}
