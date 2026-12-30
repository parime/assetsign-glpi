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
use GlpiPlugin\Assetsign\Notification\PluginNotifications;
use Html;
use NotificationTarget;

/**
 * Issue #553 : e-mails de la signature sans compte GLPI (ExternalSignature), le lien puis, si l'entité
 * l'accepte, le code. Un seul destinataire possible : l'adresse à laquelle le lien est attaché.
 *
 * @extends NotificationTarget<ExternalSignature>
 */
class NotificationTargetExternalSignature extends NotificationTarget
{
   public const TARGET_SIGNER = 900801;

   private const LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   public function getEvents() {
      return PluginNotifications::labels([
         'external_link' => __('Signature sans compte GLPI : lien', 'assetsign'),
         'external_code' => __('Signature sans compte GLPI : code', 'assetsign'),
      ]);
   }

   /** Le code expire en quelques minutes : l'e-mail n'attend pas la tâche automatique. */
   public function getEventsToSendImmediately(): array {
      return ['external_link', 'external_code'];
   }

   /** Lien et code masqués dans l'écran « File d'attente des notifications ». */
   public function canNotificationContentBeDisclosed(string $event): bool {
      return false;
   }

   public function addAdditionalTargets($event = '') {
      $this->addTarget(self::TARGET_SIGNER, __('Signataire sans compte GLPI', 'assetsign'));
   }

   public function addSpecificTargets($data, $options) {
      if ((int) ($data['items_id'] ?? 0) !== self::TARGET_SIGNER) {
         return;
      }
      $user = new \User();
      $usersId = (int) $this->obj->fields['signer_users_id'];
      $language = $usersId > 0 && $user->getFromDB($usersId) ? (string) $user->fields['language'] : '';
      $this->addToRecipientsList([
         'language' => $language ?: ($GLOBALS['CFG_GLPI']['language'] ?? 'en_GB'),
         'name'     => (string) $this->obj->fields['signer_name'],
         'email'    => (string) $this->obj->fields['signer_email'],
      ]);
   }

   public function addDataForTemplate($event, $options = []) {
      /** @var ExternalSignature $link */
      $link = $this->obj;
      $byEmail = $link->fields['code_channel'] === ExternalSignature::CHANNEL_EMAIL;

      $this->data['##externalsign.action##']       = PluginNotifications::shortLabel($this->getAllEvents()[$event] ?? '');
      $this->data['##externalsign.signer##']       = (string) $link->fields['signer_name'];
      $this->data['##externalsign.organisation##'] = (string) \Dropdown::getDropdownName('glpi_entities', (int) $link->fields['entities_id']);
      $this->data['##externalsign.url##']          = $event === 'external_link' ? $link->getUrl() : '';
      $this->data['##externalsign.deadline##']     = (string) Html::convDateTime((string) $link->fields['date_expiration']);
      $this->data['##externalsign.code##']         = $event === 'external_code' ? (string) $link->_current_code : '';
      $this->data['##externalsign.minutes##']      = (string) ExternalSignature::EMAIL_CODE_MINUTES;
      // Conditions ##IFexternalsign.code_by_email## et ##IFexternalsign.code_by_team## des modèles.
      $this->data['##externalsign.code_by_email##'] = $byEmail ? '1' : '';
      $this->data['##externalsign.code_by_team##']  = $byEmail ? '' : '1';

      $this->getTags();
      foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
         if (!isset($this->data[$tag])) {
            $this->data[$tag] = $values['label'];
         }
      }
   }

   public function getTags() {
      $tags = [
         'externalsign.action'        => _n('Event', 'Events', 1),
         'externalsign.signer'        => __('Signataire', 'assetsign'),
         'externalsign.organisation'  => __('Entité de la fiche', 'assetsign'),
         'externalsign.url'           => __('Lien de signature', 'assetsign'),
         'externalsign.deadline'      => __('Date limite de signature', 'assetsign'),
         'externalsign.code'          => __('Code à usage unique', 'assetsign'),
         'externalsign.minutes'       => __('Durée de validité du code (minutes)', 'assetsign'),
         'externalsign.code_by_email' => __('Code demandé par e-mail (condition)', 'assetsign'),
         'externalsign.code_by_team'  => __('Code donné par le technicien (condition)', 'assetsign'),
      ];
      foreach ($tags as $tag => $label) {
         $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
      }

      asort($this->tag_descriptions);
   }

   public static function install(): void {
      $definitions = [];
      foreach (['external_link' => 'Signature sans compte GLPI : lien', 'external_code' => 'Signature sans compte GLPI : code'] as $event => $name) {
         $definitions[$event] = ['name' => $name, 'targets' => [self::TARGET_SIGNER], 'texts' => NotificationTexts::load('external_signature', $event)];
      }
      PluginNotifications::install(ExternalSignature::class, $definitions, self::LANGUAGES);
   }

   public static function uninstall(): void {
      PluginNotifications::uninstall(ExternalSignature::class);
   }
}
