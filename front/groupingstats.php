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
 * Issue #673 : Parc > AssetSign > Regroupements : lieux, personnes, matériel et valeur de chaque
 * regroupement, détail par type, liste des éléments de chaque nombre, export CSV. Lecture seule.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Grouping;
use GlpiPlugin\Assetsign\GroupingReport;
use GlpiPlugin\Assetsign\GroupingStats;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$enabled = Grouping::activeEntities();
$filters = GroupingReport::filters($_GET, $enabled);
$stats = new GroupingStats($filters['entities'], $filters['itemtype']);
$grouping = is_numeric($_GET['grouping'] ?? null) ? (int) $_GET['grouping'] : null;
if ($grouping !== null && $stats->label($grouping) === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$selfUrl = $CFG_GLPI['root_doc'] . GroupingReport::PAGE;
$query = ['entities_id' => $filters['entities_id'], 'itemtype' => $filters['itemtype']];

if (($_GET['export'] ?? '') === 'csv') {
   $rows = $stats->rows();
   GroupingReport::logExport(count($rows));
   header('Content-Type: text/csv; charset=UTF-8');
   header('Content-Disposition: attachment; filename="regroupements-' . date('Y-m-d') . '.csv"');
   echo GroupingReport::toCsv($stats, $rows);
   return;
}

$list = null;
$start = max(0, (int) ($_GET['start'] ?? 0));
$limit = max(1, min(500, (int) ($_SESSION['glpilist_limit'] ?? 15)));
if (isset($_GET['list'])) {
   $children = !empty($_GET['children']);
   $list = $stats->items(is_string($_GET['list']) ? $_GET['list'] : '', $grouping ?? GroupingStats::ALL, $children, $start, $limit);
   if ($list === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
}

Html::header(GroupingReport::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, GroupingReport::class);
MenuSection::show(GroupingReport::class);

$shared = [
   'self_url'       => $selfUrl,
   'query'          => $query,
   'shows'          => [
      'locations' => $stats->showsLocations(),
      'people'    => $stats->showsPeople(),
      'value'     => $stats->showsValue(),
      'residual'  => $stats->showsResidual(),
   ],
];
if ($list !== null) {
   TemplateRenderer::getInstance()->display('@assetsign/grouping_items.html.twig', $shared + [
      'items'    => $list,
      'kind'     => $_GET['list'],
      'params'   => $query + ['list' => $_GET['list'], 'grouping' => $grouping ?? GroupingStats::ALL, 'children' => (int) $children],
      'children' => $children,
      'start'    => $start,
      'limit'    => $limit,
   ]);
} else {
   $rows = $stats->rows();
   $total = GroupingReport::cell($stats, GroupingStats::grandTotal($rows));
   if ($grouping !== null) {
      $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['id'] === $grouping));
      if ($rows === []) {
         throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
   }
   $rows = GroupingReport::forDisplay($stats, $rows, $grouping === null && $filters['entities_id'] >= 0);
   $isRealGrouping = $grouping !== null && $grouping > 0;
   TemplateRenderer::getInstance()->display($grouping === null ? '@assetsign/grouping_stats.html.twig' : '@assetsign/grouping_detail.html.twig', $shared + [
      'rows'            => $rows,
      'total'           => $total,
      'all'             => GroupingStats::ALL,
      'enabled'         => $enabled !== [],
      'has_groupings'   => Grouping::choices() !== [],
      'ignored'         => count((array) ($_SESSION['glpiactiveentities'] ?? [])) - count($enabled),
      'entity_choices'  => GroupingStats::names(Entity::getTable(), $enabled),
      'itemtypes'       => (new GroupingStats($enabled))->itemtypes(),
      'can_open_form'   => $isRealGrouping && (new Grouping())->can($grouping, READ),
      'form_url'        => $isRealGrouping ? Grouping::getFormURLWithID($grouping) : '',
      'groupings_url'   => Grouping::canView() ? Grouping::getSearchURL() : '',
      'add_url'         => Grouping::canCreate() ? Grouping::getFormURL() : '',
   ]);
}

Html::footer();
