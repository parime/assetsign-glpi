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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Console\RunExpirationCommand;
use GlpiPlugin\Assetsign\Console\RunRemindersCommand;
use GlpiPlugin\Assetsign\Console\WarnExpiringCommand;
use GlpiPlugin\Assetsign\Dashboard\CardProvider;
use GlpiPlugin\Assetsign\Dashboard\CsrIndicators;
use GlpiPlugin\Assetsign\EnvironmentalData;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Indicateurs RSE (issue #142), cartes du tableau de bord et commandes console : chaque
 * chiffre est calculé sur les seules entités actives de la session, jamais sur tout le parc.
 */
class DashboardIndicatorsTest extends AssetsignTestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['glpiactiveentities', 'glpiactiveentities_string', 'glpiactive_entity'] as $key) {
            $this->savedSession[$key] = $_SESSION[$key] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSession as $key => $value) {
            if ($value === null) {
                unset($_SESSION[$key]);
            } else {
                $_SESSION[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testCsrSummaryCountsTheFootprintsOfTheActiveEntityOnly(): void
    {
        global $DB;
        $entityId = $this->isolatedEntity('PHPUnit RSE');
        $withFootprint = $this->createTestComputer($entityId, 'PHPUnit PC RSE avec empreinte');
        $this->createTestComputer($entityId, 'PHPUnit PC RSE sans empreinte');
        $DB->insert(EnvironmentalData::getTable(), [
            'itemtype'                       => 'Computer',
            'items_id'                       => $withFootprint->getID(),
            'carbon_footprint_manufacturing' => 250.4,
        ]);
        $DB->insert('glpi_infocoms', [
            'entities_id' => $entityId,
            'itemtype'    => 'Computer',
            'items_id'    => $withFootprint->getID(),
            'use_date'    => date('Y-m-d', strtotime('-2 years')),
        ]);
        // Hors des entités actives : ne doit jamais compter.
        $other = $this->createTestEntity(0, 'PHPUnit RSE autre');
        $_SESSION['glpiactiveentities'] = [$entityId];
        $_SESSION['glpiactiveentities_string'] = (string) $entityId;
        $this->createTestComputer($other, 'PHPUnit PC RSE autre entite');

        $summary = CsrIndicators::collect();

        $this->assertSame(2, $summary['total_items']);
        $this->assertSame(1, $summary['with_footprint']);
        $this->assertSame(50, $summary['footprint_coverage']);
        $this->assertEqualsWithDelta(250.4, $summary['footprint_total'], 0.001);
        $this->assertNotNull($summary['average_age_years'], "L'âge moyen se calcule depuis la date de mise en service.");
        $this->assertEqualsWithDelta(2.0, $summary['average_age_years'], 0.1);
        $this->assertSame(0, $summary['footprint_from_carbon'], 'Sans le plugin Carbon, aucune empreinte ne vient de lui.');

        $card = CsrIndicators::carbonCard();
        $this->assertSame(250, $card['number']);
        $this->assertStringEndsWith('/plugins/assetsign/front/csr.php', $card['url']);
        $this->assertSame('ti ti-leaf', $card['icon']);
    }

    public function testEndOfLifeChannelsCountOnlyRecentlySignedSheets(): void
    {
        global $DB;
        $entityId = $this->isolatedEntity('PHPUnit RSE fin de vie');
        $don = $this->createBareAssetsign($entityId, Assetsign::TYPE_DON, Assetsign::STATUS_SIGNED);
        $vente = $this->createBareAssetsign($entityId, Assetsign::TYPE_VENTE, Assetsign::STATUS_SIGNED);
        $oldDestruction = $this->createBareAssetsign($entityId, Assetsign::TYPE_DESTRUCTION, Assetsign::STATUS_SIGNED);
        $pendingDon = $this->createBareAssetsign($entityId, Assetsign::TYPE_DON, Assetsign::STATUS_SENT);
        foreach ([$don, $vente, $pendingDon] as $sheet) {
            $DB->update(Assetsign::getTable(), ['date_signed' => date('Y-m-d H:i:s', strtotime('-1 month'))], ['id' => $sheet->getID()]);
        }
        $DB->update(Assetsign::getTable(), ['date_signed' => date('Y-m-d H:i:s', strtotime('-2 years'))], ['id' => $oldDestruction->getID()]);

        $summary = CsrIndicators::collect();

        $endOfLife = $summary['end_of_life'];
        $this->assertSame(1, $endOfLife['don']);
        $this->assertSame(1, $endOfLife['vente']);
        $this->assertSame(0, $endOfLife['destruction'], 'Destruction signée il y a deux ans : hors des 12 derniers mois.');
        $this->assertSame(100, $summary['second_life_rate'], 'Un don et une vente, aucune destruction sur 12 mois.');
        $this->assertSame(100, CsrIndicators::secondLifeCard()['number']);
        $this->assertSame(0, CsrIndicators::avoidedCard()['number']);
    }

    public function testStatusCardsCountTheSheetsOfTheActiveEntities(): void
    {
        $entityId = $this->isolatedEntity('PHPUnit Cartes');
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_VIEWED);
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED);
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_EXPIRED);
        $deleted = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_EXPIRED);
        $deleted->update(['id' => $deleted->getID(), 'is_deleted' => 1]);

        $this->assertSame(2, CardProvider::pending()['number']);
        $this->assertSame(1, CardProvider::signed()['number']);
        $this->assertSame(1, CardProvider::expired()['number'], 'Une fiche à la corbeille ne compte pas.');
        // Issue #571 : chaque carte ouvre la liste filtrée sur les fiches qu'elle compte.
        $this->assertStringContainsString('/plugins/assetsign/front/assetsign.php?', CardProvider::pending()['url']);
        parse_str((string) parse_url(CardProvider::expired()['url'], PHP_URL_QUERY), $query);
        $this->assertSame([(string) Assetsign::STATUS_EXPIRED], array_column($query['criteria'][0]['criteria'], 'value'));
        $this->assertSame(Assetsign::getIcon(), CardProvider::signed()['icon']);
    }

    public function testExpirationCommandExpiresAnOverdueSheet(): void
    {
        global $DB;
        $entityId = $this->createTestEntity(0, 'PHPUnit Commande expiration');
        $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $entityId, 'link_validity_days' => 5]);
        $overdue = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
        $recent = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
        $DB->update(Assetsign::getTable(), ['date_sent' => date('Y-m-d H:i:s', strtotime('-10 days'))], ['id' => $overdue->getID()]);
        $DB->update(Assetsign::getTable(), ['date_sent' => date('Y-m-d H:i:s', strtotime('-1 day'))], ['id' => $recent->getID()]);

        [$code, $output] = $this->runCommand(new RunExpirationCommand());

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertMatchesRegularExpression('/^[1-9]\d* /', $output, 'La commande annonce le nombre de fiches expirées.');
        $overdue->getFromDB($overdue->getID());
        $recent->getFromDB($recent->getID());
        $this->assertSame(Assetsign::STATUS_EXPIRED, (int) $overdue->fields['status']);
        $this->assertSame(Assetsign::STATUS_SENT, (int) $recent->fields['status']);
    }

    public function testReminderAndWarningCommandsReportTheirCount(): void
    {
        foreach ([new RunRemindersCommand(), new WarnExpiringCommand()] as $command) {
            [$code, $output] = $this->runCommand($command);
            $this->assertSame(Command::SUCCESS, $code);
            $this->assertMatchesRegularExpression('/^\d+ /', $output);
            $this->assertStringStartsWith('plugins:assetsign:', (string) $command->getName());
        }
    }

    /** @return array{0: int, 1: string} */
    private function runCommand(Command $command): array
    {
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput([]), $output);
        return [$code, $output->fetch()];
    }

    /** Entité de test seule active dans la session (les chiffres ne portent que sur elle). */
    private function isolatedEntity(string $name): int
    {
        $entityId = $this->createTestEntity(0, $name);
        $_SESSION['glpiactiveentities'] = [$entityId];
        $_SESSION['glpiactiveentities_string'] = (string) $entityId;
        $_SESSION['glpiactive_entity'] = $entityId;
        return $entityId;
    }
}
