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

/**
 * Issue #375 : appel du service d'horodatage choisi par l'organisation, en HTTP (RFC 3161, article
 * 3.4), par le point de passage commun des appels sortants (Compat\Http : adresses internes,
 * redirections et liste de GLPI contrôlées).
 *
 * La personne attend pendant l'appel : délai court, et un service en panne ou trop lent n'est pas
 * rappelé pour les fiches suivantes de la même requête (dossier de départ de plusieurs fiches).
 */
final class TimestampClient
{
   private const TIMEOUT = 8;
   private const BUDGET_SECONDS = 20.0;

   private static float $spent = 0.0;

   private ?string $error = null;
   private ?Timestamp $timestamp = null;

   public function __construct(private readonly string $url) {
   }

   /** Jeton pour cette empreinte, ou null (voir getError()). */
   public function request(string $hash): ?string {
      $this->error = null;
      $this->timestamp = null;
      if (self::$spent >= self::BUDGET_SECONDS) {
         $this->error = 'timestamp_skipped';
         return null;
      }
      $started = microtime(true);
      try {
         $this->timestamp = $this->call($hash);
      } catch (\GlpiPlugin\Assetsign\Seal\SealException $e) {
         $this->error = $e->reason;
         if ($e->reason === 'timestamp_unreachable') {
            self::$spent = self::BUDGET_SECONDS;
         }
      }
      self::$spent += microtime(true) - $started;

      return $this->timestamp?->token;
   }

   private function call(string $hash): Timestamp {
      $nonce = random_bytes(16);
      $error = null;
      $response = Http::request('POST', $this->url, [
         'headers' => ['Content-Type' => Timestamp::REQUEST_TYPE, 'Accept' => Timestamp::REPLY_TYPE],
         'body'    => Timestamp::buildRequest($hash, $nonce),
         'timeout' => self::TIMEOUT,
      ], $error);
      if ($response === null) {
         \Toolbox::logInFile('assetsign', sprintf("Horodatage : %s\n", (string) $error));
         $code = explode(':', (string) $error, 2)[0];
         $known = [Http::ERROR_SCHEME, Http::ERROR_HOST, Http::ERROR_INTERNAL, Http::ERROR_ALLOWLIST, Http::ERROR_GLPI_CONTEXT, Http::ERROR_REDIRECT];
         throw new \GlpiPlugin\Assetsign\Seal\SealException(in_array($code, $known, true) ? $code : 'timestamp_unreachable');
      }

      return Timestamp::fromReply($response['body'], $hash, $nonce);
   }

   public function getError(): ?string {
      return $this->error;
   }

   public function getTimestamp(): ?Timestamp {
      return $this->timestamp;
   }

   /** Remet à zéro le temps déjà passé en horodatage (essai depuis les réglages, tests). */
   public static function resetBudget(): void {
      self::$spent = 0.0;
   }
}
