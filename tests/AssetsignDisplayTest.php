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

/**
 * Valeurs de la liste des fiches (statut, type, liens vers les PDF), onglets « Attributions »
 * d'un matériel et « Remise de matériel » d'un ticket, et colonnes par défaut de la liste semées
 * à l'installation sans écraser une personnalisation. Aucune assertion sur un texte traduit.
 */
class AssetsignDisplayTest extends AssetsignTestCase
{
    public function testStatusAndTypeUseTheClassLabelsAndKeepAnUnknownValue(): void
    {
        $this->assertSame(Assetsign::getStatuses()[Assetsign::STATUS_SIGNED], Assetsign::getSpecificValueToDisplay('status', Assetsign::STATUS_SIGNED));
        $this->assertSame(Assetsign::getTypes()[Assetsign::TYPE_DON], Assetsign::getSpecificValueToDisplay('type', ['type' => Assetsign::TYPE_DON]));
        $this->assertSame(98, Assetsign::getSpecificValueToDisplay('status', 98), 'Statut inconnu : valeur brute.');
        $this->assertSame(97, Assetsign::getSpecificValueToDisplay('type', 97));
    }

    public function testEachPdfColumnLinksItsOwnDocument(): void
    {
        $links = [];
        foreach (['document_id_unsigned' => 11, 'document_id_signed' => 12, 'document_id_paper_scan' => 13] as $field => $documentId) {
            $this->assertSame('<span></span>', Assetsign::getSpecificValueToDisplay($field, 0), $field . ' vide : aucun lien.');
            $link = Assetsign::getSpecificValueToDisplay($field, [$field => $documentId]);
            $this->assertStringContainsString('/front/document.send.php?docid=' . $documentId, $link);
            $links[] = str_replace((string) $documentId, '', $link);
        }
        $this->assertCount(3, array_unique($links), 'Non signé, signé et scan papier portent chacun leur libellé.');
    }

    public function testItemTabCountsItsSheetsAndIgnoresUnmanagedTypes(): void
    {
        global $DB;

        $entity = $this->createTestEntity(0, 'PHPUnit Onglet attributions');
        $computer = $this->createTestComputer($entity, 'PHPUnit PC Onglet attributions');
        $tab = new Assetsign();
        $this->assertSame(0, self::badgeCount($tab->getTabNameForItem($computer)));

        foreach ([0, 0, 1] as $deleted) {
            $sheet = $this->createBareAssetsign($entity);
            $DB->update(Assetsign::getTable(), ['items_id' => $computer->getID(), 'is_deleted' => $deleted], ['id' => $sheet->getID()]);
        }
        $this->assertSame(2, self::badgeCount($tab->getTabNameForItem($computer)), 'Fiche supprimée non comptée.');

        $this->assertSame('', $tab->getTabNameForItem(new \Entity()), 'Pas d\'onglet sur un type non géré.');
    }

    public function testTicketTabCountsTheSheetsItOriginated(): void
    {
        global $DB;

        $entity = $this->createTestEntity(0, 'PHPUnit Onglet ticket');
        $ticket = new \Ticket();
        $ticketId = (int) $ticket->add(['name' => 'Demande de matériel fictive', 'content' => 'Poste fictif', 'entities_id' => $entity]);
        $this->assertGreaterThan(0, $ticketId);
        $ticket->getFromDB($ticketId);

        $sheet = $this->createBareAssetsign($entity);
        $DB->update(Assetsign::getTable(), ['tickets_id' => $ticketId], ['id' => $sheet->getID()]);

        $this->assertSame(1, self::badgeCount((new Assetsign())->getTabNameForItem($ticket)));
    }

    public function testTabsNeedTheReadRight(): void
    {
        $computer = $this->createTestComputer(0, 'PHPUnit PC Onglet sans droit');
        $saved = $_SESSION['glpiactiveprofile'][Assetsign::$rightname];
        $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = 0;
        try {
            $this->assertSame('', (new Assetsign())->getTabNameForItem($computer));
            $this->assertFalse(Assetsign::displayTabContentForItem($computer));
        } finally {
            $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = $saved;
        }
    }

    public function testDefaultListColumnsAreSeededOnceWithoutOverwritingACustomization(): void
    {
        global $DB;

        $DB->delete('glpi_displaypreferences', ['itemtype' => Assetsign::class]);
        $this->reinstall();
        $this->assertSame([15, 3, 4, 5, 6, 7, 10, 11, 12, 17], $this->columns());

        $this->reinstall();
        $this->assertSame([15, 3, 4, 5, 6, 7, 10, 11, 12, 17], $this->columns(), 'Relancer l\'installation ne duplique rien.');

        $DB->delete('glpi_displaypreferences', ['itemtype' => Assetsign::class, 'num' => [10, 11, 12, 17]]);
        $this->reinstall();
        $this->assertSame([15, 3, 4, 5, 6, 7], $this->columns(), 'Colonnes retirées par l\'administrateur : pas remises.');
    }

    private function reinstall(): void
    {
        ob_start();
        try {
            Assetsign::install(new \Migration(PLUGIN_ASSETSIGN_VERSION));
        } finally {
            ob_end_clean();
        }
    }

    /** @return list<int> */
    private function columns(): array
    {
        global $DB;

        $columns = [];
        foreach ($DB->request([
            'FROM'  => 'glpi_displaypreferences',
            'WHERE' => ['itemtype' => Assetsign::class, 'users_id' => 0],
            'ORDER' => 'rank',
        ]) as $row) {
            $columns[] = (int) $row['num'];
        }
        return $columns;
    }

    private static function badgeCount(string $tabName): int
    {
        preg_match('/data-testid="tab-count-badge">(\d+)</', $tabName, $matches);
        return isset($matches[1]) ? (int) $matches[1] : 0;
    }
}
