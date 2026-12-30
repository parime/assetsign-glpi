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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Template;

// Utilise aussi bien depuis la page de configuration (droit Config) que depuis
// la page de gabarit (droit Template) : l'un ou l'autre suffit, ce n'est que
// de la prévisualisation en lecture seule, rien n'est jamais enregistré ici.
if (!Session::haveRight(Config::$rightname, READ) && !Session::haveRight(Template::$rightname, READ)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

header('Content-Type: text/html; charset=UTF-8');

// Le jeton CSRF envoye par ce POST vient d'etre consomme par le pare-feu GLPI
// (a usage unique, cf. TROUBLESHOOTING.md) : sans en fournir un nouveau, le PROCHAIN appel
// de live-preview.js (a la frappe suivante) serait rejete en 403 : constate en
// conditions reelles en enchainant plusieurs appels avec le meme jeton. Le
// nouveau jeton est renvoye en en-tete pour que le JS mette a jour son
// formulaire avant le prochain envoi.
header('X-Assetsign-Csrf-Token: ' . \Session::getNewCSRFToken());

$entities_id = (int) ($_POST['entities_id'] ?? 0);
if (!Session::haveAccessToEntity($entities_id)) {
    // Config/Template::$rightname sont des droits globaux (cf. le controle
    // ci-dessus) : sans ce garde-fou, un utilisateur avec le droit READ dans
    // SON entite pouvait faire generer un apercu (logo, gabarit, watermark...)
    // en fournissant l'entities_id de N'IMPORTE QUELLE autre entite du GLPI.
    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
}
$type = (int) ($_POST['type'] ?? Assetsign::TYPE_HANDOVER);

$overrides = [];
foreach (['include_content', 'include_charter', 'enable_observations', 'enable_damage_annotation', 'show_qr_code', 'doc_header_enabled', 'currency_before', 'pdf_show_prepared_by', 'pdf_show_previous_assignee', 'pdf_show_handed_over_by', 'pdf_show_emails'] as $boolField) {
   if (isset($_POST[$boolField])) {
       $overrides[$boolField] = $_POST[$boolField] === '1';
   }
}
foreach (['content', 'charter_content', 'charter_url', 'company_name', 'currency_symbol', 'preview_watermark_text', 'preview_watermark_opacity', 'doc_header_doc_type', 'doc_code', 'doc_revision', 'doc_revision_date'] as $textField) {
   if (isset($_POST[$textField])) {
       $overrides[$textField] = (string) $_POST[$textField];
   }
}

// Issue #622 : charte en cours de choix, lisible par l'utilisateur ou déjà enregistrée dans ce gabarit.
if (isset($_POST['plugin_assetsign_charters_id'])) {
   $chartersId = (int) $_POST['plugin_assetsign_charters_id'];
   $charter = new Charter();
   $template = new Template();
   $isKept = $chartersId > 0 && $template->can((int) ($_POST['id'] ?? 0), READ)
      && (int) $template->fields['plugin_assetsign_charters_id'] === $chartersId;
   $overrides['charter'] = $chartersId > 0 && ($charter->can($chartersId, READ) || ($isKept && $charter->getFromDB($chartersId))) ? $charter : null;
}

echo (new HandoverPdfBuilder())->renderPreview($entities_id, $type, $overrides);
