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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ReportRouting;
use GlpiPlugin\Assetsign\Template;

/**
 * Issues #606, #607 et #609 : gabarits gérés dans les intitulés seulement (création dans une entité,
 * duplication, gabarit par défaut), dernier gabarit par défaut de la racine protégé, et page de
 * configuration allégée.
 */
class TemplateManagementTest extends AssetsignTestCase
{
    private array $savedSession = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['glpiactiveentities', 'glpiactiveentities_string', 'glpiparententities', 'MESSAGE_AFTER_REDIRECT'] as $key) {
            $this->savedSession[$key] = $_SESSION[$key] ?? null;
        }
        $this->savedSession['right'] = $_SESSION['glpiactiveprofile'][Template::$rightname] ?? 0;
        $_SESSION['glpiactiveprofile'][Template::$rightname] = ALLSTANDARDRIGHT;
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    protected function tearDown(): void
    {
        $_SESSION['glpiactiveprofile'][Template::$rightname] = $this->savedSession['right'];
        unset($this->savedSession['right'], $_GET['copy']);
        foreach ($this->savedSession as $key => $value) {
            if ($value === null) {
                unset($_SESSION[$key]);
            } else {
                $_SESSION[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function rootDefault(int $type = Assetsign::TYPE_HANDOVER): Template
    {
        $template = Template::getDefaultFor($type, 0);
        $this->assertNotNull($template);
        return $template;
    }

    /** @param array<string, mixed> $input */
    private function createTemplate(array $input): Template
    {
        $template = new Template();
        $id = $template->add($input + [
            'name' => 'PHPUnit gabarit 607', 'type' => Assetsign::TYPE_HANDOVER, 'entities_id' => 0, 'is_active' => 1,
        ]);
        $this->assertGreaterThan(0, (int) $id);
        $this->assertTrue($template->getFromDB($id));
        return $template;
    }

    private function openEntities(int ...$entities): void
    {
        $_SESSION['glpiactiveentities'] = $entities;
        $_SESSION['glpiactiveentities_string'] = implode(',', $entities);
    }

    private function errors(): array
    {
        return $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [];
    }

    private function form(int $id, array $options = []): string
    {
        ob_start();
        try {
            (new Template())->showForm($id, $options);
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testListHasTheEntityColumnsOfTheCoreDropdowns(): void
    {
        $options = array_column((new Template())->rawSearchOptions(), null, 'id');

        $this->assertSame(['glpi_entities', 'completename'], [$options[80]['table'], $options[80]['field']]);
        $this->assertSame([Template::getTable(), 'is_recursive'], [$options[86]['table'], $options[86]['field']]);
        $this->assertFalse($options[80]['massiveaction']);
        $this->assertFalse($options[86]['massiveaction']);
    }

    /** @return array<string, array{array<string, int>}> */
    public static function lostDefaultProvider(): array
    {
        return [
            'statut par défaut retiré' => [['is_default' => 0]],
            'désactivation'            => [['is_active' => 0]],
            'autre catégorie'          => [['type' => Assetsign::TYPE_RETURN]],
        ];
    }

    /** @param array<string, int> $change */
    #[\PHPUnit\Framework\Attributes\DataProvider('lostDefaultProvider')]
    public function testLastRootDefaultCannotLoseItsRole(array $change): void
    {
        $template = $this->rootDefault();
        $id = $template->getID();

        $this->assertTrue($template->isLastRootDefault());
        $this->assertFalse($template->update(['id' => $id] + $change));
        $this->assertCount(1, $this->errors());
        $this->assertStringContainsString(htmlescape($template->fields['name']), $this->errors()[0]);
        $this->assertSame($id, $this->rootDefault()->getID());
    }

    public function testLastRootDefaultCannotBeMovedNorDeleted(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Entité 607');
        foreach (array_keys(Assetsign::getTypes()) as $type) {
            $template = $this->rootDefault((int) $type);
            $id = $template->getID();
            $this->assertFalse($template->update(['id' => $id, 'entities_id' => $entityId]), "déplacement, type $type");
            $this->assertFalse($template->delete(['id' => $id], true), "suppression, type $type");
            $this->assertSame($id, $this->rootDefault((int) $type)->getID());
        }
        $this->assertNotSame([], $this->errors());
    }

    public function testLastRootDefaultStaysEditable(): void
    {
        $template = $this->rootDefault();

        $this->assertTrue($template->update([
            'id' => $template->getID(), 'name' => 'PHPUnit renommé', 'is_default' => 1, 'is_active' => 1, 'is_recursive' => 0,
        ]));
        $this->assertSame('PHPUnit renommé', $this->rootDefault()->fields['name']);
        $this->assertSame(1, (int) $this->rootDefault()->fields['is_recursive'], 'la racine sert toujours à toutes les entités');
        $this->assertSame([], $this->errors());
    }

    public function testNewDefaultReplacesThePreviousOneWhichCanThenBeDeleted(): void
    {
        $old = $this->rootDefault();
        $new = $this->createTemplate(['is_default' => 1]);

        $this->assertSame($new->getID(), $this->rootDefault()->getID());
        $old->getFromDB($old->getID());
        $this->assertSame(0, (int) $old->fields['is_default']);
        $this->assertTrue($old->delete(['id' => $old->getID()], true));
        $this->assertFalse($new->delete(['id' => $new->getID()], true), 'il devient à son tour le dernier');

        $third = $this->createTemplate(['name' => 'PHPUnit troisième']);
        $this->assertTrue($third->update(['id' => $third->getID(), 'is_default' => 1]));
        $this->assertSame($third->getID(), $this->rootDefault()->getID());
    }

    public function testAnInactiveDefaultReplacesNothing(): void
    {
        $old = $this->rootDefault();
        $inactive = $this->createTemplate(['is_default' => 1, 'is_active' => 0]);

        $this->assertSame($old->getID(), $this->rootDefault()->getID());
        $this->assertFalse($old->delete(['id' => $old->getID()], true));
        $this->assertTrue($inactive->delete(['id' => $inactive->getID()], true));
    }

    public function testWithoutUpdateRightThePreviousDefaultIsKept(): void
    {
        $old = $this->rootDefault();
        $_SESSION['glpiactiveprofile'][Template::$rightname] = READ | CREATE;

        $this->createTemplate(['is_default' => 1]);

        $this->assertSame($old->getID(), $this->rootDefault()->getID());
    }

    public function testDefaultOfASubEntityCanBeDeleted(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Entité 607');
        $this->openEntities(0, $entityId);
        $template = $this->createTemplate(['entities_id' => $entityId, 'is_default' => 1]);

        $this->assertSame($template->getID(), Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entityId)?->getID());
        $this->assertTrue($template->delete(['id' => $template->getID()], true));
        $this->assertSame(0, (int) Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entityId)?->fields['entities_id']);
    }

    public function testTheNearestParentSharingItsTemplateIsUsed(): void
    {
        $parent = $this->createTestEntity(0, 'PHPUnit Parent 607');
        $child = $this->createTestEntity($parent, 'PHPUnit Enfant 607');
        $this->openEntities(0, $parent, $child);
        $template = $this->createTemplate(['entities_id' => $parent, 'is_default' => 1, 'is_recursive' => 0]);

        $this->assertSame(0, (int) Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $child)?->fields['entities_id']);
        $this->assertTrue($template->update(['id' => $template->getID(), 'is_recursive' => 1]));
        $this->assertSame($template->getID(), Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $child)?->getID());
    }

    public function testEntityPurgeStaysPossible(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Entité à purger');
        $this->openEntities(0, $entityId);
        $this->createTemplate(['entities_id' => $entityId, 'is_default' => 1]);

        $this->assertTrue((new \Entity())->delete(['id' => $entityId], true));
        $this->assertSame([], $this->errors());
    }

    public function testFormOfTheLastDefaultExplainsAndHidesDeletion(): void
    {
        $this->openEntities(0);
        $html = $this->form($this->rootDefault()->getID());

        $this->assertStringContainsString('data-assetsign-last-default', $html);
        $this->assertStringNotContainsString('name="purge"', $html);
        $this->assertStringContainsString('name="update"', $html);
        $this->assertStringContainsString('?copy=' . $this->rootDefault()->getID(), $html);

        $other = $this->createTemplate(['name' => 'PHPUnit autre']);
        $this->assertStringContainsString('name="purge"', $this->form($other->getID()));
    }

    public function testDuplicatePrefillsANewTemplateWithoutWriting(): void
    {
        $this->openEntities(0);
        $source = $this->createTemplate(['type' => Assetsign::TYPE_DON, 'content' => '<p>Texte 606 à copier</p>', 'doc_code' => 'FOR-606']);
        $before = countElementsInTable(Template::getTable());

        $_GET['copy'] = (string) $source->getID();
        $html = $this->form(-1, ['entities_id' => 0]);

        $this->assertSame($before, countElementsInTable(Template::getTable()));
        $this->assertStringContainsString('name="add"', $html);
        $this->assertStringContainsString('Texte 606 à copier', $html);
        $this->assertStringContainsString('value="FOR-606"', $html);
        $this->assertMatchesRegularExpression('/name="name"[^>]*value="[^"]*PHPUnit gabarit 607[^"]+"/', $html, 'nom suffixé');
        $this->assertMatchesRegularExpression('/<option value="' . Assetsign::TYPE_DON . '"\s+selected/', $html);
    }

    public function testDuplicateIgnoresATemplateOfAnotherEntity(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Entité 606');
        $this->openEntities(0, $entityId);
        $source = $this->createTemplate(['entities_id' => $entityId, 'content' => '<p>Texte 606 réservé</p>']);
        $this->openEntities(0);

        $_GET['copy'] = (string) $source->getID();
        $this->assertStringNotContainsString('Texte 606 réservé', $this->form(-1, ['entities_id' => 0]));
    }

    public function testReadOnlyFormWithoutUpdateRight(): void
    {
        $this->openEntities(0);
        $_SESSION['glpiactiveprofile'][Template::$rightname] = READ;

        $html = $this->form($this->rootDefault()->getID());

        $this->assertStringContainsString('<fieldset disabled>', $html);
        $this->assertStringNotContainsString('name="update"', $html);
        $this->assertStringNotContainsString('?copy=', $html);
    }

    public function testConfigurationKeepsOnlyALinkToTheTemplates(): void
    {
        ob_start();
        Config::showConfigForm(0);
        $html = (string) ob_get_clean();

        $this->assertStringNotContainsString('front/template.form.php', $html);
        $this->assertStringNotContainsString('name="charter_content"', $html);
        $this->assertSame(5, substr_count($html, 'data-assetsign-template-link'));
        $this->assertStringContainsString(htmlescape(Template::listUrlForType(Assetsign::TYPE_HANDOVER)), $html);
        // Issue #609 : les listes restent dans la page, le script les masque selon le mode.
        $this->assertStringContainsString('id="assetsign-report-forms" data-assetsign-form-mode="' . ReportRouting::MODE_FORM . '"', $html);
        foreach (ReportRouting::FORM_FIELDS as $field) {
            $this->assertStringContainsString('name="' . $field . '"', str_replace("'", '"', $html));
        }
    }

    public function testTemplateLinkFollowsItsRight(): void
    {
        $_SESSION['glpiactiveprofile'][Template::$rightname] = 0;
        $links = Template::linksForConfig(0);

        $this->assertSame('', $links[Assetsign::TYPE_HANDOVER]['url']);
        $this->assertNotSame('', $links[Assetsign::TYPE_HANDOVER]['name']);
        $html = TemplateRenderer::getInstance()->render('@assetsign/_template_link.html.twig', ['link' => ['name' => '', 'url' => '']]);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('ti-alert-triangle', $html);
    }
}
