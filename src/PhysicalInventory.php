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
use GlpiPlugin\Assetsign\Security\CsvCell;
use Migration;
use Session;

/**
 * Issue #368 : campagne d'inventaire physique, salle par salle. Le technicien scanne les
 * etiquettes QR du plugin (camera du navigateur) ou saisit le numero de serie / d'inventaire ;
 * le rapport rapproche les scans du materiel GLPI du lieu : trouve, absent, a un autre
 * emplacement, en trop (code inconnu). Seules la campagne et ses scans sont ecrits, aucun ecart
 * n'est corrige automatiquement ; si l'entite l'a choisi (issue #508), la date du dernier inventaire
 * physique du materiel scanne est posee (AssetDates).
 */
class PhysicalInventory extends Compat\Base\PhysicalInventoryBase
{
   public const RIGHTNAME = Profile::RIGHT_INVENTORY;

   public const SCANS_TABLE = 'glpi_plugin_assetsign_physicalinventoryscans';

   public const STATUS_FOUND   = 'found';
   public const STATUS_MOVED   = 'moved';
   public const STATUS_MISSING = 'missing';
   public const STATUS_EXTRA   = 'extra';
    /** Issue #519 : code porte par plusieurs materiels, dont aucun n'est attendu dans le lieu. */
   public const STATUS_EXTRA_DUPLICATE = 'extra_duplicate';

    /** Issue #377 : heure de l'appareil du scan en cours d'enregistrement (saisie hors ligne), sinon null. */
   private ?string $scanDeviceDate = null;

    /** Longueur maximale d'un code scanne ou saisi (colonne `code`). */
   public const CODE_MAX_LENGTH = 255;

   public static function getTypeName($nb = 0): string {
       return _n('Inventaire physique', 'Inventaires physiques', $nb, 'assetsign');
   }

   public static function getIcon(): string {
       return 'ti ti-scan';
   }

   public static function getMenuName(): string {
       return self::getTypeName(2);
   }

    /**
     * @return array{title: string, page: string, icon: string}|false
     */
   public static function getMenuContent() {
      if (!Session::haveRight(self::RIGHTNAME, READ)) {
          return false;
      }
       return [
           'title' => self::getMenuName(),
           'page'  => '/plugins/assetsign/front/physicalinventory.php',
           'icon'  => self::getIcon(),
       ];
   }

    /** @return array<string, string> libelle de chaque resultat du rapprochement */
   public static function getStatusLabels(): array {
       return [
           self::STATUS_FOUND   => __('Trouvé', 'assetsign'),
           self::STATUS_MOVED   => __('À un autre emplacement', 'assetsign'),
           self::STATUS_MISSING => __('Absent', 'assetsign'),
           self::STATUS_EXTRA   => __('En trop', 'assetsign'),
           self::STATUS_EXTRA_DUPLICATE => __('En trop (doublon)', 'assetsign'),
       ];
   }

    /** @return array<string, string> couleur Tabler de chaque resultat */
   public static function getStatusColors(): array {
       return [
           self::STATUS_FOUND   => 'success',
           self::STATUS_MOVED   => 'warning',
           self::STATUS_MISSING => 'danger',
           self::STATUS_EXTRA   => 'secondary',
           self::STATUS_EXTRA_DUPLICATE => 'info',
       ];
   }

   public function isOpen(): bool {
       return empty($this->fields['is_closed']);
   }

    /**
     * Cree une campagne pour un lieu visible de l'utilisateur, dans l'entite active.
     *
     * @param array{name?: string, locations_id?: int, include_sublocations?: bool, comment?: string} $input
     */
   public static function launch(array $input, int $usersId): ?self {
       $name = trim((string) ($input['name'] ?? ''));
       $locationsId = (int) ($input['locations_id'] ?? 0);
      if ($name === '' || !isset(self::getVisibleLocations()[$locationsId])) {
          return null;
      }
       $campaign = new self();
       $id = $campaign->add([
           'name'                 => mb_substr($name, 0, 255),
           'entities_id'          => Session::getActiveEntity(),
           'is_recursive'         => Session::getIsActiveEntityRecursive() ? 1 : 0,
           'locations_id'         => $locationsId,
           'include_sublocations' => !empty($input['include_sublocations']) ? 1 : 0,
           'users_id'             => $usersId,
           'comment'              => (string) ($input['comment'] ?? ''),
           'is_closed'            => 0,
       ]);
       return $id ? $campaign : null;
   }

   public function prepareInputForAdd($input) {
       $input['date_creation'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
       return $input;
   }

   public function close(): bool {
       return $this->update([
           'id'          => $this->getID(),
           'is_closed'   => 1,
           'date_closed' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
       ]);
   }

    /**
     * Issue #709 : renomme la campagne, ouverte ou clôturée ; les scans et le rapport ne changent pas.
     *
     * @throws \RuntimeException nom vide ou trop long
     */
   public function rename(string $name): void {
       $name = Campaign::cleanName($name);
       $previous = (string) $this->fields['name'];
      if ($name === $previous) {
          return;
      }
      if (!$this->update(['id' => $this->getID(), 'name' => $name])) {
          throw new \RuntimeException(__('La campagne n\'a pas pu être renommée.', 'assetsign'));
      }
       $this->logAction(sprintf('renommé (ancien nom : « %s »)', $previous));
   }

   public static function canPurge(): bool {
       return (bool) Session::haveRight(self::RIGHTNAME, PURGE);
   }

   public static function canDelete(): bool {
       return self::canPurge();
   }

    /**
     * Issue #709 : ce qu'une suppression emporterait, lignes retirées du rapport comprises.
     *
     * @return array{scans: int, is_closed: bool, needs_confirmation: bool}
     */
   public function getDeletionImpact(): array {
       $scans = countElementsInTable(self::SCANS_TABLE, ['physicalinventories_id' => $this->getID()]);
       return ['scans' => $scans, 'is_closed' => !$this->isOpen(), 'needs_confirmation' => $scans > 0 || !$this->isOpen()];
   }

    /**
     * Issue #709 : une campagne clôturée ou qui contient des scans n'est supprimée qu'avec une confirmation
     * explicite (`_confirm_scans`), quel que soit le chemin (écran, API, action de masse).
     */
   public function pre_deleteItem(): bool {
      if ($this->getDeletionImpact()['needs_confirmation'] && empty($this->input['_confirm_scans'])) {
          Session::addMessageAfterRedirect(htmlescape(__('Cette campagne est clôturée ou contient des scans : cochez la case de confirmation pour la supprimer.', 'assetsign')), false, ERROR);
          return false;
      }
       return true;
   }

    /** Trace dans les journaux de GLPI : qui a renommé ou supprimé quelle campagne. */
   private function logAction(string $action): void {
       \Glpi\Event::log((int) $this->fields['entities_id'], 'entity', 4, 'inventory', sprintf(
           'AssetSign, inventaire physique n° %d « %s » %s par %s',
           $this->getID(),
           (string) $this->fields['name'],
           $action,
           (string) ($_SESSION['glpiname'] ?? '')
       ));
   }

    /** @return array<int, string> lieux des entites actives de la session (id => nom complet) */
   public static function getVisibleLocations(): array {
       global $DB;

       $locations = [];
      foreach ($DB->request([
              'FROM'  => 'glpi_locations',
              'WHERE' => getEntitiesRestrictCriteria('glpi_locations', '', '', true),
              'ORDER' => 'completename',
          ]) as $row
      ) {
          $locations[(int) $row['id']] = (string) $row['completename'];
      }
       return $locations;
   }

    /** @return list<int> lieux couverts par la campagne (le lieu, et ses sous-lieux si demande) */
   public function getLocationIds(): array {
       $id = (int) $this->fields['locations_id'];
      if (empty($this->fields['include_sublocations'])) {
          return [$id];
      }
       return array_values(array_map('intval', getSonsOf('glpi_locations', $id)));
   }

    /**
     * Issue #570 : lieux ou le technicien peut declarer se trouver, parmi ceux de la campagne et
     * ceux que la session peut voir. Le lieu de la campagne est toujours propose, en premier.
     *
     * @return array<int, string> id => nom complet
     */
   public function getScanLocations(): array {
       $campaignLocation = (int) $this->fields['locations_id'];
       $visible = array_intersect_key(self::getVisibleLocations(), array_flip($this->getLocationIds()));
       return [$campaignLocation => $visible[$campaignLocation] ?? self::locationName($campaignLocation)] + $visible;
   }

    /**
     * Lieux ou un materiel scanne depuis $scanLocation est considere a sa place : ce lieu et ses
     * sous-lieux, dans les limites de la campagne. Sans lieu precis (ou lieu sorti de la campagne
     * depuis), tous les lieux de la campagne.
     *
     * @return list<int>
     */
   private function getExpectedLocationIds(int $scanLocation): array {
       $all = $this->getLocationIds();
      if ($scanLocation <= 0 || $scanLocation === (int) $this->fields['locations_id']) {
          return $all;
      }
       $expected = array_intersect(array_map('intval', getSonsOf('glpi_locations', $scanLocation)), $all);
       return $expected === [] ? $all : array_values($expected);
   }

    /**
     * Issue #570 : dernier lieu choisi dans la campagne, garde en session pour qu'un rechargement de
     * la page ne remette pas le technicien au lieu de la campagne sans qu'il le voie.
     */
   public static function rememberScanLocation(int $campaignId, int $locationsId): void {
       $_SESSION['plugin_assetsign_scan_locations'][$campaignId] = $locationsId;
   }

   public static function getRememberedScanLocation(int $campaignId): int {
       return (int) ($_SESSION['plugin_assetsign_scan_locations'][$campaignId] ?? 0);
   }

   private static function locationName(int $id): string {
       return $id > 0 ? (string) \Dropdown::getDropdownName('glpi_locations', $id) : '';
   }

    /**
     * Entites dont le materiel est attendu : celle de la campagne (et ses sous-entites si la
     * campagne est recursive), reduites aux entites donnees (celles de la session).
     *
     * @param list<int> $activeEntities
     * @return list<int>
     */
   public function getScopeEntities(array $activeEntities): array {
       $entity = (int) $this->fields['entities_id'];
       $scope = !empty($this->fields['is_recursive']) ? array_map('intval', getSonsOf('glpi_entities', $entity)) : [$entity];
       return array_values(array_intersect($scope, array_map('intval', $activeEntities)));
   }

    /** @return list<class-string<CommonDBTM>> types de materiel geres et visibles de l'utilisateur */
   public function getItemtypes(): array {
       $itemtypes = [];
      foreach (Config::getForEntity((int) $this->fields['entities_id'])->getManagedItemtypes() as $itemtype) {
         if (is_string($itemtype) && is_a($itemtype, CommonDBTM::class, true) && (bool) $itemtype::canView()) {
             $itemtypes[] = $itemtype;
         }
      }
       return $itemtypes;
   }

    /**
     * Criteres communs de recherche du materiel : non supprime, pas un gabarit, dans les entites.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param list<int> $entities
     * @return array<mixed>
     */
   private static function itemCriteria(string $itemtype, array $entities): array {
       global $DB;

       $table = $itemtype::getTable();
       $where = ['entities_id' => $entities === [] ? [-1] : $entities];
      foreach (['is_deleted', 'is_template'] as $field) {
         if ($DB->fieldExists($table, $field)) {
             $where[$field] = 0;
         }
      }
       return $where + $itemtype::getSystemSQLCriteria();
   }

    /**
     * Retrouve le materiel designe par un code : URL d'une etiquette QR du plugin (formulaire du
     * materiel avec son id), sinon numero de serie ou d'inventaire, sinon nom exact.
     *
     * @param list<class-string<CommonDBTM>> $itemtypes
     * @param list<int> $entities
     * @return list<array{itemtype: class-string<CommonDBTM>, items_id: int}>
     */
   public static function resolveCode(string $code, array $itemtypes, array $entities): array {
       global $DB;

       $code = trim($code);
      if ($code === '') {
          return [];
      }

       $fromUrl = self::resolveUrl($code, $itemtypes);
      if ($fromUrl !== null) {
          [$itemtype, $id] = $fromUrl;
          $found = $DB->request([
              'SELECT' => ['id'],
              'FROM'   => $itemtype::getTable(),
              'WHERE'  => ['id' => $id] + self::itemCriteria($itemtype, $entities),
          ])->count() > 0;
          return $found ? [['itemtype' => $itemtype, 'items_id' => $id]] : [];
      }

      foreach ([['serial', 'otherserial'], ['name']] as $fields) {
          $matches = [];
         foreach ($itemtypes as $itemtype) {
             $table = $itemtype::getTable();
             $or = [];
            foreach ($fields as $field) {
               if ($DB->fieldExists($table, $field)) {
                   $or[] = [$field => $code];
               }
            }
            if ($or === []) {
                continue;
            }
            foreach ($DB->request([
                    'SELECT' => ['id'],
                    'FROM'   => $table,
                    'WHERE'  => [['OR' => $or]] + self::itemCriteria($itemtype, $entities),
                    'LIMIT'  => 5,
                ]) as $row
            ) {
                $matches[] = ['itemtype' => $itemtype, 'items_id' => (int) $row['id']];
            }
         }
         if ($matches !== []) {
             return $matches;
         }
      }
       return [];
   }

    /**
     * @param list<class-string<CommonDBTM>> $itemtypes
     * @return array{0: class-string<CommonDBTM>, 1: int}|null
     */
   private static function resolveUrl(string $code, array $itemtypes): ?array {
      if (!preg_match('#^https?://#i', $code)) {
          return null;
      }
       $path = (string) parse_url($code, PHP_URL_PATH);
       parse_str((string) parse_url($code, PHP_URL_QUERY), $query);
       $id = (int) ($query['id'] ?? 0);
      if ($id <= 0) {
          return null;
      }
      foreach ($itemtypes as $itemtype) {
          $form = (string) $itemtype::getFormURL(false);
          $formPath = (string) parse_url($form, PHP_URL_PATH);
          parse_str((string) parse_url($form, PHP_URL_QUERY), $formQuery);
         if ($formPath === '' || !str_ends_with($path, $formPath)) {
             continue;
         }
         foreach ($formQuery as $key => $value) {
            if (($query[$key] ?? null) !== $value) {
                continue 2;
            }
         }
          return [$itemtype, $id];
      }
       return null;
   }

    /**
     * Enregistre un scan (camera ou saisie). Rien n'est ecrit sur le materiel, hors la date du dernier
     * inventaire physique si l'entite l'a choisi (issue #508).
     *
     * @param list<int> $activeEntities
     * @param int $locationsId lieu ou se trouve le technicien (issue #570) ; 0 : celui de la campagne
     * @return array{result: string, status: string, message: string}
     *   result : recorded, duplicate, empty, closed ou location (lieu hors de la campagne)
     */
   public function recordScan(string $code, int $usersId, array $activeEntities, int $locationsId = 0): array {
       $code = mb_substr(trim($code), 0, self::CODE_MAX_LENGTH);
      if ($code === '') {
          return ['result' => 'empty', 'status' => '', 'message' => __('Saisissez ou scannez un code.', 'assetsign')];
      }
      if (!$this->isOpen()) {
          return ['result' => 'closed', 'status' => '', 'message' => __('Cette campagne est clôturée : elle ne reçoit plus de scan.', 'assetsign')];
      }

       $locationsId = $locationsId > 0 ? $locationsId : (int) $this->fields['locations_id'];
      if (!isset($this->getScanLocations()[$locationsId])) {
          return ['result' => 'location', 'status' => '', 'message' => __('Ce lieu ne fait pas partie de la campagne : choisissez-en un dans la liste.', 'assetsign')];
      }

       $matches = self::resolveCode($code, $this->getItemtypes(), $this->getScopeEntities($activeEntities));
      if (count($matches) > 1) {
          return $this->recordDuplicateCode($code, $matches, $usersId, $locationsId);
      }

       $itemtype = $matches[0]['itemtype'] ?? '';
       $itemsId = $matches[0]['items_id'] ?? 0;
       $name = $itemsId > 0 ? self::itemName($itemtype, $itemsId) : $code;
      if ($this->isAlreadyScanned($code, $itemtype, $itemsId)) {
          return ['result' => 'duplicate', 'status' => '', 'message' => sprintf(__('« %s » est déjà scanné dans cette campagne.', 'assetsign'), $name)];
      }

       $this->insertScan($code, $itemtype, $itemsId, $usersId, $locationsId);

      if ($itemsId === 0) {
          $status = self::STATUS_EXTRA;
          $message = sprintf(__('« %s » : aucun matériel GLPI ne correspond (en trop).', 'assetsign'), $code);
      } else {
          $status = in_array(self::itemLocation($itemtype, $itemsId), $this->getExpectedLocationIds($locationsId), true) ? self::STATUS_FOUND : self::STATUS_MOVED;
          $message = sprintf(
              $status === self::STATUS_FOUND ? __('« %s » : trouvé.', 'assetsign') : __('« %s » : trouvé, mais enregistré dans GLPI à un autre emplacement.', 'assetsign'),
              $name
          );
      }
       return ['result' => 'recorded', 'status' => $status, 'message' => $message];
   }

    /**
     * Issue #377 : scan fait sans reseau, recu plus tard. Memes controles que recordScan() ; la date du
     * scan reste celle du serveur a la reception, l'heure de l'appareil est gardee a part.
     *
     * @param list<int> $activeEntities
     * @return array{result: string, status: string, message: string}
     */
   public function recordOfflineScan(string $code, int $usersId, array $activeEntities, int $locationsId, ?string $deviceDate): array {
       $this->scanDeviceDate = $deviceDate;
      try {
          return $this->recordScan($code, $usersId, $activeEntities, $locationsId);
      } finally {
          $this->scanDeviceDate = null;
      }
   }

    /**
     * Issue #519 : code porte par plusieurs materiels (numero d'inventaire en doublon). Ceux qui
     * sont attendus dans le lieu de la campagne sont marques trouves ; si aucun ne l'est, le code
     * est enregistre une fois, en trop (doublon), pour apparaitre dans le rapport.
     * Issue #570 : ceux du lieu ou se trouve le technicien passent avant ceux du reste de la campagne.
     *
     * @param list<array{itemtype: class-string<CommonDBTM>, items_id: int}> $matches
     * @return array{result: string, status: string, message: string}
     */
   private function recordDuplicateCode(string $code, array $matches, int $usersId, int $locationsId): array {
       $within = static fn (array $locations): array => array_values(array_filter(
           $matches,
           static fn (array $match): bool => in_array(self::itemLocation($match['itemtype'], $match['items_id']), $locations, true)
       ));
       $expected = $within($this->getExpectedLocationIds($locationsId));
       $isHere = $expected !== [];
      if (!$isHere) {
          $expected = $within($this->getLocationIds());
      }

      if ($expected === []) {
         if ($this->isAlreadyScanned($code, '', 0)) {
             return ['result' => 'duplicate', 'status' => '', 'message' => sprintf(__('« %s » est déjà scanné dans cette campagne.', 'assetsign'), $code)];
         }
          $this->insertScan($code, '', 0, $usersId, $locationsId, true);
          return [
              'result'  => 'recorded',
              'status'  => self::STATUS_EXTRA_DUPLICATE,
              'message' => sprintf(__('« %1$s » : %2$d matériels portent ce code, aucun n\'est attendu dans ce lieu (en trop, doublon).', 'assetsign'), $code, count($matches)),
          ];
      }

       $added = 0;
      foreach ($expected as $match) {
         if (!$this->isAlreadyScanned($code, $match['itemtype'], $match['items_id'])) {
             $this->insertScan($code, $match['itemtype'], $match['items_id'], $usersId, $locationsId);
             $added++;
         }
      }
      if ($added === 0) {
          return ['result' => 'duplicate', 'status' => '', 'message' => sprintf(__('« %s » est déjà scanné dans cette campagne.', 'assetsign'), $code)];
      }
      if (!$isHere) {
          return ['result' => 'recorded', 'status' => self::STATUS_MOVED, 'message' => sprintf(__('« %s » : trouvé, mais enregistré dans GLPI à un autre emplacement.', 'assetsign'), $code)];
      }
       return [
           'result'  => 'recorded',
           'status'  => self::STATUS_FOUND,
           'message' => sprintf(
               _n('« %1$s » : %2$d matériel attendu dans ce lieu porte ce code (doublon), marqué trouvé.', '« %1$s » : %2$d matériels attendus dans ce lieu portent ce code (doublon), marqués trouvés.', $added, 'assetsign'),
               $code,
               $added
           ),
       ];
   }

   private function isAlreadyScanned(string $code, string $itemtype, int $itemsId): bool {
       global $DB;

       $where = ['physicalinventories_id' => $this->getID(), 'is_deleted' => 0]
           + ($itemsId > 0 ? ['itemtype' => $itemtype, 'items_id' => $itemsId] : ['items_id' => 0, 'code' => $code]);
       return $DB->request(['SELECT' => ['id'], 'FROM' => self::SCANS_TABLE, 'WHERE' => $where])->count() > 0;
   }

   private function insertScan(string $code, string $itemtype, int $itemsId, int $usersId, int $locationsId, bool $isDuplicate = false): void {
       global $DB;

       $DB->insert(self::SCANS_TABLE, [
           'physicalinventories_id' => $this->getID(),
           'code'                   => $code,
           'itemtype'               => $itemtype,
           'items_id'               => $itemsId,
           'is_duplicate'           => $isDuplicate ? 1 : 0,
           'locations_id'           => $locationsId,
           'users_id'               => $usersId,
           'date_scan'              => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
           'date_device'            => $this->scanDeviceDate,
       ]);
      if ($itemsId > 0) {
          AssetDates::onScan($itemtype, $itemsId);
      }
   }

    /**
     * Issue #570 : retire une ligne du rapport (erreur de saisie). Le scan n'est pas efface : il est
     * marque supprime, avec l'auteur et la date, et reste liste sous le rapport. Le code peut etre
     * scanne de nouveau. Le controle du droit de modifier la campagne revient a l'appelant.
     *
     * @param list<int> $activeEntities
     * @return string|null nom ou code de la ligne retiree ; null si la suppression est refusee
     *   (campagne cloturee, ligne d'une autre campagne, deja retiree, materiel non visible)
     */
   public function deleteScan(int $scanId, int $usersId, array $activeEntities): ?string {
       global $DB;

       $scan = $DB->request([
           'FROM'  => self::SCANS_TABLE,
           'WHERE' => ['id' => $scanId, 'physicalinventories_id' => $this->getID(), 'is_deleted' => 0],
       ])->current();
      if (!is_array($scan) || !$this->isOpen()) {
          return null;
      }
       $item = $this->getScanItem($scan, $this->getItemtypes(), $this->getScopeEntities($activeEntities));
      if ((int) $scan['items_id'] > 0 && $item === null) {
          return null;
      }
       $DB->update(self::SCANS_TABLE, [
           'is_deleted'       => 1,
           'users_id_deleted' => $usersId,
           'date_deleted'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
       ], ['id' => $scanId, 'is_deleted' => 0]);
       return $item !== null ? (string) $item->getName() : (string) $scan['code'];
   }

    /**
     * Materiel d'un scan ; null pour un code inconnu, un materiel supprime depuis ou hors des
     * entites et des droits de l'utilisateur.
     *
     * @param array<string, mixed> $scan
     * @param list<class-string<CommonDBTM>> $itemtypes
     * @param list<int> $entities
     */
   private function getScanItem(array $scan, array $itemtypes, array $entities): ?CommonDBTM {
       $itemtype = (string) $scan['itemtype'];
       $itemsId = (int) $scan['items_id'];
      if ($itemsId <= 0 || !in_array($itemtype, $itemtypes, true)) {
          return null;
      }
       $item = new $itemtype();
       return $item->getFromDBByCrit(['id' => $itemsId] + self::itemCriteria($itemtype, $entities)) ? $item : null;
   }

    /** @param class-string<CommonDBTM>|string $itemtype */
   private static function itemName(string $itemtype, int $id): string {
      if (!is_a($itemtype, CommonDBTM::class, true)) {
          return '';
      }
       $item = new $itemtype();
       return $item->getFromDB($id) ? (string) $item->getName() : '';
   }

    /** @param class-string<CommonDBTM> $itemtype */
   private static function itemLocation(string $itemtype, int $id): int {
       $item = new $itemtype();
       return $item->getFromDB($id) ? (int) ($item->fields['locations_id'] ?? 0) : 0;
   }

    /** @return int nombre de scans de la campagne */
   public function countScans(): int {
       global $DB;

       return $DB->request(['SELECT' => ['id'], 'FROM' => self::SCANS_TABLE, 'WHERE' => ['physicalinventories_id' => $this->getID(), 'is_deleted' => 0]])->count();
   }

    /**
     * Rapprochement des scans avec le materiel GLPI des entites donnees.
     *
     * @param list<int> $activeEntities
     * @return array{counts: array<string, int>, rows: list<array<string, mixed>>, deleted: list<array<string, mixed>>}
     *   deleted : lignes retirees du rapport, avec leur auteur (issue #570)
     */
   public function getReport(array $activeEntities): array {
       global $DB;

       $entities = $this->getScopeEntities($activeEntities);
       $locations = $this->getLocationIds();
       $itemtypes = $this->getItemtypes();
       $labels = self::getStatusLabels();
       $colors = self::getStatusColors();
       $rows = [];
       $deleted = [];
       $scanned = [];

      foreach ($DB->request(['FROM' => self::SCANS_TABLE, 'WHERE' => ['physicalinventories_id' => $this->getID()], 'ORDER' => 'id']) as $scan) {
          $item = $this->getScanItem($scan, $itemtypes, $entities);
         if ((int) $scan['items_id'] > 0 && $item === null) {
             // Materiel supprime depuis, ou hors des entites de l'utilisateur : rien n'en est montre.
             continue;
         }
          $scanLocation = (int) $scan['locations_id'];
          $scanData = [
              'code'          => (string) $scan['code'],
              'date_scan'     => (string) $scan['date_scan'],
              'date_device'   => (string) ($scan['date_device'] ?? ''),
              'scanned_by'    => (int) $scan['users_id'] > 0 ? getUserName((int) $scan['users_id']) : '',
              'scan_location' => self::locationName($scanLocation),
          ];
          if (!empty($scan['is_deleted'])) {
             $deleted[] = $scanData + [
                 'name'         => $item !== null ? (string) $item->getName() : '',
                 'date_deleted' => (string) $scan['date_deleted'],
                 'deleted_by'   => (int) $scan['users_id_deleted'] > 0 ? getUserName((int) $scan['users_id_deleted']) : '',
             ];
             continue;
          }
          $status = !empty($scan['is_duplicate']) ? self::STATUS_EXTRA_DUPLICATE : self::STATUS_EXTRA;
          if ($item !== null) {
             $scanned[$scan['itemtype'] . ':' . $scan['items_id']] = true;
             $status = in_array((int) ($item->fields['locations_id'] ?? 0), $this->getExpectedLocationIds($scanLocation), true) ? self::STATUS_FOUND : self::STATUS_MOVED;
          }
          $rows[] = self::row($status, $item, $labels, $colors) + $scanData + ['scan_id' => (int) $scan['id']];
      }

      foreach ($itemtypes as $itemtype) {
         if (!$DB->fieldExists($itemtype::getTable(), 'locations_id')) {
             continue;
         }
         foreach ($DB->request([
                 'FROM'  => $itemtype::getTable(),
                 'WHERE' => ['locations_id' => $locations] + self::itemCriteria($itemtype, $entities),
                 'ORDER' => 'name',
             ]) as $data
         ) {
            if (isset($scanned[$itemtype . ':' . $data['id']])) {
                continue;
            }
             $item = new $itemtype();
             $item->fields = $data;
             $rows[] = self::row(self::STATUS_MISSING, $item, $labels, $colors) + ['code' => '', 'date_scan' => '', 'date_device' => '', 'scanned_by' => '', 'scan_location' => '', 'scan_id' => 0];
         }
      }

       $counts = array_fill_keys(array_keys($labels), 0);
      foreach ($rows as $row) {
          $counts[$row['status']]++;
      }
       $order = array_flip([self::STATUS_MISSING, self::STATUS_MOVED, self::STATUS_EXTRA_DUPLICATE, self::STATUS_EXTRA, self::STATUS_FOUND]);
       usort($rows, static fn (array $a, array $b): int => $order[$a['status']] <=> $order[$b['status']]);

       return ['counts' => $counts, 'rows' => $rows, 'deleted' => $deleted];
   }

    /**
     * @param array<string, string> $labels
     * @param array<string, string> $colors
     * @return array<string, mixed>
     */
   private static function row(string $status, ?CommonDBTM $item, array $labels, array $colors): array {
       $locationsId = $item !== null ? (int) ($item->fields['locations_id'] ?? 0) : 0;
       $numbers = $item === null ? ['serial' => '', 'otherserial' => ''] : Badge::maskUnlessReadable([
           'serial'      => (string) ($item->fields['serial'] ?? ''),
           'otherserial' => (string) ($item->fields['otherserial'] ?? ''),
       ], $item::class, $item->getID());
       return [
           'status'      => $status,
           'label'       => $labels[$status],
           'color'       => $colors[$status],
           'type'        => $item !== null ? $item::getTypeName(1) : '',
           'name'        => $item !== null ? (string) $item->getName() : '',
           'url'         => $item !== null ? (string) $item::getFormURLWithID($item->getID()) : '',
           'serial'      => $numbers['serial'],
           'otherserial' => $numbers['otherserial'],
           'location'    => self::locationName($locationsId),
       ];
   }

    /** @param list<array<string, mixed>> $rows lignes de getReport() */
   public static function toCsv(array $rows): string {
       $out = fopen('php://temp', 'r+');
       fwrite($out, "\xEF\xBB\xBF");
       fputcsv($out, CsvCell::neutralizeRow([
           __('Résultat', 'assetsign'), __('Type', 'assetsign'), __('Matériel', 'assetsign'), __('Numéro de série', 'assetsign'),
           __('Numéro d\'inventaire', 'assetsign'), __('Emplacement dans GLPI', 'assetsign'), __('Code scanné', 'assetsign'),
           __('Date du scan', 'assetsign'), __('Scanné par', 'assetsign'), __('Lieu du scan', 'assetsign'),
           __('Heure de l\'appareil (hors ligne, non certifiée)', 'assetsign'),
       ]), ';', '"', '\\');
      foreach ($rows as $row) {
          fputcsv($out, CsvCell::neutralizeRow([$row['label'], $row['type'], $row['name'], $row['serial'], $row['otherserial'], $row['location'], $row['code'], $row['date_scan'], $row['scanned_by'], $row['scan_location'], $row['date_device']]), ';', '"', '\\');
      }
       rewind($out);
       $csv = (string) stream_get_contents($out);
       fclose($out);
       return $csv;
   }

   public function cleanDBonPurge() {
       global $DB;

       $impact = $this->getDeletionImpact();
       $DB->delete(self::SCANS_TABLE, ['physicalinventories_id' => $this->getID()]);
       $this->logAction(sprintf('supprimé (%d scan(s), %s)', $impact['scans'], $impact['is_closed'] ? 'clôturé' : 'ouvert'));
   }

   public static function install(Migration $migration): void {
       global $DB;

       $table = self::getTable();
      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery('CREATE TABLE `' . $table . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL DEFAULT \'\',
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 0,
                `locations_id` int unsigned NOT NULL DEFAULT 0,
                `include_sublocations` tinyint NOT NULL DEFAULT 1,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `comment` text,
                `is_closed` tinyint NOT NULL DEFAULT 0,
                `date_closed` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `locations_id` (`locations_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
      if (!$DB->tableExists(self::SCANS_TABLE)) {
          $migration->displayMessage('Création de la table ' . self::SCANS_TABLE);
          $DB->doQuery('CREATE TABLE `' . self::SCANS_TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `physicalinventories_id` int unsigned NOT NULL DEFAULT 0,
                `code` varchar(255) NOT NULL DEFAULT \'\',
                `itemtype` varchar(255) NOT NULL DEFAULT \'\',
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `is_duplicate` tinyint NOT NULL DEFAULT 0,
                `locations_id` int unsigned NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_scan` timestamp NULL DEFAULT NULL,
                `date_device` timestamp NULL DEFAULT NULL,
                `is_deleted` tinyint NOT NULL DEFAULT 0,
                `users_id_deleted` int unsigned NOT NULL DEFAULT 0,
                `date_deleted` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `physicalinventories_id` (`physicalinventories_id`),
                KEY `item` (`itemtype`, `items_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
      if (!$DB->fieldExists(self::SCANS_TABLE, 'is_duplicate')) {
          // Issue #519 : code porte par plusieurs materiels dont aucun n'est attendu (en trop, doublon).
          $migration->addField(self::SCANS_TABLE, 'is_duplicate', 'bool', ['value' => 0, 'after' => 'items_id']);
          $migration->migrationOneTable(self::SCANS_TABLE);
      }
      if (!$DB->fieldExists(self::SCANS_TABLE, 'is_deleted')) {
          // Issue #570 : lieu ou se trouvait le technicien ; ligne retiree du rapport (auteur et date gardes).
          $migration->addField(self::SCANS_TABLE, 'locations_id', 'fkey', ['after' => 'is_duplicate']);
          $migration->addField(self::SCANS_TABLE, 'is_deleted', 'bool', ['value' => 0, 'after' => 'date_scan']);
          $migration->addField(self::SCANS_TABLE, 'users_id_deleted', 'fkey', ['after' => 'is_deleted']);
          $migration->addField(self::SCANS_TABLE, 'date_deleted', 'timestamp', ['after' => 'users_id_deleted']);
          $migration->migrationOneTable(self::SCANS_TABLE);
      }
      if (!$DB->fieldExists(self::SCANS_TABLE, 'date_device')) {
          // Issue #377 : heure de l'appareil d'un scan fait sans reseau (date_scan : heure du serveur).
          $migration->addField(self::SCANS_TABLE, 'date_device', 'timestamp', ['after' => 'date_scan']);
          $migration->migrationOneTable(self::SCANS_TABLE);
      }
   }
}
