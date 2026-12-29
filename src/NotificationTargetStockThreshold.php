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

namespace GlpiPlugin\Assetsign;

use Entity;
use Group_User;
use GlpiPlugin\Assetsign\Notification\NotificationTexts;
use GlpiPlugin\Assetsign\Notification\PluginNotifications;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;
use User;
use UserEmail;

/**
 * Issue #554 : notification « Stock bas » (StockThreshold::sendAlerts()), un message par entité qui
 * liste les types de matériel concernés. Destinataires réglés dans la page du plugin (personnes et
 * groupes, onglet Compléments) ; ceux de GLPI (administrateur, groupe, profil) restent disponibles
 * dans Configuration > Notifications.
 *
 * @extends NotificationTarget<StockThreshold>
 */
class NotificationTargetStockThreshold extends NotificationTarget
{
   public const EVENT_LOW = 'stock_low';

   public const TARGET_RECIPIENTS = 900301;

   private const LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   public function getEvents() {
      return [self::EVENT_LOW => __('Stock bas de matériel', 'assetsign')];
   }

   public function addAdditionalTargets($event = '') {
      $this->addTarget(self::TARGET_RECIPIENTS, __('Destinataires de l\'alerte de stock bas (réglages d\'AssetSign)', 'assetsign'));
   }

   public function addSpecificTargets($data, $options) {
      if ((int) ($data['items_id'] ?? 0) !== self::TARGET_RECIPIENTS) {
         return;
      }
      $entity = (int) $this->obj->fields['entities_id'];
      foreach (self::recipients($entity) as $usersId) {
         $user = new User();
         $email = UserEmail::getDefaultForUser($usersId);
         // Un compte désactivé, ou qui n'a plus accès à l'entité, ne reçoit plus ses quantités.
         if (empty($email) || !$user->getFromDB($usersId) || !User::isValidUserForEntity($usersId, $entity)) {
            continue;
         }
         $this->addToRecipientsList([
            'language' => $user->fields['language'] ?: ($GLOBALS['CFG_GLPI']['language'] ?? 'en_GB'),
            'name'     => formatUserName(0, $user->fields['name'], $user->fields['realname'], $user->fields['firstname']),
            'email'    => $email,
         ]);
      }
   }

   /** @return list<int> personnes choisies et membres des groupes choisis */
   private static function recipients(int $entities_id): array {
      $config = Config::getForEntity($entities_id)->fields;
      $users = StockThreshold::decodeIds($config['stock_alert_users'] ?? '');
      foreach (StockThreshold::decodeIds($config['stock_alert_groups'] ?? '') as $groupsId) {
         foreach (Group_User::getGroupUsers($groupsId) as $member) {
            $users[] = (int) $member['id'];
         }
      }

      return array_values(array_unique($users));
   }

   public function addDataForTemplate($event, $options = []) {
      global $CFG_GLPI;

      $rows = (array) ($options['stock_rows'] ?? []);
      $this->data['##stock.action##'] = $this->getAllEvents()[$event] ?? '';
      $this->data['##stock.entity##'] = (string) \Dropdown::getDropdownName(Entity::getTable(), (int) $this->obj->fields['entities_id']);
      $this->data['##stock.count##']  = (string) count($rows);
      $this->data['##stock.url##']    = $CFG_GLPI['url_base'] . StockOverview::PAGE;
      $lines = [];
      foreach ($rows as $row) {
         $lines[] = [
            // Libellé recalculé ici : dans la langue du destinataire.
            '##low.type##'      => StockThreshold::label((string) $row['itemtype'], (int) $row['types_id']),
            '##low.quantity##'  => (string) $row['stock'],
            '##low.threshold##' => (string) $row['threshold'],
         ];
      }
      // Bloc ##FOREACHlows## : liste de lignes, forme attendue par le moteur de modèles de GLPI.
      $this->data['lows'] = $lines; // @phpstan-ignore assign.propertyType

      $this->getTags();
      foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
         if (!isset($this->data[$tag])) {
            $this->data[$tag] = $values['label'];
         }
      }
   }

   public function getTags() {
      $tags = [
         'stock.action'  => _n('Event', 'Events', 1),
         'stock.entity'  => Entity::getTypeName(1),
         'stock.count'   => __('Nombre de types en stock bas', 'assetsign'),
         'stock.url'     => __('Lien vers les quantités du parc', 'assetsign'),
         'low.type'      => __('Type de matériel', 'assetsign'),
         'low.quantity'  => __('Quantité en stock', 'assetsign'),
         'low.threshold' => __('Seuil d\'alerte', 'assetsign'),
      ];
      foreach ($tags as $tag => $label) {
         $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
      }
      $this->addTagToList(['tag' => 'lows', 'label' => __('Types de matériel en stock bas', 'assetsign'), 'value' => false, 'foreach' => true]);

      asort($this->tag_descriptions);
   }

   public static function install(): void {
      PluginNotifications::install(StockThreshold::class, [
         self::EVENT_LOW => [
            'name'    => 'Stock bas de matériel',
            'targets' => [self::TARGET_RECIPIENTS],
            'texts'   => NotificationTexts::load('stock', self::EVENT_LOW),
         ],
      ], self::LANGUAGES);
   }

   public static function uninstall(): void {
      global $DB;

      $ids = static fn (string $table): array => array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['itemtype' => StockThreshold::class],
      ]), false), 'id'));
      $notifIds = $ids(Notification::getTable());
      $templateIds = $ids(NotificationTemplate::getTable());
      if ($notifIds !== []) {
         $DB->delete(NotificationTarget::getTable(), ['notifications_id' => $notifIds]);
         $DB->delete(Notification_NotificationTemplate::getTable(), ['notifications_id' => $notifIds]);
         $DB->delete(Notification::getTable(), ['id' => $notifIds]);
      }
      if ($templateIds !== []) {
         $DB->delete(NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $templateIds]);
         $DB->delete(NotificationTemplate::getTable(), ['id' => $templateIds]);
      }
   }
}
