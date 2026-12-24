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
use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\HelpdeskMenu;

/**
 * Issue #523 : entrée d'AssetSign au premier niveau du bandeau de l'interface simplifiée, avec un
 * intitulé personnalisable. Aucune assertion sur un texte traduit : la CI rend en anglais.
 */
final class HelpdeskMenuTest extends AssetsignTestCase
{
   private string $savedInterface = '';

   protected function setUp(): void {
       parent::setUp();
       $this->savedInterface = (string) ($_SESSION['glpiactiveprofile']['interface'] ?? '');
       \Config::deleteConfigurationValues(Http::CONFIG_CONTEXT, [HelpdeskMenu::CONFIG_KEY]);
   }

   protected function tearDown(): void {
       $_SESSION['glpiactiveprofile']['interface'] = $this->savedInterface;
       \Config::deleteConfigurationValues(Http::CONFIG_CONTEXT, [HelpdeskMenu::CONFIG_KEY]);
       parent::tearDown();
   }

    /** @return array<string, mixed> */
   private static function helpdeskMenu(bool $withPlugins): array {
       $menu = [
           'home'    => ['default' => '/Helpdesk', 'title' => 'Home', 'icon' => 'ti ti-home'],
           'tickets' => ['default' => '/front/ticket.php', 'title' => 'Tickets', 'icon' => 'ti ti-alert-circle'],
           'faq'     => ['default' => '/front/helpdesk.faq.php', 'title' => 'FAQ', 'icon' => 'ti ti-lifebuoy'],
       ];
       if ($withPlugins) {
          $menu['plugins'] = [
              'title'   => 'Plugins',
              'icon'    => 'ti ti-puzzle',
              'content' => ['other' => ['page' => '/plugins/other/front/page.php', 'title' => 'Other']],
          ];
       }
       return $menu;
   }

   public function testTheEntryUsesTheMenuHookInsteadOfThePluginsSubmenu(): void {
       global $PLUGIN_HOOKS;

       $this->assertSame('plugin_assetsign_redefine_menus', $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['assetsign'] ?? null);
       $this->assertArrayNotHasKey('assetsign', $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY] ?? []);
       \Plugin::includeHook('assetsign');
       $this->assertTrue(function_exists('plugin_assetsign_redefine_menus'));
   }

   public function testTheEntryIsAddedAtFirstLevelBeforePlugins(): void {
       $menu = HelpdeskMenu::redefine(self::helpdeskMenu(true), 'helpdesk', true, 'Mon libellé');

       $this->assertSame(['home', 'tickets', 'faq', 'assetsign', 'plugins'], array_keys($menu));
       $this->assertSame([
           'default' => '/plugins/assetsign/front/mysignatures.php',
           'title'   => 'Mon libellé',
           'icon'    => 'ti ti-devices',
       ], $menu['assetsign']);
       $this->assertSame(['other'], array_keys($menu['plugins']['content']), 'les autres plugins restent dans Plugins');
   }

   public function testTheEntryIsLastWithoutPluginsMenu(): void {
       $menu = HelpdeskMenu::redefine(self::helpdeskMenu(false), 'helpdesk', true, 'X');

       $this->assertSame(['home', 'tickets', 'faq', 'assetsign'], array_keys($menu));
   }

   public function testNoDuplicateInThePluginsSubmenu(): void {
       $menu = self::helpdeskMenu(false);
       $menu['plugins'] = ['title' => 'Plugins', 'content' => ['assetsign' => ['page' => '/plugins/assetsign/front/mysignatures.php']]];
       $menu['assetsign'] = ['default' => '/old', 'title' => 'old'];

       $menu = HelpdeskMenu::redefine($menu, 'helpdesk', true, 'X');

       $this->assertArrayNotHasKey('plugins', $menu, 'menu Plugins vide retiré');
       $this->assertSame('X', $menu['assetsign']['title']);
       $this->assertSame(['home', 'tickets', 'faq', 'assetsign'], array_keys($menu));
   }

   public function testStandardInterfaceAndAnonymousAreUntouched(): void {
       $central = ['assets' => ['title' => 'Assets'], 'helpdesk' => ['title' => 'Assistance']];
       $this->assertSame($central, HelpdeskMenu::redefine($central, 'central', true, 'X'));

       $helpdesk = self::helpdeskMenu(true);
       $this->assertSame($helpdesk, HelpdeskMenu::redefine($helpdesk, 'helpdesk', false, 'X'));
   }

   public function testSessionHookFollowsTheCurrentInterface(): void {
       $_SESSION['glpiactiveprofile']['interface'] = 'central';
       $central = ['assets' => ['title' => 'Assets']];
       // Même appel que Html::header() et Html::helpHeader() du cœur.
       $this->assertSame($central, \Plugin::doHookFunction(Hooks::REDEFINE_MENUS, $central));

       $_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
       $savedId = $_SESSION['glpiID'] ?? null;
       $_SESSION['glpiID'] = 0;
       $this->assertArrayNotHasKey('assetsign', \Plugin::doHookFunction(Hooks::REDEFINE_MENUS, self::helpdeskMenu(true)), 'non connecté');

       $_SESSION['glpiID'] = 2;
       $menu = \Plugin::doHookFunction(Hooks::REDEFINE_MENUS, self::helpdeskMenu(true));
      if ($savedId === null) {
          unset($_SESSION['glpiID']);
      } else {
          $_SESSION['glpiID'] = $savedId;
      }
       $this->assertSame(HelpdeskMenu::getDefaultLabel(), $menu['assetsign']['title'] ?? null);
   }

   public function testDefaultAndCustomLabel(): void {
       $this->assertSame('', HelpdeskMenu::getCustomLabel());
       $this->assertNotSame('', HelpdeskMenu::getDefaultLabel());
       $this->assertSame(HelpdeskMenu::getDefaultLabel(), HelpdeskMenu::getLabel());

       HelpdeskMenu::setCustomLabel('  Mon   parc  ');
       $this->assertSame('Mon parc', HelpdeskMenu::getLabel());

       HelpdeskMenu::setCustomLabel('   ');
       $this->assertSame(HelpdeskMenu::getDefaultLabel(), HelpdeskMenu::getLabel(), 'vide : intitulé par défaut');
   }

   public function testLabelIsBoundedAndSingleLine(): void {
       $long = str_repeat('é', HelpdeskMenu::MAX_LENGTH + 20);
       $this->assertSame(HelpdeskMenu::MAX_LENGTH, mb_strlen(HelpdeskMenu::normalizeLabel($long)));
       $this->assertSame('a b', HelpdeskMenu::normalizeLabel("a\r\n\tb"));
       $this->assertSame('a b c', HelpdeskMenu::normalizeLabel("a\u{200B}b\u{0007}c"));
       // Pas d'échappement à l'enregistrement : il est fait à l'affichage.
       $this->assertSame('<b>x</b>', HelpdeskMenu::normalizeLabel('<b>x</b>'));
   }

   public function testConfigFormShowsTheLabelField(): void {
       Config::setVersionCheckEnabled(false);
       HelpdeskMenu::setCustomLabel('<svg/onload=alert(1)>');
       $entityId = $this->createTestEntity(0, 'PHPUnit HelpdeskMenu Config');

       ob_start();
       Config::showConfigForm($entityId);
       $html = (string) ob_get_clean();

       $this->assertStringContainsString('name="helpdesk_menu_label"', $html);
       $this->assertStringContainsString('maxlength="' . HelpdeskMenu::MAX_LENGTH . '"', $html);
       $this->assertStringNotContainsString('<svg/onload=alert(1)>', $html);
       $this->assertStringContainsString('&lt;svg/onload=alert(1)&gt;', $html);
   }
}
