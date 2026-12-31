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

use PHPUnit\Framework\TestCase;

/**
 * Contraste des écrans du plugin dans toutes les palettes de GLPI, « midnight » comprise (WCAG 1.4.3).
 * La feuille public/css/assetsign-screens.css corrige les classes dont la couleur ne suit pas le thème.
 * Ce test échoue quand un gabarit emploie une classe de texte, de bouton, de ligne ou de liste colorée
 * qu'elle ne couvre pas, ou un fond clair fixe qu'elle ignore. Lecture de fichiers seulement : ni GLPI ni base.
 */
final class ScreenContrastTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const SHEET = self::ROOT . '/public/css/assetsign-screens.css';

    /** Classes dont la couleur est à vérifier sur fond clair et sur fond sombre. */
    private const WATCHED = '(?:text-(?:muted|secondary|primary|success|warning|danger|info|azure|blue|indigo'
        . '|purple|pink|red|orange|yellow|lime|green|teal|cyan)'
        . '|form-hint|btn-outline-[a-z]+|list-group-item-(?!action)[a-z]+'
        . '|table-(?:primary|secondary|success|warning|danger|info)|bg-[a-z]+-lt)';

    public function testWatchedClassesAreCovered(): void
    {
        $css = (string) file_get_contents(self::SHEET);
        $missing = [];
        foreach (self::screenTemplates() as $path => $source) {
            preg_match_all('/(?<![\w-])' . self::WATCHED . '(?![\w-])/', $source, $matches);
            foreach ($matches[0] as $class) {
                if (preg_match('/\.' . $class . '(?![\w-])/', $css) !== 1) {
                    $missing[$class] = $class . ' (' . basename($path) . ')';
                }
            }
        }

        self::assertSame(
            [],
            array_values($missing),
            'Classe à couvrir dans public/css/assetsign-screens.css, après mesure du contraste en « midnight ».'
        );
    }

    public function testLightSurfacesFollowTheTheme(): void
    {
        $css = (string) file_get_contents(self::SHEET);
        $missing = [];
        foreach (self::screenTemplates() as $source) {
            preg_match_all('/(?<![\w-])(?:bg-white|bg-light|table-light|text-dark)(?![\w-])/', $source, $matches);
            foreach ($matches[0] as $class) {
                if (!str_contains($css, '.' . $class)) {
                    $missing[$class] = $class;
                }
            }
        }

        self::assertSame([], array_values($missing), 'Fond ou texte fixe à couvrir pour les palettes sombres.');
    }

    public function testSheetStaysOnPluginScreensWithoutFixedColor(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::SHEET));

        self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(/', $css);
        preg_match_all('/([^{}]+)\{/', $css, $rules);
        self::assertNotEmpty($rules[1]);
        foreach ($rules[1] as $selector) {
            self::assertStringContainsString('link[href*="/assetsign-page.css"]) .page-body', $selector);
        }

        $setup = (string) file_get_contents(self::ROOT . '/setup.php');
        self::assertMatchesRegularExpression(
            '#REQUEST_URI.*/assetsign/front/.*\{\s*[^}]*css/assetsign-page\.css#',
            $setup
        );
    }

    /**
     * Gabarits affichés à l'écran : les courriels et le contenu des tickets ont leurs propres couleurs.
     *
     * @return array<string, string>
     */
    private static function screenTemplates(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string) $file);
            if (str_ends_with($path, '.twig') && !preg_match('#/(notifications|pdf|mail|email)/#', $path)) {
                $files[$path] = (string) file_get_contents($path);
            }
        }

        return $files;
    }
}
