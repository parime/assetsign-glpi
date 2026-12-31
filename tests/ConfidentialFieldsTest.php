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
use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ExternalSignature;
use GlpiPlugin\Assetsign\Token;

/**
 * Champs confidentiels : absents de l'API de GLPI, de la saisie que GLPI garde apres un refus et du journal. Un
 * nouvel objet dont la table a une telle colonne doit la declarer dans CONFIDENTIAL_FIELDS.
 */
final class ConfidentialFieldsTest extends AssetsignTestCase
{
   private const COLUMN = '/token|secret|passw|credential|private_key|api_?key|webhook_url|provider_config|(access|code)_hash/';

   protected function tearDown(): void {
       unset($_SESSION['saveInput']);
       parent::tearDown();
   }

   /** @return array<class-string<CommonDBTM>, list<string>> objet => colonnes confidentielles */
   private static function types(): array {
       global $DB;

       $types = [];
      foreach (glob(dirname(__DIR__) . '/src/*.php') ?: [] as $path) {
          $class = 'GlpiPlugin\\Assetsign\\' . basename($path, '.php');
         if (!class_exists($class) || !is_subclass_of($class, CommonDBTM::class) || (new \ReflectionClass($class))->isAbstract()) {
             continue;
         }
          $table = $class::getTable();
          $columns = $DB->tableExists($table) ? array_keys($DB->listFields($table)) : [];
          $columns = array_values(preg_grep(self::COLUMN, $columns) ?: []);
         if ($columns !== []) {
             $types[$class] = $columns;
         }
      }
       return $types;
   }

   public function testConfidentialColumnsStayOutOfTheApiAndOfTheKeptInput(): void {
       $types = self::types();
      foreach ([Config::class, ExternalSignature::class, Token::class] as $expected) {
          $this->assertArrayHasKey($expected, $types);
      }
      foreach ($types as $class => $columns) {
          $fields = ['name' => 'x'] + array_fill_keys($columns, 'valeur-' . 'fictive');
          $item = new $class();
          $item->input = $fields;
          (new \ReflectionMethod($item, 'saveInput'))->invoke($item);
          $this->assertSame(['name' => 'x'], $_SESSION['saveInput'][$class] ?? null, $class);
          $this->assertSame($fields, $item->input, $class . ' : la saisie en cours reste entiere');
          $class::unsetUndisclosedFields($fields);
          $this->assertSame(['name' => 'x'], $fields, $class);
      }
   }

   public function testNetworkErrorsNameOnlyTheHost(): void {
       $key = 'cle-' . 'fictive';
       $message = "cURL error 7: Failed to connect (see https://curl.example/doc.html) for https://hooks.example.org:8443/services/$key?sig=$key";
       $this->assertSame(
           'cURL error 7: Failed to connect (see https://curl.example/... for https://hooks.example.org:8443/...',
           Http::hostsOnly($message)
       );
       $this->assertSame('Could not reach "https://hooks.example.org/...".', Http::hostsOnly("Could not reach \"https://hooks.example.org/$key\"."));
       $this->assertSame('Idle timeout reached', Http::hostsOnly('Idle timeout reached'));
   }
}
