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

namespace GlpiPlugin\Assetsign\Pdf;

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\DocumentSeal;

/**
 * Produit le PDF final signe : plutot que de superposer une image sur un PDF
 * deja fige (calque via FPDI, sensible au positionnement en points/pixels),
 * on re-rend le meme gabarit Twig en y injectant l'image de signature et les
 * metadonnees d'horodatage : le resultat est un document final, aplati,
 * strictement equivalent visuellement au PDF non signe plus la signature.
 */
final class SignatureStamper
{
   public function __construct(private readonly HandoverPdfBuilder $builder = new HandoverPdfBuilder()) {
   }

    /**
     * @return array{path:string,hash:string,signed_at:string} chemin du PDF final (dans GLPI_TMP_DIR), son empreinte SHA-256 et l'horodatage de signature
     */
    /**
     * $signer : identite du signataire si l'appelant la connait deja (signature sur place,
     * issue #152, ou la session est celle du technicien) ; a defaut, getActualSigner().
     * $witnessName : technicien en presence duquel la signature a ete recueillie, mentionne
     * sur le PDF (null pour une signature depuis la propre session du signataire).
     */
   public function apply(\GlpiPlugin\Assetsign\Assetsign $assetsign, string $signaturePngDataUrl, ?array $signer = null, ?string $witnessName = null, string $signatureMethod = 'drawn', string $identityCheck = ''): array {
       $signedAt = date('Y-m-d H:i:s');

       // getActualSigner() (pas le beneficiaire d'origine systematiquement) :
       // reflete qui a REELLEMENT signe (cf. son docblock, issue #115) : sans
       // quoi la ligne "Signataire" du PDF final resterait fausse des qu'un
       // delegue signe a la place du beneficiaire d'origine.
       $signer ??= $assetsign->getActualSigner();

       \GlpiPlugin\Assetsign\GeneralTerms::noteCharterAtSignature($assetsign); // issue #622
       $html = $this->builder->renderHtml($assetsign, [
           'signature_image' => $signaturePngDataUrl,
           'signed_at'       => $signedAt,
           'signer_name'     => trim(\formatUserName(0, $signer['name'] ?? '', $signer['realname'] ?? '', $signer['firstname'] ?? '')),
           'signer_email'    => $signer['email'] ?? '',
           // Issue #280 : titre GLPI du signataire, sous la signature (« Utilisateur » a defaut).
           'signer_title'    => PdfMetadata::signerTitle($signer),
           'witness_name'    => $witnessName,
           'signature_method' => $signatureMethod,
           'identity_check'  => $identityCheck,
       ]);

       $protect = (bool) Config::getForEntity((int) $assetsign->fields['entities_id'])->fields['protect_pdf'];
       $binary = $this->builder->renderPdf($html, $protect, $this->builder->metadataFor($assetsign, PdfMetadata::personName($signer)));
       // Issue #375 : scellement en dernier, juste avant l'empreinte de la preuve.
       $binary = DocumentSeal::sealSheet($assetsign, $binary, $this->builder->stringCipher());
       $hash = hash('sha256', $binary);

       $path = GLPI_TMP_DIR . '/assetsign_signed_' . bin2hex(random_bytes(16)) . '.pdf';
       file_put_contents($path, $binary);

       return ['path' => $path, 'hash' => $hash, 'signed_at' => $signedAt];
   }

    /**
     * Rend le PDF final a DEUX signatures (issue #143), lors de la
     * contre-signature. Distincte de apply() ci-dessus : PAS de resolution
     * automatique via getActualSigner() (qui compare l'identite de la
     * session courante a delegated_users_id : inadaptee ici, la session
     * courante est TOUJOURS le responsable a cette etape, jamais le
     * beneficiaire). Les deux identites sont donc fournies explicitement par
     * l'appelant (SignController::submit()) : celle du beneficiaire,
     * reconstituee depuis ce qui a ete enregistre a l'etape precedente
     * (cosigner_pending_signature + la preuve de signature deja stockee),
     * et celle du responsable, tout juste soumise.
     *
     * @param array{signature_image:string,signed_at:string,signer_name:string,signer_email:string,signer_title?:string,identity_check?:string} $beneficiarySigner
     * @param array{signature_image:string,signed_at:string,signer_name:string,signer_email:string,signer_title?:string} $cosignerSigner
     * @return array{path:string,hash:string,signed_at:string}
     */
   public function applyCosignature(\GlpiPlugin\Assetsign\Assetsign $assetsign, array $beneficiarySigner, array $cosignerSigner): array {
       $html = $this->builder->renderHtml($assetsign, $beneficiarySigner + ['cosigner' => $cosignerSigner]);

       $protect = (bool) Config::getForEntity((int) $assetsign->fields['entities_id'])->fields['protect_pdf'];
       // Issue #280 : sujet = les deux signataires.
       $signers = implode(', ', array_filter([$beneficiarySigner['signer_name'], $cosignerSigner['signer_name']]));
       $binary = $this->builder->renderPdf($html, $protect, $this->builder->metadataFor($assetsign, $signers));
       // Issue #375 : scellement en dernier, juste avant l'empreinte de la preuve.
       $binary = DocumentSeal::sealSheet($assetsign, $binary, $this->builder->stringCipher());
       $hash = hash('sha256', $binary);

       $path = GLPI_TMP_DIR . '/assetsign_cosigned_' . bin2hex(random_bytes(16)) . '.pdf';
       file_put_contents($path, $binary);

       return ['path' => $path, 'hash' => $hash, 'signed_at' => $cosignerSigner['signed_at']];
   }

    /**
     * Issue #506 : PDF final signe par le technicien de la fiche, toujours en dernier. Comme
     * applyCosignature(), tout le gabarit est re-rendu : les signatures deja recueillies
     * (beneficiaire, responsable eventuel) sont reinjectees depuis leurs images conservees et leurs
     * preuves enregistrees, puis la signature du technicien et le tableau des preuves s'ajoutent.
     *
     * @param array<string, mixed> $beneficiarySigner variables de la signature du beneficiaire (cf. apply())
     * @param array<string, mixed>|null $cosignerSigner signature du responsable, si la fiche en avait une
     * @param array{signature_image:string,signed_at:string,signer_name:string,signer_email:string,signer_title:string} $technicianSigner
     * @param list<array{role:string,signer_name:string,ip_address:string,signed_at:string,document_hash:string}> $proofs
     * @return array{path:string,hash:string,signed_at:string}
     */
   public function applyTechnicianSignature(
       \GlpiPlugin\Assetsign\Assetsign $assetsign,
       array $beneficiarySigner,
       ?array $cosignerSigner,
       array $technicianSigner,
       array $proofs
   ): array {
       $html = $this->builder->renderHtml($assetsign, $beneficiarySigner + [
           'cosigner'         => $cosignerSigner,
           'technician'       => $technicianSigner,
           'signature_proofs' => $proofs,
       ]);

       $protect = (bool) Config::getForEntity((int) $assetsign->fields['entities_id'])->fields['protect_pdf'];
       $signers = implode(', ', array_filter([
           (string) ($beneficiarySigner['signer_name'] ?? ''),
           (string) ($cosignerSigner['signer_name'] ?? ''),
           $technicianSigner['signer_name'],
       ]));
       $binary = $this->builder->renderPdf($html, $protect, $this->builder->metadataFor($assetsign, $signers));
       // Issue #375 : scellement en dernier, juste avant l'empreinte de la preuve.
       $binary = DocumentSeal::sealSheet($assetsign, $binary, $this->builder->stringCipher());
       $hash = hash('sha256', $binary);

       $path = GLPI_TMP_DIR . '/assetsign_techsigned_' . bin2hex(random_bytes(16)) . '.pdf';
       file_put_contents($path, $binary);

       return ['path' => $path, 'hash' => $hash, 'signed_at' => $technicianSigner['signed_at']];
   }
}
