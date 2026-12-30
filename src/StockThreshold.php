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
use CronTask;
use Entity;
use Group;
use Migration;
use Notification_NotificationTemplate;
use NotificationEvent;
use Profile_User;
use Session;
use User;

/**
 * Issue #554 : seuils de stock bas, par entité et par type de matériel, réglés dans la page du
 * plugin (onglet Compléments). Le stock d'un seuil est celui de l'entité réglée et de toutes ses
 * sous-entités (StockCount). « types_id » à 0 : tous les types de ce matériel réunis.
 *
 * Tâche planifiée quotidienne « assetsignStockAlerts » : un seul message par entité, qui liste les
 * types tombés au seuil ou en dessous depuis le dernier passage. Un type signalé (date_alert) ne
 * l'est plus tant que son stock n'est pas remonté au-dessus du seuil, ou que le seuil ou les
 * destinataires n'ont pas changé. Aucun ticket n'est créé : la page en propose un, à compléter.
 */
class StockThreshold extends Compat\Base\StockThresholdBase
{
   use Notification\NotifiedItemtype;
   public const RIGHTNAME = Profile::RIGHT_CONFIG;

   /** Nombre de seuils par entité et valeur maximale d'un seuil. */
   public const MAX_ROWS = 200;
   public const MAX_THRESHOLD = 99999;

   public static function shortTypeName(int $nb = 0): string {
      return _n('Seuil de stock bas', 'Seuils de stock bas', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-alert-triangle';
   }

   // --------------------------------------------------------------------------------- Réglages

   /** @return list<int> identifiants enregistrés en JSON */
   public static function decodeIds(mixed $value): array {
      $decoded = is_array($value) ? $value : json_decode((string) $value, true);

      return is_array($decoded)
         ? array_values(array_unique(array_filter(array_map('intval', $decoded), static fn (int $id): bool => $id > 0)))
         : [];
   }

   public static function encodeIds(mixed $value): string {
      return (string) json_encode(self::decodeIds($value));
   }

   /**
    * Un destinataire doit avoir accès à l'entité réglée (les quantités de cette entité lui sont
    * envoyées), un groupe doit y être visible. Un autre choix est écarté, avec un message ; ce qui
    * était déjà enregistré pour cette entité est gardé.
    *
    * @param array<string, mixed> $data ligne produite par Config::buildRow()
    * @return array<string, mixed>
    */
   public static function checkRecipients(int $entities_id, array $data): array {
      $current = Config::getForEntity($entities_id)->fields;
      $refused = 0;
      foreach (['stock_alert_users', 'stock_alert_groups'] as $field) {
         if (!array_key_exists($field, $data)) {
            continue;
         }
         $known = self::decodeIds($current[$field] ?? '');
         $kept = [];
         foreach (self::decodeIds($data[$field]) as $id) {
            $allowed = in_array($id, $known, true)
               || ($field === 'stock_alert_users' ? self::userHasAccess($id, $entities_id) : self::groupIsVisible($id, $entities_id));
            if ($allowed) {
               $kept[] = $id;
            } else {
               $refused++;
            }
         }
         $data[$field] = self::encodeIds($kept);
         sort($kept);
         sort($known);
         if ($kept !== $known) {
            // Nouveaux destinataires : ils n'ont pas reçu les alertes déjà envoyées.
            self::rearm($entities_id);
         }
      }
      if ($refused > 0) {
         Session::addMessageAfterRedirect(
            htmlescape(__('Alerte de stock bas : une personne ou un groupe sans accès à cette entité n\'a pas été ajouté aux destinataires.', 'assetsign')),
            false,
            WARNING
         );
      }

      return $data;
   }

   private static function userHasAccess(int $usersId, int $entities_id): bool {
      return in_array($entities_id, array_map('intval', Profile_User::getUserEntities($usersId, true)), true);
   }

   private static function groupIsVisible(int $groupsId, int $entities_id): bool {
      return countElementsInTable(Group::getTable(), ['id' => $groupsId] + getEntitiesRestrictCriteria(Group::getTable(), '', $entities_id, true)) > 0;
   }

   /** Aussi pour les sous-entités sans réglages propres, qui reprennent ces destinataires. */
   private static function rearm(int $entities_id): void {
      global $DB;

      $owner = Config::getForEntity($entities_id)->getID();
      $entities = [$entities_id];
      foreach (self::forEntities(array_map('intval', array_values(getSonsOf(Entity::getTable(), $entities_id)))) as $row) {
         if (Config::getForEntity((int) $row['entities_id'])->getID() === $owner) {
            $entities[] = (int) $row['entities_id'];
         }
      }
      $DB->update(self::getTable(), ['date_alert' => null], ['entities_id' => array_values(array_unique($entities))]);
   }

   /**
    * Seuils envoyés par le formulaire : une ligne par type (« Peripheral:3 ») et sa quantité ; une
    * ligne sans type ou sans quantité est ignorée, ce qui la supprime.
    *
    * @param array<string, mixed> $input
    * @return array<string, array{itemtype: string, types_id: int, threshold: int}>
    */
   public static function parseRows(array $input): array {
      $types = (array) ($input['stock_threshold_type'] ?? []);
      $values = (array) ($input['stock_threshold_value'] ?? []);
      $allowed = self::typeChoices();
      $rows = [];
      foreach ($types as $index => $choice) {
         $value = trim((string) ($values[$index] ?? ''));
         if (!is_string($choice) || $value === '' || !ctype_digit($value) || count($rows) >= self::MAX_ROWS) {
            continue;
         }
         foreach ($allowed as $group) {
            if (isset($group['choices'][$choice])) {
               $rows[$choice] = [
                  'itemtype'  => $group['itemtype'],
                  'types_id'  => (int) substr($choice, strlen($group['itemtype']) + 1),
                  'threshold' => min(self::MAX_THRESHOLD, (int) $value),
               ];
            }
         }
      }

      return $rows;
   }

   /**
    * Enregistre les seuils d'une entité : ceux du formulaire remplacent les précédents. Un seuil
    * inchangé garde la date de son alerte. L'appelant a vérifié le droit et l'accès à l'entité.
    *
    * @param array<string, mixed> $input
    */
   public static function saveForEntity(int $entities_id, array $input): void {
      $rows = self::parseRows($input);
      foreach (self::forEntities([$entities_id]) as $existing) {
         $key = $existing['itemtype'] . ':' . $existing['types_id'];
         $threshold = new self();
         if (!isset($rows[$key])) {
            $threshold->delete(['id' => $existing['id']], true);
            continue;
         }
         if ((int) $existing['threshold'] !== $rows[$key]['threshold']) {
            $threshold->update(['id' => $existing['id'], 'threshold' => $rows[$key]['threshold'], 'date_alert' => 'NULL']);
         }
         unset($rows[$key]);
      }
      foreach ($rows as $row) {
         (new self())->add(['entities_id' => $entities_id] + $row);
      }
   }

   /**
    * @param list<int>|null $entities null : toutes (tâche planifiée)
    * @return list<array<string, mixed>>
    */
   private static function forEntities(?array $entities): array {
      global $DB;

      if ($entities === []) {
         return [];
      }

      return array_values(iterator_to_array($DB->request([
         'FROM'  => self::getTable(),
         'WHERE' => $entities === null ? [] : ['entities_id' => $entities],
         'ORDER' => ['entities_id', 'itemtype', 'types_id'],
      ])));
   }

   /**
    * Types proposés, groupés par matériel : « Tous », puis chaque type (Souris, Clavier...).
    *
    * @return list<array{itemtype: string, label: string, choices: array<string, string>}>
    */
   public static function typeChoices(): array {
      global $DB;

      $groups = [];
      foreach (Config::getAllManageableItemtypes() as $itemtype) {
         if (!is_a($itemtype, CommonDBTM::class, true)) {
            continue;
         }
         $label = $itemtype::getTypeName(2);
         $choices = [$itemtype . ':0' => sprintf(__('%s : tous les types', 'assetsign'), $label)];
         $typeClass = (new $itemtype())->getTypeClass();
         if ($typeClass !== null) {
            foreach ($DB->request([
               'SELECT' => ['id', 'name'],
               'FROM'   => $typeClass::getTable(),
               'WHERE'  => $typeClass::getSystemSQLCriteria($typeClass::getTable()),
               'ORDER'  => 'name',
            ]) as $row) {
               $choices[$itemtype . ':' . $row['id']] = (string) $row['name'];
            }
         }
         $groups[] = ['itemtype' => $itemtype, 'label' => $label, 'choices' => $choices];
      }

      return $groups;
   }

   /**
    * Ce qu'affiche l'onglet Compléments.
    *
    * @return array<string, mixed>
    */
   public static function formData(int $entities_id, Config $config): array {
      $rows = [];
      foreach (self::forEntities([$entities_id]) as $row) {
         $rows[] = ['choice' => $row['itemtype'] . ':' . $row['types_id'], 'threshold' => (int) $row['threshold']];
      }

      return [
         'thresholds'     => $rows,
         'choices'        => self::typeChoices(),
         'max'            => self::MAX_THRESHOLD,
         'repair_states'  => $config->getRepairStates(),
         'users_dropdown' => (string) User::dropdown([
            'name'     => 'stock_alert_users[]',
            'value'    => self::decodeIds($config->fields['stock_alert_users'] ?? ''),
            'right'    => 'all',
            'entity'   => $entities_id,
            'multiple' => true,
            'width'    => '100%',
            'rand'     => 554,
            'display'  => false,
         ]),
         'groups_dropdown' => (string) Group::dropdown([
            'name'     => 'stock_alert_groups[]',
            'value'    => self::decodeIds($config->fields['stock_alert_groups'] ?? ''),
            'entity'   => $entities_id,
            'multiple' => true,
            'width'    => '100%',
            'rand'     => 555,
            'display'  => false,
         ]),
      ];
   }

   // ------------------------------------------------------------------------------- Situation

   /**
    * Seuils avec leur stock actuel. Avec une session : seulement ceux dont la personne voit tout le
    * périmètre (l'entité, toutes ses sous-entités et tout le matériel de ce type), sinon le nombre
    * serait faux ou révélerait des quantités d'entités qu'elle ne voit pas.
    *
    * @return list<array{id: int, entities_id: int, itemtype: string, types_id: int, threshold: int,
    *     date_alert: ?string, stock: int, low: bool}>
    */
   public static function situation(bool $forSession): array {
      global $DB;

      $active = $forSession ? array_map('intval', array_values((array) ($_SESSION['glpiactiveentities'] ?? []))) : null;
      $byEntity = [];
      foreach (self::forEntities($active) as $row) {
         $byEntity[(int) $row['entities_id']][] = $row;
      }
      if ($byEntity === []) {
         return [];
      }
      // Une entité supprimée depuis n'a plus de stock : pas d'alerte.
      $existing = array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => array_keys($byEntity)],
      ]), false), 'id'));

      $situation = [];
      foreach ($byEntity as $entity => $rows) {
         $scope = array_map('intval', array_values(getSonsOf(Entity::getTable(), $entity)));
         if (!in_array($entity, $existing, true) || ($active !== null && array_diff($scope, $active) !== [])) {
            continue;
         }
         $count = new StockCount($scope, $forSession);
         $itemtypes = $count->getItemtypes();
         foreach (array_unique(array_column($rows, 'itemtype')) as $itemtype) {
            if (!in_array($itemtype, $itemtypes, true)
               || ($forSession && !(bool) Session::haveRight($itemtype::$rightname, READ))
            ) {
               continue;
            }
            $stock = $count->stockByType($itemtype);
            $knownTypes = self::existingTypes($itemtype, array_map('intval', array_column($rows, 'types_id')));
            foreach ($rows as $row) {
               $type = (int) $row['types_id'];
               if ($row['itemtype'] !== $itemtype || ($type > 0 && !in_array($type, $knownTypes, true))) {
                  continue;
               }
               $quantity = $type > 0 ? ($stock[$type] ?? 0) : array_sum($stock);
               $situation[] = [
                  'id'          => (int) $row['id'],
                  'entities_id' => $entity,
                  'itemtype'    => $itemtype,
                  'types_id'    => $type,
                  'threshold'   => (int) $row['threshold'],
                  'date_alert'  => $row['date_alert'] !== null ? (string) $row['date_alert'] : null,
                  'stock'       => $quantity,
                  'low'         => $quantity <= (int) $row['threshold'],
               ];
            }
         }
      }

      return $situation;
   }

   /**
    * @param class-string<CommonDBTM> $itemtype
    * @param list<int> $ids
    * @return list<int>
    */
   private static function existingTypes(string $itemtype, array $ids): array {
      global $DB;

      $typeClass = (new $itemtype())->getTypeClass();
      if ($typeClass === null) {
         return [];
      }

      return array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'], 'FROM' => $typeClass::getTable(), 'WHERE' => ['id' => $ids],
      ]), false), 'id'));
   }

   /** Nom d'un type : « Souris (Périphérique) », ou « Périphériques » pour tous les types. */
   public static function label(string $itemtype, int $types_id): string {
      if (!is_a($itemtype, CommonDBTM::class, true)) {
         return $itemtype;
      }
      $typeClass = (new $itemtype())->getTypeClass();
      if ($types_id <= 0 || $typeClass === null) {
         return $itemtype::getTypeName(2);
      }

      return sprintf('%1$s (%2$s)', \Dropdown::getDropdownName($typeClass::getTable(), $types_id), $itemtype::getTypeName(1));
   }

   // -------------------------------------------------------------------------- Tâche planifiée

   /**
    * @return array{description: string}|array{}
    */
   public static function cronInfo(string $name): array {
      return $name === 'assetsignStockAlerts'
         ? ['description' => __('Prévient quand le stock d\'un type de matériel atteint son seuil bas (une seule fois par baisse)', 'assetsign')]
         : [];
   }

   public static function cronAssetsignStockAlerts(CronTask $task): int {
      $count = self::sendAlerts();
      $task->addVolume($count);

      return $count > 0 ? 1 : 0;
   }

   /**
    * @return int nombre de types signalés
    */
   public static function sendAlerts(): int {
      global $CFG_GLPI, $DB;

      $newlyLow = [];
      $recovered = [];
      foreach (self::situation(false) as $row) {
         if ($row['low'] && $row['date_alert'] === null) {
            $newlyLow[$row['entities_id']][] = $row;
         } else if (!$row['low'] && $row['date_alert'] !== null) {
            $recovered[] = $row['id'];
         }
      }
      if ($recovered !== []) {
         $DB->update(self::getTable(), ['date_alert' => null], ['id' => $recovered]);
      }

      // Notifications désactivées dans GLPI : rien ne partirait, les alertes restent à envoyer.
      if (empty($CFG_GLPI['use_notifications']) || !Notification_NotificationTemplate::hasActiveMode()) {
         return 0;
      }

      $count = 0;
      foreach ($newlyLow as $rows) {
         $threshold = new self();
         if (!$threshold->getFromDB($rows[0]['id'])) {
            continue;
         }
         NotificationEvent::raiseEvent(NotificationTargetStockThreshold::EVENT_LOW, $threshold, ['stock_rows' => $rows]);
         $DB->update(self::getTable(), ['date_alert' => date('Y-m-d H:i:s')], ['id' => array_column($rows, 'id')]);
         $count += count($rows);
      }

      return $count;
   }

   // ------------------------------------------------------------------ Ticket de réapprovisionnement

   /**
    * Champs proposés dans le formulaire de nouveau ticket : la personne les relit, les complète et
    * décide de créer le ticket.
    *
    * @param array{entities_id: int, itemtype: string, types_id: int, threshold: int, stock: int} $row
    * @return array<string, mixed>
    */
   public static function restockTicket(array $row): array {
      $label = self::label($row['itemtype'], $row['types_id']);
      $entity = TicketEntity::resolve($row['entities_id']);

      return [
         'name'        => sprintf(__('Réapprovisionnement : %s', 'assetsign'), $label),
         'content'     => TwigBlocks::content([
            TwigBlocks::p(sprintf(
               __('Stock bas pour « %1$s » dans l\'entité %2$s : il en reste %3$d, le seuil d\'alerte est de %4$d.', 'assetsign'),
               $label,
               \Dropdown::getDropdownName(Entity::getTable(), $row['entities_id']),
               $row['stock'],
               $row['threshold']
            )),
            TwigBlocks::p(__('Quantité à commander :', 'assetsign')),
         ]),
         'entities_id' => Session::haveAccessToEntity($entity) ? $entity : $row['entities_id'],
         'type'        => \Ticket::DEMAND_TYPE,
      ];
   }

   // ------------------------------------------------------------------------------ Installation

   public static function install(Migration $migration): void {
      global $DB;
      $table = self::getTable();

      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `itemtype` varchar(100) NOT NULL,
                `types_id` int unsigned NOT NULL DEFAULT 0,
                `threshold` int unsigned NOT NULL DEFAULT 0,
                `date_alert` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`,`itemtype`,`types_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
