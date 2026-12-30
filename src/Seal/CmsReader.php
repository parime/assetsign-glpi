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
 * Issue #375 : lecture et contrôle d'un CMS SignedData à signataire unique (RFC 5652) : notre
 * scellement, ou le jeton d'une autorité d'horodatage. Le certificat du signataire est retrouvé par
 * l'attribut signing-certificate (RFC 5035, RFC 5816), pas seulement par son nom.
 *
 * La chaîne de confiance n'est pas contrôlée ici : ce contrôle prouve que rien n'a changé depuis la
 * signature du certificat contenu, pas que ce certificat vient d'une autorité reconnue.
 */
final class CmsReader
{
   private const DIGESTS = [
      '2.16.840.1.101.3.4.2.1' => 'sha256',
      '2.16.840.1.101.3.4.2.2' => 'sha384',
      '2.16.840.1.101.3.4.2.3' => 'sha512',
   ];

   /** Algorithmes de signature acceptés : empreinte imposée, ou null si elle vient de digestAlgorithm. */
   private const SIGNATURES = [
      '1.2.840.113549.1.1.1'  => null,
      '1.2.840.113549.1.1.11' => 'sha256',
      '1.2.840.113549.1.1.12' => 'sha384',
      '1.2.840.113549.1.1.13' => 'sha512',
      '1.2.840.10045.4.3.2'   => 'sha256',
      '1.2.840.10045.4.3.3'   => 'sha384',
      '1.2.840.10045.4.3.4'   => 'sha512',
   ];

   /** @param array<string, Der> $unsignedAttributes première valeur de chaque attribut non signé */
   private function __construct(
      public readonly string $contentType,
      public readonly string $content,
      public readonly string $certificateDer,
      public readonly string $signatureValue,
      public readonly array $unsignedAttributes,
   ) {
   }

   /**
    * @param string|null $detachedContent contenu signé quand il n'est pas dans le CMS (PDF)
    */
   public static function verify(string $der, ?string $detachedContent = null): self {
      $contentInfo = Der::parse($der)->expect(Der::SEQUENCE);
      if ($contentInfo->child(0, Der::OID)->toOid() !== CadesSignature::OID_SIGNED_DATA) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_cms');
      }
      $signedData = $contentInfo->child(1, Der::CONTEXT_0)->child(0, Der::SEQUENCE)->children();
      $encapsulated = ($signedData[2] ?? self::reject('invalid_cms'))->expect(Der::SEQUENCE)->children();
      $contentType = ($encapsulated[0] ?? self::reject('invalid_cms'))->toOid();
      if ($detachedContent === null) {
         $content = ($encapsulated[1] ?? self::reject('invalid_cms'))
            ->expect(Der::CONTEXT_0)->child(0, Der::OCTET_STRING)->content;
      } else {
         $content = $detachedContent;
      }

      $certificates = [];
      foreach (array_slice($signedData, 3) as $field) {
         if ($field->tag === Der::CONTEXT_0) {
            $certificates = array_map(static fn (Der $node): string => $node->raw, $field->children());
         }
      }
      $signers = end($signedData)->expect(Der::SET)->children();
      if (count($signers) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_cms');
      }

      return self::verifySigner($signers[0]->expect(Der::SEQUENCE), $contentType, $content, $certificates);
   }

   /** @param list<string> $certificates */
   private static function verifySigner(Der $signer, string $contentType, string $content, array $certificates): self {
      $fields = $signer->children();
      if (count($fields) < 6) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_cms');
      }
      $digest = self::DIGESTS[$fields[2]->child(0, Der::OID)->toOid()] ?? self::reject('unsupported_algorithm');
      $signed = self::attributes($fields[3]->expect(Der::CONTEXT_0));
      if (($signed[CadesSignature::OID_CONTENT_TYPE] ?? self::reject('invalid_cms'))->toOid() !== $contentType) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_cms');
      }
      $expected = ($signed[CadesSignature::OID_MESSAGE_DIGEST] ?? self::reject('invalid_cms'))
         ->expect(Der::OCTET_STRING)->content;
      if (!hash_equals($expected, hash($digest, $content, true))) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('content_modified');
      }

      $certificate = self::signingCertificate($signed, $certificates);
      if ($fields[1]->tag === Der::SEQUENCE && $fields[1]->raw !== SealCertificate::issuerAndSerialOf($certificate)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('signer_certificate');
      }

      $algorithm = $fields[4]->child(0, Der::OID)->toOid();
      if (!array_key_exists($algorithm, self::SIGNATURES)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('unsupported_algorithm');
      }
      $signature = $fields[5]->expect(Der::OCTET_STRING)->content;
      $attributes = Der::encode(Der::SET, $fields[3]->content);
      $key = @openssl_pkey_get_public(SealCertificate::derToPem($certificate));
      if ($key === false || openssl_verify($attributes, $signature, $key, self::SIGNATURES[$algorithm] ?? $digest) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('signature_invalid');
      }

      return new self(
         $contentType,
         $content,
         $certificate,
         $signature,
         isset($fields[6]) ? self::attributes($fields[6]->expect(Der::CONTEXT_1)) : [],
      );
   }

   private static function reject(string $reason): never {
      throw new \GlpiPlugin\Assetsign\Seal\SealException($reason);
   }

   /** @return array<string, Der> première valeur de chaque attribut */
   private static function attributes(Der $set): array {
      $attributes = [];
      foreach ($set->children() as $attribute) {
         $oid = $attribute->expect(Der::SEQUENCE)->child(0, Der::OID)->toOid();
         $value = $attribute->child(1, Der::SET)->children()[0] ?? null;
         if ($value === null || isset($attributes[$oid])) {
            throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_cms');
         }
         $attributes[$oid] = $value;
      }

      return $attributes;
   }

   /**
    * @param array<string, Der> $signed
    * @param list<string> $certificates
    */
   private static function signingCertificate(array $signed, array $certificates): string {
      $algorithm = 'sha256';
      if (isset($signed[CadesSignature::OID_SIGNING_CERT_V2])) {
         $id = $signed[CadesSignature::OID_SIGNING_CERT_V2]->child(0, Der::SEQUENCE)->child(0, Der::SEQUENCE)->children();
         if (($id[0]->tag ?? 0) === Der::SEQUENCE) {
            $algorithm = self::DIGESTS[$id[0]->child(0, Der::OID)->toOid()] ?? self::reject('unsupported_algorithm');
            array_shift($id);
         }
      } else if (isset($signed[CadesSignature::OID_SIGNING_CERTIFICATE])) {
         // RFC 3161 d'origine : identifiant ESSCertID, dont l'empreinte est imposée en SHA-1. Il sert à
         // désigner le certificat, la signature reste contrôlée avec SHA-2.
         $algorithm = 'sha1';
         $id = $signed[CadesSignature::OID_SIGNING_CERTIFICATE]->child(0, Der::SEQUENCE)->child(0, Der::SEQUENCE)->children();
      } else {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('signer_certificate');
      }
      $hash = ($id[0] ?? self::reject('invalid_cms'))->expect(Der::OCTET_STRING)->content;
      foreach ($certificates as $certificate) {
         if (hash_equals($hash, hash($algorithm, $certificate, true))) {
            return $certificate;
         }
      }

      throw new \GlpiPlugin\Assetsign\Seal\SealException('signer_certificate');
   }
}
