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
 * Issue #554 : bouton « Préparer un ticket » d'un stock bas. Aucun ticket n'est créé ici : le
 * formulaire de nouveau ticket de GLPI s'ouvre prérempli, la personne le relit et l'enregistre.
 */

use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\StockOverview;
use GlpiPlugin\Assetsign\StockThreshold;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);
Session::checkRight(Ticket::$rightname, CREATE);

$id = (int) ($_POST['stockthresholds_id'] ?? 0);
// Seuls les stocks bas que la personne voit sur la page (entités et matériel compris).
foreach (StockOverview::lowStock() as $row) {
   if ((int) $row['id'] === $id) {
      // Saisie que GLPI reprend dans son formulaire (CommonDBTM::restoreInput()).
      $_SESSION['saveInput'][Ticket::class] = StockThreshold::restockTicket($row);
      Html::redirect(Ticket::getFormURL());
   }
}

throw new \Glpi\Exception\Http\NotFoundHttpException();
