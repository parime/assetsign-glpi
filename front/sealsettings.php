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
 * Issue #375 : réglages du scellement des PDF signés (Configuration > Plugins > AssetSign > Général).
 * Lecture : droit de lecture de la configuration ; tout le reste : droit de modification. L'entité
 * doit être accessible. Le CSRF est contrôlé par GLPI de manière centrale pour toute requête POST.
 * Le PDF d'essai est servi en GET : il n'écrit rien en base et ne contient que des données fictives.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Seal\SealMessages;
use GlpiPlugin\Assetsign\SealSample;
use GlpiPlugin\Assetsign\SealSettings;

Session::checkRight(Config::$rightname, READ);

/** @var array $CFG_GLPI */
global $CFG_GLPI;

$selfUrl = $CFG_GLPI['root_doc'] . SealSettings::PAGE;
$entities_id = (int) ($_POST['entities_id'] ?? $_GET['entities_id'] ?? Session::getActiveEntity());
if (!Session::haveAccessToEntity($entities_id)) {
   throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
}

if (isset($_POST['update']) || isset($_POST['reset']) || isset($_GET['test'])) {
   Session::checkRight(Config::$rightname, UPDATE);

   if (isset($_GET['test'])) {
      $result = SealSample::run($entities_id);
      if ($result['pdf'] !== '') {
         header('Content-Type: application/pdf');
         header('Content-Disposition: attachment; filename="essai-scellement.pdf"');
         header('Content-Length: ' . strlen($result['pdf']));
         header('X-Content-Type-Options: nosniff');
         echo $result['pdf'];
         return;
      }
      Session::addMessageAfterRedirect(htmlescape(SealMessages::label($result['error'])), false, ERROR);
   } else if (isset($_POST['reset'])) {
      SealSettings::deleteForEntity($entities_id);
      Session::addMessageAfterRedirect(__('Configuration enregistrée.', 'assetsign'));
   } else {
      $error = SealSettings::save($entities_id, $_POST, $_FILES['certificate_file'] ?? null);
      if ($error === null) {
         Session::addMessageAfterRedirect(__('Configuration enregistrée.', 'assetsign'));
      } else {
         Session::addMessageAfterRedirect(
            htmlescape(SealMessages::label($error) . ' ' . __('Rien n\'a été enregistré.', 'assetsign')),
            false,
            ERROR
         );
      }
   }
   Html::redirect($selfUrl . '?entities_id=' . $entities_id);
}

Html::header(Config::getTypeName(), $_SERVER['PHP_SELF'], 'config', \Plugin::class);
TemplateRenderer::getInstance()->display('@assetsign/seal_settings.html.twig', [
   'seal'           => SealSettings::display($entities_id),
   'entity_id'      => $entities_id,
   'entity_name'    => Dropdown::getDropdownName('glpi_entities', $entities_id),
   'can_edit'       => (bool) Session::haveRight(Config::$rightname, UPDATE),
   'max_alert_days' => SealSettings::MAX_ALERT_DAYS,
   'action'         => $selfUrl,
   'config_url'     => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php',
]);
Html::footer();
