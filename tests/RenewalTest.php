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
       // Issue #615 : un matériel d'un changement en cours n'est pas repris par le changement mensuel.
       (new \Change())->update(['id' => $changeId, 'status' => \CommonITILObject::CLOSED]);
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

   /** @return array{0: int, 1: list<string>} entité et clés de ses matériels à renouveler */
   private function entityWithDueComputers(int $count, int $max): array {
       $entityId = $this->createTestEntity(0, 'PHPUnit Renouvellement choix ' . random_int(1, mt_getrandmax()));
       Config::upsertForEntity($entityId, ['renewal_default_years' => 4, 'renewal_change_max' => $max, 'renewal_monthly_change' => 1]);
       $keys = [];
      for ($i = 1; $i <= $count; $i++) {
          $keys[] = 'Computer:' . $this->computerWithInfocom($entityId, 'PC-CHOIX-' . $i, date('Y-m-d', strtotime("-9 years +$i days")), 4, 100);
      }
       $_SESSION['glpiactiveentities'] = [$entityId];
       return [$entityId, $keys];
   }

   /** Exécute avec les entités de la session d'origine rétablies ensuite. */
   private function keepingSession(callable $test): void {
       $before = $_SESSION['glpiactiveentities'] ?? [0];
      try {
          $test();
      } finally {
          $_SESSION['glpiactiveentities'] = $before;
      }
   }

   private function linkedKeys(int $changeId): array {
       global $DB;
       $keys = [];
      foreach ($DB->request(['FROM' => 'glpi_changes_items', 'WHERE' => ['changes_id' => $changeId], 'ORDER' => 'id']) as $row) {
          $keys[] = $row['itemtype'] . ':' . $row['items_id'];
      }
       return $keys;
   }

   /** Issue #615 : seuls les matériels cochés, jamais plus que le maximum, contrôlés par le serveur. */
   public function testChangeFromSelectionIsCheckedByTheServer(): void {
       $this->keepingSession(function (): void {
          [$entityId, $keys] = $this->entityWithDueComputers(4, 2);
          $refused = function (array $selection) use ($entityId): string {
             $before = countElementsInTable('glpi_changes', ['entities_id' => $entityId]);
            try {
                Renewal::createFromSelection($selection, 12, $entityId);
            } catch (\RuntimeException $e) {
                $this->assertSame($before, countElementsInTable('glpi_changes', ['entities_id' => $entityId]), 'Rien n\'est créé.');
                return $e->getMessage();
            }
             $this->fail('Le choix aurait dû être refusé.');
          };
          $this->assertNotSame('', $refused([]));
          $this->assertNotSame('', $refused([['Computer:1']]), 'Valeur imbriquée ignorée.');
          $this->assertStringContainsString('3', $refused(array_slice($keys, 0, 3)));
          $other = $this->createTestComputer($entityId, 'PC-NEUF');
          $this->assertStringContainsString('1', $refused([$keys[0], 'Computer:' . $other->getID()]), 'Hors de la liste.');
          $this->assertNotSame('', $refused([$keys[0], 'Session:1']));

          $changeId = Renewal::createFromSelection([$keys[2], $keys[0], $keys[0]], 12, $entityId);
          $this->assertSame([$keys[0], $keys[2]], $this->linkedKeys($changeId));

          // Les matériels déjà pris sont signalés dans la liste.
          $rows = Renewal::pageRows(Renewal::collect(12), Renewal::openChanges(), $entityId);
          $this->assertSame([$changeId, 0, $changeId, 0], array_column($rows, 'change_id'));
          $this->assertStringContainsString((string) $changeId, $rows[0]['change_url']);
          $this->assertSame('', $rows[1]['change_url']);

          // Un changement clos libère ses matériels.
          (new \Change())->update(['id' => $changeId, 'status' => \CommonITILObject::CLOSED]);
          $this->assertArrayNotHasKey($keys[0], Renewal::openChanges());
       });
   }

   /** Issue #615 : le changement mensuel s'arrête au maximum et dit combien de matériels restent. */
   public function testMonthlyChangeStopsAtTheMaximumAndSaysSo(): void {
       global $DB;

       $this->keepingSession(function () use ($DB): void {
          [$entityId, $keys] = $this->entityWithDueComputers(5, 2);
          $run = static function () use ($DB, $entityId): array {
             $DB->update(Config::getTable(), ['renewal_last_change' => null], ['entities_id' => $entityId]);
             Renewal::cronAssetsignRenewal(new \CronTask());
             return iterator_to_array($DB->request(['FROM' => 'glpi_changes', 'WHERE' => ['entities_id' => $entityId], 'ORDER' => 'id DESC']), false);
          };
          $first = $run();
          $this->assertCount(1, $first);
          $this->assertSame([$keys[0], $keys[1]], $this->linkedKeys((int) $first[0]['id']));
          $this->assertMatchesRegularExpression('/<strong>3 /', $first[0]['content'], 'Trois matériels restent.');
          $second = $run();
          $this->assertSame([$keys[2], $keys[3]], $this->linkedKeys((int) $second[0]['id']), 'Les suivants, pas les mêmes.');
          $third = $run();
          $this->assertSame([$keys[4]], $this->linkedKeys((int) $third[0]['id']));
          $this->assertStringNotContainsString('AssetSign &gt;', $third[0]['content']);
          $this->assertCount(3, $run(), 'Tout est déjà dans un changement en cours.');
       });
   }

   /** Issue #615 : page de la liste avec les cases, le maximum et le choix rendu après un refus. */
   public function testListOffersCheckboxesAndPages(): void {
       $this->keepingSession(function (): void {
          [$entityId, $keys] = $this->entityWithDueComputers(3, 2);
          $rows = Renewal::collect(12);
          $html = \Glpi\Application\View\TemplateRenderer::getInstance()->render('@assetsign/renewal.html.twig', [
             'rows' => Renewal::pageRows(array_slice($rows, 0, 2), ['Computer:0' => 1] + [$keys[0] => 999999999], $entityId),
             'total' => 3, 'filtered' => 3, 'paging' => ['page' => 1, 'pages' => 9, 'offset' => 0], 'per_page' => 2,
             'filters' => ['q' => '"><b>', 'itemtype' => '', 'year' => '', 'free' => false], 'query' => ['q' => '"><b>'],
             'itemtypes' => ['Computer' => 'PC'], 'change_max' => 2, 'storage_key' => 'k', 'restored' => [$keys[2] => '<i>nom</i>'],
             'budget' => Renewal::budgetWithLabels(\GlpiPlugin\Assetsign\RenewalLogic::budgetByYear($rows), $entityId, 0),
             'horizon' => 12, 'horizons' => [12], 'self_url' => '/r.php', 'today' => date('Y-m-d'),
             'can_change' => true, 'can_replace' => false, 'config_url' => '/c.php',
          ]);
          $this->assertSame(2, substr_count($html, 'name="items[]"'));
          $this->assertStringContainsString('data-max="2"', $html);
          $this->assertStringContainsString('page=9', $html);
          $this->assertStringNotContainsString('"><b>', $html);
          $this->assertStringNotContainsString('<i>nom</i>', $html);
          $this->assertStringNotContainsString('999999999', $html, 'Changement illisible : son numéro n\'est pas montré.');
       });
   }
}
