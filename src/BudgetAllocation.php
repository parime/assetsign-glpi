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
use Infocom;
use Log;
use Migration;
use Session;

/**
 * Issue #509 : à la signature, le budget de l'onglet Gestion suit le service du bénéficiaire, et
 * revient au budget de stock à la restitution (BudgetSettings, désactivé par défaut).
 *
 * Qui porte le droit : la personne qui émet la fiche, jamais celle qui la signe (souvent en
 * libre-service, ou sans compte, issue #553). authorize() vérifie, à l'envoi et pour chaque matériel,
 * que cette personne peut modifier le matériel et ses informations financières, et garde le résultat
 * par ligne. À la signature, seul ce qui a été autorisé est écrit. L'autorisation ne vaut que pour ce
 * matériel dans l'entité où il était ; sans personne connectée à l'envoi, il n'y en a pas.
 *
 * Rien n'est jamais bloqué : chaque ligne garde son résultat, que la fiche affiche.
 */
final class BudgetAllocation
{
   public const TABLE = 'glpi_plugin_assetsign_budgetlines';

   public const DONE            = 'done';
   public const UNCHANGED       = 'unchanged';
   public const NO_SERVICE      = 'no_service';
   public const NO_MAPPING      = 'no_mapping';
   public const NO_STOCK        = 'no_stock';
   public const MISSING         = 'missing';
   public const NO_RIGHT        = 'no_right';
   public const NOT_CHECKED     = 'not_checked';
   public const MOVED           = 'moved';
   public const OTHER_HOLDER    = 'other_holder';
   public const BUDGET_UNUSABLE = 'budget_unusable';
   public const NOT_APPLICABLE  = 'not_applicable';
   public const FAILED          = 'failed';

   /** États affichés seulement, jamais enregistrés. */
   private const PLANNED       = 'planned';
   private const WAITING_CHECK = 'waiting_check';
   private const WAITING_PEER  = 'waiting_peer';

   private static function isConcerned(Assetsign $sheet): bool {
      return in_array((int) ($sheet->fields['type'] ?? -1), [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN], true);
   }

   /** @return array<string, mixed>|null */
   private static function settingsFor(Assetsign $sheet): ?array {
      return self::isConcerned($sheet) ? BudgetSettings::getActive((int) $sheet->fields['entities_id']) : null;
   }

   /**
    * Matériels de la fiche : le principal, ceux remis avec, et l'ancien d'un remplacement.
    *
    * @return array<string, array{itemtype: string, items_id: int, returned: bool, missing: bool}>
    */
   private static function targets(Assetsign $sheet): array {
      $isReturn = (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN;
      $targets = [];
      $add = static function (string $itemtype, int $id, bool $returned, bool $missing = false) use (&$targets): void {
         $targets["$itemtype:$id"] = ['itemtype' => $itemtype, 'items_id' => $id, 'returned' => $returned, 'missing' => $missing];
      };
      $add((string) $sheet->fields['itemtype'], (int) $sheet->fields['items_id'], $isReturn);

      // Passation : un élément déclaré manquant sur la restitution n'a pas changé de mains.
      $peer = $isReturn ? null : Transfer::getPeer($sheet);
      $lost = [];
      foreach ($peer === null ? [] : AssetsignItem::getForAssetsign($peer->getID()) as $row) {
         if ((int) $row['return_state'] === AssetsignItem::RETURN_MISSING) {
            $lost[] = $row['itemtype'] . ':' . $row['items_id'];
         }
      }
      foreach (AssetsignItem::getForAssetsign($sheet->getID()) as $row) {
         $add(
            (string) $row['itemtype'],
            (int) $row['items_id'],
            $isReturn,
            in_array($row['itemtype'] . ':' . $row['items_id'], $lost, true) || (int) $row['return_state'] === AssetsignItem::RETURN_MISSING
         );
      }
      $replacement = $isReturn ? null : Replacement::getForSheet($sheet->getID());
      if ($replacement !== null) {
         $add((string) $replacement['old_itemtype'], (int) $replacement['old_items_id'], true);
      }

      return $targets;
   }

   /** @return array<string, array<string, mixed>> lignes enregistrées, par « itemtype:id » */
   private static function lines(int $sheetId): array {
      global $DB;

      $lines = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheetId], 'ORDER' => 'id']) as $row) {
         $lines[$row['itemtype'] . ':' . $row['items_id']] = $row;
      }

      return $lines;
   }

   /**
    * À l'envoi de la fiche, puis à chaque ajout de matériel sur une fiche envoyée : droits de la
    * personne connectée sur chaque matériel qui n'a pas encore de ligne. Jamais bloquant.
    */
   public static function authorize(Assetsign $sheet): void {
      global $DB;

      try {
         // Tâche automatique, même lancée depuis la page de quelqu'un, ou agent d'inventaire : personne n'émet.
         $usersId = Session::isCron() || Session::isInventory() ? 0 : (int) Session::getLoginUserID(true);
         if ($usersId <= 0 || self::settingsFor($sheet) === null) {
            return;
         }
         $lines = self::lines($sheet->getID());
         foreach (array_diff_key(self::targets($sheet), $lines) as $target) {
            $item = self::loadItem($target['itemtype'], $target['items_id']);
            if ($item === null) {
               continue;
            }
            $DB->insert(self::TABLE, [
               'plugin_assetsign_assetsigns_id' => $sheet->getID(),
               'itemtype'       => $target['itemtype'],
               'items_id'       => $target['items_id'],
               'entities_id'    => $item->getEntityID(),
               'users_id'       => $usersId,
               'infocom_rights' => $item->can($item->getID(), UPDATE) ? self::infocomRights() : 0,
            ]);
         }
      } catch (\Throwable $e) {
         self::logFailure($sheet, $e);
      }
   }

   /** Droits de la personne connectée sur les informations financières : modifier et créer. */
   private static function infocomRights(): int {
      $rights = 0;
      foreach ([UPDATE, CREATE] as $right) {
         $rights |= Session::haveRight(Infocom::$rightname, $right) ? $right : 0;
      }

      return $rights;
   }

   private static function loadItem(string $itemtype, int $id): ?CommonDBTM {
      if (!is_a($itemtype, CommonDBTM::class, true)) {
         return null;
      }
      $item = new $itemtype();

      return $item->getFromDB($id) && empty($item->fields['is_deleted']) ? $item : null;
   }

   /** Fiche qui vient d'être signée (Assetsign::post_updateItem()). Jamais bloquant pour la signature. */
   public static function onSigned(Assetsign $sheet): void {
      try {
         if (!self::isConcerned($sheet) || Transfer::isAwaitingCompletion($sheet) || self::awaitsReturnCheck($sheet)) {
            return;
         }
         $peer = Transfer::getPeer($sheet);
         // Passation : le matériel ne repasse pas par le stock, la remise à l'entrant décide seule.
         if ($peer !== null && (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN) {
            $sheet = $peer;
         }
         $settings = self::settingsFor($sheet);
         if ($settings !== null) {
            self::apply($sheet, $settings);
         }
      } catch (\Throwable $e) {
         self::logFailure($sheet, $e);
      }
   }

   /**
    * Retour à distance contrôlé, ou suivi abandonné (ReturnShipment) : les restitutions déjà signées
    * attendaient de savoir si un élément manque.
    *
    * @param list<array<string, mixed>> $rows
    */
   public static function onReturnChecked(array $rows): void {
      foreach ($rows as $row) {
         $sheet = new Assetsign();
         if (in_array((int) $row['status'], Assetsign::STATUSES_SIGNED, true) && $sheet->getFromDB((int) $row['id'])) {
            self::onSigned($sheet);
         }
      }
   }

   /** Restitution à distance dont le matériel n'est pas encore reçu et contrôlé. */
   private static function awaitsReturnCheck(Assetsign $sheet): bool {
      $shipment = ReturnShipment::findFor($sheet);

      return $shipment !== null
         && (int) $shipment->fields['return_mode'] !== ReturnShipment::MODE_HAND
         && (int) $shipment->fields['status'] < ReturnShipment::STATUS_CHECKED;
   }

   /** @param array<string, mixed> $settings */
   private static function apply(Assetsign $sheet, array $settings): void {
      $lines = self::lines($sheet->getID());
      $budgetsId = 0;
      $problem = '';
      if ((int) $sheet->fields['type'] === Assetsign::TYPE_HANDOVER) {
         $service = BeneficiaryService::resolve((int) $sheet->fields['users_id'], (string) $settings['service_source'], self::signedOn($sheet));
         BeneficiaryService::freeze($sheet, $service);
         $budgetsId = BudgetSettings::budgetFor($settings, $service);
         $problem = self::serviceProblem($service, $budgetsId);
      }
      foreach (self::targets($sheet) as $key => $target) {
         $line = $lines[$key] ?? null;
         if (($line['result'] ?? '') !== '') {
            continue; // déjà traité : une seconde mise à jour de la fiche ne rejoue rien
         }
         $budget = $target['returned'] ? (int) $settings['stock_budgets_id'] : $budgetsId;
         $result = match (true) {
            $target['missing']                      => self::MISSING,
            $target['returned'] && $budget <= 0     => self::NO_STOCK,
            !$target['returned'] && $problem !== '' => $problem,
            $line === null                          => self::NOT_CHECKED,
            default                                 => self::write($sheet, $target, $line, $budget),
         };
         self::record($sheet, $target, $line, $result, in_array($result, [self::DONE, self::UNCHANGED, self::BUDGET_UNUSABLE], true) ? $budget : 0);
      }
   }

   /** @param array{source: string, id: int, label: string} $service */
   private static function serviceProblem(array $service, int $budgetsId): string {
      if ($service['label'] === '') {
         return self::NO_SERVICE;
      }

      return $budgetsId > 0 ? '' : self::NO_MAPPING;
   }

   /** Jour de la signature ; pour une fiche papier, celui porté sur le papier. */
   private static function signedOn(Assetsign $sheet): string {
      $date = (int) $sheet->fields['status'] === Assetsign::STATUS_SIGNED_ON_PAPER ? (string) ($sheet->fields['paper_signature_date'] ?? '') : '';

      return substr($date !== '' ? $date : date('Y-m-d'), 0, 10);
   }

   /**
    * @param array{itemtype: string, items_id: int, returned: bool, missing: bool} $target
    * @param array<string, mixed> $line autorisation donnée à l'envoi
    * @return string résultat
    */
   private static function write(Assetsign $sheet, array $target, array $line, int $budgetsId): string {
      try {
         $item = self::loadItem($target['itemtype'], $target['items_id']);
         if ($item === null || !Infocom::canApplyOn($target['itemtype'])) {
            return self::NOT_APPLICABLE;
         }
         if ($item->getEntityID() !== (int) $line['entities_id']) {
            return self::MOVED;
         }
         if ($target['returned'] && !in_array((int) ($item->fields['users_id'] ?? 0), [0, (int) $sheet->fields['users_id']], true)) {
            return self::OTHER_HOLDER;
         }
         $infocom = new Infocom();
         $exists = $infocom->getFromDBforDevice($target['itemtype'], $target['items_id']);
         if (((int) $line['infocom_rights'] & ($exists ? UPDATE : CREATE)) === 0) {
            return self::NO_RIGHT;
         }
         if (!BudgetSettings::isUsable($budgetsId, $item->getEntityID())) {
            return self::BUDGET_UNUSABLE;
         }
         if ($exists && (int) $infocom->fields['budgets_id'] === $budgetsId) {
            return self::UNCHANGED;
         }
         $before = (int) ($infocom->fields['budgets_id'] ?? 0);
         // Ligne créée vide puis mise à jour : GLPI trace ainsi le changement dans l'historique du matériel.
         if (!$exists && !$infocom->add(['itemtype' => $target['itemtype'], 'items_id' => $target['items_id']])) {
            return self::FAILED;
         }
         if (!$infocom->update(['id' => $infocom->getID(), 'budgets_id' => $budgetsId])) {
            return self::FAILED;
         }
         self::logOnItem($sheet, $item, (int) $line['users_id'], $before, $budgetsId);

         return self::DONE;
      } catch (\Throwable $e) {
         self::logFailure($sheet, $e);
         return self::FAILED;
      }
   }

   /** GLPI ne note que les numéros des budgets : cette ligne donne leurs noms, la fiche et qui en avait le droit. */
   private static function logOnItem(Assetsign $sheet, CommonDBTM $item, int $technicianId, int $before, int $after): void {
      $name = static fn (int $id): string => $id > 0 ? \Dropdown::getDropdownName('glpi_budgets', $id) : __('aucun budget', 'assetsign');
      Log::history($item->getID(), $item->getType(), ['0', '', sprintf(
         __('Budget « %1$s » remplacé par « %2$s » à la signature de la fiche n° %3$s, d\'après les droits de %4$s, qui l\'a envoyée', 'assetsign'),
         $name($before),
         $name($after),
         Assetsign::displayReference($sheet->fields),
         (string) \User::getFriendlyNameById($technicianId)
      )], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   /**
    * @param array{itemtype: string, items_id: int, returned: bool, missing: bool} $target
    * @param array<string, mixed>|null $line
    */
   private static function record(Assetsign $sheet, array $target, ?array $line, string $result, int $budgetsId): void {
      global $DB;

      $values = ['result' => $result, 'budgets_id' => $budgetsId, 'date_done' => date('Y-m-d H:i:s')];
      if ($line !== null) {
         $DB->update(self::TABLE, $values, ['id' => (int) $line['id']]);
         return;
      }
      $DB->insert(self::TABLE, $values + [
         'plugin_assetsign_assetsigns_id' => $sheet->getID(), 'itemtype' => $target['itemtype'], 'items_id' => $target['items_id'],
      ]);
   }

   private static function logFailure(Assetsign $sheet, \Throwable $e): void {
      \Toolbox::logInFile('assetsign', sprintf("Budget du service, fiche #%d : %s\n", $sheet->getID(), $e->getMessage()), true);
   }

   /** @return array{label: string, badge: string, icon: string} */
   private static function describe(string $state): array {
      $done = ['bg-success-subtle text-success-emphasis', 'ti ti-check'];
      $info = ['bg-info-subtle text-info-emphasis', 'ti ti-clock'];
      $kept = ['bg-warning-subtle text-warning-emphasis', 'ti ti-alert-triangle'];
      [$label, $style] = match ($state) {
         self::DONE            => [__('Budget posé', 'assetsign'), $done],
         self::UNCHANGED       => [__('Déjà sur ce budget', 'assetsign'), $done],
         self::PLANNED         => [__('À la signature', 'assetsign'), $info],
         self::WAITING_CHECK   => [__('Après le contrôle du retour', 'assetsign'), $info],
         self::WAITING_PEER    => [__('Après les deux signatures de la passation', 'assetsign'), $info],
         self::MISSING         => [__('Non modifié : élément déclaré manquant', 'assetsign'), $kept],
         self::NO_SERVICE      => [__('Non modifié : service de la personne inconnu', 'assetsign'), $kept],
         self::NO_MAPPING      => [__('Non modifié : aucun budget pour ce service', 'assetsign'), $kept],
         self::NO_STOCK        => [__('Non modifié : aucun budget de stock choisi', 'assetsign'), $kept],
         self::NO_RIGHT        => [__('Non modifié : la personne qui a envoyé la fiche n\'a pas le droit de modifier ce matériel ou sa gestion financière', 'assetsign'), $kept],
         self::NOT_CHECKED     => [__('Non modifié : aucun droit vérifié à l\'envoi (envoi automatique, ou option activée depuis)', 'assetsign'), $kept],
         self::MOVED           => [__('Non modifié : le matériel a changé d\'entité depuis l\'envoi', 'assetsign'), $kept],
         self::OTHER_HOLDER    => [__('Non modifié : le matériel est attribué à une autre personne', 'assetsign'), $kept],
         self::BUDGET_UNUSABLE => [__('Non modifié : budget supprimé ou indisponible dans l\'entité du matériel', 'assetsign'), $kept],
         self::NOT_APPLICABLE  => [__('Non modifié : matériel absent ou sans gestion financière', 'assetsign'), $kept],
         default               => [__('Non modifié : erreur, voir le journal du plugin', 'assetsign'), $kept],
      };

      return ['label' => $label, 'badge' => $style[0], 'icon' => $style[1]];
   }

   /**
    * Bloc « Budget du service » de la fiche : ce qui se passera à la signature, puis ce qui a été fait.
    *
    * @return array<string, mixed>|null null si la fiche n'est pas concernée
    */
   public static function getDisplayData(Assetsign $sheet): ?array {
      if (!self::isConcerned($sheet)) {
         return null;
      }
      $peer = Transfer::getPeer($sheet);
      $status = (int) $sheet->fields['status'];
      $isOpen = in_array($status, Transfer::STATUSES_OPEN, true)
         || (in_array($status, Assetsign::STATUSES_SIGNED, true)
            && (self::awaitsReturnCheck($sheet) || in_array((int) ($peer->fields['status'] ?? -1), Transfer::STATUSES_OPEN, true)));
      $lines = self::lines($sheet->getID());
      $results = array_filter($lines, static fn (array $line): bool => $line['result'] !== '');
      $settings = $isOpen ? self::settingsFor($sheet) : null;
      $isTransferReturn = (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN && $peer !== null;
      if (($results === [] && $settings === null) || $isTransferReturn) {
         return null;
      }

      $isHandover = (int) $sheet->fields['type'] === Assetsign::TYPE_HANDOVER;
      $service = ['source' => '', 'id' => (int) ($sheet->fields['service_id'] ?? 0), 'label' => (string) ($sheet->fields['service_label'] ?? '')];
      $planned = 0;
      if ($settings !== null && $isHandover) {
         $service = BeneficiaryService::resolve((int) $sheet->fields['users_id'], (string) $settings['service_source'], date('Y-m-d'));
         $planned = BudgetSettings::budgetFor($settings, $service);
      }
      $rows = [];
      foreach (self::targets($sheet) as $key => $target) {
         $line = $lines[$key] ?? null;
         $state = (string) ($line['result'] ?? '');
         $budgetsId = (int) ($line['budgets_id'] ?? 0);
         if ($state === '' && $settings === null) {
            continue;
         }
         if ($state === '') {
            $budgetsId = $target['returned'] ? (int) $settings['stock_budgets_id'] : $planned;
            $state = self::plannedState($sheet, $target, $line, $budgetsId, $service);
         }
         $item = self::loadItem($target['itemtype'], $target['items_id']);
         $rows[] = [
            'name'   => (string) ($item?->fields['name'] ?? '') ?: '#' . $target['items_id'],
            'type'   => Assetsign::getItemtypeLabel($target['itemtype']),
            'budget' => BudgetSettings::budgetName($budgetsId),
         ] + self::describe($state);
      }

      return [
         'is_handover' => $isHandover,
         'is_done'     => $results !== [],
         'service'     => $service['label'],
         'rows'        => $rows,
      ];
   }

   /**
    * @param array{itemtype: string, items_id: int, returned: bool, missing: bool} $target
    * @param array<string, mixed>|null $line
    * @param array{source: string, id: int, label: string} $service
    */
   private static function plannedState(Assetsign $sheet, array $target, ?array $line, int $budgetsId, array $service): string {
      $isDraft = in_array((int) $sheet->fields['status'], [Assetsign::STATUS_DRAFT, Assetsign::STATUS_PENDING], true);

      return match (true) {
         $target['missing']                                    => self::MISSING,
         $target['returned'] && $budgetsId <= 0                => self::NO_STOCK,
         !$target['returned'] && $budgetsId <= 0               => self::serviceProblem($service, $budgetsId),
         $line === null && !$isDraft                           => self::NOT_CHECKED,
         $line !== null && (int) $line['infocom_rights'] === 0 => self::NO_RIGHT,
         self::awaitsReturnCheck($sheet)                       => self::WAITING_CHECK,
         Transfer::getPeer($sheet) !== null                    => self::WAITING_PEER,
         default                                               => self::PLANNED,
      };
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `infocom_rights` int NOT NULL DEFAULT 0,
                `result` varchar(50) NOT NULL DEFAULT \'\',
                `budgets_id` int unsigned NOT NULL DEFAULT 0,
                `date_done` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`,`itemtype`,`items_id`),
                KEY `item` (`itemtype`,`items_id`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `budgets_id` (`budgets_id`),
                CONSTRAINT `fk_budgetline_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
