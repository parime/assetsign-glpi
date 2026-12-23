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

global $CFG_GLPI, $DB;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

Html::header(Campaign::getTypeName(2), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Campaign::class);
\GlpiPlugin\Assetsign\MenuSection::show(\GlpiPlugin\Assetsign\Campaign::class);

$rows = [];
foreach ($DB->request([
        'FROM'  => Campaign::getTable(),
        'WHERE' => getEntitiesRestrictCriteria(Campaign::getTable(), '', '', true),
        'ORDER' => 'date_creation DESC',
    ]) as $row
) {
    $campaign = new Campaign();
    $campaign->fields = $row;
    $rows[] = [
        'id'            => (int) $row['id'],
        'name'          => (string) $row['name'],
        'is_open'       => $campaign->isOpen(),
        'is_charter'    => $campaign->isCharter(),
        'is_on_demand'  => $campaign->isOnDemand(),
        'date_deadline' => $row['date_deadline'],
        'date_creation' => $row['date_creation'],
        'stats'         => $campaign->getStats(),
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
foreach ($followed !== [] ? $followed : [null] as $charter) {
    $outdated = Campaign::isCurrentCharterUndistributed($activeEntity, $charter) ? count(Campaign::outdatedSignerIds($activeEntity, $charter)) : 0;
    if ($outdated > 0) {
        $outdatedCharters[] = [
            'id'       => $charter?->getID() ?? 0,
            'name'     => $charter !== null ? (string) $charter->fields['name'] : Charter::getTypeName(1),
            'revision' => (string) ($charter?->fields['revision'] ?? ''),
            'signers'  => $outdated,
        ];
    }
}

TemplateRenderer::getInstance()->display('@assetsign/campaign_list.html.twig', [
    'rows'       => $rows,
    'outdated_charters' => $outdatedCharters,
    'versions_url'     => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/charterversions.php',
    'active_entity'    => $activeEntity,
    'form_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.form.php',
    'can_create' => Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE),
]);

Html::footer();
