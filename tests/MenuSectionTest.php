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

use Glpi\Plugin\Hooks;
use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\ChecklistItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\CsrDashboard;
use GlpiPlugin\Assetsign\CustodyCase;
use GlpiPlugin\Assetsign\Deadline;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DisposalRequest;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\IntegrityCheck;
use GlpiPlugin\Assetsign\ProofExport;
use GlpiPlugin\Assetsign\Kit;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\MaintenanceChecklistItem;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Movement;
use GlpiPlugin\Assetsign\PhysicalInventory;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Recovery;
use GlpiPlugin\Assetsign\Renewal;
use GlpiPlugin\Assetsign\ReturnShipment;
use GlpiPlugin\Assetsign\StockOverview;
use GlpiPlugin\Assetsign\Template;
use GlpiPlugin\Assetsign\UsageReport;
use GlpiPlugin\Assetsign\WipeAttestation;

/**
 * Issue #330 : une seule entrée Parc > AssetSign (#392) ; les écrans d'usage en sont les sous-pages
 * (options GLPI et barre d'onglets), chacun visible seulement avec son droit.
 */
final class MenuSectionTest extends AssetsignTestCase
{
    /** @var array<string, int> */
   private array $savedRights = [];

   protected function setUp(): void {
       global $DB;
       parent::setUp();
       // Issue #611 : la rubrique Dotations n'existe qu'avec un profil ; annulé avec la transaction du test.
       $DB->delete(EquipmentProfile::getTable(), ['id' => ['>', 0]]);
       // Rubriques et pages affichées seulement quand une option est active ou qu'il existe des dossiers :
       // fixées ici, quel que soit l'état de l'instance ; la transaction du test remet les valeurs.
       $DB->update(
           Config::getTable(),
           ['enable_offline_app' => 0, 'enable_return_tracking' => 0, 'disposal_approval_types' => '[]'],
           ['id' => ['>', 0]]
       );
       $DB->delete(DisposalRequest::getTable(), ['id' => ['>', 0]]);
       $DB->delete(ReturnShipment::getTable(), ['id' => ['>', 0]]);
      foreach ([Profile::RIGHT_ASSETSIGN, Profile::RIGHT_MAINTENANCE, Profile::RIGHT_CUSTODY, Profile::RIGHT_CHARTER, Profile::RIGHT_INVENTORY] as $right) {
          $this->savedRights[$right] = $_SESSION['glpiactiveprofile'][$right] ?? 0;
      }
   }

   protected function tearDown(): void {
      foreach ($this->savedRights as $right => $value) {
          $_SESSION['glpiactiveprofile'][$right] = $value;
      }
       parent::tearDown();
   }

   private function setRights(int $assetsign, int $maintenance, int $custody = 0, int $charter = 0, ?int $inventory = null): void {
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN]   = $assetsign;
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_MAINTENANCE] = $maintenance;
       // Issue #326 : chaîne de possession, droit dédié.
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CUSTODY]     = $custody;
       // Issue #590 : chartes, droit dédié.
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CHARTER]     = $charter;
       // Issue #709 : inventaires physiques, droit dédié.
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_INVENTORY]   = $inventory ?? $assetsign;
   }

   public function testTheAssetsMenuHasASingleEntry(): void {
       global $PLUGIN_HOOKS;

       $this->assertSame(['assets' => [Menu::class]], $PLUGIN_HOOKS[Hooks::MENU_TOADD]['assetsign']);
   }

    /**
     * Issue #392 : les écrans d'usage sont rangés dans Parc, comme l'entrée de menu (fil d'Ariane
     * « Parc > AssetSign > Page » et menu actif cohérents).
     */
   public function testUsageScreensAreSectorizedInAssets(): void {
       $this->assertSame(['assets', Menu::class], Menu::getSectorizedDetails());
      foreach ([Assetsign::class, Maintenance::class, Movement::class, WipeAttestation::class, CustodyCase::class] as $class) {
          $this->assertSame(['assets', Menu::class, $class], $class::getSectorizedDetails(), $class);
      }
   }

   public function testAllSubPagesAreOptionsOfTheEntry(): void {
       $this->setRights(ALLSTANDARDRIGHT, ALLSTANDARDRIGHT, ALLSTANDARDRIGHT, ALLSTANDARDRIGHT);

       $menu = Menu::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertSame('AssetSign', $menu['title']);
       $this->assertSame('/plugins/assetsign/front/assetsign.php', $menu['page']);
       $this->assertSame(
           [
               Assetsign::class, Movement::class, Departure::class, Recovery::class, Campaign::class, UsageReport::class, Charter::class,
               WipeAttestation::class, CustodyCase::class, Maintenance::class, CsrDashboard::class, StockOverview::class, Renewal::class, IntegrityCheck::class, ProofExport::class, PhysicalInventory::class,
               Deadline::class,
           ],
           array_keys($menu['options'])
       );
       // Les intitulés ne sont plus rangés sous ce menu : Configuration > Intitulés.
       $this->assertArrayNotHasKey(Template::class, $menu['options']);
   }

   public function testMaintenanceOnlyProfileSeesOnlyMaintenance(): void {
       $this->setRights(0, READ);

       $menu = Menu::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertSame([Maintenance::class], array_keys($menu['options']));
       // L'entrée mène à la seule page autorisée.
       $this->assertSame('/plugins/assetsign/front/maintenance.php', $menu['page']);
   }

   /** Issue #590 : un responsable de chartes n'a besoin d'aucun autre droit du plugin. */
   public function testCharterOnlyProfileSeesOnlyTheCharters(): void {
       $this->setRights(0, 0, 0, READ);

       $menu = Menu::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertSame([Charter::class], array_keys($menu['options']));
       $this->assertSame('/plugins/assetsign/front/charter.php', $menu['page']);
   }

   /** Issue #709 : les inventaires physiques suivent leur propre droit, pas celui des fiches. */
   public function testInventoryHasItsOwnRight(): void {
       $this->setRights(0, 0, 0, 0, READ);
       $menu = Menu::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertSame([PhysicalInventory::class], array_keys($menu['options']));

       $this->setRights(READ, 0, 0, 0, 0);
       $menu = Menu::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertArrayNotHasKey(PhysicalInventory::class, $menu['options']);
   }

   public function testNoEntryWithoutAnyRight(): void {
       $this->setRights(0, 0);

       $this->assertFalse(Menu::getMenuContent());
       ob_start();
       MenuSection::show(Maintenance::class);
       $this->assertSame('', trim((string) ob_get_clean()));
   }

   public function testNavShowsSectionsAndThePagesOfTheCurrentOne(): void {
       $this->setRights(ALLSTANDARDRIGHT, ALLSTANDARDRIGHT);

       ob_start();
       MenuSection::show(Campaign::class);
       $html = (string) ob_get_clean();

       // Quatre rubriques, puis les six pages de la rubrique Attributions que ces droits ouvrent (issue #514 : refacturation).
       $this->assertSame(4, substr_count($html, 'data-assetsign-section='));
       $this->assertSame(4, substr_count($html, 'class="nav-link'));
       $this->assertSame(1, preg_match('#assetsign-section-pages">(.*?)</div>#s', $html, $pages));
       $this->assertSame(6, substr_count($pages[1], 'class="btn btn-sm'));
       $this->assertSame(1, substr_count($html, 'aria-current="page"'));
       $this->assertMatchesRegularExpression('#btn-primary"[^>]*href="[^"]*front/campaign\.php"#', $html);
       $this->assertStringContainsString(Movement::getTypeName(2), $html);
   }

   /** Issue #606 : les chartes sont une rubrique, atteinte depuis toute page d'AssetSign. */
   public function testChartersAreOneClickAwayFromEveryPage(): void {
       $this->setRights(ALLSTANDARDRIGHT, ALLSTANDARDRIGHT, 0, READ);

      foreach ([Assetsign::class, Maintenance::class, Renewal::class] as $page) {
          $html = $this->nav($page);
          $this->assertStringContainsString('data-assetsign-section="charters"', $html, $page);
          $this->assertStringContainsString('/plugins/assetsign/front/charter.php"', $html, $page);
      }
       $this->setRights(ALLSTANDARDRIGHT, ALLSTANDARDRIGHT);
       $this->assertStringNotContainsString('front/charter.php', $this->nav(Maintenance::class));
   }

   /** Issue #606 : la configuration s'ouvre depuis les pages d'AssetSign, seulement avec le droit de la voir. */
   public function testConfigurationButtonFollowsItsRight(): void {
       $this->setRights(READ, READ);
       $saved = $_SESSION['glpiactiveprofile'][Config::$rightname] ?? 0;
      try {
          $_SESSION['glpiactiveprofile'][Config::$rightname] = READ;
          $html = $this->nav(Maintenance::class);
          $this->assertSame(1, substr_count($html, 'data-assetsign-config'));
          $this->assertStringContainsString('/plugins/assetsign/front/config.php"', $html);

          $_SESSION['glpiactiveprofile'][Config::$rightname] = 0;
          $this->assertStringNotContainsString('front/config.php', $this->nav(Maintenance::class));
      } finally {
          $_SESSION['glpiactiveprofile'][Config::$rightname] = $saved;
      }
   }

   private function nav(string $page): string {
       ob_start();
       MenuSection::show($page);
       return (string) ob_get_clean();
   }

   public function testSingleSectionPageHasNoSecondRow(): void {
       $this->setRights(ALLSTANDARDRIGHT, ALLSTANDARDRIGHT);

       ob_start();
       MenuSection::show(Maintenance::class);
       $html = (string) ob_get_clean();

       $this->assertSame(4, substr_count($html, 'class="nav-link'));
       $this->assertStringNotContainsString('assetsign-section-pages', $html);
   }

   public function testAssetsignOnlyProfileHasNoMaintenanceTab(): void {
       $this->setRights(READ, 0);

       ob_start();
       MenuSection::show(Renewal::class);
       $html = (string) ob_get_clean();

       $this->assertSame(3, substr_count($html, 'data-assetsign-section='));
       $this->assertStringNotContainsString('front/maintenance.php', $html);
       $this->assertStringContainsString('front/renewal.php', $html);
   }

    /**
     * Issue #336 : chaque sous-page a son encadré « À quoi sert cette page ? ».
     */
   public function testEverySubPageHasAHelpBox(): void {
       $pages = [];
      foreach (MenuSection::groups() as $group) {
          $pages = array_merge($pages, $group['pages']);
      }
       $help = MenuSection::helpTexts();
       $this->assertSame($pages, array_keys($help));
      foreach ($help as $class => $texts) {
          $this->assertMatchesRegularExpression('/^[a-z-]+$/', $texts['page'], $class);
          $this->assertNotSame('', $texts['purpose'], $class);
          $this->assertNotSame('', $texts['expected'], $class);
      }
       $this->assertSame(
           count($help),
           count(array_unique(array_column($help, 'page'))),
           'identifiants de page uniques (choix replié mémorisé par page)'
       );
   }

   public function testHelpBoxIsShownAboveTheTabs(): void {
       $this->setRights(ALLSTANDARDRIGHT, ALLSTANDARDRIGHT);

       ob_start();
       MenuSection::show(Campaign::class);
       $html = (string) ob_get_clean();

       $this->assertSame(1, substr_count($html, 'assetsign-page-help'));
       $this->assertStringContainsString('id="assetsign-help-campaigns"', $html);
       $this->assertStringContainsString("'assetsign.help.campaigns'", $html);
       $this->assertStringContainsString(
           htmlescape(MenuSection::helpTexts()[Campaign::class]['purpose']),
           $html
       );
       $this->assertLessThan(strpos($html, '<nav'), strpos($html, 'assetsign-page-help'));
   }

   public function testNoHelpBoxForAPageTheUserCannotOpen(): void {
       // Droit AssetSign sans droit Maintenance : les onglets AssetSign restent, pas l'aide de
       // la page Maintenance.
       $this->setRights(READ, 0);

       ob_start();
       MenuSection::show(Maintenance::class);
       $html = (string) ob_get_clean();

       $this->assertStringContainsString('data-assetsign-section=', $html);
       $this->assertStringNotContainsString('assetsign-page-help', $html);
   }

   public function testMyEquipmentPageHasAHelpBox(): void {
       $help = MenuSection::myEquipmentHelp();
       $html = \Glpi\Application\View\TemplateRenderer::getInstance()->render(
           '@assetsign/my_signatures.html.twig',
           [
               'title'         => 'x',
               'help'          => $help,
               'rows'          => [],
               'equipment'     => [],
               'problem_types' => [],
               'can_report'    => false,
               'action'        => '/front/mysignatures.php',
               'csrf_token'    => 'x',
           ]
       );

       $this->assertStringContainsString('id="assetsign-help-my-equipment"', $html);
       $this->assertStringContainsString(htmlescape($help['expected']), $html);
   }

   public function testDropdownsBelongToTheNativeDropdownsMenu(): void {
      foreach ([Template::class, Accessory::class, Kit::class, ChecklistItem::class, MaintenanceChecklistItem::class] as $class) {
          $this->assertSame(['config', \CommonDropdown::class, $class], $class::getSectorizedDetails(), $class);
      }
   }

   public function testEntityTabLeadsToThePluginSettingsPage(): void {
       $entity = new \Entity();
       $this->assertTrue($entity->getFromDB(0));

       ob_start();
       Config::displayTabContentForItem($entity);
       $html = (string) ob_get_clean();

       $this->assertStringContainsString('/plugins/assetsign/front/config.php?entities_id=0', $html);
       // Plus de formulaire de réglages dans l'onglet de l'entité.
       $this->assertStringNotContainsString('assetsign-config-form', $html);
   }
}
