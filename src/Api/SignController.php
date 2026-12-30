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

namespace GlpiPlugin\Assetsign\Api;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Pdf\PdfMetadata;
use GlpiPlugin\Assetsign\Pdf\SignatureImageValidator;
use GlpiPlugin\Assetsign\Pdf\SignatureStamper;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\TechnicianSignature;
use GlpiPlugin\Assetsign\Token;
use GlpiPlugin\Assetsign\Transfer;
use NotificationEvent;
use RuntimeException;
use Session;

/**
 * Logique partagee par front/sign.php.
 *
 * Connexion GLPI obligatoire (cf. Firewall::STRATEGY_AUTHENTICATED dans setup.php) :
 * un simple lien avec jeton valide ne suffit plus a lui seul. En plus de la validite
 * du jeton (Token::validate()), on verifie ici que l'utilisateur EFFECTIVEMENT
 * connecte est bien AUTORISE a signer (le beneficiaire de la remise, OU son
 * delegue le cas echeant, cf. Assetsign::delegateSignatureTo(), issue #115 -
 * OU le responsable hierarchique contre-signataire, cf. Assetsign::
 * launchWorkflow(), issue #143) : sans quoi un autre utilisateur authentifie
 * qui mettrait la main sur le lien (transfert d'e-mail, etc.) pourrait sinon
 * consulter ou signer un document qui ne le concerne pas.
 */
final class SignController
{
    /**
     * Valide le jeton, charge la remise et verifie que l'utilisateur connecte
     * est bien autorise a y acceder : factorise l'enchainement commun a
     * toutes les methodes publiques ci-dessous (chacune a ensuite besoin, en
     * plus de la fiche, du role porte par le jeton (cf. Token::$for_cosigner,
     * issue #143) pour brancher son propre comportement).
     *
     * @return array{0: Assetsign, 1: Token}
     * @throws RuntimeException si le jeton est invalide/expire/deja utilise,
     *                          ou si l'utilisateur connecte n'est pas autorise
     */
   private function loadAndAuthorize(string $rawToken): array {
       $token = Token::validate($rawToken);

       $assetsign = new Assetsign();
      if (!$assetsign->getFromDB((int) $token->fields['plugin_assetsign_assetsigns_id'])) {
          throw new \RuntimeException(__('Attribution introuvable.', 'assetsign'));
      }

       $this->assertCurrentUserIsAuthorizedSigner($assetsign, $token);
       // Apres, pas avant (cf. Token::recordAttempt()) : ne compte que les
       // acces reellement autorises dans la limite anti-abus du jeton.
       $token->recordAttempt();

       return [$assetsign, $token];
   }

    /**
     * @throws RuntimeException si le jeton est invalide/expire/deja utilise,
     *                          ou si l'utilisateur connecte n'est pas autorise
     */
   public function loadAuthorizedAssetsign(string $rawToken): Assetsign {
       [$assetsign] = $this->loadAndAuthorize($rawToken);
       return $assetsign;
   }

    /**
     * Identifiant du Document a servir pour le telechargement PDF
     * (front/sign.php, action=pdf) : le PDF non signe pour un jeton
     * beneficiaire (comme avant), ou le PDF deja signe par le beneficiaire
     * (document_id_signed) pour un jeton responsable (issue #143) : c'est CE
     * document que le responsable doit consulter avant de le
     * contre-signer, jamais la version vierge.
     *
     * @throws RuntimeException si le jeton est invalide/expire/deja utilise,
     *                          ou si l'utilisateur connecte n'est pas autorise
     */
   public function getPdfDocumentId(string $rawToken): int {
       [$assetsign, $token] = $this->loadAndAuthorize($rawToken);

       return $token->fields['for_cosigner']
           ? (int) $assetsign->fields['document_id_signed']
           : (int) $assetsign->fields['document_id_unsigned'];
   }

    /**
     * @throws RuntimeException si le jeton est invalide/expire/deja utilise,
     *                          ou si l'utilisateur connecte n'est pas autorise
     */
   public function show(string $rawToken): array {
       [$assetsign, $token] = $this->loadAndAuthorize($rawToken);

       $isCosigner = (bool) $token->fields['for_cosigner'];
       $witness = self::getWitness($token);

      if (!$isCosigner && (int) $assetsign->fields['status'] === Assetsign::STATUS_SENT) {
          $assetsign->markViewed();
      } else if ($isCosigner) {
          // Contre-signature (issue #143) : markViewed() horodate
          // date_viewed sans transition de statut dans ce cas (cf. son
          // docblock) : appele inconditionnellement, il ne fait rien si la
          // fiche n'est plus (ou pas encore) STATUS_AWAITING_COSIGNATURE.
          $assetsign->markViewed();
      }

       return [
           'assetsign' => $assetsign,
           // Toujours le beneficiaire D'ORIGINE (jamais le delegue, jamais le
           // responsable) : c'est lui qui reste nomme sur le document et
           // l'en-tete de la page, meme quand c'est en realite le delegue ou
           // le responsable qui est connecte (cf. is_delegate_signer/
           // is_cosigner ci-dessous pour distinguer cote gabarit).
           'user'   => $assetsign->getBeneficiary(),
           'item'   => $assetsign->getTargetItem(),
           'expiry' => $token->fields['date_expiration'],
           // Cf. Assetsign::delegateSignatureTo() (issue #115) : distingue,
           // cote page de signature, le beneficiaire d'origine connecte du
           // delegue connecte (bandeau d'information + formulaire
           // d'auto-delegation reserve au beneficiaire d'origine, cf.
           // front/sign.php).
           'is_delegate_signer' => !$isCosigner
               && $witness === null
               && (int) ($assetsign->fields['delegated_users_id'] ?? 0) > 0
               && (int) ($assetsign->fields['delegated_users_id'] ?? 0) === (int) Session::getLoginUserID(),
           // Signatures multiples (issue #143) : distingue, cote page de
           // signature, le responsable hierarchique connecte pour
           // contre-signer (bandeau d'information dedie, cf.
           // front/sign.php/sign_page.html.twig) : determine par le ROLE DU
           // JETON, pas par une comparaison d'identite (cf. le docblock de
           // assertCurrentUserIsAuthorizedSigner() ci-dessous).
           'is_cosigner' => $isCosigner,
           'cosigner'    => $assetsign->getCosigner(),
           // Signature sur place (issue #152) : technicien en presence duquel le beneficiaire
           // signe sur l'ecran de ce technicien (null pour une signature depuis sa propre
           // session) - bandeau dedie et signataire attendu nomme, cf. sign_page.html.twig.
           'in_person_witness' => $witness,
           'in_person_signer'  => $witness !== null ? $assetsign->getExpectedSigner() : null,
           // Issue #275 : onglet « Taper mon nom » sur la page de signature.
           'allow_typed_signature' => (bool) (int) (Config::getForEntity((int) $assetsign->fields['entities_id'])->fields['allow_typed_signature'] ?? 1),
       ];
   }

    /**
     * @param string $signatureImagePng Image PNG encodee en base64 (data URI complet)
     * @throws RuntimeException
     */
    /**
     * @return string|null Le jeton brut du responsable (issue #143), si cette
     *     soumission vient de faire passer la fiche en attente de
     *     contre-signature : jamais utilise par front/sign.php (qui n'en a
     *     pas besoin, cf. NotificationEvent ci-dessous), seulement expose
     *     pour permettre de tester le flux complet de bout en bout sans
     *     dependre d'un e-mail reellement envoye.
     */
   public function submit(string $rawToken, string $signatureImagePng, array $meta): ?string {
       [$assetsign, $token] = $this->loadAndAuthorize($rawToken);

       // Le controle cote client (signature_pad.isEmpty()) ne protege que contre
       // les erreurs d'usage normales ; un appel direct (ou un client modifie)
       // pourrait envoyer n'importe quoi, d'ou cette verification independante.
       SignatureImageValidator::assertValid($signatureImagePng);

       // Issue #275 : la signature par nom tape doit etre autorisee pour l'entite.
      if (($meta['signature_method'] ?? 'drawn') === 'typed'
           && !(int) Config::getForEntity((int) $assetsign->fields['entities_id'])->fields['allow_typed_signature']) {
          throw new \RuntimeException(__('La signature en tapant son nom n\'est pas autorisée pour cette fiche.', 'assetsign'));
      }

       $newCosignerToken = null;
      if ($token->fields['for_cosigner']) {
          $this->submitCosignature($assetsign, $signatureImagePng, $meta);
      } else {
          $newCosignerToken = $this->submitBeneficiarySignature($assetsign, $signatureImagePng, $meta, self::getWitness($token));
      }

       $token->markUsed();

       return $newCosignerToken;
   }

    /**
     * Issue #553 : signature d'une personne sans compte GLPI (ExternalSignController), dont le lien, le
     * code et l'image sont deja verifies. Meme suite que pour un beneficiaire connecte : contre-signature
     * et signature du technicien comprises. Sans session, le signataire est fourni par l'appelant.
     *
     * @param array{ip: string, user_agent: string, signature_method: string, identity_check: string} $meta
     * @param array<string, mixed> $signer
     */
   public function submitExternal(Assetsign $assetsign, string $signatureImagePng, array $meta, array $signer): void {
       $this->submitBeneficiarySignature($assetsign, $signatureImagePng, $meta, null, $signer);
   }

    /**
     * Chemin existant (beneficiaire ou delegue), inchange: sauf a l'issue
     * #143 : si la fiche requiert une contre-signature (cosigner_users_id
     * snapshote par Assetsign::launchWorkflow()), elle passe en attente du
     * responsable (markAwaitingCosignature()) au lieu d'etre consideree
     * signee (markSigned()), et le jeton frais du responsable est retourne.
     */
   private function submitBeneficiarySignature(Assetsign $assetsign, string $signatureImagePng, array $meta, ?array $witness = null, ?array $externalSigner = null): ?string {
       // getActualSigner() (pas getBeneficiary()) : reflete QUI a reellement
       // signe (delegue ou beneficiaire d'origine), cf. son docblock : sans
       // quoi la preuve de signature mentirait des qu'un delegue signe.
       // Signature sur place (issue #152) : la session est celle du technicien
       // temoin, le signataire est donc le signataire ATTENDU (getExpectedSigner()).
       $signer = $externalSigner ?? ($witness !== null ? $assetsign->getExpectedSigner() : $assetsign->getActualSigner());
       $witnessName = $witness !== null
           ? trim(\formatUserName(0, $witness['name'] ?? '', $witness['realname'] ?? '', $witness['firstname'] ?? ''))
           : null;

       $stamper = new SignatureStamper();
       $method = ($meta['signature_method'] ?? 'drawn') === 'typed' ? 'typed' : 'drawn';
       $identityCheck = (string) ($meta['identity_check'] ?? '');
       $result = $stamper->apply($assetsign, $signatureImagePng, $signer, $witnessName, $method, $identityCheck);

       $proof = [
           'signer_name'   => trim(\formatUserName(0, $signer['name'] ?? '', $signer['realname'] ?? '', $signer['firstname'] ?? '')),
           'signer_email'  => $signer['email'] ?? '',
           'ip_address'    => $meta['ip'] ?? '',
           'user_agent'    => $meta['user_agent'] ?? '',
           'document_hash' => $result['hash'],
           'signed_at'     => $result['signed_at'],
           'witness_name'  => $witnessName,
           'signature_method' => $method,
           'identity_check' => $identityCheck,
       ];

       // Issue #482 : passation : l'image est gardee pour le PDF de passation, avant le changement de
       // statut qui peut terminer la passation (Transfer::onStatusChange()).
       Transfer::keepSignature($assetsign, $signatureImagePng);

       $cosignerId = (int) ($assetsign->fields['cosigner_users_id'] ?? 0);
       if ($cosignerId > 0) {
          $assetsign->markAwaitingCosignature($result['path'], $proof, $signatureImagePng);

          // Nouveau jeton, distinct de celui du beneficiaire (deja invalide
          // par markAwaitingCosignature()), pour le responsable : cf.
          // Token::createForAssetsign(), issue #143.
          $config = Config::getForEntity((int) $assetsign->fields['entities_id']);
          $raw = Token::createForAssetsign($assetsign, (int) $config->fields['link_validity_days'], forCosigner: true);
          $assetsign->_current_raw_token = $raw;

          // Notifie ICI (pas dans markAwaitingCosignature()) : le jeton du
          // responsable, cree juste au-dessus, doit deja exister pour que
          // ##assetsign.sign_url## se resolve correctement (cf. le docblock
          // de markAwaitingCosignature()).
          NotificationEvent::raiseEvent('cosignature_requested', $assetsign);

          return $raw;
       }

       // Issue #506 : la signature du technicien de la fiche reste a recueillir : la fiche n'est pas
       // encore signee (ni notification, ni suites de la signature), cf. TechnicianSignature.
       if (TechnicianSignature::isPending($assetsign)) {
           TechnicianSignature::awaitTechnician($assetsign, $result['path'], $proof, [TechnicianSignature::IMAGE_BENEFICIARY => $signatureImagePng], false);
           return null;
       }

       $assetsign->markSigned($result['path'], $proof);
       return null;
   }

    /**
     * Contre-signature (issue #143) : re-rend le PDF avec DEUX signatures -
     * celle du beneficiaire, reconstituee depuis ce qui a ete enregistre a
     * l'etape precedente (cosigner_pending_signature + le proof deja
     * stocke), et celle du responsable, tout juste soumise. Distinct de
     * submitBeneficiarySignature() ci-dessus : SignatureStamper::apply()
     * (via getActualSigner()) ne convient pas ici, la session courante
     * etant TOUJOURS celle du responsable a ce stade, jamais celle du
     * beneficiaire (cf. le docblock de SignatureStamper::applyCosignature()).
     */
   private function submitCosignature(Assetsign $assetsign, string $signatureImagePng, array $meta): void {
       $beneficiaryPendingSignature = (string) ($assetsign->fields['cosigner_pending_signature'] ?? '');
      if ($beneficiaryPendingSignature === '') {
          throw new \RuntimeException(__('La signature du bénéficiaire est introuvable pour cette fiche.', 'assetsign'));
      }

       $beneficiarySignerIdentity = $assetsign->getBeneficiary();
       $beneficiaryProof = Signature::getForAssetsign($assetsign->getID());

       $beneficiarySigner = [
           'signature_image' => $beneficiaryPendingSignature,
           'signed_at'       => $beneficiaryProof['signed_at'] ?? $assetsign->fields['date_mod'],
           'signer_name'     => $beneficiaryProof['signer_name'] ?? trim(\formatUserName(0, $beneficiarySignerIdentity['name'] ?? '', $beneficiarySignerIdentity['realname'] ?? '', $beneficiarySignerIdentity['firstname'] ?? '')),
           'signer_email'    => $beneficiaryProof['signer_email'] ?? ($beneficiarySignerIdentity['email'] ?? ''),
           // Issue #280 : titre GLPI de qui a signe a l'etape beneficiaire (delegue eventuel).
           'signer_title'    => PdfMetadata::signerTitle($assetsign->getExpectedSigner()),
           'identity_check'  => (string) ($beneficiaryProof['identity_check'] ?? ''),
       ];

       $cosignerIdentity = $assetsign->getCosigner() ?? [];
       $signedAt = date('Y-m-d H:i:s');
       $cosignerSigner = [
           'signature_image' => $signatureImagePng,
           'signed_at'       => $signedAt,
           'signer_name'     => trim(\formatUserName(0, $cosignerIdentity['name'] ?? '', $cosignerIdentity['realname'] ?? '', $cosignerIdentity['firstname'] ?? '')),
           'signer_email'    => $cosignerIdentity['email'] ?? '',
           'signer_title'    => PdfMetadata::signerTitle($cosignerIdentity),
       ];

       $stamper = new SignatureStamper();
       $result = $stamper->applyCosignature($assetsign, $beneficiarySigner, $cosignerSigner);

       $cosignerProof = [
           'signer_name'   => $cosignerSigner['signer_name'],
           'signer_email'  => $cosignerSigner['signer_email'],
           'ip_address'    => $meta['ip'] ?? '',
           'user_agent'    => $meta['user_agent'] ?? '',
           'document_hash' => $result['hash'],
           'signed_at'     => $signedAt,
       ];
       // Issue #506 : signature du technicien encore attendue apres la contre-signature.
       if (TechnicianSignature::isPending($assetsign)) {
           TechnicianSignature::awaitTechnician($assetsign, $result['path'], $cosignerProof, [
               TechnicianSignature::IMAGE_BENEFICIARY => $beneficiaryPendingSignature,
               TechnicianSignature::IMAGE_COSIGNER    => $signatureImagePng,
           ], true);
           return;
       }
       $assetsign->markCosigned($result['path'], $cosignerProof);
   }

    /**
     * Auto-delegation par le beneficiaire (ou le delegue actuel) lui-meme,
     * depuis la page de signature (front/sign.php) : cf.
     * Config::enable_self_service_delegation (issue #115). Reserve aux comptes
     * GLPI existants (Assetsign::delegateSignatureTo() rejette tout le reste),
     * jamais un beneficiaire externe/texte libre.
     *
     * @throws RuntimeException si le jeton est invalide, l'utilisateur non
     *                          autorise, le reglage desactive pour l'entite,
     *                          ou si Assetsign::delegateSignatureTo() rejette
     *                          la demande (fiche non modifiable, compte
     *                          delegue introuvable/identique...).
     */
   public function delegateSelfService(string $rawToken, int $delegateUsersId, string $reason): void {
       [$assetsign, $token] = $this->loadAndAuthorize($rawToken);

      // Signatures multiples (issue #143) : pas de delegation pour le role de
      // contre-signataire en V1 (extension possible plus tard, hors perimetre
      // ici) : un responsable hierarchique ne peut pas deleguer sa propre
      // contre-signature depuis cette page.
      if ($token->fields['for_cosigner']) {
          throw new \RuntimeException(__('La délégation n\'est pas disponible pour le rôle de contre-signataire.', 'assetsign'));
      }
      // Signature sur place (issue #152) : la session est celle du technicien, pas du
      // beneficiaire - deleguer depuis cet ecran n'aurait aucun sens.
      if (self::getWitness($token) !== null) {
          throw new \RuntimeException(__('La délégation n\'est pas disponible pour une signature sur place.', 'assetsign'));
      }

      // Seul le beneficiaire D'ORIGINE peut s'auto-deleguer depuis cette page
      // (cf. commentaire de front/sign.php) : assertCurrentUserIsAuthorizedSigner()
      // accepte par conception le beneficiaire OU le delegue courant, ce qui
      // sans ce garde-fou permettrait a un delegue de re-deleguer en chaine
      // (B -> C -> D...) sans que le beneficiaire d'origine n'en soit jamais
      // informe - seul un admin/technicien a vocation a re-deleguer.
       $currentDelegateId = (int) ($assetsign->fields['delegated_users_id'] ?? 0);
      if ($currentDelegateId > 0 && $currentDelegateId === (int) Session::getLoginUserID()) {
          throw new \RuntimeException(__('Seul le bénéficiaire d\'origine peut déléguer la signature depuis cette page.', 'assetsign'));
      }

       $config = Config::getForEntity((int) $assetsign->fields['entities_id']);
      if (!$config->fields['enable_self_service_delegation']) {
          throw new \RuntimeException(__('La délégation n\'est pas activée pour cette entité.', 'assetsign'));
      }
      if (trim($reason) === '') {
          // Motif obligatoire en self-service (contrairement au flux
          // technicien/admin, ou il reste facultatif) : cf. spec issue #115.
          throw new \RuntimeException(__('Le motif de la délégation est obligatoire.', 'assetsign'));
      }

       $assetsign->delegateSignatureTo($delegateUsersId, $reason, (int) Session::getLoginUserID());
   }

    /**
     * Technicien temoin d'un jeton de signature sur place (issue #152), ou null pour un jeton
     * ordinaire.
     */
   private static function getWitness(Token $token): ?array {
       $witnessId = (int) ($token->fields['witness_users_id'] ?? 0);
       $user = new \User();
      if ($witnessId <= 0 || !$user->getFromDB($witnessId)) {
          return null;
      }
       return $user->fields;
   }

    /**
     * Accepte le beneficiaire d'origine (users_id) OU, si une delegation est
     * active, le compte delegue (delegated_users_id) : cf.
     * Assetsign::delegateSignatureTo() (issue #115) : OU, si le jeton porte
     * le role responsable (Token::$for_cosigner, issue #143), le compte
     * contre-signataire (cosigner_users_id).
     *
     * C'est le ROLE DU JETON (pas seulement l'identite de la session) qui
     * determine quelle comparaison appliquer : un jeton "beneficiaire" ne
     * peut jamais autoriser via cosigner_users_id, et reciproquement : sans
     * cette distinction, un beneficiaire qui serait par ailleurs responsable
     * hierarchique d'un AUTRE dossier pourrait par erreur s'auto-autoriser
     * sur cette fiche avec le mauvais jeton.
     */
   private function assertCurrentUserIsAuthorizedSigner(Assetsign $assetsign, Token $token): void {
       $currentUserId = (int) Session::getLoginUserID();

      if ($currentUserId <= 0) {
          // Ne devrait pas arriver (Firewall::STRATEGY_AUTHENTICATED impose deja
          // une session) ; filet de securite si jamais l'appel se fait autrement.
          throw new \RuntimeException(__('Vous devez être connecté pour accéder à ce document.', 'assetsign'));
      }

      // Signature sur place (issue #152) : jeton emis par un technicien pour faire signer le
      // beneficiaire sur SON ecran - seul ce technicien peut l'ouvrir (meme le beneficiaire,
      // qui a son propre lien, ne le peut pas), et seulement tant que la fiche le permet
      // encore (reglage d'entite toujours actif, fiche toujours en attente du beneficiaire).
       $witnessId = (int) ($token->fields['witness_users_id'] ?? 0);
      if ($witnessId > 0) {
         if ($currentUserId !== $witnessId) {
             throw new \RuntimeException(__('Ce document ne correspond pas à votre compte utilisateur.', 'assetsign'));
         }
         if (!$assetsign->canSignInPerson()) {
             throw new \RuntimeException(__('La signature sur place n\'est pas possible pour cette fiche.', 'assetsign'));
         }
          return;
      }

      if ($token->fields['for_cosigner']) {
         if ($currentUserId !== (int) ($assetsign->fields['cosigner_users_id'] ?? 0)) {
             throw new \RuntimeException(__('Ce document ne correspond pas à votre compte utilisateur.', 'assetsign'));
         }
          return;
      }

       $delegateId = (int) ($assetsign->fields['delegated_users_id'] ?? 0);
      if ($currentUserId !== (int) $assetsign->fields['users_id'] && !($delegateId > 0 && $currentUserId === $delegateId)) {
          throw new \RuntimeException(__('Ce document ne correspond pas à votre compte utilisateur.', 'assetsign'));
      }
   }
}
