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

use GlpiPlugin\Assetsign\WipeAttestation;

/**
 * Issue #322 : volumes de l'inventaire proposés comme supports à effacer (nom, point de montage,
 * capacité lisible, chiffrement) et valeurs affichées dans la liste des attestations. Les
 * assertions portent sur les données saisies et les libellés fournis par la classe elle-même,
 * jamais sur un texte traduit écrit en dur.
 */
class WipeAttestationDisplayTest extends AssetsignTestCase
{
    public function testVolumesAreListedWithTheirReadableCapacityAndEncryption(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit Effacement volumes');
        $computer = $this->createTestComputer($entity, 'PC-EFFACEMENT-VOLUMES');
        $volumes = [
            ['name' => 'Système', 'mountpoint' => 'C:', 'totalsize' => 1572864, 'encryption_status' => 1],
            ['name' => 'Données', 'mountpoint' => 'Données', 'totalsize' => 2048, 'encryption_status' => 2],
            ['name' => 'Cache', 'mountpoint' => '/var/cache', 'totalsize' => 512, 'encryption_status' => 0],
            ['name' => '', 'mountpoint' => '', 'totalsize' => 0, 'encryption_status' => 0],
        ];
        $ids = [];
        foreach ($volumes as $volume) {
            $ids[] = (int) (new \Item_Disk())->add($volume + [
                'itemtype'    => 'Computer',
                'items_id'    => $computer->getID(),
                'entities_id' => $entity,
            ]);
        }
        $this->assertNotContains(0, $ids);

        $media = WipeAttestation::getInventoryMedia($computer);

        $this->assertSame(['volume:' . $ids[0], 'volume:' . $ids[1], 'volume:' . $ids[2], 'volume:' . $ids[3]], array_column($media, 'key'));
        $this->assertSame(['volume', 'volume', 'volume', 'volume'], array_column($media, 'kind'));
        $this->assertStringContainsString('Système (C:)', $media[0]['label'], 'Point de montage ajouté au nom.');
        $this->assertStringNotContainsString('(Données)', $media[1]['label'], 'Point de montage identique au nom : pas répété.');
        $this->assertStringContainsString('Cache (/var/cache)', $media[2]['label']);
        $this->assertStringContainsString('#' . $ids[3], $media[3]['label'], 'Volume sans nom : son numéro.');

        $this->assertStringStartsWith('1,5 ', $media[0]['capacity'], 'Téraoctets avec une décimale.');
        $this->assertStringStartsWith('2 ', $media[1]['capacity'], 'Gigaoctets ronds sans décimale inutile.');
        $this->assertStringStartsWith('512 ', $media[2]['capacity']);
        $this->assertSame('', $media[3]['capacity'], 'Taille inconnue : rien d\'affiché.');
        $this->assertNotSame($media[0]['capacity'], $media[1]['capacity']);

        $this->assertSame('', $media[0]['serial'], 'Un volume n\'a pas de numéro de série.');
        $this->assertCount(3, array_unique(array_column(array_slice($media, 0, 3), 'encryption')), 'Chiffré, partiel et non chiffré se distinguent.');
        $this->assertSame($media[2]['encryption'], $media[3]['encryption'], 'Statut inconnu : non chiffré.');
    }

    public function testDeletedVolumesAndOtherItemsAreNotOffered(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit Effacement volumes isolés');
        $computer = $this->createTestComputer($entity, 'PC-EFFACEMENT-ISOLE');
        $other = $this->createTestComputer($entity, 'PC-EFFACEMENT-AUTRE');
        (new \Item_Disk())->add(['itemtype' => 'Computer', 'items_id' => $other->getID(), 'name' => 'Autre', 'entities_id' => $entity]);
        (new \Item_Disk())->add(['itemtype' => 'Computer', 'items_id' => $computer->getID(), 'name' => 'Supprimé', 'is_deleted' => 1, 'entities_id' => $entity]);

        $this->assertSame([], WipeAttestation::getInventoryMedia($computer));
    }

    public function testListValuesUseTheClassLabelsAndLinkTheDocument(): void
    {
        $method = WipeAttestation::getSpecificValueToDisplay('method', WipeAttestation::METHOD_CRYPTO_ERASE);
        $this->assertSame(htmlescape(WipeAttestation::getMethodLabels()[WipeAttestation::METHOD_CRYPTO_ERASE]), $method);
        $this->assertSame('', WipeAttestation::getSpecificValueToDisplay('method', 'methode-inconnue'));

        $level = WipeAttestation::getSpecificValueToDisplay('nist_level', ['nist_level' => WipeAttestation::LEVEL_PURGE]);
        $this->assertSame(htmlescape(WipeAttestation::getLevelLabels()[WipeAttestation::LEVEL_PURGE]), $level);

        $failed = WipeAttestation::getSpecificValueToDisplay('verification_result', WipeAttestation::RESULT_FAILED);
        $this->assertStringContainsString(htmlescape(WipeAttestation::getResultLabels()[WipeAttestation::RESULT_FAILED]), $failed);
        $this->assertNotSame($failed, WipeAttestation::getSpecificValueToDisplay('verification_result', WipeAttestation::RESULT_VERIFIED));

        $this->assertSame('', WipeAttestation::getSpecificValueToDisplay('documents_id', 0), 'Sans PDF, aucun lien.');
        $this->assertStringContainsString('/front/document.send.php?docid=77', WipeAttestation::getSpecificValueToDisplay('documents_id', 77));
    }

    public function testItemColumnLinksAReadableItemOnly(): void
    {
        $computer = $this->createTestComputer(0, 'PC-EFFACEMENT-LIEN');

        $link = WipeAttestation::getSpecificValueToDisplay('items_id', ['itemtype' => 'Computer', 'items_id' => $computer->getID()]);
        $this->assertStringContainsString('PC-EFFACEMENT-LIEN', $link);
        $this->assertStringContainsString((string) $computer->getLinkURL(), $link);

        $this->assertSame('#999999999', WipeAttestation::getSpecificValueToDisplay('items_id', ['itemtype' => 'Computer', 'items_id' => 999999999]));
        $this->assertSame('#5', WipeAttestation::getSpecificValueToDisplay('items_id', ['itemtype' => 'Ticket', 'items_id' => 5]), 'Type non géré : simple numéro.');
    }
}
