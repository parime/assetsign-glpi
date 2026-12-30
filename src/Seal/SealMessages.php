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

namespace GlpiPlugin\Assetsign\Seal;

use GlpiPlugin\Assetsign\Compat\Http;

/** Issue #375 : texte affiché pour chaque code d'échec (SealException). */
final class SealMessages
{
   public static function label(string $reason): string {
      return match ($reason) {
         // Fichier importé.
         'file_not_pkcs12'           => __('Ce fichier n\'est pas un certificat au format PKCS#12 (.p12 ou .pfx).', 'assetsign'),
         'wrong_password'            => __('Mot de passe du certificat incorrect.', 'assetsign'),
         'legacy_encryption'         => __('Ce fichier utilise un chiffrement ancien, refusé par OpenSSL : exportez de nouveau le certificat en choisissant le chiffrement AES-256.', 'assetsign'),
         'key_missing'               => __('Le fichier ne contient pas à la fois le certificat et sa clé privée.', 'assetsign'),
         'key_mismatch'              => __('La clé privée ne correspond pas au certificat.', 'assetsign'),
         'key_type'                  => __('Type de clé non pris en charge : utilisez une clé RSA ou à courbe elliptique (EC).', 'assetsign'),
         'key_too_short'             => __('Clé trop courte : au moins 2048 bits en RSA, 256 bits à courbe elliptique.', 'assetsign'),
         'certificate_invalid'       => __('Certificat illisible.', 'assetsign'),
         'certificate_expired'       => __('Le certificat a expiré.', 'assetsign'),
         'certificate_not_yet_valid' => __('Le certificat n\'est pas encore valable.', 'assetsign'),
         'certificate_usage'         => __('Ce certificat n\'est pas prévu pour signer (usage de la clé).', 'assetsign'),
         // Scellement.
         'certificate_missing'       => __('Aucun certificat enregistré.', 'assetsign'),
         'key_unreadable'            => __('La clé privée enregistrée est illisible : importez de nouveau le certificat.', 'assetsign'),
         'pdf_unsupported',
         'pdf_encrypted'             => __('La structure du PDF ne permet pas de le sceller.', 'assetsign'),
         // Contrôle.
         'seal_missing'              => __('Le PDF ne contient pas de scellement.', 'assetsign'),
         'content_modified'          => __('Le PDF a été modifié après son scellement.', 'assetsign'),
         'signature_invalid'         => __('La signature du scellement est fausse.', 'assetsign'),
         'signer_certificate'        => __('Le scellement n\'a pas été fait avec le certificat attendu.', 'assetsign'),
         // Horodatage.
         'timestamp_refused'         => __('Le service d\'horodatage a refusé la demande.', 'assetsign'),
         'timestamp_unreachable'     => __('Le service d\'horodatage n\'a pas répondu correctement (détail dans le journal assetsign).', 'assetsign'),
         'timestamp_skipped'         => __('Le service d\'horodatage était trop lent ou en panne pour les fiches précédentes : il n\'a pas été rappelé.', 'assetsign'),
         'timestamp_too_large'       => __('La réponse du service d\'horodatage est trop volumineuse.', 'assetsign'),
         'timestamp_mismatch'        => __('La réponse du service d\'horodatage ne correspond pas à la demande.', 'assetsign'),
         'timestamp_certificate'     => __('Le certificat du service d\'horodatage n\'est pas prévu pour horodater, ou n\'est plus valable.', 'assetsign'),
         'timestamp_reply'           => __('La réponse du service d\'horodatage est illisible.', 'assetsign'),
         'unsupported_algorithm'     => __('Algorithme de signature non pris en charge.', 'assetsign'),
         'url_credentials'           => __('L\'adresse du service d\'horodatage ne doit contenir ni identifiant ni mot de passe.', 'assetsign'),
         'url_too_long'              => __('Adresse trop longue (255 caractères au plus).', 'assetsign'),
         Http::ERROR_SCHEME,
         Http::ERROR_HOST,
         Http::ERROR_INTERNAL,
         Http::ERROR_ALLOWLIST,
         Http::ERROR_GLPI_CONTEXT,
         Http::ERROR_REDIRECT        => Http::getErrorMessage($reason),
         default                     => __('Erreur technique pendant le scellement (détail dans le journal assetsign).', 'assetsign'),
      };
   }
}
