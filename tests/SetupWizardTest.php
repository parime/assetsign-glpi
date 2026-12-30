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

use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\SetupWizard;

/**
 * Issue #512 : assistant de première configuration (composant commun parime/glpi-plugin-template#37).
 * Aucune assertion sur un texte traduit : la CI rend en anglais, l'instance de test en français.
 */
final class SetupWizardTest extends AssetsignTestCase
{
    /** @var array<string, array<string, string>> configuration en mémoire, par contexte */
   private array $store = [];

   protected function setUp(): void {
       parent::setUp();
       SetupWizard::uninstall();
   }

   protected function tearDown(): void {
       SetupWizard::uninstall();
       parent::tearDown();
   }

   private function memoryWizard(): SetupWizard {
       $this->store = [];
       return new SetupWizard(
           'plugin:test',
           fn (string $context): array => $this->store[$context] ?? [],
            function (string $context, array $values): void {
               $this->store[$context] = array_merge($this->store[$context] ?? [], $values);
            },
       );
   }

   private function wizardWithStates(string ...$states): SetupWizard {
       $wizard = $this->memoryWizard();
      foreach ($states as $i => $state) {
          $wizard->addStep('step_' . $i, 'Titre', 'Explication', static fn (): string => $state, '/front/central.php', 'Chemin');
      }
       return $wizard;
   }

   public function testProgressCountsDoneAndRemainingSteps(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_DONE, SetupWizard::STATE_TODO, SetupWizard::STATE_OPTIONAL);
       $this->assertSame(['done' => 1, 'total' => 3, 'remaining' => 1], $wizard->progress());
   }

   public function testSkippedStepIsNoLongerRemainingAndCanBeRestored(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_TODO);
       $wizard->handle('skip', 'step_0');
       $this->assertTrue($wizard->steps()[0]['skipped']);
       $this->assertSame(0, $wizard->progress()['remaining']);

       $wizard->handle('unskip', 'step_0');
       $this->assertFalse($wizard->steps()[0]['skipped']);
       $this->assertSame(1, $wizard->progress()['remaining']);
   }

   public function testDoneStepIsNeverShownAsSkipped(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_DONE);
       $wizard->handle('skip', 'step_0');
       $this->assertFalse($wizard->steps()[0]['skipped']);
   }

   public function testFinishAndReopen(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_TODO);
       $this->assertFalse($wizard->isFinished());
       $wizard->handle('finish');
       $this->assertTrue($wizard->isFinished());
       $wizard->handle('reopen');
       $this->assertFalse($wizard->isFinished());
   }

   public function testHandleOnlyWritesItsOwnState(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_TODO);
       $wizard->handle('skip', 'step_0');
       $wizard->handle('finish');
       $this->assertSame([SetupWizard::KEY_SKIPPED, SetupWizard::KEY_FINISHED], array_keys($this->store['plugin:test']));
   }

   public function testUnknownActionOrStepIsRefused(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_TODO);
      try {
          $wizard->handle('skip', 'missing');
          $this->fail('Une étape inconnue doit être refusée.');
      } catch (\InvalidArgumentException) {
          $this->addToAssertionCount(1);
      }
       $this->expectException(\InvalidArgumentException::class);
       $wizard->handle('delete');
   }

   public function testStepMustLinkToAGlpiPage(): void {
       $wizard = $this->memoryWizard();
       $this->expectException(\InvalidArgumentException::class);
       $wizard->addStep('outside', 'Titre', 'Explication', static fn (): string => SetupWizard::STATE_DONE, '//exemple.invalid/page', 'Chemin');
   }

   public function testDuplicateOrInvalidKeyIsRefused(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_DONE);
       $this->expectException(\InvalidArgumentException::class);
       $wizard->addStep('step_0', 'Titre', 'Explication', static fn (): string => SetupWizard::STATE_DONE, '/front/central.php', 'Chemin');
   }

   public function testInvalidStateIsRefused(): void {
       $wizard = $this->wizardWithStates('maybe');
       $this->expectException(\InvalidArgumentException::class);
       $wizard->steps();
   }

   public function testStepNeedingAMissingRightIsHidden(): void {
       $wizard = $this->memoryWizard();
       $wizard->addStep('hidden', 'Titre', 'Explication', static fn (): string => SetupWizard::STATE_TODO, '/front/central.php', 'Chemin', ['plugin_assetsign_unknown_right', READ]);
       $this->assertSame([], $wizard->steps());
   }

   public function testOpensAutomaticallyOncePerSessionWhileAStepRemains(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_TODO);
       $session = [];
       $this->assertTrue($wizard->shouldOpenAutomatically($session));
       $this->assertFalse($wizard->shouldOpenAutomatically($session), 'Une seule ouverture automatique par session.');

       $session = [];
       $wizard->handle('finish');
       $this->assertFalse($wizard->shouldOpenAutomatically($session), 'Plus jamais seul après « Terminer » ou « Passer l\'assistant ».');
   }

   public function testNeverOpensAutomaticallyWhenNothingRemains(): void {
       $wizard = $this->wizardWithStates(SetupWizard::STATE_DONE, SetupWizard::STATE_OPTIONAL);
       $session = [];
       $this->assertFalse($wizard->shouldOpenAutomatically($session));
       $this->assertSame([], $session);
   }

   public function testPluginStepsLinkToTheirSettingsInTheEntity(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit assistant');
       $steps = SetupWizard::forPlugin($entityId)->steps();
       $keys = array_column($steps, 'key');
      foreach (['itemtypes', 'triggers', 'templates', 'identity', 'signature', 'charters', 'notifications', 'rights'] as $key) {
          $this->assertContains($key, $keys);
      }
      foreach ($steps as $step) {
          $this->assertContains($step['state'], [SetupWizard::STATE_DONE, SetupWizard::STATE_TODO, SetupWizard::STATE_OPTIONAL]);
          $this->assertStringStartsWith('/', $step['url']);
         if (str_contains($step['url'], SetupWizard::CONFIG_PAGE)) {
             $this->assertStringContainsString('entities_id=' . $entityId . '&wizard=1#tab-', $step['url']);
         }
      }
   }

   /** Issue #606 : les gabarits se relisent dans les intitulés, pas dans la configuration. */
   public function testTemplatesStepLeadsToTheDropdownList(): void {
       $urls = array_column(SetupWizard::forPlugin(0)->steps(), 'url', 'key');
       $this->assertSame(\GlpiPlugin\Assetsign\Template::getSearchURL(), $urls['templates']);
   }

   public function testPluginStepStatesFollowTheEntitySettings(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit assistant états');
       Config::upsertForEntity($entityId, [
           'sign_on_assignment'       => 0,
           'sign_on_reassignment'     => 0,
           'sign_on_return'           => 0,
           'charter_campaign_enabled' => 1,
           'company_name'             => '',
       ]);
       $states = array_column(SetupWizard::forPlugin($entityId)->steps(), 'state', 'key');
       $this->assertSame(SetupWizard::STATE_TODO, $states['triggers'], 'Aucun déclencheur : à faire.');

       Config::upsertForEntity($entityId, [
           'sign_on_assignment'          => 1,
           'company_name'                => 'Société fictive',
           'enable_signature_delegation' => 1,
           'charter_campaign_enabled'    => 0,
       ]);
       $states = array_column(SetupWizard::forPlugin($entityId)->steps(), 'state', 'key');
       $this->assertSame(SetupWizard::STATE_DONE, $states['triggers']);
       $this->assertSame(SetupWizard::STATE_DONE, $states['identity']);
       $this->assertSame(SetupWizard::STATE_DONE, $states['signature']);
   }

   public function testCharterStateFollowsTheCampaignSetting(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit assistant chartes');
       $this->assertSame(SetupWizard::STATE_OPTIONAL, SetupWizard::charterState($entityId, ['charter_campaign_enabled' => 0]));
       $this->assertSame(SetupWizard::STATE_TODO, SetupWizard::charterState($entityId, ['charter_campaign_enabled' => 1]));
       $this->assertSame(SetupWizard::STATE_DONE, SetupWizard::charterState($entityId, [
           'charter_campaign_enabled' => 1,
           'charter_url'              => 'https://intranet.exemple.invalid/charte.pdf',
       ]));
   }

   public function testNotificationsStepFollowsGlpiSettings(): void {
       global $CFG_GLPI;
       $saved = [$CFG_GLPI['use_notifications'] ?? null, $CFG_GLPI['notifications_mailing'] ?? null];
      try {
          $CFG_GLPI['use_notifications'] = 1;
          $CFG_GLPI['notifications_mailing'] = 0;
          $this->assertFalse(SetupWizard::notificationsEnabled());
          $CFG_GLPI['notifications_mailing'] = 1;
          $this->assertTrue(SetupWizard::notificationsEnabled());
      } finally {
          [$CFG_GLPI['use_notifications'], $CFG_GLPI['notifications_mailing']] = $saved;
      }
   }

   public function testStateIsStoredInTheCoreConfigurationAndRemovedOnUninstall(): void {
       $wizard = SetupWizard::forPlugin(0);
       $wizard->handle('finish');
       $this->assertSame('1', \Config::getConfigurationValues(Http::CONFIG_CONTEXT, [SetupWizard::KEY_FINISHED])[SetupWizard::KEY_FINISHED] ?? null);

       SetupWizard::uninstall();
       $this->assertSame([], \Config::getConfigurationValues(Http::CONFIG_CONTEXT, [SetupWizard::KEY_FINISHED, SetupWizard::KEY_SKIPPED]));
       $this->assertFalse(SetupWizard::forPlugin(0)->isFinished());
   }
}
