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

use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Form\Section;
use Glpi\Form\ServiceCatalog\ServiceCatalog;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\MyEquipment;
use GlpiPlugin\Assetsign\ReportRouting;

/**
 * Issue #479 : « Signaler un problème » réglé par entité (ticket direct, désactivé, accueil du
 * Catalogue de services, formulaire par problème avec le matériel prérempli). Aucun libellé
 * traduit comparé : adresses, paramètres et exceptions seulement.
 */
final class ReportRoutingTest extends AssetsignTestCase
{
   private int $entityId;

   private int $usersId;

   protected function setUp(): void {
       parent::setUp();
       global $DB;
       $this->entityId = $this->createTestEntity(0, 'PHPUnit Signalement ' . random_int(1, mt_getrandmax()));
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $this->entityId]);
       $this->usersId = $this->createTestUser('Noa', 'Declarante', ['entities_id' => $this->entityId]);
   }

   private function setMode(int $mode, array $forms = []): void {
       global $DB;
       $DB->update('glpi_plugin_assetsign_configs', ['report_mode' => $mode] + $forms, ['entities_id' => $this->entityId]);
   }

   private function myComputer(string $name): \Computer {
       global $DB;
       $computer = $this->createTestComputer($this->entityId, $name);
       $DB->update('glpi_computers', ['users_id' => $this->usersId], ['id' => $computer->getID()]);
       return $computer;
   }

   /**
    * Formulaire actif avec une question « Élément » par type donné et une question texte.
    *
    * @param list<string> $itemtypes
    * @return array{0: Form, 1: array<string, string>} formulaire, UUID des questions par type
    */
   private function form(array $itemtypes): array {
       $form = new Form();
       $formsId = (int) $form->add(['name' => 'PHPUnit formulaire ' . random_int(1, mt_getrandmax()), 'entities_id' => $this->entityId, 'is_active' => 1]);
       $this->assertGreaterThan(0, $formsId);
       $sections = (new Section())->find(['forms_forms_id' => $formsId]);
       $sectionsId = (int) array_key_first($sections);
       $uuids = [];
       foreach (array_merge($itemtypes, ['text']) as $rank => $itemtype) {
           $question = new Question();
           $id = (int) $question->add([
               'forms_sections_id' => $sectionsId,
               'name'              => 'Q' . $rank,
               'type'              => $itemtype === 'text' ? QuestionTypeShortText::class : QuestionTypeItem::class,
               'extra_data'        => $itemtype === 'text' ? null : json_encode(['itemtype' => $itemtype, 'root_items_id' => 0, 'subtree_depth' => 0, 'selectable_tree_root' => 0]),
               'vertical_rank'     => $rank,
           ]);
           $this->assertGreaterThan(0, $id);
           $uuids[$itemtype] = (string) $question->fields['uuid'];
       }
       $form = Form::getById($formsId);
       $this->assertInstanceOf(Form::class, $form);
       return [$form, $uuids];
   }

   public function testModesAreNormalizedAndDefaultToTheDirectTicket(): void {
       $this->assertSame(ReportRouting::MODES, array_keys(ReportRouting::getModes()));
       $this->assertSame(ReportRouting::MODE_TICKET, ReportRouting::normalizeMode(99));
       $this->assertSame(ReportRouting::MODE_FORM, ReportRouting::normalizeMode('3'));
       $this->assertSame(ReportRouting::MODE_TICKET, ReportRouting::modeForEntity($this->entityId));
       $this->assertSame(array_keys(MyEquipment::getProblemTypes()), array_keys(ReportRouting::FORM_FIELDS));
   }

   public function testTheModeIsInheritedBySubEntitiesWithoutTheirOwnSetting(): void {
       $this->setMode(ReportRouting::MODE_DISABLED);
       $child = $this->createTestEntity($this->entityId, 'PHPUnit Signalement enfant ' . random_int(1, mt_getrandmax()));

       $this->assertSame(ReportRouting::MODE_DISABLED, ReportRouting::modeForEntity($child));
   }

   public function testTheCatalogModeRedirectsToTheServiceCatalogHome(): void {
       $this->setMode(ReportRouting::MODE_CATALOG);
       $computer = $this->myComputer('PHPUNIT-CATALOGUE');

       $url = MyEquipment::reportRedirectUrl($this->usersId, 'Computer:' . $computer->getID(), '', $this->entityId);

       $this->assertSame(ServiceCatalog::getSearchURL(), $url);
       $this->assertSame(0, countElementsInTable('glpi_items_tickets', ['itemtype' => 'Computer', 'items_id' => $computer->getID()]), 'aucun ticket créé par le plugin');
   }

   public function testRedirectionIsRefusedForAnItemThatIsNotMine(): void {
       $this->setMode(ReportRouting::MODE_CATALOG);
       $other = $this->createTestComputer($this->entityId, 'PHPUNIT-AUTRUI');

       $this->expectException(\RuntimeException::class);
       MyEquipment::reportRedirectUrl($this->usersId, 'Computer:' . $other->getID(), '', $this->entityId);
   }

   public function testThereIsNoRedirectionInTheTicketOrDisabledModes(): void {
       $computer = $this->myComputer('PHPUNIT-SANS-RENVOI');
       foreach ([ReportRouting::MODE_TICKET, ReportRouting::MODE_DISABLED] as $mode) {
           $this->setMode($mode);
           try {
               MyEquipment::reportRedirectUrl($this->usersId, 'Computer:' . $computer->getID(), MyEquipment::PROBLEM_THEFT, $this->entityId);
               $this->fail('mode ' . $mode . ' : aucun renvoi attendu');
           } catch (\LogicException $e) {
               $this->assertNotInstanceOf(\RuntimeException::class, $e);
           }
       }
   }

   public function testTheFormModeOpensTheFormOfTheProblemWithTheItemPrefilled(): void {
       [$form, $uuids] = $this->form(['Computer', 'Monitor']);
       $this->setMode(ReportRouting::MODE_FORM, ['report_form_theft' => $form->getID()]);
       $computer = $this->myComputer('PHPUNIT-VOL');

       $url = MyEquipment::reportRedirectUrl($this->usersId, 'Computer:' . $computer->getID(), MyEquipment::PROBLEM_THEFT, $this->entityId);

       $this->assertStringStartsWith($form->getServiceCatalogLink() . '?', $url);
       parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
       $this->assertSame([str_replace('.', '_', $uuids['Computer']) => (string) $computer->getID()], $query);

       // Le cœur applique bien ce paramètre à la question « Ordinateur », pas aux autres.
       foreach ($form->getQuestions() as $question) {
           $before = $question->fields['default_value'];
           $question->setDefaultValueFromParameters($query);
           if ($question->fields['uuid'] === $uuids['Computer']) {
               $this->assertStringContainsString((string) $computer->getID(), (string) $question->fields['default_value']);
           } else {
               $this->assertSame($before, $question->fields['default_value']);
           }
       }
   }

   public function testTheFormModeNeedsAProblemType(): void {
       $this->setMode(ReportRouting::MODE_FORM);
       $computer = $this->myComputer('PHPUNIT-FORM-SANS-TYPE');

       $this->expectException(\RuntimeException::class);
       MyEquipment::reportRedirectUrl($this->usersId, 'Computer:' . $computer->getID(), 'autre', $this->entityId);
   }

   public function testAMissingOrInactiveFormFallsBackToTheCatalogHome(): void {
       [$form] = $this->form(['Computer']);
       $computer = $this->myComputer('PHPUNIT-FORM-INACTIF');
       $key = 'Computer:' . $computer->getID();

       $this->setMode(ReportRouting::MODE_FORM, ['report_form_loss' => 0]);
       $this->assertSame(ServiceCatalog::getSearchURL(), MyEquipment::reportRedirectUrl($this->usersId, $key, MyEquipment::PROBLEM_LOSS, $this->entityId));

       $form->update(['id' => $form->getID(), 'is_active' => 0]);
       $this->setMode(ReportRouting::MODE_FORM, ['report_form_loss' => $form->getID()]);
       $this->assertSame(ServiceCatalog::getSearchURL(), MyEquipment::reportRedirectUrl($this->usersId, $key, MyEquipment::PROBLEM_LOSS, $this->entityId));
   }

   public function testSavingTheSettingsKeepsOnlyKnownModesAndExistingForms(): void {
       [$form] = $this->form([]);

       Config::upsertForEntity($this->entityId, ['report_mode' => 3, 'report_form_breakdown' => $form->getID(), 'report_form_damage' => 999999999]);
       $fields = Config::getForEntity($this->entityId)->fields;
       $this->assertSame(ReportRouting::MODE_FORM, (int) $fields['report_mode']);
       $this->assertSame($form->getID(), (int) $fields['report_form_breakdown']);
       $this->assertSame(0, (int) $fields['report_form_damage']);

       Config::upsertForEntity($this->entityId, ['report_mode' => 42]);
       $fields = Config::getForEntity($this->entityId)->fields;
       $this->assertSame(ReportRouting::MODE_TICKET, (int) $fields['report_mode']);
       $this->assertSame($form->getID(), (int) $fields['report_form_breakdown'], 'absent du formulaire : inchangé');
   }
}
