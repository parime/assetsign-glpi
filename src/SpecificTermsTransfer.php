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

/**
 * Issue #558 : conditions particulières dans l'export et l'import des réglages (ConfigTransfer), avec
 * les gabarits par défaut.
 *
 * Le type de matériel est désigné par son nom, jamais par un identifiant d'une autre instance. Les
 * droits sont revérifiés pour chaque objet. Un import ne touche ni les fiches envoyées ou signées ni
 * les campagnes : aucune nouvelle signature n'est demandée.
 */
final class SpecificTermsTransfer
{
   private const KEYS = ['itemtype', 'type_name', 'name', 'content', 'revision', 'revision_date', 'is_recursive'];

   /** Longueur maximale de chaque texte du fichier. */
   private const MAX_LENGTHS = ['itemtype' => 255, 'type_name' => 255, 'name' => 255, 'revision' => 50];

   private const CONTENT_MAX = 65535;

   private const MAX_LIST = 200;

   /**
    * Conditions en vigueur dans l'entité, héritées comprises, une seule par type de matériel : celles
    * de l'entité la plus proche.
    *
    * @return list<array<string, mixed>>
    */
   public static function export(int $entitiesId): array {
      $rows = [];
      $levels = [];
      foreach (Charter::termsForEntity($entitiesId) as $terms) {
         if (!$terms->can($terms->getID(), READ)) {
            continue;
         }
         $itemtype = (string) $terms->fields['target_itemtype'];
         $typesId = (int) $terms->fields['target_types_id'];
         $typeName = $typesId > 0 ? SpecificTerms::typeName($itemtype, $typesId) : '';
         if ($typesId > 0 && $typeName === '') {
            continue;
         }
         $key = SpecificTerms::encodeTarget($itemtype, $typesId);
         $level = SpecificTerms::entityLevel((int) $terms->fields['entities_id']);
         if (isset($levels[$key]) && $levels[$key] >= $level) {
            continue;
         }
         $levels[$key] = $level;
         $rows[$key] = [
            'itemtype'      => $itemtype,
            'type_name'     => $typeName,
            'name'          => (string) $terms->fields['name'],
            'content'       => (string) $terms->fields['content'],
            'revision'      => (string) $terms->fields['revision'],
            'revision_date' => (string) ($terms->fields['revision_date'] ?? ''),
            'is_recursive'  => (int) $terms->fields['is_recursive'],
         ];
      }
      return array_values($rows);
   }

   /**
    * Contrôle strict de la section du fichier, sans lire la base.
    *
    * @return list<array<string, mixed>>|null null si la section est refusée
    */
   public static function validate(mixed $rows): ?array {
      if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_LIST) {
         return null;
      }
      $result = [];
      foreach ($rows as $row) {
         if (!is_array($row) || !self::isValidRow($row)) {
            return null;
         }
         $key = $row['itemtype'] . '|' . $row['type_name'];
         if (isset($result[$key])) {
            return null;
         }
         $result[$key] = $row;
      }
      return array_values($result);
   }

   /** @param array<mixed> $row */
   private static function isValidRow(array $row): bool {
      if (array_diff(array_keys($row), self::KEYS) !== [] || array_diff(self::KEYS, array_keys($row)) !== []) {
         return false;
      }
      foreach (self::MAX_LENGTHS as $key => $max) {
         if (!is_string($row[$key]) || mb_strlen($row[$key]) > $max) {
            return false;
         }
      }
      $date = $row['revision_date'];
      return trim($row['itemtype']) !== '' && trim($row['name']) !== ''
         && is_string($row['content']) && strlen($row['content']) <= self::CONTENT_MAX
         && is_string($date) && ($date === '' || self::isDate($date))
         && in_array($row['is_recursive'], [0, 1], true);
   }

   private static function isDate(string $date): bool {
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
      return $parsed !== false && $parsed->format('Y-m-d') === $date;
   }

   /**
    * Ce que l'import changerait, sans rien écrire.
    *
    * @param list<array<string, mixed>> $rows
    * @param list<string> $report
    * @return list<array{label: string, action: string, id: int, changed: list<string>, input: array<string, mixed>}>
    */
   public static function plan(array $rows, int $entitiesId, array &$report): array {
      global $DB;

      $plan = [];
      foreach ($rows as $row) {
         $target = self::resolveTarget((string) $row['itemtype'], (string) $row['type_name']);
         if ($target === null) {
            $report[] = sprintf(
               __('Conditions particulières « %1$s » ignorées : le type de matériel « %2$s » n\'existe pas sur cette instance.', 'assetsign'),
               $row['name'],
               $row['type_name'] !== '' ? $row['type_name'] : $row['itemtype']
            );
            continue;
         }
         $cible = ['entities_id' => $entitiesId, 'target_itemtype' => $target['itemtype'], 'target_types_id' => $target['types_id']];
         $values = [
            'name'          => trim((string) $row['name']),
            'content'       => $row['content'],
            'revision'      => $row['revision'],
            'is_recursive'  => $row['is_recursive'],
            'is_active'     => 1,
         ];
         if ($row['revision_date'] !== '') {
            $values['revision_date'] = $row['revision_date'];
         }
         $existing = $DB->request(['FROM' => Charter::getTable(), 'WHERE' => $cible, 'ORDER' => 'id', 'LIMIT' => 1])->current();
         $changed = array_keys($values);
         if ($existing !== null) {
            $changed = array_values(array_filter($changed, static fn (string $key): bool => (string) ($existing[$key] ?? '') !== (string) $values[$key]));
         }
         $id = (int) ($existing['id'] ?? 0);
         $label = SpecificTerms::targetLabel($target['itemtype'], $target['types_id']);
         $action = self::allowedAction($id, $changed, $cible);
         if ($action === 'denied') {
            $report[] = sprintf(__('Conditions particulières « %s » ignorées : droit insuffisant.', 'assetsign'), $label);
         }
         $plan[] = [
            'label'   => $label,
            'action'  => $action,
            'id'      => $id,
            'changed' => $changed,
            'input'   => $id > 0 ? ['id' => $id] + $values : $values + $cible,
         ];
      }
      return $plan;
   }

   /**
    * @param list<string> $changed
    * @param array<string, mixed> $target
    */
   private static function allowedAction(int $id, array $changed, array $target): string {
      $item = new Charter();
      if ($id > 0) {
         if ($changed === []) {
            return 'unchanged';
         }
         return $item->can($id, UPDATE) ? 'update' : 'denied';
      }
      return $item->can(-1, CREATE, $target) ? 'create' : 'denied';
   }

   /** @return array{itemtype: class-string<\CommonDBTM>, types_id: int}|null */
   private static function resolveTarget(string $itemtype, string $typeName): ?array {
      global $DB;

      $target = SpecificTerms::checkTarget($itemtype, 0);
      if ($target === null || $typeName === '') {
         return $target;
      }
      $typeClass = (new $target['itemtype']())->getTypeClass();
      $type = $typeClass !== null
         ? $DB->request(['SELECT' => ['id'], 'FROM' => $typeClass::getTable(), 'WHERE' => ['name' => $typeName], 'ORDER' => 'id', 'LIMIT' => 1])->current()
         : null;
      return $type !== null ? SpecificTerms::checkTarget($itemtype, (int) $type['id']) : null;
   }

   /**
    * Applique les lignes d'un plan recalculé au moment d'écrire.
    *
    * @param list<array{label: string, action: string, id: int, changed: list<string>, input: array<string, mixed>}> $plan
    * @return list<string> lignes du journal
    */
   public static function apply(array $plan): array {
      $log = [];
      foreach ($plan as $row) {
         $item = new Charter();
         if ($row['action'] === 'update' && $item->update($row['input'])) {
            $log[] = sprintf('specific terms #%d: %s', $row['id'], implode(', ', $row['changed']));
         } else if ($row['action'] === 'create') {
            $id = $item->add($row['input']);
            if ($id) {
               $log[] = sprintf('specific terms #%d: created', $id);
            }
         }
      }
      return $log;
   }
}
