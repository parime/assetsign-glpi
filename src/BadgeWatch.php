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

use CommonDBTM;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Session;
use User;

/**
 * Issue #268 : badges à désactiver dans le système de contrôle d'accès. Rien n'est stocké : l'état de chaque
 * badge se déduit de sa déclaration de perte ou de vol, de ses feuilles de remise et de restitution, du
 * compte de la personne qui le détient et des dates de fin de ses accès. Une confirmation (BadgeRemoval)
 * le fait sortir de la liste.
 *
 * La liste ne contient que les badges que la personne connectée peut lire.
 */
final class BadgeWatch
{
   private const SIGNED = [...Assetsign::STATUSES_SIGNED, Assetsign::STATUS_COMPLETED_NO_SIGNATURE];

   /**
    * Règles pures : motifs de désactivation d'un badge, du plus urgent au moins urgent.
    *
    * @param array{
    *     holder: int, account_state: ?string, declared: ?int,
    *     handover: array{users_id: int, date: string, is_internal: bool}|null,
    *     return: array{users_id: int, is_missing: bool}|null,
    *     confirmed: list<array{users_id: int, date: string, is_full: bool}>,
    *     has_expired: bool
    * } $facts
    * @return array{reasons: list<int>, users_id: int} users_id : personne qui détient ou détenait le badge
    */
   public static function evaluate(array $facts): array {
      $holder = $facts['holder'];
      $handover = $facts['handover'];
      $return = $facts['return'];
      $settled = static function (int $usersId) use ($facts, $handover): bool {
         $since = $handover !== null && $handover['users_id'] === $usersId ? $handover['date'] : '';
         foreach ($facts['confirmed'] as $confirmation) {
            if ($confirmation['is_full'] && $confirmation['users_id'] === $usersId && $confirmation['date'] >= $since) {
               return true;
            }
         }

         return false;
      };

      $reasons = $facts['declared'] !== null ? [$facts['declared']] : [];
      $person = $holder > 0 ? $holder : (int) ($return['users_id'] ?? $handover['users_id'] ?? 0);
      if ($return !== null && in_array($holder, [0, $return['users_id']], true)) {
         if (!$settled($return['users_id'])) {
            $reasons[] = $return['is_missing'] ? BadgeRemoval::REASON_MISSING : BadgeRemoval::REASON_RETURNED;
         }
      } else if ($holder === 0 && $handover !== null && $handover['is_internal'] && !$settled($handover['users_id'])) {
         // Repris dans GLPI sans restitution signée. Une personne extérieure n'est jamais dans users_id.
         $reasons[] = BadgeRemoval::REASON_RETURNED;
      }
      if ($holder > 0 && $facts['account_state'] !== null && !$settled($holder)) {
         $reasons[] = BadgeRemoval::REASON_LEFT;
      }
      if ($facts['has_expired']) {
         $reasons[] = BadgeRemoval::REASON_EXPIRED;
      }
      sort($reasons);

      return ['reasons' => $reasons, 'users_id' => $person];
   }

   /**
    * État d'un badge.
    *
    * @return array{reasons: list<int>, reason_labels: list<string>, users_id: int, is_declared: bool, is_settled: bool}
    */
   public static function forItem(CommonDBTM $item): array {
      $usersId = (int) ($item->fields['users_id'] ?? 0);
      $user = new User();
      $account = $usersId > 0 && $user->getFromDB($usersId) ? $user->fields : [];
      $row = [
         'id'         => $item->getID(),
         'users_id'   => $usersId,
         'is_active'  => $account['is_active'] ?? null,
         'is_deleted' => $account['is_deleted'] ?? null,
         'end_date'   => $account['end_date'] ?? null,
      ];

      return self::states($item::class, [$row])[$item->getID()];
   }

   /**
    * @param list<array<string, mixed>> $rows badge (id, users_id) et compte de la personne (is_active, is_deleted, end_date)
    * @return array<int, array{reasons: list<int>, reason_labels: list<string>, users_id: int, is_declared: bool, is_settled: bool}>
    */
   private static function states(string $itemtype, array $rows): array {
      $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
      $accesses = BadgeAccess::activeFor($itemtype, $ids);
      $removals = BadgeRemoval::rowsFor($itemtype, $ids);
      $sheets = self::lastSheets($itemtype, $ids);
      $labels = BadgeRemoval::reasonLabels();
      $now = time();
      $states = [];
      foreach ($rows as $row) {
         $id = (int) $row['id'];
         $declared = null;
         $confirmed = [];
         foreach ($removals[$id] ?? [] as $removal) {
            if ($removal['date_removed'] === null) {
               $declared = (int) $removal['reason'];
            } else {
               $confirmed[] = [
                  'users_id' => (int) $removal['users_id'],
                  'date'     => (string) $removal['date_removed'],
                  'is_full'  => (int) $removal['reason'] !== BadgeRemoval::REASON_EXPIRED,
               ];
            }
         }
         $state = self::evaluate([
            'holder'        => (int) $row['users_id'],
            'account_state' => $row['is_active'] === null ? null : RecoveryLogic::accountState(
               (bool) $row['is_active'],
               (bool) $row['is_deleted'],
               $row['end_date'],
               0,
               $now
            ),
            'declared'      => $declared,
            'handover'      => $sheets[$id]['handover'] ?? null,
            'return'        => $sheets[$id]['return'] ?? null,
            'confirmed'     => $confirmed,
            'has_expired'   => in_array(true, array_column($accesses[$id] ?? [], 'is_expired'), true),
         ]);
         $states[$id] = $state + [
            'reason_labels' => array_map(static fn (int $reason): string => $labels[$reason], $state['reasons']),
            'is_declared'   => $declared !== null,
            'is_settled'    => $state['reasons'] === [] && $confirmed !== [] && ($accesses[$id] ?? []) === [],
         ];
      }

      return $states;
   }

   /**
    * Dernière remise de chaque badge (seul ou avec un autre matériel) et restitution signée qui l'a suivie.
    *
    * @param list<int> $itemsIds
    * @return array<int, array{handover: array{users_id: int, date: string, is_internal: bool}|null, return: array{users_id: int, is_missing: bool}|null}>
    */
   private static function lastSheets(string $itemtype, array $itemsIds): array {
      global $DB;

      if ($itemsIds === []) {
         return [];
      }
      $sheets = Assetsign::getTable();
      $lines = AssetsignItem::getTable();
      $common = [
         "$sheets.type"       => [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN],
         "$sheets.is_deleted" => 0,
         ['OR' => [['NOT' => ["$sheets.date_sent" => null]], ['NOT' => ["$sheets.date_signed" => null]]]],
      ];
      $columns = ["$sheets.id", "$sheets.type", "$sheets.status", "$sheets.users_id", "$sheets.beneficiary_type", "$sheets.date_sent", "$sheets.date_signed"];
      $found = [];
      foreach ($DB->request([
         'SELECT' => [...$columns, "$sheets.items_id AS badge_id"],
         'FROM'   => $sheets,
         'WHERE'  => array_merge($common, ["$sheets.itemtype" => $itemtype, "$sheets.items_id" => $itemsIds]),
      ]) as $row) {
         $found[] = $row + ['return_state' => null];
      }
      foreach ($DB->request([
         'SELECT'     => [...$columns, "$lines.items_id AS badge_id", "$lines.return_state"],
         'FROM'       => $lines,
         'INNER JOIN' => [$sheets => ['ON' => [$lines => 'plugin_assetsign_assetsigns_id', $sheets => 'id']]],
         'WHERE'      => array_merge($common, ["$lines.itemtype" => $itemtype, "$lines.items_id" => $itemsIds]),
      ]) as $row) {
         $found[] = $row;
      }
      usort($found, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

      $last = [];
      foreach ($found as $row) {
         $id = (int) $row['badge_id'];
         if ((int) $row['type'] === Assetsign::TYPE_HANDOVER) {
            $last[$id] = [
               'handover' => [
                  'users_id'    => (int) $row['users_id'],
                  'date'        => (string) ($row['date_sent'] ?? $row['date_signed']),
                  'is_internal' => (int) $row['beneficiary_type'] === Assetsign::BENEFICIARY_INTERNAL,
               ],
               'return'   => null,
            ];
         } else if (in_array((int) $row['status'], self::SIGNED, true)
            // Élément remis avec un autre : rendu seulement si le contrôle du retour l'a noté.
            && (int) ($row['return_state'] ?? AssetsignItem::RETURN_RETURNED) !== AssetsignItem::RETURN_PENDING
         ) {
            $last[$id]['handover'] ??= null;
            $last[$id]['return'] = [
               'users_id'   => (int) $row['users_id'],
               'is_missing' => (int) ($row['return_state'] ?? 0) === AssetsignItem::RETURN_MISSING,
            ];
         }
      }

      return $last;
   }

   public static function lastHandoverDate(CommonDBTM $item): ?string {
      return self::lastSheets($item::class, [$item->getID()])[$item->getID()]['handover']['date'] ?? null;
   }

   // ------------------------------------------------------------------------------------- Liste

   /**
    * Badges à désactiver des entités actives, le plus urgent d'abord. La corbeille en fait partie : un
    * badge perdu y est souvent mis avant que ses accès soient retirés.
    *
    * @return list<array{itemtype: string, items_id: int, name: string, serial: string, otherserial: string,
    *     entity: string, url: string, users_id: int, person: string, reasons: list<int>, reason_labels: list<string>,
    *     is_in_trash: bool, can_confirm: bool, accesses: list<array{id: int, profile: int, name: string, date_end: ?string, is_expired: bool}>}>
    */
   public static function collect(): array {
      global $DB;

      $list = [];
      foreach (Badge::activeItemtypes() as $itemtype) {
         $item = getItemForItemtype($itemtype);
         if (!$item instanceof CommonDBTM || !$item::canView()) {
            continue;
         }
         $table = $itemtype::getTable();
         $enabled = [];
         $rows = [];
         foreach ($DB->request([
            'SELECT'    => ["$table.id", "$table.entities_id", "$table.users_id", 'glpi_users.is_active', 'glpi_users.is_deleted', 'glpi_users.end_date'],
            'FROM'      => $table,
            'LEFT JOIN' => ['glpi_users' => ['ON' => ['glpi_users' => 'id', $table => 'users_id']]],
            'WHERE'     => array_merge(
               getEntitiesRestrictCriteria($table, '', '', true),
               $itemtype::getSystemSQLCriteria($table),
               ["$table.is_template" => 0]
            ),
         ]) as $row) {
            $entity = (int) $row['entities_id'];
            $enabled[$entity] ??= Badge::itemtypeFor($entity) === $itemtype;
            if ($enabled[$entity]) {
               $rows[] = $row;
            }
         }
         // Par paquets : la liste des identifiants entre dans chaque requête.
         foreach (array_chunk($rows, 500) as $chunk) {
            $accesses = BadgeAccess::activeFor($itemtype, array_map(static fn (array $row): int => (int) $row['id'], $chunk));
            foreach (self::states($itemtype, $chunk) as $id => $state) {
               if ($state['reasons'] !== [] && $item->can($id, READ)) {
                  $list[] = self::line($item, $state, $accesses[$id] ?? []);
               }
            }
         }
      }
      usort($list, static fn (array $a, array $b): int => [$a['reasons'][0], $a['name']] <=> [$b['reasons'][0], $b['name']]);

      return $list;
   }

   /**
    * @param array{reasons: list<int>, reason_labels: list<string>, users_id: int, is_declared: bool, is_settled: bool} $state
    * @param list<array{id: int, profile: int, name: string, date_end: ?string, is_expired: bool}> $accesses
    * @return array<string, mixed>
    */
   private static function line(CommonDBTM $item, array $state, array $accesses): array {
      if ($state['reasons'] === [BadgeRemoval::REASON_EXPIRED]) {
         $accesses = array_values(array_filter($accesses, static fn (array $access): bool => $access['is_expired']));
      }

      return [
         'itemtype'      => $item::class,
         'items_id'      => $item->getID(),
         'name'          => (string) ($item->fields['name'] ?: '#' . $item->getID()),
         'serial'        => (string) ($item->fields['serial'] ?? ''),
         'otherserial'   => (string) ($item->fields['otherserial'] ?? ''),
         'entity'        => (string) \Dropdown::getDropdownName('glpi_entities', (int) $item->fields['entities_id']),
         'url'           => Badge::tabUrl($item::class, $item->getID()),
         'users_id'      => $state['users_id'],
         'person'        => $state['users_id'] > 0 ? getUserName($state['users_id']) : '',
         'reasons'       => $state['reasons'],
         'reason_labels' => $state['reason_labels'],
         'is_in_trash'   => !empty($item->fields['is_deleted']),
         'can_confirm'   => (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE) && (bool) $item->can($item->getID(), UPDATE),
         'accesses'      => $accesses,
      ];
   }

   /**
    * CSV pour l'équipe du contrôle d'accès (séparateur « ; », UTF-8 avec BOM).
    *
    * @param list<array<string, mixed>> $list lignes de collect()
    */
   public static function toCsv(array $list): string {
      $out = fopen('php://temp', 'w+b');
      if ($out === false) {
         throw new \RuntimeException('php://temp');
      }
      fwrite($out, "\xEF\xBB\xBF");
      fputcsv($out, CsvCell::neutralizeRow([
         __('Badge', 'assetsign'),
         __('N° de série', 'assetsign'),
         __('N° d\'inventaire', 'assetsign'),
         __('Personne', 'assetsign'),
         __('Motif', 'assetsign'),
         __('Accès à retirer', 'assetsign'),
         __('Entité', 'assetsign'),
      ]), ';', '"', '');
      foreach ($list as $line) {
         fputcsv($out, CsvCell::neutralizeRow([
            $line['name'],
            $line['serial'],
            $line['otherserial'],
            $line['person'],
            implode(', ', $line['reason_labels']),
            implode(', ', array_column($line['accesses'], 'name')),
            $line['entity'],
         ]), ';', '"', '');
      }
      rewind($out);
      $csv = (string) stream_get_contents($out);
      fclose($out);

      return $csv;
   }

   // ------------------------------------------------------------------------------------ Départ

   /**
    * Badges d'un départ : ceux de ses fiches de restitution et ceux encore attribués à la personne.
    *
    * @return list<array<string, mixed>>
    */
   public static function forDeparture(Departure $departure): array {
      if (!Badge::isUsedAnywhere()) {
         return [];
      }
      $usersId = (int) $departure->fields['users_id'];
      $items = [];
      foreach ($departure->getChildren() as $sheet) {
         if ((int) $sheet['status'] === Assetsign::STATUS_CANCELLED) {
            continue;
         }
         $items[$sheet['itemtype'] . ':' . $sheet['items_id']] = [(string) $sheet['itemtype'], (int) $sheet['items_id']];
         foreach (AssetsignItem::getForAssetsign((int) $sheet['id']) as $row) {
            $items[$row['itemtype'] . ':' . $row['items_id']] = [(string) $row['itemtype'], (int) $row['items_id']];
         }
      }
      $itemtype = Badge::itemtypeFor((int) $departure->fields['entities_id']);
      if ($itemtype !== null) {
         foreach (AssignedItems::find($usersId, (int) $departure->fields['entities_id'], [$itemtype]) as $item) {
            $items[$item::class . ':' . $item->getID()] = [$item::class, $item->getID()];
         }
      }

      $badges = [];
      foreach ($items as [$type, $id]) {
         $item = Badge::normalizeType($type) !== '' ? getItemForItemtype($type) : false;
         if (!$item instanceof CommonDBTM || !$item->getFromDB($id) || !Badge::isBadge($item)) {
            continue;
         }
         $line = self::departureLine($item, $usersId);
         // Badge remis depuis à quelqu'un d'autre : ses accès ne relèvent plus de ce départ.
         if ($line['confirmed'] !== null || in_array((int) $item->fields['users_id'], [0, $usersId], true)) {
            $badges[] = $line;
         }
      }

      return $badges;
   }

   /** @return array<string, mixed> */
   private static function departureLine(CommonDBTM $item, int $usersId): array {
      $sheets = self::lastSheets($item::class, [$item->getID()])[$item->getID()] ?? null;
      $since = ($sheets['handover']['users_id'] ?? 0) === $usersId ? $sheets['handover']['date'] : '';
      $confirmed = null;
      $accesses = in_array((int) $item->fields['users_id'], [0, $usersId], true) ? BadgeAccess::forDisplay($item) : [];
      foreach (BadgeRemoval::rowsFor($item::class, [$item->getID()])[$item->getID()] ?? [] as $row) {
         if ($row['date_removed'] !== null && (int) $row['users_id'] === $usersId && $row['date_removed'] >= $since
            && (int) $row['reason'] !== BadgeRemoval::REASON_EXPIRED
         ) {
            $confirmed = ['user' => getUserName((int) $row['users_id_removed']), 'date' => (string) $row['date_removed']];
            $accesses = [...BadgeAccess::removedBy((int) $row['id']), ...$accesses];
            break;
         }
      }
      $canRead = (bool) $item->can($item->getID(), READ);

      return [
         'itemtype'    => $item::class,
         'items_id'    => $item->getID(),
         'name'        => (string) ($item->fields['name'] ?: '#' . $item->getID()),
         'url'         => $canRead ? Badge::tabUrl($item::class, $item->getID()) : '',
         'accesses'    => $accesses,
         'confirmed'   => $confirmed,
         'can_confirm' => $confirmed === null
            && (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE)
            && (bool) $item->can($item->getID(), UPDATE),
      ];
   }

   /** Badges d'un départ dont le retrait des accès n'est pas encore confirmé. */
   public static function countPending(Departure $departure): int {
      return count(array_filter(self::forDeparture($departure), static fn (array $badge): bool => $badge['confirmed'] === null));
   }
}
