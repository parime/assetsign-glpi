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
use GlpiPlugin\Assetsign\Template;

/**
 * Issue #654 : les champs sans effet quand leur case est décochée sont rattachés à cette case
 * (public/js/shown-by.js). Ils restent dans le formulaire, avec leur valeur.
 */
class TemplateDependentFieldsTest extends AssetsignTestCase
{
    private mixed $savedRight = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedRight = $_SESSION['glpiactiveprofile'][Template::$rightname] ?? 0;
        $_SESSION['glpiactiveprofile'][Template::$rightname] = ALLSTANDARDRIGHT;
    }

    protected function tearDown(): void
    {
        $_SESSION['glpiactiveprofile'][Template::$rightname] = $this->savedRight;
        parent::tearDown();
    }

    /** @param array<string, mixed> $input */
    private function createTemplate(array $input = []): Template
    {
        $template = new Template();
        $id = $template->add($input + [
            'name' => 'PHPUnit gabarit 654', 'type' => Assetsign::TYPE_HANDOVER, 'entities_id' => 0, 'is_active' => 1,
            'content' => '<p>Conditions 654</p>', 'charter_content' => '<p>Charte 654</p>',
        ]);
        $this->assertGreaterThan(0, (int) $id);
        $this->assertTrue($template->getFromDB($id));
        return $template;
    }

    private function form(int $id): \DOMXPath
    {
        ob_start();
        try {
            (new Template())->showForm($id);
        } finally {
            $html = (string) ob_get_clean();
        }
        $this->assertStringContainsString('plugins/assetsign/js/shown-by.js', $html);
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        return new \DOMXPath($document);
    }

    /** @return list<string> noms des champs rattachés à la case */
    private function shownBy(\DOMXPath $form, string $box): array
    {
        $blocks = $form->query('//*[@data-assetsign-shown-by="' . $box . '"]');
        $this->assertSame(1, $blocks->length);
        $block = $blocks->item(0);
        $this->assertInstanceOf(\DOMElement::class, $block);
        // Sans JavaScript, rien n'est masqué.
        $this->assertStringNotContainsString('d-none', $block->getAttribute('class'));
        $names = [];
        foreach ($form->query('.//textarea/@name | .//select/@name', $block) as $name) {
            $names[] = (string) $name->nodeValue;
        }
        return $names;
    }

    public function testUncheckedBoxesKeepTheirFieldsInTheForm(): void
    {
        $template = $this->createTemplate(['include_content' => 0, 'include_charter' => 0]);
        $form = $this->form($template->getID());

        $this->assertSame(['content'], $this->shownBy($form, 'include_content'));
        $this->assertSame(['plugin_assetsign_charters_id', 'charter_content'], $this->shownBy($form, 'include_charter'));
        $this->assertStringContainsString('Conditions 654', (string) $form->evaluate('string(//textarea[@name="content"])'));
        $this->assertStringContainsString('Charte 654', (string) $form->evaluate('string(//textarea[@name="charter_content"])'));
        $this->assertSame(0, $form->query('//*[@data-assetsign-shown-by]//input[@id="include_charter"]')->length);
        $this->assertSame(0, $form->query('//*[@data-assetsign-shown-by]//input[@name="doc_code"]')->length);
    }

    public function testDefaultHandoverTemplateSaysWhereTheHistoricCharterTextIs(): void
    {
        $hint = '//*[@data-assetsign-historic-charter]';
        $other = $this->createTemplate();
        $this->assertSame(0, $this->form($other->getID())->query($hint)->length);

        $default = $this->createTemplate(['is_default' => 1]);
        $form = $this->form($default->getID());
        $this->assertSame(1, $form->query($hint)->length);
        $this->assertSame(0, $form->query('//*[@data-assetsign-shown-by]' . $hint)->length);
    }
}
