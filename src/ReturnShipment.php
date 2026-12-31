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

use CommonDBTM;
use Migration;
use NotificationEvent;
use Session;

/**
 * Issue #323 : retour du matériel à distance (en main propre, par colis, dépôt sur site), suivi
 * depuis la demande jusqu'au contrôle, pour une fiche de restitution ou un dossier de départ.
 *
 * - Un seul suivi par fiche ou par dossier ; les fiches d'un dossier suivent celui du dossier.
 * - Le technicien choisit le mode ; il est le seul à enregistrer la réception et la fin du contrôle.
 *   Le bénéficiaire ne renseigne que l'envoi (transporteur, numéro, date) de sa propre restitution.
 * - Le contrôle reste celui de la fiche (Assetsign::saveReturnCheck()) : ici, seulement son terme.
 * - Le plugin n'appelle aucun transporteur : le lien de suivi vient d'un modèle d'adresse.
 * - Relances et escalade : notifications de GLPI, tâche planifiée « assetsignReminders ».
 */
class ReturnShipment extends Compat\Base\ReturnShipmentBase
{
   use Notification\NotifiedItemtype;

   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

   public const MODE_HAND    = 1;
   public const MODE_PARCEL  = 2;
   public const MODE_DROPOFF = 3;

   public const STATUS_REQUESTED = 0;
   public const STATUS_SHIPPED   = 1;
   public const STATUS_RECEIVED  = 2;
   public const STATUS_CHECKED   = 3;

   /** Fiches sur lesquelles un mode de retour peut être choisi : envoyées, pas encore signées. */
   private const SHEET_STATUSES = [Assetsign::STATUS_PENDING, Assetsign::STATUS_SENT, Assetsign::STATUS_VIEWED];

   /** Fiches signées ou expirées avant l'arrivée du colis : le contrôle y reste possible. */
   private const LATE_CHECK_STATUSES = [
      Assetsign::STATUS_AWAITING_TECHNICIAN,
      Assetsign::STATUS_SIGNED,
      Assetsign::STATUS_SIGNED_ON_PAPER,
      Assetsign::STATUS_EXPIRED,
   ];

   public static function shortTypeName(int $nb = 0): string {
      return _n('Retour de matériel', 'Retours de matériel', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-truck-return';
   }

   /** @return array<int, string> */
   public static function getModeLabels(): array {
      return [
         self::MODE_HAND    => __('En main propre', 'assetsign'),
         self::MODE_PARCEL  => __('Par colis', 'assetsign'),
         self::MODE_DROPOFF => __('Dépôt sur site', 'assetsign'),
      ];
   }

   /** @return array<int, string> */
   public static function getStatusLabels(): array {
      return [
         self::STATUS_REQUESTED => __('Demandé', 'assetsign'),
         self::STATUS_SHIPPED   => __('Expédié', 'assetsign'),
         self::STATUS_RECEIVED  => __('Reçu', 'assetsign'),
         self::STATUS_CHECKED   => __('Contrôlé', 'assetsign'),
      ];
   }

   // ================================================================================
   // Page « Retours en attente » (front/returnshipment.php)
   // ================================================================================

   /** @return array{title: string, page: string, icon: string}|false */
   public static function getMenuContent(): array|false {
      if (!Session::haveRight(self::RIGHTNAME, READ) || !self::isUsed()) {
         return false;
      }

      return [
         'title' => __('Retours en attente', 'assetsign'),
         'page'  => '/plugins/assetsign/front/returnshipment.php',
         'icon'  => self::getIcon(),
      ];
   }

   /** Fonction activée pour une entité visible, ou retour encore en cours après sa désactivation. */
   private static function isUsed(): bool {
      if (!empty(Config::getForEntity((int) Session::getActiveEntity())->fields['enable_return_tracking'])) {
         return true;
      }
      $configs = ['enable_return_tracking' => 1] + getEntitiesRestrictCriteria(Config::getTable());

      return countElementsInTable(Config::getTable(), $configs) > 0 || self::pending(0, 1)['count'] > 0;
   }

   /**
    * Retours pas encore contrôlés des entités de la session, le plus ancien d'abord.
    *
    * @return array{count: int, rows: list<array<string, mixed>>}
    */
   public static function pending(int $start, int $limit): array {
      global $DB;

      $criteria = self::liveCriteria();
      $criteria['WHERE'][] = [self::getTable() . '.status' => ['<', self::STATUS_CHECKED]];
      $criteria['WHERE'][] = getEntitiesRestrictCriteria(self::getTable());
      $count = (int) $DB->request(['COUNT' => 'c'] + $criteria)->current()['c'];
      $rows = $DB->request([
         'SELECT' => [self::getTable() . '.*'],
         'ORDER'  => [self::getTable() . '.date_requested ASC', self::getTable() . '.id ASC'],
         'START'  => max(0, $start),
         'LIMIT'  => max(1, $limit),
      ] + $criteria);

      return ['count' => $count, 'rows' => iterator_to_array($rows, false)];
   }

   /**
    * Suivis dont la fiche ou le dossier existe encore et n'est pas annulé.
    *
    * @return array<string, mixed>
    */
   private static function liveCriteria(): array {
      $table = self::getTable();
      $sheets = Assetsign::getTable();
      $departures = Departure::getTable();

      return [
         'FROM'      => $table,
         'LEFT JOIN' => [
            $sheets     => ['ON' => [$table => 'plugin_assetsign_assetsigns_id', $sheets => 'id']],
            $departures => ['ON' => [$table => 'plugin_assetsign_departures_id', $departures => 'id']],
         ],
         'WHERE'     => [
            ['OR' => [
               ["$sheets.is_deleted" => 0, ['NOT' => ["$sheets.status" => Assetsign::STATUS_CANCELLED]]],
               ["$departures.id" => ['>', 0], ['NOT' => ["$departures.status" => DepartureLogic::STATUS_CANCELLED]]],
            ]],
         ],
      ];
   }

   // ================================================================================
   // Rattachement à la fiche ou au dossier
   // ================================================================================

   /** Suivi d'une fiche (celui de son dossier de départ, sauf colis déjà parti seul) ou d'un dossier. */
   public static function findFor(CommonDBTM $parent): ?self {
      $criteria = [];
      if ($parent instanceof Departure) {
         $criteria[] = ['plugin_assetsign_departures_id' => $parent->getID()];
      } else if ($parent instanceof Assetsign && (int) $parent->fields['type'] === Assetsign::TYPE_RETURN) {
         $criteria[] = ['plugin_assetsign_assetsigns_id' => $parent->getID()];
         if ((int) ($parent->fields['plugin_assetsign_departures_id'] ?? 0) > 0) {
            $criteria[] = ['plugin_assetsign_departures_id' => (int) $parent->fields['plugin_assetsign_departures_id']];
         }
      }
      foreach ($criteria as $where) {
         $shipment = new self();
         if ((int) reset($where) > 0 && $shipment->getFromDBByCrit($where)) {
            return $shipment;
         }
      }

      return null;
   }

   public function getParent(): Assetsign|Departure|null {
      $departuresId = (int) ($this->fields['plugin_assetsign_departures_id'] ?? 0);
      $parent = $departuresId > 0 ? new Departure() : new Assetsign();
      $id = $departuresId > 0 ? $departuresId : (int) ($this->fields['plugin_assetsign_assetsigns_id'] ?? 0);

      return $id > 0 && $parent->getFromDB($id) ? $parent : null;
   }

   /** Bénéficiaire interne à qui appartient cette restitution (0 : personne externe, sans compte). */
   public static function ownerId(CommonDBTM $parent): int {
      $isExternal = (int) ($parent->fields['beneficiary_type'] ?? 0) === Assetsign::BENEFICIARY_EXTERNAL;

      return $isExternal ? 0 : (int) $parent->fields['users_id'];
   }

   /** Droit de modification sur la fiche ou le dossier lui-même, entité comprise. */
   public static function canManage(CommonDBTM $parent): bool {
      return (bool) $parent->can($parent->getID(), UPDATE);
   }

   public static function isEnabledFor(CommonDBTM $parent): bool {
      return !empty(Config::getForEntity((int) $parent->fields['entities_id'])->fields['enable_return_tracking']);
   }

   /** Le mode de retour peut être choisi : fiche envoyée hors dossier et hors passation, ou dossier non annulé. */
   private static function acceptsTracking(CommonDBTM $parent): bool {
      if (!self::isEnabledFor($parent)) {
         return false;
      }
      if ($parent instanceof Departure) {
         return (int) $parent->fields['status'] !== DepartureLogic::STATUS_CANCELLED;
      }

      return $parent instanceof Assetsign
         && (int) $parent->fields['type'] === Assetsign::TYPE_RETURN
         && in_array((int) $parent->fields['status'], self::SHEET_STATUSES, true)
         && (int) ($parent->fields['plugin_assetsign_departures_id'] ?? 0) === 0
         && (int) ($parent->fields['transfer_peer_id'] ?? 0) === 0;
   }

   /**
    * Fiche rattachée à un dossier de départ : sa demande encore sans colis passe au dossier (ou
    * disparaît si le dossier a déjà la sienne). Un colis déjà parti garde son propre suivi.
    */
   public static function joinDeparture(int $assetsignsId, int $departuresId): void {
      $own = new self();
      if (!$own->getFromDBByCrit(['plugin_assetsign_assetsigns_id' => $assetsignsId, 'status' => self::STATUS_REQUESTED])) {
         return;
      }
      if (countElementsInTable(self::getTable(), ['plugin_assetsign_departures_id' => $departuresId]) > 0) {
         $own->delete(['id' => $own->getID()], true);
         return;
      }
      $departure = new Departure();
      if ($departure->getFromDB($departuresId)) {
         $own->update([
            'id'                             => $own->getID(),
            'plugin_assetsign_assetsigns_id' => 0,
            'plugin_assetsign_departures_id' => $departuresId,
            'entities_id'                    => (int) $departure->fields['entities_id'],
         ]);
      }
   }

   // ================================================================================
   // Étapes
   // ================================================================================

   /**
    * Choix ou changement du mode de retour, par le technicien, tant que rien n'est parti ni reçu.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public static function request(CommonDBTM $parent, int $mode, string $expected = ''): self {
      if (!self::canManage($parent) || !self::acceptsTracking($parent)) {
         throw new \RuntimeException(__('Le retour de cette restitution ne peut pas être suivi.', 'assetsign'));
      }
      if (!isset(self::getModeLabels()[$mode])) {
         throw new \RuntimeException(__('Choisissez un mode de retour.', 'assetsign'));
      }
      $date = $expected === '' ? self::defaultExpectedDate($parent) : ReturnShipmentLogic::date($expected);
      if ($date === null) {
         throw new \RuntimeException(__('La date attendue n\'est pas valable.', 'assetsign'));
      }

      $shipment = self::findFor($parent) ?? new self();
      $isNew = $shipment->isNewItem();
      if (!$isNew && (int) $shipment->fields['status'] !== self::STATUS_REQUESTED) {
         throw new \RuntimeException(__('Le mode de retour ne peut plus être modifié : le matériel est déjà expédié ou reçu.', 'assetsign'));
      }
      $previousMode = (int) ($shipment->fields['return_mode'] ?? 0);
      $input = ['return_mode' => $mode, 'date_expected' => $date];
      if ($isNew) {
         $id = $shipment->add($input + [
            'entities_id'                    => (int) $parent->fields['entities_id'],
            'plugin_assetsign_assetsigns_id' => $parent instanceof Assetsign ? $parent->getID() : 0,
            'plugin_assetsign_departures_id' => $parent instanceof Departure ? $parent->getID() : 0,
            'status'                         => self::STATUS_REQUESTED,
            'date_requested'                 => date('Y-m-d H:i:s'),
         ]);
         if (!$id || !$shipment->getFromDB((int) $id)) {
            throw new \RuntimeException(__('Le retour n\'a pas pu être enregistré.', 'assetsign'));
         }
      } else {
         if ($date !== $shipment->fields['date_expected']) {
            // Nouvelle échéance : ses relances repartent de la première étape.
            $input += ['reminder_count' => 0, 'date_escalated' => null];
         }
         $shipment->update(['id' => $shipment->getID()] + $input);
      }

      if ($parent instanceof Assetsign) {
         self::requireTechnicianSignature($parent, $mode === self::MODE_PARCEL);
      }
      if ($previousMode !== $mode) {
         self::log($parent, sprintf(__('Mode de retour : %s', 'assetsign'), self::getModeLabels()[$mode]));
         if ($mode === self::MODE_PARCEL) {
            NotificationEvent::raiseEvent('parcel_requested', $shipment);
         }
      }

      return $shipment;
   }

   private static function defaultExpectedDate(CommonDBTM $parent): string {
      $days = (int) (Config::getForEntity((int) $parent->fields['entities_id'])->fields['return_shipping_days'] ?? 7);

      return date('Y-m-d', strtotime("+$days days"));
   }

   /**
    * Retour par colis : la personne peut signer avant l'envoi, la fiche ne se termine donc qu'avec la
    * signature du technicien qui réceptionne (TechnicianSignature, #506). Autre mode : réglage de l'entité.
    */
   private static function requireTechnicianSignature(Assetsign $sheet, bool $isParcel): void {
      $input = [];
      if ($isParcel && (int) $sheet->fields['users_id_tech'] <= 0) {
         $input['users_id_tech'] = (int) Session::getLoginUserID();
      }
      $technician = $input['users_id_tech'] ?? (int) $sheet->fields['users_id_tech'];
      $config = Config::getForEntity((int) $sheet->fields['entities_id']);
      $required = (int) ($technician > 0 && ($isParcel || TechnicianSignature::isEnabledFor($config, Assetsign::TYPE_RETURN)));
      if ($required !== (int) $sheet->fields['technician_signature_required']) {
         $input['technician_signature_required'] = $required;
      }
      if ($input !== []) {
         $sheet->update(['id' => $sheet->getID()] + $input);
      }
   }

   /**
    * Envoi du colis, saisi par le bénéficiaire de cette restitution ou par un technicien, et
    * corrigeable jusqu'à la réception.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public function ship(string $carrier, string $number, string $date = ''): void {
      $parent = $this->liveParent();
      $usersId = (int) Session::getLoginUserID();
      $isOwner = $usersId > 0 && self::ownerId($parent) === $usersId;
      if (!$isOwner && !self::canManage($parent)) {
         throw new \RuntimeException(__('Cette restitution n\'est pas la vôtre.', 'assetsign'));
      }
      $status = (int) $this->fields['status'];
      if ((int) $this->fields['return_mode'] !== self::MODE_PARCEL || $status > self::STATUS_SHIPPED) {
         throw new \RuntimeException(__('L\'envoi de ce retour ne peut plus être modifié.', 'assetsign'));
      }
      $number = ReturnShipmentLogic::cleanText($number);
      if ($number === '') {
         throw new \RuntimeException(__('Indiquez le numéro de suivi du colis.', 'assetsign'));
      }
      $shipped = ReturnShipmentLogic::date($date === '' ? date('Y-m-d') : $date);
      if ($shipped === null || $shipped > date('Y-m-d')) {
         throw new \RuntimeException(__('La date d\'envoi n\'est pas valable : elle ne peut pas être dans le futur.', 'assetsign'));
      }

      $input = [
         'id'              => $this->getID(),
         'status'          => self::STATUS_SHIPPED,
         'carrier'         => ReturnShipmentLogic::cleanText($carrier),
         'tracking_number' => $number,
         'date_shipped'    => $shipped,
      ];
      if ($status === self::STATUS_REQUESTED) {
         // Nouvelle étape : l'alerte porte désormais sur un colis parti et jamais arrivé.
         $input['date_escalated'] = null;
      }
      $this->update($input);
      if ($status === self::STATUS_REQUESTED) {
         self::log($parent, sprintf(__('Colis expédié, numéro de suivi %s', 'assetsign'), $number));
      }
   }

   /**
    * Réception du matériel : le technicien qui réceptionne devient celui qui signe la fiche.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public function receive(): void {
      $parent = $this->managedParent();
      if ((int) $this->fields['status'] >= self::STATUS_RECEIVED) {
         throw new \RuntimeException(__('Ce retour est déjà reçu.', 'assetsign'));
      }
      $usersId = (int) Session::getLoginUserID();
      $this->update([
         'id'                => $this->getID(),
         'status'            => self::STATUS_RECEIVED,
         'date_received'     => date('Y-m-d H:i:s'),
         'users_id_receiver' => $usersId,
      ]);
      if ($parent instanceof Assetsign && $usersId > 0 && $usersId !== (int) $parent->fields['users_id']
         && TechnicianSignature::isPending($parent) && $usersId !== (int) $parent->fields['users_id_tech']
      ) {
         $parent->update(['id' => $parent->getID(), 'users_id_tech' => $usersId]);
      }
      self::log($parent, __('Matériel reçu', 'assetsign'));
   }

   /**
    * Fin du contrôle : chaque élément a été contrôlé sur sa fiche.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public function completeCheck(): void {
      $parent = $this->managedParent();
      if ((int) $this->fields['status'] !== self::STATUS_RECEIVED) {
         throw new \RuntimeException(__('Enregistrez d\'abord la réception du matériel.', 'assetsign'));
      }
      $remaining = self::uncheckedCount($parent);
      if ($remaining > 0) {
         throw new \RuntimeException(sprintf(
            _n(
               'Il reste %d élément à contrôler sur la fiche de restitution.',
               'Il reste %d éléments à contrôler sur les fiches de restitution.',
               $remaining,
               'assetsign'
            ),
            $remaining
         ));
      }
      $this->update([
         'id'               => $this->getID(),
         'status'           => self::STATUS_CHECKED,
         'date_checked'     => date('Y-m-d H:i:s'),
         'users_id_checker' => (int) Session::getLoginUserID(),
      ]);
      self::log($parent, __('Contrôle du retour terminé', 'assetsign'));
      BudgetAllocation::onReturnChecked(self::sheetsOf($parent));
   }

   /**
    * Abandon du suivi, tant que rien n'est parti ni reçu.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public function stop(): void {
      $parent = $this->managedParent();
      if ((int) $this->fields['status'] !== self::STATUS_REQUESTED) {
         throw new \RuntimeException(__('Le suivi ne peut plus être retiré : le matériel est déjà expédié ou reçu.', 'assetsign'));
      }
      $this->delete(['id' => $this->getID()], true);
      if ($parent instanceof Assetsign && in_array((int) $parent->fields['status'], self::SHEET_STATUSES, true)) {
         self::requireTechnicianSignature($parent, false);
      }
      self::log($parent, __('Suivi du retour retiré', 'assetsign'));
      BudgetAllocation::onReturnChecked(self::sheetsOf($parent));
   }

   private function liveParent(): Assetsign|Departure {
      $parent = $this->getParent();
      $isCancelled = match (true) {
         $parent instanceof Assetsign => (int) $parent->fields['status'] === Assetsign::STATUS_CANCELLED || !empty($parent->fields['is_deleted']),
         $parent instanceof Departure => (int) $parent->fields['status'] === DepartureLogic::STATUS_CANCELLED,
         default                      => true,
      };
      if ($parent === null || $isCancelled) {
         throw new \RuntimeException(__('Cette restitution est annulée ou introuvable.', 'assetsign'));
      }

      return $parent;
   }

   private function managedParent(): Assetsign|Departure {
      $parent = $this->liveParent();
      if (!self::canManage($parent)) {
         throw new \RuntimeException(__('Vous ne pouvez pas modifier cette fiche.', 'assetsign'));
      }

      return $parent;
   }

   private static function log(CommonDBTM $parent, string $message): void {
      \Log::history($parent->getID(), $parent->getType(), ['0', '', $message], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   // ================================================================================
   // Contrôle du retour (celui de la fiche)
   // ================================================================================

   /** @return list<array<string, mixed>> fiches de restitution concernées, sans les fiches annulées */
   private static function sheetsOf(CommonDBTM $parent): array {
      $rows = $parent instanceof Departure ? $parent->getChildren() : [$parent->fields];

      return array_values(array_filter($rows, static fn (array $row): bool => (int) $row['status'] !== Assetsign::STATUS_CANCELLED));
   }

   private static function uncheckedCount(CommonDBTM $parent): int {
      $ids = array_map('intval', array_column(self::sheetsOf($parent), 'id'));

      return $ids === [] ? 0 : countElementsInTable(AssetsignItem::getTable(), [
         'plugin_assetsign_assetsigns_id' => $ids,
         'return_state'                   => AssetsignItem::RETURN_PENDING,
      ]);
   }

   /**
    * Le matériel arrive souvent après la signature du bénéficiaire : son contrôle reste possible sur
    * la fiche entre la réception et la fin du contrôle, sans toucher au PDF déjà signé.
    */
   public static function allowsLateCheck(Assetsign $sheet): bool {
      return (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN
         && in_array((int) $sheet->fields['status'], self::LATE_CHECK_STATUSES, true)
         && (int) (self::findFor($sheet)?->fields['status'] ?? -1) === self::STATUS_RECEIVED;
   }

   /** Colis pas encore reçu et contrôlé : le technicien ne signe pas encore la fiche. */
   public static function blocksTechnicianSignature(Assetsign $sheet): bool {
      $shipment = self::findFor($sheet);

      return $shipment !== null
         && (int) $shipment->fields['return_mode'] === self::MODE_PARCEL
         && (int) $shipment->fields['status'] < self::STATUS_CHECKED;
   }

   // ================================================================================
   // Affichage
   // ================================================================================

   /**
    * Bloc « Retour du matériel » d'une fiche ou d'un dossier, null s'il n'a pas lieu d'être.
    *
    * @return array<string, mixed>|null
    */
   public static function getDisplayData(CommonDBTM $parent): ?array {
      $shipment = self::findFor($parent);
      $canManage = self::canManage($parent);
      $canRequest = $canManage && self::acceptsTracking($parent);
      if ($shipment === null && !$canRequest) {
         return null;
      }
      $isRequested = (int) ($shipment->fields['status'] ?? self::STATUS_REQUESTED) === self::STATUS_REQUESTED;
      // Fiche d'un dossier de départ : le retour se suit depuis le dossier.
      $isFollowedElsewhere = $parent instanceof Assetsign && (int) ($shipment->fields['plugin_assetsign_departures_id'] ?? 0) > 0;

      return [
         'shipment'         => $shipment?->toView(),
         'modes'            => self::getModeLabels(),
         'can_request'      => $canRequest && $isRequested,
         'can_manage'       => $canManage && !$isFollowedElsewhere,
         'is_owner'         => self::ownerId($parent) === (int) Session::getLoginUserID(),
         'departure_url'    => $isFollowedElsewhere ? Departure::getFormURLWithID((int) $shipment->fields['plugin_assetsign_departures_id']) : '',
         'default_expected' => $shipment->fields['date_expected'] ?? self::defaultExpectedDate($parent),
         'unchecked'        => $canManage && $shipment !== null ? self::uncheckedCount($parent) : 0,
         'parent_type'      => $parent instanceof Departure ? 'departure' : 'sheet',
         'parent_id'        => $parent->getID(),
         'action'           => self::actionUrl(),
         'today'            => date('Y-m-d'),
      ];
   }

   public static function actionUrl(): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/returnshipment.form.php';
   }

   /** @return array<string, mixed> valeurs affichées du suivi, consignes de l'entité comprises */
   public function toView(): array {
      $config = Config::getForEntity((int) $this->fields['entities_id'])->fields;
      $today = date('Y-m-d');
      $isLate = (int) $this->fields['status'] === self::STATUS_REQUESTED && (string) $this->fields['date_expected'] < $today;

      return [
         'id'              => $this->getID(),
         'mode'            => (int) $this->fields['return_mode'],
         'mode_label'      => self::getModeLabels()[(int) $this->fields['return_mode']] ?? '',
         'is_parcel'       => (int) $this->fields['return_mode'] === self::MODE_PARCEL,
         'status'          => (int) $this->fields['status'],
         'status_label'    => self::getStatusLabels()[(int) $this->fields['status']] ?? '',
         'carrier'         => (string) $this->fields['carrier'],
         'tracking_number' => (string) $this->fields['tracking_number'],
         'tracking_url'    => $this->getTrackingUrl(),
         'date_requested'  => $this->fields['date_requested'],
         'date_expected'   => $this->fields['date_expected'],
         'date_shipped'    => $this->fields['date_shipped'],
         'date_received'   => $this->fields['date_received'],
         'date_checked'    => $this->fields['date_checked'],
         'receiver'        => (int) $this->fields['users_id_receiver'] > 0 ? getUserName((int) $this->fields['users_id_receiver']) : '',
         'age'             => max(0, ReturnShipmentLogic::daysSince((string) $this->fields['date_requested'], $today)),
         'is_late'         => $isLate,
         'instructions'    => (string) ($config['return_instructions'] ?? ''),
         'address'         => (string) ($config['return_address'] ?? ''),
      ];
   }

   public function getTrackingUrl(): string {
      $config = Config::getForEntity((int) $this->fields['entities_id'])->fields;

      return ReturnShipmentLogic::trackingUrl((string) ($config['return_tracking_url'] ?? ''), (string) $this->fields['tracking_number']);
   }

   /** @return list<array{type_label: string, name: string, serial: string}> matériel attendu */
   public function getItemLines(): array {
      $parent = $this->getParent();
      if ($parent instanceof Departure) {
         return array_values(array_filter(
            $parent->getMessageLines(),
            static fn (array $line): bool => $line['status'] !== Assetsign::STATUS_CANCELLED
         ));
      }
      if ($parent === null) {
         return [];
      }
      $item = $parent->getTargetItem();
      $lines = [Badge::maskLine([
         'type_label' => Assetsign::getItemtypeLabel((string) $parent->fields['itemtype']),
         'name'       => (string) ($item['name'] ?? ''),
         'serial'     => (string) ($item['serial'] ?? ''),
      ], (string) $parent->fields['itemtype'], (int) $parent->fields['items_id'])];
      foreach ($parent->getInventoriedItems() as $row) {
         $lines[] = Badge::maskLine(
            ['type_label' => (string) $row['type_label'], 'name' => (string) $row['name'], 'serial' => (string) $row['serial']],
            (string) $row['itemtype'],
            (int) $row['items_id']
         );
      }

      return $lines;
   }

   /**
    * Lignes de la page « Retours en attente ».
    *
    * @param list<array<string, mixed>> $rows
    * @return list<array<string, mixed>>
    */
   public static function forList(array $rows): array {
      $list = [];
      foreach ($rows as $row) {
         $shipment = new self();
         $shipment->fields = $row;
         $parent = $shipment->getParent();
         // La fiche ou le dossier peut être hors des entités de la session : pas de détail alors.
         if ($parent === null || !$parent->can($parent->getID(), READ)) {
            continue;
         }
         $list[] = $shipment->toView() + [
            'person'       => self::ownerName($parent),
            'items'        => array_column($shipment->getItemLines(), 'name'),
            'is_departure' => $parent instanceof Departure,
            'url'          => $parent::getFormURLWithID($parent->getID()),
         ];
      }

      return $list;
   }

   public static function ownerName(CommonDBTM $parent): string {
      if ($parent instanceof Assetsign) {
         $person = $parent->getBeneficiary();

         return trim(formatUserName(0, $person['name'] ?? '', $person['realname'] ?? '', $person['firstname'] ?? ''));
      }

      return getUserName((int) $parent->fields['users_id']);
   }

   /**
    * Retours que $usersId doit encore faire ou qui sont en route (page « Mon matériel et mes documents »).
    *
    * @return list<array<string, mixed>>
    */
   public static function forBeneficiary(int $usersId): array {
      global $DB;

      if ($usersId <= 0) {
         return [];
      }
      $criteria = self::liveCriteria();
      $criteria['WHERE'][] = [self::getTable() . '.status' => ['<', self::STATUS_RECEIVED]];
      $criteria['WHERE'][] = ['OR' => [
         [Assetsign::getTable() . '.users_id' => $usersId, Assetsign::getTable() . '.beneficiary_type' => Assetsign::BENEFICIARY_INTERNAL],
         [Departure::getTable() . '.users_id' => $usersId],
      ]];
      $returns = [];
      foreach ($DB->request(['SELECT' => [self::getTable() . '.*'], 'ORDER' => [self::getTable() . '.date_expected ASC']] + $criteria) as $row) {
         $shipment = new self();
         $shipment->fields = $row;
         $returns[] = $shipment->toView() + ['items' => $shipment->getItemLines()];
      }

      return $returns;
   }

   // ================================================================================
   // Relances et escalade (tâche planifiée « assetsignReminders »)
   // ================================================================================

   /**
    * Colis pas encore envoyé : relance de la personne aux délais de l'entité, une fois par étape.
    * Colis pas encore reçu au-delà du délai d'escalade (compté depuis l'envoi s'il est parti, sinon
    * depuis la date attendue) : une seule alerte au responsable du parc et au technicien.
    */
   public static function runReminders(): int {
      global $DB;

      $criteria = self::liveCriteria();
      $criteria['WHERE'][] = [
         self::getTable() . '.return_mode' => self::MODE_PARCEL,
         self::getTable() . '.status'      => ['<', self::STATUS_RECEIVED],
      ];
      $count = 0;
      $configs = [];
      $today = date('Y-m-d');
      foreach ($DB->request(['SELECT' => [self::getTable() . '.*']] + $criteria) as $row) {
         $entity = (int) $row['entities_id'];
         $config = ($configs[$entity] ??= Config::getForEntity($entity))->fields;
         if (empty($config['enable_return_tracking'])) {
            continue;
         }
         $isShipped = (int) $row['status'] === self::STATUS_SHIPPED;
         $steps = $isShipped || empty($row['date_expected'])
            ? 0
            : ReturnShipmentLogic::reachedSteps((string) $row['date_expected'], ReturnShipmentLogic::delays((string) $config['return_reminder_delays']), $today);
         if ($steps > (int) $row['reminder_count']) {
            $claimed = ['reminder_count' => $steps, 'date_last_reminder' => date('Y-m-d H:i:s')];
            $count += self::notifyOnce($row, 'parcel_reminder', $claimed, ['reminder_count' => (int) $row['reminder_count']]);
         }

         $escalationDays = (int) $config['return_escalation_days'];
         $since = (string) ($isShipped ? $row['date_shipped'] : $row['date_expected']);
         if ($escalationDays > 0 && $since !== '' && empty($row['date_escalated'])
            && ReturnShipmentLogic::daysSince($since, $today) >= $escalationDays
         ) {
            $count += self::notifyOnce($row, 'parcel_escalation', ['date_escalated' => date('Y-m-d H:i:s')], ['date_escalated' => null]);
         }
      }

      return $count;
   }

   /**
    * L'étape est enregistrée avant l'envoi, seulement si personne ne l'a déjà fait : deux passages
    * simultanés de la tâche n'envoient qu'un message.
    *
    * @param array<string, mixed> $row
    * @param array<string, mixed> $claimed
    * @param array<string, mixed> $expected
    */
   private static function notifyOnce(array $row, string $event, array $claimed, array $expected): int {
      global $DB;

      $DB->update(self::getTable(), $claimed, ['id' => (int) $row['id'], 'status' => (int) $row['status']] + $expected);
      if ($DB->affectedRows() !== 1) {
         return 0;
      }
      $shipment = new self();
      $shipment->fields = $claimed + $row;
      NotificationEvent::raiseEvent($event, $shipment);

      return 1;
   }

   /** Issue #510 : fiche anonymisée, son transporteur et son numéro de suivi aussi. */
   public static function anonymizeForSheet(int $assetsignsId): void {
      global $DB;

      $DB->update(
         self::getTable(),
         ['carrier' => '', 'tracking_number' => '', 'users_id_receiver' => 0, 'users_id_checker' => 0],
         ['plugin_assetsign_assetsigns_id' => $assetsignsId]
      );
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `entities_id` int unsigned NOT NULL DEFAULT 0,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL DEFAULT 0,
               `plugin_assetsign_departures_id` int unsigned NOT NULL DEFAULT 0,
               `return_mode` tinyint NOT NULL DEFAULT 0,
               `status` tinyint NOT NULL DEFAULT 0,
               `carrier` varchar(100) NOT NULL DEFAULT '',
               `tracking_number` varchar(100) NOT NULL DEFAULT '',
               `date_requested` timestamp NULL DEFAULT NULL,
               `date_expected` date DEFAULT NULL,
               `date_shipped` date DEFAULT NULL,
               `date_received` timestamp NULL DEFAULT NULL,
               `date_checked` timestamp NULL DEFAULT NULL,
               `users_id_receiver` int unsigned NOT NULL DEFAULT 0,
               `users_id_checker` int unsigned NOT NULL DEFAULT 0,
               `reminder_count` int unsigned NOT NULL DEFAULT 0,
               `date_last_reminder` timestamp NULL DEFAULT NULL,
               `date_escalated` timestamp NULL DEFAULT NULL,
               `date_creation` timestamp NULL DEFAULT NULL,
               `date_mod` timestamp NULL DEFAULT NULL,
               PRIMARY KEY (`id`),
               UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`,`plugin_assetsign_departures_id`),
               KEY `plugin_assetsign_departures_id` (`plugin_assetsign_departures_id`),
               KEY `entities_id` (`entities_id`),
               KEY `status` (`status`),
               KEY `date_requested` (`date_requested`),
               KEY `users_id_receiver` (`users_id_receiver`),
               KEY `users_id_checker` (`users_id_checker`)
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
