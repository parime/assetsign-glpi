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
 * Donnees du test de controle d'acces de bout en bout (tests/security/access-matrix.sh), lance
 * par la CI dans une instance GLPI jetable.
 *
 * Deux entites A et B ; un profil « technicien » disposant de tous les droits du plugin mais
 * limite a l'entite A. Dans chaque entite : un ordinateur, une feuille d'attribution (avec jeton
 * de signature), une maintenance, un mouvement, un dossier de depart, une campagne et une
 * attestation, un gabarit, un kit, un accessoire, deux elements de liste de controle, un ticket.
 *
 * Usage (en www-data, depuis la racine GLPI) :
 *   php plugins/assetsign/tests/security/setup.php           cree les donnees, affiche les ids en JSON
 *   php plugins/assetsign/tests/security/setup.php snapshot  etat des objets de l'entite B que le
 *                                                            technicien ne doit jamais modifier
 *   php plugins/assetsign/tests/security/setup.php uploads   etat des fichiers televerses
 */

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Token;

$kernel = new \Glpi\Kernel\Kernel();
$kernel->boot();
Session::start();
if (!(new Auth())->login('glpi', 'glpi', false)) {
    fwrite(STDERR, "Connexion glpi/glpi impossible\n");
    exit(1);
}

global $DB;

const SECURITY_TEST_PASSWORD = 'Secrev#2026';

$entityId = static function (string $name): int {
    $entity = new Entity();
    if ($entity->getFromDBByCrit(['name' => $name, 'entities_id' => 0])) {
        return (int) $entity->getID();
    }
    return (int) $entity->add(['name' => $name, 'entities_id' => 0]);
};
$userId = static function (string $login, int $entity): int {
    $user = new User();
    if ($user->getFromDBbyName($login)) {
        return (int) $user->getID();
    }
    return (int) $user->add([
        'name' => $login, 'password' => SECURITY_TEST_PASSWORD, 'password2' => SECURITY_TEST_PASSWORD,
        'entities_id' => $entity, '_profiles_id' => 0,
    ]);
};
$insert = static function (string $table, array $row) use ($DB): int {
    $DB->insert($table, $row + ['date_creation' => date('Y-m-d H:i:s')]);
    return (int) $DB->insertId();
};

$a = $entityId('Securite A');
$b = $entityId('Securite B');

if (($argv[1] ?? '') === 'xss') {
    // Charge piegee ecrite dans chaque champ texte libre des objets de l'entite A (et dans le nom
    // de l'ordinateur et de l'utilisateur concernes) : tests/security/xss-check.sh verifie
    // qu'aucune page ne la restitue telle quelle. Usage : setup.php xss '<json du mode normal>'.
    $ids = json_decode((string) ($argv[2] ?? ''), true);
    if (!is_array($ids)) {
        fwrite(STDERR, "Usage : setup.php xss '<json du mode normal>'\n");
        exit(1);
    }
    $canary = "<svg/onload=alert('xss-canary')>";
    $set = static function (string $table, array $values, array $where) use ($DB): void {
        $DB->update('glpi_plugin_assetsign_' . $table, $values, $where);
    };
    $sheet = ['id' => $ids['assetsign_A']];
    $set('assetsigns', [
        'observations' => $canary, 'beneficiary_comment' => $canary, 'delegation_reason' => $canary,
        'external_beneficiary_name' => $canary, 'external_beneficiary_contact' => $canary, 'reference' => $canary,
    ], $sheet);
    // Issue #513 : nom saisi d'un arrivant ; issue #514 : service d'une personne qui detient du materiel.
    $set('assetsigns', ['external_beneficiary_name' => $canary], ['id' => $ids['newcomer_A']]);
    $DB->insert('glpi_groups', ['name' => $canary, 'completename' => $canary, 'entities_id' => 0, 'is_recursive' => 1]);
    $DB->update('glpi_users', ['groups_id' => (int) $DB->insertId()], ['id' => $ids['equipier_A']]);
    // Issue #370 : feuille jumelle d'une passation (encadre « Passation », noms des deux personnes).
    $peerId = $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $ids['a'], 'itemtype' => 'Computer', 'items_id' => $ids['computer_A'],
        'users_id' => $ids['partant_A'], 'type' => Assetsign::TYPE_RETURN, 'status' => Assetsign::STATUS_SENT,
        'transfer_peer_id' => $ids['assetsign_A'], 'reference' => $canary,
    ]);
    $set('assetsigns', ['transfer_peer_id' => $peerId], $sheet);
    $DB->insert('glpi_plugin_assetsign_assetsignitems', [
        'plugin_assetsign_assetsigns_id' => $ids['assetsign_A'], 'itemtype' => 'Monitor', 'items_id' => 0,
        'name' => $canary, 'serial' => $canary, 'otherserial' => $canary, 'model' => $canary,
        'type_label' => $canary, 'manufacturer' => $canary, 'return_comment' => $canary,
    ]);
    $DB->insert('glpi_plugin_assetsign_damagemarkers', [
        'plugin_assetsign_assetsigns_id' => $ids['assetsign_A'], 'view_index' => 0,
        'x_percent' => 10, 'y_percent' => 10, 'description' => $canary,
    ]);
    $DB->insert('glpi_plugin_assetsign_events', [
        'itemtype' => 'Computer', 'items_id' => $ids['computer_A'], 'entities_id' => $ids['a'],
        'event_type' => 1, 'users_id' => $ids['partant_A'], 'date' => date('Y-m-d H:i:s'),
        'snapshot_name' => $canary, 'snapshot_email' => $canary, 'snapshot_entity_name' => $canary,
        'comment' => $canary,
    ]);
    // Issue #657 : nom d'un lieu dessine sur un plan.
    $DB->update('glpi_locations', ['name' => $canary, 'completename' => $canary], ['id' => $ids['plan_office_A']]);
    // Deux lieux du meme parent ne peuvent pas porter le meme nom.
    $DB->update('glpi_locations', ['name' => $canary . ' 2', 'completename' => $canary . ' 2'], ['id' => $ids['plan_todo_A']]);
    // Issue #373 : matériel réservé et matériel prêté.
    $DB->update('glpi_computers', ['name' => $canary, 'serial' => $canary, 'otherserial' => $canary], ['id' => [$ids['loan_computer_A'], $ids['lent_computer_A']]]);
    // Issue #569 : personne de l'équipe du responsable (identité et matériel).
    $DB->update('glpi_users', ['realname' => $canary, 'firstname' => $canary, 'registration_number' => $canary], ['id' => $ids['equipier_A']]);
    $DB->update('glpi_computers', ['name' => $canary, 'serial' => $canary, 'otherserial' => $canary], ['users_id' => $ids['equipier_A']]);
    // Issue #636 : nom d'un groupe choisi pour la campagne.
    $DB->update('glpi_groups', ['name' => $canary, 'completename' => $canary], ['id' => $ids['group_A']]);
    $set('campaigns', [
        'name' => $canary,
        'people_scope' => (string) json_encode(['groups' => [$ids['group_A']], 'excluded_groups' => [$ids['group_A']]]),
    ], ['id' => $ids['campaign_A']]);
    // Issue #517 : nom, revision et texte d'une charte.
    $set('charters', ['name' => $canary, 'revision' => $canary, 'content' => $canary, 'users_id_manager' => $ids['equipier_A'], 'next_review_date' => date('Y-m-d')], ['id' => $ids['charter_A']]);
    // Issue #558 : conditions particulieres, et leur texte fige sur la fiche de A.
    $set('charters', ['name' => $canary, 'revision' => $canary, 'content' => $canary], ['id' => $ids['terms_A']]);
    $DB->delete('glpi_plugin_assetsign_sheetterms', ['plugin_assetsign_assetsigns_id' => $ids['assetsign_A']]);
    $DB->insert('glpi_plugin_assetsign_sheetterms', [
        'plugin_assetsign_assetsigns_id' => $ids['assetsign_A'], 'plugin_assetsign_charters_id' => $ids['terms_A'],
        'name' => $canary, 'revision' => $canary, 'revision_date' => date('Y-m-d'), 'content' => '<p>Conditions figees</p>' . $canary,
    ]);
    // Issue #553 : lien de signature sans compte GLPI, affiche sur la fiche de A.
    $DB->insert('glpi_plugin_assetsign_externalsignatures', [
        'entities_id' => $ids['a'], 'plugin_assetsign_assetsigns_id' => $ids['assetsign_A'], 'status' => 3,
        'token_hash' => hash('sha256', uniqid('', true)), 'signer_name' => $canary, 'signer_email' => $canary,
        'date_expiration' => date('Y-m-d H:i:s'),
    ]);
    // Issue #368 : campagne d'inventaire physique (nom, commentaire, code scanne inconnu).
    $set('physicalinventories', ['name' => $canary, 'comment' => $canary], ['id' => $ids['physicalinventory_A']]);
    $DB->insert('glpi_plugin_assetsign_physicalinventoryscans', [
        'physicalinventories_id' => $ids['physicalinventory_A'], 'code' => $canary, 'itemtype' => '', 'items_id' => 0,
        'users_id' => $ids['partant_A'], 'date_scan' => date('Y-m-d H:i:s'),
    ]);
    // Issue #570 : ligne supprimee, listee sous le rapport avec le nom de son auteur.
    $DB->insert('glpi_plugin_assetsign_physicalinventoryscans', [
        'physicalinventories_id' => $ids['physicalinventory_A'], 'code' => $canary, 'itemtype' => '', 'items_id' => 0,
        'users_id' => $ids['partant_A'], 'date_scan' => date('Y-m-d H:i:s'),
        'is_deleted' => 1, 'users_id_deleted' => $ids['partant_A'], 'date_deleted' => date('Y-m-d H:i:s'),
    ]);
    $set('attestations', ['origin' => 1, 'added_reason' => $canary, 'comment' => $canary, 'items' => json_encode([['name' => $canary]])], ['id' => $ids['attestation_A']]);
    // Issue #670 : réponse à une confirmation de bureau.
    $set('campaigns', ['name' => $canary], ['id' => $ids['campaign_office_A']]);
    // Issue #696 : responsables des deux campagnes de A, dont un au nom piégé.
    foreach (['campaign_A', 'campaign_office_A'] as $managed) {
        \GlpiPlugin\Assetsign\CampaignManagers::replace($ids[$managed], [$ids['partant_A'], $ids['equipier_A']], false);
    }
    $set('attestations', ['comment' => $canary, 'location_name' => $canary], ['id' => $ids['attestation_office_A']]);
    $set('maintenances', ['comment' => $canary], ['id' => $ids['maintenance_A']]);
    $set('movements', ['comment' => $canary], ['id' => $ids['movement_A']]);
    $set('wipeattestations', [
        'comment' => $canary, 'tool' => $canary, 'signer_name' => $canary, 'cancel_reason' => $canary, 'is_cancelled' => 1,
        'media' => json_encode([['label' => $canary, 'serial' => $canary, 'capacity' => $canary, 'encryption' => $canary, 'source' => 'manual']]),
    ], ['id' => $ids['wipe_A']]);
    // Issue #326 : chaine de possession (fiche et etape signee).
    $set('custodycases', [
        'reason' => $canary, 'condition_note' => $canary, 'seal_number' => $canary, 'name_holder' => $canary, 'storage' => $canary,
    ], ['id' => $ids['custody_A']]);
    $DB->insert('glpi_plugin_assetsign_custodyevents', [
        'plugin_assetsign_custodycases_id' => $ids['custody_A'], 'event_type' => 1, 'event_date' => date('Y-m-d H:i:s'),
        'name_from' => $canary, 'name_to' => $canary, 'storage' => $canary, 'comment' => $canary, 'pdf_hash' => $canary,
    ]);
    foreach (['templates', 'kits', 'accessories', 'checklistitems', 'maintenancechecklistitems'] as $table) {
        $set($table, ['name' => $canary, 'comment' => $canary], ['id' => $ids[$table . '_A']]);
    }
    // Issue #274 : code et revision du gabarit (en-tete de maitrise documentaire).
    $set('templates', ['doc_code' => $canary, 'doc_revision' => $canary], ['id' => $ids['templates_A']]);
    $set('configs', [
        'company_name' => $canary, 'sender_name' => $canary, 'preview_watermark_text' => $canary,
        'currency_symbol' => $canary, 'default_provider' => $canary,
        'reference_format' => $canary, 'reference_prefix' => $canary,
        'doc_header_enabled' => 1, 'doc_header_doc_type' => $canary,
    ], ['entities_id' => $ids['a']]);
    // Issue #523 : intitulé de l'entrée du bandeau de l'interface simplifiée (réglage global).
    \Config::setConfigurationValues(\GlpiPlugin\Assetsign\Compat\Http::CONFIG_CONTEXT, [
        \GlpiPlugin\Assetsign\HelpdeskMenu::CONFIG_KEY => $canary,
    ]);
    $DB->update('glpi_computers', ['name' => $canary, 'serial' => $canary], ['id' => $ids['computer_A']]);
    $DB->update('glpi_users', ['realname' => $canary, 'firstname' => $canary], ['id' => $ids['partant_A']]);
    // Issue #506 : fiche en attente du technicien (nom du technicien, preuve du beneficiaire).
    $DB->update('glpi_users', ['realname' => $canary, 'firstname' => $canary], ['id' => $ids['technician']]);
    $DB->insert('glpi_plugin_assetsign_signatures', [
        'plugin_assetsign_assetsigns_id' => $ids['techsign_A'], 'signer_name' => $canary, 'signer_email' => $canary,
        'ip_address' => '192.0.2.1', 'user_agent' => $canary, 'document_hash' => str_repeat('0', 64),
        'signed_at' => date('Y-m-d H:i:s'), 'witness_name' => $canary,
    ]);
    // Issue #554 : type, lieu et PC de la page « Quantites et stock ».
    $DB->update('glpi_computertypes', ['name' => $canary], ['id' => $ids['stock_type_A']]);
    $DB->update('glpi_locations', ['name' => $canary, 'completename' => $canary], ['name' => 'Lieu quantites stock A']);
    $DB->update('glpi_computers', ['name' => $canary, 'serial' => $canary], ['computertypes_id' => $ids['stock_type_A']]);
    // Issue #611 : profils de dotation, lieu et nom de la personne qui ont un profil.
    $set('equipmentprofiles', ['name' => $canary, 'comment' => $canary], ['id' => [$ids['equipment_user_A'], $ids['equipment_location_A']]]);
    $set('equipmentexemptions', ['justification' => $canary], ['id' => $ids['exemption_A']]);
    // Un nom de lieu est unique dans son entite : un mot de plus que le lieu ci-dessus.
    $DB->update('glpi_locations', ['name' => $canary . ' dotation', 'completename' => $canary . ' dotation'], ['id' => $ids['equipment_place_A']]);
    // Issue #673 : regroupement, son responsable et son materiel.
    $set('groupings', ['name' => $canary, 'completename' => $canary, 'comment' => $canary], ['id' => $ids['grouping_A']]);
    $DB->update('glpi_users', ['realname' => $canary, 'firstname' => $canary], ['id' => $ids['equipier_A']]);
    $DB->update('glpi_computers', ['name' => $canary, 'serial' => $canary], ['id' => $ids['grouping_pc_A']]);
    $DB->update('glpi_locations', ['name' => $canary . ' regroupement', 'completename' => $canary . ' regroupement'], ['id' => $ids['grouping_place_A']]);
    // Issue #270 : materiel et lieu du plan.
    $DB->update('glpi_locations', ['name' => $canary . ' plan', 'completename' => $canary . ' plan'], ['id' => $ids['plan_place_A']]);
    $DB->update('glpi_computers', ['name' => $canary, 'serial' => $canary], ['id' => $ids['plan_pc_A']]);
    // Issue #268 : badge et profil d'acces.
    $DB->update('glpi_assets_assets', ['name' => $canary, 'serial' => $canary], ['id' => $ids['badge_A']]);
    $DB->update('glpi_plugin_assetsign_accessprofiles', ['name' => $canary], ['id' => $ids['access_profile_A']]);
    // Issue #507 : personne au compte desactive et PC a recuperer (vue « Materiel a recuperer »).
    $DB->update('glpi_users', ['realname' => $canary, 'firstname' => $canary], ['id' => $ids['inactif_A']]);
    $DB->update('glpi_computers', ['name' => $canary], ['id' => $ids['recovery_pc_A']]);
    // Le beneficiaire doit pouvoir se connecter (page de signature, « Mon materiel ») : profil
    // natif Self-Service dans son entite.
    $selfService = new Profile();
    if ($selfService->getFromDBByCrit(['name' => 'Self-Service'])) {
        $DB->delete('glpi_profiles_users', ['users_id' => $ids['partant_A']]);
        $DB->insert('glpi_profiles_users', [
            'users_id' => $ids['partant_A'], 'profiles_id' => $selfService->getID(), 'entities_id' => $ids['a'],
            'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
        ]);
        $DB->update('glpi_users', ['profiles_id' => $selfService->getID()], ['id' => $ids['partant_A']]);
    }
    echo "ok\n";
    exit(0);
}

if (($argv[1] ?? '') === 'snapshot') {
    // Objets de l'entite B : aucun ne doit changer quand le technicien de A tente d'agir dessus.
    $computerB = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_computers', 'WHERE' => ['name' => 'PC securite B'], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'] ?? 0);
    $snapshot = [
        'computer_B.users_id' => (int) ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_computers', 'WHERE' => ['id' => $computerB]])->current()['users_id'] ?? -1),
    ];
    foreach (['assetsigns', 'maintenances', 'movements', 'wipeattestations', 'custodycases', 'residualvalues', 'environmentaldatas', 'events'] as $table) {
        $snapshot[$table . '(computer_B)'] = countElementsInTable('glpi_plugin_assetsign_' . $table, ['itemtype' => 'Computer', 'items_id' => $computerB]);
    }
    foreach ($DB->request(['FROM' => 'glpi_plugin_assetsign_assetsigns', 'WHERE' => ['itemtype' => 'Computer', 'items_id' => $computerB]]) as $row) {
        $snapshot['assetsign_B.status'] = (int) $row['status'];
        // Issue #553 : aucun lien de signature sans compte GLPI cree sur la fiche de B.
        $snapshot['assetsign_B.external'] = countElementsInTable('glpi_plugin_assetsign_externalsignatures', ['plugin_assetsign_assetsigns_id' => $row['id']]);
        $snapshot['assetsign_B.markers'] = countElementsInTable('glpi_plugin_assetsign_damagemarkers', ['plugin_assetsign_assetsigns_id' => $row['id']]);
        $snapshot['assetsign_B.photos'] = countElementsInTable('glpi_plugin_assetsign_conditionphotos', ['plugin_assetsign_assetsigns_id' => $row['id']]);
        // Issue #276 : version papier (impression tracee, scan joint).
        $snapshot['assetsign_B.paper'] = (string) ($row['paper_printed_at'] ?? '') . '/' . (int) ($row['document_id_paper_scan'] ?? 0);
    }
    // Issue #506 : fiche de B en attente de son technicien (personne ne doit pouvoir la signer depuis
    // A, ni un autre compte que son technicien, ni la reattribuer ou l'annuler).
    $techsignB = $DB->request(['FROM' => 'glpi_plugin_assetsign_assetsigns', 'WHERE' => [
        'entities_id' => $b, 'status' => [Assetsign::STATUS_AWAITING_TECHNICIAN, Assetsign::STATUS_SIGNED, Assetsign::STATUS_CANCELLED], 'technician_signature_required' => 1,
    ], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
    $snapshot['techsign_B'] = (int) ($techsignB['status'] ?? -1) . '/' . (int) ($techsignB['users_id_tech'] ?? -1) . '/' . (int) ($techsignB['document_id_techsigned'] ?? -1)
        . '/' . countElementsInTable('glpi_plugin_assetsign_signatures', ['plugin_assetsign_assetsigns_id' => (int) ($techsignB['id'] ?? 0)]);
    // Issue #326 : etapes des chaines de possession de l'entite B (aucune ne doit s'ajouter).
    $snapshot['custodyevents_B'] = countElementsInTable('glpi_plugin_assetsign_custodyevents', [
        'plugin_assetsign_custodycases_id' => array_merge([0], array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_plugin_assetsign_custodycases', 'WHERE' => ['entities_id' => $b]])), 'id')),
    ]);
    // Issue #221 : dossiers d'arrivee et tickets de l'entite B.
    $snapshot['arrivals_B'] = countElementsInTable('glpi_plugin_assetsign_arrivals', ['entities_id' => $b]);
    // Issue #507 : dossiers de depart de l'entite B (bouton « Preparer le depart » de la vue
    // « Materiel a recuperer » : aucun ne doit etre cree par le technicien de A).
    $snapshot['departures_B'] = countElementsInTable('glpi_plugin_assetsign_departures', ['entities_id' => $b]);
    $snapshot['tickets_B'] = countElementsInTable('glpi_tickets', ['entities_id' => $b]);
    // Issue #536 : comptes rendus d'intervention des tickets de l'entite B.
    $snapshot['interventionreports_B'] = countElementsInTable('glpi_plugin_assetsign_assetsigns', ['entities_id' => $b, 'type' => 6]);
    // Issue #368 : scans des campagnes d'inventaire physique de l'entite B.
    $snapshot['physicalinventoryscans_B'] = countElementsInTable('glpi_plugin_assetsign_physicalinventoryscans', [
        'physicalinventories_id' => array_merge([0], array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_plugin_assetsign_physicalinventories', 'WHERE' => ['entities_id' => $b]])), 'id')),
    ]);
    // Issue #709 : campagnes d'inventaire de B, ni renommees ni supprimees.
    $snapshot['physicalinventories_B'] = array_column(iterator_to_array($DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_plugin_assetsign_physicalinventories', 'WHERE' => ['entities_id' => $b], 'ORDER' => 'id']), false), 'name');
    // Issue #570 : aucune ligne de B marquee supprimee, aucun scan rattache au lieu de B par le technicien de A.
    $snapshot['physicalinventoryscans_B.deleted'] = countElementsInTable('glpi_plugin_assetsign_physicalinventoryscans', ['is_deleted' => 1]);
    $snapshot['physicalinventoryscans.hors_campagne'] = countElementsInTable('glpi_plugin_assetsign_physicalinventoryscans', ['code' => 'securite-lieu-b']);
    // Issue #517 : chartes et attestations de l'entite B (aucune modification, aucune signature).
    $snapshot['charters_B'] = hash('sha256', (string) json_encode(iterator_to_array($DB->request(['FROM' => 'glpi_plugin_assetsign_charters', 'WHERE' => ['entities_id' => $b]]))));
    $snapshot['attestations_B'] = countElementsInTable('glpi_plugin_assetsign_attestations', ['entities_id' => $b]);
    // Issue #587 : personne de B ignoree.
    $snapshot['attestations_B.status'] = array_column(iterator_to_array($DB->request(['SELECT' => ['status'], 'FROM' => 'glpi_plugin_assetsign_attestations', 'WHERE' => ['entities_id' => $b], 'ORDER' => 'id']), false), 'status');
    // Issue #670 : lieu de la personne de B, qu'aucune correction ne doit changer.
    $snapshot['users_B.locations_id'] = array_column(iterator_to_array($DB->request(['SELECT' => ['locations_id'], 'FROM' => 'glpi_users', 'WHERE' => ['name' => 'securite-partant-b']]), false), 'locations_id');
    // Issue #373 : fiches de prêt et affectations du matériel réservé de B.
    $snapshot['loans_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['id', 'status', 'loan_until'], 'FROM' => 'glpi_plugin_assetsign_assetsigns', 'WHERE' => ['entities_id' => $b, 'NOT' => ['loan_until' => null]], 'ORDER' => 'id'])));
    $snapshot['loan_computers_B'] = array_column(iterator_to_array($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_computers', 'WHERE' => ['name' => 'PC securite B reserve'], 'ORDER' => 'id']), false), 'users_id');
    // Issue #513 : fiche d'un arrivant de B, ni rattachee ni annulee.
    $snapshot['newcomers_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['id', 'status', 'users_id', 'external_beneficiary_name'], 'FROM' => 'glpi_plugin_assetsign_assetsigns', 'WHERE' => ['entities_id' => $b, 'beneficiary_type' => Assetsign::BENEFICIARY_NEWCOMER], 'ORDER' => 'id'])));
    $snapshot['config_B'] = hash('sha256', (string) json_encode(iterator_to_array($DB->request(['FROM' => 'glpi_plugin_assetsign_configs', 'WHERE' => ['entities_id' => $b]]))));
    // Issue #573 : campagnes de B intactes (ni supprimees, ni cloturees, ni changees de responsable) ;
    // celle de A reste ouverte : son responsable ne peut pas la cloturer avant l'echeance.
    $snapshot['campaigns_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['id', 'name', 'status'], 'FROM' => 'glpi_plugin_assetsign_campaigns', 'WHERE' => ['entities_id' => $b], 'ORDER' => 'id'])));
    $snapshot['campaignmanagers_B'] = \GlpiPlugin\Assetsign\CampaignManagers::ofAll(array_map('intval', array_column($snapshot['campaigns_B'], 'id')));
    $snapshot['campaigns_A.status'] = array_column(iterator_to_array($DB->request(['SELECT' => ['status'], 'FROM' => 'glpi_plugin_assetsign_campaigns', 'WHERE' => ['entities_id' => $a], 'ORDER' => 'id']), false), 'status');
    // Issue #554 : seuils de stock bas de l'entite B.
    $snapshot['stockthresholds_B'] = hash('sha256', (string) json_encode(iterator_to_array($DB->request(['FROM' => 'glpi_plugin_assetsign_stockthresholds', 'WHERE' => ['entities_id' => $b]]))));
    // Issue #611 : profils de dotation de B et choix faits pour ses personnes et ses lieux.
    $snapshot['equipmentprofiles_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['id', 'name', 'item_lines', 'is_active'], 'FROM' => 'glpi_plugin_assetsign_equipmentprofiles', 'WHERE' => ['entities_id' => $b], 'ORDER' => 'id'])));
    $snapshot['equipmentallocations_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['itemtype', 'items_id'], 'FROM' => 'glpi_plugin_assetsign_equipmentallocations', 'WHERE' => ['plugin_assetsign_equipmentprofiles_id' => array_merge([0], array_column($snapshot['equipmentprofiles_B'], 'id'))], 'ORDER' => 'id'])));
    // Issue #652 : dérogations aux profils de B.
    $snapshot['equipmentexemptions_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['itemtype', 'items_id', 'justification', 'date_revoked'], 'FROM' => 'glpi_plugin_assetsign_equipmentexemptions', 'WHERE' => ['plugin_assetsign_equipmentprofiles_id' => array_merge([0], array_column($snapshot['equipmentprofiles_B'], 'id'))], 'ORDER' => 'id'])));
    // Issue #270 : plan et positions de B.
    $snapshot['floorplans_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['id', 'documents_id', 'sha256', 'show_noncompliant', 'show_without_allocation', 'show_groupings'], 'FROM' => 'glpi_plugin_assetsign_floorplans', 'WHERE' => ['locations_id' => array_merge([0], array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_locations', 'WHERE' => ['entities_id' => $b]]), false), 'id'))], 'ORDER' => 'id'])));
    $snapshot['floorplanitems_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['itemtype', 'items_id', 'pos_x', 'pos_y'], 'FROM' => 'glpi_plugin_assetsign_floorplanitems', 'WHERE' => ['plugin_assetsign_floorplans_id' => array_merge([0], array_column($snapshot['floorplans_B'], 'id'))], 'ORDER' => 'id'])));
    // Issue #657 : contours des lieux de B.
    $snapshot['floorplanoutlines_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['locations_id', 'points'], 'FROM' => 'glpi_plugin_assetsign_floorplanoutlines', 'WHERE' => ['locations_id' => array_merge([0], array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_locations', 'WHERE' => ['entities_id' => $b]]), false), 'id'))], 'ORDER' => 'id'])));
    // Issue #268 : accès et retraits des badges de B.
    foreach (['badgeaccesses' => ['items_id', 'name', 'date_end', 'plugin_assetsign_badgeremovals_id'], 'badgeremovals' => ['items_id', 'reason', 'date_removed']] as $table => $columns) {
        $snapshot[$table . '_B'] = array_values(iterator_to_array($DB->request(['SELECT' => $columns, 'FROM' => 'glpi_plugin_assetsign_' . $table, 'WHERE' => ['items_id' => array_merge([0], array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_assets_assets', 'WHERE' => ['entities_id' => $b]]), false), 'id'))], 'ORDER' => 'id'])));
    }
    // Issue #456 : entite des tickets de signalement de A, que le technicien de A tente de regler
    // sur B (refuse : B n'est pas dans ses entites).
    // Issue #673 : regroupements de B, et tous les choix (aucun envoi refuse ne doit en changer un).
    $snapshot['groupings_B'] = array_values(iterator_to_array($DB->request(['SELECT' => ['id', 'name', 'comment', 'users_id'], 'FROM' => 'glpi_plugin_assetsign_groupings', 'WHERE' => ['entities_id' => $b], 'ORDER' => 'id'])));
    $snapshot['groupingallocations'] = array_values(iterator_to_array($DB->request(['SELECT' => ['itemtype', 'items_id', 'plugin_assetsign_groupings_id'], 'FROM' => 'glpi_plugin_assetsign_groupingallocations', 'ORDER' => 'id'])));
    $snapshot['config_A.report_ticket_entity'] = (int) ($DB->request(['SELECT' => ['report_ticket_entity'], 'FROM' => 'glpi_plugin_assetsign_configs', 'WHERE' => ['entities_id' => $a]])->current()['report_ticket_entity'] ?? -1);
    ksort($snapshot);
    echo json_encode($snapshot), "\n";
    exit(0);
}

if (($argv[1] ?? '') === 'uploads') {
    // Etat des fichiers televerses (tests/security/upload-check.sh) : nombre de Documents, ceux dont
    // le fichier stocke porte une extension executable, logo de l'entite racine, documents joints
    // aux mouvements.
    $executable = 0;
    foreach ($DB->request(['SELECT' => ['filename', 'filepath'], 'FROM' => 'glpi_documents']) as $row) {
        $executable += (int) preg_match('/\.(php\d?|phtml|phar|pht|phps|cgi|pl|sh)$/i', $row['filename'] . ' ' . $row['filepath']);
    }
    echo json_encode([
        'documents'      => countElementsInTable('glpi_documents'),
        'executable'     => $executable,
        'logo'           => (int) ($DB->request(['SELECT' => ['logo_documents_id'], 'FROM' => 'glpi_plugin_assetsign_configs', 'WHERE' => ['entities_id' => 0]])->current()['logo_documents_id'] ?? 0),
        'movement_links' => countElementsInTable('glpi_documents_items', ['itemtype' => \GlpiPlugin\Assetsign\Movement::class]),
        // Issue #276 : feuilles signees sur papier (scan joint).
        'paper_signed'   => countElementsInTable('glpi_plugin_assetsign_assetsigns', ['status' => Assetsign::STATUS_SIGNED_ON_PAPER]),
        // Issue #369 : photos de l'etat des lieux, et photos dont le fichier stocke contient encore
        // la charge d'un fichier piege.
        'photos'         => countElementsInTable('glpi_plugin_assetsign_conditionphotos'),
        'photo_payload'  => (static function () use ($DB): int {
            $found = 0;
            foreach ($DB->request(['SELECT' => ['glpi_documents.filepath'], 'FROM' => 'glpi_plugin_assetsign_conditionphotos',
                'INNER JOIN' => ['glpi_documents' => ['FKEY' => ['glpi_plugin_assetsign_conditionphotos' => 'documents_id', 'glpi_documents' => 'id']]]]) as $row) {
                $found += (int) str_contains((string) @file_get_contents(GLPI_DOC_DIR . '/' . $row['filepath']), 'UPLOAD-EXECUTE');
            }
            return $found;
        })(),
    ]), "\n";
    exit(0);
}

$profile = new Profile();
if (!$profile->getFromDBByCrit(['name' => 'Securite - technicien entite A'])) {
    $profile->add(['name' => 'Securite - technicien entite A', 'interface' => 'central']);
}
$profileId = (int) $profile->getID();
// Issue #645 : onglets des tickets et des équipements.
$tabRights = [
    'plugin_assetsign_tab_ticket_handover', 'plugin_assetsign_tab_ticket_preparation', 'plugin_assetsign_tab_ticket_custody',
    'plugin_assetsign_tab_asset_assetsign', 'plugin_assetsign_tab_asset_maintenance', 'plugin_assetsign_tab_asset_passport',
    'plugin_assetsign_tab_asset_movement', 'plugin_assetsign_tab_asset_wipe', 'plugin_assetsign_tab_asset_custody',
];
ProfileRight::updateProfileRights($profileId, array_fill_keys($tabRights, READ) + [
    'plugin_assetsign_assetsign'   => ALLSTANDARDRIGHT,
    'plugin_assetsign_maintenance' => ALLSTANDARDRIGHT,
    'plugin_assetsign_custody'     => ALLSTANDARDRIGHT,
    'plugin_assetsign_intervention' => ALLSTANDARDRIGHT,
    'plugin_assetsign_template'    => ALLSTANDARDRIGHT,
    'plugin_assetsign_config'      => ALLSTANDARDRIGHT,
    'plugin_assetsign_charter'     => ALLSTANDARDRIGHT,
    'plugin_assetsign_exemption'   => CREATE,
    'plugin_assetsign_inventory'   => ALLSTANDARDRIGHT,
    'dropdown'                     => ALLSTANDARDRIGHT,
    'computer'                     => ALLSTANDARDRIGHT,
    'ticket'                       => ALLSTANDARDRIGHT | Ticket::READALL,
    'user'                         => READ,
    // Issue #611 : dotation d'un lieu.
    'location'                     => ALLSTANDARDRIGHT,
    // Issue #374 : fins de garantie du calendrier des echeances (gestion financiere du materiel).
    'infocom'                      => READ,
    // Issue #373 : réservations de GLPI (fiche de prêt au retrait).
    'reservation'                  => ALLSTANDARDRIGHT | ReservationItem::RESERVEANITEM,
    'config'                       => 0,
    'entity'                       => 0,
]);

$technician = $userId('securite-tech', $a);
$DB->delete('glpi_profiles_users', ['users_id' => $technician]);
$DB->insert('glpi_profiles_users', [
    'users_id' => $technician, 'profiles_id' => $profileId, 'entities_id' => $a,
    'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
]);
$DB->update('glpi_users', ['profiles_id' => $profileId, 'entities_id' => $a], ['id' => $technician]);

// Issue #590 : compte qui a tous les droits du plugin sauf celui des chartes (access-matrix.sh).
$noCharter = new Profile();
if (!$noCharter->getFromDBByCrit(['name' => 'Securite - sans chartes'])) {
    $noCharter->add(['name' => 'Securite - sans chartes', 'interface' => 'central']);
}
ProfileRight::updateProfileRights((int) $noCharter->getID(), [
    'plugin_assetsign_assetsign' => ALLSTANDARDRIGHT,
    'plugin_assetsign_config'    => ALLSTANDARDRIGHT,
    'plugin_assetsign_charter'   => 0,
]);
$withoutCharter = $userId('securite-sans-charte', $a);
$DB->delete('glpi_profiles_users', ['users_id' => $withoutCharter]);
$DB->insert('glpi_profiles_users', [
    'users_id' => $withoutCharter, 'profiles_id' => (int) $noCharter->getID(), 'entities_id' => $a,
    'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
]);
$DB->update('glpi_users', ['profiles_id' => (int) $noCharter->getID(), 'entities_id' => $a], ['id' => $withoutCharter]);

// Issue #645 : compte qui a toutes les fonctions du plugin mais aucun onglet sur les tickets et les équipements.
$noTabs = new Profile();
if (!$noTabs->getFromDBByCrit(['name' => 'Securite - sans onglets'])) {
    $noTabs->add(['name' => 'Securite - sans onglets', 'interface' => 'central']);
}
ProfileRight::updateProfileRights((int) $noTabs->getID(), array_fill_keys($tabRights, 0) + [
    'plugin_assetsign_assetsign'    => ALLSTANDARDRIGHT,
    'plugin_assetsign_maintenance'  => ALLSTANDARDRIGHT,
    'plugin_assetsign_custody'      => ALLSTANDARDRIGHT,
    'plugin_assetsign_intervention' => CREATE | UPDATE,
    // Issue #652 : lit les dotations des lieux, sans pouvoir accorder de dérogation.
    'plugin_assetsign_exemption'    => 0,
    'location'                      => READ,
    'computer'                      => ALLSTANDARDRIGHT,
    'ticket'                        => ALLSTANDARDRIGHT | Ticket::READALL,
]);
$withoutTabs = $userId('securite-sans-onglets', $a);
$DB->delete('glpi_profiles_users', ['users_id' => $withoutTabs]);
$DB->insert('glpi_profiles_users', [
    'users_id' => $withoutTabs, 'profiles_id' => (int) $noTabs->getID(), 'entities_id' => $a,
    'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
]);
$DB->update('glpi_users', ['profiles_id' => (int) $noTabs->getID(), 'entities_id' => $a], ['id' => $withoutTabs]);

$ids = ['a' => $a, 'b' => $b, 'technician' => $technician];
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    // Etat de configuration connu a chaque execution (le test d'ecriture du super-admin sur
    // front/config.php le modifie) : l'etiquette QR doit etre disponible dans les deux entites.
    \GlpiPlugin\Assetsign\Config::upsertForEntity($entity, ['enable_qr_label' => 1, 'enable_passport' => 1, 'enable_movements' => 1, 'enable_team_space' => 1, 'enable_reserved_loans' => 1]);
    $leaving = $userId('securite-partant-' . strtolower($suffix), $entity);
    $ids['partant_' . $suffix] = $leaving;

    $computer = new Computer();
    $ids['computer_' . $suffix] = (int) $computer->add(['name' => 'PC securite ' . $suffix, 'entities_id' => $entity]);

    // Issue #373 : matériel réservé à remettre, et prêt en retard dont la restitution est proposée.
    $loanComputer = (int) $computer->add(['name' => 'PC securite ' . $suffix . ' reserve', 'entities_id' => $entity]);
    $ids['loan_computer_' . $suffix] = $loanComputer;
    $ids['reservation_' . $suffix] = (int) (new Reservation())->add([
        'reservationitems_id' => (int) (new ReservationItem())->add(['itemtype' => 'Computer', 'items_id' => $loanComputer, 'entities_id' => $entity, 'is_active' => 1]),
        'begin' => date('Y-m-d H:i:s', time() - 3600), 'end' => date('Y-m-d H:i:s', time() + 3 * 86400),
        'users_id' => $leaving, 'comment' => '', '_disablenotif' => true,
    ]);
    $lentComputer = (int) $computer->add(['name' => 'PC securite ' . $suffix . ' prete', 'entities_id' => $entity]);
    $ids['lent_computer_' . $suffix] = $lentComputer;
    $DB->update('glpi_computers', ['users_id' => $leaving], ['id' => $lentComputer]);
    $ids['loan_sheet_' . $suffix] = $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $lentComputer, 'users_id' => $leaving,
        'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_SIGNED, 'loan_until' => date('Y-m-d', time() - 2 * 86400),
        'loan_tickets_id' => 0,
    ]);
    $DB->insert('glpi_plugin_assetsign_reservedloans', [
        'reservations_id' => 900000000 + $ids['loan_sheet_' . $suffix], 'plugin_assetsign_assetsigns_id' => $ids['loan_sheet_' . $suffix],
    ]);

    $sheet = new Assetsign();
    $ids['assetsign_' . $suffix] = (int) $sheet->add([
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $ids['computer_' . $suffix],
        'users_id' => $leaving, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_SENT,
    ]);
    $sheet->getFromDB($ids['assetsign_' . $suffix]);
    $ids['token_' . $suffix] = Token::createForAssetsign($sheet, 30);
    // Issue #369 : photo de l'etat des lieux de la feuille (sans fichier : seul l'acces est teste).
    $ids['photo_' . $suffix] = $insert('glpi_plugin_assetsign_conditionphotos', [
        'plugin_assetsign_assetsigns_id' => $ids['assetsign_' . $suffix], 'documents_id' => 0, 'sha256' => str_repeat('0', 64),
    ]);

    $ids['maintenance_' . $suffix] = $insert('glpi_plugin_assetsign_maintenances', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $ids['computer_' . $suffix],
    ]);
    $ids['movement_' . $suffix] = $insert('glpi_plugin_assetsign_movements', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $ids['computer_' . $suffix],
    ]);
    // Issue #371 : fiche signee sans PDF (anomalie du controle d'integrite), sur un PC distinct
    // pour ne pas fausser l'etat de assetsign_B dans l'instantane.
    $proofComputer = (int) $computer->add(['name' => 'PC securite ' . $suffix . ' preuve', 'entities_id' => $entity]);
    $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $proofComputer,
        'users_id' => $leaving, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_SIGNED,
    ]);
    // Issue #506 : fiche signee par le beneficiaire, en attente de la signature de son technicien
    // (le technicien de l'entite A), sur un PC distinct pour ne pas fausser l'etat de assetsign_B.
    $techsignComputer = (int) $computer->add(['name' => 'PC securite ' . $suffix . ' technicien', 'entities_id' => $entity]);
    $ids['techsign_' . $suffix] = $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $techsignComputer,
        'users_id' => $leaving, 'users_id_tech' => $technician, 'type' => Assetsign::TYPE_HANDOVER,
        'status' => Assetsign::STATUS_AWAITING_TECHNICIAN, 'technician_signature_required' => 1,
        'technician_pending_images' => '{"beneficiary":"data:image/png;base64,AA=="}',
    ]);
    // Issue #322 : attestation d'effacement des donnees.
    $ids['wipe_' . $suffix] = $insert('glpi_plugin_assetsign_wipeattestations', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $ids['computer_' . $suffix],
        'method' => 'overwrite', 'date_wipe' => date('Y-m-d H:i:s'), 'media' => '[]',
    ]);
    // Issue #326 : chaine de possession ouverte.
    $ids['custody_' . $suffix] = $insert('glpi_plugin_assetsign_custodycases', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $ids['computer_' . $suffix],
        'reason' => 'Saisie securite ' . $suffix, 'seal_number' => 'Scelle securite ' . $suffix, 'date_seized' => date('Y-m-d H:i:s'),
        'users_id_holder' => $leaving, 'name_holder' => 'Detenteur securite ' . $suffix,
    ]);
    $ids['departure_' . $suffix] = $insert('glpi_plugin_assetsign_departures', [
        'entities_id' => $entity, 'users_id' => $leaving, 'status' => 1, 'trigger_type' => 1,
    ]);
    // Issue #636 : groupe propre a l'entite, a choisir (ou non) pour une campagne.
    $ids['group_' . $suffix] = $insert('glpi_groups', [
        'entities_id' => $entity, 'is_recursive' => 0, 'name' => 'Groupe securite ' . $suffix, 'completename' => 'Groupe securite ' . $suffix, 'level' => 1,
    ]);
    $ids['campaign_' . $suffix] = $insert('glpi_plugin_assetsign_campaigns', [
        'entities_id' => $entity, 'name' => 'Campagne securite ' . $suffix,
    ]);
    // Issue #573 : le technicien (habilite sur A seulement) est nomme responsable des deux.
    \GlpiPlugin\Assetsign\CampaignManagers::replace($ids['campaign_' . $suffix], [$technician], false);
    // Issue #517 : charte informatique propre a l'entite (sans les sous-entites).
    $ids['charter_' . $suffix] = $insert('glpi_plugin_assetsign_charters', [
        'entities_id' => $entity, 'is_recursive' => 0, 'is_active' => 1, 'name' => 'Charte securite ' . $suffix,
        'content' => '<p>Charte securite ' . $suffix . '</p>', 'revision' => '1', 'revision_date' => date('Y-m-d'),
        // Issue #605 : tous les utilisateurs actifs doivent la signer.
        'signer_scope' => 1,
    ]);
    // Issue #558 : conditions particulieres des ordinateurs, propres a l'entite.
    $ids['terms_' . $suffix] = $insert('glpi_plugin_assetsign_charters', [
        'entities_id' => $entity, 'is_recursive' => 0, 'is_active' => 1, 'name' => 'Conditions securite ' . $suffix,
        'target_itemtype' => 'Computer', 'target_types_id' => 0,
        'content' => '<p>Conditions securite ' . $suffix . '</p>', 'revision' => '1', 'revision_date' => date('Y-m-d'),
    ]);
    // Issue #368 : campagne d'inventaire physique (lieu de l'entite), PC de l'entite scanne.
    $location = new Location();
    $locationId = (int) ($location->getFromDBByCrit(['name' => 'Salle securite ' . $suffix, 'entities_id' => $entity])
        ? $location->getID()
        : $location->add(['name' => 'Salle securite ' . $suffix, 'entities_id' => $entity]));
    $ids['physicalinventory_' . $suffix] = $insert('glpi_plugin_assetsign_physicalinventories', [
        'entities_id' => $entity, 'name' => 'Inventaire securite ' . $suffix, 'locations_id' => $locationId, 'users_id' => $leaving,
    ]);
    $ids['location_' . $suffix] = $locationId;
    $DB->insert('glpi_plugin_assetsign_physicalinventoryscans', [
        'physicalinventories_id' => $ids['physicalinventory_' . $suffix], 'code' => 'SN-SECURITE-' . $suffix,
        'itemtype' => 'Computer', 'items_id' => $ids['computer_' . $suffix], 'users_id' => $leaving, 'date_scan' => date('Y-m-d H:i:s'),
    ]);
    $ids['physicalinventoryscan_' . $suffix] = (int) $DB->insertId();
    $ids['attestation_' . $suffix] = $insert('glpi_plugin_assetsign_attestations', [
        'entities_id' => $entity, 'users_id' => $leaving, 'plugin_assetsign_campaigns_id' => $ids['campaign_' . $suffix],
    ]);
    foreach (['templates', 'kits', 'accessories', 'checklistitems', 'maintenancechecklistitems'] as $table) {
        $ids[$table . '_' . $suffix] = $insert('glpi_plugin_assetsign_' . $table, [
            'entities_id' => $entity, 'is_recursive' => 0, 'name' => ucfirst($table) . ' securite ' . $suffix,
        ]);
    }
    $ticket = new Ticket();
    $ids['ticket_' . $suffix] = (int) $ticket->add([
        'name' => 'Ticket securite ' . $suffix, 'content' => 'Test de controle d acces', 'entities_id' => $entity,
    ]);
}

// Issue #522 : personne habilitee dans A (profil Self-Service) dont l'entite par defaut est restee
// la racine (import LDAP sans regle d'entite) : le technicien de A doit pouvoir preparer son arrivee
// et son depart, le dossier etant cree dans A.
$ids['racine_A'] = $userId('securite-arrivant-racine-a', 0);
$DB->update('glpi_users', ['entities_id' => 0], ['id' => $ids['racine_A']]);
$DB->delete('glpi_profiles_users', ['users_id' => $ids['racine_A']]);
$selfServiceProfile = new Profile();
if ($selfServiceProfile->getFromDBByCrit(['name' => 'Self-Service'])) {
    $DB->insert('glpi_profiles_users', [
        'users_id' => $ids['racine_A'], 'profiles_id' => $selfServiceProfile->getID(), 'entities_id' => $a,
        'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
    ]);
}

// Issue #507 : dans chaque entite, une personne au compte desactive (profil Self-Service dans son
// entite) qui detient encore un PC : vue « Materiel a recuperer » (front/recovery.php). Affectation
// directe en base, sans fiche d'attribution.
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $inactive = $userId('securite-inactif-' . strtolower($suffix), $entity);
    $DB->update('glpi_users', ['is_active' => 1, 'entities_id' => $entity], ['id' => $inactive]);
    $DB->delete('glpi_profiles_users', ['users_id' => $inactive]);
    if ($selfServiceProfile->getID() > 0) {
        $DB->insert('glpi_profiles_users', [
            'users_id' => $inactive, 'profiles_id' => $selfServiceProfile->getID(), 'entities_id' => $entity,
            'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
        ]);
    }
    $DB->update('glpi_users', ['is_active' => 0], ['id' => $inactive]);
    $recoveryPc = (int) (new Computer())->add(['name' => 'PC a recuperer securite ' . $suffix, 'entities_id' => $entity]);
    $DB->update('glpi_computers', ['users_id' => $inactive], ['id' => $recoveryPc]);
    $ids['inactif_' . $suffix] = $inactive;
    $ids['recovery_pc_' . $suffix] = $recoveryPc;
}

// Issue #374 : echeances du mois en cours dans chaque entite, pour le calendrier
// (front/deadline.php) : la campagne de l'entite se termine aujourd'hui, un pret est a rendre
// aujourd'hui, un depart ouvert est date d'aujourd'hui et une garantie se termine ce mois-ci. Le
// pret porte sur un PC distinct (pas sur computer_B, suivi par l'instantane) et sa feuille est
// terminee sans signature (hors du controle d'integrite).
$today = date('Y-m-d');
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $DB->update('glpi_plugin_assetsign_campaigns', ['date_deadline' => $today, 'status' => 0], ['id' => $ids['campaign_' . $suffix]]);
    $loanPc = (int) (new Computer())->add(['name' => 'PC pret echeance securite ' . $suffix, 'entities_id' => $entity]);
    $DB->update('glpi_computers', ['users_id' => $ids['partant_' . $suffix]], ['id' => $loanPc]);
    $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $loanPc, 'users_id' => $ids['partant_' . $suffix],
        'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_COMPLETED_NO_SIGNATURE, 'loan_until' => $today,
    ]);
    // Un seul depart ouvert par personne (Departure::findOpenFor()) : la CI lance ce script plusieurs
    // fois, le depart ouvert existant est repris.
    $open = $DB->request([
        'SELECT' => ['id'], 'FROM' => 'glpi_plugin_assetsign_departures',
        'WHERE'  => ['users_id' => $ids['partant_' . $suffix], 'status' => 0],
    ])->current();
    if ($open !== null) {
        $DB->update('glpi_plugin_assetsign_departures', ['date_departure' => $today], ['id' => (int) $open['id']]);
        $ids['deadline_departure_' . $suffix] = (int) $open['id'];
    } else {
        $ids['deadline_departure_' . $suffix] = $insert('glpi_plugin_assetsign_departures', [
            'entities_id' => $entity, 'users_id' => $ids['partant_' . $suffix], 'status' => 0, 'trigger_type' => 0, 'date_departure' => $today,
        ]);
    }
    $warrantyPc = (int) (new Computer())->add(['name' => 'PC garantie securite ' . $suffix, 'entities_id' => $entity]);
    // Debut de garantie un an avant le premier jour du mois, pour douze mois : fin ce mois-ci. La
    // fiche financiere peut deja exister (creation automatique des informations financieres).
    $warranty = ['warranty_date' => ((int) date('Y') - 1) . date('-m') . '-01', 'warranty_duration' => 12];
    $infocom = new Infocom();
    if ($infocom->getFromDBforDevice('Computer', $warrantyPc)) {
        $DB->update('glpi_infocoms', $warranty, ['id' => $infocom->getID()]);
    } else {
        $DB->insert('glpi_infocoms', $warranty + ['itemtype' => 'Computer', 'items_id' => $warrantyPc, 'entities_id' => $entity]);
    }
}

// Issue #554 : dans chaque entite, un PC d'un type et d'un lieu propres, et un seuil de stock bas atteint
// (page front/stock.php, bouton « Preparer un ticket »). Le script est lance plusieurs fois : tout
// est repris s'il existe.
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $stockType = new ComputerType();
    $threshold = $DB->request([
        'SELECT' => ['types_id'], 'FROM' => 'glpi_plugin_assetsign_stockthresholds', 'WHERE' => ['entities_id' => $entity, 'itemtype' => 'Computer'],
    ])->current();
    if (!$stockType->getFromDB((int) ($threshold['types_id'] ?? 0))
        && !$stockType->getFromDBByCrit(['name' => 'Type quantites stock ' . $suffix])
    ) {
        $stockType->getFromDB((int) $stockType->add(['name' => 'Type quantites stock ' . $suffix]));
        $stockLocation = (int) (new Location())->add(['name' => 'Lieu quantites stock ' . $suffix, 'entities_id' => $entity]);
        (new Computer())->add([
            'name' => 'PC quantites stock ' . $suffix, 'entities_id' => $entity,
            'computertypes_id' => $stockType->getID(), 'locations_id' => $stockLocation,
        ]);
    }
    // Le super-admin de la matrice d'acces vide les seuils de B : seul le seuil est alors recree.
    if ($threshold === null) {
        $insert('glpi_plugin_assetsign_stockthresholds', [
            'entities_id' => $entity, 'itemtype' => 'Computer', 'types_id' => $stockType->getID(), 'threshold' => 50,
        ]);
    }
    $ids['stock_type_' . $suffix] = (int) $stockType->getID();
    $ids['stockthreshold_' . $suffix] = (int) $DB->request([
        'SELECT' => ['id'], 'FROM' => 'glpi_plugin_assetsign_stockthresholds', 'WHERE' => ['entities_id' => $entity, 'types_id' => $stockType->getID()],
    ])->current()['id'];
}

// Issue #569 : espace « Mon équipe » (front/myteam.php), ouvert dans A et dans B. Le responsable est
// un utilisateur Self-Service de A. Dans A : une personne de son équipe et une personne d'un autre
// responsable ; dans B : une personne dont il est aussi le responsable, mais dont il ne voit pas
// l'entité. Chacune a un PC et une feuille signée avec son PDF. Le super-admin a aussi une équipe : le
// lien « Mon équipe » des pages d'AssetSign s'affiche pour lui (parcours de toutes les pages).
$ids['responsable'] = $userId('securite-responsable', $a);
foreach (['responsable' => ['securite-responsable', $a, 0], 'equipier_A' => ['securite-equipier-a', $a, $ids['responsable']],
    'equipier_admin' => ['securite-equipier-admin', $a, (int) Session::getLoginUserID()],
    'autre_A' => ['securite-autre-a', $a, $ids['technician']], 'equipier_B' => ['securite-equipier-b', $b, $ids['responsable']],
    // Issue #695 : personnes affectees au lieu de A.
    'occupant_A' => ['securite-occupant-a', $a, 0], 'occupant_B' => ['securite-occupant-b', $b, 0]] as $key => [$login, $entity, $supervisor]) {
    $person = $userId($login, $entity);
    $ids[$key] = $person;
    $DB->update('glpi_users', ['entities_id' => $entity, 'is_active' => 1, 'users_id_supervisor' => $supervisor], ['id' => $person]);
    $DB->delete('glpi_profiles_users', ['users_id' => $person]);
    $DB->insert('glpi_profiles_users', [
        'users_id' => $person, 'profiles_id' => $selfServiceProfile->getID(), 'entities_id' => $entity,
        'is_recursive' => 0, 'is_dynamic' => 0, 'is_default_profile' => 1,
    ]);
    // Les occupants n'ont pas de matériel : la recherche de la nouvelle attribution n'affiche que les premiers.
    if (in_array($key, ['responsable', 'occupant_A', 'occupant_B'], true)) {
        continue;
    }
    // Le script est lancé plusieurs fois : départ de l'essai précédent retiré, matériel repris.
    $DB->delete('glpi_plugin_assetsign_departures', ['users_id' => $person]);
    $teamPc = new Computer();
    if (!$teamPc->getFromDBByCrit(['name' => 'PC equipe securite ' . $key])) {
        $teamPc->getFromDB((int) $teamPc->add(['name' => 'PC equipe securite ' . $key, 'entities_id' => $entity]));
    }
    $DB->update('glpi_computers', ['users_id' => $person], ['id' => $teamPc->getID()]);
    $DB->delete('glpi_plugin_assetsign_assetsigns', ['users_id' => $person]);
    $pdfPath = 'PDF/securite-equipe-' . $key . '.pdf';
    if (!is_dir(GLPI_DOC_DIR . '/PDF')) {
        mkdir(GLPI_DOC_DIR . '/PDF', 0o755, true);
    }
    file_put_contents(GLPI_DOC_DIR . '/' . $pdfPath, "%PDF-1.4\n% " . $key . "\n%%EOF\n");
    $teamDocument = new Document();
    if (!$teamDocument->getFromDBByCrit(['filepath' => $pdfPath])) {
        $DB->insert('glpi_documents', ['name' => $key, 'filename' => $key . '.pdf', 'filepath' => $pdfPath, 'mime' => 'application/pdf',
            'entities_id' => $entity, 'sha1sum' => sha1_file(GLPI_DOC_DIR . '/' . $pdfPath)]);
        $teamDocument->getFromDB((int) $DB->insertId());
    }
    $ids['feuille_' . $key] = $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $teamPc->getID(), 'users_id' => $person,
        'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_SIGNED,
        'document_id_signed' => $teamDocument->getID(), 'date_signed' => date('Y-m-d H:i:s'),
    ]);
}

// Issue #513 : fiche d'un arrivant sans compte GLPI, dans chaque entite (materiel distinct).
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $newcomerPc = new Computer();
    if (!$newcomerPc->getFromDBByCrit(['name' => 'PC arrivant securite ' . $suffix])) {
        $newcomerPc->getFromDB((int) $newcomerPc->add(['name' => 'PC arrivant securite ' . $suffix, 'entities_id' => $entity]));
    }
    $DB->delete('glpi_plugin_assetsign_assetsigns', ['itemtype' => 'Computer', 'items_id' => $newcomerPc->getID()]);
    $ids['newcomer_' . $suffix] = $insert('glpi_plugin_assetsign_assetsigns', [
        'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $newcomerPc->getID(), 'users_id' => 0,
        'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_DRAFT,
        'beneficiary_type' => Assetsign::BENEFICIARY_NEWCOMER, 'external_beneficiary_name' => 'Arrivant Securite' . $suffix,
    ]);
}

// Issue #611 : dans chaque entite, un profil de dotation pour les personnes et un pour les lieux, deja
// choisis. Le script est lance plusieurs fois : tout est repris s'il existe.
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $place = new Location();
    if (!$place->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'dotation-securite'])) {
        $place->getFromDB((int) $place->add(['name' => 'Lieu dotation securite ' . $suffix, 'entities_id' => $entity, 'comment' => 'dotation-securite']));
    }
    $ids['equipment_place_' . $suffix] = (int) $place->getID();
    foreach (['user' => ['User', $ids['equipier_' . $suffix]], 'location' => ['Location', $ids['equipment_place_' . $suffix]]] as $key => [$targetType, $targetId]) {
        $found = $DB->request([
            'SELECT' => ['id'], 'FROM' => 'glpi_plugin_assetsign_equipmentprofiles', 'WHERE' => ['entities_id' => $entity, 'target_itemtype' => $targetType],
        ])->current();
        $equipmentProfile = (int) ($found['id'] ?? 0) ?: $insert('glpi_plugin_assetsign_equipmentprofiles', [
            'entities_id' => $entity, 'is_recursive' => 0, 'is_active' => 1, 'name' => 'Dotation ' . $key . ' securite ' . $suffix,
            'target_itemtype' => $targetType, 'item_lines' => json_encode([['itemtype' => 'Computer', 'types_id' => 0, 'quantity' => 2]]),
        ]);
        $ids['equipment_' . $key . '_' . $suffix] = $equipmentProfile;
        $DB->updateOrInsert('glpi_plugin_assetsign_equipmentallocations', [
            'itemtype' => $targetType, 'items_id' => $targetId, 'plugin_assetsign_equipmentprofiles_id' => $equipmentProfile,
        ], ['itemtype' => $targetType, 'items_id' => $targetId]);
    }
    // Issue #695 : deux personnes dans le lieu de A, dont une que le technicien de A ne peut pas voir.
    $DB->update('glpi_users', ['locations_id' => $ids['equipment_place_A']], ['id' => $ids['occupant_' . $suffix]]);
    $DB->update('glpi_plugin_assetsign_equipmentprofiles', ['expected_people' => 1], ['id' => $ids['equipment_location_' . $suffix]]);
    // Issue #652 : dérogation en cours pour le lieu.
    $DB->updateOrInsert('glpi_plugin_assetsign_equipmentexemptions', [
        'itemtype' => 'Location', 'items_id' => $ids['equipment_place_' . $suffix], 'plugin_assetsign_equipmentprofiles_id' => $ids['equipment_location_' . $suffix],
        'justification' => 'Derogation securite ' . $suffix, 'days' => 30, 'users_id' => $technician,
        'date_begin' => date('Y-m-d H:i:s'), 'date_end' => date('Y-m-d H:i:s', (int) strtotime('+30 days')),
    ], ['itemtype' => 'Location', 'items_id' => $ids['equipment_place_' . $suffix]]);
    $ids['exemption_' . $suffix] = (int) $DB->request([
        'SELECT' => ['id'], 'FROM' => 'glpi_plugin_assetsign_equipmentexemptions', 'WHERE' => ['itemtype' => 'Location', 'items_id' => $ids['equipment_place_' . $suffix]],
    ])->current()['id'];
}

// Issue #673 : dans chaque entite, un regroupement choisi pour un lieu et une personne, et un PC avec un prix.
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $DB->updateOrInsert('glpi_plugin_assetsign_configs', ['entities_id' => $entity, 'enable_groupings' => 1], ['entities_id' => $entity]);
    $grouping = new \GlpiPlugin\Assetsign\Grouping();
    if (!$grouping->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'regroupement-controle'])) {
        $grouping->getFromDB((int) $grouping->add(['name' => 'Direction controle ' . $suffix, 'entities_id' => $entity, 'comment' => 'regroupement-controle', 'users_id' => $ids['equipier_' . $suffix]]));
    }
    $ids['grouping_' . $suffix] = $grouping->getID();
    $groupedPlace = new Location();
    if (!$groupedPlace->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'regroupement-controle'])) {
        $groupedPlace->getFromDB((int) $groupedPlace->add(['name' => 'Lieu regroupement ' . $suffix, 'entities_id' => $entity, 'comment' => 'regroupement-controle']));
    }
    $ids['grouping_place_' . $suffix] = $groupedPlace->getID();
    $groupedPc = new Computer();
    if (!$groupedPc->getFromDBByCrit(['entities_id' => $entity, 'otherserial' => 'regroupement-controle'])) {
        $groupedPc->getFromDB((int) $groupedPc->add(['name' => 'PC regroupement ' . $suffix, 'entities_id' => $entity, 'otherserial' => 'regroupement-controle', 'locations_id' => $ids['grouping_place_' . $suffix]]));
    }
    $ids['grouping_pc_' . $suffix] = $groupedPc->getID();
    foreach (['User' => $ids['equipier_' . $suffix], 'Location' => $ids['grouping_place_' . $suffix]] as $targetType => $targetId) {
        $DB->updateOrInsert(\GlpiPlugin\Assetsign\GroupingAllocation::TABLE, [
            'itemtype' => $targetType, 'items_id' => $targetId, \GlpiPlugin\Assetsign\GroupingAllocation::FIELD => $ids['grouping_' . $suffix],
        ], ['itemtype' => $targetType, 'items_id' => $targetId]);
    }
}

// Issue #270 : dans chaque entite, un lieu avec son plan et un PC place dessus.
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $DB->updateOrInsert('glpi_plugin_assetsign_configs', ['entities_id' => $entity, 'enable_floor_plans' => 1], ['entities_id' => $entity]);
    $planPlace = new Location();
    if (!$planPlace->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'plan-securite'])) {
        $planPlace->getFromDB((int) $planPlace->add(['name' => 'Etage du plan ' . $suffix, 'entities_id' => $entity, 'comment' => 'plan-securite']));
    }
    $ids['plan_place_' . $suffix] = $planPlace->getID();
    $planPc = new Computer();
    if (!$planPc->getFromDBByCrit(['entities_id' => $entity, 'otherserial' => 'plan-securite'])) {
        $planPc->getFromDB((int) $planPc->add([
            'name' => 'PC plan securite ' . $suffix, 'otherserial' => 'plan-securite', 'entities_id' => $entity, 'locations_id' => $planPlace->getID(),
        ]));
    }
    if (\GlpiPlugin\Assetsign\FloorPlan::forLocation($planPlace->getID()) === null) {
        $planFile = (string) tempnam(sys_get_temp_dir(), 'plan');
        imagepng(imagecreatetruecolor(400, 300), $planFile);
        \GlpiPlugin\Assetsign\FloorPlan::store($planPlace, $planFile);
    }
    $plan = \GlpiPlugin\Assetsign\FloorPlan::forLocation($planPlace->getID());
    \GlpiPlugin\Assetsign\FloorPlanAssets::place($plan, $planPc, 20.0, 30.0);
    $ids['plan_' . $suffix] = $plan->getID();
    $ids['plan_pc_' . $suffix] = $planPc->getID();
    // Issue #657 : un bureau de cette entite dans l'etage de A, avec son contour sur le plan de A.
    $planOffice = new Location();
    if (!$planOffice->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'contour-securite'])) {
        $planOffice->getFromDB((int) $planOffice->add([
            'name' => 'Bureau du plan ' . $suffix, 'entities_id' => $entity, 'comment' => 'contour-securite', 'locations_id' => $ids['plan_place_A'],
        ]));
    }
    $ids['plan_office_' . $suffix] = $planOffice->getID();
    // Un autre bureau, sans contour : propose dans la liste « Lieux a dessiner » de l'etage de A.
    $toDraw = new Location();
    if (!$toDraw->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'a-dessiner-securite'])) {
        $toDraw->getFromDB((int) $toDraw->add([
            'name' => 'Bureau a dessiner ' . $suffix, 'entities_id' => $entity, 'comment' => 'a-dessiner-securite', 'locations_id' => $ids['plan_place_A'],
        ]));
    }
    $ids['plan_todo_' . $suffix] = $toDraw->getID();
    $planA = \GlpiPlugin\Assetsign\FloorPlan::forLocation($ids['plan_place_A']);
    \GlpiPlugin\Assetsign\FloorPlanOutlines::save($planA, $planOffice, [[10.0, 10.0], [40.0, 10.0], [40.0, 40.0]]);
    // Issues #701 et #703 : les trois options d'affichage du plan de A, et un regroupement de chaque entite.
    $planA->update(['id' => $planA->getID()] + array_fill_keys(\GlpiPlugin\Assetsign\FloorPlanOverlay::OPTIONS, 1));
    $DB->updateOrInsert('glpi_plugin_assetsign_groupingallocations', [
        'itemtype' => 'Location', 'items_id' => $planOffice->getID(), 'plugin_assetsign_groupings_id' => $ids['grouping_' . $suffix],
    ], ['itemtype' => 'Location', 'items_id' => $planOffice->getID()]);
    // Issue #668 : ce bureau est celui de l'equipier du responsable, dans la meme entite.
    $DB->update('glpi_users', ['locations_id' => $planOffice->getID()], ['id' => $ids['equipier_' . $suffix]]);
    // Issue #670 : confirmation du bureau. La personne partante signale un autre bureau, à appliquer par un
    // gestionnaire ; le technicien (en A seulement) n'a pas encore répondu.
    $DB->update('glpi_users', ['locations_id' => $ids['plan_place_' . $suffix]], ['id' => $ids['partant_' . $suffix]]);
    $ids['campaign_office_' . $suffix] = $insert('glpi_plugin_assetsign_campaigns', [
        'entities_id' => $entity, 'name' => 'Bureaux securite ' . $suffix, 'type' => \GlpiPlugin\Assetsign\CampaignLogic::TYPE_OFFICE,
    ]);
    $ids['attestation_office_' . $suffix] = $insert('glpi_plugin_assetsign_attestations', [
        'entities_id' => $entity, 'users_id' => $ids['partant_' . $suffix], 'plugin_assetsign_campaigns_id' => $ids['campaign_office_' . $suffix],
        'status' => \GlpiPlugin\Assetsign\CampaignLogic::ATTESTATION_DISCREPANCY, 'date_answered' => date('Y-m-d H:i:s'),
        'locations_id' => $ids['plan_place_' . $suffix], 'location_name' => 'Etage du plan ' . $suffix,
        'locations_id_proposed' => $ids['plan_office_' . $suffix], 'comment' => 'Reponse securite ' . $suffix,
    ]);
}
$DB->update('glpi_users', ['locations_id' => $ids['plan_office_A']], ['id' => $technician]);
$ids['attestation_office_mine'] = $insert('glpi_plugin_assetsign_attestations', [
    'entities_id' => $a, 'users_id' => $technician, 'plugin_assetsign_campaigns_id' => $ids['campaign_office_A'],
]);
$DB->update('glpi_users', ['locations_id' => $ids['plan_office_A']], ['id' => $ids['autre_A']]);

// Issue #377 : application mobile activee dans les deux entites, et a la racine ou se connecte le super-admin.
foreach ([0, $a, $b] as $entity) {
    $DB->updateOrInsert('glpi_plugin_assetsign_configs', ['entities_id' => $entity, 'enable_offline_app' => 1], ['entities_id' => $entity]);
}

// Issue #268 : un type de badge commun, et dans chaque entite un profil d'acces et un badge declare perdu.
$badgeType = new \Glpi\Asset\AssetDefinition();
if (!$badgeType->getFromDBByCrit(['system_name' => 'ControleBadge'])) {
    $badgeRights = [];
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_profiles', 'WHERE' => ['interface' => 'central']]) as $row) {
        $badgeRights[(int) $row['id']] = READ | UPDATE | CREATE | DELETE;
    }
    $badgeType->getFromDB((int) $badgeType->add([
        'system_name' => 'ControleBadge', 'label' => 'Badge controle', 'is_active' => 1, 'capacities' => [], 'profiles' => $badgeRights,
    ]));
    \Glpi\Asset\AssetDefinitionManager::getInstance()->registerDefinition($badgeType);
    \Glpi\Asset\AssetDefinitionManager::getInstance()->bootstrapDefinition($badgeType);
}
$badgeClass = $badgeType->getAssetClassName();
$ids['badge_type'] = $badgeClass;
foreach (['A' => $a, 'B' => $b] as $suffix => $entity) {
    $DB->updateOrInsert('glpi_plugin_assetsign_configs', ['entities_id' => $entity, 'enable_badges' => 1, 'badge_itemtype' => $badgeClass], ['entities_id' => $entity]);
    $badge = new $badgeClass();
    if (!$badge->getFromDBByCrit(['entities_id' => $entity, 'otherserial' => 'badge-controle'])) {
        $badge->getFromDB((int) $badge->add(['name' => 'Badge controle ' . $suffix, 'otherserial' => 'badge-controle', 'entities_id' => $entity]));
    }
    $accessProfile = new \GlpiPlugin\Assetsign\AccessProfile();
    if (!$accessProfile->getFromDBByCrit(['entities_id' => $entity, 'comment' => 'badge-controle'])) {
        $accessProfile->getFromDB((int) $accessProfile->add(['name' => 'Zone controle ' . $suffix, 'entities_id' => $entity, 'comment' => 'badge-controle']));
    }
    if (\GlpiPlugin\Assetsign\BadgeAccess::forDisplay($badge) === []) {
        \GlpiPlugin\Assetsign\BadgeAccess::add($badge, $accessProfile->getID(), '');
    }
    \GlpiPlugin\Assetsign\BadgeRemoval::declare($badge, \GlpiPlugin\Assetsign\BadgeRemoval::REASON_LOST);
    $ids['badge_' . $suffix] = $badge->getID();
    $ids['access_profile_' . $suffix] = $accessProfile->getID();
    $ids['badge_access_' . $suffix] = \GlpiPlugin\Assetsign\BadgeAccess::forDisplay($badge)[0]['id'];
}

// Issue #371 : un controle d'integrite enregistre, pour la page front/integrity.php.
\GlpiPlugin\Assetsign\IntegrityCheck::run();
// Version de GLPI : access-matrix.sh en deduit la protection des formulaires a controler.
$ids['glpi_major'] = (int) GLPI_VERSION;
echo json_encode($ids), "\n";
