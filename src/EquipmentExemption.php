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
use Html;
use Location;
use Log;
use Migration;
use Session;
use User;

/**
 * Issue #652 : dérogation à un profil de dotation, pour une personne ou un lieu. Un justificatif et une durée
 * en jours, au plus celle du profil (`max_exemption_days`, 0 : dérogations interdites).
 *
 * Tant qu'elle court, EquipmentCompliance donne « Conforme (avec exception) ». La fin est lue dans
 * `date_end` à chaque calcul : aucune tâche automatique. Une ligne n'est jamais modifiée après sa fin ni
 * supprimée, sauf avec la personne ou le lieu : c'est l'historique.
 *
 * Fin avant terme : retrait (`date_revoked`, `users_id_revoked`, `revoke_reason`), ou profil changé ou
 * supprimé (mêmes champs, sans raison). Un profil supprimé laisse 0 dans PROFILE_FIELD.
 *
 * Droits : lecture des attributions et de la personne ou du lieu pour voir ; en plus, Profile::RIGHT_EXEMPTION
 * pour accorder et retirer.
 */
final class EquipmentExemption
{
   public const TABLE = 'glpi_plugin_assetsign_equipmentexemptions';
   public const PROFILE_FIELD = EquipmentAllocation::PROFILE_FIELD;
   public const PAGE = '/plugins/assetsign/front/equipmentexemption.form.php';

   /** Durée maximale d'un nouveau profil, et plus grande valeur acceptée (5 ans). */
   public const DEFAULT_DAYS = 90;
   public const MAX_DAYS     = 1825;
   /** Longueur du justificatif et de la raison d'un retrait. */
   public const MAX_TEXT     = 2000;

   public const RUNNING = 'running';
   public const EXPIRED = 'expired';
   public const REVOKED = 'revoked';
   /** Terminée parce que le profil a été changé ou supprimé. */
   public const CLOSED  = 'closed';
   /** Dans les temps, mais le profil est désactivé : aucun résultat n'est calculé. */
   public const PAUSED  = 'paused';

   // -------------------------------------------------------------------------------------- Droits

   /** Personne ou lieu désigné par un formulaire ou une adresse, null s'il n'existe pas. */
   public static function loadTarget(mixed $itemtype, mixed $id): ?CommonDBTM {
      $target = match ($itemtype) {
         User::class     => new User(),
         Location::class => new Location(),
         default         => null,
      };
      $id = is_scalar($id) ? (int) $id : 0;

      return $target !== null && $id > 0 && $target->getFromDB($id) ? $target : null;
   }

   /** Lecture des attributions, et de cette personne ou de ce lieu. */
   public static function canRead(CommonDBTM $target): bool {
      return EquipmentAllocation::canViewTarget($target::class)
         && ($target instanceof User
            ? ReAuthentication::canReadUser($target, $target->getID())
            : (bool) $target->can($target->getID(), READ));
   }

   public static function hasRight(): bool {
      return (bool) Session::haveRight(Profile::RIGHT_EXEMPTION, CREATE);
   }

   /** Accorder ou retirer : le droit des dérogations, et la lecture de cette personne ou de ce lieu. */
   public static function canGrant(CommonDBTM $target): bool {
      return self::hasRight() && self::canRead($target);
   }

   // ------------------------------------------------------------------------------------- Lecture

   /** @return array<int|string, mixed> dérogations ni retirées ni arrivées à leur date limite */
   private static function runningCriteria(): array {
      return ['date_revoked' => null, 'date_end' => ['>', date('Y-m-d H:i:s')]];
   }

   /**
    * Dérogations en cours ; une seule requête, quel que soit le nombre de personnes ou de lieux.
    *
    * @param list<int> $onlyIds toutes les fiches si vide
    * @return array<int, array<int, array<string, mixed>>> personne ou lieu => profil => dérogation
    */
   public static function running(string $target, array $onlyIds = []): array {
      global $DB;

      $where = ['itemtype' => $target] + ($onlyIds !== [] ? ['items_id' => $onlyIds] : []) + self::runningCriteria();
      $running = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => ['date_end', 'id']]) as $row) {
         $running[(int) $row['items_id']][(int) $row[self::PROFILE_FIELD]] = [
            'id'            => (int) $row['id'],
            'justification' => (string) $row['justification'],
            'date_begin'    => (string) $row['date_begin'],
            'date_end'      => (string) $row['date_end'],
            'users_id'      => (int) $row['users_id'],
         ];
      }

      return $running;
   }

   /** @return array<string, mixed>|null */
   public static function find(int $id): ?array {
      global $DB;

      return $id > 0 ? $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current() : null;
   }

   /**
    * Toutes les dérogations d'une personne ou d'un lieu, la plus récente d'abord. Celles d'un profil que la
    * personne connectée ne voit pas sont omises.
    *
    * @return list<array<string, mixed>>
    */
   public static function history(CommonDBTM $target): array {
      global $DB;

      $rows = [];
      foreach ($DB->request([
         'FROM'  => self::TABLE,
         'WHERE' => ['itemtype' => $target::class, 'items_id' => $target->getID()],
         'ORDER' => ['id DESC'],
      ]) as $row) {
         $profile = self::readProfile((int) $row[self::PROFILE_FIELD]);
         if ($profile !== null) {
            $rows[] = $row + ['profile' => $profile['name'], 'state' => self::stateOf($row, $profile['active'])];
         }
      }
      $names = self::userNames([...array_column($rows, 'users_id'), ...array_column($rows, 'users_id_revoked')]);
      foreach ($rows as &$row) {
         $row['author'] = $names[(int) $row['users_id']];
         $row['revoker'] = $names[(int) $row['users_id_revoked']];
      }
      unset($row);

      return $rows;
   }

   /** @return array{name: string, active: bool}|null null si ce profil existe sans être visible */
   private static function readProfile(int $profileId): ?array {
      $profile = new EquipmentProfile();
      if ($profileId <= 0 || !$profile->getFromDB($profileId)) {
         return ['name' => __('Profil supprimé', 'assetsign'), 'active' => false];
      }

      return Session::haveAccessToEntity((int) $profile->fields['entities_id'], (bool) $profile->fields['is_recursive'])
         ? ['name' => (string) $profile->fields['name'], 'active' => (bool) $profile->fields['is_active']]
         : null;
   }

   /** @param array<string, mixed> $row */
   private static function stateOf(array $row, bool $profileActive): string {
      return match (true) {
         $row['date_revoked'] !== null && (string) $row['revoke_reason'] === '' => self::CLOSED,
         $row['date_revoked'] !== null                                           => self::REVOKED,
         (string) $row['date_end'] <= date('Y-m-d H:i:s')                        => self::EXPIRED,
         !$profileActive                                                         => self::PAUSED,
         default                                                                 => self::RUNNING,
      };
   }

   /**
    * Noms des comptes qui ont accordé ou retiré une dérogation, si la personne connectée peut les lire.
    *
    * @param array<array-key, mixed> $ids
    * @return array<int, string>
    */
   public static function userNames(array $ids): array {
      $names = [];
      foreach (array_unique(array_map('intval', $ids)) as $id) {
         $user = new User();
         $exists = $id > 0 && $user->getFromDB($id);
         $names[$id] = match (true) {
            !$exists => __('Compte supprimé', 'assetsign'),
            $id === (int) Session::getLoginUserID() || ReAuthentication::canReadUser($user, $id) => $user->getFriendlyName(),
            default => __('Compte que vous ne pouvez pas voir', 'assetsign'),
         };
      }

      return $names;
   }

   // --------------------------------------------------------------------------- Accorder et retirer

   /**
    * Accorde une dérogation au profil actuel. L'appelant a vérifié canGrant().
    *
    * @param int $profileId profil affiché quand le formulaire a été rempli : s'il a changé depuis, rien n'est fait
    * @return string raison du refus, vide si la dérogation est accordée
    */
   public static function grant(CommonDBTM $target, int $profileId, mixed $days, mixed $justification): string {
      global $DB;

      $row = EquipmentCompliance::forTarget($target);
      if ($row === null || $row['profile_id'] === 0 || $row['profile_id'] !== $profileId) {
         return __('Le profil de dotation a changé : vérifiez-le, puis recommencez.', 'assetsign');
      }
      $max = $row['exemption_max'];
      $count = is_int($days) || (is_string($days) && ctype_digit($days)) ? (int) $days : 0;
      $text = self::cleanText($justification);
      $error = match (true) {
         $max === 0                                 => __('Ce profil de dotation interdit les dérogations.', 'assetsign'),
         $row['status'] === EquipmentCompliance::EXEMPT => __('Une dérogation est déjà en cours : retirez-la avant d\'en accorder une autre.', 'assetsign'),
         $row['status'] === EquipmentCompliance::OK => __('Déjà conforme : aucune dérogation n\'est nécessaire.', 'assetsign'),
         $count < 1 || $count > $max                => sprintf(__('Indiquez une durée de 1 à %d jours.', 'assetsign'), $max),
         $text === null                             => sprintf(__('Écrivez un justificatif, de %d caractères au plus.', 'assetsign'), self::MAX_TEXT),
         default                                    => '',
      };
      if ($error !== '') {
         return $error;
      }
      $now = time();
      $end = date('Y-m-d H:i:s', (int) strtotime("+$count days", $now));
      $DB->insert(self::TABLE, [
         'itemtype'          => $target::class,
         'items_id'          => $target->getID(),
         self::PROFILE_FIELD => $profileId,
         'justification'     => $text,
         'days'              => $count,
         'date_begin'        => date('Y-m-d H:i:s', $now),
         'date_end'          => $end,
         'users_id'          => (int) Session::getLoginUserID(),
      ]);
      self::log($target, sprintf(
         __('Dérogation au profil de dotation %1$s accordée, durée en jours : %2$d, date limite : %3$s', 'assetsign'),
         $row['profile'],
         $count,
         Html::convDateTime($end)
      ));

      return '';
   }

   /**
    * Retire une dérogation avant son terme. L'appelant a vérifié canGrant() sur la personne ou le lieu.
    *
    * @param array<string, mixed> $exemption ligne lue par find()
    * @return string raison du refus, vide si la dérogation est retirée
    */
   public static function withdraw(CommonDBTM $target, array $exemption, mixed $reason): string {
      $profile = self::readProfile((int) $exemption[self::PROFILE_FIELD]);
      $text = self::cleanText($reason);
      if ($profile === null || $exemption['itemtype'] !== $target::class || (int) $exemption['items_id'] !== $target->getID()) {
         return __('Cette dérogation concerne un profil que vous ne voyez pas.', 'assetsign');
      }
      if ($text === null) {
         return sprintf(__('Écrivez la raison du retrait, en %d caractères au plus.', 'assetsign'), self::MAX_TEXT);
      }
      if (self::end(['id' => (int) $exemption['id']], $text) === 0) {
         return __('Cette dérogation est déjà terminée.', 'assetsign');
      }
      self::log($target, sprintf(__('Dérogation au profil de dotation %s retirée avant sa date limite', 'assetsign'), $profile['name']));

      return '';
   }

   /** @return string|null texte sans espaces autour, null s'il est vide ou trop long */
   private static function cleanText(mixed $text): ?string {
      // Un navigateur envoie deux caractères par saut de ligne, mais n'en compte qu'un.
      $text = is_string($text) ? trim(str_replace("\r\n", "\n", $text)) : '';

      return $text !== '' && mb_strlen($text) <= self::MAX_TEXT ? $text : null;
   }

   /**
    * Termine les dérogations en cours qui répondent à ces critères.
    *
    * @param array<string, mixed> $where
    * @return int nombre de dérogations terminées
    */
   private static function end(array $where, ?string $reason): int {
      global $DB;

      $DB->update(self::TABLE, [
         'date_revoked'     => date('Y-m-d H:i:s'),
         'users_id_revoked' => (int) Session::getLoginUserID(),
         'revoke_reason'    => $reason,
      ], $where + self::runningCriteria());

      return $DB->affectedRows();
   }

   /** Historique GLPI de la fiche : sans le justificatif, que tout lecteur de la fiche n'a pas à connaître. */
   private static function log(CommonDBTM $target, string $message): void {
      Log::history($target->getID(), $target::class, ['0', '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   // --------------------------------------------------------------------------------- Cycle de vie

   /** Le profil d'une personne ou d'un lieu change : ses dérogations en cours se terminent. */
   public static function onProfileChange(CommonDBTM $target): void {
      self::end(['itemtype' => $target::class, 'items_id' => $target->getID()], null);
   }

   /** Profil supprimé, remplacé ou non : la dérogation valait pour lui seul. L'historique reste. */
   public static function onProfilePurge(int $profileId): void {
      global $DB;

      $where = [self::PROFILE_FIELD => $profileId];
      self::end($where, null);
      $DB->update(self::TABLE, [self::PROFILE_FIELD => 0], $where);
   }

   /** Suppression définitive d'une personne ou d'un lieu ; un compte supprimé n'est plus cité comme auteur. */
   public static function onTargetPurge(CommonDBTM $target): void {
      global $DB;

      $DB->delete(self::TABLE, ['itemtype' => $target::class, 'items_id' => $target->getID()]);
      if ($target instanceof User) {
         foreach (['users_id', 'users_id_revoked'] as $field) {
            $DB->update(self::TABLE, [$field => 0], [$field => $target->getID()]);
         }
      }
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `' . self::PROFILE_FIELD . '` int unsigned NOT NULL DEFAULT 0,
                `justification` text,
                `days` int unsigned NOT NULL DEFAULT 0,
                `date_begin` timestamp NULL DEFAULT NULL,
                `date_end` timestamp NULL DEFAULT NULL,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_revoked` timestamp NULL DEFAULT NULL,
                `users_id_revoked` int unsigned NOT NULL DEFAULT 0,
                `revoke_reason` text,
                PRIMARY KEY (`id`),
                KEY `item` (`itemtype`, `items_id`),
                KEY `' . self::PROFILE_FIELD . '` (`' . self::PROFILE_FIELD . '`),
                KEY `date_end` (`date_end`),
                KEY `users_id` (`users_id`),
                KEY `users_id_revoked` (`users_id_revoked`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
