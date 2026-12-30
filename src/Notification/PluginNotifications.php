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

namespace GlpiPlugin\Assetsign\Notification;

use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Issue #473 : installation commune des notifications des campagnes d'attestation et des départs
 * (une notification, un modèle d'e-mail et ses cibles par évènement). Sur une installation
 * existante, rien n'est recréé : seules les langues manquantes sont ajoutées et la traduction par
 * défaut passe en anglais si elle est encore le texte livré (TemplateLanguages).
 */
final class PluginNotifications
{
   /**
    * @param class-string $itemtype
    * @param array<string, array{name: string, targets: list<int>, texts: array<string, array{subject: string, html: string}>}> $defaults
    * @param list<string> $languages langues des textes livrés, hors français
    */
   public static function install(string $itemtype, array $defaults, array $languages): void {
      foreach ($defaults as $event => $def) {
          $existing = new Notification();
         if ($existing->getFromDBByCrit(['itemtype' => $itemtype, 'event' => $event])) {
             $templatesId = self::templateIdOf((int) $existing->getID());
            foreach ($languages as $language) {
                TemplateLanguages::addMissing($templatesId, $language, $def['texts'][$language]);
            }
             TemplateLanguages::upgradeDefault($templatesId, $def['texts']);
             continue;
         }
          $templatesId = (int) (new NotificationTemplate())->add(['name' => $def['name'], 'itemtype' => $itemtype]);
          TemplateLanguages::seed($templatesId, $def['texts'], $languages);
          $notificationsId = (new Notification())->add([
              'name'         => $def['name'],
              'entities_id'  => 0,
              'is_recursive' => 1,
              'itemtype'     => $itemtype,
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

   /**
    * Désinstallation : notifications, cibles et modèles d'un type d'objet du plugin.
    *
    * @param class-string $itemtype
    */
   public static function uninstall(string $itemtype): void {
      global $DB;

      $ids = static fn (string $table): array => array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['itemtype' => $itemtype],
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

   /** Modèle d'e-mail de la notification (0 si aucun). */
   public static function templateIdOf(int $notificationsId): int {
       $link = new Notification_NotificationTemplate();
       return $link->getFromDBByCrit(['notifications_id' => $notificationsId, 'mode' => Notification_NotificationTemplate::MODE_MAIL])
           ? (int) $link->fields['notificationtemplates_id']
           : 0;
   }
}
