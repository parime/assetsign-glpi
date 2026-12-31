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

use GlpiPlugin\Assetsign\OfflineApp;
use GlpiPlugin\Assetsign\OfflineCreation;
use GlpiPlugin\Assetsign\OfflineSync;

// Issue #377 : appels de js/offline/mobile.js. Réponses JSON jamais gardées en cache ; le jeton CSRF à usage
// unique est renouvelé à chaque réponse (en-tête X-Assetsign-Csrf-Token), comme pour le scan en ligne.
header('Content-Type: application/json');
header('Cache-Control: no-store');

Session::checkRight(OfflineApp::RIGHTNAME, UPDATE);

$account = (int) Session::getLoginUserID();
header('X-Assetsign-Csrf-Token: ' . Session::getNewCSRFToken());

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
   $ids = static fn (string $key): array => array_values(array_filter(array_map(
       'intval',
       array_filter((array) ($_GET[$key] ?? []), 'is_scalar')
   )));
   $answer = ['account' => $account];
   if (isset($_GET['prepare'])) {
       $items = array_map('strval', array_values(array_filter((array) ($_GET['items'] ?? []), 'is_scalar')));
       $answer += OfflineApp::prepare($ids('campaigns'), $ids('sheets'), $items, $ids('people'));
   } else if (is_string($_GET['search'] ?? null) && OfflineApp::isEnabledFor((int) Session::getActiveEntity())) {
       $answer['found'] = OfflineCreation::search($_GET['search']);
   }
   echo json_encode($answer);
   return;
}

$photo = $_FILES['photo'] ?? null;
$path = is_array($photo) && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
   && is_string($photo['tmp_name'] ?? null) && is_uploaded_file($photo['tmp_name']) ? $photo['tmp_name'] : null;

echo json_encode(OfflineSync::push(
    $_POST,
    $path,
    $account,
    array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []))
));
