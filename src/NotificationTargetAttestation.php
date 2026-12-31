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
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Issue #158 : notifications des attestations de détention : invitation et relances à la personne
 * qui atteste, alerte au gestionnaire du parc (auteur de la campagne) quand un écart est signalé.
 * Même modèle que NotificationTargetDeparture : cibles propres, modèles en 5 langues semés à
 * l'installation et modifiables ensuite dans Configuration > Notifications.
 *
 * @extends NotificationTarget<Attestation>
 */
class NotificationTargetAttestation extends NotificationTarget
{
   public const TARGET_HOLDER         = 900201;
   public const TARGET_CAMPAIGN_OWNER = 900202;

   private const LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   public function getEvents() {
       return PluginNotifications::labels([
           'attestation_invitation'  => __('Attestation de détention à signer', 'assetsign'),
           'attestation_reminder'    => __('Attestation de détention : relance', 'assetsign'),
           'attestation_discrepancy' => __('Attestation de détention : écart signalé', 'assetsign'),
           // Issue #204
           'charter_invitation'      => __('Charte informatique à signer', 'assetsign'),
           'charter_reminder'        => __('Charte informatique : relance', 'assetsign'),
           // Issue #558
           'terms_invitation'        => __('Conditions particulières à signer', 'assetsign'),
           'terms_reminder'          => __('Conditions particulières : relance', 'assetsign'),
           // Issue #670
           'office_invitation'       => __('Bureau à confirmer', 'assetsign'),
           'office_reminder'         => __('Bureau à confirmer : relance', 'assetsign'),
           'office_discrepancy'      => __('Bureau signalé comme faux', 'assetsign'),
       ]);
   }

   public function addAdditionalTargets($event = '') {
       $this->addTarget(self::TARGET_HOLDER, __('Personne qui atteste', 'assetsign'));
       $this->addTarget(self::TARGET_CAMPAIGN_OWNER, __('Auteur de la campagne', 'assetsign'));
   }

   public function addSpecificTargets($data, $options) {
       /** @var Attestation $attestation */
       $attestation = $this->obj;
       $usersId = match ((int) ($data['items_id'] ?? 0)) {
           self::TARGET_HOLDER         => (int) $attestation->fields['users_id'],
           self::TARGET_CAMPAIGN_OWNER => (int) ($attestation->getCampaign()?->fields['users_id'] ?? 0),
           default                     => 0,
       };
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
       /** @var Attestation $attestation */
       $attestation = $this->obj;
       $campaign = $attestation->getCampaign();
       $events = $this->getAllEvents();
       $items = $attestation->getItems();

       $this->data['##attestation.action##']   = PluginNotifications::shortLabel($events[$event] ?? '');
       $this->data['##attestation.user##']     = getUserName((int) $attestation->fields['users_id']);
       $this->data['##attestation.campaign##'] = $campaign !== null ? (string) $campaign->fields['name'] : '';
       $this->data['##attestation.deadline##'] = $campaign !== null ? (string) Html::convDate($campaign->fields['date_deadline']) : '';
       $this->data['##attestation.count##']    = (string) count($items);
       $this->data['##attestation.url##']      = $attestation->getUrl();
       $this->data['##attestation.comment##']  = (string) ($attestation->fields['comment'] ?? '');
       $this->data['##attestation.ticket##']   = (int) $attestation->fields['tickets_id'] > 0 ? (string) $attestation->fields['tickets_id'] : '';
       // Issue #670 : lieu de la fiche (celui de la réponse une fois donnée) et bureau proposé.
       $isOffice = $campaign?->isOffice() ?? false;
       $answered = (string) ($attestation->fields['location_name'] ?? '');
       $office = $isOffice && $answered === '' ? OfficeConfirmation::rawName((new OfficeConfirmation($attestation))->currentLocationId()) : $answered;
       $proposed = $isOffice ? OfficeConfirmation::rawName((int) ($attestation->fields['locations_id_proposed'] ?? 0)) : '';
       $this->data['##attestation.location##'] = $isOffice && $office === '' ? '-' : $office;
       $this->data['##attestation.location.proposed##'] = $isOffice && $proposed === '' ? '-' : $proposed;
       $lines = [];
      foreach ($items as $item) {
          $item = \GlpiPlugin\Assetsign\Badge::maskLine($item, (string) $item['itemtype'], (int) $item['items_id']);
          $lines[] = [
              '##item.type##'   => $item['type_label'],
              '##item.name##'   => $item['name'],
              '##item.serial##' => $item['serial'],
          ];
      }
       // Bloc ##FOREACHitems## : liste de lignes, forme attendue par le moteur de modèles de GLPI.
       $this->data['items'] = $lines; // @phpstan-ignore assign.propertyType

       $this->getTags();
      foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
         if (!isset($this->data[$tag])) {
             $this->data[$tag] = $values['label'];
         }
      }
   }

   public function getTags() {
       $tags = [
           'attestation.action'   => _n('Event', 'Events', 1),
           'attestation.user'     => __('Personne qui atteste', 'assetsign'),
           'attestation.campaign' => __('Campagne', 'assetsign'),
           'attestation.deadline' => __('Date limite', 'assetsign'),
           'attestation.count'    => __('Nombre de matériels', 'assetsign'),
           'attestation.url'      => __('Lien de signature', 'assetsign'),
           'attestation.comment'  => __('Commentaire', 'assetsign'),
           'attestation.ticket'   => __('Ticket', 'assetsign'),
           'attestation.location' => __('Bureau de la fiche', 'assetsign'),
           'attestation.location.proposed' => __('Bureau proposé', 'assetsign'),
           'item.type'            => __('Type de matériel', 'assetsign'),
           'item.name'            => __('Matériel', 'assetsign'),
           'item.serial'          => __('N° de série', 'assetsign'),
       ];
       foreach ($tags as $tag => $label) {
          $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
       }
       $this->addTagToList(['tag' => 'items', 'label' => __('Matériel détenu', 'assetsign'), 'value' => false, 'foreach' => true]);

       asort($this->tag_descriptions);
   }

   /**
    * @return array<string, array{name: string, targets: list<int>, texts: array<string, array{subject: string, html: string}>}>
    */
   private static function defaults(): array {
       return [
           'attestation_invitation' => [
               'name'    => 'Attestation de détention à signer',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'attestation_invitation'),
           ],
           'attestation_reminder' => [
               'name'    => 'Attestation de détention : relance',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'attestation_reminder'),
           ],
           'attestation_discrepancy' => [
               'name'    => 'Attestation de détention : écart signalé',
               'targets' => [self::TARGET_CAMPAIGN_OWNER],
               'texts'   => NotificationTexts::load('attestation', 'attestation_discrepancy'),
           ],
           // Issue #204 : signature de la charte informatique.
           'charter_invitation' => [
               'name'    => 'Charte informatique à signer',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'charter_invitation'),
           ],
           'charter_reminder' => [
               'name'    => 'Charte informatique : relance',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'charter_reminder'),
           ],
           // Issue #558 : nouvelle version des conditions particulières d'un matériel.
           'terms_invitation' => [
               'name'    => 'Conditions particulières à signer',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'terms_invitation'),
           ],
           'terms_reminder' => [
               'name'    => 'Conditions particulières : relance',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'terms_reminder'),
           ],
           // Issue #670 : confirmation du bureau d'appartenance.
           'office_invitation' => [
               'name'    => 'Bureau à confirmer',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'office_invitation'),
           ],
           'office_reminder' => [
               'name'    => 'Bureau à confirmer : relance',
               'targets' => [self::TARGET_HOLDER],
               'texts'   => NotificationTexts::load('attestation', 'office_reminder'),
           ],
           'office_discrepancy' => [
               'name'    => 'Bureau signalé comme faux',
               'targets' => [self::TARGET_CAMPAIGN_OWNER],
               'texts'   => NotificationTexts::load('attestation', 'office_discrepancy'),
           ],
       ];
   }

   public static function install(): void {
      // Issue #473 : installation commune, anglais par défaut et français en traductions propres.
      PluginNotifications::install(Attestation::class, self::defaults(), self::LANGUAGES);
   }

   public static function uninstall(): void {
       global $DB;

       $notifIds = array_map('intval', array_column(iterator_to_array($DB->request([
           'SELECT' => ['id'], 'FROM' => Notification::getTable(), 'WHERE' => ['itemtype' => Attestation::class],
       ]), false), 'id'));
       $templateIds = array_map('intval', array_column(iterator_to_array($DB->request([
           'SELECT' => ['id'], 'FROM' => NotificationTemplate::getTable(), 'WHERE' => ['itemtype' => Attestation::class],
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
