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
 * Issue #157 : tableau de suivi des départs : dossiers en cours (par défaut) ou tous, avec
 * l'avancement des signatures et les relances.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Badge;
use GlpiPlugin\Assetsign\BadgeWatch;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Recovery;

global $CFG_GLPI, $DB;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.php';
$limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
// Issue #268 : seconde vue, quand une entité suit ses badges d'accès.
$badges = Badge::isUsedAnywhere() ? BadgeWatch::collect() : null;

if (($_GET['view'] ?? '') === 'badges') {
   if ($badges === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   if (($_GET['export'] ?? '') === 'csv') {
      header('Content-Type: text/csv; charset=utf-8');
      header('Content-Disposition: attachment; filename="badges-' . date('Y-m-d') . '.csv"');
      echo BadgeWatch::toCsv($badges);
      return;
   }
   $start = is_numeric($_GET['start'] ?? null) ? max(0, (int) $_GET['start']) : 0;
   if ($start >= count($badges)) {
      $start = 0;
   }
   Html::header(Departure::getMenuName(), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Departure::class);
   \GlpiPlugin\Assetsign\MenuSection::show(Departure::class);
   TemplateRenderer::getInstance()->display('@assetsign/badge_list.html.twig', [
      'badges'   => array_slice($badges, $start, $limit),
      'count'    => count($badges),
      'start'    => $start,
      'limit'    => $limit,
      'self_url' => $selfUrl,
      'action'   => Badge::getUrl(),
   ]);
   Html::footer();
   return;
}

Html::header(Departure::getMenuName(), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Departure::class);
\GlpiPlugin\Assetsign\MenuSection::show(\GlpiPlugin\Assetsign\Departure::class);

$showAll = !empty($_GET['all']);
// Pas de colonne is_recursive sur glpi_plugin_assetsign_departures : avec true, la liste
// plantait (erreur SQL) pour tout profil qui n'est pas a la racine des entites.
$where = getEntitiesRestrictCriteria(Departure::getTable(), '', '', false);
if (!$showAll) {
   $where['status'] = DepartureLogic::STATUS_OPEN;
}

$rows = [];
foreach ($DB->request(['FROM' => Departure::getTable(), 'WHERE' => $where, 'ORDER' => 'date_creation DESC']) as $row) {
   $departure = new Departure();
   $departure->fields = $row;
   $lines = $departure->getItemLines();
   $rows[] = [
      'id'             => (int) $row['id'],
      'user'           => getUserName((int) $row['users_id']),
      'declared_by'    => (int) ($row['users_id_requester'] ?? 0) > 0 ? getUserName((int) $row['users_id_requester']) : '',
      'trigger'        => Departure::getTriggerLabels()[(int) $row['trigger_type']] ?? '',
      'status'         => (int) $row['status'],
      'status_label'   => Departure::getStatusLabels()[(int) $row['status']] ?? '',
      'date_departure' => $row['date_departure'],
      'date_creation'  => $row['date_creation'],
      'total'          => count($lines),
      'signed'         => count(array_filter($lines, static fn (array $l): bool => in_array($l['status'], \GlpiPlugin\Assetsign\Assetsign::STATUSES_SIGNED, true))),
      'reminders'      => (int) $row['reminder_count'],
      // Issue #557 : licences encore affectées, si l'entité demande ce contrôle.
      'licenses'       => count(\GlpiPlugin\Assetsign\SheetSupply::getRemainingLicenses($row) ?? []),
      // Issue #268 : badges dont le retrait des accès n'est pas confirmé.
      'badges'         => (int) $row['status'] === DepartureLogic::STATUS_CANCELLED ? 0 : \GlpiPlugin\Assetsign\BadgeWatch::countPending($departure),
   ];
}

TemplateRenderer::getInstance()->display('@assetsign/departure_list.html.twig', [
   'rows'     => $rows,
   'show_all' => $showAll,
   'self_url' => $selfUrl,
   'badge_count' => $badges === null ? null : count($badges),
   // Issue #702 : bloc du matériel à récupérer, null sans ses droits.
   'recovery' => Recovery::block($_GET, $selfUrl, $limit),
   'form_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.form.php?id=',
]);

Html::footer();
