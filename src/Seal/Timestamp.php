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
 * Issue #375 : demande et contrôle d'un horodatage RFC 3161 (https://www.rfc-editor.org/rfc/rfc3161,
 * mis à jour par la RFC 5816). Seule une empreinte SHA-256 est transmise : jamais le document, ni un
 * nom, ni une référence.
 */
final class Timestamp
{
   public const REQUEST_TYPE = 'application/timestamp-query';
   public const REPLY_TYPE   = 'application/timestamp-reply';
   public const MAX_REPLY_BYTES = 65536;
   private const OID_TST_INFO = '1.2.840.113549.1.9.16.1.4';

   private function __construct(
      public readonly string $token,
      public readonly \DateTimeImmutable $time,
      public readonly string $authority,
   ) {
   }

   /** TimeStampReq (article 2.4.1), certificat de l'autorité demandé (certReq). */
   public static function buildRequest(string $hash, string $nonce): string {
      return Der::sequence(
         Der::integer("\x01"),
         Der::sequence(Der::sequence(Der::oid(CadesSignature::OID_SHA256), Der::null()), Der::octets($hash)),
         Der::integer($nonce),
         Der::true(),
      );
   }

   /** TimeStampResp (article 2.4.2) : refusée si un seul des contrôles demandés à l'article 2.2 échoue. */
   public static function fromReply(string $reply, string $hash, string $nonce): self {
      if ($reply === '' || strlen($reply) > self::MAX_REPLY_BYTES) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_reply');
      }
      $response = Der::parse($reply)->expect(Der::SEQUENCE);
      // 0 : accordé, 1 : accordé avec modifications ; toute autre valeur est un refus.
      $status = $response->child(0, Der::SEQUENCE)->child(0, Der::INTEGER)->content;
      if (!in_array($status, ["\x00", "\x01"], true)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_refused');
      }

      return self::fromToken($response->child(1, Der::SEQUENCE)->raw, $hash, $nonce);
   }

   public static function fromToken(string $token, string $hash, ?string $nonce = null): self {
      $cms = CmsReader::verify($token);
      if ($cms->contentType !== self::OID_TST_INFO) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_reply');
      }
      $info = Der::parse($cms->content)->expect(Der::SEQUENCE);
      $imprint = $info->child(2, Der::SEQUENCE);
      if ($imprint->child(0, Der::SEQUENCE)->child(0, Der::OID)->toOid() !== CadesSignature::OID_SHA256
         || !hash_equals($hash, $imprint->child(1, Der::OCTET_STRING)->content)
      ) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_mismatch');
      }
      $time = self::parseTime($info->child(4, Der::GENERALIZED_TIME)->content);
      if ($nonce !== null && !self::hasNonce($info, $nonce)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_mismatch');
      }

      $pem = SealCertificate::derToPem($cms->certificateDer);
      $data = SealCertificate::parse($pem);
      if (!str_contains((string) ($data['extensions']['extendedKeyUsage'] ?? ''), 'Time Stamping')
         || $time->getTimestamp() < (int) ($data['validFrom_time_t'] ?? 0)
         || $time->getTimestamp() > (int) ($data['validTo_time_t'] ?? 0)
      ) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_certificate');
      }

      return new self($token, $time, SealCertificate::describe($pem)['subject']);
   }

   private static function hasNonce(Der $info, string $nonce): bool {
      $expected = Der::integer($nonce);
      foreach (array_slice($info->children(), 5) as $field) {
         if ($field->tag === Der::INTEGER) {
            return hash_equals($expected, $field->raw);
         }
      }

      return false;
   }

   private static function parseTime(string $value): \DateTimeImmutable {
      if (preg_match('/^(\d{14})(?:\.\d+)?Z$/', $value, $match) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_reply');
      }
      $time = \DateTimeImmutable::createFromFormat('!YmdHis', $match[1], new \DateTimeZone('UTC'));
      if ($time === false) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('timestamp_reply');
      }

      return $time;
   }
}
