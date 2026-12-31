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
 * Issue #372 : proposer une sortie du parc, annuler la demande, enregistrer une réforme approuvée.
 */

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\DisposalRequest;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\TabRight;

Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);

if ($_POST === []) {
   Assetsign::redirectToListWithHint(
      DisposalRequest::class,
      __('Une sortie se propose depuis l\'onglet Attributions du matériel.', 'assetsign')
   );
}

$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

if (isset($_POST['propose'])) {
   TabRight::check(Assetsign::class, TabRight::ASSET); // issue #645
}

// Même réponse pour un élément inconnu et pour celui d'une autre entité.
$request = new DisposalRequest();
$item = isset($_POST['propose']) ? Assetsign::resolveReadableItem($text('itemtype'), (int) $text('items_id')) : null;
$isFound = isset($_POST['propose']) ? $item !== null : (int) $text('id') > 0 && $request->can((int) $text('id'), READ);
if (!$isFound) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}

try {
   $message = '';
   if ($item !== null) {
      DisposalRequest::propose($item, (int) $text('exit_type'), $text('reason'));
      $message = __('Sortie proposée. La fiche pourra être créée après l\'accord de l\'approbateur.', 'assetsign');
   } else if (isset($_POST['cancel'])) {
      $request->cancel();
      $message = __('Demande de sortie annulée.', 'assetsign');
   } else if (isset($_POST['reform'])) {
      $request->recordReform();
      $message = __('Réforme enregistrée.', 'assetsign');
   }
   if ($message !== '') {
      Session::addMessageAfterRedirect(htmlescape($message));
   }
} catch (\RuntimeException $e) {
   Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}

Html::back();
