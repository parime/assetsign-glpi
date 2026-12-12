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

use CommonDBTM;
use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Api\CustodyCaseFormController;
use GlpiPlugin\Assetsign\Api\EnvironmentalDataFormController;
use GlpiPlugin\Assetsign\Api\MaintenanceFormController;
use GlpiPlugin\Assetsign\Api\MovementFormController;
use GlpiPlugin\Assetsign\Api\PassportBackfillController;
use GlpiPlugin\Assetsign\Api\QrLabelController;
use GlpiPlugin\Assetsign\Api\ResidualValueFormController;
use GlpiPlugin\Assetsign\Api\WipeAttestationFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\PassportEvent;
use GlpiPlugin\Assetsign\Security\AssetAssignmentGuard;
use GlpiPlugin\Assetsign\Security\AssetTypes;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #438 (Sonar phpsecurity:S6173, reflection injection): every entry point that receives an
 * itemtype from a form must refuse a type outside the AssetTypes allowlist BEFORE instantiating
 * it. A CommonDBTM subclass whose constructor records its own instantiation proves the "no
 * instantiation" part: the old guard (is_subclass_of CommonDBTM) let it through.
 */
final class AssetTypesEntryPointsTest extends AssetsignTestCase
{
    /**
     * @return array<string, array{\Closure(string): mixed}>
     */
   public static function entryPoints(): array {
       return [
           'MaintenanceFormController::createWithChecklist' => [static fn (string $t) => (new MaintenanceFormController())->createWithChecklist(['itemtype' => $t, 'items_id' => 1])],
           'EnvironmentalDataFormController::run'          => [static fn (string $t) => (new EnvironmentalDataFormController())->run(['itemtype' => $t, 'items_id' => 1])],
           'ResidualValueFormController::run'              => [static fn (string $t) => (new ResidualValueFormController())->run(['itemtype' => $t, 'items_id' => 1])],
           'MovementFormController::create'                => [static fn (string $t) => (new MovementFormController())->create(['itemtype' => $t, 'items_id' => 1])],
           'PassportBackfillController::runForItem'        => [static fn (string $t) => (new PassportBackfillController())->runForItem(['itemtype' => $t, 'items_id' => 1])],
           'CustodyCaseFormController::open'               => [static fn (string $t) => (new CustodyCaseFormController())->open(['item' => $t . ':1'])],
           'WipeAttestationFormController::create'         => [static fn (string $t) => (new WipeAttestationFormController())->create(['itemtype' => $t, 'items_id' => 1])],
           'QrLabelController::resolve'                    => [static fn (string $t) => (new QrLabelController())->resolve($t, 1)],
           'AssetsignFormController::createManual'         => [static fn (string $t) => (new AssetsignFormController())->createManual(['itemtype' => $t, 'items_id' => 1, 'type' => Assetsign::TYPE_HANDOVER, 'users_id' => 2, 'sale_date' => ''])],
       ];
   }

   #[DataProvider('entryPoints')]
   public function testRejectsACommonDbtmSubclassOutsideTheAllowlistWithoutInstantiatingIt(\Closure $call): void {
       SpyItemtypeOutsideAllowlist::$instantiated = false;

      try {
          $call(SpyItemtypeOutsideAllowlist::class);
          $this->fail('An itemtype outside the allowlist must be refused.');
      } catch (\InvalidArgumentException $e) {
          $this->assertFalse(SpyItemtypeOutsideAllowlist::$instantiated, 'The refused itemtype must never be instantiated.');
      }
   }

   #[DataProvider('entryPoints')]
   public function testRejectsANativeGlpiTypeThatIsNotAManagedAsset(\Closure $call): void {
       $this->expectException(\InvalidArgumentException::class);
       $call('Printer');
   }

   public function testAssignmentGuardRefusesWithoutInstantiating(): void {
       SpyItemtypeOutsideAllowlist::$instantiated = false;

       $this->assertNull((new AssetAssignmentGuard())->resolveAssignableItem(SpyItemtypeOutsideAllowlist::class, 1));
       $this->assertNull((new AssetAssignmentGuard())->resolveAssignableItem('Printer', 1));
       $this->assertFalse(SpyItemtypeOutsideAllowlist::$instantiated);
   }

   public function testPassportBackfillFromLogsRefusesWithoutInstantiating(): void {
       SpyItemtypeOutsideAllowlist::$instantiated = false;

       $this->assertSame(0, PassportEvent::backfillFromLogs(SpyItemtypeOutsideAllowlist::class, 1, true));
       $this->assertFalse(SpyItemtypeOutsideAllowlist::$instantiated);
   }

   public function testAssertAllowedReturnsTheAllowlistEntry(): void {
       $this->assertSame('Computer', AssetTypes::assertAllowed('Computer'));
       $this->assertTrue(AssetTypes::isAllowed('Computer'));
       $this->assertFalse(AssetTypes::isAllowed('computer'), 'Matching is exact: no case-insensitive class lookup.');
       $this->assertFalse(AssetTypes::isAllowed('User'));
   }
}

/**
 * CommonDBTM subclass that is not a managed asset type: records whether anyone instantiated it.
 */
final class SpyItemtypeOutsideAllowlist extends CommonDBTM
{
    public static bool $instantiated = false;

   public function __construct() {
       self::$instantiated = true;
       parent::__construct();
   }
}
