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
use CommonDropdown;
use CommonTreeDropdown;
use Glpi\Application\View\TemplateRenderer;
use Location;
use Migration;
use Profile_User;
use Session;
use User;

/**
 * Issue #673 : regroupement (« Informatique > Projets »), pour compter les lieux, les personnes et le
 * matériel par direction ou par service. Intitulé de GLPI à plusieurs niveaux, par entité, avec un
 * responsable. Proposé tant qu'une entité a activé l'option (Config::enable_groupings).
 *
 * Le choix fait pour une personne ou un lieu est dans GroupingAllocation, le calcul dans GroupingStats, la
 * page dans GroupingReport.
 */
class Grouping extends CommonTreeDropdown
{
   /** Ce qui peut appartenir à un regroupement. */
   public const TARGETS = [User::class, Location::class];

   private const MANAGER_OPTION = 673;

   private const COLOR_OPTION = 703;

   public static function getTypeName($nb = 0): string {
      return _n('Regroupement', 'Regroupements', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-sitemap';
   }

   public static function getSectorizedDetails(): array {
      return ['config', CommonDropdown::class, self::class];
   }

   public function post_getEmpty(): void {
      $this->fields['is_recursive'] = 1;
   }

   /** @return list<array<string, mixed>> */
   public function getAdditionalFields(): array {
      return [
         ...parent::getAdditionalFields(),
         ['name' => 'users_id', 'label' => __('Responsable du regroupement', 'assetsign'), 'type' => 'UserDropdown', 'right' => 'all', 'list' => true],
         ['name' => 'color', 'label' => __('Couleur sur les plans', 'assetsign'), 'type' => 'assetsign_color'],
      ];
   }

   /** @return array<int, array<string, mixed>> */
   public function rawSearchOptions(): array {
      return array_merge(parent::rawSearchOptions(), [[
         'id'        => (string) self::MANAGER_OPTION,
         'table'     => 'glpi_users',
         'field'     => 'name',
         'linkfield' => 'users_id',
         'name'      => __('Responsable du regroupement', 'assetsign'),
         'datatype'  => 'dropdown',
         'right'     => 'all',
      ], [
         'id'            => (string) self::COLOR_OPTION,
         'table'         => self::getTable(),
         'field'         => 'color',
         'name'          => __('Couleur sur les plans', 'assetsign'),
         'datatype'      => 'color',
         'massiveaction' => false,
      ]]);
   }

   // --------------------------------------------------------------------------------- Couleur

   /** Issue #703 : « #rrggbb », ou vide si ce n'est pas une couleur. */
   public static function color(mixed $value): string {
      return is_string($value) && preg_match('/\A#[0-9a-f]{6}\z/i', $value) === 1 ? strtolower($value) : '';
   }

   public function displaySpecificTypeField($ID, $field = [], array $options = []) {
      if (($field['type'] ?? '') === 'assetsign_color') {
         TemplateRenderer::getInstance()->display('@assetsign/_grouping_color.html.twig', [
            'color' => self::color($this->fields['color'] ?? ''),
         ]);
      }
   }

   public function prepareInputForAdd($input) {
      return self::cleanColor(parent::prepareInputForAdd($input));
   }

   public function prepareInputForUpdate($input) {
      return self::cleanColor(parent::prepareInputForUpdate($input));
   }

   /**
    * Le champ couleur du navigateur n'est jamais vide : c'est la case de la fiche qui dit si elle compte.
    *
    * @param array<string, mixed>|false $input
    * @return array<string, mixed>|false
    */
   private static function cleanColor(array|false $input): array|false {
      if ($input !== false && array_key_exists('color', $input)) {
         $input['color'] = ($input['_has_color'] ?? true) ? self::color($input['color']) : '';
      }

      return $input;
   }

   /**
    * Nom complet et couleur des regroupements que la personne connectée peut voir, par nom.
    *
    * @param list<int> $ids
    * @return array<int, array{id: int, name: string, color: string}>
    */
   public static function described(array $ids): array {
      global $DB;

      if ($ids === []) {
         return [];
      }
      $table = self::getTable();
      $found = [];
      foreach ($DB->request([
         'SELECT' => ['id', 'completename', 'color'],
         'FROM'   => $table,
         'WHERE'  => [['id' => $ids], getEntitiesRestrictCriteria($table, '', '', true)],
         'ORDER'  => ['completename', 'id'],
      ]) as $row) {
         $id = (int) $row['id'];
         $found[$id] = ['id' => $id, 'name' => (string) $row['completename'], 'color' => self::color($row['color'])];
      }

      return $found;
   }

   // ---------------------------------------------------------------------------------- Option

   /**
    * Une entité a activé l'option. Ligne lue en entier et champ facultatif : appelée par le menu, elle ne
    * doit pas échouer entre la copie d'une nouvelle version et sa mise à jour en base.
    */
   public static function isUsedAnywhere(): bool {
      global $DB;

      foreach ($DB->request(['FROM' => Config::getTable()]) as $row) {
         if (!empty($row['enable_groupings'])) {
            return true;
         }
      }

      return false;
   }

   /**
    * @param list<int> $entities
    * @return list<int> celles qui utilisent les regroupements
    */
   public static function enabledEntities(array $entities): array {
      if (!self::isUsedAnywhere()) {
         return [];
      }
      $enabled = [];
      foreach (StockCount::groupByConfig($entities) as $group) {
         if (!empty($group['config']->fields['enable_groupings'])) {
            array_push($enabled, ...$group['entities']);
         }
      }

      return $enabled;
   }

   /** @return list<int> entités actives de la session qui utilisent les regroupements */
   public static function activeEntities(): array {
      return self::enabledEntities(array_map('intval', array_values((array) ($_SESSION['glpiactiveentities'] ?? []))));
   }

   // ----------------------------------------------------------------------------------- Choix

   /** @return list<int> entité d'un lieu ; entité par défaut et entités des habilitations d'une personne */
   public static function entitiesOf(CommonDBTM $target): array {
      $entities = [(int) ($target->fields['entities_id'] ?? 0)];
      if ($target instanceof User) {
         $entities = [...$entities, ...array_map('intval', Profile_User::getUserEntities($target->getID(), true))];
      }

      return array_values(array_unique($entities));
   }

   /**
    * Regroupements que la personne connectée peut choisir ; avec $entities, ceux qui valent aussi dans une
    * de ces entités.
    *
    * @param list<int>|null $entities
    * @return array<int, string> nom complet
    */
   public static function choices(?array $entities = null): array {
      global $DB;

      $table = self::getTable();
      $where = [getEntitiesRestrictCriteria($table, '', '', true)];
      if ($entities !== null) {
         $where[] = getEntitiesRestrictCriteria($table, '', $entities, true);
      }
      $choices = [];
      foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => ['completename', 'id']]) as $row) {
         $choices[(int) $row['id']] = (string) $row['completename'];
      }

      return $choices;
   }

   // --------------------------------------------------------------------- Suppression et fusion

   public function isUsed(): bool {
      return GroupingAllocation::countUses($this->getID()) > 0;
   }

   /**
    * Suppression : les personnes et les lieux passent au regroupement choisi pour le remplacer, sinon ils
    * n'en ont plus. Les regroupements contenus montent d'un niveau (CommonTreeDropdown::pre_deleteItem()).
    */
   public function cleanDBonPurge(): void {
      GroupingAllocation::replaceGrouping($this->getID(), (int) ($this->input['_replace_by'] ?? 0));
   }

   /** Compte supprimé définitivement : le regroupement reste, sans responsable. */
   public static function onManagerPurge(User $user): void {
      global $DB;

      $DB->update(self::getTable(), ['users_id' => 0], ['users_id' => $user->getID()]);
   }

   /** @return array{list_url: string, stats_url: string}|null liens des réglages, quand l'option est active */
   public static function configLinks(Config $config): ?array {
      global $CFG_GLPI;

      return empty($config->fields['enable_groupings']) ? null : [
         'list_url'  => (bool) Session::haveRight(self::$rightname, READ) ? self::getSearchURL() : '',
         'stats_url' => GroupingReport::getMenuContent() !== false ? $CFG_GLPI['root_doc'] . GroupingReport::PAGE : '',
      ];
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::getTable();
      if ($DB->tableExists($table)) {
         if (!$DB->fieldExists($table, 'color')) {
            // Issue #703 : même colonne, à la même place, que dans une installation neuve.
            $migration->addField($table, 'color', "varchar(7) NOT NULL DEFAULT ''", ['after' => 'users_id']);
            $migration->migrationOneTable($table);
         }

         return;
      }
      $migration->displayMessage('Création de la table ' . $table);
      $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 0,
                `name` varchar(255) DEFAULT NULL,
                `completename` text,
                `comment` text,
                `plugin_assetsign_groupings_id` int unsigned NOT NULL DEFAULT 0,
                `level` int NOT NULL DEFAULT 0,
                `ancestors_cache` longtext,
                `sons_cache` longtext,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `color` varchar(7) NOT NULL DEFAULT '',
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `name` (`name`),
                KEY `plugin_assetsign_groupings_id` (`plugin_assetsign_groupings_id`),
                KEY `users_id` (`users_id`),
                KEY `level` (`level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      // Responsable visible dans la liste des intitulés dès le premier jour.
      $DB->insert('glpi_displaypreferences', [
         'itemtype' => self::class, 'num' => self::MANAGER_OPTION, 'rank' => 1, 'users_id' => 0, 'interface' => 'central',
      ]);
   }
}
