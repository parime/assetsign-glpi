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
 * Issue #553 : signature d'un document par une personne SANS compte GLPI.
 *
 * Seule page du plugin ouverte sans connexion et sans session (Firewall::STRATEGY_NO_CHECK et
 * SessionManager::registerPluginStatelessPath() dans setup.php). Tant qu'aucune entité n'active
 * l'option, elle répond 404.
 *
 * - GET : la même page pour tout le monde. Le jeton est après « # » dans l'adresse, le serveur ne le
 *   reçoit pas ici : la page ne peut donc rien révéler sur le lien.
 * - POST : demande du code, code, document, signature (Api\ExternalSignController).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Api\ExternalSignController;
use GlpiPlugin\Assetsign\ExternalSignature;
use GlpiPlugin\Assetsign\ExternalSignatureLogic;

global $CFG_GLPI;

const PLUGIN_ASSETSIGN_EXTERNAL_COOKIE = 'assetsign_external';
// Durée plancher d'une réponse : un refus rapide ne se distingue pas d'une vérification.
const PLUGIN_ASSETSIGN_EXTERNAL_MIN_SECONDS = 0.4;

$start = microtime(true);

header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
header('Cross-Origin-Opener-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; "
    . "font-src 'self' data:; connect-src 'self' blob:; worker-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

if (!ExternalSignature::isEnabledSomewhere()) {
    http_response_code(404);
    return;
}

$key = ExternalSignatureLogic::key();
$cookie = $_COOKIE[PLUGIN_ASSETSIGN_EXTERNAL_COOKIE] ?? '';
$nonce = is_string($cookie) && ExternalSignatureLogic::isToken($cookie) ? $cookie : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // GLPI ne contrôle pas le CSRF d'une page sans session : même origine, cookie et jeton de formulaire.
    $formToken = is_string($_POST['form_token'] ?? null) ? $_POST['form_token'] : '';
    $isSafe = ExternalSignatureLogic::isSameOrigin($_SERVER)
        && ExternalSignatureLogic::isFormTokenValid($formToken, $nonce, $key, time());
    $controller = new ExternalSignController(
        $nonce,
        (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
    );
    $result = $controller->handle($isSafe ? $_POST : []);

    usleep((int) (max(0, PLUGIN_ASSETSIGN_EXTERNAL_MIN_SECONDS - (microtime(true) - $start)) * 1_000_000));
    http_response_code($result['status']);
   if ($isSafe) {
       header('X-Assetsign-Form-Token: ' . ExternalSignatureLogic::formToken($nonce, $key, time()));
   }
   if (isset($result['file'])) {
       header('Content-Type: application/pdf');
       // Chemin lu dans la fiche Document de GLPI, jamais dans la requête.
       header('Content-Length: ' . filesize($result['file'])); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
       readfile($result['file']); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
       return;
   }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($result['json']);
    return;
}

if ($nonce === '') {
    $nonce = ExternalSignatureLogic::randomToken();
    setcookie(PLUGIN_ASSETSIGN_EXTERNAL_COOKIE, $nonce, [
        'path'     => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/externalsign.php',
        'secure'   => str_starts_with(strtolower((string) $CFG_GLPI['url_base']), 'https://'),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

TemplateRenderer::getInstance()->display('@assetsign/external_sign.html.twig', [
    'lang'       => substr((string) ($_SESSION['glpilanguage'] ?? 'en_GB'), 0, 2),
    'form_token' => ExternalSignatureLogic::formToken($nonce, $key, time()),
]);
