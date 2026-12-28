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
 * Issue #374 : règles pures, sans GLPI, du calendrier des échéances (Deadline) : mois affiché,
 * grille du mois (semaines du lundi au dimanche), fin de garantie, tri, regroupement par jour et
 * filtres. Testées sans base de données (tests/DeadlineLogicTest.php).
 */
final class DeadlineLogic
{
   /** Retour de prêt prévu (Loan, champ `loan_until` de la feuille). */
   public const KIND_LOAN = 'loan';
   /** Lien de signature qui expire (Token, champ `date_expiration`). */
   public const KIND_LINK = 'link';
   /** Date limite d'une campagne d'attestation ouverte (Campaign, champ `date_deadline`). */
   public const KIND_CAMPAIGN = 'campaign';
   /** Date de départ d'un dossier de départ ouvert (Departure, champ `date_departure`). */
   public const KIND_DEPARTURE = 'departure';
   /** Date de fin d'un compte qui détient encore du matériel, sans départ préparé (Recovery). */
   public const KIND_ACCOUNT_END = 'account_end';
   /** Fin de garantie d'un matériel géré (fiche financière GLPI). */
   public const KIND_WARRANTY = 'warranty';

   /** Ordre d'affichage (légende, filtres, tri d'un même jour). */
   public const KINDS = [
      self::KIND_LOAN, self::KIND_LINK, self::KIND_CAMPAIGN, self::KIND_DEPARTURE,
      self::KIND_ACCOUNT_END, self::KIND_WARRANTY,
   ];

   /** Types dont une date passée signale un retard (la chose est encore à faire). */
   public const KINDS_WITH_DELAY = [self::KIND_LOAN, self::KIND_CAMPAIGN, self::KIND_DEPARTURE, self::KIND_ACCOUNT_END];

   /**
    * Icône Tabler et couleur Bootstrap de chaque type (pastilles de la grille et de la liste).
    *
    * @return array<string, array{icon: string, color: string}>
    */
   public static function styles(): array {
       return [
           self::KIND_LOAN        => ['icon' => 'ti ti-arrow-back-up', 'color' => 'info'],
           self::KIND_LINK        => ['icon' => 'ti ti-link', 'color' => 'warning'],
           self::KIND_CAMPAIGN    => ['icon' => 'ti ti-clipboard-check', 'color' => 'primary'],
           self::KIND_DEPARTURE   => ['icon' => 'ti ti-door-exit', 'color' => 'danger'],
           self::KIND_ACCOUNT_END => ['icon' => 'ti ti-package-import', 'color' => 'secondary'],
           self::KIND_WARRANTY    => ['icon' => 'ti ti-shield-check', 'color' => 'success'],
       ];
   }

   /**
    * Mois affiché (« AAAA-MM ») : celui demandé s'il est bien formé et raisonnable (de 1970 à
    * 2999), sinon le mois en cours.
    */
   public static function normalizeMonth(?string $requested, int $now): string {
      if ($requested !== null && preg_match('/^(\d{4})-(\d{2})$/', $requested, $m) === 1) {
          $year = (int) $m[1];
          $month = (int) $m[2];
         if ($year >= 1970 && $year <= 2999 && $month >= 1 && $month <= 12) {
             return sprintf('%04d-%02d', $year, $month);
         }
      }

       return date('Y-m', $now);
   }

   /**
    * Premier et dernier jour du mois (« AAAA-MM-JJ »).
    *
    * @return array{0: string, 1: string}
    */
   public static function monthBounds(string $month): array {
       $first = $month . '-01';

       return [$first, date('Y-m-t', (int) strtotime($first))];
   }

    /** Mois précédent ou suivant ($offset = -1 ou 1). */
   public static function shiftMonth(string $month, int $offset): string {
       return date('Y-m', (int) strtotime($month . '-01 ' . sprintf('%+d', $offset) . ' month'));
   }

   /**
    * Semaines du mois, du lundi au dimanche ; les jours des mois voisins complètent la première et
    * la dernière semaine (in_month = false).
    *
    * @return list<list<array{date: string, day: int, in_month: bool, is_today: bool}>>
    */
   public static function weeks(string $month, string $today): array {
       [$first, $last] = self::monthBounds($month);
       // Dates seules en UTC : un changement d'heure ne fait ni sauter ni doubler un jour.
       $utc = new \DateTimeZone('UTC');
       $start = new \DateTimeImmutable($first, $utc);
       // Lundi de la première semaine, dimanche de la dernière (format N : 1 = lundi, 7 = dimanche).
       $cursor = $start->modify('-' . ((int) $start->format('N') - 1) . ' days');
       $end = new \DateTimeImmutable($last, $utc);
       $end = $end->modify('+' . (7 - (int) $end->format('N')) . ' days');

       $weeks = [];
       $week = [];
      while ($cursor <= $end) {
          $date = $cursor->format('Y-m-d');
          $week[] = [
              'date'     => $date,
              'day'      => (int) $cursor->format('j'),
              'in_month' => substr($date, 0, 7) === $month,
              'is_today' => $date === $today,
          ];
          if (count($week) === 7) {
             $weeks[] = $week;
             $week = [];
          }
          $cursor = $cursor->modify('+1 day');
      }

       return $weeks;
   }

    /**
     * Fin de garantie d'une fiche financière GLPI : début de garantie plus sa durée en mois. Null
     * sans date de début, ou pour une durée nulle ou « à vie » (-1 dans GLPI).
     */
   public static function warrantyEnd(?string $warrantyDate, int $months): ?string {
      if ($warrantyDate === null || $warrantyDate === '' || $months <= 0) {
          return null;
      }
       $start = strtotime(substr($warrantyDate, 0, 10));

       return $start === false ? null : date('Y-m-d', (int) strtotime(date('Y-m-d', $start) . " +{$months} months"));
   }

    /** Une date (« AAAA-MM-JJ » ou date et heure) tombe-t-elle dans le mois ? */
   public static function inMonth(?string $date, string $month): bool {
       return $date !== null && strlen($date) >= 7 && substr($date, 0, 7) === $month;
   }

   /**
    * Échéances triées par date, puis par type (ordre de KINDS), puis par intitulé.
    *
    * @param list<array<string, mixed>> $events
    * @return list<array<string, mixed>>
    */
   public static function sort(array $events): array {
       $rank = array_flip(self::KINDS);
       usort($events, static fn (array $a, array $b): int => [(string) $a['date'], $rank[$a['kind']] ?? 99, (string) $a['title']]
           <=> [(string) $b['date'], $rank[$b['kind']] ?? 99, (string) $b['title']]);

       return $events;
   }

   /**
    * Filtres de la page : entités (null = toutes les entités actives), technicien (0 = tous ;
    * une échéance sans technicien est alors écartée) et types retenus (vide = tous).
    *
    * @param list<array<string, mixed>> $events
    * @param list<int>|null $entities
    * @param list<string> $kinds
    * @return list<array<string, mixed>>
    */
   public static function filter(array $events, ?array $entities, int $technician, array $kinds = []): array {
       return array_values(array_filter($events, static function (array $event) use ($entities, $technician, $kinds): bool {
         if ($entities !== null && !in_array((int) $event['entities_id'], $entities, true)) {
             return false;
         }
         if ($technician > 0 && (int) $event['users_id_tech'] !== $technician) {
             return false;
         }

           return $kinds === [] || in_array($event['kind'], $kinds, true);
       }));
   }

    /**
     * Types demandés dans l'adresse, réduits aux types connus (une valeur inconnue est ignorée).
     *
     * @param mixed $requested
     * @return list<string>
     */
   public static function normalizeKinds($requested): array {
      if (!is_array($requested)) {
          return [];
      }

       return array_values(array_intersect(self::KINDS, array_map('strval', array_filter($requested, 'is_scalar'))));
   }

   /**
    * Échéances par jour (« AAAA-MM-JJ » => liste), pour la grille.
    *
    * @param list<array<string, mixed>> $events
    * @return array<string, list<array<string, mixed>>>
    */
   public static function byDay(array $events): array {
       $days = [];
      foreach ($events as $event) {
          $days[substr((string) $event['date'], 0, 10)][] = $event;
      }

       return $days;
   }

   /**
    * Nombre d'échéances par type, dans l'ordre de KINDS (types absents à zéro).
    *
    * @param list<array<string, mixed>> $events
    * @return array<string, int>
    */
   public static function countByKind(array $events): array {
       $counts = array_fill_keys(self::KINDS, 0);
      foreach ($events as $event) {
         if (isset($counts[$event['kind']])) {
             $counts[$event['kind']]++;
         }
      }

       return $counts;
   }

   /**
    * Mois (« AAAA-MM ») couverts par une période, du premier au dernier jour inclus.
    *
    * @return list<string>
    */
   public static function monthsBetween(string $begin, string $end): array {
       $months = [];
       $month = substr($begin, 0, 7);
       $last = substr($end, 0, 7);
      while ($month <= $last) {
          $months[] = $month;
          $month = self::shiftMonth($month, 1);
      }

       return $months;
   }

   /**
    * Période interrogée pour le planning de GLPI (« AAAA-MM-JJ », bornes incluses). La vue liste
    * du planning demande parfois des années : la période est alors ramenée à trois mois à partir
    * d'aujourd'hui (ou de son début s'il est plus tard), comme le planning de GLPI qui n'y montre
    * que les événements à venir. La fin est exclusive dans le planning : un jour retiré.
    *
    * @return array{0: string, 1: string}
    */
   public static function planningRange(string $begin, string $end, string $today): array {
       $begin = substr($begin, 0, 10);
       $endTime = strtotime($end);
       $end = date('Y-m-d', ($endTime === false ? (int) strtotime($begin) : $endTime) - 1);
      if ((int) strtotime($end) - (int) strtotime($begin) > 93 * 86400) {
          $begin = max($begin, $today);
          $end = min($end, date('Y-m-d', (int) strtotime($begin . ' +3 months')));
      }

       return [$begin, max($begin, $end)];
   }

   /**
    * Identifiant numérique stable d'une échéance (type, fiche, date) pour le planning et l'iCal.
    *
    * @param array<string, mixed> $event
    */
   public static function eventId(array $event): int {
       return (int) sprintf('%u', crc32($event['kind'] . '|' . $event['url'] . '|' . $event['date']));
   }

    /** Échéance passée (avant aujourd'hui) : pastille « en retard » pour un retour de prêt, etc. */
   public static function isOverdue(string $date, string $today): bool {
       return substr($date, 0, 10) < $today;
   }
}
