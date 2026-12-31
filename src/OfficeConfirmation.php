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

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Assetsign\Compat\ReAuthentication;
use Location;
use Log;
use NotificationEvent;
use Profile_User;
use Session;
use User;

/**
 * Issue #670 : réponse d'une personne sur son bureau d'appartenance, dans une campagne de type
 * CampaignLogic::TYPE_OFFICE. L'invitation, les relances et la liste des personnes sont celles de toutes les
 * campagnes (Campaign, CampaignPeople, CampaignQueue).
 *
 * La personne confirme le lieu de sa fiche GLPI, ou le dit faux en proposant un autre lieu ou en
 * l'expliquant. Une réponse datée suffit : ni signature, ni PDF, ni ticket. La fiche ne change que par
 * apply(), quand un gestionnaire qui peut modifier ce compte applique la correction.
 *
 * Le plan montré à la personne ne porte que le contour de son bureau (planFor()).
 */
final class OfficeConfirmation
{
   public const COMMENT_MAX = 2000;

   public function __construct(private readonly Attestation $attestation) {
   }

   /** Réponse d'une personne de cette campagne, null sinon. */
   public static function inCampaign(Campaign $campaign, int $attestationId): ?self {
      $attestation = new Attestation();

      return $campaign->isOffice() && $attestationId > 0 && $attestation->getFromDB($attestationId)
         && (int) $attestation->fields['plugin_assetsign_campaigns_id'] === $campaign->getID()
            ? new self($attestation)
            : null;
   }

   /** @return array<string, string> */
   public static function stateLabels(): array {
      return [
         CampaignLogic::OFFICE_PENDING   => __('Sans réponse', 'assetsign'),
         CampaignLogic::OFFICE_CONFIRMED => __('Confirmé', 'assetsign'),
         CampaignLogic::OFFICE_TO_FIX    => __('À corriger', 'assetsign'),
         CampaignLogic::OFFICE_CORRECTED => __('Corrigé', 'assetsign'),
      ];
   }

   // ---------------------------------------------------------------------------- Côté personne

   private function usersId(): int {
      return (int) $this->attestation->fields['users_id'];
   }

   /** Lieu de la fiche GLPI de la personne aujourd'hui, 0 si elle n'en a pas. */
   public function currentLocationId(): int {
      return self::currentLocationIds([$this->usersId()])[$this->usersId()] ?? 0;
   }

   /**
    * Plan à montrer à cette personne, et à elle seule, tant que sa campagne est ouverte : celui du lieu de
    * sa fiche, jamais d'un lieu choisi dans la requête.
    *
    * @return array{state: string, plan: FloorPlan|null, points: list<array{float, float}>}|null
    */
   public function planFor(int $usersId): ?array {
      $status = (int) $this->attestation->fields['status'];
      $campaign = $this->attestation->getCampaign();
      if ($usersId <= 0 || $usersId !== $this->usersId() || $campaign === null || !$campaign->isOffice() || !$campaign->isOpen()
         || $status === CampaignLogic::ATTESTATION_IGNORED
      ) {
         return null;
      }
      $current = $this->currentLocationId();
      // Après la réponse, le plan reste celui du lieu sur lequel elle porte.
      if ($status !== CampaignLogic::ATTESTATION_PENDING && $current !== (int) $this->attestation->fields['locations_id']) {
         return null;
      }

      return (new OfficePlan())->resolve([$current])[$current] ?? null;
   }

   /**
    * @param int $seen lieu que la personne avait sous les yeux
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public function confirm(int $seen): void {
      $current = $this->checkAnswer($seen);
      if ($current === 0) {
         throw new \RuntimeException(__('Votre fiche n\'indique aucun bureau : proposez le vôtre.', 'assetsign'));
      }
      $this->answer(CampaignLogic::ATTESTATION_CONFIRMED, $current, 0, '');
   }

   /**
    * @param int $seen lieu que la personne avait sous les yeux
    * @param int $proposed bureau proposé, 0 si elle ne le trouve pas dans la liste
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public function report(int $seen, int $proposed, string $comment): void {
      $current = $this->checkAnswer($seen);
      $comment = trim($comment);
      if ($proposed <= 0 && $comment === '') {
         throw new \RuntimeException(__('Choisissez votre bureau dans la liste, ou décrivez-le dans le commentaire.', 'assetsign'));
      }
      if (mb_strlen($comment) > self::COMMENT_MAX) {
         throw new \RuntimeException(sprintf(__('Le commentaire est limité à %d caractères.', 'assetsign'), self::COMMENT_MAX));
      }
      if ($proposed > 0 && $proposed === $current) {
         throw new \RuntimeException(__('Le bureau proposé est déjà celui de votre fiche : confirmez-le.', 'assetsign'));
      }
      if ($proposed > 0 && !$this->isSelectable($proposed)) {
         throw new \RuntimeException(__('Ce bureau n\'est pas dans la liste proposée.', 'assetsign'));
      }
      $this->answer(CampaignLogic::ATTESTATION_DISCREPANCY, $current, max(0, $proposed), $comment);
      NotificationEvent::raiseEvent('office_discrepancy', $this->attestation);
   }

   /**
    * @return int lieu de la fiche
    *
    * @throws \RuntimeException réponse déjà donnée, campagne close, ou lieu modifié depuis l'affichage
    */
   private function checkAnswer(int $seen): int {
      if (!$this->attestation->isOffice() || !$this->attestation->isAnswerable()) {
         throw new \RuntimeException(__('Cette demande n\'attend plus de réponse.', 'assetsign'));
      }
      $current = $this->currentLocationId();
      if ($seen !== $current) {
         throw new \RuntimeException(__('Le lieu de votre fiche a changé depuis l\'ouverture de la page : relisez-le, puis répondez de nouveau.', 'assetsign'));
      }

      return $current;
   }

   private function answer(int $status, int $locationsId, int $proposed, string $comment): void {
      $this->attestation->update([
         'id'                    => $this->attestation->getID(),
         'status'                => $status,
         'date_answered'         => date('Y-m-d H:i:s'),
         'locations_id'          => $locationsId,
         'location_name'         => self::rawName($locationsId),
         'locations_id_proposed' => $proposed,
         'comment'               => $comment,
      ]);
   }

   /** Mêmes lieux que dans la fiche de la personne : ceux des entités où elle est habilitée. */
   private function isSelectable(int $locationsId): bool {
      $entities = $this->entities();

      return $entities !== [] && countElementsInTable(
         Location::getTable(),
         ['id' => $locationsId] + getEntitiesRestrictCriteria(Location::getTable(), '', $entities, true)
      ) > 0;
   }

   /** @return list<int> */
   private function entities(): array {
      return array_values(array_unique(array_map('intval', Profile_User::getUserEntities($this->usersId(), true))));
   }

   /** Liste des lieux à proposer (GLPI), vide si la personne n'a aucune entité. */
   public function locationDropdown(int $rand): string {
      $entities = $this->entities();

      return $entities === [] ? '' : (string) Location::dropdown([
         'name'    => 'locations_id_proposed',
         'entity'  => $entities,
         'rand'    => $rand,
         'width'   => '100%',
         'display' => false,
      ]);
   }

   // ------------------------------------------------------------------------ Côté gestionnaire

   /** La personne connectée peut-elle modifier ce compte ? Le mot de passe peut rester à ressaisir. */
   public function canApply(): bool {
      return ReAuthentication::canUpdateUser(new User(), $this->usersId());
   }

   /**
    * Applique la correction proposée à la fiche GLPI de la personne. L'appelant a vérifié le droit de
    * modification sur la campagne.
    *
    * @return string message pour l'utilisateur
    *
    * @throws AccessDeniedHttpException compte que la personne connectée ne peut pas modifier
    * @throws \RuntimeException         message pour l'utilisateur
    */
   public function apply(): string {
      $user = new User();
      if (!$user->can($this->usersId(), UPDATE)) {
         throw new AccessDeniedHttpException();
      }
      $line = self::describeAll([$this->attestation->fields])[$this->attestation->getID()];
      if (!$line['can_apply']) {
         throw new \RuntimeException(__('Cette correction ne peut plus être appliquée : elle est déjà faite, ou le lieu de la personne a changé depuis sa réponse.', 'assetsign'));
      }
      $proposed = (int) $this->attestation->fields['locations_id_proposed'];
      if (!$this->isSelectable($proposed)) {
         throw new \RuntimeException(__('Le bureau proposé n\'est plus disponible pour cette personne : modifiez sa fiche à la main.', 'assetsign'));
      }
      $user->update(['id' => $this->usersId(), 'locations_id' => $proposed, '_no_message' => true]);
      if ($this->currentLocationId() !== $proposed) {
         throw new \RuntimeException(__('GLPI n\'a pas modifié la fiche de cette personne.', 'assetsign'));
      }
      $this->attestation->update([
         'id'               => $this->attestation->getID(),
         'users_id_applied' => (int) Session::getLoginUserID(),
         'date_applied'     => date('Y-m-d H:i:s'),
      ]);
      $name = (string) getUserName($this->usersId());
      // Une ligne d'historique GLPI contient 255 caractères au plus.
      $message = sprintf(
         __('Bureau corrigé : %1$s, de « %2$s » à « %3$s »', 'assetsign'),
         mb_strimwidth($name, 0, 60, '…'),
         mb_strimwidth($line['current'] !== '' ? $line['current'] : '-', 0, 70, '…'),
         mb_strimwidth(self::rawName($proposed), 0, 70, '…')
      );
      Log::history(
         (int) $this->attestation->fields['plugin_assetsign_campaigns_id'],
         Campaign::class,
         ['0', '', $message],
         '',
         Log::HISTORY_LOG_SIMPLE_MESSAGE
      );

      return sprintf(__('Correction appliquée : la fiche de %1$s indique maintenant « %2$s ».', 'assetsign'), $name, self::rawName($proposed));
   }

   /**
    * Suivi des réponses, prêt à afficher ou à exporter. Un lieu d'une entité que la personne connectée ne
    * voit pas n'est jamais nommé.
    *
    * @param list<array<string, mixed>> $rows lignes d'attestation
    * @return array<int, array{state: string, state_label: string, is_changed: bool, current: string, current_id: int, answered: string, proposed: string, plan_state: string, plan_label: string, is_located: bool, can_apply: bool, applied_by: string, date_applied: string|null}> par attestation
    */
   public static function describeAll(array $rows): array {
      $current = self::currentLocationIds(array_map('intval', array_column($rows, 'users_id')));
      $places = self::places([
         ...array_values($current),
         ...array_map('intval', array_column($rows, 'locations_id')),
         ...array_map('intval', array_column($rows, 'locations_id_proposed')),
      ]);
      $plans = (new OfficePlan())->resolve(array_values($current));
      $stateLabels = self::stateLabels();
      $planLabels = OfficePlan::labels();
      $lines = [];
      foreach ($rows as $row) {
         $now = $current[(int) $row['users_id']] ?? 0;
         $answered = (int) $row['locations_id'];
         $proposed = (int) $row['locations_id_proposed'];
         $follow = CampaignLogic::officeFollowUp((int) $row['status'], $answered, $proposed, $now, $row['date_applied'] !== null);
         $plan = $plans[$now]['state'] ?? OfficePlan::NONE;
         $lines[(int) $row['id']] = [
            'state'        => $follow['state'],
            'state_label'  => $stateLabels[$follow['state']],
            'is_changed'   => $follow['is_changed'],
            'current'      => self::visibleName($places, $now),
            'current_id'   => $now,
            'answered'     => self::visibleName($places, $answered, (string) $row['location_name']),
            'proposed'     => self::visibleName($places, $proposed),
            'plan_state'   => $plan,
            'plan_label'   => $planLabels[$plan],
            'is_located'   => OfficePlan::isLocated($plan),
            'can_apply'    => $follow['state'] === CampaignLogic::OFFICE_TO_FIX && !$follow['is_changed']
               && isset($places[$proposed]) && self::isVisible($places[$proposed]),
            'applied_by'   => (int) $row['users_id_applied'] > 0 ? (string) getUserName((int) $row['users_id_applied']) : '',
            'date_applied' => $row['date_applied'],
         ];
      }

      return $lines;
   }

   /**
    * Chiffres du suivi, personnes ignorées exclues.
    *
    * @param list<array<string, mixed>> $lines Campaign::getReportLines()
    * @return array{pending: int, confirmed: int, to_fix: int, corrected: int, not_located: int, changed: int}
    */
   public static function summary(array $lines): array {
      $summary = ['pending' => 0, 'confirmed' => 0, 'to_fix' => 0, 'corrected' => 0, 'not_located' => 0, 'changed' => 0];
      foreach ($lines as $line) {
         if ($line['is_ignored']) {
            continue;
         }
         $summary[$line['office']['state']]++;
         $summary['not_located'] += $line['office']['is_located'] ? 0 : 1;
         $summary['changed'] += $line['office']['is_changed'] ? 1 : 0;
      }

      return $summary;
   }

   /** @return list<string> premières colonnes de l'export CSV */
   public static function csvHeader(): array {
      return [
         __('Personne', 'assetsign'), __('Statut'), __('Bureau de la fiche', 'assetsign'), __('Plan', 'assetsign'),
         __('Date de réponse', 'assetsign'), __('Bureau au moment de la réponse', 'assetsign'), __('Bureau proposé', 'assetsign'),
         __('Commentaire', 'assetsign'), __('Lieu changé depuis la réponse', 'assetsign'), __('Correction appliquée le', 'assetsign'),
         __('Correction appliquée par', 'assetsign'), __('Relances', 'assetsign'),
      ];
   }

   /**
    * @param array<string, mixed> $line ligne de Campaign::getReportLines()
    * @return list<string|int>
    */
   public static function csvRow(array $line): array {
      $office = $line['office'];

      return [
         (string) $line['user'],
         $line['is_ignored'] ? Attestation::getStatusLabels()[CampaignLogic::ATTESTATION_IGNORED] : $office['state_label'],
         $office['current'],
         $office['plan_label'],
         $line['date_answered'] ?? '',
         $office['answered'],
         $office['proposed'],
         (string) $line['comment'],
         $office['is_changed'] ? __('Yes') : __('No'),
         $office['date_applied'] ?? '',
         $office['applied_by'],
         (int) $line['reminders'],
      ];
   }

   /**
    * Attestations dont la personne connectée peut appliquer la correction : bouton du suivi.
    *
    * @param list<array<string, mixed>> $lines Campaign::getReportLines()
    * @return list<int>
    */
   public static function applicable(Campaign $campaign, array $lines): array {
      $ids = [];
      foreach ($lines as $line) {
         if (!$line['is_ignored'] && ($line['office']['can_apply'] ?? false) && self::inCampaign($campaign, $line['id'])?->canApply()) {
            $ids[] = $line['id'];
         }
      }

      return $ids;
   }

   // ------------------------------------------------------------------------------------ Lieux

   /**
    * @param list<int> $usersIds
    * @return array<int, int> lieu de la fiche, par personne
    */
   private static function currentLocationIds(array $usersIds): array {
      global $DB;

      $current = [];
      foreach ($usersIds === [] ? [] : $DB->request([
         'SELECT' => ['id', 'locations_id'],
         'FROM'   => User::getTable(),
         'WHERE'  => ['id' => array_values(array_unique($usersIds))],
      ]) as $row) {
         $current[(int) $row['id']] = (int) $row['locations_id'];
      }

      return $current;
   }

   /**
    * @param list<int> $ids
    * @return array<int, array<string, mixed>>
    */
   private static function places(array $ids): array {
      global $DB;

      $places = [];
      $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
      foreach ($ids === [] ? [] : $DB->request([
         'SELECT' => ['id', 'completename', 'entities_id', 'is_recursive'],
         'FROM'   => Location::getTable(),
         'WHERE'  => ['id' => $ids],
      ]) as $row) {
         $places[(int) $row['id']] = $row;
      }

      return $places;
   }

   /** @param array<string, mixed> $place */
   private static function isVisible(array $place): bool {
      return (bool) Session::haveAccessToEntity((int) $place['entities_id'], !empty($place['is_recursive']));
   }

   /**
    * @param array<int, array<string, mixed>> $places
    * @param string $frozen nom au moment de la réponse
    */
   private static function visibleName(array $places, int $id, string $frozen = ''): string {
      return match (true) {
         $id <= 0                                                 => '',
         isset($places[$id]) && !self::isVisible($places[$id]) => __('Lieu d\'une autre entité', 'assetsign'),
         $frozen !== ''                                           => $frozen,
         isset($places[$id])                                      => (string) $places[$id]['completename'],
         default                                                  => __('Lieu supprimé', 'assetsign'),
      };
   }

   /** Nom complet, sans contrôle : pour la personne elle-même et l'historique. */
   public static function rawName(int $id): string {
      return (string) (self::places([$id])[$id]['completename'] ?? '');
   }
}
