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
use Contract_Item;
use Document_Item;
use Log;
use Migration;
use Session;

/**
 * Issue #538 : remplacement d'un materiel par un autre, pour la meme personne, sur UNE seule fiche.
 *
 * La fiche est une remise ordinaire du nouveau materiel (TYPE_HANDOVER) : PDF, lien et e-mail de
 * signature, signature sur place ou sur papier, delegation, droits et passeport restent ceux de la
 * remise. Le remplacement y ajoute une ligne dans sa propre table (ancien materiel, motif, statut a
 * appliquer a l'ancien, etat constate, reports choisis), lue par le PDF (section « Materiel
 * restitue ») et par l'encadre de la fiche. Aucun nouveau moteur de signature.
 *
 * Rien ne change dans GLPI avant la signature. A la signature (Assetsign::post_updateItem()) :
 * - le nouveau materiel est attribue a la personne, avec les rattachements coches (et seulement
 *   eux) recopies depuis l'ancien ;
 * - l'ancien materiel lui est retire, avec le statut choisi, comme une restitution ordinaire ;
 * - chaque passeport garde le lien (« Remplace » / « Remplace par »).
 * Une fiche annulee ou expiree ne change rien.
 */
final class Replacement {

   public const TABLE = 'glpi_plugin_assetsign_replacements';

   public const REASON_OTHER    = 0;
   public const REASON_FAILURE  = 1;
   public const REASON_WARRANTY = 2;
   public const REASON_RENEWAL  = 3;

   /** Rattachements que l'on peut reporter de l'ancien materiel vers le nouveau. */
   public const CARRY_GROUP     = 'group';
   public const CARRY_LOCATION  = 'location';
   public const CARRY_CONTACT   = 'contact';
   public const CARRY_CONTRACTS = 'contracts';
   public const CARRY_DOCUMENTS = 'documents';

   public static function getIcon(): string {
      return 'ti ti-replace';
   }

   /** @return array<int, string> */
   public static function getReasons(): array {
      return [
         self::REASON_FAILURE  => __('Panne', 'assetsign'),
         self::REASON_WARRANTY => __('Garantie', 'assetsign'),
         self::REASON_RENEWAL  => __('Renouvellement', 'assetsign'),
         self::REASON_OTHER    => __('Autre', 'assetsign'),
      ];
   }

   /** @return array<string, string> */
   public static function getCarryLabels(): array {
      return [
         self::CARRY_GROUP     => __('Groupe', 'assetsign'),
         self::CARRY_LOCATION  => __('Lieu', 'assetsign'),
         self::CARRY_CONTACT   => __('Contact (usager et numéro)', 'assetsign'),
         self::CARRY_CONTRACTS => __('Contrats', 'assetsign'),
         self::CARRY_DOCUMENTS => __('Documents', 'assetsign'),
      ];
   }

   /** Adresse de la page de remplacement de cet ancien materiel. */
   public static function getPageUrl(string $itemtype, int $itemsId): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/replacement.php?' . http_build_query(['itemtype' => $itemtype, 'items_id' => $itemsId]);
   }

   /** Raison pour laquelle cet ancien materiel ne peut pas etre remplace, '' s'il le peut. */
   public static function unavailableReason(CommonDBTM $old): string {
      if ((int) ($old->fields['users_id'] ?? 0) <= 0) {
         return __('Aucun utilisateur n\'a ce matériel.', 'assetsign');
      }
      if (!$old->can($old->getID(), UPDATE)) {
         return __('Vous n\'avez pas le droit de modifier ce matériel.', 'assetsign');
      }
      if (Assetsign::isInOpenDeparture($old)) {
         return __('Ce matériel figure dans un dossier de départ en cours.', 'assetsign');
      }
      if (self::hasOpenSheet($old)) {
         return __('Une fiche de ce matériel attend déjà une signature : terminez-la ou annulez-la d\'abord.', 'assetsign');
      }
      return '';
   }

   /** Raison pour laquelle ce nouveau materiel ne convient pas, '' s'il convient. */
   public static function newItemProblem(CommonDBTM $old, CommonDBTM $new): string {
      if ($new->getType() === $old->getType() && $new->getID() === $old->getID()) {
         return __('Choisissez un autre matériel que celui à remplacer.', 'assetsign');
      }
      if (!$new->isField('users_id')) {
         return __('Ce type de matériel ne peut pas être attribué à une personne.', 'assetsign');
      }
      if ((int) $new->fields['users_id'] > 0) {
         return __('Ce matériel est déjà attribué à quelqu\'un.', 'assetsign');
      }
      if (!$new->can($new->getID(), UPDATE)) {
         return __('Vous n\'avez pas le droit de modifier ce matériel.', 'assetsign');
      }
      if (self::hasOpenSheet($new)) {
         return __('Une fiche de ce matériel attend déjà une signature : terminez-la ou annulez-la d\'abord.', 'assetsign');
      }
      return '';
   }

   /** Vrai si une fiche de ce materiel (materiel principal) attend encore une signature. */
   private static function hasOpenSheet(CommonDBTM $item): bool {
      global $DB;

      return (int) $DB->request([
         'COUNT' => 'cpt',
         'FROM'  => Assetsign::getTable(),
         'WHERE' => [
            'itemtype' => $item->getType(),
            'items_id' => $item->getID(),
            'status'   => Transfer::STATUSES_OPEN,
         ],
      ])->current()['cpt'] > 0;
   }

   /**
    * Materiel libre proposable en remplacement : du type choisi, sans utilisateur, dans les entites
    * actives, ni supprime, ni modele, ni dans un etat « retire ». Filtre facultatif sur le nom, le
    * numero de serie ou d'inventaire.
    *
    * @return list<array{itemtype: string, id: int, name: string, serial: string, otherserial: string, location: string}>
    */
   public static function getCandidates(CommonDBTM $old, string $itemtype, string $search = '', int $limit = 50): array {
      global $DB;

      if (!in_array($itemtype, Config::getAllManageableItemtypes(), true) || !is_subclass_of($itemtype, CommonDBTM::class)) {
         return [];
      }
      $table = $itemtype::getTable();
      if (!$DB->fieldExists($table, 'users_id') || !$itemtype::canView()) {
         return [];
      }
      $where = [
         'users_id'    => 0,
         'entities_id' => (array) ($_SESSION['glpiactiveentities'] ?? [(int) $old->fields['entities_id']]),
      ];
      foreach (['is_deleted' => 0, 'is_template' => 0] as $field => $value) {
         if ($DB->fieldExists($table, $field)) {
            $where[$field] = $value;
         }
      }
      if ($itemtype === $old->getType()) {
         $where[] = ['NOT' => ['id' => $old->getID()]];
      }
      $retired = Config::getForEntity((int) $old->fields['entities_id'])->getRetiredStates();
      if ($retired !== [] && $DB->fieldExists($table, 'states_id')) {
         $where[] = ['NOT' => ['states_id' => $retired]];
      }
      $search = trim($search);
      if ($search !== '') {
         $like = ['LIKE', '%' . $search . '%'];
         $or = [['name' => $like]];
         foreach (['serial', 'otherserial'] as $field) {
            if ($DB->fieldExists($table, $field)) {
               $or[] = [$field => $like];
            }
         }
         $where[] = ['OR' => $or];
      }

      $rows = [];
      foreach ($DB->request(['FROM' => $table, 'WHERE' => $where, 'ORDER' => 'name', 'LIMIT' => $limit]) as $row) {
         $rows[] = [
            'itemtype'    => $itemtype,
            'id'          => (int) $row['id'],
            'name'        => (string) ($row['name'] ?: '#' . $row['id']),
            'serial'      => (string) ($row['serial'] ?? ''),
            'otherserial' => (string) ($row['otherserial'] ?? ''),
            'location'    => (int) ($row['locations_id'] ?? 0) > 0 ? (string) \Dropdown::getDropdownName('glpi_locations', (int) $row['locations_id']) : '',
         ];
      }
      return $rows;
   }

   /**
    * Apercu des reports : pour chaque rattachement, la valeur de l'ancien materiel et celle du
    * nouveau aujourd'hui. Un rattachement vide sur l'ancien n'est pas proposable.
    *
    * @return list<array{key: string, label: string, old: string, new: string, available: bool}>
    */
   public static function getPreview(CommonDBTM $old, CommonDBTM $new): array {
      $lines = [];
      foreach (self::getCarryLabels() as $key => $label) {
         $oldValue = self::describe($old, $key);
         $lines[] = [
            'key'       => $key,
            'label'     => $label,
            'old'       => $oldValue,
            'new'       => self::describe($new, $key),
            'available' => $oldValue !== '',
         ];
      }
      return $lines;
   }

   /** Valeur lisible d'un rattachement d'un materiel ('' s'il est vide ou sans objet). */
   private static function describe(CommonDBTM $item, string $key): string {
      return match ($key) {
         self::CARRY_GROUP     => implode(', ', array_map(
            static fn (int $id): string => (string) \Dropdown::getDropdownName('glpi_groups', $id),
            self::groupIds($item)
         )),
         self::CARRY_LOCATION  => (int) ($item->fields['locations_id'] ?? 0) > 0
            ? (string) \Dropdown::getDropdownName('glpi_locations', (int) $item->fields['locations_id'])
            : '',
         self::CARRY_CONTACT   => trim(implode(' ', array_filter([
            trim((string) ($item->fields['contact'] ?? '')),
            trim((string) ($item->fields['contact_num'] ?? '')),
         ]))),
         self::CARRY_CONTRACTS => implode(', ', array_map(
            static fn (int $id): string => (string) \Dropdown::getDropdownName('glpi_contracts', $id),
            self::linkedIds(Contract_Item::getTable(), 'contracts_id', $item)
         )),
         self::CARRY_DOCUMENTS => implode(', ', array_map(
            static fn (int $id): string => (string) \Dropdown::getDropdownName('glpi_documents', $id),
            self::documentIds($item)
         )),
         default               => '',
      };
   }

   /** @return list<int> groupes du materiel (champ multiple sous GLPI 11 et 12) */
   private static function groupIds(CommonDBTM $item): array {
      $value = $item->fields['groups_id'] ?? [];
      $ids = is_array($value) ? $value : [$value];
      return array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
   }

   /** @return list<int> */
   private static function linkedIds(string $table, string $field, CommonDBTM $item): array {
      global $DB;

      $ids = [];
      foreach ($DB->request(['SELECT' => [$field], 'FROM' => $table, 'WHERE' => ['itemtype' => $item->getType(), 'items_id' => $item->getID()]]) as $row) {
         $ids[] = (int) $row[$field];
      }
      return array_values(array_unique($ids));
   }

   /**
    * Documents du materiel, hors fiches AssetSign (PDF d'attribution ou de restitution de l'ancien
    * materiel) : ils concernent l'ancien materiel et n'ont pas a suivre sur le nouveau.
    *
    * @return list<int>
    */
   private static function documentIds(CommonDBTM $item): array {
      global $DB;

      $ids = self::linkedIds(Document_Item::getTable(), 'documents_id', $item);
      if ($ids === []) {
         return [];
      }
      $sheetDocs = [];
      foreach ($DB->request([
         'SELECT' => ['documents_id'],
         'FROM'   => Document_Item::getTable(),
         'WHERE'  => ['documents_id' => $ids, 'itemtype' => Assetsign::class],
      ]) as $row) {
         $sheetDocs[] = (int) $row['documents_id'];
      }
      return array_values(array_diff($ids, $sheetDocs));
   }

   /**
    * Garde la liste des reports demandes : seulement des cles connues, sans doublon.
    *
    * @param array<mixed> $keys
    * @return list<string>
    */
   public static function normalizeCarry(array $keys): array {
      $known = array_keys(self::getCarryLabels());
      return array_values(array_intersect($known, array_map('strval', $keys)));
   }

   /**
    * Cree la fiche de remplacement (remise du nouveau materiel a la personne qui a l'ancien) et
    * l'envoie pour signature. Rien ne change dans GLPI avant la signature.
    *
    * @param array{reason?: int, states_id?: int, condition?: string, carry?: array<mixed>} $options
    *
    * @throws \RuntimeException avant toute ecriture si le remplacement est impossible
    */
   public static function create(CommonDBTM $old, CommonDBTM $new, array $options): Assetsign {
      global $DB;

      $reason = self::unavailableReason($old);
      if ($reason === '') {
         $reason = self::newItemProblem($old, $new);
      }
      if ($reason !== '') {
         throw new \RuntimeException($reason);
      }
      $usersId = (int) $old->fields['users_id'];
      $entitiesId = (int) $new->fields['entities_id'];
      $config = Config::getForEntity($entitiesId);

      // Issue #322 : attestation d'effacement exigee avant une reattribution du nouveau materiel.
      $wipeMode = WipeRequirement::check($new->getType(), $new->getID(), $entitiesId, Assetsign::TYPE_HANDOVER, $usersId);
      if ($wipeMode === WipeRequirement::MODE_BLOCK) {
         throw new \RuntimeException(WipeRequirement::message($wipeMode, Assetsign::TYPE_HANDOVER));
      }

      $template = Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entitiesId);
      $sheet = new Assetsign();
      $id = $sheet->add([
         'entities_id'                   => $entitiesId,
         'itemtype'                      => $new->getType(),
         'items_id'                      => $new->getID(),
         'users_id'                      => $usersId,
         'users_id_tech'                 => Assetsign::resolveTechnicianId($new),
         'type'                          => Assetsign::TYPE_HANDOVER,
         'status'                        => Assetsign::STATUS_PENDING,
         'plugin_assetsign_templates_id' => $template ? $template->getID() : 0,
      ]);
      if (!$id) {
         CreationFailure::record($new->getType(), $new->getID(), $entitiesId, Assetsign::TYPE_HANDOVER, 'Echec de l\'insertion en base (remplacement).');
         throw new \RuntimeException(__('Échec de la création de la fiche.', 'assetsign'));
      }
      $sheet->getFromDB($id);

      $statesId = max(0, (int) ($options['states_id'] ?? 0));
      $reasonCode = (int) ($options['reason'] ?? self::REASON_OTHER);
      // Avant launchWorkflow() : le PDF genere a l'envoi lit deja la section du remplacement.
      $DB->insert(self::TABLE, [
         'plugin_assetsign_assetsigns_id' => $id,
         'old_itemtype'                   => $old->getType(),
         'old_items_id'                   => $old->getID(),
         'reason'                         => array_key_exists($reasonCode, self::getReasons()) ? $reasonCode : self::REASON_OTHER,
         'old_states_id'                  => $statesId,
         'old_condition'                  => mb_substr(trim((string) ($options['condition'] ?? '')), 0, 2000),
         'carry'                          => json_encode(self::normalizeCarry((array) ($options['carry'] ?? []))),
         'date_creation'                  => date('Y-m-d H:i:s'),
      ]);

      $sheet->launchWorkflow($config);
      PassportEvent::annotateReplacement($sheet, $new, sprintf(
         __('Remplace %1$s « %2$s »', 'assetsign'),
         Assetsign::getItemtypeLabel($old->getType()),
         self::itemName($old)
      ));

      $message = sprintf(
         __('Remplacement demandé : %1$s « %2$s » remplacé par %3$s « %4$s », fiche n° %5$s à signer', 'assetsign'),
         Assetsign::getItemtypeLabel($old->getType()),
         self::itemName($old),
         Assetsign::getItemtypeLabel($new->getType()),
         self::itemName($new),
         Assetsign::displayReference($sheet->fields)
      );
      foreach ([[$old->getID(), $old->getType()], [$new->getID(), $new->getType()]] as [$itemId, $type]) {
         Log::history((int) $itemId, $type, ['0', '', $message], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
      }
      if ($wipeMode === WipeRequirement::MODE_WARN) {
         Session::addMessageAfterRedirect(WipeRequirement::message($wipeMode, Assetsign::TYPE_HANDOVER), false, WARNING);
      }
      return $sheet;
   }

   /** @return array<string, mixed>|null ligne du remplacement de cette fiche */
   public static function getForSheet(int $assetsignsId): ?array {
      global $DB;

      if ($assetsignsId <= 0 || !$DB->tableExists(self::TABLE)) {
         return null;
      }
      $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_assetsign_assetsigns_id' => $assetsignsId], 'LIMIT' => 1])->current();
      return $row ?: null;
   }

   /** @return list<string> */
   private static function carryOf(array $row): array {
      $decoded = json_decode((string) ($row['carry'] ?? '[]'), true);
      return self::normalizeCarry(is_array($decoded) ? $decoded : []);
   }

   private static function loadItem(string $itemtype, int $id): ?CommonDBTM {
      if (!in_array($itemtype, Config::getAllManageableItemtypes(), true) || !is_subclass_of($itemtype, CommonDBTM::class)) {
         return null;
      }
      $item = new $itemtype();
      return $item->getFromDB($id) ? $item : null;
   }

   private static function itemName(CommonDBTM $item): string {
      return (string) (($item->fields['name'] ?? '') ?: '#' . $item->getID());
   }

   /**
    * Appelee quand une fiche passe a l'etat signe (Assetsign::post_updateItem()). Sans effet pour
    * une fiche ordinaire, ou deja traitee. Aucun controle de droit ici : la signature vaut accord,
    * les droits ont ete controles a la creation (comme une passation, cf. Transfer::complete()).
    */
   public static function onSigned(Assetsign $sheet): bool {
      global $DB;

      $row = self::getForSheet($sheet->getID());
      if ($row === null || !empty($row['date_done'])
          || !in_array((int) $sheet->fields['status'], Assetsign::STATUSES_SIGNED, true)) {
         return false;
      }
      $usersId = (int) $sheet->fields['users_id'];
      $new = self::loadItem((string) $sheet->fields['itemtype'], (int) $sheet->fields['items_id']);
      $old = self::loadItem((string) $row['old_itemtype'], (int) $row['old_items_id']);
      if ($new === null || $old === null || $usersId <= 0) {
         return false;
      }
      // Marque d'abord : une seconde mise a jour de statut ne rejoue jamais le remplacement.
      $DB->update(self::TABLE, ['date_done' => date('Y-m-d H:i:s')], ['id' => (int) $row['id']]);

      $carry = self::carryOf($row);
      $input = ['id' => $new->getID(), '_assetsign_handed_item' => true];
      if ((int) ($new->fields['users_id'] ?? 0) <= 0) {
         $input['users_id'] = $usersId;
      }
      if (in_array(self::CARRY_GROUP, $carry, true) && $new->isField('groups_id')) {
         $groups = self::groupIds($old);
         $input['groups_id'] = is_array($new->fields['groups_id'] ?? null) ? $groups : ($groups[0] ?? 0);
      }
      if (in_array(self::CARRY_LOCATION, $carry, true) && $new->isField('locations_id')) {
         $input['locations_id'] = (int) ($old->fields['locations_id'] ?? 0);
      }
      if (in_array(self::CARRY_CONTACT, $carry, true)) {
         foreach (['contact', 'contact_num'] as $field) {
            if ($new->isField($field)) {
               $input[$field] = (string) ($old->fields[$field] ?? '');
            }
         }
      }
      // '_assetsign_handed_item' : pas de nouvelle feuille pour ces changements (cf.
      // Assetsign::handleItemAssignment()), la fiche signee en tient lieu.
      $new->update($input);
      if (in_array(self::CARRY_CONTRACTS, $carry, true)) {
         self::copyLinks(new Contract_Item(), 'contracts_id', self::linkedIds(Contract_Item::getTable(), 'contracts_id', $old), $new);
      }
      if (in_array(self::CARRY_DOCUMENTS, $carry, true)) {
         self::copyLinks(new Document_Item(), 'documents_id', self::documentIds($old), $new);
      }

      $oldInput = ['id' => $old->getID(), '_assetsign_handed_item' => true];
      if ((int) ($old->fields['users_id'] ?? 0) === $usersId) {
         $oldInput['users_id'] = 0;
      }
      if ((int) $row['old_states_id'] > 0 && $old->isField('states_id')) {
         $oldInput['states_id'] = (int) $row['old_states_id'];
      }
      if (count($oldInput) > 2) {
         $old->update($oldInput);
      }

      $reasonLabel = self::getReasons()[(int) $row['reason']] ?? '';
      PassportEvent::recordReplacedItem($sheet, $old, sprintf(
         __('Remplacé par %1$s « %2$s » (%3$s)', 'assetsign'),
         Assetsign::getItemtypeLabel($new->getType()),
         self::itemName($new),
         $reasonLabel
      ));

      $message = sprintf(
         __('Remplacement n° %1$s signé : %2$s « %3$s » attribué, %4$s « %5$s » restitué', 'assetsign'),
         Assetsign::displayReference($sheet->fields),
         Assetsign::getItemtypeLabel($new->getType()),
         self::itemName($new),
         Assetsign::getItemtypeLabel($old->getType()),
         self::itemName($old)
      );
      foreach ([[$new->getID(), $new->getType()], [$old->getID(), $old->getType()], [$sheet->getID(), Assetsign::class]] as [$itemId, $type]) {
         Log::history((int) $itemId, $type, ['0', '', $message], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
      }
      return true;
   }

   /** @param list<int> $ids */
   private static function copyLinks(CommonDBTM $link, string $field, array $ids, CommonDBTM $target): void {
      $existing = self::linkedIds($link::getTable(), $field, $target);
      foreach (array_diff($ids, $existing) as $id) {
         $link->add([$field => $id, 'itemtype' => $target->getType(), 'items_id' => $target->getID()]);
      }
   }

   /**
    * Donnees de la section « Materiel restitue » du PDF et de l'encadre de la fiche (null pour une
    * fiche ordinaire). Lecture seule, sans controle de droit : la fiche elle-meme a ete controlee.
    *
    * @return array<string, mixed>|null
    */
   public static function getSummary(Assetsign $sheet): ?array {
      $row = self::getForSheet($sheet->getID());
      if ($row === null) {
         return null;
      }
      $old = self::loadItem((string) $row['old_itemtype'], (int) $row['old_items_id']);
      $labels = self::getCarryLabels();
      return [
         'itemtype'    => Assetsign::getItemtypeLabel((string) $row['old_itemtype']),
         'name'        => $old !== null ? self::itemName($old) : '#' . (int) $row['old_items_id'],
         'serial'      => (string) ($old?->fields['serial'] ?? ''),
         'otherserial' => (string) ($old?->fields['otherserial'] ?? ''),
         'url'         => $old !== null && $old->can($old->getID(), READ) ? $old->getLinkURL() : '',
         'reason'      => self::getReasons()[(int) $row['reason']] ?? '',
         'state'       => (int) $row['old_states_id'] > 0 ? (string) \Dropdown::getDropdownName('glpi_states', (int) $row['old_states_id']) : '',
         'condition'   => (string) $row['old_condition'],
         'carry'       => array_map(static fn (string $key): string => $labels[$key], self::carryOf($row)),
         'done'        => !empty($row['date_done']),
         'date_done'   => (string) ($row['date_done'] ?? ''),
      ];
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::TABLE;
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
               `old_itemtype` varchar(100) NOT NULL,
               `old_items_id` int unsigned NOT NULL DEFAULT 0,
               `reason` tinyint NOT NULL DEFAULT 0,
               `old_states_id` int unsigned NOT NULL DEFAULT 0,
               `old_condition` text,
               `carry` text,
               `date_done` timestamp NULL DEFAULT NULL,
               `date_creation` timestamp NULL DEFAULT NULL,
               PRIMARY KEY (`id`),
               UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`),
               KEY `old_item` (`old_itemtype`, `old_items_id`),
               CONSTRAINT `fk_repl_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
