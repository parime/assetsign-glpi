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

use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Recovery;

// Issue #702 : ancienne page « Matériel à récupérer », réunie avec les départs. La page d'arrivée contrôle
// les droits de chaque partie ; cette adresse reste pour les favoris et les liens déjà envoyés.
Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);
Html::redirect(Recovery::redirectUrl($_GET));
