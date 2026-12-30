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

/**
 * Issue #590 : signature et renouvellement propres à chaque charte informatique. Chaque réglage vaut
 * soit « réglage général » (GENERAL, valeur par défaut : la Configuration de l'entité décide, comme
 * avant), soit sa propre valeur.
 *
 * Avec le réglage général, une charte est suivie dans chaque entité dont la Configuration l'a activé.
 * Avec son propre réglage, elle est suivie une seule fois, dans son entité (et ses sous-entités si
 * elle les concerne).
 */
final class CharterSchedule
{
   public const GENERAL = -1;

   public const MODE_GENERAL = 'general';
   public const MODE_NEVER   = 'never';
   public const MODE_OWN     = 'own';

   public const RENEWAL_MAX  = 60;
   public const DEADLINE_MAX = 365;

   /** Colonnes de la charte. */
   public const FIELDS = ['renewal_months', 'deadline_days', 'resign_on_change'];

   /**
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   public static function normalizeInput(array $input): array {
      if (array_key_exists('renewal_mode', $input)) {
         $months = (int) ($input['renewal_months'] ?? 0);
         $input['renewal_months'] = match ($input['renewal_mode']) {
            self::MODE_NEVER => 0,
            // Durée oubliée : le réglage général plutôt qu'une durée inventée.
            self::MODE_OWN   => $months > 0 ? $months : self::GENERAL,
            default          => self::GENERAL,
         };
         unset($input['renewal_mode']);
      }
      if (array_key_exists('renewal_months', $input)) {
         $input['renewal_months'] = max(self::GENERAL, min(self::RENEWAL_MAX, (int) $input['renewal_months']));
      }
      if (array_key_exists('deadline_days', $input)) {
         $days = (int) $input['deadline_days'];
         $input['deadline_days'] = $days > 0 ? min(self::DEADLINE_MAX, $days) : self::GENERAL;
      }
      if (array_key_exists('resign_on_change', $input)) {
         $input['resign_on_change'] = in_array((string) $input['resign_on_change'], ['0', '1'], true)
            ? (int) $input['resign_on_change']
            : self::GENERAL;
      }

      return $input;
   }

   /** Valeur propre de la charte, ou GENERAL. */
   private static function own(?Charter $charter, string $field): int {
      return (int) ($charter?->fields[$field] ?? self::GENERAL);
   }

   /** Délai pour signer : celui de la charte, sinon celui de la Configuration de l'entité. */
   public static function deadlineDays(?Charter $charter, int $entitiesId): int {
      $own = self::own($charter, 'deadline_days');

      return $own > 0 ? $own : max(1, (int) (Config::getForEntity($entitiesId)->fields['charter_deadline_days'] ?? 30));
   }

   /**
    * Campagnes de renouvellement à examiner par la tâche planifiée.
    *
    * @return list<array{entities_id: int, charter: ?Charter, months: int, deadline_days: int, is_recursive: bool}>
    */
   public static function renewals(): array {
      return self::plan('renewal_months', 'charter_campaign_enabled');
   }

   /**
    * Chartes à faire signer de nouveau dès que leur texte ou leur révision change.
    *
    * @return list<array{entities_id: int, charter: ?Charter, months: int, deadline_days: int, is_recursive: bool}>
    */
   public static function resigns(): array {
      return self::plan('resign_on_change', 'charter_resign_on_change');
   }

   /** @return list<array{entities_id: int, charter: ?Charter, months: int, deadline_days: int, is_recursive: bool}> */
   private static function plan(string $field, string $generalSwitch): array {
      global $DB;

      $plan = [];
      foreach ($DB->request(['FROM' => Config::getTable(), 'WHERE' => [$generalSwitch => 1]]) as $config) {
         $entitiesId = (int) $config['entities_id'];
         foreach (self::chartersToFollow($entitiesId) as $charter) {
            if (self::own($charter, $field) === self::GENERAL) {
               $plan[] = self::row($entitiesId, $charter, (int) $config['charter_renewal_months'], true);
            }
         }
      }
      foreach ($DB->request([
         'FROM'  => Charter::getTable(),
         'WHERE' => ['is_active' => 1, 'target_itemtype' => '', $field => ['>', 0]],
         'ORDER' => 'id ASC',
      ]) as $fields) {
         $charter = new Charter();
         $charter->getFromResultSet($fields);
         $entitiesId = (int) $fields['entities_id'];
         if ($charter->isConfigured($entitiesId)) {
            $plan[] = self::row($entitiesId, $charter, (int) $fields['renewal_months'], !empty($fields['is_recursive']));
         }
      }

      return $plan;
   }

   /** @return array{entities_id: int, charter: ?Charter, months: int, deadline_days: int, is_recursive: bool} */
   private static function row(int $entitiesId, ?Charter $charter, int $months, bool $isRecursive): array {
      return [
         'entities_id'   => $entitiesId,
         'charter'       => $charter,
         'months'        => $months,
         'deadline_days' => self::deadlineDays($charter, $entitiesId),
         'is_recursive'  => $isRecursive,
      ];
   }

   /**
    * Issue #517 : chartes suivies par les tâches automatiques d'une entité : ses chartes actives
    * qui ont un contenu, sinon la charte historique sans fiche (null).
    *
    * @return list<Charter|null>
    */
   private static function chartersToFollow(int $entitiesId): array {
      $charters = array_values(array_filter(
         Charter::forEntity($entitiesId),
         static fn (Charter $charter): bool => $charter->isConfigured($entitiesId)
      ));

      return $charters !== [] ? $charters : [null];
   }

   /**
    * Ce que fait le réglage général pour cette charte, d'après les mêmes Configurations que la tâche
    * planifiée : celle de son entité d'abord, puis celles des sous-entités qu'elle concerne.
    *
    * @return array{renewal_months: int, deadline_days: int, resign_on_change: bool} renewal_months à 0 : aucun renouvellement
    */
   public static function generalFor(Charter $charter): array {
      global $DB;

      $entitiesId = (int) $charter->fields['entities_id'];
      $scope = empty($charter->fields['is_recursive']) ? [$entitiesId] : array_map('intval', array_values(getSonsOf('glpi_entities', $entitiesId)));
      $general = ['renewal_months' => 0, 'deadline_days' => self::deadlineDays(null, $entitiesId), 'resign_on_change' => false];
      foreach ($DB->request([
         'SELECT' => ['entities_id', 'charter_campaign_enabled', 'charter_renewal_months', 'charter_resign_on_change'],
         'FROM'   => Config::getTable(),
         'WHERE'  => ['entities_id' => $scope],
         'ORDER'  => 'entities_id ASC',
      ]) as $config) {
         $isOwnEntity = (int) $config['entities_id'] === $entitiesId;
         if (!empty($config['charter_campaign_enabled']) && ($isOwnEntity || $general['renewal_months'] === 0)) {
            $general['renewal_months'] = (int) $config['charter_renewal_months'];
         }
         $general['resign_on_change'] = $general['resign_on_change'] || !empty($config['charter_resign_on_change']);
      }

      return $general;
   }

   /**
    * Réglages d'une charte pour l'écran : choix fait et valeurs du réglage général.
    *
    * @return array{mode: string, months: int, deadline_days: int, resign: int, general: array{renewal_months: int, deadline_days: int, resign_on_change: bool}}
    */
   public static function formData(Charter $charter): array {
      $months = self::own($charter, 'renewal_months');

      return [
         'mode'          => match (true) {
            $months > 0   => self::MODE_OWN,
            $months === 0 => self::MODE_NEVER,
            default       => self::MODE_GENERAL,
         },
         'months'        => $months,
         'deadline_days' => self::own($charter, 'deadline_days'),
         'resign'        => self::own($charter, 'resign_on_change'),
         'general'       => self::generalFor($charter),
      ];
   }
}
