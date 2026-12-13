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

use GlpiPlugin\Assetsign\Notification\NotificationTexts;
use PHPUnit\Framework\TestCase;

/**
 * Issue #236 : textes par défaut des notifications lus dans les gabarits Twig, version texte
 * dérivée du HTML.
 */
final class NotificationTextsTest extends TestCase
{
   public function testPlainTextPutsOneParagraphOrListItemPerLineWithoutTags(): void {
       $this->assertSame(
           "Bonjour\nVoici la liste :\nPC-1\nPC-2\n",
           NotificationTexts::plainText('<p>Bonjour</P ><p>Voici la liste :</p><ul><li>PC-1</li><li><b>PC-2</b></li></ul>')
       );
   }

   public function testEveryLanguageHasASubjectAndABodyForEachDepartureEvent(): void {
       foreach (['departure_created', 'departure_reminder', 'departure_signed'] as $event) {
           $texts = NotificationTexts::load('departure', $event);
           $this->assertSame(NotificationTexts::LANGUAGES, array_keys($texts), $event);
           foreach ($texts as $language => $text) {
               $this->assertNotSame('', trim($text['subject']), "$event $language");
               $this->assertStringContainsString('##departure.', $text['html'], "$event $language");
           }
       }
   }

   public function testAttestationTextsAreTranslatedNotCopied(): void {
       $texts = NotificationTexts::load('attestation', 'charter_invitation');
       $subjects = array_column($texts, 'subject');
       $this->assertCount(count(NotificationTexts::LANGUAGES), array_unique($subjects), 'un sujet différent par langue');
   }

   public function testUnknownEventIsRefused(): void {
       $this->expectException(\Throwable::class);
       NotificationTexts::load('departure', 'evenement_inexistant');
   }
}
