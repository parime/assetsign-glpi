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
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\GroupingReport;
use GlpiPlugin\Assetsign\HelpdeskMenu;
use GlpiPlugin\Assetsign\MenuSection;

/**
 * Parcours d'une personne non technique : réglages généraux rangés par page, message après une remise, page vide
 * qui dit quoi faire, tableaux lisibles sur un petit écran. Balisage seulement : indépendant de la langue.
 */
final class EaseOfUseTest extends AssetsignTestCase
{
   private const PANES = [
      'tab-general'   => ['managed_itemtypes[]', 'logo_file', 'company_name', 'version_check'],
      'tab-sending'   => ['sender_name', 'reminder_delays', 'link_validity_days', 'chat_webhook_url'],
      'tab-signature' => ['default_provider', 'signature_required', 'allow_typed_signature', 'protect_pdf', 'doc_header_enabled'],
      'tab-users'     => ['helpdesk_menu_label', 'enable_pending_signatures_banner', 'show_purchase_value', 'report_mode'],
      'tab-lifecycle' => ['loan_reminder_days', 'renewal_default_years', 'retired_states[]', 'currency_symbol'],
      'tab-options'   => ['enable_floor_plans', 'enable_offline_app', 'enable_badges', 'enable_groupings', 'enable_team_space', 'enable_newcomer_sheets'],
   ];

   /** @var array<string, mixed> */
   private array $savedSession = [];

   private int $entityId;

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $_SESSION['glpiID'] = 2;
       $this->entityId = $this->createTestEntity(0, 'PHPUnit Ergonomie');
       Config::setVersionCheckEnabled(false);
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

   private static function page(string $html): \DOMXPath {
       $document = new \DOMDocument();
       @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
       return new \DOMXPath($document);
   }

   private function configPage(): \DOMXPath {
       ob_start();
       Config::showConfigForm($this->entityId);
       return self::page((string) ob_get_clean());
   }

   public function testEachGeneralSettingIsOnItsPageOnlyOnce(): void {
       $page = $this->configPage();
      foreach (self::PANES as $pane => $fields) {
         foreach ($fields as $field) {
             $query = '//*[(self::input and not(@type="hidden")) or self::select][@name="' . $field . '"]';
             $this->assertSame(1, $page->query($query)->length, $field);
             $this->assertSame(1, $page->query('//*[@id="' . $pane . '"]' . $query)->length, "$field dans $pane");
         }
      }
   }

   public function testNoBarHasMoreThanSevenTabsAndEveryTabOpensAPage(): void {
       $page = $this->configPage();
       $bars = [$page->query('//*[@id="assetsign-config-groups"]/li'), $page->query('//*[@id="assetsign-config-pages"]/li')];
      foreach ($page->query('//template[@data-assetsign-config-pages]') as $template) {
          $bars[] = $page->query('./li', $template);
      }
      foreach ($bars as $bar) {
          $this->assertGreaterThan(0, $bar->length);
          $this->assertLessThanOrEqual(7, $bar->length);
      }
       $this->assertSame(1, $page->query('//*[@id="assetsign-config-pages"]//button[contains(@class, "active")]')->length);
      foreach ($page->query('//button[@data-bs-target]') as $button) {
          $target = substr($button->getAttribute('data-bs-target'), 1);
          $this->assertSame(1, $page->query('//*[@id="' . $target . '"]')->length, $target);
      }
   }

   public function testAnEnabledOptionLinksToTheNextStep(): void {
       $_SESSION['glpiactive_entity'] = $this->entityId;
       $config = Config::getForEntity($this->entityId);
       $config->fields['enable_floor_plans'] = 0;
       $config->fields['enable_offline_app'] = 0;
       $this->assertSame(['locations' => '', 'mobile' => ''], Config::optionLinks($config));

       Config::upsertForEntity($this->entityId, ['enable_floor_plans' => 1, 'enable_offline_app' => 1]);
       $links = Config::optionLinks(Config::getForEntity($this->entityId));
       $this->assertStringContainsString('location.php', $links['locations']);
       $this->assertStringContainsString('front/mobile.php', $links['mobile']);

       $_SESSION['glpiactiveprofile'][\Location::$rightname] = 0;
       $this->assertSame('', Config::optionLinks(Config::getForEntity($this->entityId))['locations']);
   }

   public function testTheMessageSaysWhetherTheSheetIsSent(): void {
       $computer = $this->createTestComputer($this->entityId, 'PHPUnit PC ergonomie');
       $without = Assetsign::assignmentMessage('Computer', $computer->getID(), 2, 0);
       $this->assertSame(__('Matériel assigné.', 'assetsign'), $without);
       $this->assertSame(__('Matériel repris à son utilisateur.', 'assetsign'), Assetsign::assignmentMessage('Computer', $computer->getID(), 0, 0));

       $messages = [];
      foreach ([Assetsign::STATUS_DRAFT, Assetsign::STATUS_SENT, Assetsign::STATUS_COMPLETED_NO_SIGNATURE] as $status) {
          $sheet = $this->createBareAssetsign($this->entityId, Assetsign::TYPE_HANDOVER, $status);
          $id = $sheet->getID();
          $itemtype = (string) $sheet->fields['itemtype'];
          $itemsId = (int) $sheet->fields['items_id'];
          $messages[] = Assetsign::assignmentMessage($itemtype, $itemsId, 2, $id - 1);
          $this->assertSame($without, Assetsign::assignmentMessage($itemtype, $itemsId, 2, $id), 'Fiche déjà là avant.');
      }
       $this->assertCount(3, array_unique($messages));
      foreach ($messages as $message) {
          $this->assertStringStartsWith($without . ' ', $message);
      }
   }

   public function testADisabledActionLeadsToItsSettings(): void {
       $computer = $this->createTestComputer($this->entityId, 'PHPUnit PC réglages');
       $settings = ['sign_on_assignment' => 1, 'sign_on_return' => 1, 'sign_on_reassignment' => 1, 'enable_don' => 1, 'enable_vente' => 0, 'enable_destruction' => 1];
       Config::upsertForEntity($this->entityId, $settings);
       $url = fn (): string => Assetsign::sheetSettingsUrl($computer, Assetsign::actionCards($computer)['cards']);
       $this->assertStringEndsWith('entities_id=' . $this->entityId . '#tab-don', $url());

       Config::upsertForEntity($this->entityId, ['sign_on_assignment' => 0] + $settings);
       $this->assertStringEndsWith('#tab-handover', $url());

       $_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
       $this->assertSame('', $url());
       $this->assertSame('', Assetsign::sheetSettingsUrl($computer, []));
   }

   public function testAnEmptySheetListOffersToCreateOne(): void {
       $computer = $this->createTestComputer($this->entityId, 'PHPUnit PC sans fiche');
       $show = static function () use ($computer): \DOMXPath {
          ob_start();
          Assetsign::showForItem($computer);
          return self::page((string) ob_get_clean());
       };
       Config::upsertForEntity($this->entityId, ['sign_on_assignment' => 1, 'sign_on_return' => 1]);
       $automatic = $show();
       $link = $automatic->query('//a[@data-assetsign-new]');
       $this->assertSame(1, $link->length);
       $this->assertStringContainsString('items_id=' . $computer->getID(), $link->item(0)->getAttribute('href'));

       Config::upsertForEntity($this->entityId, ['sign_on_assignment' => 0, 'sign_on_return' => 0]);
       $subtitle = '//p[contains(@class, "empty-subtitle")]';
       $this->assertNotSame($automatic->query($subtitle)->item(0)->textContent, $show()->query($subtitle)->item(0)->textContent);

       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
       $this->assertSame(0, $show()->query('//a[@data-assetsign-new]')->length);
   }

   public function testStackedTablesNameEachCell(): void {
       $html = TemplateRenderer::getInstance()->render('@assetsign/_signed_documents.html.twig', [
          'documents'       => [['date' => '2026-01-02', 'kind' => 'sheet', 'label' => 'Remise', 'on_paper' => false, 'detail' => 'PC-1', 'id' => 1]],
          'documents_title' => 'Titre', 'documents_empty' => '', 'download_url' => '/x',
       ]);
       $page = self::page($html);
       $this->assertSame(1, $page->query('//table[contains(@class, "assetsign-stack")]')->length);
       $headers = [];
      foreach ($page->query('//thead//th[not(span)]') as $header) {
          $headers[] = trim($header->textContent);
      }
       $labels = [];
      foreach ($page->query('//tbody//td/@data-label') as $label) {
          $labels[] = $label->nodeValue;
      }
       $this->assertSame($headers, $labels);
   }

   public function testNamesAndIconsMatchTheirPages(): void {
       $this->assertSame(__('Mon matériel et mes documents', 'assetsign'), HelpdeskMenu::getDefaultLabel());
       $icon = MenuSection::groups()['equipment']['icon'];
       $this->assertContains($icon, [EquipmentAllocation::getIcon(), GroupingReport::getIcon()]);
       $this->assertSame(EquipmentAllocation::getMenuContent() === false ? GroupingReport::getIcon() : EquipmentAllocation::getIcon(), $icon);
   }
}
