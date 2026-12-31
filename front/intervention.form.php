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

use GlpiPlugin\Assetsign\InterventionReport;
use GlpiPlugin\Assetsign\TabRight;

// Issue #536 : compte rendu d'intervention, depuis l'onglet du ticket. Rediger et envoyer pour
// signature (droit de creation du compte rendu et droit de modifier le ticket), ou faire signer sur
// place (droit de modification). Jeton CSRF verifie par GLPI pour tout POST.
global $CFG_GLPI;

if (isset($_POST['create'])) {
    Session::checkRight(InterventionReport::$rightname, CREATE);
    TabRight::check(InterventionReport::class, TabRight::TICKET); // issue #645
    $ticket = new Ticket();
   if (!$ticket->getFromDB((int) ($_POST['tickets_id'] ?? 0)) || !$ticket->can($ticket->getID(), READ)) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   try {
       $sheet = InterventionReport::createForTicket($ticket, [
           'users_id'              => (int) ($_POST['users_id'] ?? 0),
           'remaining_work'        => (string) ($_POST['remaining_work'] ?? ''),
           'remarks'               => (string) ($_POST['remarks'] ?? ''),
           'include_private_tasks' => (int) ($_POST['include_private_tasks'] ?? 0),
       ]);
       Session::addMessageAfterRedirect(sprintf(
           __('Compte rendu d\'intervention envoyé pour signature à %s. Le PDF signé sera joint au ticket.', 'assetsign'),
           $sheet->getBeneficiaryDisplayName()
       ));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['sign_in_person'])) {
    Session::checkRight(InterventionReport::$rightname, UPDATE);
    TabRight::check(InterventionReport::class, TabRight::TICKET); // issue #645
    $inPersonToken = null;
   try {
       $inPersonToken = InterventionReport::startInPersonSignature((int) ($_POST['id'] ?? 0));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
       Html::back();
   }
    Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/sign.php?t=' . urlencode((string) $inPersonToken));
}

throw new \Glpi\Exception\Http\BadRequestHttpException();
