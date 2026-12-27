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
use GlpiPlugin\Assetsign\InterventionReport;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Token;

/**
 * Issue #536 : compte rendu d'intervention signe, rattache au ticket. Aucun libelle traduit n'est
 * verifie : seulement les donnees (fiche, instantane, documents, suivis) et les textes saisis.
 */
final class InterventionReportTest extends AssetsignTestCase
{
    private int $requester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requester = $this->createTestUser('Demandeur', 'Intervention');
    }

    private function ticket(): \Ticket
    {
        $ticket = new \Ticket();
        $ticket->getFromDB((int) $ticket->add([
            'name' => 'PHPUnit imprimante en panne', 'content' => 'L\'imprimante ne fonctionne plus.', 'entities_id' => 0,
            '_users_id_requester' => $this->requester,
        ]));
        return $ticket;
    }

    private function addTask(\Ticket $ticket, string $content, int $actiontime, bool $private): void
    {
        (new \TicketTask())->add([
            'tickets_id' => $ticket->getID(), 'content' => '<p>' . $content . '</p>', 'actiontime' => $actiontime,
            'is_private' => $private ? 1 : 0, 'date' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{0: \Ticket, 1: \Computer} */
    private function ticketWithTasksAndItem(): array
    {
        $ticket = $this->ticket();
        $computer = $this->createTestComputer(0, 'PHPUNIT-CR-PC');
        (new \Item_Ticket())->add(['tickets_id' => $ticket->getID(), 'itemtype' => 'Computer', 'items_id' => $computer->getID()]);
        $this->addTask($ticket, 'PHPUNIT-TACHE-PUBLIQUE', 1800, false);
        $this->addTask($ticket, 'PHPUNIT-TACHE-PRIVEE', 600, true);
        $ticket->getFromDB($ticket->getID());
        return [$ticket, $computer];
    }

    public function testCreatesASentSheetOnTheTicketWithASnapshotOfPublicTasks(): void
    {
        [$ticket, $computer] = $this->ticketWithTasksAndItem();

        $sheet = InterventionReport::createForTicket($ticket, [
            'users_id' => $this->requester, 'remaining_work' => 'PHPUNIT-RESTE', 'remarks' => 'PHPUNIT-REMARQUE',
        ]);

        $this->assertSame(Assetsign::TYPE_INTERVENTION, (int) $sheet->fields['type']);
        $this->assertSame(Assetsign::STATUS_SENT, (int) $sheet->fields['status']);
        $this->assertSame('Ticket', $sheet->fields['itemtype']);
        $this->assertSame($ticket->getID(), (int) $sheet->fields['items_id']);
        $this->assertSame($ticket->getID(), (int) $sheet->fields['tickets_id']);
        $this->assertSame($this->requester, (int) $sheet->fields['users_id']);
        $this->assertGreaterThan(0, (int) $sheet->fields['document_id_unsigned']);

        $report = InterventionReport::getForAssetsign($sheet->getID());
        $this->assertNotNull($report);
        $snapshot = $report->getSnapshot();
        $this->assertCount(1, $snapshot['tasks'], 'tâches publiques seulement par défaut');
        $this->assertStringContainsString('PHPUNIT-TACHE-PUBLIQUE', $snapshot['tasks'][0]['content']);
        $this->assertSame(1800, $snapshot['tasks_time']);
        $this->assertSame([['itemtype' => 'Computer', 'items_id' => $computer->getID()]], array_map(
            static fn (array $i): array => ['itemtype' => $i['itemtype'], 'items_id' => $i['items_id']],
            $snapshot['items']
        ));
        $this->assertSame('PHPUNIT-RESTE', $report->fields['remaining_work']);
    }

    public function testPrivateTasksAreIncludedOnlyOnRequest(): void
    {
        [$ticket] = $this->ticketWithTasksAndItem();

        $sheet = InterventionReport::createForTicket($ticket, ['users_id' => $this->requester, 'include_private_tasks' => 1]);

        $snapshot = InterventionReport::getForAssetsign($sheet->getID())->getSnapshot();
        $this->assertCount(2, $snapshot['tasks']);
        $this->assertSame(2400, $snapshot['tasks_time']);
    }

    public function testThePdfShowsTheSnapshotAndNotThePrivateTasks(): void
    {
        [$ticket] = $this->ticketWithTasksAndItem();
        $sheet = InterventionReport::createForTicket($ticket, ['users_id' => $this->requester, 'remaining_work' => 'PHPUNIT-RESTE']);

        $html = (new HandoverPdfBuilder())->renderHtml($sheet);

        $this->assertStringContainsString('PHPUNIT-TACHE-PUBLIQUE', $html);
        $this->assertStringContainsString('PHPUNIT-RESTE', $html);
        $this->assertStringContainsString('PHPUNIT-CR-PC', $html);
        $this->assertStringNotContainsString('PHPUNIT-TACHE-PRIVEE', $html);
    }

    public function testTheSnapshotIsFrozenWhenTheTicketChangesBeforeSignature(): void
    {
        [$ticket] = $this->ticketWithTasksAndItem();
        $sheet = InterventionReport::createForTicket($ticket, ['users_id' => $this->requester]);

        $this->addTask($ticket, 'PHPUNIT-TACHE-APRES-ENVOI', 900, false);

        $this->assertStringNotContainsString('PHPUNIT-TACHE-APRES-ENVOI', (new HandoverPdfBuilder())->renderHtml($sheet));
    }

    public function testTheSignerMustBeARequesterWithAnAccount(): void
    {
        $this->expectException(\RuntimeException::class);
        InterventionReport::createForTicket($this->ticket(), ['users_id' => $this->createTestUser('Pas', 'Demandeur')]);
    }

    public function testATooLongTextIsRefusedBeforeAnythingIsCreated(): void
    {
        $ticket = $this->ticket();
        try {
            InterventionReport::createForTicket($ticket, [
                'users_id' => $this->requester, 'remarks' => str_repeat('x', InterventionReport::MAX_TEXT_LENGTH + 1),
            ]);
            $this->fail('texte trop long accepté');
        } catch (\RuntimeException) {
            $this->assertSame(0, countElementsInTable(Assetsign::getTable(), ['tickets_id' => $ticket->getID()]));
        }
    }

    public function testCreationIsRefusedWithoutTheDedicatedRight(): void
    {
        $saved = $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] ?? null;
        $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = READ;
        try {
            $this->expectException(\RuntimeException::class);
            InterventionReport::createForTicket($this->ticket(), ['users_id' => $this->requester]);
        } finally {
            $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = $saved;
        }
    }

    public function testSigningLinksThePdfToTheTicketAndItsItemsWithoutSolvingTheTicket(): void
    {
        [$ticket, $computer] = $this->ticketWithTasksAndItem();
        $sheet = InterventionReport::createForTicket($ticket, ['users_id' => $this->requester]);
        $followupsBefore = countElementsInTable(\ITILFollowup::getTable(), ['itemtype' => 'Ticket', 'items_id' => $ticket->getID(), 'is_private' => 0]);
        $unsigned = new \Document();
        $unsigned->getFromDB((int) $sheet->fields['document_id_unsigned']);
        $tmp = 'phpunit-cr-signe-' . $sheet->getID() . '.pdf';
        copy(GLPI_DOC_DIR . '/' . $unsigned->fields['filepath'], GLPI_TMP_DIR . '/' . $tmp);

        $sheet->markSigned($tmp, ['ip' => '127.0.0.1', 'user_agent' => 'phpunit'], false);

        $sheet->getFromDB($sheet->getID());
        $signedId = (int) $sheet->fields['document_id_signed'];
        $this->assertGreaterThan(0, $signedId);
        $this->assertSame(1, countElementsInTable(\Document_Item::getTable(), ['documents_id' => $signedId, 'itemtype' => 'Ticket', 'items_id' => $ticket->getID()]));
        $this->assertSame(1, countElementsInTable(\Document_Item::getTable(), ['documents_id' => $signedId, 'itemtype' => 'Computer', 'items_id' => $computer->getID()]));
        $this->assertSame($followupsBefore + 1, countElementsInTable(\ITILFollowup::getTable(), ['itemtype' => 'Ticket', 'items_id' => $ticket->getID(), 'is_private' => 0]));
        $ticket->getFromDB($ticket->getID());
        $this->assertNotContains((int) $ticket->fields['status'], [\CommonITILObject::SOLVED, \CommonITILObject::CLOSED]);
    }

    public function testTheTicketTabNeedsTheDedicatedRightAndTheHandoverTabIgnoresReports(): void
    {
        $ticket = $this->ticket();
        InterventionReport::createForTicket($ticket, ['users_id' => $this->requester]);

        $this->assertNotSame('', (new InterventionReport())->getTabNameForItem($ticket));
        $this->assertSame(0, countElementsInTable(Assetsign::getTable(), [
            'tickets_id' => $ticket->getID(), 'is_deleted' => 0, 'NOT' => ['type' => Assetsign::TYPE_INTERVENTION],
        ]));

        $saved = $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] ?? null;
        $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = 0;
        try {
            $this->assertSame('', (new InterventionReport())->getTabNameForItem($ticket));
        } finally {
            $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = $saved;
        }
    }

    public function testFreeTextIsCleanedAndBounded(): void
    {
        $this->assertSame("ligne 1\nligne 2", InterventionReport::cleanText("  ligne 1\r\nligne 2\x07  "));
        $this->assertSame('-', InterventionReport::formatDuration(0));
        // Octets hors UTF-8 : remplacés, le reste du texte est gardé.
        $this->assertStringContainsString('remarque', InterventionReport::cleanText("remarque \xE9t\xE9"));
    }

    public function testTheTicketTotalTimeIsHiddenWhenPrivateTasksAreExcluded(): void
    {
        $snapshot = ['tasks_time' => 2700, 'ticket_time' => 3600];
        $this->assertFalse(InterventionReport::formatSnapshot($snapshot + ['include_private_tasks' => false])['show_ticket_time']);
        $this->assertTrue(InterventionReport::formatSnapshot($snapshot + ['include_private_tasks' => true])['show_ticket_time']);
    }

    public function testTheTicketTabListsTheReportsAndOffersInPersonSigning(): void
    {
        global $DB;
        [$ticket] = $this->ticketWithTasksAndItem();
        $DB->updateOrInsert('glpi_plugin_assetsign_configs', ['enable_in_person_signature' => 1], ['entities_id' => 0]);
        $sheet = InterventionReport::createForTicket($ticket, ['users_id' => $this->requester, 'remarks' => 'PHPUNIT-REMARQUE-ONGLET']);

        $reports = InterventionReport::getReportsForTicket($ticket);
        $this->assertCount(1, $reports);
        $this->assertSame($sheet->getID(), $reports[0]['sheet_id']);
        $this->assertFalse($reports[0]['is_signed']);
        $this->assertSame(0, $reports[0]['signed_doc']);
        $this->assertGreaterThan(0, $reports[0]['unsigned_doc']);
        $this->assertTrue($reports[0]['can_sign_in_person']);

        ob_start();
        $shown = InterventionReport::displayTabContentForItem($ticket);
        $html = (string) ob_get_clean();
        $this->assertTrue($shown);
        $this->assertStringContainsString('PHPUNIT-TACHE-PUBLIQUE', $html);
        $this->assertStringContainsString('name="sign_in_person"', $html);
        $this->assertStringContainsString('value="' . $reports[0]['id'] . '"', $html);

        $raw = InterventionReport::startInPersonSignature($reports[0]['id']);
        $this->assertNotSame('', $raw);
        $this->assertGreaterThan(0, countElementsInTable(Token::getTable(), [
            'plugin_assetsign_assetsigns_id' => $sheet->getID(), 'witness_users_id' => (int) \Session::getLoginUserID(),
        ]));
    }

    public function testInPersonSigningIsRefusedWithoutTheRightOrForAnUnknownReport(): void
    {
        $ticket = $this->ticket();
        InterventionReport::createForTicket($ticket, ['users_id' => $this->requester]);
        $reportId = InterventionReport::getReportsForTicket($ticket)[0]['id'];

        try {
            InterventionReport::startInPersonSignature(PHP_INT_MAX);
            $this->fail('Compte rendu inconnu accepte');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $saved = $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] ?? null;
        $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = READ | CREATE;
        try {
            $this->expectException(\RuntimeException::class);
            InterventionReport::startInPersonSignature($reportId);
        } finally {
            $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = $saved;
        }
    }

    public function testTheSampleUsedForTheTemplatePreviewIsComplete(): void
    {
        $sample = InterventionReport::getSampleDisplayData();
        $this->assertNotEmpty($sample['tasks']);
        $this->assertNotEmpty($sample['items']);
        $this->assertSame('1 h 05 min', InterventionReport::formatDuration(3900));
    }
}
