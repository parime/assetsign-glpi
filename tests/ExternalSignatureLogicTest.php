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

use GlpiPlugin\Assetsign\ExternalSignatureLogic as Logic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Issue #553 : jeton, code, jeton de formulaire et origine de la signature sans compte GLPI. */
final class ExternalSignatureLogicTest extends TestCase
{
   private const NOW = 1_800_000_000;

   private static function key(): string {
      return Logic::key('cle-' . 'fictive');
   }

   public function testTokensAreLongRandomAndStrictlyShaped(): void {
      $token = Logic::randomToken();
      $this->assertTrue(Logic::isToken($token));
      $this->assertNotSame($token, Logic::randomToken());
      $this->assertSame(64, strlen(Logic::tokenHash($token)));
      foreach (['', 'court', $token . "\n", $token . 'a', str_repeat('%', 43)] as $forged) {
         $this->assertFalse(Logic::isToken($forged));
      }
   }

   public function testCodeAcceptsSpacesButNothingElse(): void {
      $this->assertMatchesRegularExpression('/^\d{8}$/', Logic::randomCode());
      $this->assertSame('12345678', Logic::normalizeCode(' 1234 56-78 '));
      foreach (['', '1234567', '123456789', '1234567a', '١٢٣٤٥٦٧٨'] as $bad) {
         $this->assertSame('', Logic::normalizeCode($bad));
      }
   }

   public function testAHashDependsOnTheLinkTheKeyAndTheBrowser(): void {
      $hash = Logic::codeHash('12345678', 'lien-a', self::key());
      $this->assertNotSame($hash, Logic::codeHash('12345678', 'lien-b', self::key()));
      $this->assertNotSame($hash, Logic::codeHash('12345678', 'lien-a', Logic::key('autre-' . 'cle')));
      $this->assertNotSame(Logic::accessHash('acces', 'navigateur-a'), Logic::accessHash('acces', 'navigateur-b'));
   }

   public function testWithoutGlpiKeyNothingWorks(): void {
      $this->expectException(\RuntimeException::class);
      Logic::key('');
   }

   public function testFormTokenIsBoundToTheCookieAndExpires(): void {
      $nonce = Logic::randomToken();
      $token = Logic::formToken($nonce, self::key(), self::NOW);
      $this->assertTrue(Logic::isFormTokenValid($token, $nonce, self::key(), self::NOW + 10));
      $this->assertFalse(Logic::isFormTokenValid($token, Logic::randomToken(), self::key(), self::NOW));
      $this->assertFalse(Logic::isFormTokenValid($token, '', self::key(), self::NOW));
      $this->assertFalse(Logic::isFormTokenValid($token, $nonce, self::key(), self::NOW + Logic::FORM_TOKEN_TTL + 1));
      $this->assertFalse(Logic::isFormTokenValid($token, $nonce, self::key(), self::NOW - 120));
      $this->assertFalse(Logic::isFormTokenValid('0' . substr($token, 1), $nonce, self::key(), self::NOW));
      $this->assertFalse(Logic::isFormTokenValid('', $nonce, self::key(), self::NOW));
   }

   /** @return iterable<string, array{array<string, string>, bool}> */
   public static function origins(): iterable {
      yield 'même origine' => [['HTTP_SEC_FETCH_SITE' => 'same-origin'], true];
      yield 'autre site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://glpi.example', 'HTTP_HOST' => 'glpi.example'], false];
      yield 'sous-domaine voisin' => [['HTTP_SEC_FETCH_SITE' => 'same-site'], false];
      yield 'origine seule' => [['HTTP_ORIGIN' => 'https://glpi.example:8443', 'HTTP_HOST' => 'glpi.example:8443'], true];
      yield 'origine étrangère' => [['HTTP_ORIGIN' => 'https://autre.example', 'HTTP_HOST' => 'glpi.example'], false];
      yield 'origine opaque' => [['HTTP_ORIGIN' => 'null', 'HTTP_HOST' => 'glpi.example'], false];
      yield 'aucun en-tête' => [[], true];
   }

   /** @param array<string, string> $server */
   #[DataProvider('origins')]
   public function testOnlyThePageItselfMaySend(array $server, bool $expected): void {
      $this->assertSame($expected, Logic::isSameOrigin($server));
   }

   public function testAnIpv6NetworkCountsAsOneAddress(): void {
      $this->assertSame('192.0.2.7', Logic::ipGroup('192.0.2.7'));
      $this->assertSame('192.0.2.7', Logic::ipGroup('::ffff:192.0.2.7'));
      $this->assertSame('2001:db8:1:2::/64', Logic::ipGroup('2001:db8:1:2:aaaa::1'));
      $this->assertSame(Logic::ipGroup('2001:db8:1:2::1'), Logic::ipGroup('2001:db8:1:2:ffff::9'));
      $this->assertSame('unknown', Logic::ipGroup('n\'importe quoi'));
   }

   /** @return iterable<array{string, bool}> */
   public static function urls(): iterable {
      yield ['https://glpi.example/glpi', true];
      yield ['http://glpi.example', false];
      yield ['http://localhost:8080', true];
      yield ['http://localhost.example', false];
      yield ['https://', false];
      yield ['', false];
   }

   #[DataProvider('urls')]
   public function testLinksNeedHttps(string $url, bool $expected): void {
      $this->assertSame($expected, Logic::isSafeBaseUrl($url));
   }
}
