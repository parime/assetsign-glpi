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
 * Issue #373 : matériel de prêt réservé dans GLPI : retraits à préparer, prêts en cours et en retard,
 * restitutions proposées. Ouverte depuis Parc > AssetSign > Attributions.
 */

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\ReservedLoan;

Session::checkRight(Assetsign::$rightname, READ);

Html::header(__('Prêts de matériel', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', Menu::class, Assetsign::class);
ReservedLoan::showList();
Html::footer();
