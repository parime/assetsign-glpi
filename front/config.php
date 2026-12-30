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

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Notification\ChatWebhook;
use GlpiPlugin\Assetsign\SampleNames;
use GlpiPlugin\Assetsign\SetupWizard;

Session::checkRight(Config::$rightname, READ);

if (isset($_POST['update'])) {
    Session::checkRight(Config::$rightname, UPDATE);
    // Pas de Session::checkCSRF() ici : GLPI contrôle le CSRF de manière centrale pour
    // toute requête POST, avant cette page. GLPI 11 valide et consomme le jeton à usage
    // unique (le revalider ici échouerait à tort) ; GLPI 12 n'a plus de jeton et refuse
    // l'envoi venu d'un autre site (en-têtes Origin et Sec-Fetch-Site, CsrfChecker).
    $entities_id = (int) ($_POST['entities_id'] ?? 0);
   if (!Session::haveAccessToEntity($entities_id)) {
       // Config::$rightname est un droit global : sans ce controle, un
       // utilisateur avec le droit UPDATE dans SON entite pouvait modifier la
       // configuration (logo, gabarits par defaut, seuils...) de n'importe
       // quelle AUTRE entite du meme GLPI simplement en changeant entities_id.
       // AccessDeniedHttpException (pas throw new \Glpi\Exception\Http\AccessDeniedHttpException(), deprecated
       // en 11.0) : meme convention que Session::checkRight() ci-dessus.
       throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
   }

    $input = $_POST;
    // Par defaut, ne touche pas au logo existant (le champ de televersement est
    // vide a chaque affichage du formulaire, l'absence de nouveau fichier ne
    // doit donc jamais etre interpretee comme "retirer le logo").
    $input['logo_documents_id'] = (int) Config::getForEntity($entities_id)->fields['logo_documents_id'];

   if (!empty($_POST['remove_logo'])) {
       $input['logo_documents_id'] = 0;
   } else if (!empty($_FILES['logo_file']['name'] ?? '')) {
       $newLogoId = Config::uploadLogo($_FILES['logo_file'], $entities_id);
      if ($newLogoId > 0) {
          $input['logo_documents_id'] = $newLogoId;
      }
   }

    Config::upsertForEntity($entities_id, $input);
    // Issue #554 : seuils de stock bas de l'entité (marqueur : le bloc était dans le formulaire).
   if (isset($_POST['stock_thresholds_sent'])) {
       \GlpiPlugin\Assetsign\StockThreshold::saveForEntity($entities_id, $_POST);
   }
    // Issue #347 : adresses internes pour les appels sortants. Reglage global (toutes les
    // entites), reserve au droit de modifier la configuration generale de GLPI.
   if (isset($_POST['http_allow_private_networks']) && Session::haveRight('config', UPDATE)) {
       \GlpiPlugin\Assetsign\Compat\Http::setAllowPrivateNetworks(!empty($_POST['http_allow_private_networks']));
   }
    // Issue #396 : verification des nouvelles versions sur GitHub, reglage global lui aussi.
   if (isset($_POST['version_check']) && Session::haveRight('config', UPDATE)) {
       Config::setVersionCheckEnabled(!empty($_POST['version_check']));
   }
    // Issue #555 : durée de garde des archives de documents signés, réglage global lui aussi.
   if (isset($_POST['proof_export_days']) && Session::haveRight('config', UPDATE)) {
       \GlpiPlugin\Assetsign\ProofExport::setRetentionDays((int) $_POST['proof_export_days']);
   }
    // Issue #523 : intitulé de l'entrée du bandeau de l'interface simplifiée, réglage global.
   if (isset($_POST['helpdesk_menu_label']) && Session::haveRight('config', UPDATE)) {
       \GlpiPlugin\Assetsign\HelpdeskMenu::setCustomLabel((string) $_POST['helpdesk_menu_label']);
   }
    Session::addMessageAfterRedirect(__('Configuration enregistrée.', 'assetsign'));
    Html::back();
}

if (isset($_POST['send_test_email'])) {
    Session::checkRight(Config::$rightname, UPDATE);
    $entities_id = (int) ($_POST['entities_id'] ?? 0);
   if (!Session::haveAccessToEntity($entities_id)) {
       throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
   }
    $error = Config::sendTestEmail($entities_id);
   if ($error === '') {
       Session::addMessageAfterRedirect(__('E-mail de test envoyé.', 'assetsign'));
   } else {
       Session::addMessageAfterRedirect($error, false, ERROR);
   }
    Html::back();
}

// Issue #231 : message de test dans l'outil de messagerie configure (formulaire du test e-mail).
if (isset($_POST['send_test_chat'])) {
    Session::checkRight(Config::$rightname, UPDATE);
    $entities_id = (int) ($_POST['entities_id'] ?? 0);
   if (!Session::haveAccessToEntity($entities_id)) {
       throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
   }
    $chatConfig = Config::getForEntity($entities_id);
    $sent = ChatWebhook::send(
        $chatConfig,
        __('Message de test AssetSign', 'assetsign'),
        __('Les avis de signature de cette entité arriveront dans ce canal.', 'assetsign')
    );
    $storedUrl = ChatWebhook::decryptUrl((string) ($chatConfig->fields['chat_webhook_url'] ?? ''));
   if ($sent) {
       Session::addMessageAfterRedirect(__('Message de test envoyé.', 'assetsign'));
   } else if ($storedUrl !== '' && ChatWebhook::validateUrl($storedUrl) === \GlpiPlugin\Assetsign\Compat\Http::ERROR_ALLOWLIST) {
       // Adresse enregistrée puis sortie de la liste GLPI_SERVERSIDE_URL_ALLOWLIST : la cause exacte.
       Session::addMessageAfterRedirect(
           \GlpiPlugin\Assetsign\Compat\Http::getErrorMessage(\GlpiPlugin\Assetsign\Compat\Http::ERROR_ALLOWLIST),
           false,
           ERROR
       );
   } else {
       Session::addMessageAfterRedirect(
           __('Échec de l\'envoi : vérifiez l\'outil choisi et l\'adresse du webhook, enregistrez, puis réessayez (détail dans le journal assetsign).', 'assetsign'),
           false,
           ERROR
       );
   }
    Html::back();
}

// Issue #474 : renommer les exemples livres (accessoires, kit) dans la langue par defaut de GLPI.
// Ouvert a qui peut modifier ces intitules ; chaque ligne est encore verifiee (droit, entite).
if (isset($_POST['rename_samples'])) {
   if (!SampleNames::canRename()) {
       throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
   }
    $renamed = SampleNames::renameToDefaultLanguage();
    Session::addMessageAfterRedirect(
        $renamed > 0
            ? sprintf(__('Noms renommés : %d', 'assetsign'), $renamed)
            : __('Aucun nom à renommer.', 'assetsign')
    );
    Html::back();
}

// Page autonome accessible depuis le menu d'administration du plugin (en plus
// de l'onglet "Assetsign & signature" sur la fiche d'une entite) : par defaut,
// affiche/edite la configuration de l'entite active de la session.
$entities_id = (int) ($_GET['entities_id'] ?? Session::getActiveEntity());
if (!Session::haveAccessToEntity($entities_id)) {
    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
}

// Issue #512 : à la première visite d'un administrateur, l'assistant de configuration s'ouvre à la
// place de la page tant qu'une étape reste à faire (une fois par session, jamais après « Passer
// l'assistant » ou « Terminer »). wizard=1 : page ouverte depuis l'assistant, jamais redirigée.
if (!isset($_GET['wizard'])
    && Session::haveRight(Config::$rightname, UPDATE)
    && SetupWizard::forPlugin($entities_id)->shouldOpenAutomatically($_SESSION)
) {
    Html::redirect(SetupWizard::rootDoc() . SetupWizard::PAGE . '?entities_id=' . $entities_id);
}

Html::header(Config::getTypeName(), $_SERVER['PHP_SELF'], 'config', \Plugin::class);

Config::showConfigForm($entities_id);

Html::footer();
