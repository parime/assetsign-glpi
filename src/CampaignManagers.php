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

use Log;
use Migration;
use User;

/**
 * Issue #696 : responsables d'une campagne, une ligne par personne. Chacun a les mêmes possibilités que
 * l'unique responsable d'avant (Campaign::canBeFollowedBy()) : suivre la campagne en libre-service, en
 * changer la liste des personnes, la clôturer.
 *
 * Un compte désactivé, supprimé ou sans habilitation reste dans la liste, sans aucun accès, jusqu'à ce qu'on
 * le retire ; un compte supprimé définitivement en sort.
 */
final class CampaignManagers
{
   public const TABLE = 'glpi_plugin_assetsign_campaignmanagers';

   /** Champ des formulaires, du filtre de la liste et de l'API ; colonne des campagnes jusqu'à cette table. */
   public const INPUT = 'users_id_manager';

   /**
    * Personnes choisies : une seule (API, ancien format), une liste, ou rien.
    *
    * @return list<int>
    */
   public static function fromInput(mixed $value): array {
      $ids = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, is_array($value) ? $value : [$value]);

      return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
   }

   /** @return list<int> dans l'ordre de leur nomination */
   public static function of(int $campaignsId): array {
      return self::ofAll([$campaignsId])[$campaignsId] ?? [];
   }

   /**
    * @param list<int> $campaignsIds
    * @return array<int, list<int>> responsables par campagne ; une campagne sans responsable est absente
    */
   public static function ofAll(array $campaignsIds): array {
      global $DB;

      $managers = [];
      if ($campaignsIds !== []) {
         foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_assetsign_campaigns_id' => $campaignsIds], 'ORDER' => 'id']) as $row) {
            $managers[(int) $row['plugin_assetsign_campaigns_id']][] = (int) $row['users_id'];
         }
      }

      return $managers;
   }

   /**
    * @param list<int> $usersIds
    * @return list<string>
    */
   public static function names(array $usersIds): array {
      return array_map(static fn (int $usersId): string => (string) getUserName($usersId), $usersIds);
   }

   /**
    * Responsables qui n'ont plus accès à la campagne : compte désactivé, supprimé ou sans habilitation.
    *
    * @return list<int>
    */
   public static function withoutAccess(Campaign $campaign): array {
      return self::notEligible(self::of($campaign->getID()), (int) $campaign->fields['entities_id'], !empty($campaign->fields['is_recursive']));
   }

   /**
    * @param list<int> $usersIds
    * @throws \RuntimeException une de ces personnes est hors du périmètre de la campagne
    */
   public static function assertEligible(array $usersIds, int $entitiesId, bool $isRecursive): void {
      $refused = self::notEligible($usersIds, $entitiesId, $isRecursive);
      if ($refused !== []) {
         throw new \RuntimeException(sprintf(
            __('Ne peut pas être responsable : %s. Le compte doit être actif et habilité dans l\'entité de la campagne.', 'assetsign'),
            implode(', ', self::names($refused))
         ));
      }
   }

   /**
    * @param list<int> $usersIds
    * @return list<int>
    */
   private static function notEligible(array $usersIds, int $entitiesId, bool $isRecursive): array {
      return array_values(array_filter($usersIds, static fn (int $usersId): bool => !Campaign::isEligibleManager($usersId, $entitiesId, $isRecursive)));
   }

   /**
    * Remplace les responsables d'une campagne. À appeler après les contrôles ; une ligne d'historique si la
    * liste a changé.
    *
    * @param list<int> $usersIds
    */
   public static function replace(int $campaignsId, array $usersIds, bool $history = true): void {
      global $DB;

      $before = self::of($campaignsId);
      $added = array_values(array_diff($usersIds, $before));
      $removed = array_values(array_diff($before, $usersIds));
      if ($removed !== []) {
         $DB->delete(self::TABLE, ['plugin_assetsign_campaigns_id' => $campaignsId, 'users_id' => $removed]);
      }
      foreach ($added as $usersId) {
         // Deux enregistrements en même temps : une seule ligne par personne.
         $DB->updateOrInsert(self::TABLE, ['users_id' => $usersId], ['plugin_assetsign_campaigns_id' => $campaignsId, 'users_id' => $usersId]);
      }
      if ($history && $added !== []) {
         self::log($campaignsId, __('Responsable ajouté : %s', 'assetsign'), $added);
      }
      if ($history && $removed !== []) {
         self::log($campaignsId, __('Responsable retiré : %s', 'assetsign'), $removed);
      }
   }

   /** @param list<int> $usersIds */
   private static function log(int $campaignsId, string $format, array $usersIds): void {
      foreach (self::names($usersIds) as $name) {
         // Une ligne d'historique GLPI contient 255 caractères au plus.
         Log::history($campaignsId, Campaign::class, ['0', '', sprintf($format, mb_strimwidth($name, 0, 180, '…'))], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
      }
   }

   /** Campagne supprimée. */
   public static function clear(int $campaignsId): void {
      global $DB;

      $DB->delete(self::TABLE, ['plugin_assetsign_campaigns_id' => $campaignsId]);
   }

   /** Compte supprimé définitivement de GLPI. */
   public static function onUserPurge(User $user): void {
      global $DB;

      $DB->delete(self::TABLE, ['users_id' => $user->getID()]);
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::TABLE;
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `plugin_assetsign_campaigns_id` int unsigned NOT NULL DEFAULT 0,
               `users_id` int unsigned NOT NULL DEFAULT 0,
               PRIMARY KEY (`id`),
               UNIQUE KEY `unicity` (`plugin_assetsign_campaigns_id`, `users_id`),
               KEY `users_id` (`users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
      self::migrateColumn($migration, Campaign::getTable());
   }

   /**
    * L'unique responsable d'avant devient le premier de la liste, puis sa colonne est retirée. Interrompue, la
    * reprise se rejoue sans rien perdre ni doubler.
    */
   private static function migrateColumn(Migration $migration, string $campaigns): void {
      global $DB;

      if (!$DB->fieldExists($campaigns, self::INPUT, false)) {
         return;
      }
      foreach ($DB->request(['SELECT' => ['id', self::INPUT], 'FROM' => $campaigns, 'WHERE' => [self::INPUT => ['>', 0]]]) as $row) {
         self::replace((int) $row['id'], [(int) $row[self::INPUT]], false);
      }
      $migration->dropKey($campaigns, self::INPUT);
      $migration->dropField($campaigns, self::INPUT);
      $migration->migrationOneTable($campaigns);
   }
}
