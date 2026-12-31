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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #346 : garde-fous d'accessibilité des écrans que le parcours des pages (axe-core) n'ouvre pas,
 * dont les pages de signature, qui demandent un lien. Lecture de fichiers seulement : ni GLPI ni base.
 */
final class AccessibilityTemplatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function signaturePages(): array
    {
        return [
            'compte GLPI' => ['templates/sign_page.html.twig', ['status-msg', 'comment-status-msg', 'delegate-status-msg']],
            'sans compte' => ['templates/external_sign.html.twig', ['status-msg', 'code-status']],
        ];
    }

    /** @param list<string> $messages */
    #[DataProvider('signaturePages')]
    public function testSignaturePageKeepsItsLandmarksAndAnnouncements(string $template, array $messages): void
    {
        $source = self::read($template);

        self::assertStringContainsString('<main class="wrap"', $source);
        self::assertDoesNotMatchRegularExpression('/<html lang="[a-z]{2}">/', $source, 'Langue de la page en dur.');
        foreach ($messages as $id) {
            self::assertMatchesRegularExpression('/id="' . $id . '" role="status"/', $source, $id);
        }
        self::assertStringContainsString('aria-describedby="submit-hint"', $source);
        self::assertStringContainsString('id="pdf-container"', $source);
        self::assertStringContainsString("__('Ouvrir le document (PDF)', 'assetsign')", $source);
    }

    public function testIconOnlyButtonsHaveAName(): void
    {
        $unnamed = [];
        foreach ((array) glob(self::ROOT . '/templates/*.twig') as $file) {
            preg_match_all(
                '#<(?:a|button)\b(?:\{%[^%]*%\}|\{\{[^}]*\}\}|[^>])*>\s*<i [^>]*></i>\s*</(?:a|button)>#s',
                (string) file_get_contents((string) $file),
                $matches
            );
            foreach ($matches[0] as $control) {
                if (!str_contains($control, 'aria-label=')) {
                    $unnamed[] = basename((string) $file) . ' : ' . $control;
                }
            }
        }

        self::assertSame([], $unnamed);
    }

    public function testDamageMarkersAreNamedAndUsableWithTheKeyboard(): void
    {
        self::assertStringContainsString('aria-label=', self::read('templates/_damage_marker.html.twig'));
        foreach (['damage-annotation.js', 'damage-annotation-local.js'] as $script) {
            $source = self::read('public/js/sign/' . $script);
            self::assertStringContainsString('a11y.keys(', $source, $script);
            self::assertStringContainsString('a11y.addButton(', $source, $script);
        }
    }
}
