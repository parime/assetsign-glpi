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
 * Issue #158 (attestation annuelle de détention) : règles pures, sans GLPI, des campagnes
 * d'attestation: statistiques de suivi, types d'écart, échéance. Testées sans base de données
 * (tests/CampaignLogicTest.php).
 */
final class CampaignLogic
{
   public const CAMPAIGN_OPEN   = 0;
   public const CAMPAIGN_CLOSED = 1;

   /** Attestation de détention du matériel (issue #158). */
   public const TYPE_HOLDING = 0;
   /** Signature de la charte informatique (issue #204). */
   public const TYPE_CHARTER = 1;
   /** Nouvelle version de conditions particulières (issue #558) : même parcours qu'une charte. */
   public const TYPE_TERMS = 2;
   /** Confirmation du bureau d'appartenance (issue #670) : une réponse datée, sans signature. */
   public const TYPE_OFFICE = 3;
   /** Campagnes où l'on signe un texte figé. */
   public const TEXT_TYPES = [self::TYPE_CHARTER, self::TYPE_TERMS];

   public const ATTESTATION_PENDING     = 0;
   public const ATTESTATION_CONFIRMED   = 1;
   public const ATTESTATION_DISCREPANCY = 2;
   /** Issue #587 : personne ignorée, avec justificatif : plus de relance ni de signature, réversible. */
   public const ATTESTATION_IGNORED     = 3;

   /** Issue #587 : comment la personne est entrée dans la campagne. */
   public const ORIGIN_LAUNCH   = 0;
   public const ORIGIN_MANUAL   = 1;
   public const ORIGIN_SYNC     = 2;
   /** Retirée par une synchronisation, puis réintégrée à la main : la synchronisation la conserve. */
   public const ORIGIN_RESTORED = 3;
   /** Personnes choisies à la main : jamais retirées par une synchronisation. */
   public const MANUAL_ORIGINS = [self::ORIGIN_MANUAL, self::ORIGIN_RESTORED];

   /** Issue #587 : périmètre d'origine d'une campagne de charte. */
   public const SCOPE_EVERYONE = 0;
   /** Limitée aux signataires d'une ancienne version (issue #224). */
   public const SCOPE_RESIGN   = 1;
   /** Lancée avant que ce choix soit enregistré : à vérifier dans l'aperçu. */
   public const SCOPE_UNKNOWN  = 2;
   /** Issue #605 : personnes choisies une par une dans la conformité globale de la charte. */
   public const SCOPE_SELECTION = 3;

   /** Matériel listé que la personne n'a plus. */
   public const GAP_MISSING = 'missing';
   /** Matériel détenu mais absent de la liste. */
   public const GAP_EXTRA = 'extra';
   /** Matériel listé que la personne ne reconnaît pas. */
   public const GAP_UNKNOWN = 'unknown';

   public const GAPS = [self::GAP_MISSING, self::GAP_EXTRA, self::GAP_UNKNOWN];

   /**
    * Issue #587 : les personnes ignorées sont comptées à part, hors du total et du taux de réponse.
    *
    * @param list<int> $statuses statut de chaque attestation de la campagne
    * @return array{total: int, confirmed: int, discrepancy: int, pending: int, responded: int, response_rate: int, ignored: int}
    */
   public static function stats(array $statuses): array {
       $counts = array_count_values($statuses);
       $confirmed = $counts[self::ATTESTATION_CONFIRMED] ?? 0;
       $discrepancy = $counts[self::ATTESTATION_DISCREPANCY] ?? 0;
       $ignored = $counts[self::ATTESTATION_IGNORED] ?? 0;
       $total = count($statuses) - $ignored;
       $responded = $confirmed + $discrepancy;

       return [
           'total'         => $total,
           'confirmed'     => $confirmed,
           'discrepancy'   => $discrepancy,
           'pending'       => $total - $responded,
           'responded'     => $responded,
           'response_rate' => $total === 0 ? 0 : (int) round(100 * $responded / $total),
           'ignored'       => $ignored,
       ];
   }

   /**
    * Issue #587 : ce qu'une synchronisation changerait. Une personne qui a répondu, ajoutée à la main
    * ou ignorée à la main n'est jamais touchée.
    *
    * @param array<int, array{status: int, origin: int, by_sync: bool}> $people personnes de la campagne, par identifiant
    * @param list<int> $inScope personnes du périmètre d'origine aujourd'hui
    * @param list<int> $candidates personnes du périmètre à qui la campagne s'adresse
    * @return array{add: list<int>, restore: list<int>, ignore: list<int>, kept_added: list<int>, kept_ignored: list<int>}
    */
   public static function syncPlan(array $people, array $inScope, array $candidates): array {
       $inScope = array_flip($inScope);
       $plan = [
           'add'          => array_values(array_filter($candidates, static fn (int $id): bool => !isset($people[$id]))),
           'restore'      => [],
           'ignore'       => [],
           'kept_added'   => [],
           'kept_ignored' => [],
       ];
       foreach ($people as $usersId => $person) {
          $key = match (true) {
              $person['status'] === self::ATTESTATION_IGNORED && !$person['by_sync'] => 'kept_ignored',
              $person['status'] === self::ATTESTATION_IGNORED                        => isset($inScope[$usersId]) ? 'restore' : null,
              in_array($person['origin'], self::MANUAL_ORIGINS, true)                => 'kept_added',
              $person['status'] === self::ATTESTATION_PENDING                        => isset($inScope[$usersId]) ? null : 'ignore',
              default                                                               => null,
          };
            if ($key !== null) {
                $plan[$key][] = $usersId;
            }
       }
       return $plan;
   }

   /** Issue #670 : suite donnée à une réponse sur le bureau d'appartenance. */
   public const OFFICE_PENDING   = 'pending';
   public const OFFICE_CONFIRMED = 'confirmed';
   public const OFFICE_TO_FIX    = 'to_fix';
   public const OFFICE_CORRECTED = 'corrected';

   /** Ordre d'affichage du suivi : ce qui demande une action, puis ce qui est attendu, puis ce qui est réglé. */
   private const OFFICE_ORDER = [self::OFFICE_TO_FIX => 0, self::OFFICE_PENDING => 1, self::OFFICE_CORRECTED => 2, self::OFFICE_CONFIRMED => 3];

   private const ATTESTATION_ORDER = [self::ATTESTATION_DISCREPANCY => 0, self::ATTESTATION_PENDING => 1, self::ATTESTATION_CONFIRMED => 2, self::ATTESTATION_IGNORED => 3];

   /**
    * Lignes du suivi à l'écran, celles à corriger d'abord ; à égalité, l'ordre reçu est gardé. Les exports
    * gardent l'ordre des invitations.
    *
    * @param list<array<string, mixed>> $lines Campaign::getReportLines()
    * @return list<array<string, mixed>>
    */
   public static function toHandleFirst(array $lines): array {
       $rank = static fn (array $line): int => isset($line['office']['state'])
          ? self::OFFICE_ORDER[$line['office']['state']]
          : self::ATTESTATION_ORDER[$line['status']] ?? 0;
       usort($lines, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

       return $lines;
   }

   /**
    * Issue #670 : où en est la réponse d'une personne, d'après le lieu de sa fiche aujourd'hui. Une
    * correction appliquée puis effacée (synchronisation de l'annuaire, par exemple) redevient à traiter.
    *
    * @param int $answered lieu de la fiche au moment de la réponse
    * @param int $proposed bureau proposé par la personne, 0 si elle n'en a pas proposé
    * @param int $current lieu de la fiche aujourd'hui
    * @param bool $isApplied la correction proposée a été appliquée depuis le suivi
    * @return array{state: string, is_changed: bool} is_changed : le lieu n'est plus celui sur lequel porte la réponse
    */
   public static function officeFollowUp(int $status, int $answered, int $proposed, int $current, bool $isApplied): array {
      if ($status === self::ATTESTATION_CONFIRMED) {
          return ['state' => self::OFFICE_CONFIRMED, 'is_changed' => $current !== $answered];
      }
      if ($status !== self::ATTESTATION_DISCREPANCY) {
          return ['state' => self::OFFICE_PENDING, 'is_changed' => false];
      }
      if ($current === $answered) {
          return ['state' => self::OFFICE_TO_FIX, 'is_changed' => false];
      }
       // Sans bureau proposé, tout changement de lieu fait à la main vaut correction.
       $isExpected = $proposed === 0 || $current === $proposed;
       return ['state' => $isExpected || $isApplied ? self::OFFICE_CORRECTED : self::OFFICE_TO_FIX, 'is_changed' => !$isExpected];
   }

   /** Ce que la personne lit et atteste pour chaque matériel : tout le reste peut changer sans elle. */
   private const ATTESTED_FIELDS = ['name', 'serial', 'otherserial'];

   /**
    * Issue #628 : ce qui sépare la liste figée d'une attestation du matériel actuel de la personne. Le
    * libellé du type ne compte pas (il dépend de la langue).
    *
    * @param list<array<string, mixed>> $listed
    * @param list<array<string, mixed>> $current
    * @return array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>}
    */
   public static function equipmentDiff(array $listed, array $current): array {
       $listed = self::itemsByKey($listed);
       $current = self::itemsByKey($current);
       $common = array_intersect_key($current, $listed);
       return [
           'added'   => array_values(array_diff_key($current, $listed)),
           'removed' => array_values(array_diff_key($listed, $current)),
           'changed' => array_values(array_filter(
               $common,
               static fn (array $item, string $key): bool => self::attested($item) !== self::attested($listed[$key]),
               ARRAY_FILTER_USE_BOTH
           )),
       ];
   }

   /**
    * @param list<array<string, mixed>> $items
    * @return array<string, array<string, mixed>>
    */
   private static function itemsByKey(array $items): array {
       $byKey = [];
      foreach ($items as $item) {
          $byKey[($item['itemtype'] ?? '') . ':' . ($item['items_id'] ?? 0)] = $item;
      }
       return $byKey;
   }

   /** @return list<string> */
   private static function attested(array $item): array {
       return array_map(static fn (string $field): string => (string) ($item[$field] ?? ''), self::ATTESTED_FIELDS);
   }

   /**
    * Empreinte de la liste montrée à la personne, valeurs d'achat affichées comprises : elle ne signe que
    * ce qu'elle a sous les yeux.
    *
    * @param list<array<string, mixed>> $items
    */
   public static function itemsFingerprint(array $items): string {
       return hash('sha256', (string) json_encode(array_map(
           static fn (array $item): array => [
               (string) ($item['itemtype'] ?? ''), (int) ($item['items_id'] ?? 0), ...self::attested($item),
               number_format((float) ($item['purchase_value'] ?? 0), 4, '.', ''),
           ],
           $items
       )));
   }

   /**
    * Types d'écart cochés, filtrés par liste blanche (jamais une valeur libre venue du formulaire).
    *
    * @param mixed $input
    * @return list<string>
    */
   public static function sanitizeGaps($input): array {
       return array_values(array_intersect(self::GAPS, is_array($input) ? $input : []));
   }

   /**
    * Échéance dépassée (la date limite est incluse : on peut encore répondre ce jour-là).
    */
   public static function isPastDeadline(?string $deadline, int $now): bool {
      if ($deadline === null || $deadline === '') {
          return false;
      }
       $end = strtotime($deadline . ' 23:59:59');

       return $end !== false && $now > $end;
   }

   /**
    * Issue #573 : le responsable d'une campagne ne peut la clôturer, depuis le libre-service, que si
    * la date limite est passée (elle est incluse : on peut encore répondre ce jour-là) ou si tout le
    * monde a répondu.
    */
   public static function managerCanClose(bool $isOpen, ?string $deadline, int $total, int $pending, int $now): bool {
       return $isOpen && (self::isPastDeadline($deadline, $now) || ($total > 0 && $pending === 0));
   }

   /**
    * Issue #204 : une nouvelle campagne de charte est due quand aucune n'a encore été lancée pour
    * l'entité, ou que la dernière date d'au moins $months mois.
    */
   public static function charterRenewalDue(?string $lastLaunch, int $months, int $now): bool {
      if ($lastLaunch === null || $lastLaunch === '') {
          return true;
      }
       $next = strtotime($lastLaunch . ' +' . max(1, $months) . ' months');

       return $next !== false && $now >= $next;
   }

   /**
    * Ticket des non-signataires de la charte : une seule fois, une fois l'échéance passée, et
    * seulement s'il reste des personnes sans réponse.
    */
   public static function charterTicketDue(?string $deadline, int $existingTicketId, int $pending, int $now): bool {
       return $existingTicketId === 0 && $pending > 0 && self::isPastDeadline($deadline, $now);
   }

   /**
    * Issue #224 : empreinte d'une version de la charte. Les espaces sont normalises : un simple
    * changement de mise en page de l'editeur ne cree pas une nouvelle version. Chaine vide si aucune
    * charte.
    */
   public static function charterHash(string $html): string {
       $normalized = trim((string) preg_replace('/\s+/u', ' ', $html));
       return $normalized === '' ? '' : hash('sha256', $normalized);
   }

   /**
    * Issue #517 : clé d'une version de charte, révision et empreinte du contenu : une nouvelle
    * révision ou un contenu modifié demandent une nouvelle signature. Chaîne vide sans contenu.
    */
   public static function versionKey(string $revision, string $hash): string {
       return $hash === '' ? '' : $revision . '|' . $hash;
   }

   /**
    * Issue #224 : personnes dont la derniere signature porte sur une autre version que la charte en
    * vigueur. Une personne qui n'a jamais signe n'en fait pas partie : la campagne habituelle la
    * concerne deja.
    *
    * @param array<int, string> $lastSignedHashByUser identifiant de la personne => empreinte signee
    * @return list<int>
    */
   public static function outdatedSigners(array $lastSignedHashByUser, string $currentHash): array {
      if ($currentHash === '') {
          return [];
      }
       $outdated = [];
      foreach ($lastSignedHashByUser as $usersId => $hash) {
         if ($hash !== '' && $hash !== $currentHash) {
             $outdated[] = (int) $usersId;
         }
      }
       sort($outdated);
       return $outdated;
   }
}
