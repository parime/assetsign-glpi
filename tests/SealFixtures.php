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

namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\Seal\CadesSignature;
use GlpiPlugin\Assetsign\Seal\Der;
use GlpiPlugin\Assetsign\Seal\SealCertificate;

/**
 * Issue #375 : certificats et autorité d'horodatage d'essai, fabriqués à l'exécution (aucune clé dans
 * le dépôt). Ne dépend pas de GLPI : sert aussi au petit serveur d'horodatage local des tests.
 */
final class SealFixtures
{
   private const OID_TST_INFO = '1.2.840.113549.1.9.16.1.4';

   /**
    * @param array{cn?: string, key?: array<string, mixed>, days?: int, extensions?: string} $options
    * @return array{cert: string, key: string}
    */
   public static function certificate(array $options = []): array {
      $config = tempnam(sys_get_temp_dir(), 'seal');
      file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nbasicConstraints = CA:FALSE\n" . ($options['extensions'] ?? '') . "\n");
      $arguments = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
      // PHP 8.2 et 8.3 demandent une taille de clé même pour une courbe elliptique, puis l'ignorent.
      $key = openssl_pkey_new(($options['key'] ?? ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]) + ['config' => $config, 'private_key_bits' => 2048]);
      $request = openssl_csr_new(['commonName' => $options['cn'] ?? 'Organisation Exemple'], $key, $arguments);
      $x509 = openssl_csr_sign($request, null, $key, $options['days'] ?? 365, $arguments, random_int(1, 1000000));
      $pem = '';
      $private = '';
      openssl_x509_export($x509, $pem);
      openssl_pkey_export($key, $private);
      unlink($config);

      return ['cert' => $pem, 'key' => $private];
   }

   /** @return array{cert: string, key: string} */
   public static function timestampAuthority(): array {
      return self::certificate(['cn' => 'Horodatage Exemple', 'extensions' => 'extendedKeyUsage = critical,timeStamping']);
   }

   /**
    * @param array{cert: string, key: string} $pair
    * @param list<string> $chain
    */
   public static function pkcs12(array $pair, string $password, array $chain = []): string {
      $content = '';
      openssl_pkcs12_export($pair['cert'], $content, $pair['key'], $password, $chain === [] ? [] : ['extracerts' => $chain]);

      return $content;
   }

   /**
    * TimeStampResp (RFC 3161) pour une demande.
    *
    * @param array{cert: string, key: string} $authority
    * @param array{status?: int, time?: string, nonce?: string, hash?: string, contentType?: string} $overrides
    */
   public static function timestampReply(string $request, array $authority, array $overrides = []): string {
      $status = $overrides['status'] ?? 0;
      if ($status > 1) {
         return Der::sequence(Der::sequence(Der::integer(chr($status))));
      }
      $fields = Der::parse($request)->children();
      $imprint = isset($overrides['hash'])
         ? Der::sequence(Der::sequence(Der::oid(CadesSignature::OID_SHA256)), Der::octets($overrides['hash']))
         : $fields[1]->raw;
      $info = Der::sequence(
         Der::integer("\x01"),
         Der::oid('1.2.3.4.1'),
         $imprint,
         Der::integer(random_bytes(8)),
         Der::encode(Der::GENERALIZED_TIME, $overrides['time'] ?? gmdate('YmdHis') . 'Z'),
         isset($overrides['nonce']) ? Der::integer($overrides['nonce']) : $fields[2]->raw,
      );
      $contentType = $overrides['contentType'] ?? self::OID_TST_INFO;
      $certificate = SealCertificate::pemToDer($authority['cert']);
      $attribute = static fn (string $oid, string $value): string => Der::sequence(Der::oid($oid), Der::setOf($value));
      $attributes = Der::sorted([
         $attribute(CadesSignature::OID_CONTENT_TYPE, Der::oid($contentType)),
         $attribute(CadesSignature::OID_MESSAGE_DIGEST, Der::octets(hash('sha512', $info, true))),
         // Algorithme écrit en toutes lettres : autre forme permise d'ESSCertIDv2.
         $attribute(CadesSignature::OID_SIGNING_CERT_V2, Der::sequence(Der::sequence(Der::sequence(
            Der::sequence(Der::oid('2.16.840.1.101.3.4.2.3')),
            Der::octets(hash('sha512', $certificate, true))
         )))),
      ]);
      $signature = '';
      openssl_sign(Der::encode(Der::SET, $attributes), $signature, $authority['key'], OPENSSL_ALGO_SHA512);
      $sha512 = Der::sequence(Der::oid('2.16.840.1.101.3.4.2.3'), Der::null());
      $signedData = Der::sequence(
         Der::integer("\x03"),
         Der::setOf($sha512),
         Der::sequence(Der::oid($contentType), Der::encode(Der::CONTEXT_0, Der::octets($info))),
         Der::encode(Der::CONTEXT_0, $certificate),
         Der::setOf(Der::sequence(
            Der::integer("\x01"),
            SealCertificate::issuerAndSerialOf($certificate),
            $sha512,
            Der::encode(Der::CONTEXT_0, $attributes),
            Der::sequence(Der::oid('1.2.840.113549.1.1.1'), Der::null()),
            Der::octets($signature)
         )),
      );
      $token = Der::sequence(Der::oid(CadesSignature::OID_SIGNED_DATA), Der::encode(Der::CONTEXT_0, $signedData));

      return Der::sequence(Der::sequence(Der::integer(chr($status))), $token);
   }
}
