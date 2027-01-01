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
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Compat\ReAuthentication;
use Location;
use Log;
use Migration;
use Session;
use User;

/**
 * Issue #673 : regroupement d'une personne ou d'un lieu, un seul par fiche (clé unique en base). Il se choisit
 * dans le formulaire de la fiche ou par l'action groupée « Modifier » ; les deux passent par onTargetUpdate().
 *
 * Un lieu sans regroupement prend celui du lieu qui le contient, et ainsi de suite : on règle un bâtiment, pas
 * chaque bureau. Rien n'est recopié : changer le bâtiment change ses bureaux, et l'origine est toujours dite.
 *
 * Droits : lecture des attributions pour voir ; modification des attributions et de la fiche pour choisir.
 */
final class GroupingAllocation
{
   public const TABLE = 'glpi_plugin_assetsign_groupingallocations';

   public const FIELD = 'plugin_assetsign_groupings_id';

   /** Colonne et critère « Regroupement » des utilisateurs et des lieux. */
   public const SEARCH_OPTION = 5673;

   // --------------------------------------------------------------------------------- Lecture

   public static function countUses(int $groupingId): int {
      return countElementsInTable(self::TABLE, [self::FIELD => $groupingId]);
   }

   /** Regroupement choisi pour cette fiche, sans héritage ; 0 si aucun. */
   public static function chosenFor(CommonDBTM $target): int {
      return self::chosen($target::class, [$target->getID()])[$target->getID()] ?? 0;
   }

   /**
    * @param list<int>|null $ids toutes les fiches de ce type si null
    * @return array<int, int> fiche => regroupement choisi
    */
   public static function chosen(string $itemtype, ?array $ids = null): array {
      global $DB;

      $where = ['itemtype' => $itemtype];
      if ($ids !== null) {
         $where['items_id'] = $ids === [] ? [0] : $ids;
      }
      $chosen = [];
      foreach ($DB->request(['SELECT' => ['items_id', self::FIELD], 'FROM' => self::TABLE, 'WHERE' => $where]) as $row) {
         $chosen[(int) $row['items_id']] = (int) $row[self::FIELD];
      }

      return $chosen;
   }

   /**
    * Regroupement de chaque lieu, héritage compris.
    *
    * @param array<int, int> $parents lieu => lieu qui le contient (0 : aucun)
    * @param array<int, int> $chosen lieu => regroupement choisi
    * @return array<int, array{grouping: int, origin: int}> origin : lieu où le choix a été fait
    */
   public static function resolveLocations(array $parents, array $chosen): array {
      $resolved = [];
      foreach (array_keys($parents) as $id) {
         $path = [];
         $current = $id;
         while ($current > 0 && !isset($resolved[$current]) && !isset($chosen[$current]) && !isset($path[$current])) {
            $path[$current] = true;
            $current = $parents[$current] ?? 0;
         }
         $found = $resolved[$current]
            ?? (isset($chosen[$current]) ? ['grouping' => $chosen[$current], 'origin' => $current] : ['grouping' => 0, 'origin' => 0]);
         foreach ([...array_keys($path), $id] as $step) {
            $resolved[$step] = $found;
         }
      }

      return $resolved;
   }

   /** @return array<int, array{grouping: int, origin: int}> regroupement de chaque lieu de GLPI, héritage compris */
   public static function allLocations(): array {
      global $DB;

      $parents = [];
      foreach ($DB->request(['SELECT' => ['id', 'locations_id'], 'FROM' => Location::getTable()]) as $row) {
         $parents[(int) $row['id']] = (int) $row['locations_id'];
      }

      return self::resolveLocations($parents, self::chosen(Location::class));
   }

   /**
    * Issue #711 : regroupement de chaque personne, ou de chaque lieu (héritage compris). Sans regroupement,
    * la fiche n'y est pas.
    *
    * @return array<int, int> fiche => regroupement
    */
   public static function groupingsOf(string $itemtype): array {
      return $itemtype === Location::class
         ? array_filter(array_map(static fn (array $place): int => $place['grouping'], self::allLocations()))
         : self::chosen($itemtype);
   }

   /** @return array{grouping: int, origin: int} choix du plus proche lieu qui contient celui-ci */
   private static function inheritedBy(Location $location): array {
      global $DB;

      $ancestors = array_values(array_map('intval', getAncestorsOf(Location::getTable(), $location->getID())));
      if ($ancestors === []) {
         return ['grouping' => 0, 'origin' => 0];
      }
      $parents = [];
      foreach ($DB->request(['SELECT' => ['id', 'locations_id'], 'FROM' => Location::getTable(), 'WHERE' => ['id' => $ancestors]]) as $row) {
         $parents[(int) $row['id']] = (int) $row['locations_id'];
      }

      return self::resolveLocations($parents, self::chosen(Location::class, $ancestors))[(int) $location->fields['locations_id']]
         ?? ['grouping' => 0, 'origin' => 0];
   }

   // ----------------------------------------------------------------------------------- Choix

   /** L'option est active dans une entité de cette personne ou de ce lieu. */
   public static function isAvailableFor(CommonDBTM $target): bool {
      return in_array($target::class, Grouping::TARGETS, true) && Grouping::enabledEntities(Grouping::entitiesOf($target)) !== [];
   }

   /** Un regroupement que l'on ne voit pas n'est ni nommé, ni remplacé. */
   private static function isVisible(int $groupingId): bool {
      return $groupingId === 0 || isset(Grouping::choices()[$groupingId]);
   }

   private static function canAssign(CommonDBTM $target): bool {
      return (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE)
         && (bool) $target->can($target->getID(), UPDATE)
         && self::isAvailableFor($target)
         && self::isVisible(self::chosenFor($target));
   }

   /** Enregistre, change ou retire (0) le regroupement. L'appelant a vérifié les droits et le choix. */
   private static function save(CommonDBTM $target, int $from, int $to): void {
      global $DB;

      $key = ['itemtype' => $target::class, 'items_id' => $target->getID()];
      if ($to === 0) {
         $DB->delete(self::TABLE, $key);
      } else {
         $now = date('Y-m-d H:i:s');
         $created = $from === 0 ? ['date_creation' => $now] : [];
         $DB->updateOrInsert(self::TABLE, $key + [self::FIELD => $to, 'date_mod' => $now] + $created, $key);
      }
      $names = Grouping::choices();
      Log::history($target->getID(), $target::class, ['0', '', sprintf(
         __('Regroupement : %1$s, avant : %2$s', 'assetsign'),
         $names[$to] ?? __('Aucun', 'assetsign'),
         $names[$from] ?? __('Aucun', 'assetsign')
      )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   /**
    * Hook de modification d'un utilisateur ou d'un lieu : enregistre le regroupement envoyé par la fiche ou
    * par « Modifier ». Ce n'est pas une colonne de GLPI ; un refus annule la modification et l'explique.
    */
   public static function onTargetUpdate(CommonDBTM $target): void {
      if (!is_array($target->input) || !array_key_exists(self::FIELD, $target->input)) {
         return;
      }
      $value = filter_var($target->input[self::FIELD], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
      $current = self::chosenFor($target);
      if ($value === $current) {
         return;
      }
      $error = '';
      if ($value === false) {
         $error = __('Choisissez un regroupement, ou « Aucun » pour le retirer.', 'assetsign');
      } else if (!self::canAssign($target)) {
         $error = sprintf(__('Vous ne pouvez pas changer le regroupement de %s.', 'assetsign'), $target->getName());
      } else if ($value !== 0 && !isset(Grouping::choices(Grouping::entitiesOf($target))[$value])) {
         $error = sprintf(__('Ce regroupement ne vaut pas pour l\'entité de %s.', 'assetsign'), $target->getName());
      }
      if ($error === '') {
         self::save($target, $current, (int) $value);

         return;
      }
      Session::addMessageAfterRedirect(htmlescape($error), true, ERROR);
      $target->input = false;
   }

   /** Hook de suppression définitive d'un utilisateur ou d'un lieu. */
   public static function onTargetPurge(CommonDBTM $target): void {
      global $DB;

      $DB->delete(self::TABLE, ['itemtype' => $target::class, 'items_id' => $target->getID()]);
   }

   public static function replaceGrouping(int $oldId, int $newId): void {
      global $DB;

      $where = [self::FIELD => $oldId];
      if ($newId > 0 && $newId !== $oldId && (new Grouping())->getFromDB($newId)) {
         $DB->update(self::TABLE, [self::FIELD => $newId], $where);
      } else {
         $DB->delete(self::TABLE, $where);
      }
   }

   // ------------------------------------------------------------------------------- Affichage

   /**
    * Champ « Regroupement » du formulaire d'un utilisateur ou d'un lieu (hook POST_ITEM_FORM), enregistré par
    * le bouton de la fiche. Null si rien n'est à montrer.
    *
    * @return array<string, mixed>|null
    */
   public static function formField(CommonDBTM $item): ?array {
      global $CFG_GLPI;

      if ($item->isNewItem() || !Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) || !self::isAvailableFor($item)) {
         return null;
      }
      $current = self::chosenFor($item);
      $visible = Grouping::choices();
      $canUpdate = $item instanceof User
         ? ReAuthentication::canUpdateUser(new User(), $item->getID())
         : (bool) $item->can($item->getID(), UPDATE);
      $inherited = $item instanceof Location ? self::inheritedBy($item) : ['grouping' => 0, 'origin' => 0];
      // Un regroupement déjà choisi reste dans la liste, même s'il ne vaut plus pour cette entité.
      $choices = Grouping::choices(Grouping::entitiesOf($item)) + array_intersect_key($visible, [$current => true]);

      return [
         'field'       => self::FIELD,
         'is_location' => $item instanceof Location,
         'can_edit'    => $canUpdate && (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE) && self::isVisible($current),
         'choices'     => [0 => __('Aucun', 'assetsign')] + $choices,
         'current'     => $current,
         'name'        => $visible[$current] ?? '',
         'is_hidden'   => !self::isVisible($current),
         'inherited'   => $current === 0 ? ($visible[$inherited['grouping']] ?? '') : '',
         'origin'      => $inherited['origin'] > 0 ? (string) Dropdown::getDropdownName(Location::getTable(), $inherited['origin']) : '',
         'stats_url'   => isset($visible[$current ?: $inherited['grouping']]) && GroupingReport::getMenuContent() !== false
            ? $CFG_GLPI['root_doc'] . GroupingReport::PAGE . '?grouping=' . ($current ?: $inherited['grouping'])
            : '',
      ];
   }

   /**
    * Liste affichée par l'action « Modifier » des utilisateurs et des lieux.
    *
    * @param array<string, mixed> $searchOption
    * @return bool false si ce champ n'est pas le regroupement
    */
   public static function showMassiveUpdateField(array $searchOption): bool {
      if (($searchOption['table'] ?? '') !== Grouping::getTable()) {
         return false;
      }
      TemplateRenderer::getInstance()->display('@assetsign/_grouping_massive_action.html.twig', [
         'field'   => self::FIELD,
         'choices' => Grouping::choices(),
      ]);

      return true;
   }

   /**
    * Colonne et critère « Regroupement » des listes d'utilisateurs et de lieux : le choix fait dans la fiche.
    *
    * @return list<array<string, mixed>>
    */
   public static function searchOptionsFor(string $itemtype): array {
      if (!in_array($itemtype, Grouping::TARGETS, true)
         || !Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)
         || Grouping::activeEntities() === []
      ) {
         return [];
      }

      return [[
         'id'            => self::SEARCH_OPTION,
         'table'         => Grouping::getTable(),
         'field'         => 'completename',
         'name'          => Grouping::getTypeName(1),
         'datatype'      => 'dropdown',
         'massiveaction' => (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE),
         'joinparams'    => [
            'beforejoin' => ['table' => self::TABLE, 'joinparams' => ['jointype' => 'itemtype_item']],
            // Un regroupement d'une entité que l'on ne voit pas n'est pas nommé.
            'condition'  => getEntitiesRestrictCriteria('NEWTABLE', '', '', true),
         ],
      ]];
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `' . self::FIELD . '` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `item` (`itemtype`, `items_id`),
                KEY `' . self::FIELD . '` (`' . self::FIELD . '`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
