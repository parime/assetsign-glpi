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
use CommonTreeDropdown;
use Migration;

/**
 * Issues #514 et #509 : seule définition du « service » d'une personne dans le plugin.
 *
 * Par défaut (SOURCE_GROUP) : groupe par défaut de la personne dans GLPI. Ses changements viennent de
 * l'historique de la fiche utilisateur ; sans groupe par défaut, son groupe s'il est unique. Une entité
 * qui impute son matériel par service (BudgetSettings) peut choisir à la place un champ du compte.
 *
 * freeze() garde le service sur la fiche au moment de la signature : la refacturation (UsageReport) le
 * reprend s'il vient d'un champ du compte, dont GLPI ne donne pas le service à une date passée.
 */
final class BeneficiaryService
{
   public const SOURCE_GROUP    = 'group';
   public const SOURCE_CATEGORY = 'category';
   public const SOURCE_TITLE    = 'title';
   public const SOURCE_CODE     = 'registration_number';

   /** Option de recherche « Groupe » de User : numéro noté dans l'historique du groupe par défaut. */
   private const LOG_DEFAULT_GROUP = 13;

   /** Sources qui désignent un objet de GLPI : type et champ de la personne. */
   private const OBJECTS = [
      self::SOURCE_CATEGORY => [\UserCategory::class, 'usercategories_id'],
      self::SOURCE_TITLE    => [\UserTitle::class, 'usertitles_id'],
   ];

   /** @return array<string, string> */
   public static function getSources(): array {
      return [
         self::SOURCE_GROUP    => __('Groupe GLPI de la personne', 'assetsign'),
         self::SOURCE_CATEGORY => sprintf(__('Champ du compte : %s', 'assetsign'), \UserCategory::getTypeName(1)),
         self::SOURCE_TITLE    => sprintf(__('Champ du compte : %s', 'assetsign'), \UserTitle::getTypeName(1)),
         self::SOURCE_CODE     => sprintf(__('Champ du compte : %s', 'assetsign'), _x('user', 'Administrative number')),
      ];
   }

   /** Type GLPI des services de cette source, null si le service est un code en texte. */
   public static function getItemtype(string $source): ?string {
      return $source === self::SOURCE_GROUP ? \Group::class : (self::OBJECTS[$source][0] ?? null);
   }

   /**
    * Service d'une personne à une date.
    *
    * @return array{source: string, id: int, label: string} « label » vide : aucun service connu ;
    *         « id » vaut 0 pour un code en texte
    */
   public static function resolve(int $usersId, string $source, string $day): array {
      $service = ['source' => $source, 'id' => 0, 'label' => ''];
      $user = new \User();
      if ($usersId <= 0 || !$user->getFromDB($usersId)) {
         return $service;
      }
      if ($source === self::SOURCE_CODE) {
         $service['label'] = trim((string) ($user->fields['registration_number'] ?? ''));
         return $service;
      }
      $id = $source === self::SOURCE_GROUP
         ? self::groupOn($usersId, $day)
         : (int) ($user->fields[self::OBJECTS[$source][1] ?? ''] ?? 0);
      $label = self::objectName($source, $id);

      return $label === '' ? $service : ['id' => $id, 'label' => $label] + $service;
   }

   /** Nom complet d'un service désigné par son identifiant, vide s'il n'existe plus. */
   public static function objectName(string $source, int $id): string {
      $itemtype = self::getItemtype($source);
      $object = $itemtype === null ? false : getItemForItemtype($itemtype);
      if (!$object instanceof CommonDBTM || $id <= 0 || !$object->getFromDB($id)) {
         return '';
      }

      return (string) ($object->fields[$object instanceof CommonTreeDropdown ? 'completename' : 'name'] ?? '');
   }

   private static function groupOn(int $usersId, string $day): int {
      $known = self::groupsOf([$usersId])[$usersId] ?? ['group' => 0, 'changes' => []];

      return UsageReportLogic::splitByGroup($day, UsageReportLogic::nextDay($day), $known['changes'], $known['group'])[0]['group'] ?? 0;
   }

   /**
    * Service actuel et changements de service connus, sans une requête par personne.
    *
    * @param list<int> $ids
    * @return array<int, array{group: int, changes: list<array{day: string, old: int, new: int}>}>
    */
   public static function groupsOf(array $ids): array {
      global $DB;

      if ($ids === []) {
         return [];
      }
      $groups = [];
      foreach ($DB->request(['SELECT' => ['id', 'groups_id'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $ids]]) as $row) {
         $groups[(int) $row['id']] = ['group' => (int) $row['groups_id'], 'changes' => []];
      }
      foreach ($DB->request([
         'SELECT' => ['items_id', 'date_mod', 'old_id', 'new_id'],
         'FROM'   => 'glpi_logs',
         'WHERE'  => ['itemtype' => 'User', 'items_id' => $ids, 'id_search_option' => self::LOG_DEFAULT_GROUP, 'linked_action' => 0],
         'ORDER'  => 'id',
      ]) as $row) {
         if (isset($groups[(int) $row['items_id']])) {
            $groups[(int) $row['items_id']]['changes'][] = [
               'day' => substr((string) $row['date_mod'], 0, 10), 'old' => (int) $row['old_id'], 'new' => (int) $row['new_id'],
            ];
         }
      }
      $memberships = [];
      foreach ($DB->request(['SELECT' => ['users_id', 'groups_id'], 'FROM' => 'glpi_groups_users', 'WHERE' => ['users_id' => $ids]]) as $row) {
         $memberships[(int) $row['users_id']][(int) $row['groups_id']] = true;
      }
      foreach ($groups as $id => $known) {
         if ($known['group'] === 0 && $known['changes'] === [] && count($memberships[$id] ?? []) === 1) {
            $groups[$id]['group'] = (int) array_key_first($memberships[$id]);
         }
      }

      return $groups;
   }

   /**
    * Garde le service sur la fiche, une seule fois.
    *
    * @param array{source: string, id: int, label: string} $service
    */
   public static function freeze(Assetsign $sheet, array $service): void {
      global $DB;

      if (($sheet->fields['service_source'] ?? '') !== '') {
         return;
      }
      $values = ['service_source' => $service['source'], 'service_id' => $service['id'], 'service_label' => mb_substr($service['label'], 0, 255)];
      $DB->update(Assetsign::getTable(), $values, ['id' => $sheet->getID()]);
      $sheet->fields = $values + $sheet->fields;
   }

   /** Colonnes ajoutées aux fiches, vides pour les fiches existantes. */
   public static function migrate(Migration $migration, string $table): void {
      global $DB;

      if ($DB->fieldExists($table, 'service_source')) {
         return;
      }
      $migration->addField($table, 'service_source', 'string', ['value' => '', 'after' => 'parties_recorded']);
      $migration->addField($table, 'service_id', 'fkey', ['after' => 'service_source']);
      $migration->addField($table, 'service_label', 'string', ['value' => '', 'after' => 'service_id']);
      $migration->migrationOneTable($table);
   }
}
