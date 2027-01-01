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
use Glpi\Application\View\TemplateRenderer;
use Location;
use Migration;
use Session;
use User;

/**
 * Issue #611 : profil de dotation, le matériel attendu pour une personne ou un lieu (« Directeur » :
 * 1 ordinateur portable et 1 téléphone). Intitulé de GLPI, comme les kits (Kit) : le kit dit ce que l'on
 * remet ensemble sur une fiche, le profil ce que la personne ou le lieu doit avoir au total.
 *
 * Lignes attendues en JSON (`item_lines`) : [{itemtype, types_id, quantity}], `types_id` à 0 pour tous
 * les types de ce matériel. Le choix du profil est dans EquipmentAllocation, le calcul dans
 * EquipmentCompliance. Sans profil actif, ni page, ni onglet, ni colonne dans les listes.
 */
class EquipmentProfile extends CommonDropdown
{
   /** Ce qu'un profil peut décrire. */
   public const TARGETS = [User::class, Location::class];

   public const MAX_LINES = 50;
   public const MAX_QUANTITY = 999;
   /** Issue #695 : personnes prévues dans un lieu. */
   public const MAX_PEOPLE = 9999;

   /** Colonnes de la liste (issue #647) : ce que le profil décrit, actif, et le lien vers qui l'a. */
   private const LIST_COLUMNS = [612, 611, 613];

   /** Réglage noté une fois ces colonnes proposées : une colonne retirée ensuite n'est jamais remise. */
   public const COLUMNS_KEY = 'equipment_profile_columns';

   public static function getTypeName($nb = 0): string {
      return _n('Profil de dotation', 'Profils de dotation', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-list-check';
   }

   public static function getSectorizedDetails(): array {
      return ['config', CommonDropdown::class, self::class];
   }

   public function post_getEmpty(): void {
      $this->fields['is_active'] = 1;
      $this->fields['is_recursive'] = 1;
      $this->fields['target_itemtype'] = User::class;
      $this->fields['count_assigned'] = 0;
      $this->fields['expected_people'] = null;
      $this->fields['max_exemption_days'] = EquipmentExemption::DEFAULT_DAYS;
   }

   /** @return array<string, string> */
   public static function targetLabels(): array {
      return [User::class => User::getTypeName(1), Location::class => Location::getTypeName(1)];
   }

   // ----------------------------------------------------------------------------------- Lignes

   /** @return list<array{itemtype: string, types_id: int, quantity: int}> */
   public function getLines(): array {
      return self::decodeLines((string) ($this->fields['item_lines'] ?? ''));
   }

   /** @return list<array{itemtype: string, types_id: int, quantity: int}> */
   public static function decodeLines(string $json): array {
      $decoded = json_decode($json, true);
      $lines = [];
      foreach (is_array($decoded) ? $decoded : [] as $line) {
         if (is_array($line) && is_string($line['itemtype'] ?? null) && (int) ($line['quantity'] ?? 0) > 0) {
            $lines[] = [
               'itemtype' => $line['itemtype'],
               'types_id' => max(0, (int) ($line['types_id'] ?? 0)),
               'quantity' => (int) $line['quantity'],
            ];
         }
      }

      return $lines;
   }

   /**
    * Lignes envoyées par le formulaire (« Computer:3 » et sa quantité). Un choix inconnu est écarté, sauf
    * s'il était déjà dans le profil (type supprimé depuis) ; deux lignes identiques sont additionnées.
    *
    * @param array<array-key, mixed> $choices
    * @param array<array-key, mixed> $quantities
    * @return list<array{itemtype: string, types_id: int, quantity: int}>
    */
   private function parseLines(array $choices, array $quantities): array {
      $known = array_fill_keys(array_map(self::choiceOf(...), $this->isNewItem() ? [] : $this->getLines()), true);
      foreach (StockThreshold::typeChoices() as $group) {
         $known += $group['choices'];
      }
      $lines = [];
      foreach ($choices as $index => $choice) {
         $quantity = is_scalar($quantities[$index] ?? null) ? (int) $quantities[$index] : 0;
         if (!is_string($choice) || !isset($known[$choice]) || $quantity <= 0) {
            continue;
         }
         if (!isset($lines[$choice]) && count($lines) >= self::MAX_LINES) {
            break;
         }
         $separator = (int) strrpos($choice, ':');
         $lines[$choice] = [
            'itemtype' => substr($choice, 0, $separator),
            'types_id' => (int) substr($choice, $separator + 1),
            'quantity' => min(self::MAX_QUANTITY, ($lines[$choice]['quantity'] ?? 0) + $quantity),
         ];
      }

      return array_values($lines);
   }

   /** @param array{itemtype: string, types_id: int} $line */
   private static function choiceOf(array $line): string {
      return $line['itemtype'] . ':' . $line['types_id'];
   }

   /** Libellé d'une ligne : « Ordinateur : Portable », « Ordinateur : tous les types ». */
   public static function lineLabel(string $itemtype, int $typesId): string {
      if (!in_array($itemtype, Config::getAllManageableItemtypes(), true) || !is_a($itemtype, CommonDBTM::class, true)) {
         return __('Type de matériel désactivé ou supprimé', 'assetsign');
      }
      $label = $itemtype::getTypeName(1);
      if ($typesId <= 0) {
         return sprintf(__('%s : tous les types', 'assetsign'), $label);
      }
      $typeClass = (new $itemtype())->getTypeClass();
      $type = $typeClass === null ? null : new $typeClass();
      $name = $type !== null && $type->getFromDB($typesId)
         ? (string) $type->fields['name']
         : sprintf(__('type supprimé (n° %d)', 'assetsign'), $typesId);

      return sprintf(__('%1$s : %2$s', 'assetsign'), $label, $name);
   }

   // --------------------------------------------------------------------------------- Formulaire

   public function getAdditionalFields(): array {
      return [
         ['name' => 'is_active', 'label' => __('Actif', 'assetsign'), 'type' => 'bool'],
         ['name' => 'target_itemtype', 'label' => __('Ce profil décrit', 'assetsign'), 'type' => 'assetsign_target'],
         ['name' => 'item_lines', 'label' => __('Matériel attendu', 'assetsign'), 'type' => 'assetsign_lines', 'form_params' => ['full_width' => true]],
         ['name' => 'max_exemption_days', 'label' => __('Durée maximale d\'une dérogation (jours)', 'assetsign'), 'type' => 'assetsign_exemption'],
      ];
   }

   public function displaySpecificTypeField($ID, $field = [], array $options = []) {
      $type = $field['type'] ?? '';
      if ($type === 'assetsign_target') {
         TemplateRenderer::getInstance()->display('@assetsign/_equipment_profile_fields.html.twig', [
            'field'          => 'target',
            'targets'        => self::targetLabels(),
            'target'         => (string) ($this->fields['target_itemtype'] ?? User::class),
            'count_assigned' => !empty($this->fields['count_assigned']),
            'expected_people' => $this->fields['expected_people'] ?? '',
            'max_people'     => self::MAX_PEOPLE,
            'uses'           => $this->isNewItem() ? 0 : EquipmentAllocation::countUses($this->getID()),
         ]);
      } else if ($type === 'assetsign_exemption') {
         TemplateRenderer::getInstance()->display('@assetsign/_equipment_profile_fields.html.twig', [
            'field'    => 'exemption',
            'days'     => (int) ($this->fields['max_exemption_days'] ?? EquipmentExemption::DEFAULT_DAYS),
            'max_days' => EquipmentExemption::MAX_DAYS,
         ]);
      } else if ($type === 'assetsign_lines') {
         $choices = StockThreshold::typeChoices();
         $known = array_merge(...array_column($choices, 'choices'));
         $lines = [];
         foreach ($this->isNewItem() ? [] : $this->getLines() as $line) {
            $choice = self::choiceOf($line);
            $lines[] = [
               'choice'   => $choice,
               'quantity' => $line['quantity'],
               'missing'  => isset($known[$choice]) ? '' : self::lineLabel($line['itemtype'], $line['types_id']),
            ];
         }
         TemplateRenderer::getInstance()->display('@assetsign/_equipment_profile_fields.html.twig', [
            'field'        => 'lines',
            'lines'        => $lines,
            'choices'      => $choices,
            'max_quantity' => self::MAX_QUANTITY,
         ]);
      }
   }

   public function prepareInputForAdd($input) {
      $input = parent::prepareInputForAdd($input);

      return is_array($input) ? $this->cleanInput($input + ['target_itemtype' => User::class]) : false;
   }

   public function prepareInputForUpdate($input) {
      $input = parent::prepareInputForUpdate($input);
      $input = is_array($input) ? $this->cleanInput($input) : false;
      if (is_array($input) && array_key_exists('expected_people', $input)) {
         if ($input['expected_people'] === null) {
            $input['expected_people'] = 'NULL';
         } else {
            // GLPI compare avec « != » : vide et 0 lui paraissent identiques.
            $this->fields['expected_people'] ??= '';
         }
      }

      return $input;
   }

   /**
    * @param array<string, mixed> $input
    * @return array<string, mixed>|false
    */
   private function cleanInput(array $input): array|false {
      if (array_key_exists('target_itemtype', $input)) {
         if (!in_array($input['target_itemtype'], self::TARGETS, true)) {
            unset($input['target_itemtype']);
         } else if (!$this->isNewItem()
            && $input['target_itemtype'] !== $this->fields['target_itemtype']
            && EquipmentAllocation::countUses($this->getID()) > 0
         ) {
            Session::addMessageAfterRedirect(htmlescape(__('Ce profil est déjà attribué : créez un autre profil pour changer ce qu\'il décrit.', 'assetsign')), false, ERROR);

            return false;
         }
      }
      if (array_key_exists('count_assigned', $input)) {
         $input['count_assigned'] = empty($input['count_assigned']) ? 0 : 1;
      }
      if (array_key_exists('expected_people', $input)) {
         $people = self::parsePeople($input['expected_people']);
         if ($people === false) {
            Session::addMessageAfterRedirect(htmlescape(sprintf(
               __('Nombre de personnes prévu : indiquez un nombre de 0 à %d, ou rien pour ne pas le contrôler.', 'assetsign'),
               self::MAX_PEOPLE
            )), false, ERROR);

            return false;
         }
         $input['expected_people'] = $people;
      }
      if (array_key_exists('max_exemption_days', $input)) {
         $days = $input['max_exemption_days'];
         if ((!is_int($days) && !(is_string($days) && ctype_digit($days))) || (int) $days < 0 || (int) $days > EquipmentExemption::MAX_DAYS) {
            Session::addMessageAfterRedirect(htmlescape(sprintf(
               __('Durée maximale d\'une dérogation : indiquez un nombre de jours de 0 à %d.', 'assetsign'),
               EquipmentExemption::MAX_DAYS
            )), false, ERROR);

            return false;
         }
         $input['max_exemption_days'] = (int) $days;
      }
      if (array_key_exists('_lines_type', $input)) {
         $input['item_lines'] = json_encode($this->parseLines((array) $input['_lines_type'], (array) ($input['_lines_quantity'] ?? [])));
      } else if (array_key_exists('item_lines', $input)) {
         $given = is_string($input['item_lines']) ? $input['item_lines'] : (string) json_encode($input['item_lines']);
         $lines = self::decodeLines($given);
         $input['item_lines'] = json_encode($this->parseLines(array_map(self::choiceOf(...), $lines), array_column($lines, 'quantity')));
      }

      return $input;
   }

   /** @return int|null|false null si vide (pas de contrôle), false si la valeur n'est pas acceptée */
   private static function parsePeople(mixed $value): int|null|false {
      if ($value === null || $value === '') {
         return null;
      }

      return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_PEOPLE]]);
   }

   /** La page de suivi apparaît dans le menu avec le premier profil ; un message dit comment le donner. */
   public function post_addItem(): void {
      unset($_SESSION['glpimenu']);
      $target = (string) ($this->fields['target_itemtype'] ?? User::class);
      if (empty($this->input['_no_message']) && EquipmentAllocation::canViewTarget($target)) {
         Session::addMessageAfterRedirect(TwigBlocks::fragment('components/equipment_profile_next.html.twig', [
            'for_people' => $target === User::class,
            'is_active'  => !empty($this->fields['is_active']),
            'url'        => $target::getSearchURL(),
         ]));
      }
   }

   public function isUsed(): bool {
      return EquipmentAllocation::countUses($this->getID()) > 0;
   }

   public function cleanDBonPurge(): void {
      EquipmentAllocation::replaceProfile($this, (int) ($this->input['_replace_by'] ?? 0));
   }

   /** @return array<int, array<string, mixed>> */
   public function rawSearchOptions(): array {
      return array_merge(parent::rawSearchOptions(), [
         ['id' => '611', 'table' => self::getTable(), 'field' => 'is_active', 'name' => __('Actif', 'assetsign'), 'datatype' => 'bool'],
         [
            'id' => '612', 'table' => self::getTable(), 'field' => 'target_itemtype', 'name' => __('Ce profil décrit', 'assetsign'),
            'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false,
         ],
         [
            'id' => '613', 'table' => self::getTable(), 'field' => 'id', 'name' => __('Qui a ce profil', 'assetsign'),
            'datatype' => 'specific', 'additionalfields' => ['target_itemtype', 'is_active'],
            'nosearch' => true, 'nosort' => true, 'massiveaction' => false,
         ],
         [
            'id' => '614', 'table' => self::getTable(), 'field' => 'max_exemption_days',
            'name' => __('Durée maximale d\'une dérogation (jours)', 'assetsign'),
            'datatype' => 'number', 'min' => 0, 'max' => EquipmentExemption::MAX_DAYS,
         ],
         [
            'id' => '615', 'table' => self::getTable(), 'field' => 'expected_people',
            'name' => __('Nombre de personnes prévu dans ce lieu', 'assetsign'),
            'datatype' => 'number', 'min' => 0, 'max' => self::MAX_PEOPLE, 'massiveaction' => false,
         ],
      ]);
   }

   public static function getSpecificValueToDisplay($field, $values, array $options = []) {
      if ($field === 'target_itemtype') {
         $value = is_array($values) ? ($values[$field] ?? '') : $values;

         return htmlescape(self::targetLabels()[$value] ?? '');
      }
      if ($field === 'id' && is_array($values) && isset($values['target_itemtype'])) {
         $target = (string) $values['target_itemtype'];

         return TemplateRenderer::getInstance()->render('@assetsign/_equipment_profile_targets.html.twig', [
            'is_user' => $target === User::class,
            'url'     => EquipmentAllocation::targetsUrl($target, (int) $values['id'], !empty($values['is_active'])),
         ]);
      }

      return parent::getSpecificValueToDisplay($field, $values, $options);
   }

   public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
      if ($field === 'target_itemtype') {
         $value = is_array($values) ? ($values[$field] ?? '') : $values;

         return \Dropdown::showFromArray($name, self::targetLabels(), ['value' => $value, 'display' => false]);
      }

      return parent::getSpecificValueToSelect($field, $name, $values, $options);
   }

   // ----------------------------------------------------------------------------------- Choix

   /** Un profil actif de ce type est visible : la page, l'onglet et la colonne des listes s'affichent. */
   public static function isAvailableFor(string $target): bool {
      return countElementsInTable(self::getTable(), self::visibleCriteria($target)) > 0;
   }

   /**
    * Profils actifs que la personne connectée peut choisir ; avec $entities, ceux qui valent aussi dans
    * une de ces entités.
    *
    * @param list<int>|null $entities
    * @return array<int, string>
    */
   public static function choicesFor(string $target, ?array $entities = null): array {
      global $DB;

      $where = self::visibleCriteria($target);
      if ($entities !== null) {
         if ($entities === []) {
            return [];
         }
         $where[] = getEntitiesRestrictCriteria(self::getTable(), '', $entities, true);
      }
      $choices = [];
      foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => self::getTable(), 'WHERE' => $where, 'ORDER' => ['name', 'id']]) as $row) {
         $choices[(int) $row['id']] = (string) $row['name'];
      }

      return $choices;
   }

   /** @return array<int|string, mixed> */
   private static function visibleCriteria(string $target): array {
      return [
         'is_active'       => 1,
         'target_itemtype' => $target,
         getEntitiesRestrictCriteria(self::getTable(), '', '', true),
      ];
   }

   /** Un type de matériel remplacé par un autre dans GLPI (fusion d'intitulés) l'est aussi dans les profils. */
   public static function onTypePurge(CommonDBTM $type): void {
      global $DB;

      $newId = (int) ($type->input['_replace_by'] ?? 0);
      if ($newId <= 0 || !str_ends_with($type::class, 'Type')) {
         return;
      }
      $itemtype = substr($type::class, 0, -4);
      foreach ($DB->request(['SELECT' => ['id', 'item_lines'], 'FROM' => self::getTable()]) as $row) {
         $merged = [];
         $changed = false;
         foreach (self::decodeLines((string) $row['item_lines']) as $line) {
            if ($line['itemtype'] === $itemtype && $line['types_id'] === $type->getID()) {
               $line['types_id'] = $newId;
               $changed = true;
            }
            $choice = self::choiceOf($line);
            $line['quantity'] += $merged[$choice]['quantity'] ?? 0;
            $merged[$choice] = $line;
         }
         if ($changed) {
            $DB->update(self::getTable(), ['item_lines' => json_encode(array_values($merged))], ['id' => $row['id']]);
         }
      }
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 0,
                `name` varchar(255) NOT NULL DEFAULT '',
                `comment` text,
                `is_active` tinyint NOT NULL DEFAULT 1,
                `target_itemtype` varchar(100) NOT NULL DEFAULT 'User',
                `count_assigned` tinyint NOT NULL DEFAULT 0,
                `expected_people` int unsigned DEFAULT NULL,
                `max_exemption_days` int unsigned NOT NULL DEFAULT 90,
                `item_lines` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `target_itemtype` (`target_itemtype`),
                KEY `name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      } else if (!$DB->fieldExists($table, 'max_exemption_days')) {
         // Issue #652 : même colonne, à la même place, que dans une installation neuve.
         $migration->addField($table, 'max_exemption_days', 'int unsigned NOT NULL DEFAULT 90', ['after' => 'count_assigned']);
         $migration->migrationOneTable($table);
      }
      if (!$DB->fieldExists($table, 'expected_people')) {
         // Issue #695 : vide, pas de contrôle du nombre de personnes.
         $migration->addField($table, 'expected_people', 'int unsigned DEFAULT NULL', ['after' => 'count_assigned']);
         $migration->migrationOneTable($table);
      }
      self::addListColumns();
   }

   /** Issue #647 : colonnes ajoutées une seule fois à la vue commune et aux vues personnelles de la liste. */
   private static function addListColumns(): void {
      global $DB;

      if (!empty(\Config::getConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::COLUMNS_KEY])[self::COLUMNS_KEY])) {
         return;
      }
      $views = ['0|central' => []];
      foreach ($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => ['itemtype' => self::class]]) as $row) {
         $views[$row['users_id'] . '|' . $row['interface']][(int) $row['num']] = (int) $row['rank'];
      }
      foreach ($views as $view => $ranks) {
         [$usersId, $interface] = explode('|', $view, 2);
         $rank = $ranks === [] ? 0 : max($ranks);
         foreach (array_diff(self::LIST_COLUMNS, array_keys($ranks)) as $num) {
            $DB->insert('glpi_displaypreferences', [
               'itemtype' => self::class, 'num' => $num, 'rank' => ++$rank, 'users_id' => (int) $usersId, 'interface' => $interface,
            ]);
         }
      }
      \Config::setConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::COLUMNS_KEY => '1']);
   }
}
