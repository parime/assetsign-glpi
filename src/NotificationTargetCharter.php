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
use GlpiPlugin\Assetsign\Notification\NotificationTexts;
use GlpiPlugin\Assetsign\Notification\PluginNotifications;
use NotificationTarget;
use Profile_User;
use User;
use UserEmail;

/**
 * Issue #590 : rappels de révision d'une charte à son responsable (CharterReview::sendReminders()).
 * Les destinataires de GLPI (administrateur, groupe, profil) restent disponibles dans
 * Configuration > Notifications.
 *
 * @extends NotificationTarget<Charter>
 */
class NotificationTargetCharter extends NotificationTarget
{
   public const EVENT_SOON = 'charter_review_soon';
   public const EVENT_LATE = 'charter_review_late';

   public const TARGET_MANAGER = 900401;

   private const LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   public function getEvents() {
      return PluginNotifications::labels([
         self::EVENT_SOON => __('Charte à réviser bientôt', 'assetsign'),
         self::EVENT_LATE => __('Révision de la charte en retard', 'assetsign'),
      ]);
   }

   public function addAdditionalTargets($event = '') {
      $this->addTarget(self::TARGET_MANAGER, __('Responsable de la charte', 'assetsign'));
   }

   public function addSpecificTargets($data, $options) {
      $user = new User();
      if ((int) ($data['items_id'] ?? 0) !== self::TARGET_MANAGER
         || CharterReview::managerState($this->obj->fields) !== CharterReview::MANAGER_OK
         || !$user->getFromDB((int) $this->obj->fields['users_id_manager'])
      ) {
         return;
      }
      $this->addToRecipientsList([
         'language' => $user->fields['language'] ?: ($GLOBALS['CFG_GLPI']['language'] ?? 'en_GB'),
         'name'     => formatUserName(0, $user->fields['name'], $user->fields['realname'], $user->fields['firstname']),
         'email'    => UserEmail::getDefaultForUser($user->getID()),
         'users_id' => $user->getID(),
      ]);
   }

   public function addDataForTemplate($event, $options = []) {
      $fields = $this->obj->fields;
      $this->data['##charter.action##']     = PluginNotifications::shortLabel($this->getAllEvents()[$event] ?? '');
      $this->data['##charter.name##']       = (string) $fields['name'];
      $this->data['##charter.entity##']     = (string) \Dropdown::getDropdownName(Entity::getTable(), (int) $fields['entities_id']);
      $this->data['##charter.revision##']   = (string) $fields['revision'];
      $this->data['##charter.reviewdate##'] = (string) \Html::convDate($fields['next_review_date']);
      $this->data['##charter.manager##']    = (string) getUserName((int) $fields['users_id_manager']);
      $this->data['##charter.url##']        = $this->url();

      $this->getTags();
      foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
         $this->data[$tag] ??= $values['label'];
      }
   }

   /** Fiche de la charte si le responsable a le droit de l'ouvrir, sinon sa page de lecture. */
   private function url(): string {
      global $CFG_GLPI;

      $entities = Profile_User::getUserEntitiesForRight((int) $this->obj->fields['users_id_manager'], Profile::RIGHT_CHARTER, READ);
      $page = in_array((int) $this->obj->fields['entities_id'], array_map('intval', $entities), true)
         ? 'charter.form.php?id='
         : 'mysignatures.php?charter=';

      return $CFG_GLPI['url_base'] . '/plugins/assetsign/front/' . $page . (int) $this->obj->fields['id'];
   }

   public function getTags() {
      foreach ([
         'charter.action'     => _n('Event', 'Events', 1),
         'charter.name'       => __('Nom de la charte', 'assetsign'),
         'charter.entity'     => Entity::getTypeName(1),
         'charter.revision'   => __('Révision', 'assetsign'),
         'charter.reviewdate' => __('Prochaine révision', 'assetsign'),
         'charter.manager'    => __('Responsable de la charte', 'assetsign'),
         'charter.url'        => __('Lien vers la charte', 'assetsign'),
      ] as $tag => $label) {
         $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
      }

      asort($this->tag_descriptions);
   }

   public static function install(): void {
      $definition = static fn (string $event, string $name): array => [
         'name'    => $name,
         'targets' => [self::TARGET_MANAGER],
         'texts'   => NotificationTexts::load('charter_review', $event),
      ];
      PluginNotifications::install(Charter::class, [
         self::EVENT_SOON => $definition(self::EVENT_SOON, 'Charte à réviser bientôt'),
         self::EVENT_LATE => $definition(self::EVENT_LATE, 'Révision de la charte en retard'),
      ], self::LANGUAGES);
   }

   public static function uninstall(): void {
      PluginNotifications::uninstall(Charter::class);
   }
}
