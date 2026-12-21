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
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\AssignedItems;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\NotificationTargetAttestation;

/**
 * Issue #471 : les types de matériel suivent la langue de la session (ou du destinataire d'un
 * e-mail), y compris quand un libellé a été enregistré dans une autre langue (instantané d'une
 * campagne lancée en français, ligne d'une feuille). Session en_GB ; aucun libellé traduit écrit en
 * dur : les libellés attendus viennent d'Assetsign::getItemtypeLabel(), comparés à ceux d'une
 * session française.
 */
final class ItemtypeLabelLanguageTest extends AssetsignTestCase
{
    use ForcesEnglishLanguage;

    private const TYPES = ['Computer', 'Monitor', 'Peripheral', 'Phone'];

    /** @return array<string, string> libellé de chaque type dans la langue donnée */
    private function labelsIn(string $language): array
    {
        $previous = (string) ($_SESSION['glpilanguage'] ?? '');
        $_SESSION['glpilanguage'] = $language;
        \Session::loadLanguage($language);
        $labels = [];
        foreach (self::TYPES as $itemtype) {
            $labels[$itemtype] = Assetsign::getItemtypeLabel($itemtype);
        }
        $_SESSION['glpilanguage'] = $previous;
        \Session::loadLanguage($previous);

        return $labels;
    }

    private function frenchSnapshotAttestation(): Attestation
    {
        $french = $this->labelsIn('fr_FR');
        $entityId = $this->createTestEntity(0, 'PHPUnit 471 ' . random_int(1000, 9999));
        $campaign = new Campaign();
        $campaignId = (int) $campaign->add([
            'name'          => 'PHPUnit campagne 471',
            'entities_id'   => $entityId,
            'users_id'      => 2,
            'date_deadline' => '2031-03-15',
            'status'        => CampaignLogic::CAMPAIGN_OPEN,
        ]);
        $attestation = new Attestation();
        $id = (int) $attestation->add([
            'plugin_assetsign_campaigns_id' => $campaignId,
            'users_id'                      => $this->createTestUser('Emma', 'English'),
            'entities_id'                   => $entityId,
            'status'                        => CampaignLogic::ATTESTATION_PENDING,
            // Instantané enregistré par une version antérieure, libellé figé en français.
            'items'                         => json_encode([
                ['itemtype' => 'Computer', 'items_id' => 1, 'type_label' => $french['Computer'], 'name' => 'PHPUnit PC-471', 'serial' => 'SN-471', 'otherserial' => ''],
                ['itemtype' => 'Phone', 'items_id' => 2, 'type_label' => $french['Phone'], 'name' => 'PHPUnit TEL-471', 'serial' => '', 'otherserial' => ''],
            ]),
        ]);
        $this->assertTrue($attestation->getFromDB($id));

        return $attestation;
    }

    public function testLabelsFollowTheSessionLanguage(): void
    {
        $english = $this->labelsIn('en_GB');
        $french = $this->labelsIn('fr_FR');
        foreach (self::TYPES as $itemtype) {
            $this->assertNotSame('', $english[$itemtype], $itemtype);
            $this->assertNotSame($french[$itemtype], $english[$itemtype], $itemtype . ' : traduit, pas figé');
            $this->assertSame($english[$itemtype], Assetsign::getItemtypeLabel($itemtype), 'session en_GB');
        }
    }

    public function testCampaignSnapshotAndNotificationAreShownInTheSessionLanguage(): void
    {
        $english = $this->labelsIn('en_GB');
        $attestation = $this->frenchSnapshotAttestation();

        $this->assertSame(
            [$english['Computer'], $english['Phone']],
            array_column($attestation->getItems(), 'type_label'),
            'Écran de l\'attestation et PDF : libellé recalculé depuis l\'itemtype'
        );

        $target = new NotificationTargetAttestation(0, 'attestation_invitation', $attestation);
        $target->addDataForTemplate('attestation_invitation');
        $this->assertSame(
            [$english['Computer'], $english['Phone']],
            array_column($target->data['items'], '##item.type##'),
            'E-mail : GLPI charge la langue du destinataire avant addDataForTemplate()'
        );
    }

    public function testNewSnapshotsAndSheetLinesUseTheSessionLanguage(): void
    {
        global $DB;
        $english = $this->labelsIn('en_GB');
        $french = $this->labelsIn('fr_FR');
        $entityId = $this->createTestEntity(0, 'PHPUnit 471 bis ' . random_int(1000, 9999));
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC-471-B');

        $this->assertSame($english['Computer'], AssignedItems::snapshot($computer)['type_label']);

        // Ligne de feuille enregistrée en français : relue dans la langue de la session.
        $sheet = $this->createBareAssetsign($entityId);
        $DB->insert(AssetsignItem::getTable(), [
            'plugin_assetsign_assetsigns_id' => $sheet->getID(),
            'itemtype'                       => 'Computer',
            'items_id'                       => $computer->getID(),
            'name'                           => 'PHPUnit PC-471-B',
            'type_label'                     => $french['Computer'],
        ]);
        $rows = AssetsignItem::getForAssetsign($sheet->getID());
        $this->assertSame([$english['Computer']], array_column($rows, 'type_label'));
    }
}
