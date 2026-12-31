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
 * Issue #507 (ISO 27001 A.5.11) : matériel encore attribué à des comptes désactivés, supprimés ou
 * arrivés à leur date de fin. Lecture seule : le bouton « Préparer le départ » envoie au
 * déclencheur manuel existant (front/departure.form.php), qui refait ses propres contrôles.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Badge;
use GlpiPlugin\Assetsign\BadgeWatch;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Recovery;
use GlpiPlugin\Assetsign\RecoveryLogic;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/recovery.php';
$limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
$start = max(0, (int) ($_GET['start'] ?? 0));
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
   if ($start >= count($badges)) {
      $start = 0;
   }
   Html::header(Recovery::getTypeName(), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Recovery::class);
   \GlpiPlugin\Assetsign\MenuSection::show(Recovery::class);
   TemplateRenderer::getInstance()->display('@assetsign/badge_list.html.twig', [
      'badges'     => array_slice($badges, $start, $limit),
      'count'      => count($badges),
      'start'      => $start,
      'limit'      => $limit,
      'self_url'   => $selfUrl,
      'action'     => Badge::getUrl(),
      'show_items' => (bool) Session::haveRight(User::$rightname, READ),
   ]);
   Html::footer();
   return;
}

Session::checkRight(User::$rightname, READ);

// Délai du réglage de l'entité par défaut ; un autre choix de la page sert à la consultation,
// rien n'est enregistré.
$settingDays = Recovery::defaultDays();
$days = RecoveryLogic::normalizeDays(isset($_GET['days']) ? (int) $_GET['days'] : null, $settingDays);
$persons = Recovery::collect($days);
if ($start >= count($persons)) {
   $start = 0;
}

Html::header(Recovery::getTypeName(), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Recovery::class);
\GlpiPlugin\Assetsign\MenuSection::show(Recovery::class);

TemplateRenderer::getInstance()->display('@assetsign/recovery_list.html.twig', [
   'persons'     => Recovery::forDisplay(array_slice($persons, $start, $limit)),
   'count'       => count($persons),
   'item_count'  => array_sum(array_map(static fn (array $p): int => count($p['items']), $persons)),
   'start'       => $start,
   'limit'       => $limit,
   'days'        => $days,
   'day_choices' => RecoveryLogic::dayChoices($settingDays),
   'setting_days' => $settingDays,
   'config_url'   => \GlpiPlugin\Assetsign\Config::canUpdate()
      ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php'
      : null,
   'self_url'    => $selfUrl,
   'badge_count' => $badges === null ? null : count($badges),
   'prepare_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.form.php',
]);

Html::footer();
