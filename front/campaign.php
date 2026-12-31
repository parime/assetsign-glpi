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
 * Issue #158 : liste des campagnes d'attestation de détention, avec leur taux de réponse.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

Html::header(Campaign::getTypeName(2), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Campaign::class);
\GlpiPlugin\Assetsign\MenuSection::show(\GlpiPlugin\Assetsign\Campaign::class);

// Issue #573 : filtres de la liste (statut, nom, responsable), en GET pour garder l'adresse.
$filters = [
    'status'           => is_string($_GET['status'] ?? null) ? $_GET['status'] : '',
    'name'             => is_string($_GET['name'] ?? null) ? mb_substr(trim($_GET['name']), 0, 255) : '',
    'users_id_manager' => (int) ($_GET['users_id_manager'] ?? 0),
];
$rows = [];
foreach (Campaign::findVisible($filters) as $campaign) {
    $row = $campaign->fields;
    $rows[] = [
        'id'            => (int) $row['id'],
        'name'          => (string) $row['name'],
        'is_open'       => $campaign->isOpen(),
        'is_charter'    => $campaign->isCharter(),
        'is_terms'      => $campaign->isTerms(),
        'is_office'     => $campaign->isOffice(),
        'is_on_demand'  => $campaign->isOnDemand(),
        'date_deadline' => $row['date_deadline'],
        'date_creation' => $row['date_creation'],
        'stats'         => $campaign->getStats(),
        'manager'       => (int) $row['users_id_manager'] > 0 ? getUserName((int) $row['users_id_manager']) : '',
    ];
}

// Issue #224 : la charte de l'entite active a change depuis sa derniere diffusion.
// Issue #517 : une alerte par charte de l'entite (charte historique sans fiche comprise).
$activeEntity = Session::getActiveEntity();
$outdatedCharters = [];
$followed = array_values(array_filter(
    Charter::forEntity($activeEntity),
    static fn (Charter $charter): bool => $charter->isConfigured($activeEntity)
));
// Issue #558 : nouvelle version de conditions particulières, proposée mais jamais envoyée d'office.
foreach ([...($followed !== [] ? $followed : [null]), ...Charter::termsForEntity($activeEntity)] as $charter) {
    $outdated = Campaign::isCurrentCharterUndistributed($activeEntity, $charter) ? count(Campaign::outdatedSignerIds($activeEntity, $charter)) : 0;
   if ($outdated > 0) {
      // Une partie des anciens signataires a pu quitter l'entité : même calcul que le lancement.
      try {
          $audience = Campaign::audienceMessage(Campaign::countPeopleToInvite(Campaign::resignInput($activeEntity, $charter?->getID() ?? 0)));
      } catch (\RuntimeException $e) {
          $audience = $e->getMessage();
      }
       $outdatedCharters[] = [
           'audience' => $audience,
           'id'       => $charter?->getID() ?? 0,
           'name'     => $charter !== null ? (string) $charter->fields['name'] : Charter::shortTypeName(1),
           'revision' => (string) ($charter?->fields['revision'] ?? ''),
           'signers'  => $outdated,
           'is_terms' => $charter?->isSpecificTerms() ?? false,
       ];
   }
}

TemplateRenderer::getInstance()->display('@assetsign/campaign_list.html.twig', [
    // Issue #670
    'office_ready' => \GlpiPlugin\Assetsign\FloorPlan::isEnabled((int) $activeEntity),
    'rows'       => $rows,
    'filters'        => $filters,
    'status_filters' => Campaign::getStatusFilters(),
    'managers'       => Campaign::getVisibleManagers(),
    'list_url'       => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.php',
    'outdated_charters' => $outdatedCharters,
    'versions_url'     => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/charterversions.php',
    'terms_versions_id' => Charter::listForConfig($activeEntity, true)[0]['id'] ?? 0,
    'active_entity'    => $activeEntity,
    'form_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.form.php',
    'can_create' => Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE),
]);

Html::footer();
