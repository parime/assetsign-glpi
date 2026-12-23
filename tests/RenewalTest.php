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

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Renewal;

/**
 * Issue #222 : materiels a renouveler d'une entite de test, ticket de changement groupe, et
 * changement mensuel une seule fois par mois.
 */
final class RenewalTest extends AssetsignTestCase
{
   private function computerWithInfocom(int $entityId, string $name, ?string $useDate, float $sinkTime, float $value): int {
       $computer = $this->createTestComputer($entityId, $name);
       (new \Infocom())->add([
           'itemtype'    => 'Computer',
           'items_id'    => $computer->getID(),
           'entities_id' => $entityId,
           'use_date'    => $useDate,
           'sink_time'   => $sinkTime,
           'value'       => $value,
       ]);
       return (int) $computer->getID();
   }

   public function testDueAssetsBudgetAndGroupedChange(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Renouvellement');
       Config::upsertForEntity($entityId, ['renewal_default_years' => 4, 'renewal_monthly_change' => 1]);
       $old = $this->computerWithInfocom($entityId, 'PC-AMORTI', date('Y-m-d', strtotime('-5 years')), 4, 900);
       $soon = $this->computerWithInfocom($entityId, 'PC-BIENTOT', date('Y-m-d', strtotime('-4 years +6 months')), 0, 1100);
       $this->computerWithInfocom($entityId, 'PC-RECENT', date('Y-m-d', strtotime('-1 year')), 4, 1300);
       $this->createTestComputer($entityId, 'PC-SANS-FICHE');

       $rows = Renewal::collect(12, $entityId);
       $this->assertSame(['PC-AMORTI', 'PC-BIENTOT'], array_column($rows, 'name'), 'Durée par défaut pour PC-BIENTOT.');
       $this->assertSame(['PC-AMORTI'], array_column(Renewal::collect(3, $entityId), 'name'));

       $csv = Renewal::toCsv($rows);
       $this->assertStringContainsString('PC-BIENTOT', $csv);
       $this->assertStringContainsString('1100,00', $csv);

       $changeId = Renewal::createChange($rows, 12, $entityId);
       $this->assertGreaterThan(0, $changeId);
       $linked = array_map('intval', array_column(iterator_to_array($DB->request([
           'FROM' => 'glpi_changes_items', 'WHERE' => ['changes_id' => $changeId, 'itemtype' => 'Computer'],
       ]), false), 'items_id'));
       sort($linked);
       $this->assertSame([$old, $soon], $linked);
       $this->assertSame(0, Renewal::createChange([], 12, $entityId), 'Rien à renouveler : pas de changement.');

       $task = new \CronTask();
       $countFor = static fn (): int => countElementsInTable('glpi_changes', ['entities_id' => $entityId]);
       $before = $countFor();
       Renewal::cronAssetsignRenewal($task);
       $this->assertSame($before + 1, $countFor());
       Renewal::cronAssetsignRenewal($task);
       $this->assertSame($before + 1, $countFor(), 'Un seul changement par mois.');
   }

   /** Issue #498 : matériel à renouveler (fin d'amortissement passée), avec un État. */
   private function dueComputer(int $entityId, string $name, int $statesId): int {
       global $DB;
       $id = $this->computerWithInfocom($entityId, $name, date('Y-m-d', strtotime('-5 years')), 4, 500);
       $DB->update('glpi_computers', ['states_id' => $statesId], ['id' => $id]);
       return $id;
   }

   public function testRetiredItemsAreLeftOutOfTheRenewal(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Renouvellement retires ' . random_int(1, mt_getrandmax()));
       $inUse = $this->createTestState('PHPUnit En service');
       $lost = $this->createTestState('PHPUnit Perdu');
       $stolen = $this->createTestState('PHPUnit Vole');
       $reformed = $this->createTestState('PHPUnit Reforme');
       $this->dueComputer($entityId, 'PC-EN-SERVICE', $inUse);
       $this->dueComputer($entityId, 'PC-SANS-ETAT', 0);
       $this->dueComputer($entityId, 'PC-PERDU', $lost);
       $this->dueComputer($entityId, 'PC-VOLE', $stolen);
       $this->dueComputer($entityId, 'PC-REFORME', $reformed);
       $trashed = $this->dueComputer($entityId, 'PC-CORBEILLE', $inUse);
       $DB->update('glpi_computers', ['is_deleted' => 1], ['id' => $trashed]);
       $template = $this->dueComputer($entityId, 'PC-GABARIT', $inUse);
       $DB->update('glpi_computers', ['is_template' => 1], ['id' => $template]);

       $names = static function () use ($entityId): array {
           $list = array_column(Renewal::collect(12, $entityId), 'name');
           sort($list);
           return $list;
       };

       // Sans réglage : seuls la corbeille et les gabarits sont écartés.
       $this->assertSame(['PC-EN-SERVICE', 'PC-PERDU', 'PC-REFORME', 'PC-SANS-ETAT', 'PC-VOLE'], $names());

       // États « retiré » choisis, plus l'État de réforme réglé dans son onglet.
       Config::upsertForEntity($entityId, ['retired_states' => ['0', (string) $lost, (string) $stolen], 'reforme_states' => [$reformed]]);
       $config = Config::getForEntity($entityId);
       $this->assertSame([$lost, $stolen], $config->getOwnRetiredStates(), 'valeur vide du formulaire ignorée');
       $retired = $config->getRetiredStates();
       sort($retired);
       $this->assertSame([$lost, $stolen, $reformed], $retired);
       $this->assertSame(['PC-EN-SERVICE', 'PC-SANS-ETAT'], $names());

       // Budget et ticket de changement : les matériels retirés n'y sont pas comptés.
       $rows = Renewal::collect(12, $entityId);
       $this->assertSame(1000.0, array_sum(array_column($rows, 'value')));

       // Un enregistrement qui ne parle pas des États retirés les conserve.
       Config::upsertForEntity($entityId, ['renewal_default_years' => 5, 'reforme_states' => [$reformed]]);
       $this->assertSame([$lost, $stolen], Config::getForEntity($entityId)->getOwnRetiredStates());
   }

   /**
    * Issue #504 : les États parents sont proposés (nom complet, avant leurs sous-États) et un État
    * parent exclu écarte aussi les matériels de ses sous-États.
    */
   public function testParentStateIsListedAndExcludesItsSubStates(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Renouvellement parent ' . random_int(1, mt_getrandmax()));
       $suffix = (string) random_int(1, mt_getrandmax());
       $parent = $this->createTestState('PHPUnit Retire ' . $suffix);
       $lost = $this->createTestState('PHPUnit Perdu', $parent);
       $inTransit = $this->createTestState('PHPUnit En transit', $lost);
       $inUse = $this->createTestState('PHPUnit En service ' . $suffix);
       $this->dueComputer($entityId, 'PC-PARENT', $parent);
       $this->dueComputer($entityId, 'PC-ENFANT', $lost);
       $this->dueComputer($entityId, 'PC-PETIT-ENFANT', $inTransit);
       $this->dueComputer($entityId, 'PC-EN-SERVICE', $inUse);

       $states = Config::getAllStates();
       $this->assertArrayHasKey($parent, $states, 'L\'État parent est proposé.');
       $this->assertSame($states[$parent] . ' > PHPUnit Perdu', $states[$lost]);
       $order = array_keys($states);
       $this->assertLessThan(array_search($lost, $order, true), array_search($parent, $order, true), 'Le parent avant son sous-État.');

       $names = static function () use ($entityId): array {
           $list = array_column(Renewal::collect(12, $entityId), 'name');
           sort($list);
           return $list;
       };

       // Seul le parent est coché : toute sa branche est écartée.
       Config::upsertForEntity($entityId, ['retired_states' => ['0', (string) $parent]]);
       $config = Config::getForEntity($entityId);
       $this->assertSame([$parent], $config->getDirectRetiredStates());
       $this->assertSame([$parent, $lost, $inTransit], $config->getRetiredStates());
       $this->assertSame(['PC-EN-SERVICE'], $names());

       // Seul le sous-État est coché : le parent reste dans le renouvellement.
       Config::upsertForEntity($entityId, ['retired_states' => ['0', (string) $lost]]);
       $this->assertSame(['PC-EN-SERVICE', 'PC-PARENT'], $names());
   }

   public function testAmountsUseTheCurrencyOfTheEntity(): void {
       $euro = $this->createTestEntity(0, 'PHPUnit Devise euro ' . random_int(1, mt_getrandmax()));
       Config::upsertForEntity($euro, ['renewal_default_years' => 4]);
       $this->assertStringEndsWith(' €', Config::getForEntity($euro)->formatAmount(1200.0), 'euro après le montant par défaut');

       $dollar = $this->createTestEntity(0, 'PHPUnit Devise dollar ' . random_int(1, mt_getrandmax()));
       Config::upsertForEntity($dollar, ['currency_symbol' => '$', 'currency_before' => '1']);
       $config = Config::getForEntity($dollar);
       $this->assertStringStartsWith('$ ', $config->formatAmount(1200.0));
       $this->assertStringNotContainsString('€', $config->formatAmount(1200.0));

       $this->computerWithInfocom($dollar, 'PC-DOLLAR', date('Y-m-d', strtotime('-5 years')), 4, 750);
       $rows = Renewal::withAmountLabels(Renewal::collect(12, $dollar), $dollar);
       $this->assertStringStartsWith('$ ', $rows[0]['value_label']);
       $budget = Renewal::budgetWithLabels(\GlpiPlugin\Assetsign\RenewalLogic::budgetByYear($rows), $dollar, 0);
       $this->assertStringStartsWith('$ ', array_values($budget)[0]['budget_label']);

       $changeId = Renewal::createChange($rows, 12, $dollar);
       $change = new \Change();
       $this->assertTrue($change->getFromDB($changeId));
       $this->assertStringContainsString('$ ', (string) $change->fields['name']);
       $this->assertStringNotContainsString('€', (string) $change->fields['content']);
   }
}
