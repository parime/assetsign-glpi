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

use CronTask;
use Migration;

/**
 * Issue #633 : invitations et relances d'une campagne, envoyées par lots. La page qui lance n'en traite
 * que pendant quelques secondes ; la tâche automatique assetsignCampaignQueue, ou la page de la campagne
 * si elle reste ouverte, traite la suite.
 *
 * Sans doublon : une ligne par personne et par type d'envoi (clé unique), réservée et traitée dans une
 * même transaction. Un arrêt en cours de route annule l'envoi de la personne en cours et la laisse à
 * faire. Une seule exécution à la fois ; sans ce verrou, la réservation suffirait à éviter un doublon.
 */
final class CampaignQueue
{
   public const KIND_INVITE = 0;
   public const KIND_REMIND = 1;

   /** Durée d'un lot, en secondes, dans la page qui lance puis à chaque pas de la page de suivi. */
   public const SECONDS_REQUEST = 8.0;
   public const SECONDS_STEP = 4.0;

   /** Une personne dont l'envoi échoue est laissée de côté après ce nombre d'essais. */
   public const MAX_ATTEMPTS = 3;

   private const CHUNK = 50;

   /** Une seule exécution à la fois : deux en même temps s'attendraient à chaque personne. */
   private const LOCK = 'assetsign_campaignqueue';

   public static function getTable(): string {
       return 'glpi_plugin_assetsign_campaignqueues';
   }

   /**
    * Ajoute des personnes à traiter. À appeler dans une transaction si la campagne vient d'être créée.
    *
    * @param list<int> $usersIds
    * @return int nombre de personnes ajoutées ; 0 si un envoi du même type est déjà en cours
    */
   public static function add(int $campaignsId, int $kind, array $usersIds): int {
       global $DB;

       $DB->beginTransaction();
      try {
          // Verrou sur la campagne : deux clics en même temps passent l'un après l'autre.
          $DB->update(Campaign::getTable(), ['date_mod' => date('Y-m-d H:i:s')], ['id' => $campaignsId]);
          $key = ['plugin_assetsign_campaigns_id' => $campaignsId, 'kind' => $kind];
          $count = 0;
         if (self::remaining($campaignsId, $kind) === 0) {
             $DB->delete(self::getTable(), $key);
             $now = date('Y-m-d H:i:s');
            foreach (array_unique($usersIds) as $usersId) {
                $DB->insert(self::getTable(), $key + ['users_id' => $usersId, 'date_creation' => $now]);
                $count++;
            }
         }
          $DB->commit();
      } catch (\Throwable $e) {
          $DB->rollBack();
          throw $e;
      }
       return $count;
   }

   /** Personnes qui restent à traiter, sans compter celles laissées de côté après plusieurs échecs. */
   public static function remaining(int $campaignsId, int $kind): int {
       return countElementsInTable(self::getTable(), self::todo() + ['plugin_assetsign_campaigns_id' => $campaignsId, 'kind' => $kind]);
   }

   /** @return array<string, mixed> */
   private static function todo(): array {
       return ['date_done' => null, 'attempts' => ['<', self::MAX_ATTEMPTS]];
   }

   /**
    * Avancement des envois d'une campagne, un élément par type d'envoi en cours ou en échec.
    *
    * @return list<array{kind: int, total: int, done: int, failed: int, remaining: int, percent: int}>
    */
   public static function progress(int $campaignsId): array {
       global $DB;

       $kinds = [];
      foreach ($DB->request([
              'SELECT' => ['kind', 'date_done', 'attempts'],
              'FROM'   => self::getTable(),
              'WHERE'  => ['plugin_assetsign_campaigns_id' => $campaignsId],
              'ORDER'  => 'kind',
          ]) as $row
      ) {
          $kind = (int) $row['kind'];
          $kinds[$kind] ??= ['kind' => $kind, 'total' => 0, 'done' => 0, 'failed' => 0, 'remaining' => 0, 'percent' => 0];
          $kinds[$kind]['total']++;
          $kinds[$kind][match (true) {
              $row['date_done'] !== null                    => 'done',
              (int) $row['attempts'] >= self::MAX_ATTEMPTS => 'failed',
              default                                       => 'remaining',
          }]++;
      }
       return array_map(
           static fn (array $kind): array => ['percent' => intdiv(100 * $kind['done'], $kind['total'])] + $kind,
           array_values($kinds)
       );
   }

   /**
    * Traite des personnes pendant au plus $seconds (au moins une), d'une campagne ou de toutes.
    *
    * @return int nombre d'envois faits ; 0 si une autre exécution est en cours
    */
   public static function run(float $seconds, int $campaignsId = 0): int {
       global $DB;

      if (!$DB->getLock(self::LOCK)) {
          return 0;
      }
      try {
          return self::runLocked($seconds, $campaignsId);
      } finally {
          $DB->releaseLock(self::LOCK);
      }
   }

   private static function runLocked(float $seconds, int $campaignsId): int {
       global $DB;

       $until = microtime(true) + $seconds;
       $where = self::todo() + ($campaignsId > 0 ? ['plugin_assetsign_campaigns_id' => $campaignsId] : []);
       $count = 0;
       $touched = [];
      do {
          $rows = iterator_to_array($DB->request(['FROM' => self::getTable(), 'WHERE' => $where, 'ORDER' => 'id', 'LIMIT' => self::CHUNK]), false);
         foreach ($rows as $row) {
             $touched[$row['plugin_assetsign_campaigns_id'] . ':' . $row['kind']] = [(int) $row['plugin_assetsign_campaigns_id'], (int) $row['kind']];
             $count += self::process($row) ? 1 : 0;
            if (microtime(true) >= $until) {
                break 2;
            }
         }
      } while ($rows !== []);

      foreach ($touched as [$id, $kind]) {
          self::forgetIfComplete($id, $kind);
      }
       return $count;
   }

   /** Tout est envoyé : les lignes ne servent plus. Celles en échec restent, pour être vues et retentées. */
   private static function forgetIfComplete(int $campaignsId, int $kind): void {
       global $DB;

       $key = ['plugin_assetsign_campaigns_id' => $campaignsId, 'kind' => $kind];
      if (countElementsInTable(self::getTable(), $key + ['date_done' => null]) === 0) {
          $DB->delete(self::getTable(), $key + ['NOT' => ['date_done' => null]]);
      }
   }

   /**
    * @param array<string, mixed> $row
    * @return bool un envoi a été fait
    */
   private static function process(array $row): bool {
       global $DB;

       $DB->beginTransaction();
      try {
          // Réservation : une autre exécution qui tient cette ligne nous fait attendre, puis ne nous laisse rien.
          $DB->update(self::getTable(), ['date_done' => date('Y-m-d H:i:s')], ['id' => $row['id']] + self::todo());
          $sent = $DB->affectedRows() === 1 && self::send($row);
          $DB->commit();
          return $sent;
      } catch (\Throwable $e) {
          $DB->rollBack();
          $DB->update(self::getTable(), ['attempts' => (int) $row['attempts'] + 1], ['id' => $row['id']]);
          \Glpi\Error\ErrorHandler::logCaughtException($e);
          return false;
      }
   }

   /**
    * L'envoi lui-même, avec les règles du moment : campagne ouverte, compte toujours actif et habilité,
    * personne pas encore invitée, ou toujours sans réponse et pas relancée entre-temps.
    *
    * @param array<string, mixed> $row
    */
   private static function send(array $row): bool {
       $campaign = new Campaign();
       $usersId = (int) $row['users_id'];
      if (!$campaign->getFromDB((int) $row['plugin_assetsign_campaigns_id']) || !$campaign->isOpen()) {
          return false;
      }
       $attestation = new Attestation();
       $isInvited = $attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]);
      if ((int) $row['kind'] === self::KIND_INVITE) {
          return !$isInvited
              && Campaign::isEligibleManager($usersId, (int) $campaign->fields['entities_id'], !empty($campaign->fields['is_recursive']))
              && $campaign->invite($usersId) !== null;
      }
      if (!$isInvited || !$attestation->isAnswerable() || (string) $attestation->fields['date_last_reminder'] > (string) $row['date_creation']) {
          return false;
      }
       $attestation->sendReminder();
       return true;
   }

   /** Remet dans la file les envois en échec d'une campagne. */
   public static function retry(int $campaignsId): void {
       global $DB;

       $DB->update(self::getTable(), ['attempts' => 0], ['plugin_assetsign_campaigns_id' => $campaignsId, 'date_done' => null]);
   }

   /** Campagne clôturée ou supprimée : plus rien à envoyer. */
   public static function clear(int $campaignsId): void {
       global $DB;

       $DB->delete(self::getTable(), ['plugin_assetsign_campaigns_id' => $campaignsId]);
   }

   /** La tâche automatique a tourné dans l'heure : la page peut être fermée sans arrêter les envois. */
   public static function isTaskRunning(): bool {
       $task = new CronTask();
       return $task->getFromDBbyName(Campaign::class, 'assetsignCampaignQueue')
           && (int) $task->fields['state'] !== CronTask::STATE_DISABLE
           && strtotime((string) $task->fields['lastrun']) > time() - HOUR_TIMESTAMP;
   }

   public static function install(Migration $migration): void {
       global $DB;

       $table = self::getTable();
      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_campaigns_id` int unsigned NOT NULL DEFAULT 0,
                `kind` tinyint NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `attempts` tinyint NOT NULL DEFAULT 0,
                `date_done` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_campaigns_id`, `kind`, `users_id`),
                KEY `users_id` (`users_id`),
                KEY `date_done` (`date_done`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
