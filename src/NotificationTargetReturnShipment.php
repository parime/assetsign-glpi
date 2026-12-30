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
 * Issue #323 : notifications du retour par colis (ReturnShipment) : consignes d'envoi puis relances à
 * la personne, alerte au responsable du parc et au technicien quand le colis n'arrive pas. Textes et
 * destinataires se modifient ensuite dans Configuration > Notifications.
 *
 * @extends NotificationTarget<ReturnShipment>
 */
class NotificationTargetReturnShipment extends NotificationTarget
{
   public const TARGET_BENEFICIARY   = 900201;
   public const TARGET_TECHNICIAN    = 900202;
   public const TARGET_FLEET_MANAGER = 900203;

   private const LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   public function getEvents() {
      return PluginNotifications::labels([
         'parcel_requested'  => __('Retour par colis : matériel à envoyer', 'assetsign'),
         'parcel_reminder'   => __('Retour par colis : relance', 'assetsign'),
         'parcel_escalation' => __('Retour par colis : matériel non reçu', 'assetsign'),
      ]);
   }

   public function addAdditionalTargets($event = '') {
      $this->addTarget(self::TARGET_BENEFICIARY, __('Personne qui restitue', 'assetsign'));
      $this->addTarget(self::TARGET_TECHNICIAN, __('Technicien', 'assetsign'));
      $this->addTarget(self::TARGET_FLEET_MANAGER, __('Responsable du parc (réglage de l\'entité)', 'assetsign'));
   }

   public function addSpecificTargets($data, $options) {
      /** @var ReturnShipment $shipment */
      $shipment = $this->obj;
      $parent = $shipment->getParent();
      if ($parent === null) {
         return;
      }
      $entity = (int) $shipment->fields['entities_id'];
      $target = (int) ($data['items_id'] ?? 0);
      $usersId = match ($target) {
         self::TARGET_BENEFICIARY   => ReturnShipment::ownerId($parent),
         self::TARGET_TECHNICIAN    => (int) $parent->fields['users_id_tech'],
         self::TARGET_FLEET_MANAGER => (int) (Config::getForEntity($entity)->fields['return_manager_id'] ?? 0),
         default                    => 0,
      };
      $user = new \User();
      $email = $usersId > 0 && $user->getFromDB($usersId) ? (string) \UserEmail::getDefaultForUser($usersId) : '';
      if ($email === '') {
         return; // sans e-mail : page « Mon matériel et mes documents », liste « Retours en attente »
      }
      // Un responsable désactivé ou sans accès à l'entité ne reçoit plus d'alerte.
      if ($target === self::TARGET_FLEET_MANAGER && !\User::isValidUserForEntity($usersId, $entity)) {
         return;
      }
      $this->addToRecipientsList([
         'language' => $user->fields['language'] ?: ($GLOBALS['CFG_GLPI']['language'] ?? 'en_GB'),
         'name'     => formatUserName(0, $user->fields['name'], $user->fields['realname'], $user->fields['firstname']),
         'email'    => $email,
      ]);
   }

   public function addDataForTemplate($event, $options = []) {
      global $CFG_GLPI;

      /** @var ReturnShipment $shipment */
      $shipment = $this->obj;
      $parent = $shipment->getParent();
      $view = $shipment->toView();
      $lines = $shipment->getItemLines();
      $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/assetsign/front/';

      $this->data['##return.action##']       = PluginNotifications::shortLabel($this->getAllEvents()[$event] ?? '');
      $this->data['##return.user##']         = $parent !== null ? ReturnShipment::ownerName($parent) : '';
      $this->data['##return.count##']        = (string) count($lines);
      $this->data['##return.status##']       = $view['status_label'];
      $this->data['##return.expected##']     = (string) Html::convDate($view['date_expected']);
      $this->data['##return.shipped##']      = (string) Html::convDate($view['date_shipped']);
      $this->data['##return.carrier##']      = $view['carrier'];
      $this->data['##return.tracking##']     = $view['tracking_number'];
      $this->data['##return.tracking_url##'] = $view['tracking_url'];
      $this->data['##return.instructions##'] = $view['instructions'];
      $this->data['##return.address##']      = $view['address'];
      $this->data['##return.ship_url##']     = $base . 'mysignatures.php#assetsign-my-returns';
      $this->data['##return.url##']          = match (true) {
         $parent instanceof Departure => $base . 'departure.form.php?id=' . $parent->getID(),
         $parent instanceof Assetsign => $base . 'assetsign.form.php?id=' . $parent->getID(),
         default                      => $base . 'returnshipment.php',
      };
      $items = [];
      foreach ($lines as $line) {
         $items[] = ['##item.type##' => $line['type_label'], '##item.name##' => $line['name'], '##item.serial##' => $line['serial']];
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
         'return.action'       => _n('Event', 'Events', 1),
         'return.user'         => __('Personne qui restitue', 'assetsign'),
         'return.count'        => __('Nombre de matériels', 'assetsign'),
         'return.status'       => __('Statut', 'assetsign'),
         'return.expected'     => __('Envoi attendu le', 'assetsign'),
         'return.shipped'      => __('Date d\'envoi', 'assetsign'),
         'return.carrier'      => __('Transporteur', 'assetsign'),
         'return.tracking'     => __('Numéro de suivi', 'assetsign'),
         'return.tracking_url' => __('Lien de suivi du colis', 'assetsign'),
         'return.instructions' => __('Consignes d\'emballage', 'assetsign'),
         'return.address'      => __('Adresse de retour', 'assetsign'),
         'return.ship_url'     => __('Page où indiquer le numéro de suivi', 'assetsign'),
         'return.url'          => __('Lien vers la fiche', 'assetsign'),
         'item.type'           => __('Type de matériel', 'assetsign'),
         'item.name'           => __('Matériel', 'assetsign'),
         'item.serial'         => __('N° de série', 'assetsign'),
      ];
      foreach ($tags as $tag => $label) {
         $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
      }
      $this->addTagToList(['tag' => 'items', 'label' => __('Matériel à restituer', 'assetsign'), 'value' => false, 'foreach' => true]);

      asort($this->tag_descriptions);
   }

   public static function install(): void {
      $defaults = [
         'parcel_requested'  => ['Retour par colis : matériel à envoyer', [self::TARGET_BENEFICIARY]],
         'parcel_reminder'   => ['Retour par colis : relance', [self::TARGET_BENEFICIARY]],
         'parcel_escalation' => ['Retour par colis : matériel non reçu', [self::TARGET_FLEET_MANAGER, self::TARGET_TECHNICIAN]],
      ];
      $definitions = [];
      foreach ($defaults as $event => [$name, $targets]) {
         $definitions[$event] = ['name' => $name, 'targets' => $targets, 'texts' => NotificationTexts::load('return_shipment', $event)];
      }
      PluginNotifications::install(ReturnShipment::class, $definitions, self::LANGUAGES);
   }

   public static function uninstall(): void {
      PluginNotifications::uninstall(ReturnShipment::class);
   }
}
