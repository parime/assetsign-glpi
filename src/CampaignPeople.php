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

use Group;
use Log;
use Session;

/**
 * Issue #587 : personnes d'une campagne déjà lancée. Ajouter une personne, l'ignorer (réversible) ou
 * synchroniser la liste avec le périmètre d'origine, tant que la campagne est ouverte. Une réponse
 * déjà donnée n'est jamais touchée. Chaque action est inscrite dans l'historique de la campagne.
 * Issue #628 : le matériel des personnes en attente se synchronise aussi ici (CampaignEquipment).
 */
final class CampaignPeople
{
   /** Longueur du justificatif : il doit tenir, avec le nom, dans une ligne de l'historique de GLPI. */
   public const REASON_MAX = 180;

   public function __construct(private readonly Campaign $campaign) {
   }

   /**
    * Personne connectée autorisée à changer la liste : droit de modification sur la campagne, entité
    * comprise (can()), ou responsable de la campagne. Jamais sur une campagne close ou permanente.
    */
   public function canManage(): bool {
       return $this->isModifiable() && $this->isAllowed();
   }

   private function isAllowed(): bool {
       return (bool) $this->campaign->can($this->campaign->getID(), UPDATE)
           || $this->campaign->canBeFollowedBy((int) Session::getLoginUserID());
   }

   private function isModifiable(): bool {
       return $this->campaign->isOpen() && !$this->campaign->isOnDemand();
   }

   /**
    * Action envoyée par la page de la campagne ou par celle du responsable.
    *
    * @param array<string, mixed> $post
    * @return string message à afficher
    * @throws \RuntimeException action refusée, avec la raison
    */
   public function handle(array $post): string {
      if (!$this->isAllowed()) {
          throw new \Glpi\Exception\Http\AccessDeniedHttpException();
      }
       $reason = is_string($post['reason'] ?? null) ? $post['reason'] : '';
       $attestationId = (int) ($post['attestations_id'] ?? 0);
      switch ($post['people_action'] ?? '') {
         case 'add':
             $this->add((int) ($post['users_id_person'] ?? 0), $reason);
             return __('Personne ajoutée : elle reçoit la même demande que les autres.', 'assetsign');
         case 'ignore':
             $this->ignore($attestationId, $reason);
             return __('Personne ignorée : elle n\'est plus relancée et ne peut plus signer.', 'assetsign');
         case 'restore':
             $this->restore($attestationId);
             return __('Personne réintégrée : elle peut de nouveau répondre.', 'assetsign');
         case 'sync':
             $done = $this->synchronize(is_string($post['fingerprint'] ?? null) ? $post['fingerprint'] : '');
             return sprintf(
                 __('Liste synchronisée : %1$d ajout(s), %2$d réintégration(s), %3$d retrait(s).', 'assetsign'),
                 $done['add'],
                 $done['restore'],
                 $done['ignore']
             );
         case 'sync_items':
             return $this->synchronizeEquipment(is_string($post['fingerprint'] ?? null) ? $post['fingerprint'] : '', !empty($post['notify']) && $this->canNotify());
         default:
             throw new \RuntimeException(__('Action inconnue.', 'assetsign'));
      }
   }

   /** Relancer reste réservé au droit de modification sur la campagne : le responsable n'y a pas accès. */
   private function canNotify(): bool {
       return (bool) $this->campaign->can($this->campaign->getID(), UPDATE);
   }

   /** @throws \RuntimeException la situation a changé depuis l'aperçu */
   private function synchronizeEquipment(string $fingerprint, bool $notify): string {
       $done = (new CampaignEquipment($this->campaign))->apply($fingerprint);
       $message = sprintf(
           __('Matériel synchronisé : %1$d liste(s) mise(s) à jour, %2$d personne(s) sans matériel passée(s) dans les personnes ignorées.', 'assetsign'),
           count($done['updated']),
           $done['ignored']
       );
       return $notify && $done['updated'] !== []
           ? $message . ' ' . $this->campaign->remindMessage($this->campaign->remindPending($done['updated']))
           : $message;
   }

   /** @throws \RuntimeException personne non habilitée, déjà présente ou sans matériel, justificatif absent */
   public function add(int $usersId, string $reason): Attestation {
       $this->assertModifiable();
       $reason = self::checkReason($reason);
      if (!Campaign::isEligibleManager($usersId, (int) $this->campaign->fields['entities_id'], !empty($this->campaign->fields['is_recursive']))) {
          throw new \RuntimeException(__('Choisissez une personne dont le compte est actif et habilité dans l\'entité de la campagne.', 'assetsign'));
      }
       $existing = $this->people()[$usersId] ?? null;
      if ($existing !== null) {
          throw new \RuntimeException($existing['status'] === CampaignLogic::ATTESTATION_IGNORED
              ? __('Cette personne a été ignorée : utilisez « Réintégrer » dans la liste des personnes ignorées.', 'assetsign')
              : __('Cette personne fait déjà partie de la campagne.', 'assetsign'));
      }
       $attestation = $this->invite($usersId, CampaignLogic::ORIGIN_MANUAL, $reason);
      if ($attestation === null) {
          throw new \RuntimeException(__('Cette personne ne détient aucun matériel géré : elle n\'a rien à attester.', 'assetsign'));
      }
       return $attestation;
   }

   /** @throws \RuntimeException personne qui a déjà répondu ou déjà ignorée, justificatif absent */
   public function ignore(int $attestationId, string $reason): void {
       $this->assertModifiable();
       $reason = self::checkReason($reason);
       $attestation = $this->attestation($attestationId);
      if ((int) $attestation->fields['status'] !== CampaignLogic::ATTESTATION_PENDING) {
          throw new \RuntimeException(__('Cette personne a déjà répondu ou est déjà ignorée : sa réponse est conservée.', 'assetsign'));
      }
       $this->markIgnored($attestation, $reason, false);
   }

   /** @throws \RuntimeException personne qui n'est pas ignorée */
   public function restore(int $attestationId): void {
       $this->assertModifiable();
       $attestation = $this->attestation($attestationId);
      if ((int) $attestation->fields['status'] !== CampaignLogic::ATTESTATION_IGNORED) {
          throw new \RuntimeException(__('Cette personne n\'est pas ignorée.', 'assetsign'));
      }
       // Retirée par une synchronisation puis reprise à la main : la prochaine ne la retire plus.
       $this->markRestored($attestation, !empty($attestation->fields['is_ignored_by_sync']) ? [
           'origin'         => CampaignLogic::ORIGIN_RESTORED,
           'added_reason'   => '',
           'users_id_added' => (int) Session::getLoginUserID(),
       ] : []);
   }

   /**
    * Aperçu de la synchronisation : rien n'est modifié.
    *
    * @return array{add: list<int>, restore: list<int>, ignore: list<int>, kept_added: list<int>, kept_ignored: list<int>}
    * @throws \RuntimeException campagne close, ou critère d'origine disparu
    */
   public function plan(): array {
       $this->assertModifiable();
      if (CampaignQueue::remaining($this->campaign->getID(), CampaignQueue::KIND_INVITE) > 0) {
          throw new \RuntimeException(__('Les invitations du lancement sont encore en cours d\'envoi : synchronisez la liste quand elles seront toutes parties.', 'assetsign'));
      }
       [$inScope, $candidates] = $this->originScope();
       return CampaignLogic::syncPlan($this->people(), $inScope, $candidates);
   }

   /** @param array<string, list<int>> $plan */
   public static function fingerprint(array $plan): string {
       return hash('sha256', (string) json_encode([$plan['add'], $plan['restore'], $plan['ignore']]));
   }

   /**
    * Applique la synchronisation montrée dans l'aperçu.
    *
    * @return array{add: int, restore: int, ignore: int}
    * @throws \RuntimeException la liste a changé depuis l'aperçu
    */
   public function synchronize(string $fingerprint): array {
       $plan = $this->plan();
      if (!hash_equals(self::fingerprint($plan), $fingerprint)) {
          throw new \RuntimeException(__('La liste a changé depuis l\'aperçu : vérifiez le nouvel aperçu avant d\'appliquer.', 'assetsign'));
      }
       $people = $this->people();
      foreach ($plan['ignore'] as $usersId) {
          $this->markIgnored($this->attestation($people[$usersId]['id']), '', true);
      }
      foreach ($plan['restore'] as $usersId) {
          $this->markRestored($this->attestation($people[$usersId]['id']), [], true);
      }
      foreach ($plan['add'] as $usersId) {
          $this->invite($usersId, CampaignLogic::ORIGIN_SYNC, '');
      }
       return ['add' => count($plan['add']), 'restore' => count($plan['restore']), 'ignore' => count($plan['ignore'])];
   }

   /**
    * Aperçu prêt à afficher, avec les noms.
    *
    * @return array{groups: array<string, list<string>>, changes: int, fingerprint: string, is_unknown_scope: bool}
    */
   public function preview(): array {
       $plan = $this->plan();
       return [
           'groups'           => array_map(static function (array $ids): array {
               $names = array_map(static fn (int $id): string => (string) getUserName($id), $ids);
               natcasesort($names);
               return array_values($names);
           }, $plan),
           'changes'          => count($plan['add']) + count($plan['restore']) + count($plan['ignore']),
           'fingerprint'      => self::fingerprint($plan),
           'is_unknown_scope' => (int) $this->campaign->fields['resign_scope'] === CampaignLogic::SCOPE_UNKNOWN,
       ];
   }

   /**
    * Variables communes aux deux pages (gestionnaire, responsable en libre-service).
    *
    * @param bool $withPreview aperçu de la synchronisation de la liste demandé
    * @param bool $withEquipment aperçu de la synchronisation du matériel demandé
    * @return array{can_manage: bool, preview: array<string, mixed>|null, equipment: array<string, mixed>|null, has_equipment: bool, can_notify: bool, error: string, reason_max: int, person_dropdown_safe_html: string}
    */
   public function viewData(bool $withPreview, bool $withEquipment = false): array {
       $equipment = new CampaignEquipment($this->campaign);
       $data = [
           'can_manage' => $this->canManage(), 'preview' => null, 'equipment' => null, 'has_equipment' => $equipment->isAvailable(),
           'can_notify' => $this->canNotify(),
           'error' => '', 'reason_max' => self::REASON_MAX, 'person_dropdown_safe_html' => '',
       ];
       if (!$data['can_manage']) {
          return $data;
       }
       $data['person_dropdown_safe_html'] = (string) \User::dropdown([
           'name'        => 'users_id_person',
           'right'       => 'all',
           'entity'      => (int) $this->campaign->fields['entities_id'],
           'entity_sons' => !empty($this->campaign->fields['is_recursive']),
           'display'     => false,
       ]);
      if ($withPreview || $withEquipment) {
         try {
            if ($withEquipment) {
                // Le responsable en libre-service voit des nombres, comme dans le reste de sa page.
                $data['equipment'] = $equipment->preview((bool) $this->campaign->can($this->campaign->getID(), READ));
            } else {
                $data['preview'] = $this->preview();
            }
         } catch (\RuntimeException $e) {
             $data['error'] = $e->getMessage();
         }
      }
       return $data;
   }

   /**
    * Historique GLPI de la campagne, le plus récent d'abord.
    *
    * @return list<array{date: string, user: string, message: string}>
    */
   public function history(): array {
       global $DB;

       $lines = [];
      foreach ($DB->request([
              'SELECT' => ['date_mod', 'user_name', 'new_value'],
              'FROM'   => Log::getTable(),
              'WHERE'  => [
                  'itemtype'      => Campaign::class,
                  'items_id'      => $this->campaign->getID(),
                  'linked_action' => Log::HISTORY_LOG_SIMPLE_MESSAGE,
              ],
              'ORDER'  => 'id DESC',
              'LIMIT'  => 200,
          ]) as $row
      ) {
          $lines[] = ['date' => (string) $row['date_mod'], 'user' => (string) $row['user_name'], 'message' => (string) $row['new_value']];
      }
       return $lines;
   }

   /**
    * Ce qui a changé pour une personne après le lancement, pour l'écran et les rapports. Textes vides
    * pour une personne invitée au lancement.
    *
    * @param array<string, mixed> $row ligne d'attestation
    * @return array{scope_action: string, scope_reason: string, scope_author: string, scope_date: string|null}
    */
   public static function describe(array $row): array {
       $origin = (int) $row['origin'];
       $isIgnored = (int) $row['status'] === CampaignLogic::ATTESTATION_IGNORED;
       $bySync = $isIgnored ? !empty($row['is_ignored_by_sync']) : $origin === CampaignLogic::ORIGIN_SYNC;
       $authorId = (int) $row[$isIgnored ? 'users_id_ignored' : 'users_id_added'];
       return [
           'scope_action' => match (true) {
               $isIgnored                                 => __('Ignorée', 'assetsign'),
               $origin === CampaignLogic::ORIGIN_LAUNCH   => '',
               $origin === CampaignLogic::ORIGIN_RESTORED => __('Réintégrée', 'assetsign'),
               default                                    => __('Ajoutée', 'assetsign'),
           },
           'scope_reason' => $bySync ? __('Synchronisation', 'assetsign') : (string) $row[$isIgnored ? 'ignored_reason' : 'added_reason'],
           'scope_author' => $authorId > 0 ? (string) getUserName($authorId) : '',
           'scope_date'   => match (true) {
               $isIgnored => $row['date_ignored'],
               in_array($origin, [CampaignLogic::ORIGIN_MANUAL, CampaignLogic::ORIGIN_SYNC], true) => $row['date_creation'],
               default => null,
           },
       ];
   }

   /** @throws \RuntimeException campagne close ou permanente */
   private function assertModifiable(): void {
      if (!$this->isModifiable()) {
          throw new \RuntimeException(__('La liste des personnes ne se modifie que sur une campagne ouverte.', 'assetsign'));
      }
   }

   /** @throws \RuntimeException justificatif absent ou trop long */
   private static function checkReason(string $reason): string {
       $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
      if ($reason === '') {
          throw new \RuntimeException(__('Indiquez un justificatif.', 'assetsign'));
      }
      if (mb_strlen($reason) > self::REASON_MAX) {
          throw new \RuntimeException(sprintf(__('Le justificatif est limité à %d caractères.', 'assetsign'), self::REASON_MAX));
      }
       return $reason;
   }

   /** @return array<int, array{id: int, status: int, origin: int, by_sync: bool}> par personne */
   private function people(): array {
       $people = [];
      foreach ($this->campaign->getAttestations() as $row) {
          $people[(int) $row['users_id']] = [
              'id'      => (int) $row['id'],
              'status'  => (int) $row['status'],
              'origin'  => (int) $row['origin'],
              'by_sync' => !empty($row['is_ignored_by_sync']),
          ];
      }
       return $people;
   }

   /** @throws \RuntimeException attestation d'une autre campagne */
   private function attestation(int $id): Attestation {
       $attestation = new Attestation();
      if ($id <= 0 || !$attestation->getFromDB($id)
          || (int) $attestation->fields['plugin_assetsign_campaigns_id'] !== $this->campaign->getID()
      ) {
          throw new \RuntimeException(__('Cette personne ne fait pas partie de la campagne.', 'assetsign'));
      }
       return $attestation;
   }

   private function invite(int $usersId, int $origin, string $reason): ?Attestation {
       $attestation = $this->campaign->invite($usersId, [
           'origin'         => $origin,
           'added_reason'   => $reason,
           'users_id_added' => (int) Session::getLoginUserID(),
       ]);
      if ($attestation !== null) {
          $this->log(__('Personne ajoutée : %1$s. Justificatif : %2$s', 'assetsign'), $usersId, $reason);
      }
       return $attestation;
   }

   private function markIgnored(Attestation $attestation, string $reason, bool $bySync): void {
       $attestation->update([
           'id'                 => $attestation->getID(),
           'status'             => CampaignLogic::ATTESTATION_IGNORED,
           'is_ignored_by_sync' => $bySync ? 1 : 0,
           'ignored_reason'     => $reason,
           'users_id_ignored'   => (int) Session::getLoginUserID(),
           'date_ignored'       => date('Y-m-d H:i:s'),
       ]);
       $this->log(__('Personne ignorée : %1$s. Justificatif : %2$s', 'assetsign'), (int) $attestation->fields['users_id'], $reason);
   }

   /** @param array<string, mixed> $extra */
   private function markRestored(Attestation $attestation, array $extra, bool $bySync = false): void {
       $attestation->update($extra + ['id' => $attestation->getID(), 'status' => CampaignLogic::ATTESTATION_PENDING]);
       $usersId = (int) $attestation->fields['users_id'];
      if ($bySync) {
          $this->log(__('Personne réintégrée : %1$s. Justificatif : %2$s', 'assetsign'), $usersId, '');
      } else {
          $this->log(__('Personne réintégrée : %s', 'assetsign'), $usersId, '');
      }
   }

   /** Une ligne dans l'historique GLPI de la campagne ; sans justificatif : « Synchronisation ». */
   private function log(string $format, int $usersId, string $reason): void {
       $message = sprintf($format, getUserName($usersId), $reason !== '' ? $reason : __('Synchronisation', 'assetsign'));
       Log::history($this->campaign->getID(), Campaign::class, ['0', '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   /**
    * Périmètre d'origine relu aujourd'hui : personnes qui y sont, et parmi elles celles à qui la
    * campagne s'adresse (mêmes règles qu'au lancement).
    *
    * @return array{0: list<int>, 1: list<int>}
    * @throws \RuntimeException groupe, profil ou texte d'origine supprimé
    */
   private function originScope(): array {
       $fields = $this->campaign->fields;
      if ((int) $fields['resign_scope'] === CampaignLogic::SCOPE_SELECTION) {
          // Issue #605 : personnes choisies une par une ; seules celles qui ont quitté l'entité partent.
          return [Campaign::memberIds((int) $fields['entities_id'], !empty($fields['is_recursive'])), []];
      }
       $charter = $this->campaign->getCharter();
       $isResign = $this->campaign->isTerms() || (int) $fields['resign_scope'] === CampaignLogic::SCOPE_RESIGN;
      if (((int) $fields['groups_id'] > 0 && !(new Group())->getFromDB((int) $fields['groups_id']))
          || ((int) $fields['profiles_id'] > 0 && !(new \Profile())->getFromDB((int) $fields['profiles_id']))
          || ($isResign && $charter === null && (int) $fields['plugin_assetsign_charters_id'] > 0)
      ) {
          throw new \RuntimeException(__('Le périmètre d\'origine n\'existe plus (groupe, profil ou texte supprimé) : ajoutez ou ignorez les personnes une par une.', 'assetsign'));
      }
       $users = $this->campaign->findUsersInScope();
      if (!$this->campaign->isCharter()) {
          // Une personne qui n'a plus de matériel reste : sa liste figée lui sert à signaler l'écart.
          $listed = $this->people();
          return [$users, array_values(array_filter(
              $users,
              static fn (int $id): bool => !isset($listed[$id]) && AssignedItems::find($id, (int) $fields['entities_id']) !== []
          ))];
      }
      if (!$isResign) {
          return [$users, $users];
      }
       // Nouvelle version : seulement les signataires d'une version précédente ; pour des conditions
       // particulières, seulement tant qu'ils détiennent le matériel.
       $entitiesId = (int) $fields['entities_id'];
       $signed = Campaign::lastSignedHashByUser($entitiesId, $charter);
       $outdated = array_intersect(
           CampaignLogic::outdatedSigners($signed, CampaignLogic::versionKey((string) $fields['charter_revision'], (string) $fields['charter_hash'])),
           Campaign::outdatedSignerIds($entitiesId, $charter)
       );
       return [
           $this->campaign->isTerms() ? array_values(array_intersect($users, array_keys($signed))) : $users,
           array_values(array_intersect($users, $outdated)),
       ];
   }
}
