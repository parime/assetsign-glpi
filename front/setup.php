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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\SetupWizard;

// Issue #512 : assistant de première configuration (Configuration > Plugins > AssetSign >
// Assistant de configuration, composant commun parime/glpi-plugin-template#37). Il guide vers les
// réglages sans en modifier aucun. Mêmes droits que la page de configuration : la lecture pour voir
// l'assistant, la modification pour « Passer » et « Terminer ».
Session::checkRight(Config::$rightname, READ);

$entities_id = (int) ($_GET['entities_id'] ?? $_POST['entities_id'] ?? Session::getActiveEntity());
if (!Session::haveAccessToEntity($entities_id)) {
    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
}
$configUrl = SetupWizard::rootDoc() . SetupWizard::CONFIG_PAGE . '?entities_id=' . $entities_id;

$wizard = SetupWizard::forPlugin($entities_id);
if (isset($_POST['action'])) {
    Session::checkRight(Config::$rightname, UPDATE);
    // Jeton CSRF vérifié par GLPI (csrf_compliant) ; action et étape validées par handle().
    $action = (string) $_POST['action'];
   try {
       $wizard->handle($action, (string) ($_POST['step'] ?? ''));
   } catch (\InvalidArgumentException) {
       Session::addMessageAfterRedirect(__s('Action inconnue.', 'assetsign'), false, ERROR);
       Html::back();
   }
   if ($action === 'finish') {
       // « Passer l'assistant » et « Terminer » : retour à la page de configuration, qui garde un
       // bouton pour rouvrir l'assistant.
       Html::redirect($configUrl);
   }
    Html::back();
}

// Assistant déjà vu dans cette session : la page de configuration ne le rouvre plus seule.
$_SESSION[SetupWizard::SESSION_OPENED] = true;
$steps = $wizard->steps();
Html::header(Config::getTypeName(), $_SERVER['PHP_SELF'], 'config', \Plugin::class);
TemplateRenderer::getInstance()->display('@assetsign/setup.html.twig', [
    'steps'       => $steps,
    'progress'    => $wizard->progress($steps),
    'finished'    => $wizard->isFinished(),
    'can_update'  => Session::haveRight(Config::$rightname, UPDATE),
    'entity_id'   => $entities_id,
    'entity_name' => Dropdown::getDropdownName('glpi_entities', $entities_id),
    'config_url'  => $configUrl,
]);
Html::footer();
