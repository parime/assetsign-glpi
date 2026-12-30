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
use GlpiPlugin\Assetsign\Pdf\PdfMetadata;
use Session;

/**
 * Issue #572 : trois informations distinctes sur chaque fiche.
 * - users_id_prepared : qui a créé la fiche dans GLPI (0 : tâche automatique). Jamais modifiable.
 * - users_id_previous, previous_groups : à qui le matériel était affecté avant la remise, figé à la
 *   création même si le matériel change ensuite de mains. Un matériel peut avoir plusieurs groupes :
 *   leurs noms sont copiés, un groupe renommé ou supprimé ne change donc pas la fiche.
 * - users_id_handedover : qui remet le matériel en main propre. Par défaut la personne qui prépare,
 *   modifiable tant que la fiche n'est pas signée.
 *
 * Distinct du technicien de la fiche (users_id_tech), qui reçoit les notifications et signe si
 * l'entité le demande : ce peut être le technicien responsable du matériel (issue #280).
 *
 * parties_recorded vaut 0 pour les fiches antérieures : rien n'y est deviné ni affiché comme connu.
 */
final class HandoverParties
{
    /** @return list<array<string, mixed>> colonnes de la liste des attributions, à choisir par l'utilisateur */
   public static function searchOptions(string $table): array {
       $user = static fn (int $id, string $linkfield, string $name): array => [
           'id' => $id, 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => $linkfield, 'name' => $name,
           'datatype' => 'itemlink', 'itemlink_type' => 'User', 'massiveaction' => false,
       ];
       return [
           $user(18, 'users_id_prepared', __('Préparé par', 'assetsign')),
           $user(19, 'users_id_previous', __('Utilisateur précédent', 'assetsign')),
           [
               'id' => 20, 'table' => $table, 'field' => 'previous_groups', 'name' => __('Groupe précédent', 'assetsign'),
               'datatype' => 'string', 'massiveaction' => false,
           ],
           $user(21, 'users_id_handedover', __('Remis en main propre par', 'assetsign')),
       ];
   }

    /**
     * Affectation du matériel avant la modification en cours, vue du hook d'ajout ou de mise à jour :
     * l'ancien utilisateur est dans oldvalues, et GLPI n'écrit les groupes qu'après ce hook.
     *
     * @return array{users_id: int, groups: list<int>}
     */
   public static function beforeChange(CommonDBTM $item): array {
      if (!isset($item->input['id'])) {
          return ['users_id' => 0, 'groups' => []]; // matériel tout juste créé : affecté à personne avant
      }
       return [
           'users_id' => (int) ($item->oldvalues['users_id'] ?? $item->fields['users_id'] ?? 0),
           'groups'   => self::groupIds($item),
       ];
   }

    /** @return list<int> groupes du matériel (plusieurs depuis GLPI 11) */
   private static function groupIds(CommonDBTM $item): array {
       return array_values(array_filter(array_map('intval', (array) ($item->fields['groups_id'] ?? []))));
   }

    /**
     * Complète l'ajout d'une fiche, quel que soit le chemin de création. '_previous_assignment'
     * (cf. beforeChange()) prime ; sinon l'affectation actuelle du matériel, pas encore remis.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
   public static function completeInput(array $input): array {
       $usersId = (int) (Session::getLoginUserID() ?: 0);
       $input['users_id_prepared'] = $usersId;
       $input['users_id_handedover'] ??= $usersId;
       $input['users_id_previous'] = 0;
       $input['previous_groups'] = '';
       $input['parties_recorded'] = 1;

      if ((int) ($input['type'] ?? 0) === Assetsign::TYPE_INTERVENTION) {
          // Compte rendu d'intervention : aucun matériel n'est remis.
          $input['users_id_handedover'] = 0;
          return $input;
      }

       $previous = $input['_previous_assignment'] ?? null;
      if ($previous === null) {
          $item = \getItemForItemtype((string) ($input['itemtype'] ?? ''));
         if (!$item instanceof CommonDBTM || !$item->getFromDB((int) ($input['items_id'] ?? 0))) {
             $input['parties_recorded'] = 0;
             return $input;
         }
          $previous = ['users_id' => (int) ($item->fields['users_id'] ?? 0), 'groups' => self::groupIds($item)];
      }
       $input['users_id_previous'] = $previous['users_id'];
       $input['previous_groups'] = self::groupNames($previous['groups']);
       return $input;
   }

    /** @param list<int> $ids */
   private static function groupNames(array $ids): string {
       global $DB;

      if ($ids === []) {
          return '';
      }
       $names = [];
      foreach ($DB->request(['SELECT' => 'completename', 'FROM' => 'glpi_groups', 'WHERE' => ['id' => $ids], 'ORDER' => 'completename']) as $row) {
          $names[] = (string) $row['completename'];
      }
       return implode(', ', $names);
   }

    /**
     * Change la personne qui remet le matériel (0 : non renseigné). Refusé dès que la fiche est
     * signée, expirée ou annulée : le PDF ne bouge plus.
     */
   public static function setHandedOverBy(Assetsign $sheet, int $usersId): void {
       $previousId = (int) ($sheet->fields['users_id_handedover'] ?? 0);
      if ($usersId === $previousId) {
          return;
      }
      if (!$sheet->isStillEditable() || (int) $sheet->fields['type'] === Assetsign::TYPE_INTERVENTION) {
          throw new \RuntimeException(__('Cette fiche ne peut plus être modifiée (déjà signée, expirée ou annulée).', 'assetsign'));
      }
      if ($usersId !== 0) {
          $user = new \User();
         if (!$user->getFromDB($usersId) || !(int) $user->fields['is_active'] || (int) $user->fields['is_deleted']
             || !in_array((int) $sheet->fields['entities_id'], array_map('intval', \Profile_User::getUserEntities($usersId, true)), true)) {
             throw new \RuntimeException(__('Personne introuvable, inactive ou sans accès à l\'entité de cette fiche.', 'assetsign'));
         }
      }
       $sheet->update(['id' => $sheet->getID(), 'users_id_handedover' => $usersId]);
       $sheet->getFromDB($sheet->getID());
      if ((int) $sheet->fields['document_id_unsigned'] > 0) {
          $sheet->refreshDamageAnnotationPdf(); // PDF non signé seulement
      }
       \Log::history($sheet->getID(), Assetsign::class, ['0', '', sprintf(
           __('Remis en main propre par : %1$s (avant : %2$s)', 'assetsign'),
           self::userName($usersId) ?: __('Non renseigné', 'assetsign'),
           self::userName($previousId) ?: __('Non renseigné', 'assetsign')
       )], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   private static function userName(int $usersId): string {
       $user = new \User();
       return $usersId > 0 && $user->getFromDB($usersId) ? PdfMetadata::personName($user->fields) : '';
   }

    /**
     * Section « Préparation et remise » de la fiche.
     *
     * @return array<string, mixed>|null null pour un compte rendu d'intervention
     */
   public static function getDisplayData(Assetsign $sheet): ?array {
      if ((int) $sheet->fields['type'] === Assetsign::TYPE_INTERVENTION) {
          return null;
      }
       return self::names($sheet) + [
           'is_return'      => (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN,
           'handed_over_id' => (int) ($sheet->fields['users_id_handedover'] ?? 0),
           'can_edit'       => $sheet->isStillEditable() && $sheet->can($sheet->getID(), UPDATE),
       ];
   }

    /**
     * Bloc des deux parties du PDF, selon les réglages de l'entité ; null si rien n'est à montrer
     * (tout est masqué, ou fiche antérieure sans ces informations) : le PDF garde alors son ancienne
     * présentation.
     *
     * @return array<string, mixed>|null
     */
   public static function getForPdf(Assetsign $sheet, Config $config): ?array {
       $type = (int) $sheet->fields['type'];
       $shown = self::shownInPdf($config->fields);
      if ($type === Assetsign::TYPE_INTERVENTION || $sheet->isNewItem()) {
          return null;
      }
       $names = self::names($sheet);
      if ((!$names['recorded'] && $names['handed_over_by'] === '') || !in_array(true, $shown, true)) {
          return null;
      }
       return $names + ['show' => $shown, 'is_return' => $type === Assetsign::TYPE_RETURN];
   }

    /**
     * Exemple de l'aperçu de la configuration.
     *
     * @param array<string, mixed> $settings réglages, valeurs en cours de saisie comprises
     * @return array<string, mixed>|null
     */
   public static function getSample(int $type, array $settings): ?array {
       $shown = self::shownInPdf($settings);
      if ($type === Assetsign::TYPE_INTERVENTION || !in_array(true, $shown, true)) {
          return null;
      }
       return [
           'recorded' => true, 'prepared_by' => 'Sophie Martin', 'handed_over_by' => 'Karim Benali',
           'previous_user' => '', 'previous_groups' => 'Service informatique',
           'show' => $shown, 'is_return' => $type === Assetsign::TYPE_RETURN,
       ];
   }

    /** @return array{prepared: bool, previous: bool, handed_over: bool} */
   private static function shownInPdf(array $settings): array {
       return [
           'prepared'    => (bool) ($settings['pdf_show_prepared_by'] ?? 1),
           'previous'    => (bool) ($settings['pdf_show_previous_assignee'] ?? 1),
           'handed_over' => (bool) ($settings['pdf_show_handed_over_by'] ?? 1),
       ];
   }

    /** @return array{recorded: bool, prepared_by: string, previous_user: string, previous_groups: string, handed_over_by: string} */
   private static function names(Assetsign $sheet): array {
       return [
           'recorded'        => (int) ($sheet->fields['parties_recorded'] ?? 0) === 1,
           'prepared_by'     => self::userName((int) ($sheet->fields['users_id_prepared'] ?? 0)),
           'previous_user'   => self::userName((int) ($sheet->fields['users_id_previous'] ?? 0)),
           'previous_groups' => (string) ($sheet->fields['previous_groups'] ?? ''),
           'handed_over_by'  => self::userName((int) ($sheet->fields['users_id_handedover'] ?? 0)),
       ];
   }

    /** Colonnes ajoutées aux fiches existantes : vides, parties_recorded à 0. */
   public static function migrate(\Migration $migration, string $table): void {
       global $DB;

      if ($DB->fieldExists($table, 'parties_recorded')) {
          return;
      }
       $migration->addField($table, 'users_id_prepared', 'fkey');
       $migration->addField($table, 'users_id_previous', 'fkey');
       $migration->addField($table, 'previous_groups', 'text');
       $migration->addField($table, 'users_id_handedover', 'fkey');
       $migration->addField($table, 'parties_recorded', 'bool', ['value' => 0]);
       $migration->migrationOneTable($table);
   }
}
