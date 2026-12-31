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
 * Issue #375 : certificat de l'organisation et sa clé privée, lus d'un fichier PKCS#12 (.p12, .pfx).
 * La clé ne sort de cet objet que pour signer ou pour être chiffrée par SealSettings.
 */
final class SealCertificate
{
   public const MAX_FILE_BYTES = 262144;
   private const MAX_CHAIN = 10;
   private const MIN_RSA_BITS = 2048;
   private const MIN_EC_BITS = 256;

   /**
    * @param list<string> $chain certificats intermédiaires (PEM)
    */
   private function __construct(
      public readonly string $certificatePem,
      private readonly \OpenSSLAsymmetricKey $key,
      public readonly array $chain,
   ) {
   }

   /** Lit et contrôle un fichier importé. Le mot de passe sert ici seulement : il n'est pas conservé. */
   public static function fromPkcs12(string $content, #[\SensitiveParameter] string $password): self {
      if ($content === '' || strlen($content) > self::MAX_FILE_BYTES || $content[0] !== "\x30") {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('file_not_pkcs12');
      }
      self::clearErrors();
      $parts = [];
      if (!@openssl_pkcs12_read($content, $parts, $password)) {
         $errors = self::clearErrors();
         throw new \GlpiPlugin\Assetsign\Seal\SealException(match (true) {
            str_contains($errors, 'mac verify')   => 'wrong_password',
            str_contains($errors, 'unsupported')  => 'legacy_encryption',
            default                               => 'file_not_pkcs12',
         });
      }
      if (empty($parts['cert']) || empty($parts['pkey'])) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('key_missing');
      }

      return self::fromPem(
         (string) $parts['cert'],
         (string) $parts['pkey'],
         array_map('strval', array_values((array) ($parts['extracerts'] ?? [])))
      );
   }

   /** @param list<string> $chain */
   public static function fromPem(string $certificate, #[\SensitiveParameter] string $privateKey, array $chain = []): self {
      self::clearErrors();
      $x509 = @openssl_x509_read($certificate);
      $key = @openssl_pkey_get_private($privateKey);
      if ($x509 === false) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_invalid');
      }
      if ($key === false) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('key_unreadable');
      }
      if (!openssl_x509_check_private_key($x509, $key)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('key_mismatch');
      }
      self::checkKey($key);

      $fingerprint = (string) openssl_x509_fingerprint($x509, 'sha256');
      $kept = [];
      foreach (array_slice($chain, 0, self::MAX_CHAIN) as $pem) {
         $print = (string) @openssl_x509_fingerprint($pem, 'sha256');
         if ($print !== '' && $print !== $fingerprint) {
            $kept[$print] = $pem;
         }
      }

      return new self($certificate, $key, array_values($kept));
   }

   private static function checkKey(\OpenSSLAsymmetricKey $key): void {
      $details = openssl_pkey_get_details($key) ?: [];
      $minimum = match ($details['type'] ?? -1) {
         OPENSSL_KEYTYPE_RSA => self::MIN_RSA_BITS,
         OPENSSL_KEYTYPE_EC  => self::MIN_EC_BITS,
         default             => throw new \GlpiPlugin\Assetsign\Seal\SealException('key_type'),
      };
      if ((int) ($details['bits'] ?? 0) < $minimum) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('key_too_short');
      }
   }

   /** Refuse un certificat périmé, pas encore valable ou dont l'usage exclut la signature. */
   public function assertUsable(?int $now = null): void {
      $now ??= time();
      $data = self::parse($this->certificatePem);
      if ((int) ($data['validFrom_time_t'] ?? 0) > $now) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_not_yet_valid');
      }
      if ((int) ($data['validTo_time_t'] ?? 0) < $now) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_expired');
      }
      $usage = (string) ($data['extensions']['keyUsage'] ?? '');
      if ($usage !== '' && preg_match('/Digital Signature|Non Repudiation/i', $usage) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_usage');
      }
   }

   /**
    * Ce qui peut être affiché d'un certificat : jamais la clé.
    *
    * @return array{subject: string, issuer: string, valid_from: string, valid_to: string, valid_to_time: int, fingerprint: string, self_signed: bool}
    */
   public static function describe(string $certificatePem): array {
      $data = self::parse($certificatePem);
      $from = (int) ($data['validFrom_time_t'] ?? 0);
      $until = (int) ($data['validTo_time_t'] ?? 0);

      return [
         'subject'       => self::commonName((array) ($data['subject'] ?? [])),
         'issuer'        => self::commonName((array) ($data['issuer'] ?? [])),
         'valid_from'    => date('Y-m-d H:i:s', $from),
         'valid_to'      => date('Y-m-d H:i:s', $until),
         'valid_to_time' => $until,
         'fingerprint'   => (string) openssl_x509_fingerprint($certificatePem, 'sha256'),
         'self_signed'   => ($data['subject'] ?? null) === ($data['issuer'] ?? null),
      ];
   }

   /** @return array<string, mixed> */
   public static function parse(string $certificatePem): array {
      $data = @openssl_x509_parse($certificatePem);
      if (!is_array($data)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_invalid');
      }

      return $data;
   }

   /** @param array<string, mixed> $name */
   private static function commonName(array $name): string {
      foreach (['CN', 'O', 'OU'] as $field) {
         $value = $name[$field] ?? '';
         $value = trim((string) (is_array($value) ? reset($value) : $value));
         if ($value !== '') {
            return mb_substr(mb_scrub($value, 'UTF-8'), 0, 200);
         }
      }

      return '';
   }

   public function privateKey(): \OpenSSLAsymmetricKey {
      return $this->key;
   }

   /** Clé au format PEM, à chiffrer aussitôt (SealSettings). */
   public function exportPrivateKey(): string {
      $pem = '';
      if (!openssl_pkey_export($this->key, $pem)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('key_unreadable');
      }

      return $pem;
   }

   public function isRsa(): bool {
      return (openssl_pkey_get_details($this->key)['type'] ?? -1) === OPENSSL_KEYTYPE_RSA;
   }

   public function der(): string {
      return self::pemToDer($this->certificatePem);
   }

   /** @return list<string> certificat de l'organisation et intermédiaires (DER) */
   public function allDer(): array {
      return array_map(self::pemToDer(...), [$this->certificatePem, ...$this->chain]);
   }

   /** IssuerAndSerialNumber (RFC 5652, article 10.2.4), repris tel quel du certificat. */
   public function issuerAndSerial(): string {
      return self::issuerAndSerialOf($this->der());
   }

   public static function issuerAndSerialOf(string $der): string {
      $fields = Der::parse($der)->child(0, Der::SEQUENCE)->children();
      // Le champ version, [0] explicite, est absent d'un certificat X.509 v1.
      $first = ($fields[0]->tag ?? 0) === Der::CONTEXT_0 ? 1 : 0;
      if (!isset($fields[$first + 2])) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_invalid');
      }

      return Der::sequence(
         $fields[$first + 2]->expect(Der::SEQUENCE)->raw,
         $fields[$first]->expect(Der::INTEGER)->raw
      );
   }

   public static function pemToDer(string $pem): string {
      if (preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $match) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_invalid');
      }

      return (string) base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);
   }

   public static function derToPem(string $der): string {
      return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
   }

   /** Vide la file d'erreurs d'OpenSSL et la renvoie en minuscules. */
   private static function clearErrors(): string {
      $errors = '';
      while (($error = openssl_error_string()) !== false) {
         $errors .= strtolower($error) . "\n";
      }

      return $errors;
   }
}
