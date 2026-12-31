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
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\Capacity\HasDocumentsCapacity;
use Glpi\Asset\Capacity\HasHistoryCapacity;
use Session;

/**
 * Issue #268 : badges d'accès. Un badge est un actif personnalisé de GLPI : remise, restitution, départ et
 * attestation sont ceux de tout matériel. Cette classe porte le réglage (type d'actif choisi par entité), le
 * masquage du numéro et la création, sur demande, du type « Badge d'accès ».
 *
 * Profils d'accès : AccessProfile (intitulé) et BadgeAccess (profils d'un badge). Retrait des accès, noté
 * par une personne : BadgeRemoval. Badges à désactiver : BadgeWatch. Rien n'est envoyé au système de
 * contrôle d'accès ; les zones et la sécurité des locaux relèvent de GRC Manager.
 */
final class Badge
{
   /** Nom système du type créé par le plugin ; suivi d'un chiffre s'il est déjà pris. */
   private const SYSTEM_NAME = 'AccessBadge';

   private const CUSTOM_ASSET_PREFIX = 'Glpi\\CustomAsset\\';

   /** Caractères laissés visibles à la fin d'un numéro masqué. */
   private const VISIBLE_DIGITS = 3;

   public static function getIcon(): string {
      return 'ti ti-id-badge-2';
   }

   public static function getUrl(): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/badge.form.php';
   }

   // --------------------------------------------------------------------------------- Réglages

   /** @return array<string, string> actifs personnalisés actifs, seuls types qui peuvent être des badges */
   public static function typeChoices(): array {
      $choices = [];
      foreach (Config::getAllManageableItemtypes() as $itemtype) {
         if (str_starts_with($itemtype, self::CUSTOM_ASSET_PREFIX) && is_a($itemtype, CommonDBTM::class, true)) {
            $choices[$itemtype] = $itemtype::getTypeName(1);
         }
      }

      return $choices;
   }

   /** Type reçu d'un formulaire ou d'un import ; vide s'il n'existe pas. */
   public static function normalizeType(mixed $input): string {
      return is_string($input) && str_starts_with($input, self::CUSTOM_ASSET_PREFIX)
         && in_array($input, Config::getAllManageableItemtypes(), true) ? $input : '';
   }

   /** Type des badges de cette entité, null si le suivi n'est pas activé. */
   public static function itemtypeFor(int $entitiesId): ?string {
      $fields = Config::getForEntity($entitiesId)->fields;
      $itemtype = empty($fields['enable_badges']) ? '' : self::normalizeType($fields['badge_itemtype'] ?? '');

      return $itemtype !== '' ? $itemtype : null;
   }

   public static function isBadge(CommonDBTM $item): bool {
      return str_starts_with($item::class, self::CUSTOM_ASSET_PREFIX)
         && self::itemtypeFor((int) ($item->fields['entities_id'] ?? 0)) === $item::class;
   }

   /** @return list<string> types de badge des entités où le suivi est activé */
   public static function activeItemtypes(): array {
      global $DB;

      $itemtypes = [];
      foreach ($DB->request([
         'SELECT'   => ['badge_itemtype'],
         'DISTINCT' => true,
         'FROM'     => Config::getTable(),
         'WHERE'    => ['enable_badges' => 1, 'NOT' => ['badge_itemtype' => '']],
      ]) as $row) {
         $itemtype = self::normalizeType($row['badge_itemtype']);
         if ($itemtype !== '') {
            $itemtypes[] = $itemtype;
         }
      }

      return $itemtypes;
   }

   /** Les profils d'accès n'apparaissent dans les intitulés que si une entité suit ses badges. */
   public static function isUsedAnywhere(): bool {
      return self::activeItemtypes() !== [];
   }

   /** Création du type : réglage du plugin et droit de GLPI sur les actifs personnalisés. */
   public static function canCreateType(): bool {
      return (bool) Session::haveRight(Config::$rightname, UPDATE) && (bool) AssetDefinition::canCreate();
   }

   /**
    * Crée le type d'actif « Badge d'accès », puis active le suivi pour cette entité avec ce type. Seul le
    * profil de la personne connectée reçoit des droits : les autres se donnent dans la fiche du type.
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function createType(int $entitiesId): AssetDefinition {
      if (!self::canCreateType() || !Session::haveAccessToEntity($entitiesId)) {
         throw new \RuntimeException(__('Vous n\'avez pas le droit de créer un type d\'actif.', 'assetsign'));
      }
      $definition = new AssetDefinition();
      $id = $definition->add([
         'system_name'  => self::freeSystemName(),
         'label'        => __('Badge d\'accès', 'assetsign'),
         'icon'         => self::getIcon(),
         'is_active'    => 1,
         'capacities'   => [['name' => HasHistoryCapacity::class], ['name' => HasDocumentsCapacity::class]],
         'profiles'     => [
            (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) => READ | UPDATE | CREATE | DELETE | PURGE,
         ],
         // Un badge n'a ni réseau, ni type d'alimentation : seulement ce qui sert à le remettre.
         'fields_display' => ['name', 'states_id', 'locations_id', 'serial', 'otherserial', 'users_id', 'groups_id', 'comment'],
      ]);
      if (!$id || !$definition->getFromDB((int) $id)) {
         throw new \RuntimeException(__('Le type d\'actif n\'a pas pu être créé.', 'assetsign'));
      }
      self::selectType($entitiesId, $definition->getAssetClassName());

      return $definition;
   }

   private static function freeSystemName(): string {
      global $DB;

      $used = [];
      foreach ($DB->request(['SELECT' => ['system_name'], 'FROM' => AssetDefinition::getTable()]) as $row) {
         $used[] = strtolower((string) $row['system_name']);
      }
      for ($i = 1, $name = self::SYSTEM_NAME; in_array(strtolower($name), $used, true); $name = self::SYSTEM_NAME . $i) {
         $i++;
      }

      return $name;
   }

   /** Active le suivi avec ce type ; tous les autres réglages de l'entité sont repris tels quels. */
   private static function selectType(int $entitiesId, string $itemtype): void {
      $current = Config::getForEntity($entitiesId);
      $managed = $current->getManagedItemtypes();
      Config::upsertForEntity($entitiesId, ConfigTransfer::buildFormInput($current->fields, [
         'enable_badges'     => 1,
         'badge_itemtype'    => $itemtype,
         'managed_itemtypes' => array_values(array_unique([...$managed, $itemtype])),
      ]));
   }

   /** @return array<string, mixed> bloc du réglage, onglet Général de la configuration */
   public static function settings(Config $config): array {
      $itemtype = self::normalizeType($config->fields['badge_itemtype'] ?? '');

      return [
         'enabled'      => !empty($config->fields['enable_badges']),
         'itemtype'     => $itemtype,
         'choices'      => self::typeChoices(),
         'can_create'   => self::canCreateType(),
         'type_url'     => $itemtype !== '' && AssetDefinition::canView() ? self::definitionUrl($itemtype) : '',
         'profiles_url' => (bool) Session::haveRight(AccessProfile::$rightname, READ) ? AccessProfile::getSearchURL() : '',
         'action'       => self::getUrl(),
      ];
   }

   private static function definitionUrl(string $itemtype): string {
      $definition = new AssetDefinition();
      $systemName = substr($itemtype, strlen(self::CUSTOM_ASSET_PREFIX), -strlen('Asset'));

      return $definition->getFromDBByCrit(['system_name' => $systemName])
         ? AssetDefinition::getFormURLWithID($definition->getID())
         : '';
   }

   // ----------------------------------------------------------------------------- Numéro du badge

   /** « •••042 » : assez pour reconnaître le badge que l'on a en main, pas pour le recopier. */
   public static function mask(string $number): string {
      if ($number === '') {
         return '';
      }

      return '•••' . (mb_strlen($number) > 2 * self::VISIBLE_DIGITS ? mb_substr($number, -self::VISIBLE_DIGITS) : '');
   }

   /**
    * Numéros d'un matériel pour un message, un ticket ou un écran lu sans droit sur le matériel : masqués
    * si c'est un badge, inchangés sinon.
    *
    * @template T of array<string, mixed>
    * @param T $line ligne avec les clés serial et otherserial (facultatives)
    * @return T
    */
   public static function maskLine(array $line, string $itemtype, int $itemsId): array {
      if (!str_starts_with($itemtype, self::CUSTOM_ASSET_PREFIX) || !is_a($itemtype, CommonDBTM::class, true)) {
         return $line;
      }
      $item = new $itemtype();
      if (!$item->getFromDB($itemsId) || !self::isBadge($item)) {
         return $line;
      }
      foreach (['serial', 'otherserial'] as $field) {
         if (isset($line[$field])) {
            $line[$field] = self::mask((string) $line[$field]);
         }
      }

      return $line;
   }

   /**
    * Même ligne pour la personne connectée : numéros en clair si elle détient le badge ou peut le lire.
    *
    * @template T of array<string, mixed>
    * @param T $line
    * @return T
    */
   public static function maskUnlessReadable(array $line, string $itemtype, int $itemsId): array {
      if (!str_starts_with($itemtype, self::CUSTOM_ASSET_PREFIX) || !is_a($itemtype, CommonDBTM::class, true)) {
         return $line;
      }
      $item = new $itemtype();
      $userId = (int) Session::getLoginUserID();
      if ($item->can($itemsId, READ) || ($userId > 0 && (int) ($item->fields['users_id'] ?? 0) === $userId)) {
         return $line;
      }

      return self::maskLine($line, $itemtype, $itemsId);
   }

   // ------------------------------------------------------------------------------------- Droits

   /** Badge que la personne connectée peut modifier (accès, perte, retrait), null sinon. */
   public static function editable(string $itemtype, int $itemsId): ?CommonDBTM {
      if (self::normalizeType($itemtype) === '' || $itemsId <= 0) {
         return null;
      }
      $item = getItemForItemtype($itemtype);

      return $item instanceof CommonDBTM && self::canEdit($item, $itemsId) && self::isBadge($item) ? $item : null;
   }

   private static function canEdit(CommonDBTM $item, int $itemsId): bool {
      return (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE) && (bool) $item->can($itemsId, UPDATE);
   }

   // ----------------------------------------------------------------------------- Fiche du badge

   /**
    * Bloc « Accès du badge » de l'onglet Attributions, null si ce matériel n'est pas un badge.
    *
    * @return array<string, mixed>|null
    */
   public static function tabData(CommonDBTM $item): ?array {
      if (!self::isBadge($item) || !$item->can($item->getID(), READ)) {
         return null;
      }
      $canEdit = self::canEdit($item, $item->getID());
      $state = BadgeWatch::forItem($item);

      return [
         'itemtype'    => $item::class,
         'items_id'    => $item->getID(),
         'accesses'    => BadgeAccess::forDisplay($item),
         'choices'     => $canEdit ? BadgeAccess::choicesFor($item) : [],
         'can_edit'    => $canEdit,
         'can_add_profile' => (bool) AccessProfile::canCreate(),
         'profile_url' => AccessProfile::getFormURL(),
         'state'       => $state,
         'last'        => BadgeRemoval::lastConfirmed($item, $canEdit),
         'today'       => date('Y-m-d'),
         'action'      => self::getUrl(),
      ];
   }

   /**
    * Rappel sur la fiche du badge elle-même, avec un lien vers l'onglet ; null s'il n'y a rien à montrer.
    *
    * @return array<string, mixed>|null
    */
   public static function summaryFor(CommonDBTM $item): ?array {
      if ($item->isNewItem() || !self::isBadge($item) || !TabRight::canView(Assetsign::class, $item)) {
         return null;
      }

      return [
         'accesses' => BadgeAccess::forDisplay($item),
         'state'    => BadgeWatch::forItem($item),
         'url'      => self::tabUrl($item::class, $item->getID()),
      ];
   }

   /** Onglet Attributions du badge : GLPI ignore « forcetab » pour un actif personnalisé, pas ce couple. */
   public static function tabUrl(string $itemtype, int $itemsId): string {
      return $itemtype::getFormURLWithID($itemsId) . '&' . http_build_query(['itemtype' => $itemtype, 'glpi_tab' => Assetsign::class . '$1']);
   }

   /** Suppression définitive du badge : ses accès et ses retraits disparaissent avec lui. */
   public static function onPurge(CommonDBTM $item): void {
      global $DB;

      if (str_starts_with($item::class, self::CUSTOM_ASSET_PREFIX)) {
         $where = ['itemtype' => $item::class, 'items_id' => $item->getID()];
         $DB->delete(BadgeAccess::TABLE, $where);
         $DB->delete(BadgeRemoval::TABLE, $where);
      }
   }
}
