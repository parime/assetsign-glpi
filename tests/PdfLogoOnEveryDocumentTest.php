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

use Document;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;

/**
 * Issue #481 : le logo de l'entité, visible dans l'aperçu, manquait dans le PDF final de
 * l'attestation de détention (ainsi que du rapport de campagne et du récapitulatif de départ).
 * On génère les vrais PDF avec un logo PNG comme celui du signalement (couche alpha, entrelacé
 * Adam7) et on vérifie que l'image est bien incluse dans le fichier (objet /Image aux dimensions
 * du logo, avec son masque de transparence). Aucune assertion sur un libellé traduit.
 */
final class PdfLogoOnEveryDocumentTest extends AssetsignTestCase
{
    private const LOGO_WIDTH  = 500;
    private const LOGO_HEIGHT = 175;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private static function fakeSignaturePng(): string
    {
        $image = imagecreatetruecolor(200, 80);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imageline($image, 20, 40, 180, 40, (int) imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /** Logo PNG RGBA entrelacé sur fond transparent, enregistré comme logo de l'entité. */
    private function useInterlacedAlphaLogo(int $entityId): void
    {
        $image = imagecreatetruecolor(self::LOGO_WIDTH, self::LOGO_HEIGHT);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 255, 255, 255, 127));
        imagefilledrectangle($image, 20, 40, 160, 130, (int) imagecolorallocatealpha($image, 30, 80, 170, 0));
        imagefilledrectangle($image, 180, 70, 480, 100, (int) imagecolorallocatealpha($image, 20, 30, 40, 40));
        imageinterlace($image, true);
        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        $this->assertSame(1, ord($binary[28]), 'Le logo de test est bien entrelacé (en-tête IHDR).');

        $relative = 'PNG/ph/phpunit-logo481-' . bin2hex(random_bytes(6)) . '.png';
        @mkdir(GLPI_DOC_DIR . '/PNG/ph', 0775, true);
        file_put_contents(GLPI_DOC_DIR . '/' . $relative, $binary);
        $this->files[] = GLPI_DOC_DIR . '/' . $relative;

        global $DB;
        $DB->insert('glpi_documents', [
            'name'        => 'PHPUnit logo 481',
            'filename'    => basename($relative),
            'filepath'    => $relative,
            'mime'        => 'image/png',
            'entities_id' => $entityId,
            'sha1sum'     => sha1($binary),
        ]);
        $documentsId = (int) $DB->insertId();

        // Un logo imposé par une entité parente l'emporterait : levé le temps du test.
        $DB->update(Config::getTable(), ['logo_force_children' => 0], ['logo_force_children' => 1]);
        Config::upsertForEntity($entityId, ['company_name' => 'PHPUnit Societe 481']);
        $DB->update(Config::getTable(), ['logo_documents_id' => $documentsId], ['entities_id' => $entityId]);
    }

    private static function containsLogoImage(string $pdf): bool
    {
        return preg_match(
            '#/Subtype /Image\s*/Width ' . self::LOGO_WIDTH . '\s*/Height ' . self::LOGO_HEIGHT . '\s*/SMask #',
            $pdf
        ) === 1;
    }

    private function storedPdf(int $documentsId): string
    {
        $document = new Document();
        $this->assertTrue($document->getFromDB($documentsId));
        $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
        $this->files[] = $path;
        $binary = (string) file_get_contents($path);
        $this->assertStringStartsWith('%PDF-', $binary);
        return $binary;
    }

    private function holder(int $entityId): int
    {
        global $DB;
        $usersId = $this->createTestUser('Logo', 'Detenteur481', ['entities_id' => $entityId]);
        if (countElementsInTable('glpi_profiles_users', ['users_id' => $usersId, 'entities_id' => $entityId]) === 0) {
            $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
        }
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC logo 481');
        $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
        return $usersId;
    }

    private function launchCampaign(int $entityId): Campaign
    {
        return Campaign::launch([
            'name'          => 'PHPUnit campagne logo 481',
            'entities_id'   => $entityId,
            'is_recursive'  => false,
            'groups_id'     => 0,
            'profiles_id'   => 0,
            'date_deadline' => '2099-12-31',
        ]);
    }

    public function testTheAttestationPdfContainsTheEntityLogo(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Logo attestation 481');
        $this->useInterlacedAlphaLogo($entityId);
        $usersId = $this->holder($entityId);
        $campaign = $this->launchCampaign($entityId);

        $attestation = new Attestation();
        $this->assertTrue($attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]));
        $attestation->confirm(self::fakeSignaturePng(), ['ip' => '192.0.2.1']);
        $attestation->getFromDB($attestation->getID());

        $this->assertTrue(self::containsLogoImage($this->storedPdf((int) $attestation->fields['documents_id'])));
        // Le rapport de campagne porte le même logo.
        $this->assertTrue(self::containsLogoImage($campaign->renderReportPdf()));
    }

    public function testWithoutLogoTheAttestationPdfHasNoLogoImage(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Sans logo attestation 481');
        global $DB;
        $DB->update(Config::getTable(), ['logo_force_children' => 0], ['logo_force_children' => 1]);
        Config::upsertForEntity($entityId, ['company_name' => 'PHPUnit Societe 481']);
        $DB->update(Config::getTable(), ['logo_documents_id' => 0], ['entities_id' => $entityId]);
        $usersId = $this->holder($entityId);
        $campaign = $this->launchCampaign($entityId);

        $attestation = new Attestation();
        $this->assertTrue($attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]));
        $attestation->confirm(self::fakeSignaturePng(), ['ip' => '192.0.2.1']);
        $attestation->getFromDB($attestation->getID());

        $this->assertFalse(self::containsLogoImage($this->storedPdf((int) $attestation->fields['documents_id'])));
    }

    public function testTheDepartureSummaryPdfContainsTheEntityLogo(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Logo depart 481');
        $this->useInterlacedAlphaLogo($entityId);
        $usersId = $this->holder($entityId);

        $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_MANUAL);
        $this->assertNotNull($departure);
        $departure->sign(self::fakeSignaturePng(), ['ip' => '192.0.2.1', 'user_agent' => 'PHPUnit']);
        $departure->getFromDB($departure->getID());

        $this->assertTrue(self::containsLogoImage($this->storedPdf((int) $departure->fields['document_id_summary'])));
    }
}
