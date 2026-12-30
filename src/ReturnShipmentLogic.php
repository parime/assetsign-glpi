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
 * Issue #323 : règles du retour à distance, sans base ni session : lien de suivi construit par
 * modèle (jamais un appel au transporteur), numéro de suivi nettoyé, étapes de relance.
 */
final class ReturnShipmentLogic
{
   /** Emplacement du numéro de suivi dans le modèle d'adresse. */
   public const TRACKING_PLACEHOLDER = '{tracking}';

   public const TEXT_MAX_LENGTH = 100;

   /**
    * Modèle d'adresse de suivi : https obligatoire, un serveur nommé, sans identifiants, le numéro
    * placé après le nom du serveur. Chaîne vide si le modèle n'est pas valable.
    */
   public static function sanitizeUrlTemplate(string $template): string {
      $template = trim($template);
      if (strlen($template) > 255 || preg_match('/[\s"\'<>\\\\[:cntrl:]]/', $template) === 1) {
         return '';
      }
      $marker = 'TRACKINGNUMBER';
      $parts = parse_url(str_replace(self::TRACKING_PLACEHOLDER, $marker, $template));
      if (!is_array($parts)
         || strtolower($parts['scheme'] ?? '') !== 'https'
         || preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $parts['host'] ?? '') !== 1
         || str_contains($parts['host'], $marker)
         || isset($parts['user'])
         || isset($parts['pass'])
         || !str_contains($template, self::TRACKING_PLACEHOLDER)
      ) {
         return '';
      }

      return $template;
   }

   /** Lien de suivi, vide sans numéro ou sans modèle valable. Le numéro est encodé. */
   public static function trackingUrl(string $template, string $number): string {
      $template = self::sanitizeUrlTemplate($template);

      return $template === '' || $number === ''
         ? ''
         : str_replace(self::TRACKING_PLACEHOLDER, rawurlencode($number), $template);
   }

   /** Transporteur ou numéro de suivi saisi : une ligne, sans caractère de contrôle. */
   public static function cleanText(string $text): string {
      $text = (string) preg_replace('/[[:cntrl:]]+/u', ' ', $text);

      return mb_substr(trim($text), 0, self::TEXT_MAX_LENGTH);
   }

   /** Date AAAA-MM-JJ existante, null sinon. */
   public static function date(string $value): ?string {
      return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
         ? $value
         : null;
   }

   /**
    * Délais de relance : jours après la date d'envoi attendue, croissants, sans doublon.
    *
    * @return list<int>
    */
   public static function delays(string $value): array {
      $days = array_filter(
         array_map('trim', explode(',', $value)),
         static fn (string $day): bool => preg_match('/^\d{1,3}$/', $day) === 1
      );
      $days = array_values(array_unique(array_map('intval', $days)));
      sort($days);

      return array_slice($days, 0, 10);
   }

   /** Jours pleins entre une date (jour seul) et aujourd'hui, négatif si elle est à venir. */
   public static function daysSince(string $date, string $today): int {
      $from = new \DateTimeImmutable(substr($date, 0, 10));

      return (int) $from->diff(new \DateTimeImmutable($today))->format('%r%a');
   }

   /**
    * Nombre d'étapes de relance atteintes. Une tâche planifiée arrêtée plusieurs jours rattrape en
    * une seule relance : l'appelant enregistre ce nombre, pas un de plus.
    *
    * @param list<int> $delays
    */
   public static function reachedSteps(string $expected, array $delays, string $today): int {
      $late = self::daysSince($expected, $today);

      return count(array_filter($delays, static fn (int $day): bool => $late >= $day));
   }
}
