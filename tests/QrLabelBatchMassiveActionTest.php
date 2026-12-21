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

use GlpiPlugin\Assetsign\PassportEvent;
use GlpiPlugin\Assetsign\QrLabelBatch;
use MassiveAction;

/**
 * Issue #278 : action de masse « Imprimer les étiquettes QR ». Chaque matériel sélectionné est
 * contrôlé (droit de lecture), seuls les matériels lisibles entrent dans le lot, et la page
 * d'impression reçoit le jeton du lot. Le MassiveAction est construit au stade « process »,
 * comme dans MassiveActionTest.
 */
class QrLabelBatchMassiveActionTest extends AssetsignTestCase
{
    /** @param list<int> $ids */
    private static function massiveAction(string $action, array $ids): MassiveAction
    {
        return new MassiveAction([
            'items'       => ['Computer' => array_combine($ids, $ids)],
            'action'      => $action,
            'processor'   => QrLabelBatch::class,
            'action_name' => $action,
        ], [], 'process');
    }

    public function testReadableItemsGoIntoTheBatchAndTheOthersAreRefused(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit QrMasse');
        $first = $this->createTestComputer($entity, 'PHPUnit PC QrMasse 1');
        $second = $this->createTestComputer($entity, 'PHPUnit PC QrMasse 2');

        $results = self::massiveAction(QrLabelBatch::ACTION, [$first->getID(), 999999999, $second->getID()])->process();

        $this->assertSame(2, $results['ok']);
        $this->assertSame(1, $results['noright'], 'Matériel introuvable : refusé, jamais imprimé.');
        $this->assertStringStartsWith(QrLabelBatch::getPrintURL(''), (string) $results['redirect']);

        parse_str((string) parse_url((string) $results['redirect'], PHP_URL_QUERY), $query);
        $batch = QrLabelBatch::resolve((string) ($query['batch'] ?? ''));
        $this->assertNotNull($batch);
        $this->assertSame(['PHPUnit PC QrMasse 1', 'PHPUnit PC QrMasse 2'], array_column($batch['labels'], 'item_name'));
    }

    public function testWithoutThePassportReadRightNothingIsPrinted(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit QrMasse sans droit');
        $computer = $this->createTestComputer($entity, 'PHPUnit PC QrMasse sans droit');

        $saved = $_SESSION['glpiactiveprofile'][PassportEvent::$rightname] ?? 0;
        $_SESSION['glpiactiveprofile'][PassportEvent::$rightname] = 0;
        try {
            $this->assertSame([], QrLabelBatch::massiveActionsFor('Computer'), 'Action non proposée.');
            $results = self::massiveAction(QrLabelBatch::ACTION, [$computer->getID()])->process();
        } finally {
            $_SESSION['glpiactiveprofile'][PassportEvent::$rightname] = $saved;
        }

        $this->assertSame(0, $results['ok']);
        $this->assertSame(1, $results['noright']);
        $this->assertStringNotContainsString('qrlabels.php', (string) $results['redirect'], 'Aucune planche ouverte.');
    }

    public function testConfirmationIsShownForThePrintActionOnly(): void
    {
        $computer = $this->createTestComputer(0, 'PHPUnit PC QrMasse confirmation');

        ob_start();
        $shown = QrLabelBatch::showMassiveActionsSubForm(self::massiveAction(QrLabelBatch::ACTION, [$computer->getID()]));
        $html = (string) ob_get_clean();
        $this->assertTrue($shown);
        $this->assertStringContainsString((string) QrLabelBatch::MAX_ITEMS, $html, 'Le plafond du lot est annoncé.');

        $this->assertFalse(QrLabelBatch::showMassiveActionsSubForm(self::massiveAction('autre_action', [$computer->getID()])));
    }
}
