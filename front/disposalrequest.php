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
 * Issue #372 : demandes de sortie du parc à faire approuver, en cours ou toutes.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\DisposalRequest;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$isHistory = !empty($_GET['history']);
$limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
$start = max(0, (int) ($_GET['start'] ?? 0));
$found = DisposalRequest::search($isHistory, $start, $limit);
if ($start > 0 && $start >= $found['count']) {
   $start = 0;
   $found = DisposalRequest::search($isHistory, $start, $limit);
}

Html::header(DisposalRequest::getTypeName(2), $_SERVER['PHP_SELF'], 'assets', Menu::class, DisposalRequest::class);
MenuSection::show(DisposalRequest::class);

TemplateRenderer::getInstance()->display('@assetsign/disposalrequest_list.html.twig', [
   'title'      => DisposalRequest::getTypeName(2),
   'requests'   => DisposalRequest::forList($found['rows']),
   'is_history' => $isHistory,
   'count'      => $found['count'],
   'start'      => $start,
   'limit'      => $limit,
   'action'     => DisposalRequest::actionUrl(),
   'self_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/disposalrequest.php',
]);

Html::footer();
