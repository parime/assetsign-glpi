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

use PHPUnit\Framework\TestCase;

/** Formulaires lus dans leurs gabarits, ni GLPI ni base : question avant une suppression, saisie rendue après un refus. */
final class FormSafetyTemplatesTest extends TestCase
{
   private const ROOT = __DIR__ . '/..';

   /** Attributs d'une balise, expressions Twig comprises. */
   private const ATTRIBUTES = '(?:\{%.*?%\}|\{\{.*?\}\}|"[^"]*"|\'[^\']*\'|[^>"\'])*?';

   /** Une suppression ou un retrait demande toujours confirmation : sur le bouton ou sur son formulaire. */
   public function testDeletionsAskForConfirmation(): void {
      $verbs = 'purge|delete|remove|unlink|detach|clear|reset|erase|revoke|discard';
      $silent = [];
      $found = 0;
      foreach (self::screens() as $name => $source) {
         preg_match_all('#<button\b' . self::ATTRIBUTES . '>#s', $source, $buttons, PREG_OFFSET_CAPTURE);
         foreach ($buttons[0] as [$button, $offset]) {
            if (preg_match('/\bname="[^"]*(?:' . $verbs . ')/', $button) !== 1) {
               continue;
            }
            $found++;
            if (preg_match('/confirm\(|data-assetsign-confirm=/', $button . self::formOf($button, $source, $offset)) !== 1) {
               $silent[] = $name . ' : ' . $button;
            }
         }
      }

      self::assertGreaterThan(12, $found);
      self::assertSame([], $silent);
   }

   /** La saisie n'est gardée que pour des formulaires nommés, sans champ confidentiel. */
   public function testKeptFormsHaveANameAndNoConfidentialField(): void {
      $kept = [];
      foreach (self::screens() as $name => $source) {
         preg_match_all('#<form\b[^>]*data-assetsign-keep="([a-z-]+)".*?</form>#s', $source, $forms, PREG_SET_ORDER);
         self::assertCount(substr_count($source, 'data-assetsign-keep='), $forms, $name);
         foreach ($forms as [$form, $key]) {
            self::assertNotContains($name . ' ' . $key, $kept);
            self::assertStringContainsString('method="post"', $form, $name);
            self::assertDoesNotMatchRegularExpression(
               '/type="password"|name="[^"]*(?:passw|secret|(?<!csrf_)token|api_?key|credential)/i',
               $form,
               $name
            );
            $kept[] = $name . ' ' . $key;
         }
      }
      self::assertGreaterThan(20, count($kept));
   }

   public function testTheScriptIsLoadedAndSkipsPasswords(): void {
      self::assertStringContainsString("'js/form-draft.js'", self::read('setup.php'));
      $script = self::read('public/js/form-draft.js');
      self::assertStringContainsString("form.querySelector('input[type=\"password\"]') !== null", $script);
      self::assertStringContainsString('window.sessionStorage.removeItem(STORAGE_KEY)', $script);
      self::assertStringNotContainsString('localStorage', $script);
   }

   /** Balise du formulaire d'un bouton : celui de son attribut « form », sinon celui qui l'entoure, vide sans formulaire. */
   private static function formOf(string $button, string $source, int $offset): string {
      if (preg_match('/\bform="([\w-]+)"/', $button, $id) === 1) {
         preg_match('#<form\b[^>]*id="' . $id[1] . '"' . self::ATTRIBUTES . '>#s', implode('', self::screens()), $match);

         return $match[0] ?? '';
      }
      $before = substr($source, 0, $offset);
      $start = strrpos($before, '<form');
      if ($start === false || strpos($before, '</form>', $start) !== false) {
         return '';
      }
      preg_match('#<form\b' . self::ATTRIBUTES . '>#s', $source, $match, 0, $start);

      return $match[0] ?? '';
   }

   private static function read(string $path): string {
      return (string) file_get_contents(self::ROOT . '/' . $path);
   }

   /** @return array<string, string> gabarits, sans leurs commentaires */
   private static function screens(): array {
      $files = [];
      $directory = new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS);
      foreach (new \RecursiveIteratorIterator($directory) as $file) {
         $path = (string) $file;
         if (str_ends_with($path, '.twig')) {
            $files[basename($path)] = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($path));
         }
      }

      return $files;
   }
}
