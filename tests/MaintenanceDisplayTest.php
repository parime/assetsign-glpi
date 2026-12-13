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
use GlpiPlugin\Assetsign\CustodyCase;
use GlpiPlugin\Assetsign\DamageMarker;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\Profile;

/**
 * Fiches de maintenance et chaîne de possession : colonnes de la liste, onglets selon les
 * droits, repères de dégâts et photos (un fichier non reçu par HTTP n'est jamais joint).
 */
class MaintenanceDisplayTest extends AssetsignTestCase
{
    /** @var array<string, int> */
    private array $savedRights = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([Maintenance::$rightname, Profile::RIGHT_CUSTODY] as $right) {
            $this->savedRights[$right] = (int) ($_SESSION['glpiactiveprofile'][$right] ?? 0);
            $_SESSION['glpiactiveprofile'][$right] = ALLSTANDARDRIGHT;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedRights as $right => $value) {
            $_SESSION['glpiactiveprofile'][$right] = $value;
        }
        parent::tearDown();
    }

    public function testKindAndDocumentColumns(): void
    {
        $preparation = Maintenance::getSpecificValueToDisplay('kind', Maintenance::KIND_PREPARATION);
        $maintenance = Maintenance::getSpecificValueToDisplay('kind', ['kind' => Maintenance::KIND_MAINTENANCE]);

        $this->assertNotSame('', $preparation);
        $this->assertNotSame($preparation, $maintenance);
        $this->assertSame('', Maintenance::getSpecificValueToDisplay('document_id', 0), 'Sans PDF, aucun lien.');
        $this->assertStringContainsString('/front/document.send.php?docid=42', Maintenance::getSpecificValueToDisplay('document_id', 42));
    }

    public function testTabsFollowTheRightAndTheItemType(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Maintenance Onglets');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Maintenance Onglets');
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 999999001];
        $user = new \User();
        $user->fields = ['id' => 999999002];
        $tab = new Maintenance();

        $this->assertNotSame('', $tab->getTabNameForItem($computer));
        $this->assertNotSame('', $tab->getTabNameForItem($ticket), 'Onglet « préparation de poste » sur le ticket.');
        $this->assertSame('', $tab->getTabNameForItem($user), 'Un utilisateur n\'est pas un matériel géré.');
        $this->assertFalse(Maintenance::displayTabContentForItem(new \Central()));

        $_SESSION['glpiactiveprofile'][Maintenance::$rightname] = 0;
        $this->assertSame('', $tab->getTabNameForItem($computer));
        $this->assertFalse(Maintenance::displayTabContentForItem($computer));
    }

    public function testDamageMarkersAreRecordedWithTheSheet(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Maintenance Reperes');
        Config::upsertForEntity($entityId, ['enable_maintenance_signature' => 0]);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Maintenance Reperes');

        $id = Maintenance::createWithChecklist('Computer', $computer->getID(), $entityId, [], 'Repères', [
            ['view_index' => 0, 'x' => 0.25, 'y' => 0.5, 'severity' => 2, 'comment' => 'Rayure'],
        ]);

        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, countElementsInTable(DamageMarker::getTable(), ['plugin_assetsign_maintenances_id' => $id]));
    }

    public function testALocalFileIsNeverStoredAsAPhoto(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Maintenance Photo');
        Config::upsertForEntity($entityId, ['enable_maintenance_signature' => 0]);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Maintenance Photo');
        $name = 'phpunit-photo-' . bin2hex(random_bytes(6)) . '.jpg';
        $localFile = GLPI_TMP_DIR . '/' . $name;
        file_put_contents($localFile, 'faux jpeg');

        try {
            $id = Maintenance::createWithChecklist('Computer', $computer->getID(), $entityId, [], 'Photo', [], null, [], Maintenance::KIND_MAINTENANCE, 0, [
                ['name' => $name, 'tmp_name' => $localFile, 'error' => UPLOAD_ERR_OK],
            ]);
        } finally {
            @unlink($localFile);
        }

        $this->assertGreaterThan(0, $id, 'La fiche est créée, seule la photo est écartée.');
        $this->assertSame(0, countElementsInTable('glpi_documents', ['name' => $name]));
    }

    public function testCustodyColumnsLinkTheItemAndTheDocument(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Possession Colonnes');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Possession Colonnes');

        $item = CustodyCase::getSpecificValueToDisplay('items_id', ['itemtype' => 'Computer', 'items_id' => $computer->getID()]);
        $missing = CustodyCase::getSpecificValueToDisplay('items_id', ['itemtype' => 'Computer', 'items_id' => 999999003]);
        $open = CustodyCase::getSpecificValueToDisplay('status', CustodyCase::STATUS_OPEN);
        $closed = CustodyCase::getSpecificValueToDisplay('status', CustodyCase::STATUS_CLOSED);

        $this->assertStringContainsString('PHPUnit PC Possession Colonnes', $item);
        $this->assertStringContainsString('href=', $item);
        $this->assertSame('#999999003', $missing, 'Un matériel introuvable est affiché par son numéro, sans lien.');
        $this->assertStringContainsString('<span class="badge', $open);
        $this->assertNotSame($open, $closed);
        $this->assertNotSame(CustodyCase::getStatusColor(CustodyCase::STATUS_OPEN), CustodyCase::getStatusColor(CustodyCase::STATUS_CLOSED));
        $this->assertSame(
            htmlescape(CustodyCase::getClosureLabels()[CustodyCase::CLOSURE_DESTROYED]),
            CustodyCase::getSpecificValueToDisplay('closure', CustodyCase::CLOSURE_DESTROYED)
        );
        $this->assertSame('', CustodyCase::getSpecificValueToDisplay('closure', 'inconnue'));
        $this->assertSame('', CustodyCase::getSpecificValueToDisplay('documents_id', 0));
        $this->assertStringContainsString('docid=7', CustodyCase::getSpecificValueToDisplay('documents_id', 7));
        $this->assertFalse(CustodyCase::canDelete(), 'Une chaîne de possession ne se supprime jamais.');
    }

    public function testCustodyTabFollowsTheDedicatedRight(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Possession Onglet');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Possession Onglet');
        $user = new \User();
        $user->fields = ['id' => 999999004];

        $this->assertNotSame('', (new CustodyCase())->getTabNameForItem($computer));
        $this->assertSame('', (new CustodyCase())->getTabNameForItem($user));

        ob_start();
        $shown = CustodyCase::displayTabContentForItem($computer);
        ob_end_clean();
        $this->assertTrue($shown);

        $_SESSION['glpiactiveprofile'][Profile::RIGHT_CUSTODY] = 0;
        $this->assertSame('', (new CustodyCase())->getTabNameForItem($computer));
        $this->assertFalse(CustodyCase::displayTabContentForItem($computer));
    }
}
