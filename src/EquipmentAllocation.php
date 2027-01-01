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
use Log;
use Migration;
use Profile_User;
use Session;
use User;

/**
 * Issue #611 : profil de dotation choisi pour une personne ou un lieu, onglet « Dotation » de leur fiche,
 * champ de l'action groupée « Modifier », et page Parc > AssetSign > Dotations.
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
   /** Numéro de la colonne et du critère « Profil de dotation » des utilisateurs et des lieux. */
   public const SEARCH_OPTION = 5611;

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
      // Issue #652 : une dérogation vaut pour le profil qui était choisi, pas pour le suivant.
      EquipmentExemption::onProfileChange($target);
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
      EquipmentExemption::onProfilePurge($old->getID());
   }

   /** Hook de suppression définitive d'un utilisateur ou d'un lieu. */
   public static function onTargetPurge(CommonDBTM $target): void {
      global $DB;

      $DB->delete(self::TABLE, ['itemtype' => $target::class, 'items_id' => $target->getID()]);
      EquipmentExemption::onTargetPurge($target);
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
         'exemption'      => self::exemptionParams($item, $row),
      ]);

      return true;
   }

   /**
    * Issue #652 : données du bloc « Dérogation », dans l'onglet et sur sa page. L'appelant a vérifié la
    * lecture de la personne ou du lieu.
    *
    * @param array<string, mixed>|null $row résultat déjà calculé
    * @return array<string, mixed>|null
    */
   public static function exemptionParams(CommonDBTM $target, ?array $row = null): ?array {
      global $CFG_GLPI;

      $row ??= EquipmentCompliance::forTarget($target);

      return $row === null ? null : [
         'row'       => self::forDisplay([$row], $target::class)[0],
         'itemtype'  => $target::class,
         'items_id'  => $target->getID(),
         'can_grant' => EquipmentExemption::canGrant($target),
         'history'   => EquipmentExemption::history($target),
         'max_text'  => EquipmentExemption::MAX_TEXT,
         'form_url'  => $CFG_GLPI['root_doc'] . EquipmentExemption::PAGE,
      ];
   }

   /**
    * Ajoute aux lignes affichées leurs liens, et l'auteur de leur dérogation.
    *
    * @param list<array<string, mixed>> $rows
    * @return list<array<string, mixed>>
    */
   public static function forDisplay(array $rows, string $target): array {
      global $CFG_GLPI;

      $canGrant = EquipmentExemption::hasRight();
      $authors = EquipmentExemption::userNames(array_column(array_filter(array_column($rows, 'exemption')), 'users_id'));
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
         $canStart = $canGrant && $row['exemption_max'] > 0
            && in_array($row['status'], [EquipmentCompliance::MISSING, EquipmentCompliance::SURPLUS, EquipmentCompliance::BOTH], true);
         $row['exemption_url'] = $row['exemption'] !== null || $canStart
            ? $CFG_GLPI['root_doc'] . EquipmentExemption::PAGE . '?itemtype=' . $target . '&items_id=' . $row['id']
            : '';
         if ($row['exemption'] !== null) {
            $row['exemption']['author'] = $authors[$row['exemption']['users_id']];
         }
         $row['hidden_text'] = $row['hidden'] > 0 ? EquipmentCompliance::hiddenText($row['hidden']) : '';
      }
      unset($row);

      return $target === User::class ? $rows : array_map(self::peopleForDisplay(...), $rows);
   }

   /**
    * Issue #695 : lien vers chaque personne affectée à un lieu ; les autres sont seulement comptées.
    *
    * @param array<string, mixed> $row
    * @return array<string, mixed>
    */
   private static function peopleForDisplay(array $row): array {
      foreach ($row['people']['visible'] as &$person) {
         $person['url'] = User::getFormURLWithID($person['id']);
      }
      unset($person);
      $hidden = $row['people']['hidden'];
      $row['people']['hidden_text'] = $hidden > 0 ? EquipmentCompliance::hiddenPeopleText($hidden) : '';

      return $row;
   }

   // ------------------------------------------------------------------- Actions > Modifier (issue #650)

   /**
    * Liste des profils affichée par l'action « Modifier » des listes d'utilisateurs et de lieux, à la place
    * de celle de GLPI, qui proposerait aussi les profils désactivés.
    *
    * @param array<string, mixed> $searchOption
    * @return bool false si ce champ n'est pas le profil de dotation : GLPI l'affiche lui-même
    */
   public static function showMassiveUpdateField(string $itemtype, array $searchOption): bool {
      if (($searchOption['table'] ?? '') !== EquipmentProfile::getTable()) {
         return false;
      }
      TemplateRenderer::getInstance()->display('@assetsign/_equipment_massive_action.html.twig', [
         'field'   => self::PROFILE_FIELD,
         'choices' => EquipmentProfile::choicesFor($itemtype),
      ]);

      return true;
   }

   /**
    * Hook de modification d'un utilisateur ou d'un lieu : enregistre le profil envoyé par « Modifier ». Le
    * profil n'est pas une colonne de GLPI ; un refus annule la modification, avec son explication.
    */
   public static function onTargetUpdate(CommonDBTM $target): void {
      if (!is_array($target->input) || !array_key_exists(self::PROFILE_FIELD, $target->input)) {
         return;
      }
      $value = $target->input[self::PROFILE_FIELD];
      $error = match (true) {
         !is_int($value) && !(is_string($value) && ctype_digit($value))
            => __('Choisissez un profil, ou « Aucun » pour le retirer.', 'assetsign'),
         !self::canAssign($target)
            => sprintf(__('Vous ne pouvez pas changer le profil de dotation de %s.', 'assetsign'), $target->getName()),
         !self::assign($target, (int) $value)
            => sprintf(__('Ce profil ne vaut pas pour l\'entité de %s.', 'assetsign'), $target->getName()),
         default => '',
      };
      if ($error !== '') {
         Session::addMessageAfterRedirect(htmlescape($error), true, ERROR);
         $target->input = false;
      }
   }

   /**
    * Colonne et critère « Profil de dotation » des listes d'utilisateurs et de lieux, et champ de leur action
    * « Modifier » pour qui peut choisir un profil.
    *
    * @return list<array<string, mixed>>
    */
   public static function searchOptionsFor(string $itemtype): array {
      if (!self::canViewTarget($itemtype) || !EquipmentProfile::isAvailableFor($itemtype)) {
         return [];
      }

      return [[
         'id'            => self::SEARCH_OPTION,
         'table'         => EquipmentProfile::getTable(),
         'field'         => 'name',
         'name'          => EquipmentProfile::getTypeName(1),
         'datatype'      => 'dropdown',
         'condition'     => ['target_itemtype' => $itemtype],
         'massiveaction' => (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE),
         'joinparams'    => [
            'beforejoin' => ['table' => self::TABLE, 'joinparams' => ['jointype' => 'itemtype_item']],
         ],
      ]];
   }

   /**
    * Issue #647 : liste GLPI des utilisateurs ou des lieux qui ont ce profil. Vide si la personne connectée
    * ne peut pas filtrer cette liste par profil : elle s'ouvrirait en entier.
    */
   public static function targetsUrl(string $target, int $profileId, bool $isActive): string {
      // Un profil actif de la liste suffit : pas de requête par ligne.
      if ($profileId <= 0 || !self::canViewTarget($target) || (!$isActive && !EquipmentProfile::isAvailableFor($target))) {
         return '';
      }

      return $target::getSearchURL() . '?' . \Toolbox::append_params([
         'reset'    => 'reset',
         'criteria' => [['link' => 'AND', 'field' => self::SEARCH_OPTION, 'searchtype' => 'equals', 'value' => $profileId]],
      ]);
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
