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
 * Issue #221 : préparation manuelle de l'arrivée d'un salarié depuis l'onglet Assetsign de son
 * compte utilisateur (POST « prepare »). Le dossier vit dans son ticket « Arrivée de … » : cette
 * page n'a pas d'écran propre, elle redirige vers le ticket.
 */

use GlpiPlugin\Assetsign\Arrival;
use GlpiPlugin\Assetsign\ArrivalLogic;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\StaffEntity;

Session::checkLoginUser();
// Issue #392 : page d'action, appelée par un formulaire en POST. Ouverte directement (lien,
// favori, parcours des pages), elle répond 400 au lieu d'afficher l'accueil sous son adresse.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    throw new \Glpi\Exception\Http\BadRequestHttpException();
}

if (isset($_POST['prepare'])) {
   Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);
   // Issue #522 : même contrôle que GLPI pour lire la fiche de la personne (droit « Utilisateurs :
   // Lire », entités de ses habilitations), et non plus l'accès à son entité par défaut, souvent la
   // racine. Le dossier et son ticket sont créés dans une entité de la personne visible du
   // technicien (StaffEntity::forRecord()). Refus avec un message qui nomme la cause.
   $newcomer = new User();
   if (!$newcomer->getFromDB((int) ($_POST['users_id'] ?? 0))) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   $denialReason = StaffEntity::denialReason($newcomer);
   if ($denialReason !== null) {
      $exception = new \Glpi\Exception\Http\AccessDeniedHttpException();
      $exception->setMessageToDisplay($denialReason);
      throw $exception;
   }
   $alreadyOpen = Arrival::findOpenFor($newcomer->getID()) !== null;
   $arrival = Arrival::prepareFor($newcomer->getID(), ArrivalLogic::TRIGGER_MANUAL);
   $ticketsId = $arrival !== null ? (int) $arrival->fields['tickets_id'] : 0;
   if ($ticketsId <= 0) {
      Session::addMessageAfterRedirect(__('Le ticket d\'arrivée n\'a pas pu être créé. Vérifiez vos droits de création de tickets dans l\'entité de la personne.', 'assetsign'), false, ERROR);
      Html::back();
   }
   Session::addMessageAfterRedirect($alreadyOpen
      ? __('Une arrivée est déjà en cours pour cette personne : voici son ticket.', 'assetsign')
      : __('Arrivée préparée : le ticket liste les étapes, le matériel se remet depuis son onglet « Remise de matériel ».', 'assetsign'));
   Html::redirect(Ticket::getFormURLWithID($ticketsId));
}

throw new \Glpi\Exception\Http\BadRequestHttpException();
