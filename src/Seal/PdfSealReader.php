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
 * Issue #375 : contrôle du scellement d'un PDF enregistré : il couvre tout le fichier, rien n'a
 * changé depuis, et le certificat est celui enregistré le jour du scellement.
 */
final class PdfSealReader
{
   /**
    * @param string|null $fingerprint empreinte SHA-256 attendue du certificat
    * @return array{signer: string, fingerprint: string, timestamp: ?Timestamp}
    */
   public static function verify(string $pdf, ?string $fingerprint = null): array {
      $pattern = '/\/SubFilter \/ETSI\.CAdES\.detached\s+\/ByteRange \[0 (\d+) +(\d+) +(\d+) *\]\s*\/Contents </';
      $found = preg_match_all($pattern, $pdf, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
      if ($found !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('seal_missing');
      }
      [$match] = $matches;
      $start = (int) $match[1][0];
      $end = (int) $match[2][0];
      $contents = (int) $match[0][1] + strlen((string) $match[0][0]) - 1;
      // Couverture complète (ETSI EN 319 142-1, article 6.3, exigence k) : seul Contents est exclu.
      if ($start !== $contents || $end <= $start + 2 || $end + (int) $match[3][0] !== strlen($pdf) || $pdf[$end - 1] !== '>') {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('content_modified');
      }
      $hex = substr($pdf, $start + 1, $end - $start - 2);
      $bytes = ctype_xdigit($hex) && strlen($hex) % 2 === 0 ? (string) hex2bin($hex) : '';
      $offset = 0;
      $cms = Der::read($bytes, $offset)->raw;
      if (trim(substr($bytes, $offset), "\0") !== '') {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('content_modified');
      }

      $signature = CmsReader::verify($cms, substr($pdf, 0, $start) . substr($pdf, $end));
      $print = hash('sha256', $signature->certificateDer);
      if ($fingerprint !== null && $fingerprint !== '' && !hash_equals(strtolower($fingerprint), $print)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('signer_certificate');
      }
      $token = $signature->unsignedAttributes[CadesSignature::OID_TIMESTAMP] ?? null;

      return [
         'signer'      => SealCertificate::describe(SealCertificate::derToPem($signature->certificateDer))['subject'],
         'fingerprint' => $print,
         'timestamp'   => $token !== null
            ? Timestamp::fromToken($token->raw, hash('sha256', $signature->signatureValue, true))
            : null,
      ];
   }
}
