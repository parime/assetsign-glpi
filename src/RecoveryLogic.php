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
 * Issue #507 (ISO 27001 A.5.11, restitution des actifs) : règles pures, sans GLPI, de la vue
 * « Matériel à récupérer » (Recovery). L'état du compte est calculé à la volée depuis les champs
 * du cœur (`is_active`, `is_deleted`, `end_date` de glpi_users) : rien n'est stocké. Testées sans
 * base de données (tests/RecoveryLogicTest.php).
 */
final class RecoveryLogic
{
   public const STATE_DELETED  = 'deleted';
   public const STATE_DISABLED = 'disabled';
   public const STATE_ENDED    = 'ended';
   public const STATE_ENDING   = 'ending';

   /** Délai par défaut de la « fin proche », en jours. */
   public const DEFAULT_DAYS = 30;

   /** Délais proposés dans la vue. */
   public const DAY_CHOICES = [7, 15, 30, 60, 90];

   /** Du plus urgent au moins urgent : ordre d'affichage et état retenu quand plusieurs s'appliquent. */
   public const STATE_ORDER = [self::STATE_DELETED, self::STATE_DISABLED, self::STATE_ENDED, self::STATE_ENDING];

    /**
     * État du compte qui rend son matériel « à récupérer », null si le compte est actif sans date
     * de fin dans le délai. Supprimé l'emporte sur désactivé, qui l'emporte sur la date de fin.
     */
   public static function accountState(bool $isActive, bool $isDeleted, ?string $endDate, int $days, int $now): ?string {
      if ($isDeleted) {
          return self::STATE_DELETED;
      }
      if (!$isActive) {
          return self::STATE_DISABLED;
      }
       $end = ($endDate === null || $endDate === '') ? false : strtotime($endDate);
      if ($end === false) {
          return null;
      }
      if ($end < $now) {
          return self::STATE_ENDED;
      }

       return $end <= $now + max(0, $days) * 86400 ? self::STATE_ENDING : null;
   }

    /** Bornes du réglage par entité « Délai d'alerte avant la date de fin (jours) ». */
   public const SETTING_MIN_DAYS = 1;
   public const SETTING_MAX_DAYS = 365;

    /**
     * Délai affiché : celui choisi dans la page s'il fait partie des choix proposés, sinon celui du
     * réglage de l'entité ($default, ramené dans ses bornes). Rien n'est enregistré.
     */
   public static function normalizeDays(?int $requested, int $default = self::DEFAULT_DAYS): int {
      if ($requested !== null && in_array($requested, self::DAY_CHOICES, true)) {
          return $requested;
      }

       return self::clampSettingDays($default);
   }

    /** Réglage par entité ramené entre SETTING_MIN_DAYS et SETTING_MAX_DAYS (validation serveur). */
   public static function clampSettingDays(int $days): int {
       return max(self::SETTING_MIN_DAYS, min(self::SETTING_MAX_DAYS, $days));
   }

    /**
     * Choix proposés dans la page : les délais usuels plus celui du réglage de l'entité.
     *
     * @return list<int>
     */
   public static function dayChoices(int $setting): array {
       $choices = array_unique([...self::DAY_CHOICES, self::clampSettingDays($setting)]);
       sort($choices);

       return $choices;
   }

    /** Rang d'un état dans STATE_ORDER (tri des personnes, la plus urgente d'abord). */
   public static function stateRank(string $state): int {
       $rank = array_search($state, self::STATE_ORDER, true);

       return $rank === false ? count(self::STATE_ORDER) : $rank;
   }
}
