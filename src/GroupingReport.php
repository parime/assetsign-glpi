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
use Glpi\Event;
use GlpiPlugin\Assetsign\Security\CsvCell;
use Session;

/**
 * Issue #673 : page Parc > AssetSign > Regroupements. Lecture seule : tableau par regroupement, détail d'un
 * regroupement par type de matériel, liste des éléments de chaque nombre, export CSV. Calcul : GroupingStats.
 *
 * Seules comptent les entités actives de la session qui ont activé l'option.
 *
 * @phpstan-import-type Cell from GroupingStats
 * @phpstan-import-type Row from GroupingStats
 */
final class GroupingReport extends CommonGLPI
{
   public const PAGE = '/plugins/assetsign/front/groupingstats.php';

   public static function getTypeName($nb = 0): string {
      return Grouping::getTypeName(2);
   }

   public static function getMenuName(): string {
      return self::getTypeName();
   }

   public static function getIcon(): string {
      return Grouping::getIcon();
   }

   /** @return array{title: string, page: string, icon: string}|false */
   public static function getMenuContent() {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) || Grouping::activeEntities() === []) {
         return false;
      }

      return ['title' => self::getMenuName(), 'page' => self::PAGE, 'icon' => self::getIcon()];
   }

   /**
    * Choix de la page, ramenés à ce que la personne peut voir.
    *
    * @param array<string, mixed> $query
    * @param list<int> $enabled entités comptées sans filtre
    * @return array{entities_id: int, itemtype: string, entities: list<int>}
    */
   public static function filters(array $query, array $enabled): array {
      $entity = is_numeric($query['entities_id'] ?? null) ? (int) $query['entities_id'] : -1;
      $entities = Deadline::entityFilter($entity);
      $itemtype = is_string($query['itemtype'] ?? null) ? $query['itemtype'] : '';

      return [
         'entities_id' => $entities === null ? -1 : $entity,
         'itemtype'    => isset((new GroupingStats($enabled))->itemtypes()[$itemtype]) ? $itemtype : '',
         'entities'    => $entities === null ? $enabled : array_values(array_intersect($entities, $enabled)),
      ];
   }

   /**
    * Lignes à afficher : montants écrits avec leur devise, nom du responsable. Avec un filtre d'entité, les
    * regroupements où rien n'est compté sont retirés.
    *
    * @param list<Row> $rows
    * @return list<array<string, mixed>>
    */
   public static function forDisplay(GroupingStats $stats, array $rows, bool $withoutEmpty): array {
      $managers = EquipmentExemption::userNames(array_filter(array_column($rows, 'manager')));
      $display = [];
      foreach ($rows as $row) {
         if ($withoutEmpty && $row['id'] > 0 && $row['total'] === GroupingStats::EMPTY_CELL) {
            continue;
         }
         $row['manager'] = $managers[$row['manager']] ?? '';
         $row['own'] = self::cell($stats, $row['own']);
         $row['total'] = self::cell($stats, $row['total']);
         $labels = $stats->itemtypes();
         $types = [];
         foreach ($row['types'] as $itemtype => $cells) {
            $types[] = [
               'itemtype' => $itemtype,
               'label'    => $labels[$itemtype] ?? $itemtype,
               'own'      => self::cell($stats, $cells['own']),
               'total'    => self::cell($stats, $cells['total']),
            ];
         }
         usort($types, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
         $row['types'] = $types;
         $display[] = $row;
      }

      return $display;
   }

   /**
    * @param Cell $cell
    * @return array<string, mixed>
    */
   public static function cell(GroupingStats $stats, array $cell): array {
      return ['amounts' => $stats->labels($cell['amounts']), 'residuals' => $stats->labels($cell['residuals'])] + $cell;
   }

   /**
    * Export (séparateur « ; », comme les exports de GLPI) : pour chaque regroupement, une ligne pour tout le
    * matériel puis une par type. Lieux et personnes sont sur la première ; les montants ont une colonne par
    * devise. Une colonne sans droit n'existe pas, un montant inconnu reste vide.
    *
    * @param list<Row> $rows
    */
   public static function toCsv(GroupingStats $stats, array $rows): string {
      $both = static fn (string $label): array => [$label, sprintf(__('%s, avec les enfants', 'assetsign'), $label)];
      $money = [];
      foreach ($stats->showsValue() ? $stats->currencies() : [] as $symbol) {
         $money[] = ['amounts', $symbol, sprintf(__('Valeur d\'achat (%s)', 'assetsign'), $symbol)];
      }
      foreach ($stats->showsResidual() ? $stats->currencies() : [] as $symbol) {
         $money[] = ['residuals', $symbol, sprintf(__('Valeur résiduelle (%s)', 'assetsign'), $symbol)];
      }
      $counts = array_filter([
         'locations' => $stats->showsLocations() ? __('Lieux', 'assetsign') : '',
         'people'    => $stats->showsPeople() ? __('Personnes', 'assetsign') : '',
         'assets'    => __('Matériels', 'assetsign'),
         'unpriced'  => $stats->showsValue() ? __('Sans prix d\'achat', 'assetsign') : '',
         'unvalued'  => $stats->showsResidual() ? __('Sans valeur résiduelle', 'assetsign') : '',
      ]);
      $header = [Grouping::getTypeName(1), __('Responsable du regroupement', 'assetsign'), __('Type de matériel', 'assetsign')];
      foreach ([...array_values($counts), ...array_column($money, 2)] as $label) {
         array_push($header, ...$both($label));
      }
      $lines = [$header];
      $managers = EquipmentExemption::userNames(array_filter(array_column($rows, 'manager')));
      $labels = $stats->itemtypes();
      foreach ($rows as $row) {
         $manager = $managers[$row['manager']] ?? '';
         $parts = ['' => ['own' => $row['own'], 'total' => $row['total']]] + $row['types'];
         foreach ($parts as $itemtype => $cells) {
            $line = [$row['path'], $manager, $itemtype === '' ? __('Tous les types', 'assetsign') : ($labels[$itemtype] ?? $itemtype)];
            foreach (array_keys($counts) as $key) {
               $isBlank = $itemtype !== '' && in_array($key, ['locations', 'people'], true);
               array_push($line, $isBlank ? '' : $cells['own'][$key], $isBlank ? '' : $cells['total'][$key]);
            }
            foreach ($money as [$key, $symbol]) {
               foreach (['own', 'total'] as $part) {
                  $amount = $cells[$part][$key][$symbol] ?? null;
                  $line[] = $amount === null ? '' : number_format($amount, 2, ',', '');
               }
            }
            $lines[] = $line;
         }
      }
      $out = fopen('php://temp', 'r+');
      foreach ($lines as $line) {
         fputcsv($out, CsvCell::neutralizeRow($line), ';', '"', '');
      }
      rewind($out);

      return "\xEF\xBB\xBF" . stream_get_contents($out);
   }

   /** Export consigné dans le journal de GLPI (Administration > Journaux). */
   public static function logExport(int $count): void {
      Event::log((int) ($_SESSION['glpiactive_entity'] ?? 0), 'entity', 4, 'setup', sprintf(
         __('AssetSign, regroupements : %1$s exporte %2$d ligne(s)', 'assetsign'),
         (string) ($_SESSION['glpiname'] ?? ''),
         $count
      ));
   }
}
