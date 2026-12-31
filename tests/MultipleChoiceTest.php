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

use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Kit;

/**
 * Issue #641 : listes à choix multiple de la configuration et des kits. Aucune assertion sur un libellé traduit.
 */
final class MultipleChoiceTest extends AssetsignTestCase
{
   private const LISTS = [
      'handover_states', 'return_states', 'donation_states', 'vente_states', 'destruction_states', 'reforme_states',
      'retired_states', 'stock_states', 'stock_repair_states',
   ];

   /** @var array<string, mixed> */
   private array $savedSession = [];
   private int $site;
   private int $elsewhere;

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $_SESSION['glpiID'] = 2;
       $this->site = $this->createTestEntity(0, 'PHPUnit 641 site');
       $this->elsewhere = $this->createTestEntity(0, 'PHPUnit 641 ailleurs');
       $this->seeOnly($this->site);
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

   private function seeOnly(int $entity): void {
       $_SESSION['glpiactive_entity'] = $entity;
       $_SESSION['glpiactiveentities'] = [$entity => $entity];
       $_SESSION['glpiactiveentities_string'] = (string) $entity;
       $_SESSION['glpiparententities'] = [0 => 0];
   }

   private function state(string $name, int $entity, bool $recursive = false): int {
       global $DB;
       $id = $this->createTestState('PHPUnit 641 ' . $name);
       $DB->update('glpi_states', ['entities_id' => $entity, 'is_recursive' => (int) $recursive], ['id' => $id]);
       return $id;
   }

    /** @return list<int> */
   private function stored(string $field): array {
       global $DB;
       $row = $DB->request(['FROM' => Config::getTable(), 'WHERE' => ['entities_id' => $this->site]])->current();
       return json_decode((string) $row[$field], true);
   }

    /** @param array<string, mixed> $values */
   private function store(array $values): void {
       global $DB;
       Config::upsertForEntity($this->site, ['managed_itemtypes' => ['Computer']]);
       $DB->update(Config::getTable(), $values, ['entities_id' => $this->site]);
   }

   private function form(): \DOMXPath {
       ob_start();
      try {
          Config::showConfigForm($this->site);
      } finally {
          $html = (string) ob_get_clean();
      }
       return $this->dom($html);
   }

   private function dom(string $html): \DOMXPath {
       $document = new \DOMDocument();
       @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
       return new \DOMXPath($document);
   }

    /** @return array<int, string> choix que le formulaire renverrait : ceux de la liste, puis ceux cochés dessous */
   private function selected(\DOMXPath $page, string $field): array {
       $options = [];
      foreach ($page->query('//select[@name="' . $field . '[]"]/option[@selected]') as $option) {
          $options[(int) $option->getAttribute('value')] = trim($option->textContent);
      }
      foreach ($page->query('//input[@type="checkbox"][@checked][@name="' . $field . '[]"]') as $box) {
          $options[(int) $box->getAttribute('value')] = trim($box->parentNode->textContent);
      }
       return $options;
   }

   public function testEveryStateListKeepsTheStoredChoiceAndSavesItUnchanged(): void {
       $own = $this->state('site', $this->site);
       $inherited = $this->state('racine', 0, true);
       $this->store(array_fill_keys(self::LISTS, json_encode([$own, $inherited])));

       $page = $this->form();
       $posted = [];
      foreach (self::LISTS as $field) {
          $posted[$field] = array_map('strval', array_keys($this->selected($page, $field)));
          $this->assertSame([(string) $own, (string) $inherited], $posted[$field], $field);
          $select = $page->query('//select[@name="' . $field . '[]"]')->item(0);
          $this->assertSame(1, $page->query('//label[@for="' . $select->getAttribute('id') . '"]')->length, $field . ' : libellé associé');
          $this->assertFalse($select->hasAttribute('disabled'), $field);
          $this->assertSame(0, $page->query('//input[@type="checkbox"][@name="' . $field . '[]"]')->length, $field);
      }

       Config::upsertForEntity($this->site, $posted);
      foreach (self::LISTS as $field) {
          $this->assertSame([$own, $inherited], $this->stored($field), $field);
      }
   }

   public function testEmptiedListsAreSavedAsEmpty(): void {
       $own = $this->state('site', $this->site);
       $this->store(array_fill_keys(self::LISTS, json_encode([$own])));

       // Ce que poste le navigateur : le seul champ caché, vide, qui précède la liste.
       $page = $this->form();
      foreach (self::LISTS as $field) {
          $this->assertSame(1, $page->query('//input[@type="hidden"][@name="' . $field . '"][@value=""]')->length, $field);
      }
       Config::upsertForEntity($this->site, array_fill_keys(self::LISTS, ''));

      foreach (self::LISTS as $field) {
          $this->assertSame([], $this->stored($field), $field);
      }
   }

   public function testDeletedOrInvisibleStateStaysUntilSomeoneRemovesIt(): void {
       $own = $this->state('site', $this->site);
       $hidden = $this->state('secret', $this->elsewhere);
       $deleted = 987654;
       $this->store(['handover_states' => json_encode([$own, $hidden, $deleted])]);

       $page = $this->form();
       $shown = $this->selected($page, 'handover_states');
       $this->assertSame([$own, $hidden, $deleted], array_keys($shown));
       $this->assertSame(1, $page->query('//select[@name="handover_states[]"]/option')->length, 'La liste ne garde que les choix qu\'elle propose.');
       $this->assertSame('PHPUnit 641 site', $shown[$own]);
       $this->assertStringNotContainsString('secret', $shown[$hidden], 'Le nom d\'un État non visible n\'est pas montré.');
       $this->assertStringContainsString((string) $hidden, $shown[$hidden]);
       $this->assertStringContainsString((string) $deleted, $shown[$deleted]);

       Config::upsertForEntity($this->site, ['handover_states' => [(string) $own, (string) $hidden, (string) $deleted]]);
       $this->assertSame([$own, $hidden, $deleted], $this->stored('handover_states'));

       Config::upsertForEntity($this->site, ['handover_states' => [(string) $own]]);
       $this->assertSame([$own], $this->stored('handover_states'));
   }

   public function testForgedStatesAreRefused(): void {
       $own = $this->state('site', $this->site);
       $hidden = $this->state('secret', $this->elsewhere);
       $private = $this->state('racine seule', 0);
       $this->store(['handover_states' => json_encode([$hidden])]);
       $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

       Config::upsertForEntity($this->site, [
          'handover_states' => [(string) $own],
          'vente_states'    => [(string) $own, (string) $hidden, (string) $private, '987654', '-3', 'x'],
       ]);

       $this->assertSame([$own], $this->stored('vente_states'), 'Enregistré pour un autre réglage ne suffit pas.');
       $this->assertSame([$own], $this->stored('handover_states'));
       $this->assertCount(1, $_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING] ?? []);
       unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
   }

   public function testReadOnlyPageCannotBeChanged(): void {
       $own = $this->state('site', $this->site);
       $this->store(['handover_states' => json_encode([$own])]);
       $_SESSION['glpiactiveprofile'][Config::$rightname] = READ;

       $page = $this->form();

      foreach ([...self::LISTS, 'managed_itemtypes', 'floor_plan_itemtypes'] as $field) {
          $this->assertTrue($page->query('//select[@name="' . $field . '[]"]')->item(0)->hasAttribute('disabled'), $field);
      }
       $this->assertSame([$own], array_keys($this->selected($page, 'handover_states')));
       $this->assertSame(0, $page->query('//button[@name="update"]')->length);
   }

   public function testStatesExcludedElsewhereAreNamedNextToTheRetiredList(): void {
       $donated = $this->state('donné', $this->site);
       $parent = $this->state('sorti', $this->site);
       $child = $this->createTestState('perdu', $parent);
       $hidden = $this->state('secret', $this->elsewhere);
       $this->store(['donation_states' => json_encode([$donated, $hidden]), 'retired_states' => json_encode([$parent])]);

       $page = $this->form();
       $this->assertSame([$parent], array_keys($this->selected($page, 'retired_states')));
       $general = $page->query('//*[@id="tab-lifecycle"]')->item(0)->textContent;
       $this->assertStringContainsString('PHPUnit 641 donné', $general);
       $this->assertStringContainsString('> perdu', $general, (string) $child);
       $this->assertStringNotContainsString('PHPUnit 641 secret', $general);
   }

   public function testItemtypeListsKeepTheirStoredFormat(): void {
       $this->store(['managed_itemtypes' => '["Computer","Phone"]', 'floor_plan_itemtypes' => '["Monitor"]']);
       $page = $this->form();
      foreach (['managed_itemtypes' => ['Computer', 'Phone'], 'floor_plan_itemtypes' => ['Monitor']] as $field => $expected) {
          $values = [];
         foreach ($page->query('//select[@name="' . $field . '[]"]/option[@selected]') as $option) {
             $values[] = $option->getAttribute('value');
         }
          $this->assertSame($expected, $values);
      }

       Config::upsertForEntity($this->site, ['managed_itemtypes' => ['Phone', 'Inconnu'], 'floor_plan_itemtypes' => '']);
       $this->assertSame(['Phone'], $this->stored('managed_itemtypes'));
       $this->assertSame([], $this->stored('floor_plan_itemtypes'));

       Config::upsertForEntity($this->site, ['manage_Monitor' => 1]);
       $this->assertSame(['Monitor'], $this->stored('managed_itemtypes'), 'Une clé par type reste acceptée (import).');
   }

   private function accessory(string $name, int $entity, int $active = 1): int {
       return (int) (new Accessory())->add(['entities_id' => $entity, 'is_recursive' => 0, 'name' => 'PHPUnit 641 ' . $name, 'is_active' => $active]);
   }

   public function testKitKeepsAnInactiveAccessoryAndRefusesAForgedOne(): void {
       global $DB;
       $bag = $this->accessory('sacoche', $this->site);
       $dock = $this->accessory('dock', $this->site);
       $hidden = $this->accessory('secret', $this->elsewhere);
       $kit = new Kit();
       $id = (int) $kit->add(['entities_id' => $this->site, 'name' => 'PHPUnit 641 kit', 'is_active' => 1, 'accessories_id' => [$bag, $dock, $hidden]]);
       $kit->getFromDB($id);
       $this->assertSame([$bag, $dock], $kit->getExpectedAccessoryIds());

       $DB->update(Accessory::getTable(), ['is_active' => 0], ['id' => $dock]);
       ob_start();
       $kit->displaySpecificTypeField($id, ['type' => 'assetsign_kit_accessories', 'label' => 'Accessoires']);
       $shown = $this->selected($this->dom((string) ob_get_clean()), 'accessories_id');
       $this->assertSame([$bag, $dock], array_keys($shown));
       $this->assertStringContainsString('PHPUnit 641 dock', $shown[$dock]);
       $this->assertNotSame('PHPUnit 641 dock', $shown[$dock], 'Un accessoire désactivé est signalé.');

       $kit->update(['id' => $id, 'accessories_id' => [(string) $bag, (string) $dock, (string) $hidden]]);
       $kit->getFromDB($id);
       $this->assertSame([$bag, $dock], $kit->getExpectedAccessoryIds());

       $kit->update(['id' => $id, 'accessories_id' => '']);
       $kit->getFromDB($id);
       $this->assertSame([], $kit->getExpectedAccessoryIds());
       unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
   }
}
