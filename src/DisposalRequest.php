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
use CommonITILValidation;
use Infocom;
use Migration;
use Session;
use Ticket;
use TicketValidation;

/**
 * Issue #372 : proposition de sortie du parc (don, vente, destruction, réforme) approuvée avant la fiche.
 *
 * - Aucun second circuit d'approbation : la demande ouvre un ticket et sa validation GLPI ; la réponse,
 *   son motif de refus, les notifications et l'historique du ticket sont ceux de GLPI.
 * - Cette table relie la validation au matériel et garde la trace de la décision (qui, quand, motif).
 *   L'accord est relu dans la validation GLPI au moment de créer la fiche (findUsable()).
 * - Réglage par entité, désactivé par défaut : types de sortie concernés et approbateur.
 * - La personne qui demande ne répond jamais à sa propre demande, même par son groupe ou en remplacement.
 * - Rien n'est fait sur le matériel : après l'accord, le technicien crée lui-même la fiche de sortie.
 */
class DisposalRequest extends Compat\Base\DisposalRequestBase
{
   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

   /** Réforme : pas de fiche à signer, seulement la date de réforme de l'onglet Gestion de GLPI. */
   public const TYPE_REFORM = 90;

   public const TYPES = [Assetsign::TYPE_DON, Assetsign::TYPE_VENTE, Assetsign::TYPE_DESTRUCTION, self::TYPE_REFORM];

   public const STATUS_WAITING   = 1;
   public const STATUS_APPROVED  = 2;
   public const STATUS_REFUSED   = 3;
   public const STATUS_CANCELLED = 4;
   public const STATUS_DONE      = 5;

   public const STATUSES_OPEN = [self::STATUS_WAITING, self::STATUS_APPROVED];

   public const REASON_MAX = 2000;

   /** Une fiche dans l'un de ces statuts n'a pas abouti : son accord peut resservir. */
   private const SHEET_STATUSES_RELEASED = [Assetsign::STATUS_CANCELLED, Assetsign::STATUS_EXPIRED];

   public static function getTypeName($nb = 0): string {
      return _n('Demande de sortie', 'Demandes de sortie', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-recycle';
   }

   // Les demandes ne s'écrivent que par propose(), cancel() et la réponse à la validation GLPI : ni
   // l'API de GLPI ni une action massive ne peut en créer, en modifier ou en supprimer une.
   public static function canCreate(): bool {
      return false;
   }

   public static function canUpdate(): bool {
      return false;
   }

   public static function canDelete(): bool {
      return false;
   }

   public static function canPurge(): bool {
      return false;
   }

   /** @return array<int, string> */
   public static function getExitLabels(): array {
      return [
         Assetsign::TYPE_DON         => __('Don', 'assetsign'),
         Assetsign::TYPE_VENTE       => __('Vente', 'assetsign'),
         Assetsign::TYPE_DESTRUCTION => __('Destruction', 'assetsign'),
         self::TYPE_REFORM           => __('Réforme', 'assetsign'),
      ];
   }

   /** @return array<int, array{label: string, kind: string}> */
   public static function getStatusBadges(): array {
      return [
         self::STATUS_WAITING   => ['label' => __('En attente d\'approbation', 'assetsign'), 'kind' => 'warning'],
         self::STATUS_APPROVED  => ['label' => __('Approuvée, sortie à faire', 'assetsign'), 'kind' => 'info'],
         self::STATUS_REFUSED   => ['label' => __('Refusée', 'assetsign'), 'kind' => 'danger'],
         self::STATUS_CANCELLED => ['label' => __('Annulée', 'assetsign'), 'kind' => 'neutral'],
         self::STATUS_DONE      => ['label' => __('Sortie enregistrée', 'assetsign'), 'kind' => 'ok'],
      ];
   }

   // ================================================================================
   // Réglage de l'entité
   // ================================================================================

   /** @return list<int> types connus, sans doublon, dans l'ordre de TYPES */
   public static function normalizeTypes(mixed $types): array {
      if (is_string($types)) {
         $types = json_decode($types, true);
      }
      $wanted = is_array($types) ? array_map('intval', $types) : [];

      return array_values(array_filter(self::TYPES, static fn (int $type): bool => in_array($type, $wanted, true)));
   }

   /** L'entité exige une approbation avant ce type de sortie. */
   public static function isRequired(int $entitiesId, int $type): bool {
      return in_array($type, self::requiredTypes($entitiesId), true);
   }

   /** @return list<int> */
   private static function requiredTypes(int $entitiesId): array {
      return self::normalizeTypes(Config::getForEntity($entitiesId)->fields['disposal_approval_types'] ?? '[]');
   }

   /**
    * Approbateur absent ou sans droit d'approuver les demandes dans l'entité : refusé avec un message,
    * les réglages précédents sont conservés.
    *
    * @param array<string, mixed> $data ligne produite par Config::buildRow()
    * @return array<string, mixed>
    */
   public static function checkSettings(int $entitiesId, array $data): array {
      $current = Config::getForEntity($entitiesId)->fields;
      $usersId = (int) $data['disposal_approver_id'];
      $groupsId = (int) $data['disposal_approver_group_id'];
      $isUserKept = $usersId === (int) ($current['disposal_approver_id'] ?? 0);
      $isGroupKept = $groupsId === (int) ($current['disposal_approver_group_id'] ?? 0);

      $error = match (true) {
         $usersId > 0 && !$isUserKept && !in_array($usersId, self::usersAllowedToApprove($entitiesId), true)
            => __('Approbateur refusé : cette personne n\'a pas le droit d\'approuver une demande dans cette entité (droit « Validation » des tickets de son profil). Le réglage précédent est conservé.', 'assetsign'),
         $groupsId > 0 && !$isGroupKept && self::groupMembersAllowedToApprove($groupsId, $entitiesId) === []
            => __('Groupe d\'approbateurs refusé : aucun de ses membres n\'a le droit d\'approuver une demande dans cette entité. Le réglage précédent est conservé.', 'assetsign'),
         $data['disposal_approval_types'] !== '[]' && $usersId <= 0 && $groupsId <= 0
            => __('Approbation des sorties non enregistrée : choisissez d\'abord la personne ou le groupe qui approuve. Le réglage précédent est conservé.', 'assetsign'),
         default => '',
      };
      if ($error === '') {
         return $data;
      }
      Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);

      return [
         'disposal_approval_types'    => (string) json_encode(self::normalizeTypes($current['disposal_approval_types'] ?? '[]')),
         'disposal_approver_id'       => (int) ($current['disposal_approver_id'] ?? 0),
         'disposal_approver_group_id' => (int) ($current['disposal_approver_group_id'] ?? 0),
      ] + $data;
   }

   /** @return list<int> comptes actifs qui peuvent approuver une demande dans cette entité */
   private static function usersAllowedToApprove(int $entitiesId): array {
      $ids = [];
      foreach (\User::getSqlSearchResult(false, ['validate_request'], $entitiesId) as $row) {
         $ids[] = (int) $row['id'];
      }

      return $ids;
   }

   /** @return list<int> */
   private static function groupMembersAllowedToApprove(int $groupsId, int $entitiesId): array {
      $members = array_map('intval', array_column(\Group_User::getGroupUsers($groupsId), 'id'));

      return array_values(array_intersect($members, self::usersAllowedToApprove($entitiesId)));
   }

   /**
    * Approbateur réglé pour l'entité : la personne si elle est choisie, sinon le groupe.
    *
    * @return array{itemtype: class-string<CommonDBTM>, id: int, name: string}|null
    */
   public static function approverOf(int $entitiesId): ?array {
      $config = Config::getForEntity($entitiesId)->fields;
      $usersId = (int) ($config['disposal_approver_id'] ?? 0);
      $groupsId = (int) ($config['disposal_approver_group_id'] ?? 0);

      return match (true) {
         $usersId > 0  => ['itemtype' => \User::class, 'id' => $usersId, 'name' => (string) getUserName($usersId)],
         $groupsId > 0 => ['itemtype' => \Group::class, 'id' => $groupsId, 'name' => (string) \Dropdown::getDropdownName('glpi_groups', $groupsId)],
         default       => null,
      };
   }

   // ================================================================================
   // Contrôle avant la fiche de sortie
   // ================================================================================

   /** Sortie qui attend encore un accord : ni fiche ni date de réforme. */
   public static function blocks(CommonDBTM $item, int $type): bool {
      return self::isRequired((int) $item->fields['entities_id'], $type) && self::findUsable($item, $type) === null;
   }

   /** Demande approuvée pour ce matériel, dans son entité actuelle, et pas encore utilisée. */
   public static function findUsable(CommonDBTM $item, int $type): ?self {
      global $DB;

      foreach ($DB->request([
         'FROM'  => self::getTable(),
         'WHERE' => [
            'itemtype'    => $item::class,
            'items_id'    => $item->getID(),
            'entities_id' => (int) $item->fields['entities_id'],
            'exit_type'   => $type,
            'status'      => [self::STATUS_APPROVED, self::STATUS_DONE],
         ],
         'ORDER' => 'id DESC',
      ]) as $row) {
         $request = new self();
         $request->fields = $row;
         if ($request->isApprovalAvailable()) {
            return $request;
         }
      }

      return null;
   }

   /** L'accord est toujours celui de la validation GLPI, et aucune fiche en cours ou signée ne l'utilise. */
   private function isApprovalAvailable(): bool {
      if ((int) $this->fields['status'] === self::STATUS_DONE) {
         $sheet = new Assetsign();
         $sheetId = (int) $this->fields['plugin_assetsign_assetsigns_id'];
         if ($sheetId <= 0 || ($sheet->getFromDB($sheetId) && empty($sheet->fields['is_deleted'])
            && !in_array((int) $sheet->fields['status'], self::SHEET_STATUSES_RELEASED, true))
         ) {
            return false;
         }
      }
      $validation = new TicketValidation();

      return $validation->getFromDB((int) $this->fields['ticketvalidations_id'])
         && (int) $validation->fields['status'] === CommonITILValidation::ACCEPTED;
   }

   /** Raison affichée quand blocks() est vrai. */
   public static function blockedMessage(CommonDBTM $item): string {
      $open = self::findOpen($item);

      return $open !== null && (int) $open->fields['status'] === self::STATUS_WAITING
         ? __('Cette sortie attend encore son approbation : rien n\'a été créé.', 'assetsign')
         : __('Cette sortie doit d\'abord être approuvée : proposez-la depuis l\'onglet Attributions du matériel.', 'assetsign');
   }

   /** Message après un changement de statut du matériel, avec un lien vers son onglet. */
   public static function warnBlocked(CommonDBTM $item): void {
      Session::addMessageAfterRedirect(
         TwigBlocks::fragment('components/disposal_blocked_message.html.twig', [
            'message' => self::blockedMessage($item),
            'url'     => self::itemUrl($item),
         ]),
         false,
         WARNING
      );
   }

   /** Fiche de sortie ajoutée : elle utilise l'accord et suit le ticket de la demande. */
   public static function attachSheet(Assetsign $sheet): void {
      $item = self::itemOfSheet($sheet->fields);
      if ($item === null) {
         return;
      }
      $request = self::findUsable($item, (int) $sheet->fields['type']);
      if ($request !== null) {
         $request->finish(['plugin_assetsign_assetsigns_id' => $sheet->getID()], $item);
      }
   }

   /**
    * Contrôle commun à toutes les façons de créer une fiche de sortie (Assetsign::prepareInputForAdd()).
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>|false
    */
   public static function checkSheetInput(array $input): array|false {
      $type = (int) ($input['type'] ?? 0);
      $item = in_array($type, self::TYPES, true) ? self::itemOfSheet($input) : null;
      if ($item === null || !self::isRequired((int) $item->fields['entities_id'], $type)) {
         return $input;
      }
      $request = self::findUsable($item, $type);
      if ($request === null) {
         self::warnBlocked($item);
         return false;
      }
      if ((int) ($input['tickets_id'] ?? 0) === 0) {
         $input['tickets_id'] = (int) $request->fields['tickets_id'];
      }

      return $input;
   }

   /** @param array<string, mixed> $fields */
   private static function itemOfSheet(array $fields): ?CommonDBTM {
      $itemtype = (string) ($fields['itemtype'] ?? '');
      if (!in_array((int) ($fields['type'] ?? 0), self::TYPES, true) || !is_subclass_of($itemtype, CommonDBTM::class)) {
         return null;
      }
      $item = new $itemtype();

      return $item->getFromDB((int) ($fields['items_id'] ?? 0)) && $item->isField('entities_id') ? $item : null;
   }

   /** @param array<string, mixed> $input */
   private function finish(array $input, CommonDBTM $item): void {
      $this->update($input + ['id' => $this->getID(), 'status' => self::STATUS_DONE]);
      self::log($item, sprintf(__('Sortie approuvée enregistrée : %s', 'assetsign'), $this->exitLabel()));
   }

   // ================================================================================
   // Demande, annulation, réforme
   // ================================================================================

   /**
    * Types de sortie que le technicien peut proposer pour ce matériel.
    *
    * @return array<int, string>
    */
   public static function proposableTypes(CommonDBTM $item): array {
      $entity = (int) $item->fields['entities_id'];
      $config = Config::getForEntity($entity)->fields;
      $isOffered = [
         Assetsign::TYPE_DON         => !empty($config['enable_don']),
         Assetsign::TYPE_VENTE       => !empty($config['enable_vente']),
         Assetsign::TYPE_DESTRUCTION => !empty($config['enable_destruction']),
         self::TYPE_REFORM           => true,
      ];
      $labels = self::getExitLabels();
      $types = [];
      foreach (self::requiredTypes($entity) as $type) {
         if ($isOffered[$type]) {
            $types[$type] = $labels[$type];
         }
      }

      return $types;
   }

   /** Demande en attente ou approuvée et pas encore suivie d'effet : une seule à la fois par matériel. */
   public static function findOpen(CommonDBTM $item): ?self {
      global $DB;

      $row = $DB->request([
         'FROM'  => self::getTable(),
         'WHERE' => ['itemtype' => $item::class, 'items_id' => $item->getID(), 'status' => self::STATUSES_OPEN],
         'ORDER' => 'id DESC',
         'LIMIT' => 1,
      ])->current();
      if ($row === null) {
         return null;
      }
      $request = new self();
      $request->fields = $row;

      return $request;
   }

   /**
    * Le technicien propose la sortie : ticket de demande, matériel rattaché, validation GLPI envoyée à
    * l'approbateur de l'entité. Mêmes droits que la création manuelle d'une fiche, plus ceux de GLPI pour
    * créer un ticket et demander une validation.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public static function propose(CommonDBTM $item, int $type, string $reason): self {
      $types = self::proposableTypes($item);
      if (!self::canProposeFor($item) || !isset($types[$type])) {
         throw new \RuntimeException(__('Cette sortie ne peut pas être proposée pour ce matériel.', 'assetsign'));
      }
      $reason = mb_substr(trim($reason), 0, self::REASON_MAX);
      if ($reason === '') {
         throw new \RuntimeException(__('Indiquez le motif de la sortie : l\'approbateur en a besoin pour décider.', 'assetsign'));
      }
      if (self::findOpen($item) !== null) {
         throw new \RuntimeException(__('Une demande de sortie est déjà en cours pour ce matériel.', 'assetsign'));
      }
      $entity = (int) $item->fields['entities_id'];
      $ticketEntity = TicketEntity::resolve($entity);
      $ticketEntity = Session::haveAccessToEntity($ticketEntity) ? $ticketEntity : $entity;
      $requester = (int) Session::getLoginUserID();
      $approver = self::checkedApprover($entity, $ticketEntity, $requester);

      $ticket = new Ticket();
      $ticketsId = (int) $ticket->add([
         'name'                => sprintf(__('Sortie du parc à approuver : %1$s (%2$s)', 'assetsign'), self::itemLabel($item), $types[$type]),
         'content'             => self::ticketContent($item, $types[$type], $reason),
         'entities_id'         => $ticketEntity,
         'type'                => Ticket::DEMAND_TYPE,
         '_users_id_requester' => $requester,
      ]);
      if ($ticketsId <= 0) {
         throw new \RuntimeException(__('Le ticket de la demande n\'a pas pu être créé : un champ obligatoire du gabarit de ticket n\'est sans doute pas renseigné.', 'assetsign'));
      }
      (new \Item_Ticket())->add(['tickets_id' => $ticketsId, 'itemtype' => $item::class, 'items_id' => $item->getID()]);
      $validationId = (int) (new TicketValidation())->add([
         'tickets_id'         => $ticketsId,
         'entities_id'        => $ticketEntity,
         'itemtype_target'    => $approver['itemtype'],
         'items_id_target'    => $approver['id'],
         'comment_submission' => self::ticketContent($item, $types[$type], $reason),
      ]);
      $request = new self();
      $id = $validationId > 0 ? $request->add([
         'entities_id'          => $entity,
         'itemtype'             => $item::class,
         'items_id'             => $item->getID(),
         'item_name'            => mb_substr(self::itemLabel($item), 0, 255),
         'exit_type'            => $type,
         'status'               => self::STATUS_WAITING,
         'reason'               => $reason,
         'users_id_requester'   => $requester,
         'tickets_id'           => $ticketsId,
         'ticketvalidations_id' => $validationId,
         'date_requested'       => date('Y-m-d H:i:s'),
      ]) : false;
      if (!$id || !$request->getFromDB((int) $id)) {
         $ticket->delete(['id' => $ticketsId], true);
         throw new \RuntimeException(__('La demande de sortie n\'a pas pu être enregistrée.', 'assetsign'));
      }
      self::log($item, sprintf(__('Sortie proposée (%1$s), approbation demandée à %2$s, ticket n° %3$d', 'assetsign'), $types[$type], $approver['name'], $ticketsId));

      return $request;
   }

   /** Droit de créer une fiche de sortie pour ce matériel : celui de proposer sa sortie. */
   public static function canProposeFor(CommonDBTM $item): bool {
      return Session::haveRight(self::RIGHTNAME, UPDATE) && !$item->isDeleted() && !$item->isTemplate()
         && in_array($item::class, Config::getAllManageableItemtypes(), true) && $item->can($item->getID(), READ);
   }

   /**
    * @return array{itemtype: class-string<CommonDBTM>, id: int, name: string}
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   private static function checkedApprover(int $entity, int $ticketEntity, int $requester): array {
      if ($requester <= 0 || !Session::haveRight(Ticket::$rightname, CREATE)
         || !Session::haveRight(TicketValidation::$rightname, TicketValidation::CREATEREQUEST)
      ) {
         throw new \RuntimeException(__('Votre profil GLPI ne permet pas de créer un ticket et de demander son approbation.', 'assetsign'));
      }
      $approver = self::approverOf($entity);
      $allowed = match ($approver['itemtype'] ?? null) {
         \User::class  => array_intersect([$approver['id']], self::usersAllowedToApprove($ticketEntity)),
         \Group::class => self::groupMembersAllowedToApprove($approver['id'], $ticketEntity),
         default       => [],
      };
      if ($approver === null || $allowed === []) {
         throw new \RuntimeException(__('Aucun approbateur valable pour cette entité : demandez à un administrateur de vérifier l\'onglet Approbation de la configuration du plugin.', 'assetsign'));
      }
      if (array_diff($allowed, [$requester]) === []) {
         throw new \RuntimeException(__('Vous êtes l\'approbateur de cette entité : une autre personne doit proposer cette sortie.', 'assetsign'));
      }

      return $approver;
   }

   private static function ticketContent(CommonDBTM $item, string $exitLabel, string $reason): string {
      global $CFG_GLPI;

      $summary = Assetsign::itemSummary($item);
      $lines = [
         sprintf(__('Sortie proposée : %s', 'assetsign'), $exitLabel),
         sprintf(__('Matériel : %1$s « %2$s »', 'assetsign'), $summary['type'], self::itemLabel($item)),
         $summary['maker'] !== '' ? sprintf(__('Modèle : %s', 'assetsign'), $summary['maker']) : '',
         $summary['serial'] !== '' ? sprintf(__('N° de série : %s', 'assetsign'), $summary['serial']) : '',
         $summary['otherserial'] !== '' ? sprintf(__('N° d\'inventaire : %s', 'assetsign'), $summary['otherserial']) : '',
         $summary['user'] !== '' ? sprintf(__('Utilisateur actuel : %s', 'assetsign'), $summary['user']) : '',
      ];

      return TwigBlocks::content([
         TwigBlocks::list(array_filter($lines, static fn (string $line): bool => $line !== '')),
         TwigBlocks::p(__('Motif :', 'assetsign')),
         TwigBlocks::lines($reason),
         TwigBlocks::link(
            rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . $item::getFormURLWithID($item->getID(), false),
            __('Ouvrir la fiche du matériel', 'assetsign')
         ),
      ]);
   }

   /** Droit d'annuler la demande ou d'enregistrer la réforme : modifier les attributions de son entité. */
   public function canManage(): bool {
      return Session::haveRight(self::RIGHTNAME, UPDATE) && $this->can($this->getID(), READ);
   }

   /**
    * La demande n'a plus lieu d'être. La validation encore en attente est retirée du ticket si le profil le
    * permet ; le ticket reste ouvert, avec un suivi.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public function cancel(): void {
      if (!$this->canManage() || !in_array((int) $this->fields['status'], self::STATUSES_OPEN, true)) {
         throw new \RuntimeException(__('Cette demande ne peut plus être annulée.', 'assetsign'));
      }
      $wasWaiting = (int) $this->fields['status'] === self::STATUS_WAITING;
      $this->close();
      $ticketsId = (int) $this->fields['tickets_id'];
      $followup = ['itemtype' => Ticket::class, 'items_id' => $ticketsId, 'content' => htmlescape(__('Demande de sortie annulée.', 'assetsign'))];
      if ((new \ITILFollowup())->can(-1, CREATE, $followup)) {
         (new \ITILFollowup())->add($followup);
      }
      $validation = new TicketValidation();
      $validationId = (int) $this->fields['ticketvalidations_id'];
      if ($wasWaiting && $validation->can($validationId, PURGE)) {
         $validation->delete(['id' => $validationId], true);
      }
   }

   private function close(): void {
      $this->update(['id' => $this->getID(), 'status' => self::STATUS_CANCELLED, 'date_closed' => date('Y-m-d H:i:s')]);
      $item = $this->getTargetItem();
      if ($item !== null) {
         self::log($item, sprintf(__('Demande de sortie annulée : %s', 'assetsign'), $this->exitLabel()));
      }
   }

   /**
    * Réforme approuvée : date de réforme de l'onglet Gestion, seulement si elle est vide.
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public function recordReform(): void {
      $item = $this->getTargetItem();
      if ($item === null || !$this->canManage() || (int) $this->fields['exit_type'] !== self::TYPE_REFORM
         || self::findUsable($item, self::TYPE_REFORM)?->getID() !== $this->getID()
      ) {
         throw new \RuntimeException(__('Cette réforme n\'est pas approuvée ou est déjà enregistrée.', 'assetsign'));
      }
      $infocom = new Infocom();
      $canWrite = $infocom->getFromDBforDevice($item::class, $item->getID())
         ? $infocom->can($infocom->getID(), UPDATE)
         : Session::haveRight(Infocom::$rightname, CREATE);
      if (!$item->can($item->getID(), UPDATE) || !$canWrite) {
         throw new \RuntimeException(__('Votre profil GLPI ne permet pas de modifier les informations de gestion de ce matériel.', 'assetsign'));
      }
      Assetsign::writeDecommissionDateIfMissing($item);
      $this->finish([], $item);
   }

   /** Statut de réforme choisi sur le matériel : vrai si la date de réforme peut être posée. */
   public static function allowsReform(CommonDBTM $item): bool {
      if (!self::isRequired((int) $item->fields['entities_id'], self::TYPE_REFORM)) {
         return true;
      }
      $request = self::findUsable($item, self::TYPE_REFORM);
      if ($request !== null) {
         $request->finish([], $item);
         return true;
      }
      $infocom = new Infocom();
      if (!$infocom->getFromDBforDevice($item::class, $item->getID()) || empty($infocom->fields['decommission_date'])) {
         self::warnBlocked($item);
      }

      return false;
   }

   // ================================================================================
   // Réponse à la validation GLPI (hooks de TicketValidation)
   // ================================================================================

   private static function findByValidation(int $validationId): ?self {
      $request = new self();

      return $validationId > 0 && $request->getFromDBByCrit(['ticketvalidations_id' => $validationId]) ? $request : null;
   }

   /** Avant la réponse : la personne qui a proposé la sortie ne peut pas y répondre elle-même. */
   public static function onValidationPreUpdate(TicketValidation $validation): void {
      if (!is_array($validation->input) || !array_key_exists('status', $validation->input)) {
         return;
      }
      $request = self::findByValidation($validation->getID());
      $requester = (int) ($request->fields['users_id_requester'] ?? 0);
      if ($requester > 0 && in_array($requester, [(int) Session::getLoginUserID(), (int) Session::getImpersonatorId()], true)) {
         $validation->input = false;
         Session::addMessageAfterRedirect(
            htmlescape(__('Vous avez proposé cette sortie du parc : une autre personne doit l\'approuver ou la refuser.', 'assetsign')),
            false,
            ERROR
         );
      }
   }

   /** Réponse enregistrée par GLPI : reprise sur la demande, avec son auteur, sa date et son motif. */
   public static function onValidationUpdate(TicketValidation $validation): void {
      if (!in_array('status', $validation->updates, true)) {
         return;
      }
      $request = self::findByValidation($validation->getID());
      if ($request === null || in_array((int) $request->fields['status'], [self::STATUS_CANCELLED, self::STATUS_DONE], true)) {
         return;
      }
      $status = match ((int) $validation->fields['status']) {
         CommonITILValidation::ACCEPTED => self::STATUS_APPROVED,
         CommonITILValidation::REFUSED  => self::STATUS_REFUSED,
         default                        => self::STATUS_WAITING,
      };
      $isAnswered = $status !== self::STATUS_WAITING;
      $approver = $isAnswered ? (int) Session::getLoginUserID() : 0;
      $comment = $isAnswered ? trim(\Glpi\RichText\RichText::getTextFromHtml((string) $validation->fields['comment_validation'], false)) : '';
      $request->update([
         'id'                => $request->getID(),
         'status'            => $status,
         'users_id_approver' => $approver,
         'date_answered'     => $isAnswered ? date('Y-m-d H:i:s') : 'NULL',
         'answer_comment'    => $comment,
      ]);
      $item = $request->getTargetItem();
      if ($item === null) {
         return;
      }
      $name = $approver > 0 ? (string) getUserName($approver) : '';
      self::log($item, match ($status) {
         self::STATUS_APPROVED => sprintf(__('Sortie approuvée (%1$s) par %2$s', 'assetsign'), $request->exitLabel(), $name),
         self::STATUS_REFUSED  => sprintf(__('Sortie refusée (%1$s) par %2$s : %3$s', 'assetsign'), $request->exitLabel(), $name, mb_substr($comment, 0, 150)),
         default               => sprintf(__('Sortie de nouveau en attente d\'approbation : %s', 'assetsign'), $request->exitLabel()),
      });
   }

   /** Validation ou ticket supprimé : sans elle, plus d'accord possible. */
   public static function onValidationPurge(TicketValidation $validation): void {
      $request = self::findByValidation($validation->getID());
      if ($request !== null && in_array((int) $request->fields['status'], self::STATUSES_OPEN, true)) {
         $request->close();
      }
   }

   /** Matériel supprimé définitivement : ses demandes en cours sont closes, leur trace reste. */
   public static function closeForPurgedItem(CommonDBTM $item): void {
      $open = self::findOpen($item);
      if ($open !== null) {
         $open->close();
      }
   }

   private static function log(CommonDBTM $item, string $message): void {
      \Log::history($item->getID(), $item::class, ['0', '', $message], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   // ================================================================================
   // Affichage
   // ================================================================================

   /** @return array{title: string, page: string, icon: string}|false */
   public static function getMenuContent(): array|false {
      if (!Session::haveRight(self::RIGHTNAME, READ) || !self::isUsed()) {
         return false;
      }

      return [
         'title' => self::getTypeName(2),
         'page'  => '/plugins/assetsign/front/disposalrequest.php',
         'icon'  => self::getIcon(),
      ];
   }

   /** Approbation activée pour une entité visible, ou demandes déjà enregistrées. */
   private static function isUsed(): bool {
      return self::requiredTypes((int) Session::getActiveEntity()) !== []
         || countElementsInTable(Config::getTable(), [['NOT' => ['disposal_approval_types' => '[]']], getEntitiesRestrictCriteria(Config::getTable())]) > 0
         || countElementsInTable(self::getTable(), getEntitiesRestrictCriteria(self::getTable())) > 0;
   }

   /**
    * Demandes des entités de la session : celles en cours, la plus ancienne d'abord, ou toutes, la plus
    * récente d'abord.
    *
    * @return array{count: int, rows: list<array<string, mixed>>}
    */
   public static function search(bool $isHistory, int $start, int $limit): array {
      global $DB;

      $where = [getEntitiesRestrictCriteria(self::getTable())];
      if (!$isHistory) {
         $where['status'] = self::STATUSES_OPEN;
      }
      $rows = $DB->request([
         'FROM'  => self::getTable(),
         'WHERE' => $where,
         'ORDER' => $isHistory ? ['date_requested DESC', 'id DESC'] : ['date_requested ASC', 'id ASC'],
         'START' => max(0, $start),
         'LIMIT' => max(1, $limit),
      ]);

      return ['count' => countElementsInTable(self::getTable(), $where), 'rows' => iterator_to_array($rows, false)];
   }

   /**
    * Lignes affichées ; un matériel que la session ne peut pas lire n'est pas montré.
    *
    * @param iterable<array<string, mixed>> $rows
    * @return list<array<string, mixed>>
    */
   public static function forList(iterable $rows): array {
      $list = [];
      foreach ($rows as $row) {
         $request = new self();
         $request->fields = $row;
         $item = $request->getTargetItem();
         if ($item !== null && !$item->can($item->getID(), READ)) {
            continue;
         }
         $list[] = $request->toView($item);
      }

      return $list;
   }

   /** @return array<string, mixed> */
   private function toView(?CommonDBTM $item): array {
      $status = (int) $this->fields['status'];
      $isOpen = in_array($status, self::STATUSES_OPEN, true);
      $ticket = new Ticket();
      $ticketsId = (int) $this->fields['tickets_id'];
      $validation = new TicketValidation();
      $isRequester = (int) $this->fields['users_id_requester'] === (int) Session::getLoginUserID();
      $sheet = new Assetsign();
      $sheetId = (int) $this->fields['plugin_assetsign_assetsigns_id'];

      return [
         'id'             => $this->getID(),
         'type_label'     => $this->exitLabel(),
         'badge'          => self::getStatusBadges()[$status],
         'reason'         => (string) $this->fields['reason'],
         'requester'      => self::personName((int) $this->fields['users_id_requester']),
         'date_requested' => $this->fields['date_requested'],
         'approver'       => self::personName((int) $this->fields['users_id_approver']),
         'date_answered'  => $this->fields['date_answered'],
         'answer_comment' => (string) $this->fields['answer_comment'],
         'item_name'      => $item !== null ? self::itemLabel($item) : (string) $this->fields['item_name'],
         'item_url'       => $item !== null ? self::itemUrl($item) : '',
         'tickets_id'     => $ticketsId,
         'ticket_url'     => $ticketsId > 0 && $ticket->can($ticketsId, READ)
            ? Ticket::getFormURLWithID($ticketsId) . '&forcetab=' . rawurlencode(Ticket::class . '$main')
            : '',
         'can_answer'     => $status === self::STATUS_WAITING && !$isRequester
            && $validation->getFromDB((int) $this->fields['ticketvalidations_id']) && $validation->canAnswer(),
         'can_cancel'     => $isOpen && $this->canManage(),
         'can_reform'     => $status === self::STATUS_APPROVED && (int) $this->fields['exit_type'] === self::TYPE_REFORM
            && $item !== null && $this->canManage(),
         'sheet_url'      => $sheetId > 0 && $sheet->can($sheetId, READ) ? Assetsign::getFormURLWithID($sheetId) : '',
      ];
   }

   /**
    * Bloc « Sortie du parc » de l'onglet du matériel, null s'il n'a pas lieu d'être.
    *
    * @return array<string, mixed>|null
    */
   public static function getTabData(CommonDBTM $item): ?array {
      global $DB;

      $types = self::proposableTypes($item);
      $requests = self::forList($DB->request([
         'FROM'  => self::getTable(),
         'WHERE' => ['itemtype' => $item::class, 'items_id' => $item->getID()],
         'ORDER' => 'id DESC',
      ]));
      if ($types === [] && $requests === []) {
         return null;
      }

      return [
         'requests'    => $requests,
         'types'       => $types,
         'can_propose' => $types !== [] && self::canProposeFor($item) && self::findOpen($item) === null,
         'approver'    => self::approverOf((int) $item->fields['entities_id'])['name'] ?? '',
         'itemtype'    => $item::class,
         'items_id'    => $item->getID(),
         'action'      => self::actionUrl(),
         'reason_max'  => self::REASON_MAX,
      ];
   }

   public static function actionUrl(): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/disposalrequest.form.php';
   }

   public function getTargetItem(): ?CommonDBTM {
      $itemtype = (string) $this->fields['itemtype'];
      if (!is_subclass_of($itemtype, CommonDBTM::class)) {
         return null;
      }
      $item = new $itemtype();

      return $item->getFromDB((int) $this->fields['items_id']) ? $item : null;
   }

   private function exitLabel(): string {
      return self::getExitLabels()[(int) $this->fields['exit_type']] ?? '';
   }

   private static function personName(int $usersId): string {
      return $usersId > 0 ? (string) getUserName($usersId) : '';
   }

   private static function itemLabel(CommonDBTM $item): string {
      $name = trim((string) ($item->fields['name'] ?? ''));

      return $name !== '' ? $name : sprintf('%s #%d', $item::getTypeName(1), $item->getID());
   }

   private static function itemUrl(CommonDBTM $item): string {
      $url = $item::getFormURLWithID($item->getID());

      return TabRight::canView(Assetsign::class, $item) ? $url . '&forcetab=' . rawurlencode(Assetsign::class . '$1') : $url;
   }

   /** Issue #510 : fiche anonymisée ; le motif et la réponse peuvent citer une personne. */
   public static function anonymizeForSheet(int $assetsignsId): void {
      global $DB;

      $DB->update(self::getTable(), ['reason' => '', 'answer_comment' => ''], ['plugin_assetsign_assetsigns_id' => $assetsignsId]);
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `entities_id` int unsigned NOT NULL DEFAULT 0,
               `itemtype` varchar(100) NOT NULL,
               `items_id` int unsigned NOT NULL DEFAULT 0,
               `item_name` varchar(255) NOT NULL DEFAULT '',
               `exit_type` int NOT NULL DEFAULT 0,
               `status` tinyint NOT NULL DEFAULT 1,
               `reason` text,
               `users_id_requester` int unsigned NOT NULL DEFAULT 0,
               `users_id_approver` int unsigned NOT NULL DEFAULT 0,
               `answer_comment` text,
               `tickets_id` int unsigned NOT NULL DEFAULT 0,
               `ticketvalidations_id` int unsigned NOT NULL DEFAULT 0,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL DEFAULT 0,
               `date_requested` timestamp NULL DEFAULT NULL,
               `date_answered` timestamp NULL DEFAULT NULL,
               `date_closed` timestamp NULL DEFAULT NULL,
               `date_creation` timestamp NULL DEFAULT NULL,
               `date_mod` timestamp NULL DEFAULT NULL,
               PRIMARY KEY (`id`),
               KEY `item` (`itemtype`,`items_id`),
               KEY `entities_id` (`entities_id`),
               KEY `status` (`status`),
               KEY `date_requested` (`date_requested`),
               KEY `users_id_requester` (`users_id_requester`),
               KEY `users_id_approver` (`users_id_approver`),
               KEY `tickets_id` (`tickets_id`),
               KEY `ticketvalidations_id` (`ticketvalidations_id`),
               KEY `plugin_assetsign_assetsigns_id` (`plugin_assetsign_assetsigns_id`)
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
