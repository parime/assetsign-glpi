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

/**
 * Issue #628 : met à jour le matériel listé pour les personnes d'une campagne qui n'ont pas répondu.
 * Une attestation signée, un écart signalé ou une personne ignorée ne changent jamais. L'aperçu dit qui
 * est concerné et ce qui change ; l'application est refusée si la situation a changé depuis.
 *
 * Droits : ceux de CampaignPeople, qui appelle cette classe. Un matériel que la personne connectée ne
 * peut pas lire dans GLPI est compté dans l'aperçu, jamais nommé.
 */
final class CampaignEquipment
{
   /** Personnes détaillées dans l'aperçu ; les suivantes sont seulement comptées. */
   private const PREVIEW_MAX = 200;

   public function __construct(private readonly Campaign $campaign) {
   }

   /** Une charte ou une confirmation de bureau ne liste aucun matériel. */
   public function isAvailable(): bool {
       return $this->campaign->isOpen() && !$this->campaign->isOnDemand() && $this->campaign->listsEquipment();
   }

   /**
    * Personnes en attente dont la liste n'est plus celle de l'inventaire.
    *
    * @return list<array{id: int, users_id: int, items: list<array<string, mixed>>, diff: array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>}}>
    * @throws \RuntimeException campagne close ou sans liste de matériel
    */
   public function plan(): array {
      if (!$this->isAvailable()) {
          throw new \RuntimeException(__('Le matériel ne se synchronise que sur une campagne ouverte d\'attestation de détention.', 'assetsign'));
      }
       $pending = array_filter(
           $this->campaign->getAttestations(),
           static fn (array $row): bool => (int) $row['status'] === CampaignLogic::ATTESTATION_PENDING
       );
       $current = AssignedItems::snapshotsByUser(
           array_map('intval', array_column($pending, 'users_id')),
           (int) $this->campaign->fields['entities_id']
       );
       $plan = [];
      foreach ($pending as $row) {
          $items = $current[(int) $row['users_id']] ?? [];
          $listed = json_decode((string) $row['items'], true);
          $diff = CampaignLogic::equipmentDiff(is_array($listed) ? array_values(array_filter($listed, 'is_array')) : [], $items);
         if ($diff['added'] !== [] || $diff['removed'] !== [] || $diff['changed'] !== []) {
             $plan[] = ['id' => (int) $row['id'], 'users_id' => (int) $row['users_id'], 'items' => $items, 'diff' => $diff];
         }
      }
       return $plan;
   }

   /** @param list<array<string, mixed>> $plan */
   public static function fingerprint(array $plan): string {
       return hash('sha256', (string) json_encode(array_map(
           static fn (array $person): array => [$person['id'], CampaignLogic::itemsFingerprint($person['items'])],
           $plan
       )));
   }

   /**
    * Aperçu prêt à afficher.
    *
    * @param bool $withNames noms du matériel (sinon, seulement les nombres : responsable en libre-service)
    * @return array{people: list<array{user: string, added: list<string>, removed: list<string>, changed: list<string>, hidden: int, is_empty: bool}>, count: int, pending: int, added: int, removed: int, changed: int, without: int, more: int, fingerprint: string}
    */
   public function preview(bool $withNames): array {
       $plan = $this->plan();
       $preview = [
           'people'      => [],
           'count'       => count($plan),
           'pending'     => $this->campaign->getStats()['pending'],
           'added'       => 0,
           'removed'     => 0,
           'changed'     => 0,
           'without'     => 0,
           'more'        => max(0, count($plan) - self::PREVIEW_MAX),
           'fingerprint' => self::fingerprint($plan),
       ];
       foreach ($plan as $index => $person) {
          $line = ['user' => (string) getUserName($person['users_id']), 'added' => [], 'removed' => [], 'changed' => [], 'hidden' => 0, 'is_empty' => $person['items'] === []];
          foreach ($person['diff'] as $kind => $items) {
             $preview[$kind] += count($items);
             foreach ($index < self::PREVIEW_MAX ? $items : [] as $item) {
                $label = $withNames ? self::readableLabel($item) : '';
                if ($label === '') {
                   $line['hidden']++;
                } else {
                   $line[$kind][] = $label;
                }
             }
          }
          $preview['without'] += $line['is_empty'] ? 1 : 0;
          if ($index < self::PREVIEW_MAX) {
             $preview['people'][] = $line;
          }
       }
       usort($preview['people'], static fn (array $a, array $b): int => strnatcasecmp($a['user'], $b['user']));
       return $preview;
   }

   /** Vide si la personne connectée ne peut pas lire ce matériel, ou s'il n'existe plus. */
   private static function readableLabel(array $item): string {
       $object = getItemForItemtype((string) ($item['itemtype'] ?? ''));
      if ($object === false || !$object->can((int) ($item['items_id'] ?? 0), READ)) {
          return '';
      }
       $serial = (string) ($item['serial'] ?? '');
       return trim(Assetsign::getItemtypeLabel($object->getType()) . ' ' . $item['name']) . ($serial !== '' ? ' (' . $serial . ')' : '');
   }

   /**
    * Applique l'aperçu. Une personne qui n'a plus aucun matériel géré n'a plus rien à attester : elle
    * passe dans les personnes ignorées, d'où elle peut être réintégrée.
    *
    * @return array{updated: list<int>, ignored: int} personnes dont la liste a changé, personnes ignorées
    * @throws \RuntimeException la situation a changé depuis l'aperçu
    */
   public function apply(string $fingerprint): array {
       global $DB;

       $plan = $this->plan();
      if (!hash_equals(self::fingerprint($plan), $fingerprint)) {
          throw new \RuntimeException(__('La liste a changé depuis l\'aperçu : vérifiez le nouvel aperçu avant d\'appliquer.', 'assetsign'));
      }
       $done = ['updated' => [], 'ignored' => 0];
       $people = new CampaignPeople($this->campaign);
       $DB->beginTransaction();
      try {
         foreach ($plan as $person) {
            if ($person['items'] === []) {
                $people->ignore($person['id'], __('Plus aucun matériel à attester', 'assetsign'));
                $done['ignored']++;
                continue;
            }
             // Le statut est vérifié par l'écriture elle-même : une signature reçue à l'instant n'est pas touchée.
             $now = date('Y-m-d H:i:s');
             $DB->update(
                 Attestation::getTable(),
                 ['items' => json_encode($person['items']), 'date_items' => $now, 'date_mod' => $now],
                 ['id' => $person['id'], 'status' => CampaignLogic::ATTESTATION_PENDING]
             );
            if ($DB->affectedRows() === 1) {
                $done['updated'][] = $person['users_id'];
                $this->log($person['users_id'], $person['diff']);
            }
         }
          $DB->commit();
      } catch (\Throwable $e) {
          $DB->rollBack();
          throw $e;
      }
       return $done;
   }

   /** @param array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>} $diff */
   private function log(int $usersId, array $diff): void {
       $message = sprintf(
           __('Matériel synchronisé : %1$s (%2$d ajouté(s), %3$d retiré(s), %4$d corrigé(s))', 'assetsign'),
           getUserName($usersId),
           count($diff['added']),
           count($diff['removed']),
           count($diff['changed'])
       );
       Log::history($this->campaign->getID(), Campaign::class, ['0', '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }
}
