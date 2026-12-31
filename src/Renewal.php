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

use Change;
use CommonDBTM;
use CommonGLPI;
use CronTask;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Session;

/**
 * Issue #222 : renouvellement du parc. Liste les materiels dont l'amortissement se termine dans
 * l'horizon choisi (fiche financiere GLPI : mise en service ou achat, duree d'amortissement), avec
 * le budget previsionnel par annee, un export CSV et un ticket de changement groupe.
 *
 * Rien n'est modifie sur les materiels : le changement liste les machines, l'equipe decide. Entree
 * de la rubrique Parc > AssetSign > « Pilotage du parc », visible avec le droit de lecture assetsign.
 */
class Renewal extends CommonGLPI
{
   /** Issue #615 : matériels par changement, par défaut et au plus (un rattachement à la fois dans GLPI). */
   public const CHANGE_MAX_DEFAULT = 10;
   public const CHANGE_MAX_LIMIT = 100;

   /** Choix rendu à la personne quand le serveur refuse la création. */
   public const SESSION_SELECTION = 'plugin_assetsign_renewal_selection';

   public static function getTypeName($nb = 0): string {
       return __('Renouvellement du parc', 'assetsign');
   }

   public static function getMenuName(): string {
       return self::getTypeName();
   }

   public static function getIcon(): string {
       return 'ti ti-recycle';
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
           'page'  => '/plugins/assetsign/front/renewal.php',
           'icon'  => self::getIcon(),
       ];
   }

   /**
    * Materiels a renouveler d'ici l'horizon, dans les entites actives (ou une entite et ses
    * sous-entites pour la tache planifiee), la fin d'amortissement la plus proche d'abord.
    *
    * @return list<array{itemtype: string, items_id: int, type: string, name: string, serial: string, user: string,
    *     entities_id: int, start: ?string, end_of_life: string, value: float, url: string}>
    */
   public static function collect(int $horizonMonths, ?int $entitiesId = null): array {
       global $DB;

       $entityIds = $entitiesId === null
           ? (array) ($_SESSION['glpiactiveentities'] ?? [0])
           : array_values(getSonsOf('glpi_entities', $entitiesId));
       $config = Config::getForEntity($entitiesId ?? (int) Session::getActiveEntity());
       $defaultYears = (int) ($config->fields['renewal_default_years'] ?? 4);
       // Issue #498 : matériel retiré (perdu, volé, recyclé, donné...) : hors du renouvellement.
       $retiredStates = $config->getRetiredStates();
       $today = date('Y-m-d');
       $userNames = [];

       $rows = [];
      foreach ($config->getManagedItemtypes() as $itemtype) {
         if (!is_a($itemtype, CommonDBTM::class, true)) {
             continue;
         }
          $table = $itemtype::getTable();
          $where = ["$table.entities_id" => $entityIds];
         foreach (['is_deleted' => 0, 'is_template' => 0] as $field => $value) {
            if ($DB->fieldExists($table, $field)) {
               $where["$table.$field"] = $value;
            }
         }
         if ($retiredStates !== [] && $DB->fieldExists($table, 'states_id')) {
            $where[] = ['NOT' => ["$table.states_id" => $retiredStates]];
         }
          $select = ["$table.id", "$table.name", "$table.entities_id", 'glpi_infocoms.buy_date',
              'glpi_infocoms.use_date', 'glpi_infocoms.sink_time', 'glpi_infocoms.value'];
          if ($DB->fieldExists($table, 'users_id')) {
             $select[] = "$table.users_id";
          }
          if ($DB->fieldExists($table, 'serial')) {
             $select[] = "$table.serial";
          }
          $typeName = $itemtype::getTypeName(1);
          foreach ($DB->request([
                 'SELECT'     => $select,
                 'FROM'       => $table,
                 'INNER JOIN' => [
                     'glpi_infocoms' => ['ON' => [
                         'glpi_infocoms' => 'items_id',
                         $table          => 'id',
                         ['AND' => ['glpi_infocoms.itemtype' => $itemtype]],
                     ]],
                 ],
                 'WHERE'      => $where,
             ]) as $row
          ) {
             $end = RenewalLogic::endOfLife($row['use_date'], $row['buy_date'], (float) $row['sink_time'], $defaultYears);
             if (!RenewalLogic::isDue($end, $today, $horizonMonths)) {
                continue;
             }
             $rows[] = [
                 'itemtype'    => $itemtype,
                 'items_id'    => (int) $row['id'],
                 'type'        => $typeName,
                 'name'        => (string) ($row['name'] ?: '#' . $row['id']),
                 'serial'      => Badge::maskUnlessReadable(['serial' => (string) ($row['serial'] ?? '')], $itemtype, (int) $row['id'])['serial'],
                 'user'        => self::userName((int) ($row['users_id'] ?? 0), $userNames),
                 // Issue #538 : remplacement propose ligne par ligne quand le materiel a un utilisateur.
                 'replace_url' => (int) ($row['users_id'] ?? 0) > 0 ? Replacement::getPageUrl($itemtype, (int) $row['id']) : '',
                 'entities_id' => (int) $row['entities_id'],
                 'start'       => $row['use_date'] ?: $row['buy_date'],
                 'end_of_life' => (string) $end,
                 'value'       => (float) $row['value'],
                 'url'         => $itemtype::getFormURLWithID((int) $row['id']) . '&forcetab=Infocom$1',
             ];
          }
      }
       usort($rows, static fn (array $a, array $b): int => [$a['end_of_life'], $a['name']] <=> [$b['end_of_life'], $b['name']]);
       return $rows;
   }

   /**
    * Issue #615 : nom de chaque utilisateur lu une seule fois.
    *
    * @param array<int, string> $names
    */
   private static function userName(int $usersId, array &$names): string {
       return $usersId > 0 ? $names[$usersId] ??= getUserName($usersId) : '';
   }

   public static function changeMax(int $entitiesId): int {
       $config = Config::getForEntity($entitiesId);
       return RenewalLogic::normalizeChangeMax((int) ($config->fields['renewal_change_max'] ?? self::CHANGE_MAX_DEFAULT));
   }

   /**
    * Issue #615 : matériels déjà rattachés à un changement en cours (le plus récent), pour ne pas les
    * choisir deux fois.
    *
    * @return array<string, int> clé du matériel => changement
    */
   public static function openChanges(): array {
       global $DB;

       $changes = [];
      foreach ($DB->request([
              'SELECT'     => ['glpi_changes_items.itemtype', 'glpi_changes_items.items_id', 'glpi_changes_items.changes_id'],
              'FROM'       => 'glpi_changes_items',
              'INNER JOIN' => ['glpi_changes' => ['ON' => ['glpi_changes_items' => 'changes_id', 'glpi_changes' => 'id']]],
              'WHERE'      => ['glpi_changes.is_deleted' => 0] + Change::getOpenCriteria(),
              'ORDER'      => 'glpi_changes.id ASC',
          ]) as $row
      ) {
          $changes[RenewalLogic::key($row)] = (int) $row['changes_id'];
      }
       return $changes;
   }

   /**
    * Issue #615 : lignes d'une page de la liste, avec leur clé et leur changement en cours (vide s'il
    * n'est pas lisible par l'utilisateur).
    *
    * @param list<array<string, mixed>> $rows
    * @param array<string, int> $openChanges
    * @return list<array<string, mixed>>
    */
   public static function pageRows(array $rows, array $openChanges, int $entitiesId): array {
       $urls = [];
      foreach ($rows as &$row) {
          $row['key'] = RenewalLogic::key($row);
          $changeId = $openChanges[$row['key']] ?? 0;
         if ($changeId > 0) {
             $urls[$changeId] ??= (new Change())->can($changeId, READ) ? Change::getFormURLWithID($changeId) : '';
         }
          $row['change_id'] = $changeId;
          $row['change_url'] = $urls[$changeId] ?? '';
      }
       unset($row);
       return self::withAmountLabels($rows, $entitiesId);
   }

   /**
    * Issue #615 : ticket de changement avec les matériels cochés. Le choix est entièrement contrôlé ici :
    * nombre, présence dans la liste et droit de lecture de chaque matériel. Tout ou rien.
    *
    * @param array<mixed> $keys clés des matériels (« Computer:12 »)
    * @throws \RuntimeException choix refusé, avec l'explication à afficher
    */
   public static function createFromSelection(array $keys, int $horizonMonths, int $entitiesId): int {
       $keys = array_values(array_unique(array_filter($keys, 'is_string')));
       $max = self::changeMax($entitiesId);
      if ($keys === []) {
          throw new \RuntimeException(__('Cochez au moins un matériel à mettre dans le changement.', 'assetsign'));
      }
      if (count($keys) > $max) {
          throw new \RuntimeException(sprintf(
              __('%1$d matériels cochés pour un maximum de %2$d par changement : aucun changement n\'a été créé. Décochez-en, ou augmentez le maximum dans la Configuration.', 'assetsign'),
              count($keys),
              $max
          ));
      }
       $rows = array_values(array_filter(
           self::collect($horizonMonths),
           static fn (array $row): bool => in_array(RenewalLogic::key($row), $keys, true)
               && (new $row['itemtype']())->can($row['items_id'], READ)
       ));
      if (count($rows) !== count($keys)) {
          throw new \RuntimeException(sprintf(
              __('%d matériel(s) coché(s) ne sont plus dans cette liste, ou ne vous sont pas accessibles : aucun changement n\'a été créé.', 'assetsign'),
              count($keys) - count($rows)
          ));
      }
       $changeId = self::createChange($rows, $horizonMonths, $entitiesId);
      if ($changeId <= 0) {
          throw new \RuntimeException(__('GLPI a refusé la création du changement : vérifiez les champs obligatoires du gabarit de changement et vos droits dans cette entité.', 'assetsign'));
      }
       return $changeId;
   }

   /**
    * Ticket de changement groupe : la liste des materiels et le budget, chaque materiel lie au
    * changement. Creation uniquement.
    *
    * Issue #615 : les matériels sont rattachés par GLPI à la création du changement, sans une
    * notification par matériel. $leftOut : matériels à renouveler laissés de côté, dits dans le texte.
    *
    * @param list<array{itemtype: string, items_id: int, type: string, name: string, user: string,
    *     entities_id: int, start: ?string, end_of_life: string, value: float, url: string}> $rows
    */
   public static function createChange(array $rows, int $horizonMonths, int $entitiesId, int $leftOut = 0): int {
      if ($rows === []) {
          return 0;
      }
       $budget = RenewalLogic::budgetByYear($rows);
       $total = array_sum(array_column($budget, 'budget'));
       $content = TemplateRenderer::getInstance()->render('@assetsign/renewal_change.html.twig', [
           'rows'    => self::withAmountLabels($rows, $entitiesId),
           'budget'  => self::budgetWithLabels($budget, $entitiesId),
           'horizon' => $horizonMonths,
           'left_out' => $leftOut,
           'max'     => self::changeMax($entitiesId),
       ]);
       $items = [];
      foreach ($rows as $row) {
          $items[$row['itemtype']][] = $row['items_id'];
      }
       $changeId = (int) (new Change())->add([
           'name'        => sprintf(
               __('Renouvellement du parc : %1$d matériel(s), budget estimé %2$s', 'assetsign'),
               count($rows),
               Config::getForEntity($entitiesId)->formatAmount((float) $total)
           ),
           'content'     => $content,
           'entities_id' => $entitiesId,
           'items_id'    => $items,
       ]);
       return max(0, $changeId);
   }

   /**
    * Issue #498 : montant de chaque ligne avec la devise de l'entité (« value_label »).
    *
    * @param list<array<string, mixed>> $rows
    * @return list<array<string, mixed>>
    */
   public static function withAmountLabels(array $rows, int $entitiesId): array {
       $config = Config::getForEntity($entitiesId);
       return array_map(static fn (array $row): array => $row + [
           'value_label' => (float) $row['value'] > 0 ? $config->formatAmount((float) $row['value']) : '',
       ], $rows);
   }

   /**
    * Issue #498 : budget de chaque année avec la devise de l'entité (« budget_label »), avec
    * $decimals décimales (0 pour les compteurs de la page).
    *
    * @param array<int|string, array{budget: float, count: int}> $budget
    * @return array<int|string, array{budget: float, count: int, budget_label: string}>
    */
   public static function budgetWithLabels(array $budget, int $entitiesId, int $decimals = 2): array {
       $config = Config::getForEntity($entitiesId);
       return array_map(static fn (array $year): array => $year + [
           'budget_label' => $config->formatAmount((float) $year['budget'], $decimals),
       ], $budget);
   }

   /**
    * CSV (separateur « ; », comme les exports de GLPI) pour le budget.
    *
    * @param list<array{type: string, name: string, user: string, start: ?string, end_of_life: string, value: float}> $rows
    */
   public static function toCsv(array $rows): string {
       $out = fopen('php://temp', 'r+');
       fputcsv($out, CsvCell::neutralizeRow([
           __('Type', 'assetsign'), __('Matériel', 'assetsign'), __('Utilisateur', 'assetsign'),
           __('Mise en service', 'assetsign'), __('Fin d\'amortissement', 'assetsign'), __('Valeur d\'achat', 'assetsign'),
       ]), ';', '"', '');
      foreach ($rows as $row) {
          fputcsv($out, CsvCell::neutralizeRow([$row['type'], $row['name'], $row['user'], (string) $row['start'], $row['end_of_life'], number_format($row['value'], 2, ',', '')]), ';', '"', '');
      }
       rewind($out);
       return "\xEF\xBB\xBF" . stream_get_contents($out);
   }

   /**
    * @return array{description: string}|array{}
    */
   public static function cronInfo(string $name): array {
       return $name === 'assetsignRenewal'
           ? ['description' => __('Renouvellement du parc : un ticket de changement mensuel listant les matériels en fin d\'amortissement (si activé)', 'assetsign')]
           : [];
   }

   /**
    * Pour chaque entite qui l'a active, un changement par mois (horizon 12 mois).
    */
   public static function cronAssetsignRenewal(CronTask $task): int {
       global $DB;

       $count = 0;
       $openChanges = null;
       $month = date('Y-m');
      foreach ($DB->request(['FROM' => Config::getTable(), 'WHERE' => ['renewal_monthly_change' => 1]]) as $config) {
         if (substr((string) ($config['renewal_last_change'] ?? ''), 0, 7) === $month) {
             continue;
         }
          $entitiesId = (int) $config['entities_id'];
          // Issue #615 : les plus anciens d'abord, sans ceux d'un changement en cours, dans la limite du
          // maximum ; le changement dit combien de matériels restent.
          $openChanges ??= self::openChanges();
          $rows = array_values(array_filter(
              self::collect(12, $entitiesId),
              static fn (array $row): bool => !isset($openChanges[RenewalLogic::key($row)])
          ));
          $chosen = array_slice($rows, 0, self::changeMax($entitiesId));
          $changeId = self::createChange($chosen, 12, $entitiesId, count($rows) - count($chosen));
          $DB->update(Config::getTable(), ['renewal_last_change' => date('Y-m-d')], ['id' => $config['id']]);
         if ($changeId > 0) {
             $count++;
             $openChanges += array_fill_keys(array_map(RenewalLogic::key(...), $chosen), $changeId);
         }
      }
       $task->addVolume($count);
       return $count > 0 ? 1 : 0;
   }
}
