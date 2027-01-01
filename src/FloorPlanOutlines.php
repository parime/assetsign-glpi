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

use Location;
use Log;
use Migration;
use Session;

/**
 * Issue #657 : contour d'un lieu sur le plan d'un lieu qui le contient, en pourcentage de l'image.
 *
 * Un contour par lieu et par plan. Comme pour le matériel (FloorPlanAssets), l'affichage relit
 * l'arborescence à chaque fois : le contour d'un lieu déplacé ailleurs disparaît du plan sans tâche de
 * nettoyage, et revient avec lui. Chaque lieu affiché passe par can(READ).
 *
 * Dessiner, modifier ou effacer : les droits qui permettent de déposer un plan sur ce lieu
 * (FloorPlan::canManage), et un plan que la personne peut lire.
 */
final class FloorPlanOutlines
{
   public const TABLE = 'glpi_plugin_assetsign_floorplanoutlines';
   public const PLAN_FIELD = FloorPlanAssets::PLAN_FIELD;

   public const MIN_POINTS = 3;
   public const MAX_POINTS = 60;

   /** Au-delà, la page serait trop lente et le plan illisible. */
   public const MAX_OUTLINES = 500;

   /** Lieux sans contour proposés depuis la fiche du lieu qui porte le plan. */
   public const MAX_TO_DRAW = 300;

   /** Surface minimale, en pourcentage au carré : en dessous, le contour ne se verrait pas. */
   private const MIN_AREA = 0.05;

   // ----------------------------------------------------------------------------------- Lecture

   /**
    * Contours que la personne connectée peut voir, les plus grands d'abord : un bureau reste cliquable
    * par-dessus le secteur qui le contient. Le lieu affiché est toujours dans la liste, dessiné ou non.
    *
    * @param Location|null $current lieu contenu dont la fiche est ouverte
    * @return list<array<string, mixed>>
    */
   public static function load(FloorPlan $plan, ?Location $current = null): array {
      global $DB;

      $places = Location::getTable();
      $inside = self::placesInside($plan);
      if ($inside === []) {
         return [];
      }
      $outlines = [];
      $enabled = [];
      foreach ($DB->request([
         'SELECT'     => ["$places.*", self::TABLE . '.points'],
         'FROM'       => self::TABLE,
         'INNER JOIN' => [$places => ['ON' => [self::TABLE => 'locations_id', $places => 'id']]],
         'WHERE'      => [
            self::TABLE . '.' . self::PLAN_FIELD   => $plan->getID(),
            self::TABLE . '.locations_id'          => $inside,
         ],
         'ORDER'      => [self::TABLE . '.id'],
         'LIMIT'      => self::MAX_OUTLINES,
      ]) as $row) {
         $points = self::points($row['points']);
         unset($row['points']);
         $location = new Location();
         $location->getFromResultSet($row);
         // Les champs sont déjà chargés : can() ne relit pas la base.
         if ($points !== null && $location->can($location->getID(), READ)) {
            // Réglage lu une fois par entité, pas une fois par lieu.
            $entity = (int) $location->fields['entities_id'];
            $enabled[$entity] ??= FloorPlan::isEnabled($entity);
            $outlines[$location->getID()] = self::describe($location, $points, $current, $enabled[$entity]);
         }
      }
      if ($current !== null && !isset($outlines[$current->getID()])) {
         $outlines[$current->getID()] = self::describe($current, [], $current, FloorPlan::isEnabled((int) $current->fields['entities_id']));
      }
      usort($outlines, static fn (array $a, array $b): int => $b['area'] <=> $a['area'] ?: $a['id'] <=> $b['id']);

      return self::withParents($outlines, $inside);
   }

   /**
    * Lieux contenus, sans contour, que la personne connectée peut dessiner depuis la fiche du lieu du plan.
    *
    * @param list<array<string, mixed>> $drawn résultat de load()
    * @return array{places: list<array<string, mixed>>, truncated: bool}
    */
   public static function toDraw(FloorPlan $plan, array $drawn): array {
      global $DB;

      $places = Location::getTable();
      $inside = self::placesInside($plan);
      // Vide aussi quand tous les lieux ont leur contour : GLPI refuse une liste IN vide.
      $missing = array_values(array_diff($inside, array_column($drawn, 'id')));
      if ($missing === [] || !FloorPlan::canCreate()) {
         return ['places' => [], 'truncated' => false];
      }
      $rows = iterator_to_array($DB->request([
         'SELECT'    => ["$places.*"],
         'FROM'      => $places,
         'LEFT JOIN' => [self::TABLE => ['ON' => [
            self::TABLE => 'locations_id',
            $places     => 'id',
            ['AND' => [self::TABLE . '.' . self::PLAN_FIELD => $plan->getID()]],
         ]]],
         'WHERE'     => [
            ["$places.id" => $missing],
            [self::TABLE . '.id' => null],
            getEntitiesRestrictCriteria($places, '', '', true),
         ],
         'ORDER'     => ["$places.completename", "$places.id"],
         'LIMIT'     => self::MAX_TO_DRAW + 1,
      ]), false);
      $found = [];
      $enabled = [];
      foreach (array_slice($rows, 0, self::MAX_TO_DRAW) as $row) {
         $location = new Location();
         $location->getFromResultSet($row);
         $entity = (int) $location->fields['entities_id'];
         $enabled[$entity] ??= FloorPlan::isEnabled($entity);
         $place = $location->can($location->getID(), READ) ? self::describe($location, [], null, $enabled[$entity]) : null;
         if ($place !== null && $place['can_edit']) {
            $found[] = $place;
         }
      }

      return ['places' => self::withParents($found, $inside), 'truncated' => count($rows) > self::MAX_TO_DRAW];
   }

   /** @return list<int> lieux contenus dans celui du plan */
   private static function placesInside(FloorPlan $plan): array {
      return array_values(array_diff($plan->getScope(), [(int) $plan->fields['locations_id']]));
   }

   /**
    * @param list<array{float, float}> $points
    * @return array<string, mixed>
    */
   private static function describe(Location $location, array $points, ?Location $current, bool $enabled): array {
      return [
         'id'       => $location->getID(),
         'name'     => (string) $location->fields['name'],
         'url'      => $location->getLinkURL(),
         'current'  => $current !== null && $current->getID() === $location->getID(),
         // Mêmes conditions que FloorPlan::canManage(), que drawable() contrôle à l'enregistrement.
         'can_edit' => $enabled && FloorPlan::canCreate() && (bool) $location->can($location->getID(), UPDATE),
         'area'     => self::area($points),
         'entity'   => (int) $location->fields['entities_id'],
         'parents'  => '',
         'inside'   => [],
      ] + self::shape($points);
   }

   /**
    * Ce que la page dessine : les sommets, au format de l'attribut SVG « points », et la place du nom.
    *
    * @param list<array{float, float}> $points
    * @return array{points: string, label: array{float, float}}
    */
   public static function shape(array $points): array {
      return [
         'points' => implode(' ', array_map(static fn (array $point): string => $point[0] . ',' . $point[1], $points)),
         'label'  => self::labelPosition($points),
      ];
   }

   /**
    * Secteurs entre le lieu du plan et chaque lieu dessiné, pour distinguer deux bureaux du même nom.
    * Tous les parents sont lus en une fois ; ceux que la personne ne peut pas voir sont omis.
    *
    * @param list<array<string, mixed>> $outlines
    * @param list<int> $inside
    * @return list<array<string, mixed>>
    */
   private static function withParents(array $outlines, array $inside): array {
      global $DB;

      $ids = array_column($outlines, 'id');
      $ancestors = $ids === [] ? [] : array_intersect(array_map('intval', getAncestorsOf(Location::getTable(), $ids)), $inside);
      if ($ancestors === []) {
         return $outlines;
      }
      $names = [];
      $parentOf = [];
      foreach ($DB->request([
         'FROM'  => Location::getTable(),
         'WHERE' => ['id' => array_values(array_unique([...$ancestors, ...$ids]))],
      ]) as $row) {
         $location = new Location();
         $location->getFromResultSet($row);
         $parentOf[$location->getID()] = (int) $row['locations_id'];
         $names[$location->getID()] = $location->can($location->getID(), READ) ? (string) $row['name'] : '';
      }
      foreach ($outlines as $index => $outline) {
         $parents = [];
         $seen = [];
         $id = $parentOf[$outline['id']] ?? 0;
         while (isset($parentOf[$id]) && !isset($seen[$id])) {
            $seen[$id] = true;
            array_unshift($parents, $names[$id]);
            $id = $parentOf[$id];
         }
         $outlines[$index]['inside'] = array_keys($seen);
         $outlines[$index]['parents'] = implode(' > ', array_filter($parents, static fn (string $name): bool => $name !== ''));
      }

      return $outlines;
   }

   // --------------------------------------------------------------------------------- Géométrie

   /**
    * Contour reçu du navigateur ou lu en base : liste JSON de couples [gauche, haut]. Chaque valeur est
    * ramenée dans l'image ; null si ce n'est pas un contour.
    *
    * @return list<array{float, float}>|null
    */
   public static function points(mixed $json): ?array {
      $decoded = is_string($json) && strlen($json) <= self::MAX_POINTS * 60 ? json_decode($json, true, 4) : null;
      if (!is_array($decoded) || !array_is_list($decoded) || count($decoded) > self::MAX_POINTS) {
         return null;
      }
      $points = [];
      foreach ($decoded as $point) {
         $x = is_array($point) && count($point) === 2 ? FloorPlanAssets::position($point[0] ?? null) : null;
         $y = $x !== null ? FloorPlanAssets::position($point[1] ?? null) : null;
         if ($x === null || $y === null) {
            return null;
         }
         if ($points === [] || $points[array_key_last($points)] !== [$x, $y]) {
            $points[] = [$x, $y];
         }
      }

      return count($points) >= self::MIN_POINTS && self::area($points) >= self::MIN_AREA ? $points : null;
   }

   /** @param list<array{float, float}> $points */
   private static function area(array $points): float {
      $sum = 0.0;
      $previous = $points === [] ? [0.0, 0.0] : $points[array_key_last($points)];
      foreach ($points as $point) {
         $sum += $previous[0] * $point[1] - $point[0] * $previous[1];
         $previous = $point;
      }

      return abs($sum) / 2;
   }

   /**
    * Place du nom, toujours dans le contour, même en L : à mi-hauteur, au milieu de la plus large partie.
    *
    * @param list<array{float, float}> $points
    * @return array{float, float}
    */
   private static function labelPosition(array $points): array {
      if ($points === []) {
         return [50.0, 50.0];
      }
      $rows = array_column($points, 1);
      $y = (min($rows) + max($rows)) / 2;
      $crossings = [];
      $previous = $points[array_key_last($points)];
      foreach ($points as $point) {
         if (($previous[1] > $y) !== ($point[1] > $y)) {
            $crossings[] = $previous[0] + ($y - $previous[1]) * ($point[0] - $previous[0]) / ($point[1] - $previous[1]);
         }
         $previous = $point;
      }
      sort($crossings);
      $best = [$points[0][0], 0.0];
      foreach (array_chunk($crossings, 2) as $pair) {
         $width = ($pair[1] ?? $pair[0]) - $pair[0];
         if ($width > $best[1]) {
            $best = [$pair[0] + $width / 2, $width];
         }
      }

      return [round($best[0], 2), round($y, 2)];
   }

   // ------------------------------------------------------------------------------ Modification

   /**
    * Lieu dont la personne connectée peut dessiner le contour sur ce plan.
    *
    * @throws \Glpi\Exception\Http\NotFoundHttpException      lieu illisible, ou hors du lieu du plan
    * @throws \Glpi\Exception\Http\AccessDeniedHttpException  lieu lisible mais pas modifiable
    */
   public static function drawable(FloorPlan $plan, int $locationsId): Location {
      $location = new Location();
      if ($locationsId <= 0 || !$location->can($locationsId, READ) || !in_array($locationsId, self::placesInside($plan), true)) {
         throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
      if (!FloorPlan::canManage($location)) {
         throw new \Glpi\Exception\Http\AccessDeniedHttpException();
      }

      return $location;
   }

   /**
    * L'appelant a obtenu le lieu par drawable() et le contour par points().
    *
    * @param list<array{float, float}> $points
    */
   public static function save(FloorPlan $plan, Location $location, array $points): void {
      global $DB;

      $key = [self::PLAN_FIELD => $plan->getID(), 'locations_id' => $location->getID()];
      $isNew = countElementsInTable(self::TABLE, $key) === 0;
      $DB->updateOrInsert(self::TABLE, $key + [
         'points'   => (string) json_encode($points),
         'users_id' => (int) Session::getLoginUserID(),
         'date_mod' => date('Y-m-d H:i:s'),
      ], $key);
      self::log($location, $isNew ? __('Contour du lieu dessiné sur le plan', 'assetsign') : __('Contour du lieu modifié sur le plan', 'assetsign'));
   }

   /** L'appelant a obtenu le lieu par drawable(). */
   public static function erase(FloorPlan $plan, Location $location): void {
      global $DB;

      $DB->delete(self::TABLE, [self::PLAN_FIELD => $plan->getID(), 'locations_id' => $location->getID()]);
      if ($DB->affectedRows() > 0) {
         self::log($location, __('Contour du lieu effacé du plan', 'assetsign'));
      }
   }

   private static function log(Location $location, string $message): void {
      Log::history($location->getID(), Location::class, ['0', '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   public static function forgetPlan(int $planId): void {
      global $DB;

      $DB->delete(self::TABLE, [self::PLAN_FIELD => $planId]);
   }

   /** Suppression définitive d'un lieu : ses contours disparaissent de tous les plans. */
   public static function forgetLocation(int $locationsId): void {
      global $DB;

      $DB->delete(self::TABLE, ['locations_id' => $locationsId]);
   }

   // ------------------------------------------------------------------------------ Installation

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `' . self::PLAN_FIELD . '` int unsigned NOT NULL DEFAULT 0,
                `locations_id` int unsigned NOT NULL DEFAULT 0,
                `points` text NOT NULL,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `plan_location` (`' . self::PLAN_FIELD . '`, `locations_id`),
                KEY `locations_id` (`locations_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
