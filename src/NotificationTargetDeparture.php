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

use GlpiPlugin\Assetsign\Notification\NotificationTexts;
use GlpiPlugin\Assetsign\Notification\TemplateLanguages;
use Html;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Issue #157 : notifications du dossier de départ (Departure) : invitation unique à signer la
 * restitution de tout le matériel, relances, et avis de signature au gestionnaire du parc
 * (technicien qui a préparé le départ). Même modèle que NotificationTargetAssetsign : cibles
 * propres (personne qui part, technicien), modèles en 5 langues semés à l'installation et
 * modifiables ensuite dans Configuration > Notifications.
 *
 * @extends NotificationTarget<Departure>
 */
class NotificationTargetDeparture extends NotificationTarget
{
   public const TARGET_LEAVING_USER = 900101;
   public const TARGET_TECHNICIAN   = 900102;

   private const LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   public function getEvents() {
      return [
         'departure_created'  => __('Départ : restitution du matériel à signer', 'assetsign'),
         'departure_reminder' => __('Départ : relance de signature', 'assetsign'),
         'departure_signed'   => __('Départ : restitution signée', 'assetsign'),
      ];
   }

   public function addAdditionalTargets($event = '') {
      $this->addTarget(self::TARGET_LEAVING_USER, __('Personne qui part', 'assetsign'));
      $this->addTarget(self::TARGET_TECHNICIAN, __('Technicien ayant préparé le départ', 'assetsign'));
   }

   public function addSpecificTargets($data, $options) {
      $field = match ((int) ($data['items_id'] ?? 0)) {
         self::TARGET_LEAVING_USER => 'users_id',
         self::TARGET_TECHNICIAN   => 'users_id_tech',
         default                   => null,
      };
      if ($field === null) {
         return;
      }
      $usersId = (int) ($this->obj->fields[$field] ?? 0);
      $user = new \User();
      if ($usersId <= 0 || !$user->getFromDB($usersId)) {
         return;
      }
      $email = \UserEmail::getDefaultForUser($usersId);
      if (empty($email)) {
         return; // sans e-mail : page « Mes documents à signer » et bandeau d'accueil (#150)
      }
      $this->addToRecipientsList([
         'language' => $user->fields['language'] ?: ($GLOBALS['CFG_GLPI']['language'] ?? 'en_GB'),
         'name'     => formatUserName(0, $user->fields['name'], $user->fields['realname'], $user->fields['firstname']),
         'email'    => $email,
      ]);
   }

   public function addDataForTemplate($event, $options = []) {
      /** @var Departure $departure */
      $departure = $this->obj;
      $events = $this->getAllEvents();
      $lines = $departure->getItemLines();

      $this->data['##departure.action##']   = $events[$event] ?? '';
      $this->data['##departure.user##']     = getUserName((int) $departure->fields['users_id']);
      $this->data['##departure.tech##']     = getUserName((int) $departure->fields['users_id_tech']);
      $this->data['##departure.date##']     = Html::convDate($departure->fields['date_departure'] ?? null);
      $this->data['##departure.count##']    = (string) count($lines);
      $this->data['##departure.trigger##']  = Departure::getTriggerLabels()[(int) $departure->fields['trigger_type']] ?? '';
      $this->data['##departure.sign_url##'] = $departure->getSignUrl();
      $items = [];
      foreach ($lines as $line) {
         $items[] = [
            '##item.type##'   => $line['type_label'],
            '##item.name##'   => $line['name'],
            '##item.serial##' => $line['serial'],
         ];
      }
      // Bloc ##FOREACHitems## : liste de lignes, forme attendue par le moteur de modèles de GLPI.
      $this->data['items'] = $items; // @phpstan-ignore assign.propertyType

      $this->getTags();
      foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
         if (!isset($this->data[$tag])) {
            $this->data[$tag] = $values['label'];
         }
      }
   }

   public function getTags() {
      $tags = [
         'departure.action'   => _n('Event', 'Events', 1),
         'departure.user'     => __('Personne qui part', 'assetsign'),
         'departure.tech'     => __('Technicien', 'assetsign'),
         'departure.date'     => __('Date de départ', 'assetsign'),
         'departure.count'    => __('Nombre de matériels', 'assetsign'),
         'departure.trigger'  => __('Déclencheur', 'assetsign'),
         'departure.sign_url' => __('Lien de signature', 'assetsign'),
         'item.type'          => __('Type de matériel', 'assetsign'),
         'item.name'          => __('Matériel', 'assetsign'),
         'item.serial'        => __('N° de série', 'assetsign'),
      ];
      foreach ($tags as $tag => $label) {
         $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
      }
      $this->addTagToList(['tag' => 'items', 'label' => __('Matériel à restituer', 'assetsign'), 'value' => false, 'foreach' => true]);

      asort($this->tag_descriptions);
   }

   /**
    * @return array<string, array{name: string, targets: list<int>, texts: array<string, array{subject: string, html: string}>}>
    */
   private static function defaults(): array {
      return [
         'departure_created' => [
            'name'    => 'Départ : restitution du matériel à signer',
            'targets' => [self::TARGET_LEAVING_USER, self::TARGET_TECHNICIAN],
            'texts'   => NotificationTexts::load('departure', 'departure_created'),
         ],
         'departure_reminder' => [
            'name'    => 'Départ : relance de signature',
            'targets' => [self::TARGET_LEAVING_USER],
            'texts'   => NotificationTexts::load('departure', 'departure_reminder'),
         ],
         'departure_signed' => [
            'name'    => 'Départ : restitution signée',
            'targets' => [self::TARGET_TECHNICIAN],
            'texts'   => NotificationTexts::load('departure', 'departure_signed'),
         ],
      ];
   }

   public static function install(): void {
      foreach (self::defaults() as $event => $def) {
         $existing = new Notification();
         if ($existing->getFromDBByCrit(['itemtype' => Departure::class, 'event' => $event])) {
            // Issue #473 : langues ajoutées depuis l'installation (ru_RU...), puis traduction par
            // défaut en anglais si elle est encore le texte livré.
            $templatesId = self::templateIdOf((int) $existing->getID());
            foreach (self::LANGUAGES as $language) {
               TemplateLanguages::addMissing($templatesId, $language, $def['texts'][$language]);
            }
            TemplateLanguages::upgradeDefault($templatesId, $def['texts']);
            continue;
         }

         $templatesId = (int) (new NotificationTemplate())->add(['name' => $def['name'], 'itemtype' => Departure::class]);
         TemplateLanguages::seed($templatesId, $def['texts'], self::LANGUAGES);

         $notificationsId = (new Notification())->add([
            'name'         => $def['name'],
            'entities_id'  => 0,
            'is_recursive' => 1,
            'itemtype'     => Departure::class,
            'event'        => $event,
            'is_active'    => 1,
         ]);
         (new Notification_NotificationTemplate())->add([
            'notifications_id'         => $notificationsId,
            'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
            'notificationtemplates_id' => $templatesId,
         ]);
         foreach ($def['targets'] as $target) {
            (new NotificationTarget())->add([
               'notifications_id' => $notificationsId,
               'type'             => Notification::USER_TYPE,
               'items_id'         => $target,
            ]);
         }
      }
   }

   /** Modèle d'e-mail de la notification (0 si aucun). */
   private static function templateIdOf(int $notificationsId): int {
      $link = new Notification_NotificationTemplate();
      return $link->getFromDBByCrit(['notifications_id' => $notificationsId, 'mode' => Notification_NotificationTemplate::MODE_MAIL])
         ? (int) $link->fields['notificationtemplates_id']
         : 0;
   }

   public static function uninstall(): void {
      global $DB;

      $notifIds = array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'],
         'FROM'   => Notification::getTable(),
         'WHERE'  => ['itemtype' => Departure::class],
      ]), false), 'id'));
      $templateIds = array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'],
         'FROM'   => NotificationTemplate::getTable(),
         'WHERE'  => ['itemtype' => Departure::class],
      ]), false), 'id'));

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
