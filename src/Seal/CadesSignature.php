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

/**
 * Issue #375 : signature CMS détachée au profil CAdES demandé par PAdES de base.
 *
 * L'extension OpenSSL de PHP sait produire un CMS (openssl_cms_sign()), mais y met toujours l'attribut
 * signing-time, interdit par PAdES, sans l'attribut signing-certificate-v2, obligatoire, et ne sait
 * pas ajouter un horodatage. L'enveloppe est donc écrite ici ; l'empreinte et la signature elles-mêmes
 * restent calculées par hash() et openssl_sign().
 *
 * Références :
 * - ETSI EN 319 142-1 V1.2.1 (2024-01), article 6.3 et tableau 1 :
 *   https://www.etsi.org/deliver/etsi_en/319100_319199/31914201/01.02.01_60/en_31914201v010201p.pdf
 * - ETSI EN 319 122-1 V1.3.1, article 5.2.2.3 (signing-certificate-v2) et 5.3 (signature-time-stamp) ;
 * - RFC 5652 (CMS), RFC 5035 (ESSCertIDv2), RFC 5754 (identifiants SHA-2) : https://www.rfc-editor.org
 */
final class CadesSignature
{
   public const OID_DATA                = '1.2.840.113549.1.7.1';
   public const OID_SIGNED_DATA         = '1.2.840.113549.1.7.2';
   public const OID_CONTENT_TYPE        = '1.2.840.113549.1.9.3';
   public const OID_MESSAGE_DIGEST      = '1.2.840.113549.1.9.4';
   public const OID_SIGNING_CERTIFICATE = '1.2.840.113549.1.9.16.2.12';
   public const OID_SIGNING_CERT_V2     = '1.2.840.113549.1.9.16.2.47';
   public const OID_TIMESTAMP           = '1.2.840.113549.1.9.16.2.14';
   public const OID_SHA256              = '2.16.840.1.101.3.4.2.1';
   private const OID_SHA256_RSA         = '1.2.840.113549.1.1.11';
   private const OID_SHA256_ECDSA       = '1.2.840.10045.4.3.2';

   private function __construct(
      private readonly SealCertificate $certificate,
      private readonly string $signedAttributes,
      public readonly string $value,
   ) {
   }

   /** Signe l'empreinte SHA-256 du document. */
   public static function sign(string $digest, SealCertificate $certificate): self {
      $attribute = static fn (string $oid, string $value): string
         => Der::sequence(Der::oid($oid), Der::setOf($value));
      // Algorithme SHA-256 omis : c'est la valeur par défaut d'ESSCertIDv2, que le DER interdit d'écrire.
      $certId = Der::sequence(Der::octets(hash('sha256', $certificate->der(), true)));
      $attributes = Der::sorted([
         $attribute(self::OID_CONTENT_TYPE, Der::oid(self::OID_DATA)),
         $attribute(self::OID_MESSAGE_DIGEST, Der::octets($digest)),
         $attribute(self::OID_SIGNING_CERT_V2, Der::sequence(Der::sequence($certId))),
      ]);

      // La signature porte sur le codage SET des attributs (RFC 5652, article 5.4).
      $value = '';
      if (!openssl_sign(Der::encode(Der::SET, $attributes), $value, $certificate->privateKey(), OPENSSL_ALGO_SHA256)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('signing_failed');
      }

      return new self($certificate, $attributes, $value);
   }

   /** SignedData en DER, avec le jeton d'horodatage de la signature s'il est fourni. */
   public function toDer(?string $timestampToken = null): string {
      $sha256 = Der::sequence(Der::oid(self::OID_SHA256));
      $algorithm = $this->certificate->isRsa()
         ? Der::sequence(Der::oid(self::OID_SHA256_RSA), Der::null())
         : Der::sequence(Der::oid(self::OID_SHA256_ECDSA));
      $signerInfo = Der::integer("\x01")
         . $this->certificate->issuerAndSerial()
         . $sha256
         . Der::encode(Der::CONTEXT_0, $this->signedAttributes)
         . $algorithm
         . Der::octets($this->value);
      if ($timestampToken !== null) {
         $signerInfo .= Der::encode(
            Der::CONTEXT_1,
            Der::sequence(Der::oid(self::OID_TIMESTAMP), Der::setOf($timestampToken))
         );
      }

      $signedData = Der::sequence(
         Der::integer("\x01"),
         Der::setOf($sha256),
         Der::sequence(Der::oid(self::OID_DATA)),
         Der::encode(Der::CONTEXT_0, Der::sorted($this->certificate->allDer())),
         Der::setOf(Der::sequence($signerInfo)),
      );

      return Der::sequence(Der::oid(self::OID_SIGNED_DATA), Der::encode(Der::CONTEXT_0, $signedData));
   }
}
