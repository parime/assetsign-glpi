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
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\Notification\DefaultNotificationContent;
use GlpiPlugin\Assetsign\Notification\PluginNotifications;
use GlpiPlugin\Assetsign\NotificationTargetAssetsign;
use GlpiPlugin\Assetsign\NotificationTargetDeparture;
use GlpiPlugin\Assetsign\ExternalSignature;
use GlpiPlugin\Assetsign\ReturnShipment;
use GlpiPlugin\Assetsign\StockThreshold;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #591 : dans Configuration > Notifications, tout ce qui vient du plugin commence par
 * « AssetSign - ». La mise à jour ne renomme que les noms livrés, sans toucher à l'activation ni
 * aux destinataires.
 */
final class NotificationNamesTest extends AssetsignTestCase
{
   private const ITEMTYPES = [Assetsign::class, Attestation::class, Charter::class, Departure::class, ExternalSignature::class, ReturnShipment::class, StockThreshold::class];

   private function notification(string $itemtype, string $event): Notification {
       $notification = new Notification();
       $this->assertTrue($notification->getFromDB(PluginNotifications::idOf($itemtype, $event)));
       return $notification;
   }

   private function template(Notification $notification): NotificationTemplate {
       $template = new NotificationTemplate();
       $this->assertTrue($template->getFromDB(PluginNotifications::templateIdOf($notification->getID())));
       return $template;
   }

   private function rename(\CommonDBTM $item, string $name): void {
       global $DB;
       $DB->update($item::getTable(), ['name' => $name], ['id' => $item->getID()]);
   }

   /** @return list<int> */
   private function targets(Notification $notification): array {
       return array_map('intval', array_column((new NotificationTarget())->find(['notifications_id' => $notification->getID()], ['id']), 'items_id'));
   }

   public function testTypesEventsAndShippedNamesStartWithThePluginName(): void {
      foreach (self::ITEMTYPES as $itemtype) {
          $this->assertSame(PluginNotifications::PREFIX . $itemtype::shortTypeName(1), $itemtype::getTypeName(1), $itemtype);
          $target = NotificationTarget::getInstanceByType($itemtype);
          $this->assertInstanceOf(NotificationTarget::class, $target);
         foreach ($target->getEvents() as $event => $label) {
             $this->assertStringStartsWith(PluginNotifications::PREFIX, $label, $event);
             $notification = $this->notification($itemtype, $event);
             $this->assertStringStartsWith(PluginNotifications::PREFIX, $notification->fields['name'], $event);
             $this->assertSame($notification->fields['name'], $this->template($notification)->fields['name'], $event);
         }
      }
   }

   public function testTypesAreOfferedInTheNotificationLists(): void {
       global $CFG_GLPI;
      foreach (self::ITEMTYPES as $itemtype) {
          $this->assertCount(1, array_keys($CFG_GLPI['notificationtemplates_types'], $itemtype, true), $itemtype);
      }
   }

   public function testPluginMenusKeepTheShortName(): void {
       $this->assertSame(Assetsign::shortTypeName(2), Assetsign::getMenuContent()['title'] ?? '');
       $this->assertSame(Departure::shortTypeName(2), Departure::getMenuContent()['title'] ?? '');
   }

   public function testShortLabelOnlyRemovesTheLeadingPrefix(): void {
       $this->assertSame('X', PluginNotifications::shortLabel(PluginNotifications::label('X')));
       $this->assertSame('X AssetSign - Y', PluginNotifications::shortLabel('X AssetSign - Y'));
   }

   /** @return array<string, array{string}> */
   public static function formerPrefixes(): array {
       return ['Attribution' => ['Attribution'], 'Assetsign' => ['Assetsign'], 'Remise' => ['Remise']];
   }

   #[DataProvider('formerPrefixes')]
   public function testUpgradeRenamesTheShippedNamesOnly(string $prefix): void {
       $notification = $this->notification(Assetsign::class, 'reminder');
       $template = $this->template($notification);
       $expected = $notification->fields['name'];
       $former = $prefix . ' : ' . lcfirst(DefaultNotificationContent::forEvent('reminder')['name']);
       $this->rename($notification, $former);
       $this->rename($template, $former);
       $notification->update(['id' => $notification->getID(), 'is_active' => 0]);
       $targets = $this->targets($notification);

       NotificationTargetAssetsign::install();

       $renamed = $this->notification(Assetsign::class, 'reminder');
       $this->assertSame($notification->getID(), $renamed->getID());
       $this->assertSame($expected, $renamed->fields['name']);
       $this->assertSame($expected, $this->template($renamed)->fields['name']);
       $this->assertSame(0, (int) $renamed->fields['is_active'], 'notification désactivée : le reste');
       $this->assertSame($targets, $this->targets($renamed));
   }

   public function testUpgradeKeepsNamesEditedByTheAdministrator(): void {
       $notification = $this->notification(Assetsign::class, 'reminder');
       $template = $this->template($notification);
       $former = 'Attribution : ' . lcfirst(DefaultNotificationContent::forEvent('reminder')['name']);
       // Même nom pour la base, qui ignore la casse, mais pas le nom livré.
       $this->rename($notification, strtoupper($former));
       $this->rename($template, $former . ' (PHPUnit)');

       NotificationTargetAssetsign::install();

       $this->assertSame(strtoupper($former), $this->notification(Assetsign::class, 'reminder')->fields['name']);
       $this->assertSame($former . ' (PHPUnit)', $this->template($notification)->fields['name']);
   }

   public function testUpgradeRenamesTheOtherNotificationsOfThePlugin(): void {
       $notification = $this->notification(Departure::class, 'departure_reminder');
       $template = $this->template($notification);
       $expected = $notification->fields['name'];
       $this->rename($notification, PluginNotifications::shortLabel($expected));
       $this->rename($template, PluginNotifications::shortLabel($expected));

       NotificationTargetDeparture::install();

       $this->assertSame($expected, $this->notification(Departure::class, 'departure_reminder')->fields['name']);
       $this->assertSame($expected, $this->template($notification)->fields['name']);
   }

   public function testUpgradeAcceptsANotificationAddedOnTheSameEvent(): void {
      foreach ([[Assetsign::class, 'reminder'], [Departure::class, 'departure_reminder']] as [$itemtype, $event]) {
          $shipped = $this->notification($itemtype, $event);
          $added = (new Notification())->add([
              'name' => 'PHPUnit', 'entities_id' => 0, 'itemtype' => $itemtype, 'event' => $event, 'is_active' => 0,
          ]);
          $this->assertGreaterThan(0, $added);
          // Deuxième modèle sur la notification livrée.
          (new Notification_NotificationTemplate())->add([
              'notifications_id'         => $shipped->getID(),
              'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
              'notificationtemplates_id' => (new NotificationTemplate())->add(['name' => 'PHPUnit', 'itemtype' => $itemtype]),
          ]);

          NotificationTargetAssetsign::install();
          NotificationTargetDeparture::install();

          $this->assertSame($shipped->getID(), PluginNotifications::idOf($itemtype, $event));
          $this->assertCount(2, (new Notification())->find(['itemtype' => $itemtype, 'event' => $event]), 'rien n\'est recréé');
      }
   }

   public function testUninstallRemovesEveryNotificationAndTemplateOfTheType(): void {
       (new NotificationTemplate())->add(['name' => 'PHPUnit', 'itemtype' => Assetsign::class]);

       NotificationTargetAssetsign::uninstall();

       $this->assertSame([], (new Notification())->find(['itemtype' => Assetsign::class]));
       $this->assertSame([], (new NotificationTemplate())->find(['itemtype' => Assetsign::class]));
       $this->assertNotSame([], (new Notification())->find(['itemtype' => Departure::class]));

       NotificationTargetAssetsign::install();
       $this->assertCount(count(DefaultNotificationContent::EVENTS), (new Notification())->find(['itemtype' => Assetsign::class]));
   }
}
