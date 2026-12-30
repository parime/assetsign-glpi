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
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Event;
use Location;
use Log;
use MassiveAction;
use Migration;
use Profile_User;
use Session;
use User;

/**
 * Issue #611 : profil de dotation choisi pour une personne ou un lieu, onglet « Dotation » de leur fiche,
 * action de masse, et page Parc > AssetSign > Dotations.
 *
 * Une ligne par personne ou lieu : `itemtype` et `items_id` désignent ce qui reçoit le profil. Un titre
 * (`UserTitle`) ou un groupe (`Group`) pourra s'y ajouter sans changer la table ; le choix fait dans la
 * fiche resterait alors prioritaire.
 *
 * Droits : lecture des attributions (Profile::RIGHT_ASSETSIGN) et de la personne ou du lieu pour voir ;
 * modification des attributions et de la personne ou du lieu pour choisir. Aucun nom n'est enregistré :
 * la ligne disparaît avec le compte ou le lieu, et l'historique GLPI de la fiche garde les changements.
 */
class EquipmentAllocation extends CommonGLPI
{
   public const TABLE = 'glpi_plugin_assetsign_equipmentallocations';
   public const PROFILE_FIELD = 'plugin_assetsign_equipmentprofiles_id';
   public const PAGE = '/plugins/assetsign/front/equipmentcompliance.php';
   public const ACTION = 'set_equipment_profile';

   public static function getTypeName($nb = 0): string {
      return __('Dotations', 'assetsign');
   }

   public static function getMenuName(): string {
      return self::getTypeName();
   }

   public static function getIcon(): string {
      return EquipmentProfile::getIcon();
   }

   /** Lecture des attributions et des utilisateurs, ou des lieux. */
   public static function canViewTarget(string $target): bool {
      return in_array($target, EquipmentProfile::TARGETS, true)
         && (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)
         && (bool) $target::canView();
   }

   /** @return list<class-string<CommonDBTM>> personnes ou lieux pour lesquels un profil existe et que l'on peut lire */
   public static function availableTargets(): array {
      return array_values(array_filter(
         EquipmentProfile::TARGETS,
         static fn (string $target): bool => self::canViewTarget($target) && EquipmentProfile::isAvailableFor($target)
      ));
   }

   /**
    * Page affichée une fois le premier profil créé.
    *
    * @return array{title: string, page: string, icon: string}|false
    */
   public static function getMenuContent() {
      if (self::availableTargets() === []) {
         return false;
      }

      return ['title' => self::getMenuName(), 'page' => self::PAGE, 'icon' => self::getIcon()];
   }

   // ------------------------------------------------------------------------------ Attribution

   public static function countUses(int $profileId): int {
      return countElementsInTable(self::TABLE, [self::PROFILE_FIELD => $profileId]);
   }

   /** Profil enregistré pour une personne ou un lieu, 0 si aucun. */
   public static function profileOf(CommonDBTM $target): int {
      global $DB;

      $row = $DB->request([
         'SELECT' => [self::PROFILE_FIELD],
         'FROM'   => self::TABLE,
         'WHERE'  => ['itemtype' => $target::class, 'items_id' => $target->getID()],
      ])->current();

      return (int) ($row[self::PROFILE_FIELD] ?? 0);
   }

   /** Droit de choisir le profil : attributions, et fiche de la personne ou du lieu. */
   public static function canAssign(CommonDBTM $target): bool {
      return in_array($target::class, EquipmentProfile::TARGETS, true)
         && (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE)
         && (bool) $target->can($target->getID(), UPDATE)
         && !self::hasUnreadableProfile($target);
   }

   /** Un profil d'une entité non visible n'est ni nommé, ni remplacé par qui ne le voit pas. */
   private static function hasUnreadableProfile(CommonDBTM $target): bool {
      $profile = new EquipmentProfile();

      return $profile->getFromDB(self::profileOf($target))
         && !Session::haveAccessToEntity((int) $profile->fields['entities_id'], (bool) $profile->fields['is_recursive']);
   }

   /** @return array<int, string> profils que l'on peut choisir pour cette personne ou ce lieu */
   public static function choicesFor(CommonDBTM $target): array {
      $entities = [(int) ($target->fields['entities_id'] ?? 0)];
      if ($target instanceof User) {
         $entities = array_merge($entities, array_map('intval', Profile_User::getUserEntities($target->getID(), true)));
      }

      return EquipmentProfile::choicesFor($target::class, array_values(array_unique($entities)));
   }

   /**
    * Enregistre, change ou retire (0) le profil. L'appelant a vérifié canAssign().
    *
    * @return bool false si ce profil ne peut pas être choisi pour cette personne ou ce lieu
    */
   public static function assign(CommonDBTM $target, int $profileId): bool {
      global $DB;

      $current = self::profileOf($target);
      if ($profileId === $current) {
         return true;
      }
      if ($profileId !== 0 && !isset(self::choicesFor($target)[$profileId])) {
         return false;
      }
      $key = ['itemtype' => $target::class, 'items_id' => $target->getID()];
      $name = static fn (int $id): string => $id > 0
         ? (string) \Dropdown::getDropdownName(EquipmentProfile::getTable(), $id)
         : __('Aucun', 'assetsign');
      $change = sprintf(__('Profil de dotation : %1$s, avant : %2$s', 'assetsign'), $name($profileId), $name($current));
      if ($profileId === 0) {
         $DB->delete(self::TABLE, $key);
      } else {
         $now = date('Y-m-d H:i:s');
         $DB->updateOrInsert(self::TABLE, $key + [
            self::PROFILE_FIELD => $profileId,
            'date_mod'          => $now,
         ] + ($current === 0 ? ['date_creation' => $now] : []), $key);
      }
      Log::history($target->getID(), $target::class, ['0', '', $change], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);

      return true;
   }

   /** Profil supprimé : remplacé par un autre du même type si l'on en a choisi un, sinon retiré. */
   public static function replaceProfile(EquipmentProfile $old, int $newId): void {
      global $DB;

      $new = new EquipmentProfile();
      $where = [self::PROFILE_FIELD => $old->getID()];
      if ($newId > 0 && $new->getFromDB($newId) && $new->fields['target_itemtype'] === $old->fields['target_itemtype']) {
         $DB->update(self::TABLE, [self::PROFILE_FIELD => $newId], $where);
      } else {
         $DB->delete(self::TABLE, $where);
      }
   }

   /** Hook de suppression définitive d'un utilisateur ou d'un lieu. */
   public static function onTargetPurge(CommonDBTM $target): void {
      global $DB;

      $DB->delete(self::TABLE, ['itemtype' => $target::class, 'items_id' => $target->getID()]);
   }

   // ----------------------------------------------------------------------------------- Onglet

   public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string {
      return $item instanceof CommonDBTM && !$item->isNewItem()
         && self::canViewTarget($item::class) && EquipmentProfile::isAvailableFor($item::class)
         ? self::createTabEntry(__('Dotation', 'assetsign'), 0, null, self::getIcon())
         : '';
   }

   public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool {
      global $CFG_GLPI;

      if (!$item instanceof CommonDBTM || !self::canViewTarget($item::class) || !$item->can($item->getID(), READ)) {
         return false;
      }
      $row = EquipmentCompliance::forTarget($item);
      if ($row === null) {
         return false;
      }
      $profile = new EquipmentProfile();
      $hasProfile = $row['profile_id'] > 0 && $profile->getFromDB($row['profile_id']);
      $current = self::profileOf($item);
      $choices = self::choicesFor($item);
      if ($hasProfile) {
         // Un profil déjà choisi reste dans la liste, même s'il ne vaut plus pour cette entité.
         $choices += [$current => $row['profile']];
      }
      $root = $CFG_GLPI['root_doc'];
      TemplateRenderer::getInstance()->display('@assetsign/equipment_tab.html.twig', [
         'row'            => self::forDisplay([$row], $item::class)[0],
         'is_user'        => $item instanceof User,
         'itemtype'       => $item::class,
         'items_id'       => $item->getID(),
         'current'        => $current,
         'choices'        => $choices,
         'can_assign'     => self::canAssign($item),
         'count_assigned' => $hasProfile && !empty($profile->fields['count_assigned']),
         'comment'        => $hasProfile ? (string) ($profile->fields['comment'] ?? '') : '',
         'form_url'       => $root . '/plugins/assetsign/front/equipmentallocation.form.php',
         'list_url'       => $root . self::PAGE . '?target=' . $item::class,
      ]);

      return true;
   }

   /**
    * Ajoute aux lignes affichées leurs liens ; aucune requête.
    *
    * @param list<array<string, mixed>> $rows
    * @return list<array<string, mixed>>
    */
   public static function forDisplay(array $rows, string $target): array {
      $canPrepare = $target === User::class && (bool) Session::haveRight(Assetsign::$rightname, UPDATE);
      foreach ($rows as &$row) {
         $row['url'] = $target::getFormURLWithID($row['id']);
         $row['prepare_url'] = $canPrepare && $row['missing'] !== [] ? Assetsign::getFormURL() . '?for_user=' . $row['id'] : '';
         foreach ($row['surplus'] as &$group) {
            foreach ($group['items'] as &$item) {
               $item['url'] = $item['itemtype']::getFormURLWithID($item['id']);
            }
            unset($item);
            $group['hidden_text'] = $group['hidden'] > 0 ? EquipmentCompliance::hiddenText($group['hidden']) : '';
         }
         unset($group);
         foreach ($row['items'] as &$item) {
            $item['url'] = $item['visible'] ? $item['itemtype']::getFormURLWithID($item['id']) : '';
         }
         unset($item);
         $row['hidden_text'] = $row['hidden'] > 0 ? EquipmentCompliance::hiddenText($row['hidden']) : '';
      }
      unset($row);

      return $rows;
   }

   // -------------------------------------------------------------------------- Action de masse

   /** @return array<string, string> */
   public static function massiveActionsFor(string $itemtype): array {
      if (!self::canViewTarget($itemtype)
         || !Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE)
         || !(bool) $itemtype::canUpdate()
         || !EquipmentProfile::isAvailableFor($itemtype)
      ) {
         return [];
      }

      return [self::class . MassiveAction::CLASS_ACTION_SEPARATOR . self::ACTION => __('Choisir le profil de dotation', 'assetsign')];
   }

   public static function showMassiveActionsSubForm(MassiveAction $ma): bool {
      if ($ma->getAction() !== self::ACTION) {
         return parent::showMassiveActionsSubForm($ma);
      }
      TemplateRenderer::getInstance()->display('@assetsign/_equipment_massive_action.html.twig', [
         'choices' => EquipmentProfile::choicesFor((string) $ma->getItemtype(false)),
      ]);

      return true;
   }

   /** @param array<int|string> $ids */
   public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids): void {
      if ($ma->getAction() !== self::ACTION) {
         parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
         return;
      }
      $value = $ma->getInput()['equipment_profile'] ?? '';
      foreach ($ids as $id) {
         if (!is_string($value) || !ctype_digit($value)) {
            $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
         } else if (!$item->getFromDB((int) $id) || !self::canAssign($item)) {
            $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
         } else if (self::assign($item, (int) $value)) {
            $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_OK);
         } else {
            $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
            // Le cœur affiche ce message tel quel.
            $ma->addMessage(htmlescape(sprintf(__('Ce profil ne vaut pas pour l\'entité de %s.', 'assetsign'), $item->getName())));
         }
      }
   }

   /**
    * Colonne et critère « Profil de dotation » des listes d'utilisateurs et de lieux.
    *
    * @return list<array<string, mixed>>
    */
   public static function searchOptionsFor(string $itemtype): array {
      if (!self::canViewTarget($itemtype) || !EquipmentProfile::isAvailableFor($itemtype)) {
         return [];
      }

      return [[
         'id'            => 5611,
         'table'         => EquipmentProfile::getTable(),
         'field'         => 'name',
         'name'          => EquipmentProfile::getTypeName(1),
         'datatype'      => 'dropdown',
         'condition'     => ['target_itemtype' => $itemtype],
         'massiveaction' => false,
         'joinparams'    => [
            'beforejoin' => ['table' => self::TABLE, 'joinparams' => ['jointype' => 'itemtype_item']],
         ],
      ]];
   }

   /** Export consigné dans le journal de GLPI (Administration > Journaux). */
   public static function logExport(int $count): void {
      Event::log((int) ($_SESSION['glpiactive_entity'] ?? 0), 'entity', 4, 'setup', sprintf(
         __('AssetSign, dotations : %1$s exporte %2$d ligne(s)', 'assetsign'),
         (string) ($_SESSION['glpiname'] ?? ''),
         $count
      ));
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `' . self::PROFILE_FIELD . '` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `item` (`itemtype`, `items_id`),
                KEY `' . self::PROFILE_FIELD . '` (`' . self::PROFILE_FIELD . '`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
