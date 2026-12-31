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
use GlpiPlugin\Assetsign\Compat\ReAuthentication;
use GlpiPlugin\Assetsign\Image\SafeImage;
use Location;
use User;

/**
 * Issue #668 : boutons « Localiser », du matériel ou du bureau d'une personne vers le contour de ce lieu
 * (FloorPlanOutlines) sur le plan le plus proche qui le montre.
 *
 * Deux publics, deux règles :
 * - technicien (outlined()) : il lit le lieu et le plan dans GLPI ; le lien ouvre l'onglet « Plan » habituel ;
 * - responsable en libre-service (offices()) : il n'a aucun droit sur les lieux. TeamSpace a déjà vérifié
 *   que la personne est de son équipe ; il ne reçoit que l'image, le contour et le nom de ce bureau, si le
 *   bureau et le lieu du plan sont dans les entités de sa session.
 */
final class FloorPlanLocator
{
   // -------------------------------------------------------------------------------- Technicien

   /** Plan où la personne connectée peut voir le contour de ce lieu, null sinon. */
   public static function outlined(int $locationsId): ?FloorPlan {
      $location = new Location();
      if ($locationsId <= 0 || !FloorPlan::canView() || !$location->can($locationsId, READ)) {
         return null;
      }
      $plans = FloorPlan::covering($locationsId);
      $places = array_map(static fn (FloorPlan $plan): int => (int) $plan->fields['locations_id'], $plans);
      $drawings = $places === [] ? [] : (self::drawings([$locationsId], $places)[$locationsId] ?? []);
      foreach ($plans as $plan) {
         if (isset($drawings[(int) $plan->fields['locations_id']]) && self::hasImage($plan)) {
            return $plan;
         }
      }

      return null;
   }

   /**
    * Boutons de l'onglet d'un matériel.
    *
    * @return list<array{url: string, label: string, place: string}>
    */
   public static function linksForAsset(CommonDBTM $item): array {
      return array_values(array_filter([
         self::link((int) ($item->fields['locations_id'] ?? 0), __('Localiser le matériel', 'assetsign')),
         self::linkForPerson((int) ($item->fields['users_id'] ?? 0)),
      ]));
   }

   /**
    * Bureau d'une personne : le lieu de sa fiche, si la personne connectée a le droit de lire cette fiche.
    *
    * @return array{url: string, label: string, place: string}|null
    */
   public static function linkForPerson(int $usersId): ?array {
      $user = new User();

      return FloorPlan::canView() && ReAuthentication::canReadUser($user, $usersId)
         ? self::link((int) $user->fields['locations_id'], __('Localiser le bureau de la personne', 'assetsign'))
         : null;
   }

   /** @return array{url: string, label: string, place: string}|null */
   private static function link(int $locationsId, string $label): ?array {
      $location = new Location();
      if (self::outlined($locationsId) === null || !$location->getFromDB($locationsId)) {
         return null;
      }

      return [
         'url'   => FloorPlan::getUrl() . '?locate=' . $locationsId,
         'label' => $label,
         'place' => (string) $location->fields['name'],
      ];
   }

   // ------------------------------------------------------------------------------- Responsable

   /**
    * Bureaux à montrer au responsable des personnes qui y travaillent. L'appelant a vérifié que ces
    * personnes sont de son équipe (TeamSpace) ; aucun droit GLPI n'est demandé ici. Le nombre de requêtes
    * ne dépend pas du nombre de lieux.
    *
    * @param list<int> $locationIds
    * @return array<int, array{plan: FloorPlan, name: string, plan_name: string, points: string, label: array{float, float}}>
    *         par lieu ; un lieu sans contour visible est absent
    */
   public static function offices(array $locationIds): array {
      $locationIds = array_values(array_unique(array_filter($locationIds, static fn (int $id): bool => $id > 0)));
      if ($locationIds === []) {
         return [];
      }
      $places = self::places([...$locationIds, ...array_map('intval', getAncestorsOf(Location::getTable(), $locationIds))]);
      $drawings = self::drawings($locationIds, array_keys($places));
      $usable = [];
      $offices = [];
      foreach ($drawings as $id => $plans) {
         if (!isset($places[$id]) || !$places[$id]->canViewItem()) {
            continue;
         }
         $seen = [];
         $parent = (int) $places[$id]->fields['locations_id'];
         while (isset($places[$parent]) && !isset($seen[$parent])) {
            $seen[$parent] = true;
            $drawing = $plans[$parent] ?? null;
            if ($drawing !== null && ($usable[$parent] ??= self::isUsable($drawing['plan'], $places[$parent]))) {
               $offices[$id] = [
                  'plan'      => $drawing['plan'],
                  'name'      => (string) $places[$id]->fields['name'],
                  'plan_name' => (string) $places[$parent]->fields['name'],
               ] + FloorPlanOutlines::shape($drawing['points']);
               break;
            }
            $parent = (int) $places[$parent]->fields['locations_id'];
         }
      }

      return $offices;
   }

   /** Fonction active, lieu du plan dans les entités de la session et image présente. */
   private static function isUsable(FloorPlan $plan, Location $place): bool {
      return FloorPlan::isEnabled((int) $place->fields['entities_id']) && $place->canViewItem() && self::hasImage($plan);
   }

   // ----------------------------------------------------------------------------------- Lecture

   private static function hasImage(FloorPlan $plan): bool {
      return SafeImage::pathOf((int) $plan->fields['documents_id']) !== null;
   }

   /**
    * @param list<int> $ids
    * @return array<int, Location>
    */
   private static function places(array $ids): array {
      global $DB;

      $places = [];
      foreach ($DB->request(['FROM' => Location::getTable(), 'WHERE' => ['id' => array_values(array_unique($ids))]]) as $row) {
         $place = new Location();
         $place->getFromResultSet($row);
         $places[$place->getID()] = $place;
      }

      return $places;
   }

   /**
    * Contours de ces lieux sur les plans de ces autres lieux, sans contrôle de droit.
    *
    * @param list<int> $locationIds
    * @param list<int> $planPlaces lieux à qui appartiennent les plans
    * @return array<int, array<int, array{plan: FloorPlan, points: list<array{float, float}>}>> par lieu, puis par lieu du plan
    */
   private static function drawings(array $locationIds, array $planPlaces): array {
      global $DB;

      $plans = FloorPlan::getTable();
      $drawings = [];
      foreach ($DB->request([
         'SELECT'     => ["$plans.*", FloorPlanOutlines::TABLE . '.locations_id AS outlined_id', FloorPlanOutlines::TABLE . '.points'],
         'FROM'       => FloorPlanOutlines::TABLE,
         'INNER JOIN' => [$plans => ['ON' => [FloorPlanOutlines::TABLE => FloorPlanOutlines::PLAN_FIELD, $plans => 'id']]],
         'WHERE'      => [
            FloorPlanOutlines::TABLE . '.locations_id' => $locationIds,
            "$plans.locations_id"                      => $planPlaces,
         ],
      ]) as $row) {
         $points = FloorPlanOutlines::points($row['points']);
         $outlinedId = (int) $row['outlined_id'];
         unset($row['points'], $row['outlined_id']);
         // Le contour d'un lieu sur son propre plan n'est jamais affiché (FloorPlanOutlines::load()).
         if ($points !== null && $outlinedId !== (int) $row['locations_id']) {
            $plan = new FloorPlan();
            $plan->getFromResultSet($row);
            $drawings[$outlinedId][(int) $row['locations_id']] = ['plan' => $plan, 'points' => $points];
         }
      }

      return $drawings;
   }
}
