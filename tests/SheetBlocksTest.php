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
namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\SheetBlocks;

/**
 * Fiche : blocs repliés, rouverts après une action.
 */
final class SheetBlocksTest extends AssetsignTestCase
{
   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function sheet(): Assetsign {
      $entityId = $this->createTestEntity(0, 'PHPUnit blocs ' . random_int(1, mt_getrandmax()));
      Config::upsertForEntity($entityId, ['enable_observations' => 1, 'enable_damage_annotation' => 1]);
      $sheet = new Assetsign();
      $sheet->getFromDB((int) $sheet->add([
         'entities_id' => $entityId, 'itemtype' => 'Computer', 'items_id' => $this->createTestComputer($entityId, 'PC blocs')->getID(),
         'users_id' => 2, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_DRAFT,
      ]));

      return $sheet;
   }

   /** @return array<string, bool> bloc => ouvert */
   private static function blocks(Assetsign $sheet): array {
      ob_start();
      $sheet->showForm($sheet->getID());
      $html = (string) ob_get_clean();
      preg_match_all('/<details class="[^"]*assetsign-sheet-block"\s+id="([^"]+)"([^>]*)>/', $html, $found, PREG_SET_ORDER);
      self::assertSame(substr_count($html, 'assetsign-sheet-block"'), count($found));
      self::assertSame(substr_count($html, '<details'), substr_count($html, '</details>'));

      return array_combine(array_column($found, 1), array_map(static fn (array $one): bool => str_contains($one[2], ' open'), $found));
   }

   public function testSecondaryPartsAreFoldedThenReopenedOnceAfterAnAction(): void {
      $sheet = $this->sheet();
      $first = self::blocks($sheet);
      self::assertArrayHasKey('assetsign-block-kit', $first);
      self::assertArrayHasKey('assetsign-block-damage', $first);
      self::assertArrayHasKey('assetsign-block-observations', $first);
      self::assertNotContains(true, $first);

      SheetBlocks::remember($sheet->getID(), ['id' => $sheet->getID(), 'update_observations' => '']);
      self::assertSame(['assetsign-block-observations'], array_keys(array_filter(self::blocks($sheet))));
      self::assertNotContains(true, self::blocks($sheet), 'Une seule fois.');
   }

   public function testAnotherSheetDoesNotOpenTheBlock(): void {
      $sheet = $this->sheet();
      SheetBlocks::remember($sheet->getID() + 1, ['update_kit' => '']);
      self::assertSame('', SheetBlocks::pull($sheet->getID()));
   }

   public function testActionsOfAnAlwaysVisiblePartReopenNothing(): void {
      self::assertSame('', SheetBlocks::forAction(['id' => 1, 'add_accessory' => '']));
      self::assertSame('', SheetBlocks::forAction(['add_inventoried_item' => '']));
      self::assertSame('kit', SheetBlocks::forAction(['add_inventoried_item' => '', 'sheet_block' => 'kit']));
      self::assertSame('', SheetBlocks::forAction(['sheet_block' => ['kit']]));
   }

   /** Un bloc nommé par une action et absent de la fiche ne se rouvrirait jamais. */
   public function testEveryActionPointsToABlockOfTheSheet(): void {
      $template = (string) file_get_contents(__DIR__ . '/../templates/assetsign_form.html.twig');
      foreach ((new \ReflectionClass(SheetBlocks::class))->getConstant('ACTIONS') as $action => $block) {
         self::assertStringContainsString("{name: '$block'", $template, $action);
      }
   }
}
