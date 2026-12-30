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
 * Issue #323 : retours de matériel demandés et pas encore contrôlés, le plus ancien d'abord. Lecture
 * seule : la réception et le contrôle se font sur la fiche de restitution ou le dossier de départ.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\ReturnShipment;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
$start = max(0, (int) ($_GET['start'] ?? 0));
$pending = ReturnShipment::pending($start, $limit);
if ($start > 0 && $start >= $pending['count']) {
   $start = 0;
   $pending = ReturnShipment::pending($start, $limit);
}

Html::header(__('Retours en attente', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', Menu::class, ReturnShipment::class);
MenuSection::show(ReturnShipment::class);

TemplateRenderer::getInstance()->display('@assetsign/returnshipment_list.html.twig', [
   'returns'  => ReturnShipment::forList($pending['rows']),
   'count'    => $pending['count'],
   'start'    => $start,
   'limit'    => $limit,
   'self_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/returnshipment.php',
]);

Html::footer();
