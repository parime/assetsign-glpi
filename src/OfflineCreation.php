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
use GlpiPlugin\Assetsign\Compat\ReAuthentication;
use GlpiPlugin\Assetsign\Security\AssetAssignmentGuard;
use Profile_User;
use User;

/**
 * Issue #377 : fiche de remise ou de restitution preparee sans reseau, a partir du materiel et des
 * personnes que le technicien a choisis avant de partir.
 *
 * La fiche nait comme d'habitude, du changement d'utilisateur du materiel (Assetsign::handleItemAssignment()),
 * toujours en brouillon : rien n'est envoye. Si GLPI n'en cree pas, le materiel n'est pas modifie non plus.
 */
final class OfflineCreation
{
    /** Materiel que la personne peut remettre ou reprendre, dans une entite ou l'option est active ; sinon null. */
   public static function loadItem(string $itemtype, int $itemsId): ?CommonDBTM {
       $item = (new AssetAssignmentGuard())->resolveAssignableItem($itemtype, $itemsId);
      if ($item === null || !$item->can($itemsId, READ) || $item->isDeleted() || $item->isTemplate() || !$item->isField('users_id')) {
          return null;
      }
       $entity = (int) $item->fields['entities_id'];
       return OfflineApp::isEnabledFor($entity)
           && in_array($item->getType(), Config::getForEntity($entity)->getManagedItemtypes(), true) ? $item : null;
   }

    /** Compte actif que la personne connectee peut lire ; sinon null. */
   public static function loadPerson(int $usersId): ?User {
       $user = new User();
       return ReAuthentication::canReadUser($user, $usersId)
           && (int) $user->fields['is_active'] === 1
           && (int) $user->fields['is_deleted'] === 0 ? $user : null;
   }

    /**
     * Pourquoi l'action n'est pas possible ('' : possible). Une restitution deja couverte par un dossier
     * de depart ouvert ne cree pas de fiche.
     *
     * @return array{handover: string, return: string}
     */
   private static function reasons(CommonDBTM $item): array {
       $reasons = Assetsign::assignmentReasons($item);
      if ($reasons['return'] === '' && Assetsign::isInOpenDeparture($item)) {
          $reasons['return'] = __('Ce matériel fait partie d\'un dossier de départ ouvert : sa restitution s\'y trouve déjà.', 'assetsign');
      }
       return $reasons;
   }

    /**
     * Ce que l'appareil garde d'un materiel.
     *
     * @return array{itemtype: string, id: int, name: string, serial: string, holder: string, holder_id: int, handover: bool, return: bool, observations_enabled: bool, base: string}
     */
   public static function itemForDevice(CommonDBTM $item): array {
       $itemtype = $item->getType();
       $holderId = (int) $item->fields['users_id'];
       $holder = '';
      if ($holderId > 0) {
          $user = new User();
          $holder = ReAuthentication::canReadUser($user, $holderId) ? $user->getFriendlyName() : __('une autre personne', 'assetsign');
      }
       $line = Badge::maskUnlessReadable(['serial' => (string) ($item->fields['serial'] ?? '')], $itemtype, $item->getID());
       $reasons = self::reasons($item);
       return [
           'itemtype'             => $itemtype,
           'id'                   => $item->getID(),
           'name'                 => Assetsign::resolveItemDisplayName($itemtype, $item->getID()),
           'serial'               => $line['serial'],
           'holder'               => $holder,
           'holder_id'            => $holderId,
           'handover'             => $reasons['handover'] === '',
           'return'               => $reasons['return'] === '',
           'observations_enabled' => !empty(Config::getForEntity((int) $item->fields['entities_id'])->fields['enable_observations']),
           'base'                 => self::stateOf($item),
       ];
   }

    /** Empreinte de la situation du materiel : utilisateur actuel et derniere fiche. */
   private static function stateOf(CommonDBTM $item): string {
       return hash('sha256', (string) json_encode([(int) $item->fields['users_id'], Assetsign::latestIdFor($item->getType(), $item->getID())]));
   }

    /**
     * Recherche du materiel a emporter : une partie du nom ou du numero, jamais la liste du parc.
     *
     * @return list<array{key: string, name: string, serial: string, holder: string, reason: string}>
     */
   public static function search(string $text): array {
       $found = [];
      foreach (Assetsign::searchItems($text) as $row) {
          $item = self::loadItem((string) $row['itemtype'], (int) $row['id']);
          $device = $item === null ? null : self::itemForDevice($item);
          $reason = '';
         if ($item === null) {
             $reason = __('Hors de portée : vous ne pouvez pas modifier ce matériel, ou son entité n\'utilise pas l\'application mobile.', 'assetsign');
         } else if (!$device['handover'] && !$device['return']) {
             $reason = implode(' ', array_unique(self::reasons($item)));
         }
          $line = Badge::maskUnlessReadable(['serial' => (string) $row['serial']], (string) $row['itemtype'], (int) $row['id']);
          $found[] = [
              'key'    => $row['itemtype'] . ':' . $row['id'],
              'name'   => Assetsign::resolveItemDisplayName((string) $row['itemtype'], (int) $row['id']),
              'serial' => $line['serial'],
              'holder' => $device['holder'] ?? '',
              'reason' => $reason,
          ];
      }
       return $found;
   }

    /**
     * @param array<mixed> $payload itemtype, type, base, users_id (remise), observations (facultatif)
     * @return array{result: string, message: string, server?: array<string, mixed>, sheet?: int}
     */
   public static function apply(int $itemsId, array $payload, ?string $deviceDate): array {
       $type = (int) OfflineSync::text($payload, 'type');
       $item = self::loadItem(OfflineSync::text($payload, 'itemtype'), $itemsId);
      if ($item === null || !in_array($type, [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN], true)) {
          return OfflineSync::refused(__('Matériel introuvable, ou hors de portée avec votre profil et votre entité actuels.', 'assetsign'));
      }
       $device = self::itemForDevice($item);
      if (OfflineSync::text($payload, 'base') !== $device['base']) {
          return [
              'result'  => OfflineSync::RESULT_CONFLICT,
              'message' => __('Ce matériel a changé d\'utilisateur ou de fiche dans GLPI depuis que vous l\'avez emporté. Rien n\'a été créé : à vous de choisir.', 'assetsign'),
              'server'  => $device + ['last_sheet' => self::lastSheet($item)],
          ];
      }

       $usersId = $type === Assetsign::TYPE_HANDOVER ? (int) OfflineSync::text($payload, 'users_id') : 0;
       $refusal = self::refusal($item, $type, $usersId);
      if ($refusal !== '') {
          return OfflineSync::refused($refusal);
      }

       $before = Assetsign::latestIdFor($item->getType(), $itemsId);
       $item->update(['id' => $itemsId, 'users_id' => $usersId, '_assetsign_offline' => true]);
       $sheet = new Assetsign();
       $sheetId = Assetsign::latestIdFor($item->getType(), $itemsId);
      if ($sheetId <= $before || !$sheet->getFromDB($sheetId)) {
          // L'appelant annule alors aussi le changement d'utilisateur (OfflineSync::push()).
          return OfflineSync::refused(__('GLPI n\'a pas créé de fiche pour ce matériel : rien n\'a changé. Préparez-la depuis Parc > AssetSign, avec le réseau.', 'assetsign'));
      }
       $observations = trim(OfflineSync::text($payload, 'observations'));
      if ($observations !== '' && $device['observations_enabled']) {
          $sheet->updateObservations($observations);
      }
       OfflineSync::trace($sheet, $deviceDate, __('Fiche préparée sans réseau.', 'assetsign'));

       return [
           'result'  => OfflineSync::RESULT_DONE,
           'message' => sprintf(__('Fiche %1$s préparée en brouillon pour %2$s : relisez-la, puis envoyez-la.', 'assetsign'), Assetsign::displayReference($sheet->fields), $device['name']),
           'sheet'   => $sheetId,
       ];
   }

   private static function refusal(CommonDBTM $item, int $type, int $usersId): string {
       $reason = self::reasons($item)[$type === Assetsign::TYPE_HANDOVER ? 'handover' : 'return'];
      if ($reason === '' && DisposalRequest::blocks($item, $type)) {
          $reason = DisposalRequest::blockedMessage($item);
      }
      if ($reason !== '' || $type === Assetsign::TYPE_RETURN) {
          return $reason;
      }
      if (self::loadPerson($usersId) === null) {
          return __('Personne introuvable, désactivée, ou hors de portée avec votre profil et votre entité actuels.', 'assetsign');
      }
      if ((int) $item->fields['users_id'] === $usersId) {
          return __('Ce matériel est déjà attribué à cette personne.', 'assetsign');
      }
       // Meme limite que la liste des destinataires de l'ecran « Nouvelle attribution ».
      if (!in_array((int) $item->fields['entities_id'], array_map('intval', Profile_User::getUserEntities($usersId, true)), true)) {
          return __('Cette personne n\'a pas accès à l\'entité de ce matériel dans GLPI.', 'assetsign');
      }
       return '';
   }

    /** Derniere fiche du materiel, si la personne peut la lire : montree quand la situation a change. */
   private static function lastSheet(CommonDBTM $item): string {
       $sheet = new Assetsign();
       $id = Assetsign::latestIdFor($item->getType(), $item->getID());
      if ($id <= 0 || !$sheet->can($id, READ)) {
          return '';
      }
       return trim(sprintf(
           '%s %s (%s)',
           Assetsign::getTypes()[(int) $sheet->fields['type']] ?? '',
           Assetsign::displayReference($sheet->fields),
           Assetsign::getStatuses()[(int) $sheet->fields['status']] ?? ''
       ));
   }
}
