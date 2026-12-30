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
 * Issue #373 : retrait d'un matériel réservé. La page montre ce que contiendra la fiche de prêt ; la
 * fiche n'est créée qu'au clic. La réservation de GLPI est seulement lue.
 */

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\ReservedLoan;

Session::checkRight(Assetsign::$rightname, UPDATE);

// Reprise de la date de fin actuelle de la réservation sur une fiche existante.
if (isset($_POST['align'])) {
   $sheet = new Assetsign();
   if (!$sheet->can((int) ($_POST['id'] ?? 0), UPDATE)) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   try {
      $date = ReservedLoan::alignReturnDate($sheet);
      Session::addMessageAfterRedirect(htmlescape(sprintf(__('Prêt : retour prévu le %s.', 'assetsign'), Html::convDate($date))));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::back();
}

// Réservation ou matériel hors de portée (droit, entité, type non géré) : introuvable.
$id = (int) ($_POST['reservations_id'] ?? $_GET['reservations_id'] ?? 0);
$reservation = new Reservation();
$item = $id > 0 && $reservation->can($id, READ) ? ReservedLoan::getItem($reservation) : null;
if ($item === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}

if (isset($_POST['prepare']) || isset($_POST['prepare_and_send'])) {
   $sheet = null;
   try {
      $sheet = ReservedLoan::prepare($id); // nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable
      if (isset($_POST['prepare_and_send'])) {
         $sheet->sendDraft();
         $message = __('Fiche de prêt envoyée pour signature.', 'assetsign');
      } else {
         $message = __('Fiche de prêt préparée en brouillon : complétez-la puis envoyez-la pour signature.', 'assetsign');
      }
      Session::addMessageAfterRedirect(htmlescape($message));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   // Envoi refusé : la fiche existe, en brouillon, et s'ouvre avec le message.
   $canOpen = $sheet !== null && $sheet->can($sheet->getID(), READ);
   Html::redirect($canOpen ? $sheet->getLinkURL() : ReservedLoan::getFormURL($id));
}

Html::header(__('Fiche de prêt', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', Menu::class, Assetsign::class);
ReservedLoan::showPickup($reservation, $item);
Html::footer();
