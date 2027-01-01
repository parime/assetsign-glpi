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
use Document_Item;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Image\SafeImage;
use Location;
use Log;
use Migration;
use Session;
use Toolbox;
use User;

/**
 * Issue #270 : plan d'un lieu (image), onglet « Plan » de la fiche Lieu. Les positions du matériel sont
 * gérées par FloorPlanAssets.
 *
 * GLPI n'a de plan que pour les salles serveurs (DCRoom::blueprint, baies seulement) : rien n'est dupliqué.
 *
 * Le plan d'un étage vaut aussi pour les lieux qu'il contient (bureaux) : leur onglet le montre tant qu'ils
 * n'ont pas le leur, avec leur contour (FloorPlanOutlines, issue #657) et, au choix de chaque plan, leur
 * dotation et leur regroupement (FloorPlanOverlay, issues #701 et #703). L'image est un Document GLPI de
 * l'entité du lieu ; la page la lit par front/floorplan.form.php, qui contrôle le droit sur le lieu.
 *
 * Droits : lecture des attributions et du lieu pour voir ; modification des attributions et du lieu pour
 * déposer, remplacer ou supprimer le plan. Fonction désactivée par défaut, réglée par entité.
 */
class FloorPlan extends CommonDBTM
{
   public const MAX_BYTES = 10 * 1024 * 1024;

   /** Au-delà, le décodage demanderait trop de mémoire. */
   public const MAX_PIXELS = 24_000_000;

   /** Plus grand côté de l'image stockée, en pixels. */
   public const MAX_SIDE = 3000;

   private const JPEG_QUALITY = 88;

   private const NATIVE_ITEMTYPES = ['Computer', 'Monitor', 'NetworkEquipment', 'Peripheral', 'Phone', 'Printer'];

   /** Écart de proportions au-delà duquel les repères ne tombent plus au bon endroit. */
   private const RATIO_TOLERANCE = 0.02;

   private const FOCUS_KEY = 'plugin_assetsign_floorplan_focus';

   public static function getTypeName($nb = 0): string {
      return __('Plan', 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-map-2';
   }

   public static function getUrl(): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/floorplan.form.php';
   }

   // --------------------------------------------------------------------------------- Réglages

   /** @return list<string> types de matériel que l'administrateur peut choisir */
   public static function availableItemtypes(): array {
      return array_values(array_unique(array_merge(self::NATIVE_ITEMTYPES, Config::getAllManageableItemtypes())));
   }

   /** @return array<string, string> */
   public static function itemtypeLabels(): array {
      $labels = [];
      foreach (self::availableItemtypes() as $itemtype) {
         $labels[$itemtype] = $itemtype::getTypeName(2);
      }

      return $labels;
   }

   /** Liste saisie dans la configuration, réduite aux types proposés. */
   public static function encodeItemtypes(mixed $input): string {
      $chosen = is_array($input) ? array_filter($input, 'is_string') : [];

      return (string) json_encode(array_values(array_intersect(self::availableItemtypes(), $chosen)));
   }

   public static function isEnabled(int $entitiesId): bool {
      return !empty(Config::getForEntity($entitiesId)->fields['enable_floor_plans']);
   }

   /** @return list<string> types affichés sur les plans de cette entité */
   public static function itemtypesFor(int $entitiesId): array {
      $chosen = json_decode((string) (Config::getForEntity($entitiesId)->fields['floor_plan_itemtypes'] ?? Config::FLOOR_PLAN_ITEMTYPES), true);

      return array_values(array_intersect(self::availableItemtypes(), is_array($chosen) ? $chosen : []));
   }

   // ----------------------------------------------------------------------------------- Droits

   public static function canView(): bool {
      return (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, READ);
   }

   public static function canCreate(): bool {
      return (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE);
   }

   public static function canUpdate(): bool {
      return self::canCreate();
   }

   public static function canDelete(): bool {
      return self::canCreate();
   }

   public static function canPurge(): bool {
      return self::canCreate();
   }

   public function canViewItem(): bool {
      return $this->canOnLocation(READ);
   }

   public function canCreateItem(): bool {
      return $this->canOnLocation(UPDATE);
   }

   public function canUpdateItem(): bool {
      return $this->canOnLocation(UPDATE);
   }

   public function canDeleteItem(): bool {
      return $this->canOnLocation(UPDATE);
   }

   public function canPurgeItem(): bool {
      return $this->canOnLocation(UPDATE);
   }

   private function canOnLocation(int $right): bool {
      $location = new Location();

      return (bool) $location->can((int) ($this->fields['locations_id'] ?? 0), $right);
   }

   /** Droit de déposer, remplacer ou supprimer le plan de ce lieu. */
   public static function canManage(Location $location): bool {
      return self::canCreate()
         && self::isEnabled((int) $location->fields['entities_id'])
         && (bool) $location->can($location->getID(), UPDATE);
   }

   // --------------------------------------------------------------------------------- Lecture

   public function getLocation(): Location {
      $location = new Location();
      $location->getFromDB((int) $this->fields['locations_id']);

      return $location;
   }

   public static function forLocation(int $locationsId): ?self {
      $plan = new self();

      return $locationsId > 0 && $plan->getFromDBByCrit(['locations_id' => $locationsId]) ? $plan : null;
   }

   /** Plan que la personne connectée peut lire, null sinon (fonction désactivée comprise). */
   public static function readable(int $id): ?self {
      $plan = new self();
      if ($id <= 0 || !$plan->can($id, READ)) {
         return null;
      }

      return self::isEnabled((int) $plan->getLocation()->fields['entities_id']) ? $plan : null;
   }

   /** @return list<int> le lieu du plan et tous ceux qu'il contient */
   public function getScope(): array {
      return array_values(array_map('intval', getSonsOf(Location::getTable(), (int) $this->fields['locations_id'])));
   }

   /**
    * Plans lisibles qui couvrent un lieu : le sien puis ceux des lieux qui le contiennent.
    *
    * @return list<self>
    */
   public static function covering(int $locationsId): array {
      global $DB;

      if ($locationsId <= 0) {
         return [];
      }
      $ids = array_map('intval', getAncestorsOf(Location::getTable(), $locationsId));
      $ids[] = $locationsId;
      $plans = [];
      foreach ($DB->request([
         'SELECT'     => [self::getTable() . '.id'],
         'FROM'       => self::getTable(),
         'INNER JOIN' => [Location::getTable() => ['ON' => [self::getTable() => 'locations_id', Location::getTable() => 'id']]],
         'WHERE'      => [self::getTable() . '.locations_id' => array_values($ids)],
         'ORDER'      => [Location::getTable() . '.level DESC'],
      ]) as $row) {
         $plan = self::readable((int) $row['id']);
         if ($plan !== null) {
            $plans[] = $plan;
         }
      }

      return $plans;
   }

   public static function tabUrl(int $locationsId): string {
      return Location::getFormURLWithID($locationsId) . '&forcetab=' . rawurlencode(self::class . '$1');
   }

   // -------------------------------------------------------------------- Dépôt et suppression

   /**
    * Dépose le plan d'un lieu ou remplace celui qui existe ; les positions sont gardées. L'appelant a
    * vérifié canManage().
    *
    * @return string message pour l'utilisateur
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function store(Location $location, string $path): string {
      try {
         $image = SafeImage::decode($path, self::MAX_BYTES, self::MAX_PIXELS, self::MAX_SIDE);
         // Un dessin au trait reste net en PNG ; une photo ou un scan resterait inutilement lourd.
         $isPng = SafeImage::mimeOf($path) === 'image/png';
         $binary = $isPng ? SafeImage::toPng($image) : SafeImage::toJpeg($image, self::JPEG_QUALITY);
         $document = SafeImage::store($binary, $isPng ? 'png' : 'jpg', [
            'name'         => sprintf(__('Plan du lieu %s', 'assetsign'), (string) $location->fields['completename']),
            'entities_id'  => (int) $location->fields['entities_id'],
            'is_recursive' => (int) $location->fields['is_recursive'],
         ]);
      } catch (\GlpiPlugin\Assetsign\Image\SafeImageException $e) {
         throw new \RuntimeException(self::refusalMessage($e), 0, $e);
      }

      $plan = self::forLocation($location->getID());
      $fields = [
         'documents_id' => $document->getID(),
         'sha256'       => hash('sha256', $binary),
         'width'        => imagesx($image),
         'height'       => imagesy($image),
         'users_id'     => (int) Session::getLoginUserID(),
      ];
      if ($plan === null) {
         $plan = new self();
         $plan->add(['locations_id' => $location->getID()] + $fields);
         $message = __('Plan enregistré. Activez « Modifier les positions », au-dessus du plan, pour y placer le matériel.', 'assetsign');
         $log = __('Plan du lieu ajouté', 'assetsign');
      } else {
         $before = $plan->fields;
         $plan->update(['id' => $plan->getID()] + $fields);
         SafeImage::deleteDocument((int) $before['documents_id']);
         $oldRatio = (int) $before['width'] / max(1, (int) $before['height']);
         $sameShape = abs($oldRatio * $fields['height'] / $fields['width'] - 1) <= self::RATIO_TOLERANCE;
         $message = $sameShape
            ? __('Plan remplacé. Les positions du matériel et les contours des lieux sont gardés : vérifiez-les sur le nouveau plan.', 'assetsign')
            : __('Plan remplacé. Ses proportions ont changé : les positions et les contours sont gardés, mais sont sans doute à refaire.', 'assetsign');
         $log = __('Plan du lieu remplacé', 'assetsign');
      }
      self::linkDocument($document->getID(), $plan->getID());
      Log::history($location->getID(), Location::class, ['0', '', $log], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);

      return $message;
   }

   private static function linkDocument(int $documentsId, int $planId): void {
      $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      (new Document_Item())->add(['documents_id' => $documentsId, 'itemtype' => self::class, 'items_id' => $planId]);
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
   }

   private static function refusalMessage(\GlpiPlugin\Assetsign\Image\SafeImageException $refusal): string {
      return match ($refusal->getCode()) {
         SafeImage::SIZE    => self::tooHeavyMessage(),
         SafeImage::TYPE    => __('Type de fichier refusé : déposez le plan au format PNG ou JPEG. Un plan SVG ou PDF doit d\'abord être exporté en PNG.', 'assetsign'),
         SafeImage::EMPTY,
         SafeImage::CONTENT => __('Ce fichier n\'est pas une image valide.', 'assetsign'),
         SafeImage::PIXELS  => sprintf(__('Le plan est trop grand : %d millions de pixels au plus. Réduisez l\'image avant de la déposer.', 'assetsign'), self::MAX_PIXELS / 1_000_000),
         SafeImage::NO_WEBP => SafeImage::noWebpMessage(),
         default                     => self::failedMessage(),
      };
   }

   private static function failedMessage(): string {
      return __('Échec de l\'envoi du plan.', 'assetsign');
   }

   private static function tooHeavyMessage(): string {
      return sprintf(__('Le plan dépasse la taille maximale (%s).', 'assetsign'), Toolbox::getSize(self::maxUploadBytes()));
   }

   /** Limite du plugin ou du serveur (upload_max_filesize), la plus basse. */
   public static function maxUploadBytes(): int {
      $server = (int) ini_parse_quantity((string) ini_get('upload_max_filesize'));

      return $server > 0 ? min(self::MAX_BYTES, $server) : self::MAX_BYTES;
   }

   /**
    * Fichier reçu par le formulaire ($_FILES), chemin temporaire de cette requête.
    *
    * @param array<string, mixed> $file
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function uploadedPath(array $file): string {
      $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
      $path = $file['tmp_name'] ?? '';

      return match (true) {
         $error === UPLOAD_ERR_NO_FILE => throw new \RuntimeException(__('Choisissez l\'image du plan.', 'assetsign')),
         $error === UPLOAD_ERR_INI_SIZE,
         $error === UPLOAD_ERR_FORM_SIZE => throw new \RuntimeException(self::tooHeavyMessage()),
         $error !== UPLOAD_ERR_OK,
         !is_string($path),
         !is_uploaded_file($path) => throw new \RuntimeException(self::failedMessage()),
         default => $path,
      };
   }

   /** Supprime le plan, son image, les positions et les contours. L'appelant a vérifié canManage(). */
   public function remove(): void {
      $locationsId = (int) $this->fields['locations_id'];
      $this->delete(['id' => $this->getID()], true);
      Log::history($locationsId, Location::class, ['0', '', __('Plan du lieu supprimé', 'assetsign')], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   public function cleanDBonPurge(): void {
      FloorPlanAssets::forgetPlan($this->getID());
      FloorPlanOutlines::forgetPlan($this->getID());
      SafeImage::deleteDocument((int) $this->fields['documents_id']);
   }

   /** Hook de suppression définitive d'un lieu : son plan et ses contours disparaissent avec lui. */
   public static function onLocationPurge(Location $location): void {
      $plan = self::forLocation($location->getID());
      $plan?->delete(['id' => $plan->getID()], true);
      FloorPlanOutlines::forgetLocation($location->getID());
   }

   // ----------------------------------------------------------------------------------- Image

   /**
    * Envoie l'image au navigateur, toujours comme une image. L'appelant a vérifié le droit de lecture.
    *
    * @throws \Glpi\Exception\Http\NotFoundHttpException
    */
   public function send(string $cacheControl = 'private, max-age=3600'): void {
      $path = SafeImage::pathOf((int) $this->fields['documents_id']);
      $mime = $path !== null ? SafeImage::mimeOf($path) : '';
      if ($path === null || !in_array($mime, SafeImage::MIME_TYPES, true)) {
         throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
      header('Content-Type: ' . $mime);
      header('X-Content-Type-Options: nosniff');
      header('Content-Disposition: inline; filename="plan-' . $this->getID() . '"');
      header('Cache-Control: ' . $cacheControl);
      header('Content-Length: ' . (string) filesize($path));
      readfile($path);
   }

   // ------------------------------------------------------------------- « Situer sur le plan »

   /**
    * Lien ajouté à la fiche d'un matériel ou d'une personne, null s'il n'y a rien à montrer.
    *
    * @return array{url: string, label: string, place: string}|null
    */
   public static function linkFor(CommonDBTM $item): ?array {
      if ($item->isNewItem() || !self::canView()) {
         return null;
      }
      $target = self::locate($item);
      if ($target === null) {
         return null;
      }
      $canPlace = self::canCreate() && !$item instanceof User && (bool) $item->can($item->getID(), UPDATE);
      if (!$target['placed'] && !$canPlace) {
         return null;
      }

      return [
         'url'   => self::getUrl() . '?' . http_build_query(['itemtype' => $item::class, 'items_id' => $item->getID()]),
         'label' => $target['placed'] ? __('Situer sur le plan', 'assetsign') : __('Placer sur le plan', 'assetsign'),
         'place' => (string) $target['plan']->getLocation()->fields['completename'],
      ];
   }

   /**
    * Plan où se trouve un matériel, ou le matériel d'une personne. Un matériel pas encore placé renvoie le
    * plan le plus proche de son lieu.
    *
    * @return array{plan: self, placed: bool}|null
    */
   public static function locate(CommonDBTM $item): ?array {
      if ($item instanceof User) {
         foreach (FloorPlanAssets::plansOfUser($item->getID()) as $planId) {
            $plan = self::readable($planId);
            if ($plan !== null && FloorPlanAssets::hasPlacedAssetOf($plan, $item->getID())) {
               return ['plan' => $plan, 'placed' => true];
            }
         }

         return null;
      }
      if (!in_array($item::class, self::availableItemtypes(), true) || !FloorPlanAssets::isInUse($item)) {
         return null;
      }
      $closest = null;
      foreach (self::covering((int) ($item->fields['locations_id'] ?? 0)) as $plan) {
         if (!in_array($item::class, self::itemtypesFor((int) $plan->getLocation()->fields['entities_id']), true)) {
            continue;
         }
         if (FloorPlanAssets::isPlaced($plan, $item)) {
            return ['plan' => $plan, 'placed' => true];
         }
         $closest ??= $plan;
      }

      return $closest !== null ? ['plan' => $closest, 'placed' => false] : null;
   }

   /** Retient ce que l'onglet « Plan » doit montrer en s'ouvrant. */
   public static function setFocus(self $plan, CommonDBTM $item): void {
      $_SESSION[self::FOCUS_KEY] = [
         'locations_id' => (int) $plan->fields['locations_id'],
         'key'          => $item instanceof User ? '' : FloorPlanAssets::key($item::class, $item->getID()),
         'search'       => $item instanceof User ? FloorPlanAssets::personName($item->getID()) : '',
      ];
   }

   /** Issue #668 : contour à mettre en évidence quand l'onglet « Plan » s'ouvre. */
   public static function setFocusOnOutline(self $plan, int $locationsId): void {
      $_SESSION[self::FOCUS_KEY] = [
         'locations_id' => (int) $plan->fields['locations_id'],
         'key'          => '',
         'search'       => '',
         'outline'      => $locationsId,
      ];
   }

   /** @return array{key: string, search: string, outline: int} */
   private static function takeFocus(int $locationsId): array {
      $focus = $_SESSION[self::FOCUS_KEY] ?? null;
      if (!is_array($focus) || $focus['locations_id'] !== $locationsId) {
         return ['key' => '', 'search' => '', 'outline' => 0];
      }
      unset($_SESSION[self::FOCUS_KEY]);

      return ['key' => $focus['key'], 'search' => $focus['search'], 'outline' => (int) ($focus['outline'] ?? 0)];
   }

   // ----------------------------------------------------------------------------------- Onglet

   public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string {
      return $item instanceof Location && !$item->isNewItem() && self::canView()
         && self::isEnabled((int) $item->fields['entities_id'])
         ? self::createTabEntry(self::getTypeName(), 0, null, self::getIcon())
         : '';
   }

   public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool {
      if (!$item instanceof Location || !self::canView() || !$item->can($item->getID(), READ)
         || !self::isEnabled((int) $item->fields['entities_id'])
      ) {
         return false;
      }
      TemplateRenderer::getInstance()->display('@assetsign/floorplan_tab.html.twig', self::tabData($item));

      return true;
   }

   /**
    * Plan du lieu ou, à défaut, celui du plus proche lieu qui le contient et que la personne peut lire
    * (issue #657). Un plan hérité ne montre que le matériel du lieu affiché : le plan complet est sur la
    * fiche du lieu à qui il appartient.
    *
    * @return array<string, mixed>
    */
   public static function tabData(Location $location): array {
      $plan = self::forLocation($location->getID());
      $focus = self::takeFocus($location->getID());
      $source = null;
      if ($plan === null) {
         $plan = self::covering($location->getID())[0] ?? null;
         $source = $plan?->getLocation();
      }
      $hasFile = $plan !== null && SafeImage::pathOf((int) $plan->fields['documents_id']) !== null;
      if ($source !== null && !$hasFile) {
         $plan = null;
      }
      $outlines = $hasFile ? FloorPlanOutlines::load($plan, $source !== null ? $location : null) : [];
      // Le lieu qui porte le plan propose aussi de dessiner ceux qu'il contient, sans ouvrir leur fiche.
      $toDraw = $hasFile && $source === null
         ? FloorPlanOutlines::toDraw($plan, $outlines)
         : ['places' => [], 'truncated' => false];
      $overlay = $hasFile
         ? FloorPlanOverlay::apply($plan, [...$outlines, ...$toDraw['places']])
         : ['outlines' => [], 'legend' => []];
      $canManage = self::canManage($location);

      return [
         'location_id'   => $location->getID(),
         'location_name' => (string) $location->fields['completename'],
         'plan'          => $plan?->fields,
         'has_file'      => $hasFile,
         'image_url'     => $plan !== null ? self::getUrl() . '?id=' . $plan->getID() . '&image=' . substr((string) $plan->fields['sha256'], 0, 12) : '',
         'form_url'      => self::getUrl(),
         'can_manage'    => $canManage,
         'accept'        => implode(',', SafeImage::readableTypes()),
         'formats'       => SafeImage::readsWebp() ? 'PNG, JPEG, WebP' : 'PNG, JPEG',
         'max_size'      => Toolbox::getSize(self::maxUploadBytes()),
         'max_pixels'    => self::MAX_PIXELS / 1_000_000,
         'source'        => $source !== null ? [
            'name' => (string) $source->fields['completename'],
            'url'  => self::tabUrl($source->getID()),
         ] : null,
         'outlines'      => $overlay['outlines'],
         'legend'        => $overlay['legend'],
         // Réglages du plan : sur la fiche du lieu qui le porte seulement.
         'plan_options'  => $hasFile && $source === null && $canManage ? FloorPlanOverlay::formOptions($plan) : [],
         'draw_limit'    => $toDraw['truncated'] ? FloorPlanOutlines::MAX_TO_DRAW : 0,
         'min_points'    => FloorPlanOutlines::MIN_POINTS,
         'max_points'    => FloorPlanOutlines::MAX_POINTS,
         'focus'         => $focus,
      ] + ($hasFile ? FloorPlanAssets::load($plan, $source !== null ? $location->getID() : 0) : ['assets' => [], 'truncated' => false]);
   }

   // ------------------------------------------------------------------------------ Installation

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `locations_id` int unsigned NOT NULL DEFAULT 0,
                `documents_id` int unsigned NOT NULL DEFAULT 0,
                `sha256` char(64) NOT NULL DEFAULT '',
                `width` int unsigned NOT NULL DEFAULT 0,
                `height` int unsigned NOT NULL DEFAULT 0,
                `show_noncompliant` tinyint NOT NULL DEFAULT 0,
                `show_without_allocation` tinyint NOT NULL DEFAULT 0,
                `show_groupings` tinyint NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `locations_id` (`locations_id`),
                KEY `documents_id` (`documents_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
      // Issues #701 et #703 : mêmes colonnes, à la même place, que dans une installation neuve.
      $after = 'height';
      foreach (FloorPlanOverlay::OPTIONS as $option) {
         if (!$DB->fieldExists($table, $option)) {
            $migration->addField($table, $option, 'tinyint NOT NULL DEFAULT 0', ['after' => $after]);
            $migration->migrationOneTable($table);
         }
         $after = $option;
      }
      FloorPlanAssets::install($migration);
      FloorPlanOutlines::install($migration);
   }
}
