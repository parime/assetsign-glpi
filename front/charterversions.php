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
 * Issue #224 : historique des versions de la charte informatique de l'entite active (texte, date
 * de premiere diffusion, campagnes, nombre de signataires), pour l'auditeur.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$entitiesId = Session::getActiveEntity();

// Issue #517 : historique d'une charte précise (sinon la charte par défaut de l'entité active).
$charter = null;
$chartersId = (int) ($_GET['charters_id'] ?? 0);
// Issue #698 : depuis une campagne, l'historique de sa charte seulement.
$campaign = null;
if (isset($_GET['campaigns_id'])) {
   $campaign = new Campaign();
   $campaignsId = (int) $_GET['campaigns_id'];
   if (!$campaign->getFromDB($campaignsId) || !$campaign->can($campaignsId, READ) || !$campaign->hasVisibleCharter()) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   $charter = $campaign->getCharter();
   $entitiesId = (int) $campaign->fields['entities_id'];
} else if ($chartersId > 0) {
    $charter = new Charter();
   if (!$charter->getFromDB($chartersId)
        || !Session::haveAccessToEntity((int) $charter->fields['entities_id'], (bool) $charter->fields['is_recursive'])
    ) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
} else {
    $charter = Charter::defaultForEntity($entitiesId);
}
// La charte historique dépend de l'entité : celle d'une sous-entité se lit dans son entité.
$versionsEntity = $entitiesId;
if ($campaign === null && $charter !== null && $charter->isHandoverTemplateSource()
    && in_array((int) $charter->fields['entities_id'], array_map('intval', getSonsOf('glpi_entities', $entitiesId)), true)
) {
    $versionsEntity = (int) $charter->fields['entities_id'];
}
// Un article ou un document que la personne ne peut pas lire dans GLPI n'est pas montré ici.
$canViewContent = $charter === null || $charter->canViewContent();

// Issue #558 : même page pour les conditions particulières, versions des fiches signées comprises.
$isTerms = $charter?->isSpecificTerms() ?? false;

Html::header($isTerms ? __('Historique des conditions particulières', 'assetsign') : __('Historique des versions de la charte', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Campaign::class);

TemplateRenderer::getInstance()->display('@assetsign/charter_versions.html.twig', [
    // Texte assaini a l'affichage, comme sur la page de signature d'une attestation.
    'versions'      => array_map(
        static fn (array $v): array => $v + ['safe_html' => $canViewContent ? \Glpi\RichText\RichText::getSafeHtml($v['content']) : ''],
        Campaign::charterVersions($versionsEntity, $charter)
    ),
    'charter_name'     => $charter !== null ? (string) $charter->fields['name'] : '',
    'can_view_content' => $canViewContent,
    'charters'      => $campaign !== null ? [] : array_map(
        // Mêmes chartes que la rubrique Chartes informatiques de la configuration.
        static fn (array $c): array => ['id' => $c['id'], 'name' => $c['name']],
        Charter::listForConfig($entitiesId, $isTerms)
    ),
    'current_id'    => $charter?->getID() ?? 0,
    'is_terms'      => $isTerms,
    'undistributed' => !$isTerms && Campaign::isCurrentCharterUndistributed($versionsEntity, $charter),
    // Retour à la campagne d'où vient le lien. Sinon, accès aux conditions particulières, qui ont leur propre historique.
    'campaigns_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign' . ($campaign !== null ? '.form.php?id=' . $campaign->getID() : '.php'),
    'campaign_name' => $campaign !== null ? (string) $campaign->fields['name'] : '',
    'terms_id'      => $campaign === null && !$isTerms ? (int) (Charter::listForConfig($entitiesId, true)[0]['id'] ?? 0) : 0,
    'self_url'      => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/charterversions.php',
]);

Html::footer();
