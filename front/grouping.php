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
 * Issue #673 : Configuration > Intitulés > Regroupements. La fiche est servie par le contrôleur des
 * intitulés de GLPI.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Grouping;
use GlpiPlugin\Assetsign\GroupingReport;

global $CFG_GLPI;

Session::checkRight(Grouping::$rightname, READ);

Html::header(Grouping::getTypeName(2), $_SERVER['PHP_SELF'], 'config', \CommonDropdown::class, Grouping::class);

TemplateRenderer::getInstance()->display('@assetsign/grouping_list.html.twig', [
   'add_url'   => Grouping::canCreate() ? Grouping::getFormURL() : '',
   'stats_url' => GroupingReport::getMenuContent() !== false ? $CFG_GLPI['root_doc'] . GroupingReport::PAGE : '',
]);

Search::show(Grouping::class);

Html::footer();
