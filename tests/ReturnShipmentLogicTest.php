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

use GlpiPlugin\Assetsign\ReturnShipmentLogic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Issue #323 : règles du retour à distance (lien de suivi, délais, étapes). */
final class ReturnShipmentLogicTest extends TestCase
{
   /** @return array<int, array{string}> */
   public static function refusedTemplates(): array {
      return [
         [''],
         ['http://suivi.example/?n={tracking}'],
         ['javascript:alert("{tracking}")'],
         ['//suivi.example/{tracking}'],
         ['https://suivi.example/'],
         ['https://{tracking}.example/'],
         ['https://nom@suivi.example/{tracking}'],
         ['https://suivi.example/ {tracking}'],
         ['https://suivi.example/"{tracking}'],
         ["https://suivi.example/\n{tracking}"],
         ['https:///{tracking}'],
         ['https://suivi.example/{tracking}' . str_repeat('a', 255)],
      ];
   }

   #[DataProvider('refusedTemplates')]
   public function testUnsafeTemplatesAreRefused(string $template): void {
      $this->assertSame('', ReturnShipmentLogic::sanitizeUrlTemplate($template));
      $this->assertSame('', ReturnShipmentLogic::trackingUrl($template, 'FICTIF1'));
   }

   public function testTrackingNumberIsEncodedInTheLink(): void {
      $template = ' https://suivi.example/colis?n={tracking}&lang=fr ';

      $this->assertSame(trim($template), ReturnShipmentLogic::sanitizeUrlTemplate($template));
      $this->assertSame(
         'https://suivi.example/colis?n=A%2F1%20%26x%3D%22%3E&lang=fr',
         ReturnShipmentLogic::trackingUrl($template, 'A/1 &x=">')
      );
      $this->assertSame('', ReturnShipmentLogic::trackingUrl($template, ''));
   }

   public function testTextIsReducedToOneShortLine(): void {
      $this->assertSame('AB 12', ReturnShipmentLogic::cleanText("  AB\r\n12\t"));
      $this->assertSame(ReturnShipmentLogic::TEXT_MAX_LENGTH, mb_strlen(ReturnShipmentLogic::cleanText(str_repeat('é', 300))));
   }

   public function testDates(): void {
      $this->assertSame('2030-02-28', ReturnShipmentLogic::date('2030-02-28'));
      foreach (['2030-02-30', '28/02/2030', '', '2030-02-28 10:00'] as $value) {
         $this->assertNull(ReturnShipmentLogic::date($value), $value);
      }
      $this->assertSame(3, ReturnShipmentLogic::daysSince('2030-01-01 23:59:00', '2030-01-04'));
      $this->assertSame(-1, ReturnShipmentLogic::daysSince('2030-01-05', '2030-01-04'));
   }

   public function testDelaysAreSortedUniqueAndLimited(): void {
      $this->assertSame([2, 7, 10], ReturnShipmentLogic::delays('7, 2,x,7,-3,10,,99999'));
      $this->assertSame([], ReturnShipmentLogic::delays(''));
      $this->assertCount(10, ReturnShipmentLogic::delays(implode(',', range(1, 30))));
   }

   public function testReachedSteps(): void {
      $this->assertSame(0, ReturnShipmentLogic::reachedSteps('2030-01-01', [2, 7], '2030-01-02'));
      $this->assertSame(1, ReturnShipmentLogic::reachedSteps('2030-01-01', [2, 7], '2030-01-03'));
      $this->assertSame(2, ReturnShipmentLogic::reachedSteps('2030-01-01', [2, 7], '2030-02-01'));
   }
}
