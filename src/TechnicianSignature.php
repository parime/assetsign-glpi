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

namespace GlpiPlugin\Assetsign;

use GlpiPlugin\Assetsign\Pdf\PdfMetadata;
use GlpiPlugin\Assetsign\Pdf\SignatureImageValidator;
use GlpiPlugin\Assetsign\Pdf\SignatureStamper;
use NotificationEvent;
use Session;

/**
 * Issue #506 : signature du technicien de la fiche sur les attributions et les restitutions, en
 * option par entite (Config::technician_signature_handover / technician_signature_return).
 *
 * Le technicien signe TOUJOURS en dernier, depuis la fiche, deja connecte (sans jeton ni e-mail),
 * avec le meme pave de signature que les fiches de maintenance (technician_signature_edit.html.twig).
 * Deroulement :
 * - au lancement, l'exigence est figee sur la fiche (technician_signature_required), comme le
 *   contre-signataire (cf. Assetsign::launchWorkflow()) : changer le reglage ensuite ne modifie
 *   pas une fiche deja envoyee ;
 * - quand le beneficiaire (puis le responsable eventuel) a signe, awaitTechnician() remplace
 *   markSigned()/markCosigned() : PDF intermediaire joint et preuve enregistree comme avant, mais
 *   statut Assetsign::STATUS_AWAITING_TECHNICIAN, aucune notification « signee » ;
 * - sign() produit le PDF final (toutes les signatures, chacune avec sa preuve), et seulement alors
 *   la fiche devient STATUS_SIGNED (notification, ticket lie, desaffectation d'une restitution...).
 *
 * Reglage desactive (ou fiche lancee avant son activation) : technician_signature_required = 0,
 * aucun de ces chemins n'est emprunte, le comportement est strictement celui d'avant.
 */
final class TechnicianSignature
{
    /** Cles des images conservees (technician_pending_images) jusqu'a la signature du technicien. */
   public const IMAGE_BENEFICIARY = 'beneficiary';
   public const IMAGE_COSIGNER    = 'cosigner';

    /** Reglage de l'entite pour ce type de fiche (attribution, restitution ; jamais les autres). */
   public static function isEnabledFor(Config $config, int $type): bool {
       $field = match ($type) {
           Assetsign::TYPE_HANDOVER => 'technician_signature_handover',
           Assetsign::TYPE_RETURN   => 'technician_signature_return',
           default                  => null,
       };
       return $field !== null && !empty($config->fields[$field]);
   }

    /**
     * Fige l'exigence sur la fiche au lancement. Sans technicien sur la fiche, personne ne pourrait
     * signer : la fiche reste alors a une signature, comme avant (meme regle que le contre-signataire
     * absent).
     */
   public static function snapshotAtLaunch(Assetsign $assetsign, Config $config): void {
      if (!self::isEnabledFor($config, (int) $assetsign->fields['type']) || (int) ($assetsign->fields['users_id_tech'] ?? 0) <= 0) {
          return;
      }
       $assetsign->update(['id' => $assetsign->getID(), 'technician_signature_required' => 1]);
   }

    /** Vrai si la fiche exige encore la signature de son technicien. */
   public static function isPending(Assetsign $assetsign): bool {
       return (int) ($assetsign->fields['technician_signature_required'] ?? 0) === 1
           && (int) ($assetsign->fields['document_id_techsigned'] ?? 0) === 0;
   }

    /**
     * Les autres signatures sont recueillies : la fiche passe en attente du technicien au lieu
     * d'etre signee. Les images des signatures deja faites sont conservees le temps de l'attente :
     * le PDF final est re-rendu en entier (cf. SignatureStamper), sans elles elles disparaitraient.
     *
     * @param array<string, mixed> $proof preuve de la signature qui vient d'etre faite
     * @param array<string, string> $images images des signatures deja faites (IMAGE_*)
     */
   public static function awaitTechnician(Assetsign $assetsign, string $signedPdfPath, array $proof, array $images, bool $afterCosignature): void {
       $document = $assetsign->attachDocument(
           $signedPdfPath,
           $assetsign->getDocumentTitle() . ($afterCosignature ? ' [contre-signée]' : ' [signée bénéficiaire]')
       );

       Signature::recordProofForAssetsign($assetsign, $proof);

       $assetsign->update([
           'id'                                                   => $assetsign->getID(),
           'status'                                               => Assetsign::STATUS_AWAITING_TECHNICIAN,
           $afterCosignature ? 'document_id_cosigned' : 'document_id_signed' => $document->getID(),
           'technician_pending_images'                            => (string) json_encode($images),
           'cosigner_pending_signature'                           => '',
       ]);

       Token::invalidateForAssetsign($assetsign->getID());
   }

    /**
     * Seul le technicien de la fiche peut la signer, et seulement quand elle l'attend. Le plugin n'a
     * pas de notion de signature du technicien par un autre compte : aucune exception.
     */
   public static function canSign(Assetsign $assetsign, int $usersId): bool {
       return $usersId > 0
           && (int) $assetsign->fields['status'] === Assetsign::STATUS_AWAITING_TECHNICIAN
           && self::isPending($assetsign)
           && $usersId === (int) ($assetsign->fields['users_id_tech'] ?? 0);
   }

    /**
     * Signature du technicien connecte : PDF final avec toutes les signatures et leurs preuves,
     * puis la fiche devient signee.
     *
     * @param array{ip?: string, user_agent?: string} $meta
     * @throws \RuntimeException si l'utilisateur connecte n'est pas le technicien attendu ou si la
     *                           signature est vide/invalide
     */
   public static function sign(Assetsign $assetsign, string $signatureImagePng, array $meta): void {
      if (!self::canSign($assetsign, (int) Session::getLoginUserID())) {
          throw new \RuntimeException(__('Seul le technicien de la fiche peut la signer, une fois les autres signatures recueillies.', 'assetsign'));
      }
      // Issue #323 : colis en route : la fiche ne se termine qu'apres la reception et le controle.
      if (ReturnShipment::blocksTechnicianSignature($assetsign)) {
          throw new \RuntimeException(__('Enregistrez d\'abord la réception du colis et terminez le contrôle du retour.', 'assetsign'));
      }
       SignatureImageValidator::assertValid($signatureImagePng);

       $images = json_decode((string) ($assetsign->fields['technician_pending_images'] ?? ''), true);
      if (!is_array($images) || (string) ($images[self::IMAGE_BENEFICIARY] ?? '') === '') {
          throw new \RuntimeException(__('La signature du bénéficiaire est introuvable pour cette fiche.', 'assetsign'));
      }

       $previous = array_values(Signature::getAllForAssetsign($assetsign->getID()));
       $beneficiaryProof = $previous[0] ?? [];
       $beneficiarySigner = [
           'signature_image'  => (string) $images[self::IMAGE_BENEFICIARY],
           'signed_at'        => (string) ($beneficiaryProof['signed_at'] ?? ''),
           'signer_name'      => (string) ($beneficiaryProof['signer_name'] ?? ''),
           'signer_email'     => (string) ($beneficiaryProof['signer_email'] ?? ''),
           'signer_title'     => PdfMetadata::signerTitle($assetsign->getExpectedSigner()),
           'witness_name'     => $beneficiaryProof['witness_name'] ?? null,
           'signature_method' => (string) ($beneficiaryProof['signature_method'] ?? Signature::METHOD_DRAWN),
           'identity_check'   => (string) ($beneficiaryProof['identity_check'] ?? ''),
       ];

       $cosignerSigner = null;
       $cosignerProof = $previous[1] ?? null;
       if ((string) ($images[self::IMAGE_COSIGNER] ?? '') !== '' && $cosignerProof !== null) {
           $cosignerSigner = [
               'signature_image' => (string) $images[self::IMAGE_COSIGNER],
               'signed_at'       => (string) $cosignerProof['signed_at'],
               'signer_name'     => (string) ($cosignerProof['signer_name'] ?? ''),
               'signer_email'    => (string) ($cosignerProof['signer_email'] ?? ''),
               'signer_title'    => PdfMetadata::signerTitle($assetsign->getCosigner()),
           ];
       }

       $technician = new \User();
       $technician->getFromDB((int) $assetsign->fields['users_id_tech']);
       $signedAt = date('Y-m-d H:i:s');
       $technicianSigner = [
           'signature_image' => $signatureImagePng,
           'signed_at'       => $signedAt,
           'signer_name'     => PdfMetadata::personName($technician->fields),
           'signer_email'    => (string) ($technician->getDefaultEmail() ?: ''),
           'signer_title'    => PdfMetadata::signerTitle($technician->fields),
       ];

       $proofs = [];
       foreach ($previous as $index => $row) {
           $proofs[] = [
               'role'          => $index === 0 ? self::IMAGE_BENEFICIARY : self::IMAGE_COSIGNER,
               'signer_name'   => (string) ($row['signer_name'] ?? ''),
               'ip_address'    => (string) ($row['ip_address'] ?? ''),
               'signed_at'     => (string) ($row['signed_at'] ?? ''),
               'document_hash' => (string) ($row['document_hash'] ?? ''),
           ];
       }
       // Empreinte du PDF final : connue seulement apres son rendu, elle figure dans la preuve
       // enregistree (et sur la fiche), pas dans le document lui-meme.
       $proofs[] = [
           'role'          => Signature::ROLE_TECHNICIAN,
           'signer_name'   => $technicianSigner['signer_name'],
           'ip_address'    => (string) ($meta['ip'] ?? ''),
           'signed_at'     => $signedAt,
           'document_hash' => '',
       ];

       $result = (new SignatureStamper())->applyTechnicianSignature($assetsign, $beneficiarySigner, $cosignerSigner, $technicianSigner, $proofs);

       $document = $assetsign->attachDocument($result['path'], $assetsign->getDocumentTitle() . ' [signée]');
       Signature::recordProofForAssetsign($assetsign, [
           'signer_name'   => $technicianSigner['signer_name'],
           'signer_email'  => $technicianSigner['signer_email'],
           'ip_address'    => (string) ($meta['ip'] ?? ''),
           'user_agent'    => (string) ($meta['user_agent'] ?? ''),
           'document_hash' => $result['hash'],
           'signed_at'     => $signedAt,
           'signer_role'   => Signature::ROLE_TECHNICIAN,
       ]);

       $assetsign->update([
           'id'                        => $assetsign->getID(),
           'status'                    => Assetsign::STATUS_SIGNED,
           'document_id_techsigned'    => $document->getID(),
           'date_signed'               => $signedAt,
           'technician_pending_images' => '',
       ]);
       $assetsign->notifyLinkedTicket((int) $document->getID());
       NotificationEvent::raiseEvent('signed', $assetsign);
   }

    /**
     * Une fiche en attente du technicien ne reste jamais bloquee (technicien parti, desactive...) :
     * qui peut deja modifier la fiche (droit de modification des attributions ET fiche modifiable
     * dans ses entites, aucun contournement) peut reattribuer le technicien ou annuler la fiche.
     */
   public static function canManage(Assetsign $assetsign): bool {
       return (int) $assetsign->fields['status'] === Assetsign::STATUS_AWAITING_TECHNICIAN
           && Session::haveRight(Assetsign::$rightname, UPDATE)
           && $assetsign->can($assetsign->getID(), UPDATE);
   }

    /**
     * Reattribue la signature a un autre technicien : compte actif, non supprime, avec acces a
     * l'entite de la fiche, autre que le beneficiaire. Trace dans l'historique de la fiche.
     *
     * @throws \RuntimeException si l'action n'est pas permise ou le compte pas valable
     */
   public static function reassign(Assetsign $assetsign, int $usersId): void {
      if (!self::canManage($assetsign)) {
          throw new \RuntimeException(__('Vous ne pouvez pas modifier cette fiche.', 'assetsign'));
      }
       $previousId = (int) ($assetsign->fields['users_id_tech'] ?? 0);
       $technician = new \User();
      if ($usersId <= 0 || !$technician->getFromDB($usersId)
           || empty($technician->fields['is_active']) || !empty($technician->fields['is_deleted'])
       ) {
          throw new \RuntimeException(__('Choisissez un compte actif.', 'assetsign'));
      }
      if ($usersId === $previousId || $usersId === (int) $assetsign->fields['users_id']) {
          throw new \RuntimeException(__('Choisissez un autre technicien que le technicien actuel et le bénéficiaire.', 'assetsign'));
      }
      if (!in_array((int) $assetsign->fields['entities_id'], \Profile_User::getUserEntities($usersId, true), true)) {
          throw new \RuntimeException(__('Ce compte n\'a pas accès à l\'entité de la fiche.', 'assetsign'));
      }

       $assetsign->update(['id' => $assetsign->getID(), 'users_id_tech' => $usersId]);
       self::history($assetsign, sprintf(
           __('Signature du technicien réattribuée : %1$s remplace %2$s', 'assetsign'),
           PdfMetadata::personName($technician->fields),
           $previousId > 0 ? (string) \User::getFriendlyNameById($previousId) : '-'
       ));
   }

    /**
     * Annule une fiche en attente du technicien (cancelRequest() ne s'applique qu'aux fiches encore
     * modifiables). Les PDF et preuves deja enregistres restent ; les images conservees sont effacees.
     *
     * @throws \RuntimeException si l'action n'est pas permise
     */
   public static function cancel(Assetsign $assetsign): void {
      if (!self::canManage($assetsign)) {
          throw new \RuntimeException(__('Vous ne pouvez pas modifier cette fiche.', 'assetsign'));
      }
       $assetsign->update([
           'id'                        => $assetsign->getID(),
           'status'                    => Assetsign::STATUS_CANCELLED,
           'technician_pending_images' => '',
       ]);
       self::history($assetsign, __('Fiche annulée alors qu\'elle attendait la signature du technicien', 'assetsign'));
   }

   private static function history(Assetsign $assetsign, string $message): void {
       \Log::history($assetsign->getID(), Assetsign::class, ['0', '', $message], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);
       $itemtype = (string) $assetsign->fields['itemtype'];
      if ($itemtype !== '' && (int) $assetsign->fields['items_id'] > 0) {
          \Log::history((int) $assetsign->fields['items_id'], $itemtype, ['0', '', $message], 0, \Log::HISTORY_LOG_SIMPLE_MESSAGE);
      }
   }

    /**
     * PDF signe a remettre au beneficiaire (« Mon materiel », documents signes) : le PDF final une
     * fois le technicien signe, sinon celui que le beneficiaire a signe (comme avant).
     *
     * @param array<string, mixed> $fields ligne de glpi_plugin_assetsign_assetsigns
     */
   public static function signedDocumentId(array $fields): int {
       $final = (int) ($fields['document_id_techsigned'] ?? 0);
       return $final > 0 ? $final : (int) ($fields['document_id_signed'] ?? 0);
   }

    /**
     * Donnees du bloc « Signature du technicien » de la fiche, ou null si la fiche ne l'exige pas.
     *
     * @return array{name: string, pending: bool, can_sign: bool, signed: bool}|null
     */
   public static function getDisplayData(Assetsign $assetsign): ?array {
      if ((int) ($assetsign->fields['technician_signature_required'] ?? 0) !== 1) {
          return null;
      }
       $technician = new \User();
       $name = $technician->getFromDB((int) ($assetsign->fields['users_id_tech'] ?? 0))
           ? PdfMetadata::personName($technician->fields)
           : '';
       return [
           'name'     => $name,
           'pending'  => (int) $assetsign->fields['status'] === Assetsign::STATUS_AWAITING_TECHNICIAN,
           'can_sign' => self::canSign($assetsign, (int) Session::getLoginUserID()),
           'can_manage' => self::canManage($assetsign),
           'signed'   => (int) ($assetsign->fields['document_id_techsigned'] ?? 0) > 0,
       ];
   }
}
