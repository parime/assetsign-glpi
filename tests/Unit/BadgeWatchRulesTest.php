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

namespace GlpiPlugin\Assetsign\Tests\Unit;

use GlpiPlugin\Assetsign\BadgeRemoval;
use GlpiPlugin\Assetsign\BadgeWatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Issue #268 : règles qui disent si un badge est à désactiver. */
final class BadgeWatchRulesTest extends TestCase
{
   private const HANDOVER = ['users_id' => 7, 'date' => '2026-01-10 08:00:00', 'is_internal' => true];

   private const RETURN = ['users_id' => 7, 'is_missing' => false];

   private const CONFIRMED = ['users_id' => 7, 'date' => '2026-02-01 08:00:00', 'is_full' => true];

   /** @return iterable<string, array{array<string, mixed>, list<int>, int}> */
   public static function cases(): iterable {
      yield 'jamais remis' => [[], [], 0];
      yield 'en service' => [['holder' => 7, 'handover' => self::HANDOVER], [], 7];
      yield 'personne partie' => [['holder' => 7, 'account_state' => 'disabled', 'handover' => self::HANDOVER], [BadgeRemoval::REASON_LEFT], 7];
      yield 'personne partie, retrait confirmé' => [['holder' => 7, 'account_state' => 'disabled', 'handover' => self::HANDOVER, 'confirmed' => [self::CONFIRMED]], [], 7];
      yield 'confirmation d\'avant la dernière remise' => [
         ['holder' => 7, 'account_state' => 'disabled', 'handover' => ['date' => '2026-03-01 08:00:00'] + self::HANDOVER, 'confirmed' => [self::CONFIRMED]],
         [BadgeRemoval::REASON_LEFT], 7,
      ];
      yield 'confirmation d\'une autre personne' => [
         ['holder' => 7, 'account_state' => 'disabled', 'confirmed' => [['users_id' => 8] + self::CONFIRMED]], [BadgeRemoval::REASON_LEFT], 7,
      ];
      yield 'date de fin seule confirmée' => [
         ['holder' => 7, 'account_state' => 'disabled', 'confirmed' => [['is_full' => false] + self::CONFIRMED]], [BadgeRemoval::REASON_LEFT], 7,
      ];
      yield 'rendu' => [['handover' => self::HANDOVER, 'return' => self::RETURN], [BadgeRemoval::REASON_RETURNED], 7];
      yield 'rendu, confirmé' => [['handover' => self::HANDOVER, 'return' => self::RETURN, 'confirmed' => [self::CONFIRMED]], [], 7];
      yield 'manquant au retour' => [['handover' => self::HANDOVER, 'return' => ['is_missing' => true] + self::RETURN], [BadgeRemoval::REASON_MISSING], 7];
      yield 'rendu puis donné à une autre personne' => [['holder' => 8, 'handover' => self::HANDOVER, 'return' => self::RETURN], [], 8];
      yield 'repris sans restitution signée' => [['handover' => self::HANDOVER], [BadgeRemoval::REASON_RETURNED], 7];
      yield 'remis à une personne extérieure' => [['handover' => ['is_internal' => false] + self::HANDOVER], [], 7];
      yield 'volé, personne partie et date passée' => [
         ['holder' => 7, 'account_state' => 'deleted', 'declared' => BadgeRemoval::REASON_STOLEN, 'has_expired' => true],
         [BadgeRemoval::REASON_STOLEN, BadgeRemoval::REASON_LEFT, BadgeRemoval::REASON_EXPIRED], 7,
      ];
   }

   /**
    * @param array<string, mixed> $facts
    * @param list<int> $reasons
    */
   #[DataProvider('cases')]
   public function testReasons(array $facts, array $reasons, int $usersId): void {
      self::assertSame(['reasons' => $reasons, 'users_id' => $usersId], BadgeWatch::evaluate($facts + [
         'holder' => 0, 'account_state' => null, 'declared' => null, 'handover' => null, 'return' => null, 'confirmed' => [], 'has_expired' => false,
      ]));
   }
}
