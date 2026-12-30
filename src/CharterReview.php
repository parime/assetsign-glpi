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

use Notification_NotificationTemplate;
use NotificationEvent;
use UserEmail;

/**
 * Issue #590 : responsable d'une charte et date de sa prochaine révision. Le responsable est prévenu
 * deux fois au plus : à l'approche de la date, puis quand elle est dépassée. Une nouvelle date ou un
 * nouveau responsable réarme les rappels. Le texte de la charte n'est jamais modifié.
 */
final class CharterReview
{
   /** Nombre de jours avant la date à partir duquel la charte est « à réviser bientôt ». */
   public const SOON_DAYS = 30;

   public const STATE_NONE = 'none';
   public const STATE_OK   = 'ok';
   public const STATE_SOON = 'soon';
   public const STATE_LATE = 'late';

   /** Dernier rappel envoyé (colonne review_alert) : 0 aucun, puis approche, puis dépassement. */
   private const LEVELS = [self::STATE_SOON => 1, self::STATE_LATE => 2];

   /** Colonnes de la charte. */
   public const FIELDS = ['users_id_manager', 'next_review_date', 'review_alert'];

   public const MANAGER_OK         = 'ok';
   public const MANAGER_NONE       = 'none';
   public const MANAGER_NO_ACCESS  = 'no_access';
   public const MANAGER_NO_ADDRESS = 'no_address';

   /** La date prévue est incluse : la charte n'est en retard que le lendemain. */
   public static function state(?string $date, int $now): string {
      if ($date === null || $date === '') {
         return self::STATE_NONE;
      }
      if ($date < date('Y-m-d', $now)) {
         return self::STATE_LATE;
      }

      return $date <= self::soonLimit($now) ? self::STATE_SOON : self::STATE_OK;
   }

   private static function soonLimit(int $now): string {
      return date('Y-m-d', (int) strtotime('+' . self::SOON_DAYS . ' days', $now));
   }

   /**
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   public static function normalizeInput(array $input): array {
      // Suivi interne des rappels : jamais saisi.
      unset($input['review_alert']);
      if (array_key_exists('users_id_manager', $input)) {
         $input['users_id_manager'] = max(0, (int) $input['users_id_manager']);
      }
      if (array_key_exists('next_review_date', $input)) {
         $date = trim((string) $input['next_review_date']);
         $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
         if ($date === '' || $date === 'NULL') {
            $input['next_review_date'] = 'NULL';
         } else if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            // Date impossible : la date enregistrée est gardée.
            unset($input['next_review_date']);
         }
      }

      return $input;
   }

   /**
    * Une nouvelle date ou un nouveau responsable : les rappels déjà envoyés ne comptent plus.
    *
    * @param array<string, mixed> $input  saisie normalisée
    * @param array<string, mixed> $fields charte enregistrée
    */
   public static function mustRearm(array $input, array $fields): bool {
      $date = $input['next_review_date'] ?? $fields['next_review_date'] ?? '';

      return (int) ($input['users_id_manager'] ?? $fields['users_id_manager'] ?? 0) !== (int) ($fields['users_id_manager'] ?? 0)
         || ($date === 'NULL' ? '' : (string) $date) !== (string) ($fields['next_review_date'] ?? '');
   }

   /**
    * Le responsable peut-il recevoir les rappels ? Compte actif, habilité dans l'entité de la charte
    * (vérifié à chaque fois, pas seulement au choix), avec une adresse e-mail.
    *
    * @param array<string, mixed> $fields
    */
   public static function managerState(array $fields): string {
      $usersId = (int) ($fields['users_id_manager'] ?? 0);

      return match (true) {
         $usersId <= 0 => self::MANAGER_NONE,
         !Campaign::isEligibleManager($usersId, (int) $fields['entities_id'], !empty($fields['is_recursive'])) => self::MANAGER_NO_ACCESS,
         (string) UserEmail::getDefaultForUser($usersId) === '' => self::MANAGER_NO_ADDRESS,
         default => self::MANAGER_OK,
      };
   }

   /**
    * Responsable et prochaine révision d'une charte, pour l'écran.
    *
    * @param array<string, mixed> $fields
    * @return array{manager: string, manager_state: string, date: string, state: string}
    */
   public static function display(array $fields): array {
      $usersId = (int) ($fields['users_id_manager'] ?? 0);
      $date = (string) ($fields['next_review_date'] ?? '');

      return [
         'manager'       => $usersId > 0 ? (string) getUserName($usersId) : '',
         'manager_state' => self::managerState($fields),
         'date'          => $date,
         'state'         => self::state($date, time()),
      ];
   }

   /**
    * Rappels aux responsables des chartes actives. Un responsable qui ne peut pas être prévenu ne
    * compte pas comme prévenu : son rappel part dès que c'est possible.
    *
    * @return int nombre de rappels envoyés
    */
   public static function sendReminders(): int {
      global $CFG_GLPI, $DB;

      // Notifications désactivées dans GLPI : rien ne partirait, les rappels restent à envoyer.
      if (empty($CFG_GLPI['use_notifications']) || !Notification_NotificationTemplate::hasActiveMode()) {
         return 0;
      }
      $now = time();
      $count = 0;
      foreach ($DB->request([
         'FROM'  => Charter::getTable(),
         'WHERE' => [
            'is_active'        => 1,
            // Issue #558 : les conditions particulières n'ont pas de responsable.
            'target_itemtype'  => '',
            'users_id_manager' => ['>', 0],
            'next_review_date' => ['<=', self::soonLimit($now)],
         ],
      ]) as $row) {
         $state = self::state($row['next_review_date'], $now);
         $level = self::LEVELS[$state] ?? 0;
         $charter = new Charter();
         if ($level <= (int) $row['review_alert']
            || self::managerState($row) !== self::MANAGER_OK
            || !$charter->getFromDB((int) $row['id'])
         ) {
            continue;
         }
         NotificationEvent::raiseEvent(
            $state === self::STATE_LATE ? NotificationTargetCharter::EVENT_LATE : NotificationTargetCharter::EVENT_SOON,
            $charter
         );
         $DB->update(Charter::getTable(), ['review_alert' => $level], ['id' => $row['id']]);
         $count++;
      }

      return $count;
   }
}
