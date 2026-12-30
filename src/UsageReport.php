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
use CommonGLPI;
use Glpi\Event;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Session;

/**
 * Issue #514 : refacturation : jours d'usage du materiel par service sur une periode.
 *
 * Source : les fiches signees seulement (remise, restitution, don, vente, destruction, remplacement),
 * avec le materiel remis avec. Le calcul est dans UsageReportLogic ; collect() sert a l'ecran et a
 * l'export. Aucun montant : le plugin compte des jours, il ne connait pas les tarifs.
 *
 * Service : groupe par defaut de la personne dans GLPI. Ses changements viennent de l'historique de
 * la fiche utilisateur ; sans groupe par defaut, son groupe s'il est unique.
 *
 * Le nombre de requetes ne depend pas du nombre de fiches (une par source, une par type de materiel).
 */
class UsageReport extends CommonGLPI
{
   /** Lignes de detail affichees au plus ; l'export les contient toutes. */
   public const MAX_DISPLAYED = 300;

   /** Option de recherche « Groupe » de User : numero note dans l'historique du groupe par defaut. */
   private const LOG_DEFAULT_GROUP = 13;

   private const EVENTS = [
      Assetsign::TYPE_HANDOVER    => UsageReportLogic::EVENT_START,
      Assetsign::TYPE_RETURN      => UsageReportLogic::EVENT_RETURN,
      Assetsign::TYPE_DON         => UsageReportLogic::EVENT_EXIT,
      Assetsign::TYPE_VENTE       => UsageReportLogic::EVENT_EXIT,
      Assetsign::TYPE_DESTRUCTION => UsageReportLogic::EVENT_EXIT,
   ];

   public static function getTypeName($nb = 0): string {
      return __('Refacturation', 'assetsign');
   }

   public static function getMenuName(): string {
      return self::getTypeName();
   }

   public static function getIcon(): string {
      return 'ti ti-calendar-dollar';
   }

   /**
    * @return array{title: string, page: string, icon: string}|false
    */
   public static function getMenuContent() {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)) {
         return false;
      }

      return [
         'title' => self::getMenuName(),
         'page'  => '/plugins/assetsign/front/usagereport.php',
         'icon'  => self::getIcon(),
      ];
   }

   /**
    * Une ligne par materiel, detention et service, avec les jours d'usage dans la periode.
    *
    * @param list<int> $entities entites retenues, deja limitees a celles de la session
    * @return list<array{itemtype: string, items_id: int, type: string, name: string, group: int,
    *     service: string, entities_id: int, entity: string, start: string, last: string, days: int,
    *     ongoing: bool, check: bool, person: string, url: string}>
    */
   public static function collect(string $from, string $to, array $entities, string $today): array {
      $end = UsageReportLogic::periodEnd($to, $today);
      $sheets = [];
      $holdings = [];
      foreach (self::loadEvents($sheets) as $key => $events) {
         foreach (UsageReportLogic::holdings($events) as $holding) {
            $start = max($holding['start'], $from);
            $stop = min($holding['end'] ?? $end, $end);
            // L'entite de la fiche de remise decide ; les fins de detention viennent de toutes les entites.
            if ($start < $stop && in_array($sheets[$holding['sheet']], $entities, true)) {
               [$itemtype, $itemsId] = explode(':', $key);
               $holdings[] = $holding + ['itemtype' => $itemtype, 'items_id' => (int) $itemsId, 'from' => $start, 'to' => $stop];
            }
         }
      }
      if ($holdings === []) {
         return [];
      }

      $users = self::loadUsers(array_values(array_unique(array_filter(array_column($holdings, 'users_id')))));
      $items = self::loadItems($holdings);
      $entityNames = self::names('glpi_entities', array_values(array_unique(array_intersect($sheets, $entities))));

      $rows = [];
      $groups = [];
      foreach ($holdings as $holding) {
         $user = $users[$holding['users_id']] ?? ['name' => '', 'group' => 0, 'changes' => []];
         $item = $items[$holding['itemtype']][$holding['items_id']] ?? null;
         $entitiesId = $sheets[$holding['sheet']];
         foreach (UsageReportLogic::splitByGroup($holding['from'], $holding['to'], $user['changes'], $user['group']) as $segment) {
            $groups[$segment['group']] = true;
            $rows[] = [
               'itemtype'    => $holding['itemtype'],
               'items_id'    => $holding['items_id'],
               'type'        => Assetsign::getItemtypeLabel($holding['itemtype']),
               'name'        => ($item['name'] ?? '') !== '' ? $item['name'] : '#' . $holding['items_id'],
               'group'       => $segment['group'],
               'service'     => '',
               'entities_id' => $entitiesId,
               'entity'      => $entityNames[$entitiesId] ?? '',
               'start'       => $segment['start'],
               'last'        => UsageReportLogic::previousDay($segment['end']),
               'days'        => UsageReportLogic::days($segment['start'], $segment['end']),
               'ongoing'     => $holding['end'] === null,
               // Jamais corrige ici : la restitution signee manque sans doute, a verifier par une personne.
               'check'       => $holding['end'] === null && ($item === null
                  || ($item['users_id'] !== null && $holding['users_id'] > 0 && $item['users_id'] !== $holding['users_id'])),
               'person'      => $user['name'],
               'url'         => Assetsign::getFormURLWithID($holding['sheet']),
            ];
         }
      }
      $groupNames = self::names('glpi_groups', array_filter(array_keys($groups)));
      foreach ($rows as $index => $row) {
         $rows[$index]['service'] = $groupNames[$row['group']]
            ?? ($row['group'] > 0 ? sprintf(__('Service supprimé (n° %d)', 'assetsign'), $row['group']) : __('Sans service', 'assetsign'));
      }
      usort($rows, static fn (array $a, array $b): int =>
         [$a['group'] === 0, $a['service'], $a['type'], $a['name'], $a['start']] <=> [$b['group'] === 0, $b['service'], $b['type'], $b['name'], $b['start']]);

      return $rows;
   }

   /**
    * Evenements de chaque materiel (« itemtype:id »), d'apres les fiches signees de toutes les entites.
    *
    * @param array<int, int> $sheets rempli : entite de chaque fiche
    * @return array<string, list<array{sheet: int, day: string, event: string, users_id: int}>>
    */
   private static function loadEvents(array &$sheets): array {
      global $DB;

      $table = Assetsign::getTable();
      $signed = [
         "$table.type"       => array_keys(self::EVENTS),
         "$table.status"     => [...Assetsign::STATUSES_SIGNED, Assetsign::STATUS_COMPLETED_NO_SIGNATURE],
         "$table.is_deleted" => 0,
         'NOT'               => ["$table.date_signed" => null],
      ];
      $events = [];
      $bySheet = [];
      foreach ($DB->request([
         'SELECT' => ['id', 'entities_id', 'itemtype', 'items_id', 'users_id', 'type', 'status', 'date_signed', 'paper_signature_date'],
         'FROM'   => $table,
         'WHERE'  => $signed,
      ]) as $row) {
         $id = (int) $row['id'];
         // Fiche papier : le jour porte sur le papier, pas celui ou le scan a ete joint (cf. AssetDates).
         $date = (int) $row['status'] === Assetsign::STATUS_SIGNED_ON_PAPER && !empty($row['paper_signature_date'])
            ? $row['paper_signature_date'] : $row['date_signed'];
         $sheets[$id] = (int) $row['entities_id'];
         $bySheet[$id] = ['sheet' => $id, 'day' => substr((string) $date, 0, 10), 'event' => self::EVENTS[(int) $row['type']], 'users_id' => (int) $row['users_id']];
         $events[$row['itemtype'] . ':' . $row['items_id']][] = $bySheet[$id];
      }

      $lines = AssetsignItem::getTable();
      foreach ($DB->request([
         'SELECT'     => ["$lines.plugin_assetsign_assetsigns_id AS sheet", "$lines.itemtype", "$lines.items_id", "$lines.return_state"],
         'FROM'       => $lines,
         'INNER JOIN' => [$table => ['ON' => [$lines => 'plugin_assetsign_assetsigns_id', $table => 'id']]],
         'WHERE'      => $signed,
      ]) as $row) {
         $event = $bySheet[(int) $row['sheet']] ?? null;
         // Element manquant au retour : il reste a la charge de la personne (cf. Assetsign::saveReturnCheck()).
         if ($event !== null && ($event['event'] !== UsageReportLogic::EVENT_RETURN || (int) $row['return_state'] !== AssetsignItem::RETURN_MISSING)) {
            $events[$row['itemtype'] . ':' . $row['items_id']][] = $event;
         }
      }

      $replacements = Replacement::TABLE;
      foreach ($DB->request([
         'SELECT'     => ["$replacements.plugin_assetsign_assetsigns_id AS sheet", "$replacements.old_itemtype", "$replacements.old_items_id"],
         'FROM'       => $replacements,
         'INNER JOIN' => [$table => ['ON' => [$replacements => 'plugin_assetsign_assetsigns_id', $table => 'id']]],
         'WHERE'      => $signed,
      ]) as $row) {
         if (isset($bySheet[(int) $row['sheet']])) {
            $events[$row['old_itemtype'] . ':' . $row['old_items_id']][] = ['event' => UsageReportLogic::EVENT_EXIT] + $bySheet[(int) $row['sheet']];
         }
      }

      return $events;
   }

   /**
    * Personnes : nom, service actuel et changements de service connus.
    *
    * @param list<int> $ids
    * @return array<int, array{name: string, group: int, changes: list<array{day: string, old: int, new: int}>}>
    */
   private static function loadUsers(array $ids): array {
      global $DB;

      if ($ids === []) {
         return [];
      }
      $users = [];
      foreach ($DB->request(['SELECT' => ['id', 'name', 'realname', 'firstname', 'groups_id'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $ids]]) as $row) {
         $users[(int) $row['id']] = [
            'name'    => (string) formatUserName(0, $row['name'], $row['realname'], $row['firstname']),
            'group'   => (int) $row['groups_id'],
            'changes' => [],
         ];
      }
      foreach ($DB->request([
         'SELECT' => ['items_id', 'date_mod', 'old_id', 'new_id'],
         'FROM'   => 'glpi_logs',
         'WHERE'  => ['itemtype' => 'User', 'items_id' => $ids, 'id_search_option' => self::LOG_DEFAULT_GROUP, 'linked_action' => 0],
         'ORDER'  => 'id',
      ]) as $row) {
         if (isset($users[(int) $row['items_id']])) {
            $users[(int) $row['items_id']]['changes'][] = [
               'day' => substr((string) $row['date_mod'], 0, 10), 'old' => (int) $row['old_id'], 'new' => (int) $row['new_id'],
            ];
         }
      }
      $memberships = [];
      foreach ($DB->request(['SELECT' => ['users_id', 'groups_id'], 'FROM' => 'glpi_groups_users', 'WHERE' => ['users_id' => $ids]]) as $row) {
         $memberships[(int) $row['users_id']][(int) $row['groups_id']] = true;
      }
      foreach ($users as $id => $user) {
         if ($user['group'] === 0 && $user['changes'] === [] && count($memberships[$id] ?? []) === 1) {
            $users[$id]['group'] = (int) array_key_first($memberships[$id]);
         }
      }

      return $users;
   }

   /**
    * Nom et utilisateur actuel de chaque materiel, une requete par type.
    *
    * @param list<array<string, mixed>> $holdings
    * @return array<string, array<int, array{name: string, users_id: ?int}>>
    */
   private static function loadItems(array $holdings): array {
      global $DB;

      $ids = [];
      foreach ($holdings as $holding) {
         $ids[$holding['itemtype']][$holding['items_id']] = true;
      }
      $items = [];
      foreach ($ids as $itemtype => $wanted) {
         $item = getItemForItemtype($itemtype);
         if (!$item instanceof CommonDBTM) {
            continue;
         }
         $hasUser = $item->isField('users_id');
         foreach ($DB->request([
            'SELECT' => array_merge(['id', 'name'], $hasUser ? ['users_id'] : []),
            'FROM'   => $item::getTable(),
            'WHERE'  => ['id' => array_keys($wanted)],
         ]) as $row) {
            $items[$itemtype][(int) $row['id']] = ['name' => (string) $row['name'], 'users_id' => $hasUser ? (int) $row['users_id'] : null];
         }
      }

      return $items;
   }

   /**
    * @param array<int> $ids
    * @return array<int, string> nom complet par identifiant
    */
   private static function names(string $table, array $ids): array {
      global $DB;

      $names = [];
      foreach ($ids === [] ? [] : $DB->request(['SELECT' => ['id', 'completename'], 'FROM' => $table, 'WHERE' => ['id' => array_values($ids)]]) as $row) {
         $names[(int) $row['id']] = (string) $row['completename'];
      }

      return $names;
   }

   /**
    * CSV du detail (separateur « ; », UTF-8 avec BOM). Le nom de la personne n'y est que sur demande.
    *
    * @param list<array<string, mixed>> $rows
    */
   public static function toCsv(array $rows, bool $withPerson): string {
      $lines = [array_merge(
         [__('Service', 'assetsign'), __('Type', 'assetsign'), __('Matériel', 'assetsign'), __('Entité', 'assetsign'),
            __('Premier jour compté', 'assetsign'), __('Dernier jour compté', 'assetsign'), __('Jours d\'usage', 'assetsign'), __('Remarque', 'assetsign')],
         $withPerson ? [__('Bénéficiaire', 'assetsign')] : []
      )];
      foreach ($rows as $row) {
         $lines[] = array_merge(
            [$row['service'], $row['type'], $row['name'], $row['entity'], $row['start'], $row['last'], $row['days'],
               $row['check'] ? self::checkLabel() : ($row['ongoing'] ? __('En cours', 'assetsign') : '')],
            $withPerson ? [$row['person']] : []
         );
      }

      return self::csv($lines);
   }

   /** @param list<array{service: string, days: int, items: int}> $totals */
   public static function totalsToCsv(array $totals): string {
      $lines = [[__('Service', 'assetsign'), __('Matériels', 'assetsign'), __('Jours d\'usage', 'assetsign')]];
      foreach ($totals as $total) {
         $lines[] = [$total['service'], $total['items'], $total['days']];
      }

      return self::csv($lines);
   }

   /** @param list<list<mixed>> $lines */
   private static function csv(array $lines): string {
      $out = fopen('php://temp', 'r+');
      foreach ($lines as $line) {
         fputcsv($out, CsvCell::neutralizeRow($line), ';', '"', '');
      }
      rewind($out);

      return "\xEF\xBB\xBF" . stream_get_contents($out);
   }

   public static function checkLabel(): string {
      return __('À vérifier : plus affecté à cette personne dans GLPI', 'assetsign');
   }

   /** Export consigne dans le journal de GLPI (Administration > Journaux). */
   public static function logExport(string $from, string $to, int $count, bool $withPerson): void {
      Event::log((int) ($_SESSION['glpiactive_entity'] ?? 0), 'entity', 4, 'setup', sprintf(
         $withPerson
            ? __('AssetSign, refacturation : %1$s exporte %2$d ligne(s) du %3$s au %4$s, avec le nom des bénéficiaires', 'assetsign')
            : __('AssetSign, refacturation : %1$s exporte %2$d ligne(s) du %3$s au %4$s, sans le nom des bénéficiaires', 'assetsign'),
         (string) ($_SESSION['glpiname'] ?? ''),
         $count,
         $from,
         $to
      ));
   }
}
