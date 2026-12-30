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
 * Issue #514 : calcul des jours d'usage du materiel par service. Fonctions pures, sans base ni
 * session : l'ecran et l'export CSV passent par le meme calcul (cf. UsageReport::collect()).
 *
 * Regles (ecrites aussi dans la page) :
 * - le jour de remise compte, le jour de retour ne compte pas : un materiel rendu puis remis le meme
 *   jour n'est compte qu'une fois, un materiel remis et rendu le meme jour ne compte pas ;
 * - une remise a une autre personne met fin a la precedente, meme sans restitution signee ;
 * - une attribution en cours compte jusqu'a la fin de la periode, au plus tard aujourd'hui ;
 * - un changement de service partage les jours : le jour du changement compte pour le nouveau ;
 * - sans service connu, les jours sont comptes a part, jamais repartis.
 *
 * Toutes les dates sont des jours « AAAA-MM-JJ » ; une fin est exclue, sauf mention contraire.
 */
final class UsageReportLogic {

   /** Duree maximale d'une periode, en annees. */
   public const MAX_YEARS = 5;

   /** « group » d'une ligne dont le service vient d'un champ du compte, fige sur la fiche (issue #509). */
   public const FROM_ACCOUNT = -1;

   /** Remise : debut d'une detention. */
   public const EVENT_START = 'start';
   /** Restitution : fin de la detention de cette personne. */
   public const EVENT_RETURN = 'return';
   /** Don, vente, destruction, remplacement : fin de toute detention. */
   public const EVENT_EXIT = 'exit';

   /** @return array{from: string, to: string} mois precedent */
   public static function defaultPeriod(string $today): array {
      $first = new \DateTimeImmutable(substr($today, 0, 7) . '-01');

      return ['from' => $first->modify('-1 month')->format('Y-m-d'), 'to' => $first->modify('-1 day')->format('Y-m-d')];
   }

   /** @return array{from: string, to: string} trimestre civil precedent */
   public static function previousQuarter(string $today): array {
      $year = (int) substr($today, 0, 4);
      $quarter = intdiv((int) substr($today, 5, 2) - 1, 3);
      $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $quarter * 3 + 1));

      return ['from' => $first->modify('-3 months')->format('Y-m-d'), 'to' => $first->modify('-1 day')->format('Y-m-d')];
   }

   /**
    * Periode demandee, ou le mois precedent si elle est absente ou refusee.
    *
    * @return array{from: string, to: string, valid: bool} « valid » : faux si la demande etait incorrecte
    */
   public static function period(string $from, string $to, string $today): array {
      if ($from === '' && $to === '') {
         return self::defaultPeriod($today) + ['valid' => true];
      }
      if (!self::isDay($from) || !self::isDay($to) || $from > $to
         || $to >= (new \DateTimeImmutable($from))->modify('+' . self::MAX_YEARS . ' years')->format('Y-m-d')
      ) {
         return self::defaultPeriod($today) + ['valid' => false];
      }

      return ['from' => $from, 'to' => $to, 'valid' => true];
   }

   private static function isDay(string $value): bool {
      $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

      return $date !== false && $date->format('Y-m-d') === $value;
   }

   /** Lendemain du dernier jour compte : fin de la periode, au plus tard aujourd'hui compris. */
   public static function periodEnd(string $to, string $today): string {
      return self::nextDay(min($to, $today));
   }

   public static function nextDay(string $day): string {
      return (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
   }

   public static function previousDay(string $day): string {
      return (new \DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
   }

   /** Nombre de jours de $start (compris) a $end (exclu), 0 si l'intervalle est vide. */
   public static function days(string $start, string $end): int {
      $utc = new \DateTimeZone('UTC'); // jours de 24 heures, sans changement d'heure

      return $end <= $start ? 0 : (int) (new \DateTimeImmutable($start, $utc))->diff(new \DateTimeImmutable($end, $utc))->days;
   }

   /**
    * Detentions successives d'un materiel, d'apres ses fiches signees.
    *
    * @param list<array{sheet: int, day: string, event: string, users_id: int}> $events
    * @return list<array{sheet: int, users_id: int, start: string, end: ?string}> « end » : jour de
    *         retour (non compte), null si la detention est en cours
    */
   public static function holdings(array $events): array {
      // Meme jour : ordre de creation des fiches (la restitution d'une remise est creee apres elle).
      usort($events, static fn (array $a, array $b): int => [$a['day'], $a['sheet']] <=> [$b['day'], $b['sheet']]);

      $holdings = [];
      $open = null;
      foreach ($events as $event) {
         if ($event['event'] === self::EVENT_START) {
            if ($open !== null) {
               $holdings[$open]['end'] = $event['day'];
            }
            $holdings[] = ['sheet' => $event['sheet'], 'users_id' => $event['users_id'], 'start' => $event['day'], 'end' => null];
            $open = array_key_last($holdings);
            continue;
         }
         if ($open === null) {
            continue;
         }
         // Restitution d'une autre personne (passation signee dans le desordre) : le detenteur actuel
         // n'est pas concerne. Une fiche anonymisee n'a plus de personne : elle vaut pour l'actuel.
         $holder = $holdings[$open]['users_id'];
         if ($event['event'] === self::EVENT_RETURN && $event['users_id'] > 0 && $holder > 0 && $event['users_id'] !== $holder) {
            continue;
         }
         $holdings[$open]['end'] = $event['day'];
         $open = null;
      }

      return $holdings;
   }

   /**
    * Partage un intervalle selon les changements de service. Un service renseigne apres coup (aucun
    * auparavant) vaut aussi pour les jours precedents : ce n'est pas un changement.
    *
    * @param list<array{day: string, old: int, new: int}> $changes dans l'ordre chronologique
    * @param int $current service actuel, utilise sans changement connu
    * @return list<array{start: string, end: string, group: int}> « end » exclu
    */
   public static function splitByGroup(string $start, string $end, array $changes, int $current): array {
      // Plusieurs changements le meme jour comptent pour un seul : service du matin, service du soir.
      $byDay = [];
      foreach ($changes as $change) {
         $byDay[$change['day']] = ['old' => $byDay[$change['day']]['old'] ?? $change['old']] + $change;
      }
      $changes = array_values($byDay);

      $segments = [];
      $group = $changes === [] ? $current : ($changes[0]['old'] ?: $changes[0]['new']);
      $from = $start;
      foreach ($changes as $change) {
         if ($change['day'] >= $end) {
            break;
         }
         if ($change['day'] > $from) {
            $segments[] = ['start' => $from, 'end' => $change['day'], 'group' => $group];
            $from = $change['day'];
         }
         $group = $change['new'];
      }
      if ($from < $end) {
         $segments[] = ['start' => $from, 'end' => $end, 'group' => $group];
      }

      // Aller et retour le meme jour, ou changement sans effet : segments voisins du meme service reunis.
      $merged = [];
      foreach ($segments as $segment) {
         $last = array_key_last($merged);
         if ($last !== null && $merged[$last]['group'] === $segment['group']) {
            $merged[$last]['end'] = $segment['end'];
            continue;
         }
         $merged[] = $segment;
      }

      return $merged;
   }

   /**
    * Total par service, le plus grand nombre de jours d'abord, « Sans service » en dernier.
    *
    * @param list<array<string, mixed>> $rows lignes de UsageReport::collect()
    * @return list<array{group: int, service: string, days: int, items: int}>
    */
   public static function totals(array $rows): array {
      $totals = [];
      $items = [];
      foreach ($rows as $row) {
         $groupId = (int) $row['group'];
         $group = $groupId === self::FROM_ACCOUNT ? 'account:' . $row['service'] : $groupId;
         $totals[$group] ??= ['group' => $groupId, 'service' => (string) $row['service'], 'days' => 0, 'items' => 0];
         $totals[$group]['days'] += (int) $row['days'];
         $items[$group][$row['itemtype'] . ':' . $row['items_id']] = true;
      }
      foreach ($totals as $group => $total) {
         $totals[$group]['items'] = count($items[$group]);
      }
      usort($totals, static fn (array $a, array $b): int =>
         [$a['group'] === 0, $b['days'], $a['service']] <=> [$b['group'] === 0, $a['days'], $b['service']]);

      return $totals;
   }
}
