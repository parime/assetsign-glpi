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
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\DamageMarker;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;

/**
 * Contenu du PDF (et de son aperçu) qui vient d'ailleurs que de la fiche : état des lieux visuel
 * (vues de référence, repères déposés sur chacune) et logo de l'entité, intégrés en data URI.
 * Aucune assertion sur un libellé traduit : seulement les données fictives et la structure.
 */
final class PdfDamageViewsAndLogoTest extends AssetsignTestCase
{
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

    private function sheet(int $entityId): Assetsign
    {
        $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-ETAT');
        $sheet = new Assetsign();
        $sheet->getFromDB((int) $sheet->add([
            'entities_id' => $entityId,
            'itemtype'    => 'Computer',
            'items_id'    => $computer->getID(),
            'users_id'    => 2,
            'type'        => Assetsign::TYPE_HANDOVER,
            'status'      => Assetsign::STATUS_SENT,
        ]));
        return $sheet;
    }

    /** Document GLPI d'une image PNG de la taille donnée ($writeFile = false : fichier absent). */
    private function imageDocument(int $entityId, int $width, int $height, bool $writeFile = true): array
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 20, 90, 160));
        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();

        $relative = 'PNG/ph/phpunit-logo-' . bin2hex(random_bytes(6)) . '.png';
        if ($writeFile) {
            @mkdir(GLPI_DOC_DIR . '/PNG/ph', 0775, true);
            file_put_contents(GLPI_DOC_DIR . '/' . $relative, $binary);
            $this->files[] = GLPI_DOC_DIR . '/' . $relative;
        }

        global $DB;
        $DB->insert('glpi_documents', [
            'name'        => 'PHPUnit logo fictif',
            'filename'    => basename($relative),
            'filepath'    => $relative,
            'mime'        => 'image/png',
            'entities_id' => $entityId,
            'sha1sum'     => sha1($binary),
        ]);
        return [(int) $DB->insertId(), $binary];
    }

    private function useLogo(int $entityId, int $documentsId): void
    {
        global $DB;
        // Un logo imposé par une entité parente (réglage de l'instance) l'emporterait : levé le
        // temps du test (transaction annulée).
        $DB->update(Config::getTable(), ['logo_force_children' => 0], ['logo_force_children' => 1]);
        Config::upsertForEntity($entityId, ['company_name' => '']);
        $DB->update(Config::getTable(), ['logo_documents_id' => $documentsId, 'company_name' => ''], ['entities_id' => $entityId]);
    }

    private static function hasHeaderLogo(string $html): bool
    {
        return preg_match('/class="header-logo">\s*<img src="data:image\/png;base64,/', $html) === 1;
    }

    public function testRealMarkersAreDrawnOnTheirOwnViewWithTheirDescription(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit PDF etat des lieux');
        Config::upsertForEntity($entityId, ['enable_damage_annotation' => 1]);
        $sheet = $this->sheet($entityId);
        DamageMarker::addMarker($sheet->getID(), 0, 12.5, 80, 'Rayure fictive sur le capot', DamageMarker::SEVERITY_MINOR);
        DamageMarker::addMarker($sheet->getID(), 2, 40, 20, 'Pied fictif manquant', DamageMarker::SEVERITY_MAJOR);

        $html = (new HandoverPdfBuilder())->renderHtml($sheet);

        $this->assertSame(3, substr_count($html, 'class="damage-pdf-img"'), 'Les trois vues de référence, même sans repère sur l\'une d\'elles.');
        $this->assertStringContainsString('left: 12.50%; top: 80.00%;', $html);
        $this->assertSame(2, substr_count($html, 'class="damage-pdf-marker'));
        $this->assertSame(1, substr_count($html, 'class="damage-pdf-marker damage-pdf-marker-major"'), 'Seul le repère majeur est mis en évidence.');
        $minor = strpos($html, 'Rayure fictive sur le capot');
        $major = strpos($html, 'Pied fictif manquant');
        $this->assertNotFalse($minor);
        $this->assertNotFalse($major);
        $this->assertLessThan($major, $minor, 'Chaque description reste sous sa propre vue (avant, puis dessous).');
        $this->assertStringContainsString('data:image/jpeg;base64,' . substr(base64_encode((string) file_get_contents(dirname(__DIR__) . '/public/images/damage-views/avant.jpg')), 0, 40), $html);
    }

    public function testNoDamageSectionWhenTheAnnotationIsDisabled(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit PDF sans etat des lieux');
        Config::upsertForEntity($entityId, ['enable_damage_annotation' => 0]);
        $sheet = $this->sheet($entityId);
        DamageMarker::addMarker($sheet->getID(), 0, 50, 50, 'Repère fictif masqué', DamageMarker::SEVERITY_MINOR);

        $html = (new HandoverPdfBuilder())->renderHtml($sheet);

        $this->assertStringNotContainsString('class="damage-pdf-img"', $html);
        $this->assertStringNotContainsString('Repère fictif masqué', $html);
    }

    public function testThePreviewShowsOneSampleMarkerPerViewOnlyWhenAnnotationIsEnabled(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Apercu etat des lieux');
        $builder = new HandoverPdfBuilder();

        $enabled = $builder->renderPreview($entityId, Assetsign::TYPE_HANDOVER, ['enable_damage_annotation' => 1]);
        $this->assertSame(3, substr_count($enabled, 'class="damage-pdf-img"'));
        $this->assertSame(3, substr_count($enabled, 'class="damage-pdf-marker'));
        $this->assertSame(1, substr_count($enabled, 'class="damage-pdf-marker damage-pdf-marker-major"'), 'Un exemple de repère majeur.');

        $disabled = $builder->renderPreview($entityId, Assetsign::TYPE_HANDOVER, ['enable_damage_annotation' => 0]);
        $this->assertStringNotContainsString('class="damage-pdf-img"', $disabled);
    }

    public function testTheEntityLogoIsEmbeddedInTheDocument(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit PDF logo');
        [$documentsId, $binary] = $this->imageDocument($entityId, 120, 40);
        $this->useLogo($entityId, $documentsId);

        $preview = (new HandoverPdfBuilder())->renderPreview($entityId);
        $this->assertTrue(self::hasHeaderLogo($preview));
        $this->assertStringContainsString('data:image/png;base64,' . base64_encode($binary), $preview);

        $html = (new HandoverPdfBuilder())->renderHtml($this->sheet($entityId));
        $this->assertStringContainsString('data:image/png;base64,' . base64_encode($binary), $html, 'Même logo dans le vrai PDF que dans l\'aperçu.');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unusableLogos(): iterable
    {
        yield 'document inexistant' => ['missing-document'];
        yield 'fichier absent du disque' => ['missing-file'];
        yield 'image trop grande' => ['too-large'];
    }

    /** Un logo inutilisable est ignoré : le PDF est produit sans logo plutôt que d'échouer. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableLogos')]
    public function testAnUnusableLogoIsLeftOutInsteadOfBreakingThePdf(string $case): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit PDF logo inutilisable ' . $case);
        $documentsId = match ($case) {
            'missing-document' => 999999999,
            'missing-file'     => $this->imageDocument($entityId, 120, 40, false)[0],
            default            => $this->imageDocument($entityId, Config::LOGO_MAX_PIXELS + 1, 2)[0],
        };
        $this->useLogo($entityId, $documentsId);

        $html = (new HandoverPdfBuilder())->renderPreview($entityId);

        $this->assertFalse(self::hasHeaderLogo($html));
        $this->assertStringContainsString('PC-EXEMPLE-001', $html, 'Le reste du document est rendu.');
    }
}
