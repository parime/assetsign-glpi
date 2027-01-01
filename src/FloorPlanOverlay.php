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

/**
 * Issues #701 et #703 : ce qu'un plan peut montrer sur les lieux qu'il contient, en plus de leur contour :
 * dotation non conforme, aucune dotation définie, couleur du regroupement. Trois options par plan, désactivées
 * par défaut, choisies par qui peut déposer ce plan et visibles de tous ceux qui peuvent le lire.
 *
 * Aucun calcul ici : la conformité vient d'EquipmentCompliance, le regroupement (hérité du lieu parent compris)
 * de GroupingAllocation, chacun pour tous les lieux à la fois. Seuls les lieux déjà lisibles arrivent jusqu'ici ;
 * un profil ou un regroupement que la personne ne voit pas n'est jamais nommé.
 *
 * Chaque information est aussi écrite dans la liste des lieux et dans le nom accessible du contour : ni la
 * couleur ni l'icône ne sont seules à la porter.
 */
final class FloorPlanOverlay
{
   public const GAPS = 'show_noncompliant';
   public const WITHOUT = 'show_without_allocation';
   public const GROUPINGS = 'show_groupings';

   public const OPTIONS = [self::GAPS, self::WITHOUT, self::GROUPINGS];

   private const HIDDEN_GROUPING = 'g-hidden';

   // --------------------------------------------------------------------------------- Réglages

   /** La personne connectée lit les lieux, et un profil de dotation de lieu existe. */
   private static function hasAllocations(): bool {
      return in_array(Location::class, EquipmentAllocation::availableTargets(), true);
   }

   private static function isAvailable(string $option): bool {
      return $option === self::GROUPINGS ? Grouping::activeEntities() !== [] : self::hasAllocations();
   }

   /**
    * Cases du bloc « Affichage de ce plan ». Une option qui n'aurait aucun effet reste visible, avec ce qu'il
    * faut faire avant de s'en servir.
    *
    * @return list<array{name: string, label: string, checked: bool, available: bool, help: string}>
    */
   public static function formOptions(FloorPlan $plan): array {
      $allocations = __('Créez d\'abord un profil de dotation qui décrit un lieu : Configuration > Intitulés > AssetSign.', 'assetsign');
      $texts = [
         self::GAPS      => [__('Signaler les lieux dont la dotation n\'est pas conforme', 'assetsign'), $allocations],
         self::WITHOUT   => [__('Mettre en évidence les lieux sans dotation définie', 'assetsign'), $allocations],
         self::GROUPINGS => [
            __('Colorer les lieux selon leur regroupement', 'assetsign'),
            __('Activez d\'abord les regroupements dans la configuration d\'AssetSign.', 'assetsign'),
         ],
      ];
      $options = [];
      foreach ($texts as $name => [$label, $help]) {
         $available = self::isAvailable($name);
         $options[] = [
            'name'      => $name,
            'label'     => $label,
            'checked'   => !empty($plan->fields[$name]),
            'available' => $available,
            'help'      => $available ? '' : $help,
         ];
      }

      return $options;
   }

   /**
    * Enregistre les cases reçues. L'appelant a vérifié FloorPlan::canManage(). Une option grisée n'est pas
    * envoyée par le navigateur : elle garde sa valeur.
    *
    * @param array<string, mixed> $input
    */
   public static function save(FloorPlan $plan, array $input): void {
      $changed = [];
      foreach (self::OPTIONS as $option) {
         $value = (int) !empty($input[$option]);
         if ($value !== (int) $plan->fields[$option] && self::isAvailable($option)) {
            $changed[$option] = $value;
         }
      }
      if ($changed === []) {
         return;
      }
      $plan->update(['id' => $plan->getID()] + $changed);
      Log::history(
         (int) $plan->fields['locations_id'],
         Location::class,
         ['0', '', __('Affichage du plan du lieu modifié', 'assetsign')],
         '',
         Log::HISTORY_LOG_SIMPLE_MESSAGE
      );
   }

   // --------------------------------------------------------------------------------- Lecture

   /**
    * Complète les lieux du plan, dessinés ou à dessiner, et donne la légende de ce qui est activé. Le nombre
    * de requêtes ne dépend pas du nombre de lieux.
    *
    * @param list<array<string, mixed>> $outlines résultat de FloorPlanOutlines : lieux lisibles seulement
    * @return array{outlines: list<array<string, mixed>>, legend: list<array<string, mixed>>}
    */
   public static function apply(FloorPlan $plan, array $outlines): array {
      foreach ($outlines as $index => $outline) {
         $outlines[$index] = $outline + [
            'compliance' => '', 'compliance_text' => '', 'allocation_url' => '', 'grouping' => null,
            'is_container' => false, 'details' => [], 'legend_keys' => [],
         ];
      }
      if ($outlines === []) {
         return ['outlines' => [], 'legend' => []];
      }
      $legend = [];
      $gaps = !empty($plan->fields[self::GAPS]);
      $without = !empty($plan->fields[self::WITHOUT]);
      if (($gaps || $without) && self::hasAllocations()) {
         $outlines = self::withCompliance($outlines, $gaps, $without);
         $legend = [
            ...($gaps ? [['key' => EquipmentCompliance::NOT_OK, 'label' => self::gapLabel()]] : []),
            ...($without ? [['key' => EquipmentCompliance::NONE, 'label' => self::withoutLabel()]] : []),
         ];
      }
      if (!empty($plan->fields[self::GROUPINGS]) && self::isAvailable(self::GROUPINGS)) {
         [$outlines, $groupings] = self::withGroupings($outlines);
         $legend = [...$legend, ...$groupings];
      }

      return ['outlines' => $outlines, 'legend' => self::counted($legend, $outlines)];
   }

   private static function gapLabel(): string {
      return __('Dotation non conforme', 'assetsign');
   }

   private static function withoutLabel(): string {
      return __('Sans dotation définie', 'assetsign');
   }

   private static function detail(string $label, string $value): string {
      return sprintf(__('%1$s : %2$s', 'assetsign'), $label, $value);
   }

   /**
    * @param non-empty-list<array<string, mixed>> $outlines
    * @return list<array<string, mixed>>
    */
   private static function withCompliance(array $outlines, bool $gaps, bool $without): array {
      $rows = (new EquipmentCompliance(Location::class, array_column($outlines, 'id')))->rows();
      $labels = EquipmentCompliance::statusLabels();
      foreach ($outlines as $index => $outline) {
         $row = $rows[$outline['id']];
         if ($gaps && in_array($row['status'], EquipmentCompliance::GAPS, true)) {
            $outline['compliance'] = EquipmentCompliance::NOT_OK;
            $outline['compliance_text'] = $labels[$row['status']];
            $outline['details'][] = self::detail(self::gapLabel(), $outline['compliance_text']);
         } else if ($without && $row['status'] === EquipmentCompliance::NONE) {
            $outline['compliance'] = EquipmentCompliance::NONE;
            // Profil désactivé, ou d'une entité que la personne ne voit pas.
            $outline['compliance_text'] = $row['note'];
            $outline['details'][] = $row['note'] === '' ? self::withoutLabel() : self::detail(self::withoutLabel(), $row['note']);
         } else {
            continue;
         }
         $outline['legend_keys'][] = $outline['compliance'];
         $outline['allocation_url'] = Location::getFormURLWithID($outline['id'])
            . '&forcetab=' . rawurlencode(EquipmentAllocation::class . '$1');
         $outlines[$index] = $outline;
      }

      return $outlines;
   }

   /**
    * @param non-empty-list<array<string, mixed>> $outlines
    * @return array{list<array<string, mixed>>, list<array<string, mixed>>} lieux complétés, légende
    */
   private static function withGroupings(array $outlines): array {
      $enabled = Grouping::enabledEntities(array_values(array_unique(array_column($outlines, 'entity'))));
      $of = GroupingAllocation::groupingsOf(Location::class);
      $ids = array_intersect_key($of, array_flip(array_column($outlines, 'id')));
      $groupings = Grouping::described(array_values(array_unique($ids)));
      // Un secteur qui contient des bureaux dessinés reste pâle : deux couleurs superposées en feraient une troisième.
      $drawn = array_filter($outlines, static fn (array $outline): bool => $outline['points'] !== '');
      $containers = array_flip(array_merge(...array_column($drawn, 'inside')));
      $keys = [];
      foreach ($outlines as $index => $outline) {
         $id = in_array($outline['entity'], $enabled, true) ? ($ids[$outline['id']] ?? 0) : 0;
         $grouping = $groupings[$id] ?? null;
         $key = $grouping !== null || $id === 0 ? 'g' . $id : self::HIDDEN_GROUPING;
         $keys[$key] = true;
         $outlines[$index]['grouping'] = $grouping;
         $outlines[$index]['is_container'] = isset($containers[$outline['id']]);
         $outlines[$index]['legend_keys'][] = $key;
         if ($grouping !== null) {
            $outlines[$index]['details'][] = self::detail(Grouping::getTypeName(1), $grouping['name']);
         }
      }
      $legend = [];
      $canOpen = (bool) Grouping::canView();
      foreach ($groupings as $grouping) {
         $legend[] = [
            'key'   => 'g' . $grouping['id'],
            'label' => $grouping['name'],
            'color' => $grouping['color'],
            // Sans couleur, le lieu garde celle des autres contours : la fiche permet d'en choisir une.
            'url'   => $grouping['color'] === '' && $canOpen ? Grouping::getFormURLWithID($grouping['id']) : '',
         ];
      }
      if (isset($keys['g0'])) {
         $legend[] = ['key' => 'g0', 'label' => __('Sans regroupement', 'assetsign')];
      }
      if (isset($keys[self::HIDDEN_GROUPING])) {
         $legend[] = ['key' => self::HIDDEN_GROUPING, 'label' => __('Regroupement que vous ne voyez pas', 'assetsign')];
      }

      return [$outlines, $legend];
   }

   /**
    * Nombre de lieux dessinés de chaque ligne de la légende.
    *
    * @param list<array<string, mixed>> $legend
    * @param list<array<string, mixed>> $outlines
    * @return list<array<string, mixed>>
    */
   private static function counted(array $legend, array $outlines): array {
      $keys = [];
      foreach ($outlines as $outline) {
         if ($outline['points'] !== '') {
            array_push($keys, ...$outline['legend_keys']);
         }
      }
      $counts = array_count_values($keys);

      return array_map(static fn (array $line): array => $line + ['color' => '', 'url' => '', 'count' => $counts[$line['key']] ?? 0], $legend);
   }
}
