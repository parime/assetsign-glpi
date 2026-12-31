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

use CommonGLPI;
use Glpi\Plugin\Hooks;
use Session;

/**
 * Issue #377 : application mobile du technicien (PWA), desactivee par defaut (Config::enable_offline_app).
 *
 * Avec le reseau, le technicien choisit les inventaires physiques et les fiches a emporter
 * (front/mobile.php). Sans reseau, la page statique public/offline.html, servie par le service worker
 * public/sw.js, enregistre ses saisies dans le navigateur (IndexedDB). De retour, front/mobile.php les
 * envoie une par une a OfflineSync, qui refait tous les controles du serveur.
 *
 * Le service worker ne garde que des fichiers statiques du plugin, jamais une page de GLPI. Donnees
 * gardees sur l'appareil : uniquement prepare() et les saisies ; effacees a la deconnexion, au
 * changement de compte et apres Config::offline_retention_days jours (public/js/offline/guard.js).
 */
class OfflineApp extends CommonGLPI
{
   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

   public const DEFAULT_RETENTION_DAYS = 7;

   public const MAX_RETENTION_DAYS = 30;

    /** Inventaires et fiches emportes au plus, chacun. */
   public const MAX_PREPARED = 50;

    /** Fiches proposees au plus : celles du technicien d'abord, puis les plus recentes. */
   private const MAX_CHOICES = 100;

   public static function getTypeName($nb = 0): string {
       return __('Application mobile', 'assetsign');
   }

   public static function getIcon(): string {
       return 'ti ti-device-mobile';
   }

    /** @return array{title: string, page: string, icon: string}|false */
   public static function getMenuContent(): array|false {
      if (!Session::haveRight(self::RIGHTNAME, UPDATE) || !self::isEnabledFor((int) Session::getActiveEntity())) {
          return false;
      }
       return [
           'title' => self::getTypeName(),
           'page'  => '/plugins/assetsign/front/mobile.php',
           'icon'  => self::getIcon(),
       ];
   }

   public static function clampRetentionDays(int $days): int {
       return max(1, min(self::MAX_RETENTION_DAYS, $days));
   }

   public static function isEnabledFor(int $entitiesId): bool {
       return !empty(Config::getForEntity($entitiesId)->fields['enable_offline_app']);
   }

    /**
     * Ligne lue en entier et champ facultatif : appelee a chaque page, elle ne doit pas echouer entre la
     * copie d'une nouvelle version et sa mise a jour en base.
     */
   private static function isEnabledSomewhere(): bool {
       global $DB;

      foreach ($DB->request(['FROM' => Config::getTable()]) as $row) {
         if (!empty($row['enable_offline_app'])) {
             return true;
         }
      }
       return false;
   }

    /**
     * Appelee par plugin_init_assetsign() : balises et script qui effacent les donnees de l'appareil quand
     * un autre compte se connecte, a la deconnexion ou quand l'option est retiree. Sur toutes les pages de
     * GLPI, car la personne suivante peut n'ouvrir aucune page du plugin ; sans l'option, seulement sur les
     * pages du plugin.
     */
   public static function registerHooks(string $requestUri): void {
       global $PLUGIN_HOOKS;

       $enabled = self::isEnabledSomewhere();
      if (!$enabled && !str_contains($requestUri, '/assetsign/front/')) {
          return;
      }
       $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['assetsign'] = self::headerTags($enabled, str_contains($requestUri, '/assetsign/front/mobile.php'));
       $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['assetsign'][] = 'js/offline/guard.js';
   }

    /** @return list<array{tag: string, properties: array<string, string>}> */
   public static function headerTags(bool $enabled, bool $isAppPage): array {
       global $CFG_GLPI;

       $tags = [[
           'tag'        => 'meta',
           'properties' => [
               'name'    => 'assetsign-offline',
               'content' => $enabled ? (string) (int) Session::getLoginUserID() : 'off',
           ],
       ]];
       if ($enabled && $isAppPage) {
          $base = $CFG_GLPI['root_doc'] . '/plugins/assetsign/';
          $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'manifest', 'href' => $base . 'manifest.json']];
          $tags[] = ['tag' => 'link', 'properties' => ['rel' => 'apple-touch-icon', 'href' => $base . 'images/app/icon-192.png']];
       }
       return $tags;
   }

    /**
     * Inventaires ouverts et fiches modifiables que la personne peut emporter.
     *
     * @return array{campaigns: list<array{id: int, name: string, location: string}>, sheets: list<array<string, mixed>>}
     */
   public static function choices(int $usersId): array {
       global $DB;

       $campaigns = [];
      foreach ($DB->request([
              'SELECT' => ['id'],
              'FROM'   => PhysicalInventory::getTable(),
              'WHERE'  => ['is_closed' => 0] + getEntitiesRestrictCriteria(PhysicalInventory::getTable(), '', '', true),
              'ORDER'  => 'id DESC',
              'LIMIT'  => self::MAX_CHOICES,
          ]) as $row
      ) {
          $campaign = self::loadCampaign((int) $row['id']);
         if ($campaign !== null) {
             $campaigns[] = [
                 'id'       => $campaign->getID(),
                 'name'     => (string) $campaign->fields['name'],
                 'location' => (string) \Dropdown::getDropdownName('glpi_locations', (int) $campaign->fields['locations_id']),
             ];
         }
      }

       $criteria = [
           'type'       => [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN],
           'status'     => Assetsign::STATUSES_STILL_EDITABLE,
           'is_deleted' => 0,
       ];
       $sheets = [];
       foreach ([['users_id_tech' => $usersId], ['NOT' => ['users_id_tech' => $usersId]]] as $technician) {
          foreach ($DB->request([
                 'SELECT' => ['id'],
                 'FROM'   => Assetsign::getTable(),
                 'WHERE'  => [$criteria, $technician, getEntitiesRestrictCriteria(Assetsign::getTable(), '', '', true)],
                 'ORDER'  => 'id DESC',
                 'LIMIT'  => self::MAX_CHOICES - count($sheets),
             ]) as $row
          ) {
             $sheet = self::loadSheet((int) $row['id']);
             if ($sheet !== null) {
                $sheets[] = self::sheetSummary($sheet) + ['is_mine' => (int) $sheet->fields['users_id_tech'] === $usersId];
             }
          }
          if (count($sheets) >= self::MAX_CHOICES) {
             break;
          }
       }

       return ['campaigns' => $campaigns, 'sheets' => $sheets];
   }

    /** Inventaire ouvert, modifiable par la personne, dans une entite ou l'option est active ; sinon null. */
   private static function loadCampaign(int $id): ?PhysicalInventory {
       $campaign = new PhysicalInventory();
       return $id > 0
           && $campaign->getFromDB($id)
           && $campaign->can($id, UPDATE)
           && $campaign->isOpen()
           && self::isEnabledFor((int) $campaign->fields['entities_id']) ? $campaign : null;
   }

    /** Fiche encore modifiable, avec un etat des lieux, dans une entite ou l'option est active ; sinon null. */
   private static function loadSheet(int $id): ?Assetsign {
       $sheet = new Assetsign();
       return $id > 0
           && $sheet->getFromDB($id)
           && empty($sheet->fields['is_deleted'])
           && ConditionPhoto::canEditSheet($sheet)
           && self::isEnabledFor((int) $sheet->fields['entities_id']) ? $sheet : null;
   }

    /**
     * Ce que l'appareil garde pour les elements choisis, et rien d'autre : le nom de la personne qui recoit
     * le materiel n'est pas sur les fiches emportees. Un element hors de portee est ignore sans etre nomme.
     *
     * @param list<int> $campaignIds
     * @param list<int> $sheetIds
     * @param list<string> $itemKeys materiel des fiches a creer (« Type:id »)
     * @param list<int> $userIds personnes a qui le remettre
     * @return array{campaigns: list<array<string, mixed>>, sheets: list<array<string, mixed>>, items: list<array<string, mixed>>, people: list<array{id: int, name: string}>, skipped: int}
     */
   public static function prepare(array $campaignIds, array $sheetIds, array $itemKeys = [], array $userIds = []): array {
       $campaignIds = array_slice(array_values(array_unique($campaignIds)), 0, self::MAX_PREPARED);
       $sheetIds = array_slice(array_values(array_unique($sheetIds)), 0, self::MAX_PREPARED);
       $itemKeys = array_slice(array_values(array_unique($itemKeys)), 0, self::MAX_PREPARED);
       $userIds = array_slice(array_values(array_unique($userIds)), 0, self::MAX_PREPARED);

       $campaigns = [];
      foreach ($campaignIds as $id) {
          $campaign = self::loadCampaign($id);
         if ($campaign === null) {
             continue;
         }
          $locations = [];
         foreach ($campaign->getScanLocations() as $locationId => $name) {
             $locations[] = ['id' => $locationId, 'name' => $name];
         }
          $campaigns[] = ['id' => $id, 'name' => (string) $campaign->fields['name'], 'locations' => $locations];
      }

       $sheets = [];
      foreach ($sheetIds as $id) {
          $sheet = self::loadSheet($id);
         if ($sheet !== null) {
             $sheets[] = self::sheetForDevice($sheet);
         }
      }

       $items = [];
      foreach ($itemKeys as $key) {
          [$itemtype, $id] = explode(':', $key, 2) + ['', '0'];
          $item = OfflineCreation::loadItem($itemtype, (int) $id);
          $device = $item === null ? null : OfflineCreation::itemForDevice($item);
         if ($device !== null && ($device['handover'] || $device['return'])) {
             $items[] = $device;
         }
      }
       $people = [];
      foreach ($userIds as $id) {
          $person = OfflineCreation::loadPerson($id);
         if ($person !== null) {
             $people[] = ['id' => $id, 'name' => $person->getFriendlyName()];
         }
      }

       $asked = count($campaignIds) + count($sheetIds) + count($itemKeys) + count($userIds);
       return [
           'campaigns' => $campaigns,
           'sheets'    => $sheets,
           'items'     => $items,
           'people'    => $people,
           'skipped'   => $asked - count($campaigns) - count($sheets) - count($items) - count($people),
       ];
   }

    /** @return array{id: int, reference: string, type: string, item: string, serial: string} */
   private static function sheetSummary(Assetsign $sheet): array {
       $itemtype = (string) $sheet->fields['itemtype'];
       $serial = '';
      if (is_a($itemtype, \CommonDBTM::class, true)) {
          $item = new $itemtype();
         if ($item->getFromDB((int) $sheet->fields['items_id'])) {
             // Issue #268 : numéro d'un badge d'accès, masqué sans droit de lecture sur le badge.
             $line = Badge::maskUnlessReadable(['serial' => (string) ($item->fields['serial'] ?? '')], $itemtype, $item->getID());
             $serial = $line['serial'];
         }
      }
       return [
           'id'        => $sheet->getID(),
           'reference' => Assetsign::displayReference($sheet->fields),
           'type'      => Assetsign::getTypes()[(int) $sheet->fields['type']] ?? '',
           'item'      => Assetsign::resolveItemDisplayName($itemtype, (int) $sheet->fields['items_id']),
           'serial'    => $serial,
       ];
   }

    /** @return array<string, mixed> */
   public static function sheetForDevice(Assetsign $sheet): array {
       $config = Config::getForEntity((int) $sheet->fields['entities_id']);
       $values = $sheet->getChecklistValuesByItemId();
       $checklist = [];
      foreach (ChecklistItem::getActiveItemsForMovementType((int) $sheet->fields['type']) as $id => $point) {
          $checklist[] = [
              'id'      => $id,
              'name'    => (string) $point['name'],
              'type'    => $point['type'],
              'options' => $point['options'],
              'value'   => array_key_exists($id, $values) ? (string) $values[$id] : null,
          ];
      }
       $views = [];
      if (!empty($config->fields['enable_damage_annotation'])) {
          $images = DamageMarker::getViewImageFilenames((string) $sheet->fields['itemtype']);
         foreach (DamageMarker::getViewLabels() as $index => $label) {
             $views[] = ['index' => $index, 'label' => $label, 'image' => 'images/damage-views/' . $images[$index]];
         }
      }
       return self::sheetSummary($sheet) + [
           'observations_enabled' => !empty($config->fields['enable_observations']),
           'observations'         => (string) ($sheet->fields['observations'] ?? ''),
           'checklist'            => $checklist,
           'views'                => $views,
           'markers'              => $views === [] ? [] : array_map(static fn (array $row): array => [
               'view_index'  => (int) $row['view_index'],
               'x'           => (float) $row['x_percent'],
               'y'           => (float) $row['y_percent'],
               'description' => (string) $row['description'],
               'severity'    => (int) $row['severity'],
           ], DamageMarker::getForAssetsign($sheet->getID())),
           'photos_left'          => max(0, ConditionPhoto::MAX_PER_SHEET - count(ConditionPhoto::getForAssetsign($sheet->getID()))),
           'base'                 => self::stateOf($sheet),
           'returns'              => self::returnsForDevice($sheet),
       ];
   }

    /**
     * Controle du retour d'une restitution (null sur une remise) : accessoires et materiels de la fiche.
     *
     * @return array{base: string, states: array<int, string>, items: list<array{id: int, name: string, serial: string, state: int, comment: string}>, accessories: list<array{id: int, name: string, quantity: int, returned: bool}>}|null
     */
   private static function returnsForDevice(Assetsign $sheet): ?array {
      if ((int) $sheet->fields['type'] !== Assetsign::TYPE_RETURN) {
          return null;
      }
       $items = [];
      foreach (AssetsignItem::getForAssetsign($sheet->getID()) as $row) {
          $row = Badge::maskUnlessReadable($row, (string) $row['itemtype'], (int) $row['items_id']);
          $items[] = [
              'id'      => (int) $row['id'],
              'name'    => $row['type_label'] . ' - ' . ($row['name'] ?: '#' . $row['items_id']),
              'serial'  => (string) $row['serial'],
              'state'   => (int) $row['return_state'],
              'comment' => (string) $row['return_comment'],
          ];
      }
       $accessories = [];
      foreach ($sheet->getAccessories() as $row) {
          $accessories[] = [
              'id'       => (int) $row['line_id'],
              'name'     => (string) $row['name'],
              'quantity' => (int) $row['quantity'],
              'returned' => (int) $row['is_returned'] === 1,
          ];
      }
       $state = [
           array_map(static fn (array $line): array => [$line['id'], $line['state'], $line['comment']], $items),
           array_map(static fn (array $line): array => [$line['id'], $line['returned']], $accessories),
       ];
       return [
           'base'        => hash('sha256', (string) json_encode($state)),
           'states'      => AssetsignItem::getReturnStates(),
           'items'       => $items,
           'accessories' => $accessories,
       ];
   }

    /**
     * Empreinte de ce que la saisie hors ligne remplace (observations et points de controle) : differente a
     * la synchronisation, quelqu'un a modifie la fiche entre-temps.
     */
   public static function stateOf(Assetsign $sheet): string {
       $values = $sheet->getChecklistValuesByItemId();
       ksort($values);
       return hash('sha256', (string) json_encode([(string) ($sheet->fields['observations'] ?? ''), $values]));
   }

    /** @return array<string, string> textes de la page hors ligne, gardes sur l'appareil dans la langue de la personne */
   public static function texts(): array {
       return [
           'lang'              => str_replace('_', '-', (string) ($_SESSION['glpilanguage'] ?? 'en_GB')),
           'title'             => __('AssetSign hors ligne', 'assetsign'),
           'online'            => __('Réseau disponible', 'assetsign'),
           'offline'           => __('Pas de réseau', 'assetsign'),
           'pending'           => __('Saisies à envoyer : %d', 'assetsign'),
           'send'              => __('Voir mes saisies dans GLPI', 'assetsign'),
           'send_later'        => __('Vos saisies restent sur cet appareil. Envoyez-les quand le réseau est revenu.', 'assetsign'),
           'campaigns'         => __('Inventaires emportés', 'assetsign'),
           'sheets'            => __('Fiches emportées', 'assetsign'),
           'glpi'              => __('Retour à AssetSign dans GLPI', 'assetsign'),
           'nothing'           => __('Rien n\'est prêt sur cet appareil. Avec le réseau, ouvrez Parc > AssetSign > Mobile et choisissez ce que vous emportez.', 'assetsign'),
           'back'              => __('Retour à la liste', 'assetsign'),
           'expires'           => __('Effacé de cet appareil le %s', 'assetsign'),
           'location'          => __('Lieu où vous vous trouvez', 'assetsign'),
           'camera_start'      => __('Démarrer la caméra', 'assetsign'),
           'camera_stop'       => __('Arrêter la caméra', 'assetsign'),
           'camera_ready'      => __('Visez une étiquette QR : chaque matériel reconnu s\'ajoute ci-dessous.', 'assetsign'),
           'camera_none'       => __('La caméra n\'est pas disponible dans ce navigateur (elle exige une connexion HTTPS) : utilisez la saisie manuelle.', 'assetsign'),
           'camera_denied'     => __('Accès à la caméra refusé : autorisez-le dans le navigateur, ou utilisez la saisie manuelle.', 'assetsign'),
           'code'              => __('Saisie manuelle : numéro de série, numéro d\'inventaire ou nom', 'assetsign'),
           'add'               => __('Ajouter', 'assetsign'),
           'scan_saved'        => __('« %s » : gardé sur cet appareil. GLPI le comparera au parc à l\'envoi.', 'assetsign'),
           'scan_known'        => __('« %s » : déjà scanné sur cet appareil.', 'assetsign'),
           'scans'             => __('Scans gardés sur cet appareil', 'assetsign'),
           'remove'            => __('Supprimer', 'assetsign'),
           'observations'      => __('Observations', 'assetsign'),
           'checklist'         => __('Points de contrôle', 'assetsign'),
           'already_checked'   => __('déjà coché dans GLPI', 'assetsign'),
           'damage'            => __('État des lieux visuel', 'assetsign'),
           'damage_help'       => __('Touchez l\'image à l\'endroit du défaut.', 'assetsign'),
           'damage_known'      => __('Repères carrés : déjà dans GLPI, à lire seulement. Les vôtres sont ronds.', 'assetsign'),
           'marker_known'      => __('Déjà dans GLPI, repère n° %d', 'assetsign'),
           'marker_empty'      => __('sans description', 'assetsign'),
           'returns'           => __('Contrôle du retour', 'assetsign'),
           'returns_help'      => __('Notez ce qui est rendu, manquant ou abîmé. GLPI met le matériel à jour à l\'envoi, comme depuis la fiche.', 'assetsign'),
           'accessories'       => __('Accessoires rendus', 'assetsign'),
           'return_state'      => __('État au retour', 'assetsign'),
           'comment'           => __('Commentaire', 'assetsign'),
           'create'            => __('Préparer une fiche', 'assetsign'),
           'create_detail'     => __('Remise ou restitution, avec le matériel et les personnes emportés', 'assetsign'),
           'create_item'       => __('Matériel', 'assetsign'),
           'create_type'       => __('Type de fiche', 'assetsign'),
           'handover'          => __('Remise', 'assetsign'),
           'return'            => __('Restitution', 'assetsign'),
           'create_person'     => __('Destinataire', 'assetsign'),
           'create_holder'     => __('Dans GLPI, à votre départ : attribué à %s', 'assetsign'),
           'create_no_holder'  => __('Dans GLPI, à votre départ : libre', 'assetsign'),
           'create_no_person'  => __('Aucune personne emportée à qui remettre ce matériel. Avec le réseau, ajoutez-la dans Parc > AssetSign > Mobile.', 'assetsign'),
           'create_none'       => __('Chaque matériel emporté a déjà sa fiche ci-dessous.', 'assetsign'),
           'create_keep'       => __('Garder cette fiche', 'assetsign'),
           'create_saved'      => __('Fiche gardée sur cet appareil. À l\'envoi, GLPI la crée en brouillon : rien ne part à la personne.', 'assetsign'),
           'create_list'       => __('Fiches à créer dans GLPI', 'assetsign'),
           'network_back'      => __('Le réseau est revenu. Saisies à envoyer : %d', 'assetsign'),
           'send_now'          => __('Envoyer maintenant', 'assetsign'),
           'send_auto'         => __('Vos saisies partiront toutes seules quand le réseau sera revenu.', 'assetsign'),
           'sending'           => __('Envoi en cours...', 'assetsign'),
           'sent'              => __('Saisies enregistrées dans GLPI : %d', 'assetsign'),
           'sent_left'         => __('Saisies qui attendent votre décision : %d', 'assetsign'),
           'send_session'      => __('Votre session GLPI est terminée. Vos saisies sont intactes : connectez-vous pour les envoyer.', 'assetsign'),
           'send_network'      => __('Pas de réponse de GLPI. Vos saisies sont intactes et ne seront pas enregistrées deux fois.', 'assetsign'),
           'send_account'      => __('Un autre compte GLPI est connecté : les données de cet appareil ont été effacées.', 'assetsign'),
           'send_storage'      => __('Ce navigateur refuse d\'enregistrer des données sur l\'appareil (navigation privée, ou espace insuffisant).', 'assetsign'),
           'damage_text'       => __('Description du défaut', 'assetsign'),
           'damage_major'      => __('Défaut majeur', 'assetsign'),
           'marker'            => __('Repère n° %d', 'assetsign'),
           'photos'            => __('Photos de l\'état des lieux', 'assetsign'),
           'photo_take'        => __('Prendre une photo', 'assetsign'),
           'photo_n'           => __('Photo n° %d', 'assetsign'),
           'photo_left'        => __('Photos encore possibles pour cette fiche : %d', 'assetsign'),
           'photo_bad'         => __('Cette photo ne peut pas être lue. Essayez-en une autre.', 'assetsign'),
           'autosave'          => __('Tout est gardé sur cet appareil au fur et à mesure.', 'assetsign'),
           'saved_at'          => __('Gardé sur cet appareil à %s', 'assetsign'),
           'save_failed'       => __('Enregistrement impossible sur cet appareil : espace insuffisant ou données effacées. Notez votre saisie, puis rouvrez la page.', 'assetsign'),
           'sent_unknown'      => __('Un envoi de cette saisie a été coupé. Envoyez-la de nouveau avant de la modifier : GLPI ne l\'enregistrera qu\'une fois.', 'assetsign'),
           'discard'           => __('Supprimer ma saisie', 'assetsign'),
           'discard_confirm'   => __('Supprimer cette saisie de l\'appareil ? Elle n\'a pas été envoyée à GLPI.', 'assetsign'),
           'no_signature'      => __('La signature se fait avec le réseau, pour que la personne voie le document exact qu\'elle signe.', 'assetsign'),
           'logout'            => __('Des saisies de cet appareil n\'ont pas été envoyées à GLPI. La déconnexion les efface. Se déconnecter quand même ?', 'assetsign'),
       ];
   }
}
