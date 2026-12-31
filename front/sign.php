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
 * Page de signature: connexion GLPI obligatoire (cf. Firewall::STRATEGY_AUTHENTICATED
 * dans setup.php : sans session authentifiée, GLPI redirige vers la page de connexion
 * avant même que ce script ne s'exécute).
 * Une fois connecté, seul le bénéficiaire réel du document peut le consulter/signer
 * (cf. SignController::assertCurrentUserIsBeneficiary()) : la présence du jeton dans
 * l'URL ne suffit pas à elle seule.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Api\SignController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\DamageMarker;

global $CFG_GLPI;

$token = $_GET['t'] ?? $_POST['t'] ?? '';
$controller = new SignController();

// --- Flux binaire du PDF non signé, consommé par PDF.js côté client -------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'pdf') {
   try {
       // getPdfDocumentId() (pas directement document_id_unsigned) : sert le
       // PDF deja signe par le beneficiaire (document_id_signed) a un jeton
       // responsable, cf. son docblock (issue #143).
       $documents_id = $controller->getPdfDocumentId($token);
       $document = new Document();
       $document->getFromDB($documents_id);
       $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];

       header('Content-Type: application/pdf');
       header('Content-Length: ' . filesize($path));
       readfile($path);
   } catch (\Throwable $e) {
       http_response_code(404);
   }
    exit;
}

// --- Reperes d'etat des lieux visuel + remarque libre, geres par le BENEFICIAIRE
// lui-meme depuis cette page (avant de signer) : meme actions que
// front/damagemarker.php (reserve au technicien via un droit GLPI), mais
// authentifiees par le jeton de signature + assertCurrentUserIsBeneficiary(),
// pas par un droit GLPI que le beneficiaire n'a pas forcement. -------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (isset($_POST['add']) || isset($_POST['update']) || isset($_POST['delete']) || isset($_POST['update_comment']))
) {
    header('Content-Type: application/json');

   try {
       $assetsign = $controller->loadAuthorizedAssetsign($token);
      if (!$assetsign->isStillEditable()) {
          throw new \RuntimeException(__('Cette fiche ne peut plus être modifiée.', 'assetsign'));
      }

      if (isset($_POST['update_comment'])) {
          $assetsign->updateBeneficiaryComment((string) ($_POST['comment'] ?? ''));
          $result = ['success' => true];
      } else {
          // Logique d'ajout/modification/suppression de repere partagee avec
          // front/damagemarker.php (cf. DamageMarker::handleMutationRequest()) :
          // seule l'autorisation ci-dessus (jeton de signature, pas un droit
          // GLPI) differe entre les deux.
          $result = DamageMarker::handleMutationRequest($assetsign, $_POST);
      }

       // Jeton CSRF a usage unique (cf. TROUBLESHOOTING.md) : sans rotation, un deuxieme clic
       // (ajouter un 2e repere, ou modifier apres avoir commente) echouerait en 403.
       header('X-Assetsign-Csrf-Token: ' . Session::getNewCSRFToken());
       echo json_encode($result);
   } catch (\Throwable $e) {
       http_response_code(400);
       echo json_encode(['success' => false, 'error' => $e->getMessage()]);
   }
    exit;
}

// --- Auto-delegation par le beneficiaire (issue #115) ------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delegate_signature'])) {
    header('Content-Type: application/json');

   try {
       $controller->delegateSelfService(
           $token,
           (int) ($_POST['delegate_users_id'] ?? 0),
           (string) ($_POST['delegation_reason'] ?? '')
       );

       header('X-Assetsign-Csrf-Token: ' . Session::getNewCSRFToken());
       echo json_encode(['success' => true]);
   } catch (\Throwable $e) {
       http_response_code(400);
       echo json_encode(['success' => false, 'error' => $e->getMessage()]);
   }
    exit;
}

// --- Soumission de la signature ---------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

   try {
       $meta = [
           'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
           'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
           // Issue #275 : signature tracee ou nom tape.
           'signature_method' => ($_POST['signature_method'] ?? '') === 'typed' ? 'typed' : 'drawn',
       ];

       $signatureImage = $_POST['signature'] ?? '';
       if ($signatureImage === '') {
           throw new \RuntimeException(__('Signature manquante.', 'assetsign'));
       }
       if (($_POST['consent'] ?? '') !== '1') {
           throw new \RuntimeException(__('Cochez la case d\'acceptation avant de signer.', 'assetsign'));
       }
       $controller->submit($token, $signatureImage, $meta);

       echo json_encode(['success' => true]);
   } catch (\Throwable $e) {
       http_response_code(400);
       echo json_encode(['success' => false, 'error' => $e->getMessage()]);
   }
    exit;
}

// --- Affichage de la page de signature --------------------------------------------
try {
    $data = $controller->show($token);
    $assetsign = $data['assetsign'];
    $config = \GlpiPlugin\Assetsign\Config::getForEntity((int) $assetsign->fields['entities_id']);
    // Issue #536 : aucun etat des lieux sur un compte rendu d'intervention (pas de materiel remis).
    $isIntervention = (int) $assetsign->fields['type'] === Assetsign::TYPE_INTERVENTION;
    $damageEnabled = (bool) $config->fields['enable_damage_annotation'] && !$isIntervention;
    // Auto-delegation (issue #115) : formulaire affiche uniquement au beneficiaire
    // D'ORIGINE connecte (pas au delegue lui-meme), et seulement si la fiche est
    // encore modifiable ET le reglage self-service actif pour l'entite.
    // Jamais sur une page ouverte sur place (issue #152) : la session est celle du
    // technicien temoin, pas du beneficiaire (refuse aussi cote serveur, cf.
    // SignController::delegateSelfService()).
    $canDelegateSelf = !$data['is_delegate_signer']
        && $data['in_person_witness'] === null
        && $assetsign->isStillEditable()
        && (bool) $config->fields['enable_self_service_delegation'];

    TemplateRenderer::getInstance()->display('@assetsign/sign_page.html.twig', [
        'token'      => $token,
        'csrf_token' => Session::getNewCSRFToken(),
        'assetsign'     => $assetsign->fields,
        'user'       => $data['user'],
        'item'       => $data['item'],
        'is_intervention' => $isIntervention,
        // Issue #558 : même texte figé que le PDF affiché sur la page.
        'specific_terms' => \GlpiPlugin\Assetsign\SpecificTerms::forSheet($assetsign),
        'consent_label' => \GlpiPlugin\Assetsign\GeneralTerms::consentLabel($assetsign),
        'charter_link' => $isIntervention ? null : \GlpiPlugin\Assetsign\GeneralTerms::charterLink($assetsign),
        'expiry'     => $data['expiry'],
        'can_edit_damage_markers' => $assetsign->isStillEditable(),
        'damage_annotation_enabled' => $damageEnabled,
        'damage_views'   => $damageEnabled ? DamageMarker::getViewLabels() : [],
        'damage_images'  => $damageEnabled ? DamageMarker::getViewImageFilenames($assetsign->fields['itemtype'] ?? null) : [],
        'damage_markers_by_view' => $damageEnabled ? Assetsign::groupMarkersByView(DamageMarker::getForAssetsign($assetsign->getID())) : [],
        'beneficiary_comment'    => $assetsign->fields['beneficiary_comment'] ?? '',
        'can_edit_comment'       => $assetsign->isStillEditable(),
        'self_service_delegation_enabled' => (bool) $config->fields['enable_self_service_delegation'],
        'is_delegate_signer'     => $data['is_delegate_signer'],
        'can_delegate_self'      => $canDelegateSelf,
        // Rendue en <option> simples plutot qu'en widget AJAX (cf. Assetsign::
        // getDelegateCandidates() pour le pourquoi) : ne calcule la liste que si
        // le bloc est reellement affiche, jamais sur une simple consultation.
        'delegate_candidates'    => $canDelegateSelf ? Assetsign::getDelegateCandidates((int) $assetsign->fields['entities_id']) : [],
        'delegate'               => $assetsign->getDelegate(),
        // Signatures multiples (issue #143) : bandeau dedie sur la page de
        // signature quand le responsable hierarchique consulte le document
        // deja signe par le beneficiaire, cf. sign_page.html.twig.
        'is_cosigner'            => $data['is_cosigner'],
        'cosigner'               => $data['cosigner'],
        // Signature sur place (issue #152) : bandeau "en presence de", cf. sign_page.html.twig.
        'in_person_witness'      => $data['in_person_witness'],
        // Issue #275 : onglet « Taper mon nom ».
        'allow_typed_signature'  => $data['allow_typed_signature'],
        'in_person_signer'       => $data['in_person_signer'],
        // Volontairement DIFFERENT de Assetsign::getPdfHeadings() (fixe en francais,
        // car c'est le contenu d'un PDF archive, cf. commentaire sur
        // getCanonicalTypeLabel()) : cette page-ci est une interface consultee en
        // direct par le beneficiaire, deja entierement traduite via __() ailleurs
        // dans sign_page.html.twig (cf. le titre du navigateur et le <h1>) : y
        // laisser fuiter un texte fixe y aurait ete incoherent avec le reste.
        'page_title' => $data['is_cosigner']
            ? __('Contre-signature de remise de matériel', 'assetsign')
            : match ((int) $data['assetsign']->fields['type']) {
                Assetsign::TYPE_RETURN => __('Signature de restitution de matériel', 'assetsign'),
                Assetsign::TYPE_INTERVENTION => __('Signature du compte rendu d\'intervention', 'assetsign'),
                Assetsign::TYPE_HANDOVER => __('Signature de remise de matériel', 'assetsign'),
                default              => __('Signature d\'un document', 'assetsign'),
            },
        // $CFG_GLPI['root_doc'] (pas un chemin fixe depuis la racine du domaine) :
        // une installation GLPI dans un sous-dossier (ex: /glpi) casserait sinon
        // silencieusement le chargement du PDF dans la page de signature.
        'pdf_url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/sign.php?t=' . urlencode($token) . '&action=pdf',
        'error'      => null,
    ]);
} catch (\Throwable $e) {
    TemplateRenderer::getInstance()->display('@assetsign/sign_page.html.twig', [
        'token' => $token,
        'error' => $e->getMessage(),
    ]);
}
