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

/**
 * Issue #514 : refacturation (Parc > AssetSign > Attributions > Refacturation) : jours d'usage du
 * materiel par service sur une periode, a l'ecran et en CSV. Lecture seule.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Deadline;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\UsageReport;
use GlpiPlugin\Assetsign\UsageReportLogic;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$today = date('Y-m-d');
$text = static fn (string $key): string => isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : '';
$period = UsageReportLogic::period($text('from'), $text('to'), $today);
$withPerson = $text('with_person') === '1';

$entityId = is_numeric($text('entities_id')) ? (int) $text('entities_id') : -1;
$entities = $entityId < 0 ? array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [])) : Deadline::entityFilter($entityId);
if ($entities === null) {
   // Entite hors de la session : refusee, plutot qu'un rapport d'un autre perimetre que celui demande.
   throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$rows = UsageReport::collect($period['from'], $period['to'], $entities, $today);
$totals = UsageReportLogic::totals($rows);

$export = $text('export');
if ($period['valid'] && in_array($export, ['detail', 'totals'], true)) {
   $withPerson = $withPerson && $export === 'detail';
   UsageReport::logExport($period['from'], $period['to'], count($export === 'detail' ? $rows : $totals), $withPerson);
   header('Content-Type: text/csv; charset=UTF-8');
   header(sprintf('Content-Disposition: attachment; filename="refacturation-%s-%s-%s.csv"', $export, $period['from'], $period['to']));
   echo $export === 'detail' ? UsageReport::toCsv($rows, $withPerson) : UsageReport::totalsToCsv($totals);
   return;
}

$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/usagereport.php';
$filters = ['entities_id' => $entityId] + ($withPerson ? ['with_person' => 1] : []);
$presets = [];
foreach ([
   [__('Mois précédent', 'assetsign'), UsageReportLogic::defaultPeriod($today)],
   [__('Trimestre précédent', 'assetsign'), UsageReportLogic::previousQuarter($today)],
   [__('Mois en cours', 'assetsign'), ['from' => substr($today, 0, 7) . '-01', 'to' => date('Y-m-t')]],
] as [$label, $range]) {
   $presets[] = [
      'label'  => $label,
      'url'    => $selfUrl . '?' . http_build_query($range + $filters),
      'active' => $range['from'] === $period['from'] && $range['to'] === $period['to'],
   ];
}
$entityChoices = Deadline::entityChoices();

Html::header(UsageReport::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, UsageReport::class);
MenuSection::show(UsageReport::class);

TemplateRenderer::getInstance()->display('@assetsign/usage_report.html.twig', [
   'self_url'       => $selfUrl,
   'period'         => $period,
   'open_period'    => $period['to'] >= $today,
   'today'          => $today,
   'max_years'      => UsageReportLogic::MAX_YEARS,
   'presets'        => $presets,
   'entity_choices' => count($entityChoices) > 1 ? $entityChoices : [],
   'entities_id'    => $entityId,
   'with_person'    => $withPerson,
   'totals'         => $totals,
   'total_days'     => array_sum(array_column($totals, 'days')),
   'rows'           => array_slice($rows, 0, UsageReport::MAX_DISPLAYED),
   'row_count'      => count($rows),
   'check_count'    => count(array_filter(array_column($rows, 'check'))),
   'check_label'    => UsageReport::checkLabel(),
   'export_query'   => http_build_query(['from' => $period['from'], 'to' => $period['to']] + $filters),
]);

Html::footer();
