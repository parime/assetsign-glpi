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
 * Issue #611 : Parc > AssetSign > Dotations. Personnes ou lieux, comparés à leur profil de dotation :
 * conforme ou non, ce qui manque et ce qui est en trop, export CSV. Lecture seule.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentCompliance;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$targets = EquipmentAllocation::availableTargets();
$asked = $_GET['target'] ?? null;
if ($asked !== null && !in_array($asked, EquipmentProfile::TARGETS, true)) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
if ($asked !== null) {
   Session::checkRight($asked::$rightname, READ);
}
$target = $asked ?? $targets[0] ?? User::class;
// Sans onglet disponible (aucun profil), il faut tout de même le droit de lecture correspondant.
Session::checkRight($target::$rightname, READ);

$compliance = new EquipmentCompliance($target);
$filters = EquipmentCompliance::readFilters($_GET);
$rows = $compliance->filter($filters);

if (($_GET['export'] ?? '') === 'csv') {
   EquipmentAllocation::logExport(count($rows));
   header('Content-Type: text/csv; charset=UTF-8');
   header('Content-Disposition: attachment; filename="dotations-' . date('Y-m-d') . '.csv"');
   echo $compliance->toCsv($rows);
   return;
}

$limit = max(1, min(500, (int) ($_SESSION['glpilist_limit'] ?? 15)));
$start = max(0, (int) ($_GET['start'] ?? 0));
if ($start >= count($rows)) {
   $start = 0;
}
$stats = $compliance->stats();
$isUser = $target === User::class;

Html::header(EquipmentAllocation::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, EquipmentAllocation::class);
MenuSection::show(EquipmentAllocation::class);
TemplateRenderer::getInstance()->display('@assetsign/equipment_compliance.html.twig', [
   'target'         => $target,
   'target_labels'  => array_intersect_key([
      User::class     => User::getTypeName(2),
      Location::class => Location::getTypeName(2),
   ], array_flip($targets)),
   'is_user'        => $isUser,
   'stats'          => $stats,
   'status_labels'  => EquipmentCompliance::statusLabels(),
   'filters'        => $filters,
   'groupings'      => EquipmentCompliance::groupingChoices(),
   'rows'           => EquipmentAllocation::forDisplay(array_slice($rows, $start, $limit), $target),
   'count'          => count($rows),
   'start'          => $start,
   'limit'          => $limit,
   'self_url'       => $CFG_GLPI['root_doc'] . EquipmentAllocation::PAGE,
   'profiles_url'   => EquipmentProfile::canView() ? EquipmentProfile::getSearchURL() : '',
   'search_url'     => $target::getSearchURL(),
   'group_dropdown_safe_html' => $isUser ? (string) Group::dropdown([
      'name'    => 'groups_id',
      'value'   => $filters['groups_id'],
      'entity'  => $_SESSION['glpiactiveentities'] ?? [],
      'addicon' => false,
      'width'   => '100%',
      'rand'    => 611,
      'display' => false,
   ]) : '',
]);
Html::footer();
