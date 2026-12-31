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

use Budget;
use CommonDBTM;
use Migration;
use Session;

/**
 * Issue #509 : réglages de l'imputation du matériel au budget du service, une ligne par entité, à
 * défaut ceux de l'entité parente la plus proche. Désactivé par défaut.
 *
 * Table des correspondances : un service (groupe, catégorie, titre ou code du compte) mène à un budget
 * de GLPI ; plusieurs services peuvent mener au même. Les budgets proposés et enregistrés sont ceux
 * que l'administrateur peut lire, dans l'entité réglée, ses sous-entités visibles, ou hérités.
 */
final class BudgetSettings
{
   public const TABLE = 'glpi_plugin_assetsign_budgetsettings';
   public const MAPPINGS = 'glpi_plugin_assetsign_budgetmappings';
   public const PAGE = '/plugins/assetsign/front/budgetsettings.php';

   /**
    * Ligne propre à l'entité, sinon celle de l'ancêtre le plus proche, sinon null.
    *
    * @return array<string, mixed>|null
    */
   public static function getForEntity(int $entitiesId): ?array {
      global $DB;

      $rows = [];
      $candidates = [$entitiesId, ...array_map('intval', array_values(getAncestorsOf('glpi_entities', $entitiesId)))];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['entities_id' => $candidates]]) as $row) {
         $level = \Entity::getById((int) $row['entities_id']);
         $rows[$level === false ? 0 : (int) $level->fields['level']] = $row;
      }
      krsort($rows);

      return $rows === [] ? null : reset($rows);
   }

   /** @return array<string, mixed>|null réglages qui s'appliquent à cette entité, null si l'option est inactive */
   public static function getActive(int $entitiesId): ?array {
      $row = self::getForEntity($entitiesId);

      return (int) ($row['is_active'] ?? 0) === 1 ? $row : null;
   }

   /** @return array<string, mixed>|null */
   private static function ownRow(int $entitiesId): ?array {
      $row = self::getForEntity($entitiesId);

      return $row !== null && (int) $row['entities_id'] === $entitiesId ? $row : null;
   }

   /**
    * @param array<string, mixed> $input is_active, service_source, stock_budgets_id
    * @return string|null message d'erreur, null si tout est enregistré
    */
   public static function save(int $entitiesId, array $input): ?string {
      global $DB;

      $own = self::ownRow($entitiesId);
      $source = (string) ($input['service_source'] ?? '');
      if (!array_key_exists($source, BeneficiaryService::getSources())) {
         return __('Choisissez où lire le service de la personne.', 'assetsign');
      }
      $stock = (int) ($input['stock_budgets_id'] ?? $own['stock_budgets_id'] ?? 0);
      // Un budget déjà enregistré par quelqu'un d'autre, hors de portée ici, reste tel quel.
      if ($stock > 0 && $stock !== (int) ($own['stock_budgets_id'] ?? 0) && !self::canChooseBudget($stock, $entitiesId)) {
         return self::budgetError();
      }
      $values = [
         'is_active'        => empty($input['is_active']) ? 0 : 1,
         'service_source'   => $source,
         'stock_budgets_id' => max(0, $stock),
         'date_mod'         => date('Y-m-d H:i:s'),
      ];
      if ($own === null) {
         $DB->insert(self::TABLE, $values + ['entities_id' => $entitiesId, 'date_creation' => date('Y-m-d H:i:s')]);
      } else {
         $DB->update(self::TABLE, $values, ['id' => (int) $own['id']]);
      }
      self::logChange($entitiesId, sprintf('option %s, source %s, budget de stock %d', $values['is_active'] ? 'active' : 'inactive', $source, $stock));

      return null;
   }

   /**
    * Ajoute une correspondance, pour la source enregistrée. Un service déjà présent change de budget.
    *
    * @param array<string, mixed> $input service_id ou code, budgets_id
    * @return string|null message d'erreur, null si elle est enregistrée
    */
   public static function addMapping(int $entitiesId, array $input): ?string {
      global $DB;

      $own = self::ownRow($entitiesId);
      if ($own === null) {
         return __('Enregistrez d\'abord les réglages de cette entité.', 'assetsign');
      }
      $source = (string) $own['service_source'];
      $itemtype = BeneficiaryService::getItemtype($source);
      $code = $itemtype === null ? mb_substr(trim((string) ($input['code'] ?? '')), 0, 255) : '';
      $serviceId = $itemtype === null ? 0 : (int) ($input['service_id'] ?? 0);
      if ($itemtype === null ? $code === '' : !self::canPickService($itemtype, $serviceId)) {
         return __('Choisissez un service.', 'assetsign');
      }
      $budgetsId = (int) ($input['budgets_id'] ?? 0);
      if (!self::canChooseBudget($budgetsId, $entitiesId)) {
         return self::budgetError();
      }
      $DB->updateOrInsert(self::MAPPINGS, ['budgets_id' => $budgetsId], [
         'plugin_assetsign_budgetsettings_id' => (int) $own['id'],
         'service_source'                     => $source,
         'service_id'                         => $serviceId,
         'code'                               => $code,
      ]);
      self::logChange($entitiesId, sprintf('correspondance %s %s vers le budget %d', $source, $itemtype === null ? $code : $serviceId, $budgetsId));

      return null;
   }

   public static function deleteMapping(int $entitiesId, int $id): void {
      global $DB;

      $own = self::ownRow($entitiesId);
      if ($own !== null) {
         $DB->delete(self::MAPPINGS, ['id' => $id, 'plugin_assetsign_budgetsettings_id' => (int) $own['id']]);
         self::logChange($entitiesId, sprintf('correspondance %d supprimée', $id));
      }
   }

   /** Supprime les réglages propres de l'entité : ceux de l'entité parente s'appliquent de nouveau. */
   public static function deleteForEntity(int $entitiesId): void {
      global $DB;

      $own = self::ownRow($entitiesId);
      if ($own !== null) {
         $DB->delete(self::TABLE, ['id' => (int) $own['id']]); // correspondances : clé étrangère en cascade
         self::logChange($entitiesId, 'réglages propres supprimés');
      }
   }

   /**
    * Budget d'un service, 0 sans correspondance.
    *
    * @param array<string, mixed> $settings
    * @param array{source: string, id: int, label: string} $service
    */
   public static function budgetFor(array $settings, array $service): int {
      global $DB;

      if ($service['label'] === '') {
         return 0;
      }
      $row = $DB->request([
         'SELECT' => 'budgets_id',
         'FROM'   => self::MAPPINGS,
         'WHERE'  => [
            'plugin_assetsign_budgetsettings_id' => (int) $settings['id'],
            'service_source'                     => $service['source'],
            'service_id'                         => $service['id'],
            'code'                               => $service['id'] > 0 ? '' : $service['label'],
         ],
         'LIMIT'  => 1,
      ])->current();

      return (int) ($row['budgets_id'] ?? 0);
   }

   /** Budget existant, hors corbeille et gabarits, utilisable par un matériel de cette entité. */
   public static function isUsable(int $budgetsId, int $entitiesId): bool {
      $budget = new Budget();
      if ($budgetsId <= 0 || !$budget->getFromDB($budgetsId) || !empty($budget->fields['is_deleted']) || !empty($budget->fields['is_template'])) {
         return false;
      }
      $from = (int) $budget->fields['entities_id'];

      return $from === $entitiesId
         || (!empty($budget->fields['is_recursive']) && in_array($from, array_map('intval', getAncestorsOf('glpi_entities', $entitiesId)), true));
   }

   /** @return list<int> entité réglée et ses sous-entités, limitées à celles de l'administrateur */
   private static function visibleEntities(int $entitiesId): array {
      return array_values(array_intersect(
         array_map('intval', getSonsOf('glpi_entities', $entitiesId)),
         array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []))
      ));
   }

   private static function canChooseBudget(int $budgetsId, int $entitiesId): bool {
      if (!self::canRead(Budget::class, $budgetsId)) {
         return false;
      }
      foreach (self::visibleEntities($entitiesId) as $entity) {
         if (self::isUsable($budgetsId, $entity)) {
            return true;
         }
      }

      return false;
   }

   private static function budgetError(): string {
      return __('Choisissez un budget de cette entité que vous avez le droit de lire.', 'assetsign');
   }

   /**
    * Droit et entité de lecture d'un groupe, d'un profil, d'une catégorie ou d'un titre. Pas can() : depuis GLPI 12,
    * il répond non sur un groupe tant que la personne n'a pas ressaisi son mot de passe, demandé pour
    * gérer les groupes et les profils. Ici, seul le nom est lu, comme dans la liste déroulante de GLPI.
    */
   public static function canPickService(string $itemtype, int $id): bool {
      $item = getItemForItemtype($itemtype);

      return $item instanceof CommonDBTM && $id > 0 && $item::canView() && $item->getFromDB($id) && $item->canViewItem();
   }

   private static function canRead(string $itemtype, int $id): bool {
      $item = getItemForItemtype($itemtype);

      return $item instanceof CommonDBTM && $id > 0 && $item->getFromDB($id) && $item->can($id, READ);
   }

   /** Nom d'un budget pour la personne connectée : vide pour 0, jamais le nom d'un budget qu'elle ne peut pas lire. */
   public static function budgetName(int $budgetsId): string {
      if ($budgetsId <= 0) {
         return '';
      }
      $budget = new Budget();
      if (!$budget->getFromDB($budgetsId)) {
         return sprintf(__('Budget supprimé (n° %d)', 'assetsign'), $budgetsId);
      }

      return $budget->can($budgetsId, READ)
         ? (string) $budget->fields['name']
         : sprintf(__('Budget n° %d, non visible avec vos droits', 'assetsign'), $budgetsId);
   }

   /** Trace des réglages : qui, quelle entité, quoi. */
   private static function logChange(int $entitiesId, string $what): void {
      \Toolbox::logInFile('assetsign', sprintf("Budgets par service, entité %d, utilisateur %d : %s\n", $entitiesId, (int) Session::getLoginUserID(), $what));
   }

   /** @return array<string, mixed> résumé pour l'onglet Général */
   public static function summary(int $entitiesId): array {
      $row = self::getForEntity($entitiesId);

      return ['is_active' => (int) ($row['is_active'] ?? 0) === 1];
   }

   /** @return array<string, mixed> données de la page de réglages */
   public static function display(int $entitiesId): array {
      $row = self::getForEntity($entitiesId);
      $own = $row !== null && (int) $row['entities_id'] === $entitiesId;
      $source = (string) ($row['service_source'] ?? BeneficiaryService::SOURCE_GROUP);
      $itemtype = BeneficiaryService::getItemtype($source);
      $entities = self::visibleEntities($entitiesId);
      $dropdown = static fn (string $type, string $name, int $value): string => (string) $type::dropdown([
         'name' => $name, 'value' => $value, 'entity' => $entities, 'display' => false, 'width' => '100%',
      ]);
      $stock = (int) ($own ? $row['stock_budgets_id'] : 0);
      // Budget de stock hors de portée : affiché sans son nom, et non modifiable ici.
      $stockLocked = $stock > 0 && !self::canRead(Budget::class, $stock) && Budget::getById($stock) !== false;

      return [
         'own'            => $own,
         'inherited_from' => $row !== null && !$own ? \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']) : '',
         'is_active'      => (int) ($row['is_active'] ?? 0) === 1,
         'source'         => $source,
         'sources'        => BeneficiaryService::getSources(),
         'is_code'        => $itemtype === null,
         'mappings'       => $row === null ? [] : self::mappings($row),
         'others'         => $row === null ? 0 : countElementsInTable(self::MAPPINGS, [
            'plugin_assetsign_budgetsettings_id' => (int) $row['id'], 'NOT' => ['service_source' => $source],
         ]),
         'stock_name'     => self::budgetName((int) ($row['stock_budgets_id'] ?? 0)),
         'stock_locked'   => $stockLocked,
         'can_budgets'    => (bool) Budget::canView(),
         'stock_dropdown_safe_html'   => $stockLocked ? '' : $dropdown(Budget::class, 'stock_budgets_id', $stock),
         'budget_dropdown_safe_html'  => $dropdown(Budget::class, 'budgets_id', 0),
         'service_dropdown_safe_html' => $itemtype === null ? '' : $dropdown($itemtype, 'service_id', 0),
      ];
   }

   /**
    * @param array<string, mixed> $settings
    * @return list<array{id: int, service: string, budget: string, usable: bool}>
    */
   private static function mappings(array $settings): array {
      global $DB;

      $source = (string) $settings['service_source'];
      $rows = [];
      foreach ($DB->request(['FROM' => self::MAPPINGS, 'WHERE' => ['plugin_assetsign_budgetsettings_id' => (int) $settings['id'], 'service_source' => $source]]) as $row) {
         $id = (int) $row['service_id'];
         $itemtype = BeneficiaryService::getItemtype($source);
         $service = $itemtype === null ? (string) $row['code'] : BeneficiaryService::objectName($source, $id);
         if ($service === '') {
            $service = sprintf(__('Service supprimé (n° %d)', 'assetsign'), $id);
         } else if ($itemtype !== null && !self::canPickService($itemtype, $id)) {
            $service = sprintf(__('Service n° %d, non visible avec vos droits', 'assetsign'), $id);
         }
         $budget = Budget::getById((int) $row['budgets_id']);
         $rows[] = [
            'id'      => (int) $row['id'],
            'service' => $service,
            'budget'  => self::budgetName((int) $row['budgets_id']),
            'usable'  => $budget !== false && empty($budget->fields['is_deleted']),
         ];
      }
      usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['service'], $b['service']));

      return $rows;
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_active` tinyint NOT NULL DEFAULT 0,
                `service_source` varchar(50) NOT NULL DEFAULT \'' . BeneficiaryService::SOURCE_GROUP . '\',
                `stock_budgets_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`),
                KEY `stock_budgets_id` (`stock_budgets_id`),
                KEY `date_creation` (`date_creation`),
                KEY `date_mod` (`date_mod`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
      if (!$DB->tableExists(self::MAPPINGS)) {
         $migration->displayMessage('Création de la table ' . self::MAPPINGS);
         $DB->doQuery('CREATE TABLE `' . self::MAPPINGS . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_budgetsettings_id` int unsigned NOT NULL,
                `service_source` varchar(50) NOT NULL DEFAULT \'\',
                `service_id` int unsigned NOT NULL DEFAULT 0,
                `code` varchar(255) NOT NULL DEFAULT \'\',
                `budgets_id` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_budgetsettings_id`,`service_source`,`service_id`,`code`),
                KEY `budgets_id` (`budgets_id`),
                CONSTRAINT `fk_budgetmapping_settings` FOREIGN KEY (`plugin_assetsign_budgetsettings_id`) REFERENCES `' . self::TABLE . '` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
