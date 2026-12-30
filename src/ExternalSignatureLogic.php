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

/**
 * Issue #553 : secrets de la signature à distance sans compte GLPI. Aucun accès à la base.
 *
 * - Le jeton du lien (256 bits) n'est gardé que sous forme d'empreinte SHA-256.
 * - Le code (8 chiffres) est trop court pour une simple empreinte : HMAC avec une clé dérivée de la clé
 *   de GLPI, absente de la base. Une copie de la base seule ne permet donc pas de le retrouver.
 * - Jeton de formulaire (CSRF) sans session : cookie aléatoire « double envoi » + HMAC daté.
 */
final class ExternalSignatureLogic
{
   public const CODE_LENGTH = 8;

   /** Durée de vie d'un jeton de formulaire (secondes) ; la page en reçoit un neuf à chaque réponse. */
   public const FORM_TOKEN_TTL = 12 * 3600;

   public static function randomToken(): string {
      return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
   }

   /** Forme d'un jeton émis par randomToken() : tout le reste est refusé sans interroger la base. */
   public static function isToken(string $raw): bool {
      return preg_match('/^[A-Za-z0-9_-]{43}$/D', $raw) === 1;
   }

   public static function tokenHash(string $raw): string {
      return hash('sha256', $raw);
   }

   public static function randomCode(): string {
      return str_pad((string) random_int(0, 10 ** self::CODE_LENGTH - 1), self::CODE_LENGTH, '0', STR_PAD_LEFT);
   }

   /** Code tel que saisi (espaces ou tirets compris), réduit à ses chiffres ; vide s'il est mal formé. */
   public static function normalizeCode(string $input): string {
      $digits = (string) preg_replace('/[\s.\-]+/', '', $input);

      return preg_match('/^\d{' . self::CODE_LENGTH . '}$/D', $digits) === 1 ? $digits : '';
   }

   /**
    * Clé propre à cet usage, dérivée de la clé de GLPI.
    *
    * @throws \RuntimeException sans clé GLPI lisible, la fonction reste fermée
    */
   public static function key(?string $glpiKey = null): string {
      $glpiKey ??= (new \GLPIKey())->get();
      if ($glpiKey === null || $glpiKey === '') {
         throw new \RuntimeException(__('La clé de sécurité de GLPI est introuvable.', 'assetsign'));
      }

      return hash_hmac('sha256', 'assetsign-external-signature', $glpiKey, true);
   }

   /** Empreinte d'un code, liée à son lien : le même code sur un autre lien donne une autre empreinte. */
   public static function codeHash(string $code, string $tokenHash, string $key): string {
      return hash_hmac('sha256', 'code|' . $tokenHash . '|' . $code, $key);
   }

   /** Empreinte de l'accès ouvert par le code, liée au cookie du navigateur qui l'a saisi. */
   public static function accessHash(string $access, string $nonce): string {
      return hash('sha256', $access . '|' . $nonce);
   }

   public static function formToken(string $nonce, string $key, int $now): string {
      return $now . '.' . hash_hmac('sha256', 'form|' . $nonce . '|' . $now, $key);
   }

   public static function isFormTokenValid(string $formToken, string $nonce, string $key, int $now): bool {
      if (!self::isToken($nonce) || preg_match('/^(\d{1,12})\.[0-9a-f]{64}$/D', $formToken, $matches) !== 1) {
         return false;
      }
      $issued = (int) $matches[1];

      return hash_equals(self::formToken($nonce, $key, $issued), $formToken)
         && $issued <= $now + 60
         && $now - $issued <= self::FORM_TOKEN_TTL;
   }

   /**
    * Requête envoyée par la page elle-même : même règle que Glpi\Http\CsrfChecker (GLPI 12), appliquée
    * aussi sous GLPI 11. Un en-tête absent (vieux navigateur) laisse le jeton de formulaire décider.
    *
    * @param array<string, mixed> $server
    */
   public static function isSameOrigin(array $server): bool {
      $site = (string) ($server['HTTP_SEC_FETCH_SITE'] ?? '');
      if ($site !== '') {
         return $site === 'same-origin';
      }
      $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
      if ($origin === '') {
         return true;
      }
      $host = (string) parse_url($origin, PHP_URL_HOST);
      $port = parse_url($origin, PHP_URL_PORT);

      return $host !== '' && $host . (is_int($port) ? ':' . $port : '') === (string) ($server['HTTP_HOST'] ?? '');
   }

   /** Adresse servant à compter les échecs : IPv4 entière, réseau /64 en IPv6 (un poste en a des milliards). */
   public static function ipGroup(string $ip): string {
      $binary = filter_var($ip, FILTER_VALIDATE_IP) !== false ? (string) inet_pton($ip) : '';
      if (strlen($binary) !== 16) {
         return $binary === '' ? 'unknown' : $ip;
      }
      if (str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
         return (string) inet_ntop(substr($binary, 12));
      }

      return inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8)) . '/64';
   }

   /** Lien et code circulent sur cette adresse : https obligatoire, sauf sur le poste lui-même. */
   public static function isSafeBaseUrl(string $url): bool {
      $host = strtolower((string) parse_url($url, PHP_URL_HOST));

      return match (strtolower((string) parse_url($url, PHP_URL_SCHEME))) {
         'https' => $host !== '',
         'http'  => in_array($host, ['localhost', '127.0.0.1'], true),
         default => false,
      };
   }
}
