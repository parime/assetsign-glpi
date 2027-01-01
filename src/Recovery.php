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
use Session;
use User;

/**
 * Issue #507 (ISO 27001 A.5.11, restitution des actifs) : vue « Matériel à récupérer ».
 *
 * Matériel géré par AssetSign, dans les entités actives, encore affecté (champ natif `users_id`)
 * à un compte GLPI désactivé, supprimé, dont la date de fin est passée ou arrive dans le délai
 * choisi. Couvre ce que les déclencheurs de départ ne voient pas : compte désactivé avant
 * l'installation du plugin ou l'activation du déclencheur, compte supprimé, date de fin passée
 * sans désactivation. Tout est calculé à la volée (RecoveryLogic) ; aucune action automatique :
 * le bouton « Préparer le départ » réutilise le déclencheur manuel (front/departure.form.php).
 *
 * Droits : lecture des attributions (Profile::RIGHT_ASSETSIGN) et des utilisateurs.
 */
class Recovery extends CommonGLPI
{
   public static function getTypeName($nb = 0): string {
       return __('Matériel à récupérer', 'assetsign');
   }

   public static function getIcon(): string {
       return 'ti ti-package-import';
   }

    /** Lecture des attributions et des utilisateurs : les deux droits sont exigés. */
   public static function isVisible(): bool {
       return Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) && Session::haveRight(User::$rightname, READ);
   }

    /**
     * Issue #702 : adresse du bloc, ouvert, dans la gestion des départs.
     */
   public static function getUrl(): string {
       global $CFG_GLPI;

       return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.php?recovery=1';
   }

    /**
     * Issue #702 : paramètres de l'ancienne page (front/recovery.php) repris par la gestion des départs.
     *
     * @param array<mixed> $query
     */
   public static function redirectUrl(array $query): string {
       global $CFG_GLPI;

       $isBadges = ($query['view'] ?? '') === 'badges';
       $kept = $isBadges ? ['view' => 'badges'] : ['recovery' => 1];
      if ($isBadges && ($query['export'] ?? '') === 'csv') {
          $kept['export'] = 'csv';
      }
      foreach (['days', 'start'] as $name) {
         if (is_numeric($query[$name] ?? null)) {
             $kept[$name] = (int) $query[$name];
         }
      }

       return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.php?' . http_build_query($kept);
   }

    /**
     * Issue #702 : ce que le bloc « Matériel à récupérer » de la gestion des départs affiche, ou null sans
     * les droits de la vue. Il est ouvert quand on vient d'un de ses liens, replié sinon.
     *
     * @param array<mixed> $query paramètres de la page
     * @return array<string, mixed>|null
     */
   public static function block(array $query, string $selfUrl, int $limit): ?array {
       global $CFG_GLPI;

      if (!self::isVisible()) {
          return null;
      }
       // Délai du réglage de l'entité par défaut ; un autre choix de la page sert à la consultation,
       // rien n'est enregistré.
       $settingDays = self::defaultDays();
       $days = RecoveryLogic::normalizeDays(is_numeric($query['days'] ?? null) ? (int) $query['days'] : null, $settingDays);
       $persons = self::collect($days);
       $start = is_numeric($query['start'] ?? null) ? max(0, (int) $query['start']) : 0;
      if ($start >= count($persons)) {
          $start = 0;
      }

       return [
           'persons'      => self::forDisplay(array_slice($persons, $start, $limit)),
           'count'        => count($persons),
           'item_count'   => array_sum(array_map(static fn (array $p): int => count($p['items']), $persons)),
           'start'        => $start,
           'limit'        => $limit,
           'days'         => $days,
           'day_choices'  => RecoveryLogic::dayChoices($settingDays),
           'setting_days' => $settingDays,
           'config_url'   => Config::canUpdate() ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php' : null,
           'self_url'     => $selfUrl,
           // Choix « Voir tous les départs » gardé d'un délai ou d'une page à l'autre.
           'extra_query'  => empty($query['all']) ? '' : 'all=1',
           'prepare_url'  => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.form.php',
           'is_open'      => isset($query['recovery']) || isset($query['days']) || isset($query['start']),
       ];
   }

    /**
     * Délai d'alerte par défaut (réglage « Délai d'alerte avant la date de fin (jours) »), pour la
     * page et les cartes du tableau de bord : celui de l'entité active, ou le plus grand parmi les
     * entités actives quand plusieurs le sont (entité active avec ses sous-entités). Le plus grand
     * délai ne cache jamais une personne qu'une des entités visibles voudrait voir signalée ; il
     * ajoute au plus des comptes en « fin proche » d'une entité au délai plus court.
     *
     * Deux requêtes, quel que soit le nombre d'entités : chaque entité active a sa propre ligne de
     * configuration, ou hérite de son ancêtre le plus proche. Cet ancêtre est soit une entité active
     * (sa ligne est lue), soit un ancêtre de l'entité active (même réglage que celle-ci).
     */
   public static function defaultDays(): int {
       global $DB;

       $active = (int) Session::getActiveEntity();
       $entities = array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [$active]));
       $values = [(int) (Config::getForEntity($active)->fields['recovery_end_date_days'] ?? RecoveryLogic::DEFAULT_DAYS)];
      if (count($entities) > 1) {
         foreach ($DB->request([
                'SELECT' => ['recovery_end_date_days'],
                'FROM'   => Config::getTable(),
                'WHERE'  => ['entities_id' => $entities],
            ]) as $row
         ) {
             $values[] = (int) $row['recovery_end_date_days'];
         }
      }

       return RecoveryLogic::clampSettingDays(max($values));
   }

    /** @return array<string, string> libellé de chaque état du compte */
   public static function getStateLabels(): array {
       return [
           RecoveryLogic::STATE_DELETED  => __('Supprimé', 'assetsign'),
           RecoveryLogic::STATE_DISABLED => __('Désactivé', 'assetsign'),
           RecoveryLogic::STATE_ENDED    => __('Fin dépassée', 'assetsign'),
           RecoveryLogic::STATE_ENDING   => __('Fin proche', 'assetsign'),
       ];
   }

   /**
    * Personnes dont le matériel est à récupérer, la plus urgente d'abord, chacune avec son
    * matériel, la date de sa dernière attribution signée et son départ en cours éventuel.
    * Restreint aux entités actives de la session (entité du matériel).
    *
    * @return list<array{users_id: int, name: string, state: string, end_date: ?string,
    *     departure_id: int, items: list<array{itemtype: string, items_id: int, entities_id: int, type_label: string,
    *     name: string, url: string, last_signed: ?string}>}>
    */
   public static function collect(int $days, ?int $now = null): array {
       global $DB;

       $now ??= time();
       $limit = date('Y-m-d H:i:s', $now + max(0, $days) * 86400);
       $managedByEntity = [];
       $persons = [];

      foreach (Config::getAllManageableItemtypes() as $itemtype) {
         if (!is_a($itemtype, CommonDBTM::class, true)) {
             continue;
         }
          $table = $itemtype::getTable();
         if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'users_id')) {
             continue;
         }
          $where = array_merge(
              getEntitiesRestrictCriteria($table, '', '', $DB->fieldExists($table, 'is_recursive')),
              $itemtype::getSystemSQLCriteria($table)
          );
         foreach (['is_deleted', 'is_template'] as $flag) {
            if ($DB->fieldExists($table, $flag)) {
                $where["$table.$flag"] = 0;
            }
         }
          $where[] = ['OR' => [
              'glpi_users.is_active'  => 0,
              'glpi_users.is_deleted' => 1,
              'glpi_users.end_date'   => ['<=', $limit],
          ]];

          $rows = [];
          foreach ($DB->request([
                'SELECT'     => ["$table.id", "$table.name", "$table.entities_id", "$table.users_id",
                    'glpi_users.is_active', 'glpi_users.is_deleted', 'glpi_users.end_date'],
                'FROM'       => $table,
                'INNER JOIN' => ['glpi_users' => ['ON' => ['glpi_users' => 'id', $table => 'users_id']]],
                'WHERE'      => $where,
                'ORDER'      => "$table.id",
            ]) as $row
          ) {
             $entityId = (int) $row['entities_id'];
             $managedByEntity[$entityId] ??= Config::getForEntity($entityId)->getManagedItemtypes();
             $state = RecoveryLogic::accountState(
                 (bool) $row['is_active'],
                 (bool) $row['is_deleted'],
                 $row['end_date'],
                 $days,
                 $now
              );
             if ($state === null || !in_array($itemtype, $managedByEntity[$entityId], true)) {
                 continue;
             }
             $rows[] = $row + ['state' => $state];
          }
          if ($rows === []) {
             continue;
          }

          $signed = self::lastSignedDates($itemtype, array_map(static fn (array $r): int => (int) $r['id'], $rows));
          foreach ($rows as $row) {
             $usersId = (int) $row['users_id'];
             $persons[$usersId] ??= [
                 'users_id'     => $usersId,
                 'name'         => getUserName($usersId),
                 'state'        => $row['state'],
                 'end_date'     => $row['end_date'],
                 'departure_id' => 0,
                 'items'        => [],
             ];
             $persons[$usersId]['items'][] = [
                 'itemtype'    => $itemtype,
                 'items_id'    => (int) $row['id'],
                 // Issue #374 : filtre par entité du calendrier des échéances.
                 'entities_id' => (int) $row['entities_id'],
                 'type_label'  => Assetsign::getItemtypeLabel($itemtype),
                 'name'        => (string) ($row['name'] ?: '#' . $row['id']),
                 'url'         => $itemtype::getFormURLWithID((int) $row['id']),
                 'last_signed' => $signed[$row['id'] . ':' . $usersId] ?? null,
             ];
          }
      }

      if ($persons !== []) {
         foreach ($DB->request([
                'SELECT' => ['id', 'users_id'],
                'FROM'   => Departure::getTable(),
                'WHERE'  => ['users_id' => array_keys($persons), 'status' => DepartureLogic::STATUS_OPEN],
            ]) as $row
         ) {
             $persons[(int) $row['users_id']]['departure_id'] = (int) $row['id'];
         }
      }

       $persons = array_values($persons);
       usort($persons, static fn (array $a, array $b): int => [RecoveryLogic::stateRank($a['state']), $a['name']]
           <=> [RecoveryLogic::stateRank($b['state']), $b['name']]);

       return $persons;
   }

   /**
    * Date de la dernière attribution signée de chaque matériel, par détenteur.
    *
    * @param list<int> $itemIds
    * @return array<string, string> clé « id du matériel:id de la personne »
    */
   private static function lastSignedDates(string $itemtype, array $itemIds): array {
       global $DB;

       $dates = [];
      foreach ($DB->request([
             'SELECT'  => ['items_id', 'users_id', 'MAX' => 'date_signed AS last_signed'],
             'FROM'    => Assetsign::getTable(),
             'WHERE'   => [
                 'itemtype'   => $itemtype,
                 'items_id'   => $itemIds,
                 'type'       => Assetsign::TYPE_HANDOVER,
                 'status'     => Assetsign::STATUSES_SIGNED,
                 'is_deleted' => 0,
             ],
             'GROUPBY' => ['items_id', 'users_id'],
         ]) as $row
      ) {
         if ($row['last_signed'] !== null) {
             $dates[$row['items_id'] . ':' . $row['users_id']] = (string) $row['last_signed'];
         }
      }

       return $dates;
   }

   /**
    * Nombre de personnes et de matériels à récupérer (carte du tableau de bord, délai par défaut :
    * defaultDays()), zéro sans les droits de la vue.
    *
    * @return array{people: int, items: int}
    */
   public static function counts(?int $days = null): array {
      if (!self::isVisible()) {
          return ['people' => 0, 'items' => 0];
      }
       $persons = self::collect($days ?? self::defaultDays());

       return [
           'people' => count($persons),
           'items'  => array_sum(array_map(static fn (array $p): int => count($p['items']), $persons)),
       ];
   }

   /**
    * Ce que la page affiche pour chaque personne : libellé de l'état, lien vers le compte, lien
    * vers le départ en cours (si l'utilisateur peut l'ouvrir), bouton « Préparer le départ » (droit
    * de modification AssetSign, mêmes contrôles que le déclencheur manuel : StaffEntity).
    *
    * @param list<array<string, mixed>> $persons lignes de collect()
    * @return list<array<string, mixed>>
    */
   public static function forDisplay(array $persons): array {
       global $CFG_GLPI;

       $labels = self::getStateLabels();
       $canUpdate = Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE);
       $departureUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.form.php?id=';
       $rows = [];
      foreach ($persons as $person) {
          $user = new User();
          $exists = $user->getFromDB((int) $person['users_id']);
          $departureId = (int) $person['departure_id'];
          $denial = null;
         if ($canUpdate && $departureId === 0) {
             $denial = $exists ? StaffEntity::denialReason($user) : __('Compte introuvable.', 'assetsign');
         }
          $rows[] = $person + [
              'state_label'   => $labels[$person['state']] ?? '',
              'user_url'      => $exists && \GlpiPlugin\Assetsign\Compat\ReAuthentication::canReadUser($user, (int) $person['users_id']) ? User::getFormURLWithID((int) $person['users_id']) : null,
              'departure_url' => $departureId > 0 && (new Departure())->can($departureId, READ) ? $departureUrl . $departureId : null,
              'can_prepare'   => $canUpdate && $departureId === 0 && $denial === null,
              'denial'        => $denial,
          ];
      }

       return $rows;
   }
}
