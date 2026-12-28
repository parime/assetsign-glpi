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
 * Issue #374 : calendrier des échéances (Parc > AssetSign > Pilotage du parc > Échéances). Lecture
 * seule : chaque échéance renvoie à sa fiche, qui garde ses propres contrôles. Les paramètres
 * (mois, entité, technicien, types) ne servent qu'à filtrer ce que les entités actives montrent
 * déjà ; une valeur inconnue est ignorée.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Deadline;
use GlpiPlugin\Assetsign\DeadlineLogic;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$now = time();
$today = date('Y-m-d', $now);
$month = DeadlineLogic::normalizeMonth(isset($_GET['month']) && is_string($_GET['month']) ? $_GET['month'] : null, $now);
$entityChoices = Deadline::entityChoices();
$entityId = isset($_GET['entities_id']) && is_numeric($_GET['entities_id']) ? (int) $_GET['entities_id'] : -1;
$entities = Deadline::entityFilter($entityId);
if ($entities === null) {
   $entityId = -1;
}
$technician = isset($_GET['users_id_tech']) && is_numeric($_GET['users_id_tech']) ? max(0, (int) $_GET['users_id_tech']) : 0;
$kinds = DeadlineLogic::normalizeKinds($_GET['kinds'] ?? []);

$all = DeadlineLogic::filter(Deadline::collect($month, $now), $entities, 0);
$technicianChoices = Deadline::technicianChoices($all);
if (!isset($technicianChoices[$technician])) {
   $technician = 0;
}
$events = Deadline::forDisplay(DeadlineLogic::filter($all, null, $technician, $kinds), $today);

// Filtres conservés d'un mois à l'autre.
$filters = array_filter([
   'entities_id'   => $entityId >= 0 ? $entityId : null,
   'users_id_tech' => $technician > 0 ? $technician : null,
   'kinds'         => $kinds !== [] ? $kinds : null,
], static fn ($value): bool => $value !== null);
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/deadline.php';
$monthUrl = static fn (string $target): string => $selfUrl . '?' . http_build_query(['month' => $target] + $filters);

Html::header(Deadline::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, Deadline::class);
MenuSection::show(Deadline::class);

TemplateRenderer::getInstance()->display('@assetsign/deadline_calendar.html.twig', [
   'month'              => $month,
   'month_label'        => Deadline::monthLabel($month),
   'weekdays'           => Deadline::weekdayLabels(),
   'weeks'              => DeadlineLogic::weeks($month, $today),
   'by_day'             => DeadlineLogic::byDay($events),
   'events'             => $events,
   'counts'             => DeadlineLogic::countByKind(DeadlineLogic::filter($all, null, $technician)),
   'kind_labels'        => Deadline::getKindLabels(),
   'styles'             => DeadlineLogic::styles(),
   'kinds'              => $kinds,
   'total'              => count($all),
   'entity_choices'     => count($entityChoices) > 1 ? $entityChoices : [],
   'entities_id'        => $entityId,
   'technician_choices' => $technicianChoices,
   'users_id_tech'      => $technician,
   'self_url'           => $selfUrl,
   'prev_url'           => $monthUrl(DeadlineLogic::shiftMonth($month, -1)),
   'next_url'           => $monthUrl(DeadlineLogic::shiftMonth($month, 1)),
   'today_url'          => $monthUrl(date('Y-m', $now)),
   'is_current_month'   => $month === date('Y-m', $now),
   'show_entity'        => count($entityChoices) > 1,
]);

Html::footer();
