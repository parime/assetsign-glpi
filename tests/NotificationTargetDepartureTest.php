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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\NotificationTargetDeparture;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Notifications des dossiers de départ (issue #157) : la personne qui part et le technicien
 * reçoivent chacun ce qui les concerne, avec la liste du matériel à restituer.
 */
final class NotificationTargetDepartureTest extends AssetsignTestCase
{
   private const EVENTS = ['departure_created', 'departure_reminder', 'departure_signed'];

   private function addEmail(int $usersId, string $email): void {
       global $DB;
       $DB->insert('glpi_useremails', ['users_id' => $usersId, 'email' => $email, 'is_default' => 1, 'is_dynamic' => 0]);
   }

   /** Dossier écrit directement, avec une fiche de restitution par ordinateur donné. */
   private function departure(int $usersId, int $techId, array $computerNames): Departure {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit Notif Depart ' . random_int(1000, 9999));
       $departure = new Departure();
       $id = (int) $departure->add([
           'entities_id'    => $entityId,
           'users_id'       => $usersId,
           'users_id_tech'  => $techId,
           'trigger_type'   => DepartureLogic::TRIGGER_END_DATE,
           'status'         => DepartureLogic::STATUS_OPEN,
           'date_departure' => '2030-06-30',
       ]);
       foreach ($computerNames as $name => $serial) {
           $computer = $this->createTestComputer($entityId, $name);
           $DB->update('glpi_computers', ['serial' => $serial], ['id' => $computer->getID()]);
           $DB->insert(Assetsign::getTable(), [
               'entities_id'                    => $entityId,
               'itemtype'                       => 'Computer',
               'items_id'                       => $computer->getID(),
               'users_id'                       => $usersId,
               'type'                           => Assetsign::TYPE_RETURN,
               'status'                         => Assetsign::STATUS_SENT,
               'plugin_assetsign_departures_id' => $id,
           ]);
       }
       $departure->getFromDB($id);
       return $departure;
   }

   /** @return list<string> */
   private function recipients(NotificationTargetDeparture $target, int $targetId): array {
       $target->setEvent(\NotificationEventMailing::class);
       $target->addSpecificTargets(['items_id' => $targetId], []);
       return array_keys($target->getTargets());
   }

   public function testEventsAndTargetsAreDeclared(): void {
       $target = new NotificationTargetDeparture(0, 'departure_created', $this->departure(2, 2, []));

       $this->assertSame(self::EVENTS, array_keys($target->getEvents()));
       $users = $target->notification_targets_labels[Notification::USER_TYPE] ?? [];
       $this->assertArrayHasKey(NotificationTargetDeparture::TARGET_LEAVING_USER, $users);
       $this->assertArrayHasKey(NotificationTargetDeparture::TARGET_TECHNICIAN, $users);
   }

   public function testLeavingUserAndTechnicianReceiveAtTheirOwnAddress(): void {
       $leaving = $this->createTestUser('Lea', 'Partante', ['language' => 'es_ES']);
       $tech = $this->createTestUser('Tom', 'Technicien');
       $this->addEmail($leaving, 'lea.partante@example.com');
       $this->addEmail($tech, 'tom.technicien@example.com');
       $departure = $this->departure($leaving, $tech, []);

       $toLeaving = new NotificationTargetDeparture(0, 'departure_created', $departure);
       $this->assertSame(['lea.partante@example.com'], $this->recipients($toLeaving, NotificationTargetDeparture::TARGET_LEAVING_USER));
       $this->assertSame('es_ES', $toLeaving->getTargets()['lea.partante@example.com']['language']);

       $toTech = new NotificationTargetDeparture(0, 'departure_signed', $departure);
       $this->assertSame(['tom.technicien@example.com'], $this->recipients($toTech, NotificationTargetDeparture::TARGET_TECHNICIAN));
   }

   public function testNobodyIsAddedWithoutAddressWithoutTechnicianOrForAForeignTarget(): void {
       $leaving = $this->createTestUser('Marc', 'Sansadresse');
       $departure = $this->departure($leaving, 0, []);

       $this->assertSame([], $this->recipients(new NotificationTargetDeparture(0, 'departure_reminder', $departure), NotificationTargetDeparture::TARGET_LEAVING_USER));
       $this->assertSame([], $this->recipients(new NotificationTargetDeparture(0, 'departure_signed', $departure), NotificationTargetDeparture::TARGET_TECHNICIAN));
       $this->assertSame([], $this->recipients(new NotificationTargetDeparture(0, 'departure_signed', $departure), 424242));
   }

   public function testTemplateDataListsEveryItemToReturn(): void {
       $leaving = $this->createTestUser('Ines', 'Depart');
       $tech = $this->createTestUser('Yvon', 'Kerbrat');
       $departure = $this->departure($leaving, $tech, ['PHPUnit PC depart A' => 'SER-A', 'PHPUnit PC depart B' => '']);

       $target = new NotificationTargetDeparture(0, 'departure_created', $departure);
       $target->addDataForTemplate('departure_created');

       $this->assertSame(\GlpiPlugin\Assetsign\Notification\PluginNotifications::shortLabel($target->getEvents()['departure_created']), $target->data['##departure.action##']);
       $this->assertStringContainsString('Depart', $target->data['##departure.user##']);
       $this->assertStringContainsString('Kerbrat', $target->data['##departure.tech##']);
       $this->assertSame(\Html::convDate('2030-06-30'), $target->data['##departure.date##']);
       $this->assertSame('2', $target->data['##departure.count##']);
       $this->assertSame(Departure::getTriggerLabels()[DepartureLogic::TRIGGER_END_DATE], $target->data['##departure.trigger##']);
       $this->assertStringEndsWith('/plugins/assetsign/front/departure.form.php?id=' . $departure->getID(), $target->data['##departure.sign_url##']);
       $this->assertSame(['PHPUnit PC depart A', 'PHPUnit PC depart B'], array_column($target->data['items'], '##item.name##'));
       $this->assertSame(['SER-A', ''], array_column($target->data['items'], '##item.serial##'));
       $this->assertArrayHasKey('##lang.departure.sign_url##', $target->data);
   }

   public function testUninstallThenInstallRecreatesTheThreeNotificationsWithTheirTargets(): void {
       global $DB;

       NotificationTargetDeparture::uninstall();
       $this->assertSame(0, countElementsInTable(Notification::getTable(), ['itemtype' => Departure::class]));
       $this->assertSame(0, countElementsInTable(NotificationTemplate::getTable(), ['itemtype' => Departure::class]));

       NotificationTargetDeparture::install();
       NotificationTargetDeparture::install();

       $expected = [
           'departure_created'  => [NotificationTargetDeparture::TARGET_LEAVING_USER, NotificationTargetDeparture::TARGET_TECHNICIAN],
           'departure_reminder' => [NotificationTargetDeparture::TARGET_LEAVING_USER],
           'departure_signed'   => [NotificationTargetDeparture::TARGET_TECHNICIAN],
       ];
       $this->assertSame(3, countElementsInTable(Notification::getTable(), ['itemtype' => Departure::class]));
       foreach ($expected as $event => $targets) {
           $notification = new Notification();
           $this->assertTrue($notification->getFromDBByCrit(['itemtype' => Departure::class, 'event' => $event]), $event);
           $this->assertSame(1, (int) $notification->fields['is_active']);
           $found = array_map('intval', array_column(iterator_to_array($DB->request([
               'FROM' => NotificationTarget::getTable(), 'WHERE' => ['notifications_id' => $notification->getID()],
           ]), false), 'items_id'));
           $this->assertEqualsCanonicalizing($targets, $found, $event);
           $link = $DB->request(['FROM' => Notification_NotificationTemplate::getTable(), 'WHERE' => ['notifications_id' => $notification->getID()]])->current();
           $this->assertSame(9, countElementsInTable(NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $link['notificationtemplates_id']]), $event . ' : anglais par défaut, fr_FR, fr_BE, fr_CA et cinq langues (#473)');
       }
   }
}
