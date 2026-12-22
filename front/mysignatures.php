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
 * "Mes documents a signer" (issue #150) : documents qui attendent la signature de l'utilisateur
 * connecte, quel que soit son profil ou ses droits sur le plugin - seuls SES documents sont
 * listes (cf. PendingSignatures). Point d'entree pour les utilisateurs sans adresse e-mail, qui
 * ne recoivent jamais le lien de signature : bandeau de la page d'accueil et menu de
 * l'interface simplifiee.
 *
 * POST "sign" : emet un lien de signature pour l'utilisateur connecte et redirige vers
 * front/sign.php, qui refait lui-meme tous les controles d'identite (SignController).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\MyEquipment;
use GlpiPlugin\Assetsign\PendingSignatures;
use GlpiPlugin\Assetsign\ReportRouting;
use GlpiPlugin\Assetsign\SignedDocuments;

global $CFG_GLPI;

Session::checkLoginUser();

$usersId = (int) Session::getLoginUserID();
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/mysignatures.php';

// Issue #194 : PDF signe d'une feuille dont l'utilisateur connecte est le beneficiaire (sans droit
// necessaire sur le materiel ni sur les documents GLPI).
if (isset($_GET['pdf'])) {
    MyEquipment::sendSignedPdf((int) $_GET['pdf'], $usersId);
    exit;
}

// Issue #494 : document signé (feuille, attestation, charte, récapitulatif de départ) de
// l'utilisateur connecté, ou d'une personne de ses entités pour un technicien qui a le droit de
// lecture du plugin (onglet « Attributions » de la fiche Utilisateur). Sinon : introuvable.
if (isset($_GET['doc'])) {
    SignedDocuments::send((string) $_GET['doc'], (int) ($_GET['id'] ?? 0), $usersId);
    exit;
}

// Issue #194 : signaler un probleme sur son materiel = un ticket lie au materiel.
// Issue #479 : comportement réglé par entité (ticket direct, désactivé, Catalogue de services).
$reportEntity = (int) Session::getActiveEntity();
$reportMode = ReportRouting::modeForEntity($reportEntity);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['report_problem'])) {
   try {
      if ($reportMode === ReportRouting::MODE_DISABLED) {
          throw new \RuntimeException(__('Le signalement depuis « Mon matériel » est désactivé : contactez le service informatique.', 'assetsign'));
      }
      if ($reportMode !== ReportRouting::MODE_TICKET) {
          Html::redirect(MyEquipment::reportRedirectUrl(
              $usersId,
              (string) ($_POST['item'] ?? ''),
              (string) ($_POST['problem'] ?? ''),
              $reportEntity
          ));
      }
       $ticketsId = MyEquipment::reportProblem(
           $usersId,
           (string) ($_POST['item'] ?? ''),
           (string) ($_POST['problem'] ?? ''),
           (string) ($_POST['description'] ?? '')
       );
       Session::addMessageAfterRedirect(htmlescape(sprintf(__('Votre signalement est enregistré (ticket n° %d). Le service informatique va vous recontacter.', 'assetsign'), $ticketsId)));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    Html::redirect($selfUrl);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sign'])) {
   try {
       $token = PendingSignatures::createSigningToken((int) ($_POST['id'] ?? 0), $usersId);
       Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/sign.php?t=' . urlencode($token));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
       Html::redirect($selfUrl);
   }
}

$title = __('Mon matériel et mes documents', 'assetsign');
$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($isHelpdesk) {
    Html::helpHeader($title);
} else {
    // Issue #392 : interface standard, page rangée sous l'entrée du plugin (fil d'Ariane
    // « Parc > AssetSign »), comme les autres écrans d'usage.
    Html::header($title, $selfUrl, 'assets', \GlpiPlugin\Assetsign\Menu::class);
}

$types = Assetsign::getTypes();
$rows = [];
foreach (PendingSignatures::forUser($usersId) as $pending) {
    $assetsign = $pending['assetsign'];
    $item = $assetsign->getTargetItem();
    $rows[] = [
        'id'          => (int) $assetsign->getID(),
        'type'        => $types[(int) $assetsign->fields['type']] ?? '',
        'item'        => (string) ($item['name'] ?? ''),
        'serial'      => (string) ($item['serial'] ?? ''),
        'date_sent'   => $assetsign->fields['date_sent'],
        'technician'  => getUserName((int) $assetsign->fields['users_id_tech']),
        'is_cosigner' => $pending['role'] === PendingSignatures::ROLE_COSIGNER,
        'is_delegate' => (int) $assetsign->fields['delegated_users_id'] === $usersId,
        'beneficiary' => getUserName((int) $assetsign->fields['users_id']),
    ];
}

// Issue #157 : un dossier de depart = une seule ligne, signee depuis la page du dossier.
foreach (PendingSignatures::openDeparturesForUser($usersId) as $departure) {
    $lines = $departure->getItemLines();
    $rows[] = [
        'id'            => 0,
        'type'          => __('Restitution de départ', 'assetsign'),
        'item'          => sprintf(_n('%d matériel', '%d matériels', count($lines), 'assetsign'), count($lines)),
        'serial'        => implode(', ', array_column($lines, 'name')),
        'date_sent'     => $departure->fields['date_creation'],
        'technician'    => getUserName((int) $departure->fields['users_id_tech']),
        'is_cosigner'   => false,
        'is_delegate'   => false,
        'beneficiary'   => '',
        'departure_url' => $departure->getSignUrl(),
    ];
}

// Issue #158 : attestations annuelles de detention en attente.
foreach (PendingSignatures::pendingAttestationsForUser($usersId) as $attestation) {
    $items = $attestation->getItems();
    $campaign = $attestation->getCampaign();
    $isCharter = $campaign?->isCharter() ?? false;
    $rows[] = [
        'id'            => 0,
        'type'          => $isCharter ? __('Charte informatique', 'assetsign') : _n('Attestation de détention', 'Attestations de détention', 1, 'assetsign'),
        'item'          => $isCharter ? (string) $campaign->fields['name'] : sprintf(_n('%d matériel', '%d matériels', count($items), 'assetsign'), count($items)),
        'serial'        => implode(', ', array_column($items, 'name')),
        'date_sent'     => $attestation->fields['date_creation'],
        'technician'    => $campaign !== null ? getUserName((int) $campaign->fields['users_id']) : '',
        'is_cosigner'   => false,
        'is_delegate'   => false,
        'beneficiary'   => '',
        'departure_url' => $attestation->getUrl(),
    ];
}

TemplateRenderer::getInstance()->display('@assetsign/my_signatures.html.twig', [
    'title'      => __('Mes documents à signer', 'assetsign'),
    // Issue #336 : encadré « À quoi sert cette page ? ».
    'help'       => MenuSection::myEquipmentHelp(),
    'rows'       => $rows,
    // Issue #194
    'equipment'     => MyEquipment::forUser($usersId),
    'problem_types' => MyEquipment::getProblemTypes(),
    'can_report'    => match ($reportMode) {
        ReportRouting::MODE_DISABLED => false,
        ReportRouting::MODE_TICKET   => Session::haveRight(Ticket::$rightname, CREATE),
        default                      => true,
    },
    'report_mode'   => $reportMode,
    // Issue #494 : tous les documents signés de l'utilisateur connecté.
    'signed_documents' => SignedDocuments::forUser($usersId),
    'action'     => $selfUrl,
    'csrf_token' => Session::getNewCSRFToken(),
]);

if ($isHelpdesk) {
    Html::helpFooter();
} else {
    Html::footer();
}
