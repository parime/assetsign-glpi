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
 * Issue #554 : quantités du parc par type de matériel et par lieu ou entité, liste des matériels
 * de chaque nombre, stock bas, accessoires non rendus, exports CSV. Lecture seule, limitée aux
 * entités actives et au droit de lecture de chaque type de matériel (StockOverview).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\StockOverview;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$filters = StockOverview::filters($_GET);
$export = $_GET['export'] ?? '';

if ($export === 'csv' || $export === 'accessories') {
   header('Content-Type: text/csv; charset=UTF-8');
   header('Content-Disposition: attachment; filename="' . ($export === 'csv' ? 'quantites-parc.csv' : 'accessoires-non-rendus.csv') . '"');
   echo $export === 'csv'
      ? StockOverview::toCsv(StockOverview::rows($filters), $filters)
      : StockOverview::accessoriesToCsv(StockOverview::accessories());
   return;
}

$selfUrl = $CFG_GLPI['root_doc'] . StockOverview::PAGE;
$limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
$start = max(0, (int) ($_GET['start'] ?? 0));

$items = isset($_GET['list']) ? StockOverview::items($_GET, $start, $limit) : null;
if (isset($_GET['list']) && $items === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}

Html::header(StockOverview::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, StockOverview::class);
MenuSection::show(StockOverview::class);

if ($items !== null) {
   TemplateRenderer::getInstance()->display('@assetsign/stock_items.html.twig', [
      'items'    => $items,
      'start'    => $start,
      'limit'    => $limit,
      'self_url' => $selfUrl,
      'back_url' => $selfUrl . '?' . http_build_query(['by' => $filters['by'], 'models' => (int) $filters['models']]),
   ]);
} else {
   $rows = StockOverview::rows($filters);
   if ($start >= count($rows)) {
      $start = 0;
   }
   $itemtypes = [];
   foreach (StockOverview::counter()->getItemtypes() as $itemtype) {
      $itemtypes[$itemtype] = $itemtype::getTypeName(2);
   }
   TemplateRenderer::getInstance()->display('@assetsign/stock_overview.html.twig', [
      'rows'          => array_slice($rows, $start, $limit),
      'count'         => count($rows),
      'totals'        => StockOverview::totals($rows),
      'start'         => $start,
      'limit'         => $limit,
      'filters'       => $filters,
      'filter_query'  => http_build_query(['by' => $filters['by'], 'models' => (int) $filters['models'], 'itemtype' => $filters['itemtype']]),
      'itemtypes'     => $itemtypes,
      'categories'    => StockOverview::getCategoryLabels(),
      'low_stock'     => StockOverview::lowStock(),
      'accessories'   => StockOverview::accessories(),
      'can_ticket'    => (bool) Session::haveRight(Ticket::$rightname, CREATE),
      'config_url'    => (bool) Session::haveRight(Config::$rightname, READ)
         ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php#tab-complements'
         : null,
      'self_url'      => $selfUrl,
      'restock_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/stockrestock.form.php',
   ]);
}

Html::footer();
