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

use GlpiPlugin\Assetsign\Image\SafeImage;
use Location;

/**
 * Issue #670 : où se trouve un bureau sur les plans des locaux, indépendamment des droits de la personne
 * connectée. Réservé à OfficeConfirmation, qui décide qui peut voir quoi : une personne qui confirme son
 * bureau n'a aucun droit sur AssetSign ni sur les lieux.
 */
final class OfficePlan
{
   /** Aucun lieu à situer. */
   public const NONE       = 'none';
   public const NO_PLAN    = 'no_plan';
   /** Un lieu qui le contient a un plan, mais le bureau n'y est pas dessiné. */
   public const NO_OUTLINE = 'no_outline';
   public const OUTLINED   = 'outlined';
   /** Le plan est celui du lieu lui-même : rien à entourer. */
   public const OWN        = 'own';

   /** @var array<int, bool> image présente et option active, par plan */
   private array $usable = [];

   /** @return array<string, string> */
   public static function labels(): array {
      return [
         self::NONE       => __('Aucun lieu dans la fiche', 'assetsign'),
         self::NO_PLAN    => __('Aucun plan', 'assetsign'),
         self::NO_OUTLINE => __('Sans contour sur le plan', 'assetsign'),
         self::OUTLINED   => __('Dessiné sur le plan', 'assetsign'),
         self::OWN        => __('Plan propre au lieu', 'assetsign'),
      ];
   }

   public static function isLocated(string $state): bool {
      return in_array($state, [self::OUTLINED, self::OWN], true);
   }

   /**
    * Le plus proche plan où le lieu est dessiné ; à défaut, son propre plan. Tout est lu en une fois.
    *
    * @param list<int> $locationIds
    * @return array<int, array{state: string, plan: FloorPlan|null, points: list<array{float, float}>}> par lieu
    */
   public function resolve(array $locationIds): array {
      $ids = array_values(array_unique(array_filter($locationIds, static fn (int $id): bool => $id > 0)));
      if ($ids === []) {
         return [];
      }
      $all = array_values(array_unique([...array_map('intval', getAncestorsOf(Location::getTable(), $ids)), ...$ids]));
      $parentOf = self::parents($all);
      $plans = self::plans($all);
      $outlines = $plans === [] ? [] : self::outlines($ids);
      $found = [];
      foreach ($ids as $id) {
         $found[$id] = $this->locate($id, $parentOf, $plans, $outlines[$id] ?? []);
      }

      return $found;
   }

   /**
    * @param array<int, int> $parentOf
    * @param array<int, FloorPlan> $plans par lieu
    * @param array<int, list<array{float, float}>> $outlines contours de ce lieu, par plan
    * @return array{state: string, plan: FloorPlan|null, points: list<array{float, float}>}
    */
   private function locate(int $id, array $parentOf, array $plans, array $outlines): array {
      $result = ['state' => self::NO_PLAN, 'plan' => null, 'points' => []];
      $seen = [];
      for ($place = $id; isset($parentOf[$place]) && !isset($seen[$place]); $place = $parentOf[$place]) {
         $seen[$place] = true;
         $plan = $plans[$place] ?? null;
         if ($plan === null || !$this->isUsable($plan)) {
            continue;
         }
         if ($place === $id) {
            $result = ['state' => self::OWN, 'plan' => $plan, 'points' => []];
         } else if (isset($outlines[$plan->getID()])) {
            return ['state' => self::OUTLINED, 'plan' => $plan, 'points' => $outlines[$plan->getID()]];
         } else if ($result['state'] === self::NO_PLAN) {
            $result['state'] = self::NO_OUTLINE;
         }
      }

      return $result;
   }

   private function isUsable(FloorPlan $plan): bool {
      return $this->usable[$plan->getID()] ??= FloorPlan::isEnabled((int) $plan->getLocation()->fields['entities_id'])
         && SafeImage::pathOf((int) $plan->fields['documents_id']) !== null;
   }

   /**
    * @param list<int> $ids
    * @return array<int, int> lieu parent de chaque lieu existant
    */
   private static function parents(array $ids): array {
      global $DB;

      $parents = [];
      foreach ($DB->request(['SELECT' => ['id', 'locations_id'], 'FROM' => Location::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
         $parents[(int) $row['id']] = (int) $row['locations_id'];
      }

      return $parents;
   }

   /**
    * @param list<int> $locationIds
    * @return array<int, FloorPlan> par lieu
    */
   private static function plans(array $locationIds): array {
      global $DB;

      $plans = [];
      foreach ($DB->request(['FROM' => FloorPlan::getTable(), 'WHERE' => ['locations_id' => $locationIds]]) as $row) {
         $plan = new FloorPlan();
         $plan->getFromResultSet($row);
         $plans[(int) $row['locations_id']] = $plan;
      }

      return $plans;
   }

   /**
    * @param list<int> $locationIds
    * @return array<int, array<int, list<array{float, float}>>> contours valides, par lieu puis par plan
    */
   private static function outlines(array $locationIds): array {
      global $DB;

      $outlines = [];
      foreach ($DB->request(['FROM' => FloorPlanOutlines::TABLE, 'WHERE' => ['locations_id' => $locationIds]]) as $row) {
         $points = FloorPlanOutlines::points($row['points']);
         if ($points !== null) {
            $outlines[(int) $row['locations_id']][(int) $row[FloorPlanOutlines::PLAN_FIELD]] = $points;
         }
      }

      return $outlines;
   }
}
