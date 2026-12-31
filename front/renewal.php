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
 * Issue #222 : renouvellement du parc : materiels en fin d'amortissement dans l'horizon choisi,
 * budget par annee, export CSV et ticket de changement groupe (creation uniquement).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Renewal;
use GlpiPlugin\Assetsign\RenewalLogic;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$horizon = RenewalLogic::normalizeHorizon((int) ($_REQUEST['horizon'] ?? 12));
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/renewal.php';
$entitiesId = (int) Session::getActiveEntity();
$filters = RenewalLogic::normalizeFilters($_REQUEST);
$query = array_filter(['free' => $filters['free'] ? '1' : ''] + $filters);

if (isset($_POST['create_change'])) {
   Session::checkRight(Change::$rightname, CREATE);
   // Issue #615 : seulement les matériels cochés, contrôlés par le serveur.
   $keys = is_array($_POST['items'] ?? null) ? $_POST['items'] : [];
   $changeId = 0;
   try {
      $changeId = Renewal::createFromSelection($keys, $horizon, $entitiesId);
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      $_SESSION[Renewal::SESSION_SELECTION] = array_slice(array_values(array_filter($keys, 'is_string')), 0, Renewal::CHANGE_MAX_LIMIT);
   }
   if ($changeId > 0) {
      Session::addMessageAfterRedirect(htmlescape(sprintf(__('Ticket de changement n°%d créé.', 'assetsign'), $changeId)));
      Html::redirect(Change::getFormURLWithID($changeId));
   }
   Html::redirect($selfUrl . '?' . http_build_query(['horizon' => $horizon] + $query));
}

$rows = Renewal::collect($horizon);

if (($_GET['export'] ?? '') === 'csv') {
   header('Content-Type: text/csv; charset=UTF-8');
   header('Content-Disposition: attachment; filename="renouvellement-parc.csv"');
   echo Renewal::toCsv($rows);
   return;
}

Html::header(Renewal::getTypeName(), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Renewal::class);
\GlpiPlugin\Assetsign\MenuSection::show(\GlpiPlugin\Assetsign\Renewal::class);

// Issue #615 : une page à la fois, pour rester rapide avec des milliers de matériels.
$openChanges = Renewal::openChanges();
$filtered = RenewalLogic::filter($rows, $filters, $openChanges);
$perPage = max(10, min(200, (int) ($_SESSION['glpilist_limit'] ?? 50)));
$paging = RenewalLogic::paginate(count($filtered), $perPage, (int) ($_GET['page'] ?? 1));
$itemtypes = array_column($rows, 'type', 'itemtype');
asort($itemtypes);
$budget = RenewalLogic::budgetByYear($rows);
// Choix d'une création refusée, avec le nom de chaque matériel encore dans la liste.
$refused = $_SESSION[Renewal::SESSION_SELECTION] ?? [];
$restored = array_filter(
   array_column(array_map(static fn (array $row): array => [RenewalLogic::key($row), $row['name']], $rows), 1, 0),
   static fn (string $key): bool => in_array($key, $refused, true),
   ARRAY_FILTER_USE_KEY
);
unset($_SESSION[Renewal::SESSION_SELECTION]);

TemplateRenderer::getInstance()->display('@assetsign/renewal.html.twig', [
   // Issue #498 : montants avec la devise de l'entité active.
   'rows'          => Renewal::pageRows(array_slice($filtered, $paging['offset'], $perPage), $openChanges, $entitiesId),
   'total'         => count($rows),
   'filtered'      => count($filtered),
   'paging'        => $paging,
   'per_page'      => $perPage,
   'filters'       => $filters,
   'query'         => $query,
   'itemtypes'     => $itemtypes,
   'change_max'    => Renewal::changeMax($entitiesId),
   'storage_key'   => sprintf('assetsign-renewal-%d-%d-%d', (int) Session::getLoginUserID(), $entitiesId, $horizon),
   'restored'      => $restored,
   'budget'        => Renewal::budgetWithLabels($budget, $entitiesId, 0),
   'retired_count' => count(\GlpiPlugin\Assetsign\Config::getForEntity($entitiesId)->getRetiredStates()),
   'horizon'       => $horizon,
   'horizons'      => RenewalLogic::HORIZONS,
   'self_url'      => $selfUrl,
   'today'         => date('Y-m-d'),
   'can_change'    => Session::haveRight(Change::$rightname, CREATE),
   // Issue #538 : remplacement d'un materiel depuis sa ligne.
   'can_replace'   => (bool) Session::haveRight(\GlpiPlugin\Assetsign\Assetsign::$rightname, UPDATE),
   'config_url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php',
]);

Html::footer();
