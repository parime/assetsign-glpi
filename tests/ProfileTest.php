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

use GlpiPlugin\Assetsign\Profile;
use Migration;
use ProfileRight;

/**
 * `Profile::install()`/`uninstall()` had no dedicated test. Safe to exercise the real thing here
 * (unlike a plain `DELETE`, a `DROP TABLE` would still need care) - `AssetsignTestCase` wraps every
 * test in a transaction rolled back in `tearDown()`, and both methods only ever run plain
 * `INSERT`/`UPDATE`/`DELETE` statements against `glpi_profilerights`, never DDL.
 */
final class ProfileTest extends AssetsignTestCase
{
   private const MIGRATION_VERSION = '1.0.0';

   private function allRights(): array {
       return [Profile::RIGHT_ASSETSIGN, Profile::RIGHT_CONFIG, Profile::RIGHT_TEMPLATE, Profile::RIGHT_MAINTENANCE, Profile::RIGHT_CUSTODY, Profile::RIGHT_INTERVENTION, Profile::RIGHT_CAMPAIGN, Profile::RIGHT_CHARTER, Profile::RIGHT_EXEMPTION, Profile::RIGHT_INVENTORY];
   }

   private function rightsRow(int $profilesId, string $right): ?array {
       global $DB;

       $row = $DB->request(['FROM' => ProfileRight::getTable(), 'WHERE' => ['profiles_id' => $profilesId, 'name' => $right]])->current();

       return $row === null ? null : $row;
   }

   private function profileId(string $name): int {
       global $DB;

       $row = $DB->request(['FROM' => \Profile::getTable(), 'WHERE' => ['name' => $name]])->current();

       return (int) $row['id'];
   }

   public function testInstallGrantsReadCreateUpdateToAdminAndTechnicianOnTheOperationalRights(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));

       $adminId = $this->profileId('Admin');
      foreach ([Profile::RIGHT_ASSETSIGN, Profile::RIGHT_MAINTENANCE, Profile::RIGHT_INTERVENTION] as $right) {
          $row = $this->rightsRow($adminId, $right);
          $this->assertNotNull($row);
          $this->assertSame(READ | CREATE | UPDATE, (int) $row['rights']);
      }

       $technicianId = $this->profileId('Technician');
      foreach ([Profile::RIGHT_ASSETSIGN, Profile::RIGHT_MAINTENANCE, Profile::RIGHT_INTERVENTION] as $right) {
          $row = $this->rightsRow($technicianId, $right);
          $this->assertNotNull($row);
          $this->assertSame(READ | CREATE | UPDATE, (int) $row['rights']);
      }
   }

   public function testInstallLeavesConfigAndTemplateRightsAtZeroForOperationalProfiles(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));

       $adminId = $this->profileId('Admin');
      // Issue #573 : la suppression d'une campagne est refusée par défaut hors administrateurs.
      foreach ([Profile::RIGHT_CONFIG, Profile::RIGHT_TEMPLATE, Profile::RIGHT_CAMPAIGN] as $right) {
          $row = $this->rightsRow($adminId, $right);
          $this->assertNotNull($row);
          $this->assertSame(0, (int) $row['rights'], "'$right' is plugin configuration, not day-to-day operation: Admin gets it at 0 by default.");
      }
   }

    /**
     * Regression guard for the exact behaviour documented in `install()`: an operational right is
     * only ever set at row *creation* - an admin who revokes it afterward must see that choice
     * survive a plugin upgrade (which replays `install()`), not get silently re-granted.
     */
   public function testInstallDoesNotReGrantAnOperationalRightThatWasManuallyRevoked(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));

       global $DB;
       $adminId = $this->profileId('Admin');
       $DB->update(ProfileRight::getTable(), ['rights' => 0], ['profiles_id' => $adminId, 'name' => Profile::RIGHT_ASSETSIGN]);

       Profile::install(new Migration(self::MIGRATION_VERSION));

       $row = $this->rightsRow($adminId, Profile::RIGHT_ASSETSIGN);
       $this->assertSame(0, (int) $row['rights'], 'A manually revoked operational right must not be re-granted by a replayed install().');
   }

    /**
     * Opposite behaviour, also documented directly in `install()`: Super-Admin's rights are
     * unconditionally reset on every run: the plugin's own safety net must always stay fully
     * usable by at least one profile, even if someone fat-fingered it away.
     */
   public function testInstallAlwaysResetsSuperAdminToFullRightsEvenIfPreviouslyRevoked(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));

       global $DB;
       $superAdminId = $this->profileId('Super-Admin');
       $DB->update(ProfileRight::getTable(), ['rights' => 0], ['profiles_id' => $superAdminId, 'name' => Profile::RIGHT_ASSETSIGN]);

       Profile::install(new Migration(self::MIGRATION_VERSION));

       $row = $this->rightsRow($superAdminId, Profile::RIGHT_ASSETSIGN);
       $this->assertSame(ALLSTANDARDRIGHT, (int) $row['rights'], "Super-Admin's rights must always be reset to full on every install() run.");
   }

   public function testInstallIsIdempotentAndDoesNotDuplicateRightsRows(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));
       Profile::install(new Migration(self::MIGRATION_VERSION));

       global $DB;
      foreach ($this->allRights() as $right) {
          $count = $DB->request(['FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => $right]])->count();
          $profileCount = $DB->request(['FROM' => \Profile::getTable()])->count();
          $this->assertSame($profileCount, $count, "Exactly one '$right' row per real profile: no duplicate from running install() twice.");
      }
   }

    /**
     * Issue #709, mise à niveau : lecture et modification des inventaires reprennent celles des fiches ; la
     * suppression ne va qu'aux profils qui règlent déjà le plugin. Un choix fait ensuite est gardé.
     */
   public function testUpgradeKeepsInventoryAccessAndGivesDeletionToPluginManagersOnly(): void {
       global $DB;

       $profiles = [];
      foreach ([
         'Lecture fiches'    => [READ, 0, READ],
         'Fiches completes'  => [ALLSTANDARDRIGHT, READ, READ | UPDATE],
         'Reglages seuls'    => [0, READ | UPDATE, PURGE],
         'Fiches et reglages' => [READ | UPDATE, ALLSTANDARDRIGHT, READ | UPDATE | PURGE],
         'Aucun droit'       => [0, 0, 0],
      ] as $name => [$sheets, $config, $expected]) {
          $id = $this->createProfile($name, 0);
          $DB->insert(ProfileRight::getTable(), ['profiles_id' => $id, 'name' => Profile::RIGHT_ASSETSIGN, 'rights' => $sheets]);
          $DB->insert(ProfileRight::getTable(), ['profiles_id' => $id, 'name' => Profile::RIGHT_CONFIG, 'rights' => $config]);
          $profiles[$id] = [$name, $expected];
      }
       $DB->delete(ProfileRight::getTable(), ['name' => Profile::RIGHT_INVENTORY]);

       Profile::install(new Migration(self::MIGRATION_VERSION));
      foreach ($profiles as $id => [$name, $expected]) {
          $this->assertSame($expected, (int) ($this->rightsRow($id, Profile::RIGHT_INVENTORY)['rights'] ?? -1), $name);
      }

       $manager = (int) array_key_last(array_filter($profiles, static fn (array $profile): bool => ($profile[1] & PURGE) !== 0));
       $DB->update(ProfileRight::getTable(), ['rights' => READ], ['profiles_id' => $manager, 'name' => Profile::RIGHT_INVENTORY]);
       Profile::install(new Migration(self::MIGRATION_VERSION));
       $this->assertSame(READ, (int) ($this->rightsRow($manager, Profile::RIGHT_INVENTORY)['rights'] ?? -1));
   }

    /** Issue #709, première installation : Admin et Technician font les inventaires sans pouvoir les supprimer. */
   public function testFirstInstallGivesInventoriesWithoutDeletionToOperationalProfiles(): void {
       Profile::uninstall();
       Profile::install(new Migration(self::MIGRATION_VERSION));

       $this->assertSame(READ | UPDATE, (int) ($this->rightsRow($this->profileId('Technician'), Profile::RIGHT_INVENTORY)['rights'] ?? -1));
       $this->assertSame(READ | UPDATE, (int) ($this->rightsRow($this->profileId('Admin'), Profile::RIGHT_INVENTORY)['rights'] ?? -1));
       $this->assertSame(0, (int) ($this->rightsRow($this->profileId('Observer'), Profile::RIGHT_INVENTORY)['rights'] ?? -1));
   }

    /**
     * Cree un profil (dans la transaction du test) avec le droit `config` du coeur donne.
     */
   private function createProfile(string $name, int $configRights): int {
       global $DB;

       $DB->insert(\Profile::getTable(), ['name' => $name, 'interface' => 'central']);
       $id = (int) $DB->insertId();
       $DB->insert(ProfileRight::getTable(), ['profiles_id' => $id, 'name' => 'config', 'rights' => $configRights]);

       return $id;
   }

    /**
     * @return array<string, int|null> droit du plugin => valeur (null si la ligne manque)
     */
   private function pluginRights(int $profilesId): array {
       $rights = [];
      foreach ($this->allRights() as $right) {
          $row = $this->rightsRow($profilesId, $right);
          $rights[$right] = $row === null ? null : (int) $row['rights'];
      }

       return $rights;
   }

    /**
     * Issue #457 : profils renommes (aucun ne s'appelle plus « Super-Admin »). Le profil
     * administrateur est reconnu a son droit `config` UPDATE et recoit tous les droits du plugin.
     */
   public function testInstallGrantsAllRightsToARenamedProfileHoldingConfigUpdate(): void {
       global $DB;
       $superAdminId = $this->profileId('Super-Admin');
       $DB->update(\Profile::getTable(), ['name' => 'Direction informatique'], ['id' => $superAdminId]);
       $renamedAdminId = $this->createProfile('Administrateurs GLPI', READ | UPDATE);

       Profile::install(new Migration(self::MIGRATION_VERSION));

      foreach ([$superAdminId, $renamedAdminId] as $profileId) {
          $this->assertSame(
              array_fill_keys($this->allRights(), ALLSTANDARDRIGHT),
              $this->pluginRights($profileId),
              "Un profil qui detient `config` UPDATE recoit tous les droits du plugin, quel que soit son nom (profil $profileId)."
          );
      }
   }

    /**
     * Aucun droit accorde sur une supposition : sans `config` UPDATE (lecture seule, ou rien),
     * un profil qui n'est pas un preregle nomme recoit ses lignes a 0, rien d'autre.
     */
   public function testInstallGrantsNothingToAProfileWithoutConfigUpdate(): void {
      foreach (['Lecture configuration' => READ, 'Sans configuration' => 0] as $name => $configRights) {
          $profileId = $this->createProfile($name, $configRights);

          Profile::install(new Migration(self::MIGRATION_VERSION));

          $this->assertSame(
              array_fill_keys($this->allRights(), 0),
              $this->pluginRights($profileId),
              "Profil '$name' (config = $configRights) : une ligne par droit du plugin, toutes a 0."
          );
      }
   }

    /**
     * Deux installations de suite (montee de version) : une seule ligne par profil et par droit,
     * le profil administrateur renomme garde tous les droits, et la revocation d'un droit d'usage
     * par un administrateur sur Admin/Technician reste respectee.
     */
   public function testInstallTwiceWithARenamedAdministratorKeepsOneRowPerProfileAndRespectsRevocations(): void {
       global $DB;
       $renamedAdminId = $this->createProfile('Administrateurs GLPI', ALLSTANDARDRIGHT);
       Profile::install(new Migration(self::MIGRATION_VERSION));
       $technicianId = $this->profileId('Technician');
       $DB->update(ProfileRight::getTable(), ['rights' => 0], ['profiles_id' => $technicianId, 'name' => Profile::RIGHT_ASSETSIGN]);

       Profile::install(new Migration(self::MIGRATION_VERSION));

       $profileCount = $DB->request(['FROM' => \Profile::getTable()])->count();
      foreach ($this->allRights() as $right) {
          $this->assertSame($profileCount, $DB->request(['FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => $right]])->count());
      }
       $this->assertSame(array_fill_keys($this->allRights(), ALLSTANDARDRIGHT), $this->pluginRights($renamedAdminId));
       $this->assertSame(0, $this->pluginRights($technicianId)[Profile::RIGHT_ASSETSIGN]);
   }

   public function testUninstallRemovesEveryPluginRight(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));

       Profile::uninstall();

       global $DB;
      foreach ($this->allRights() as $right) {
          $count = $DB->request(['FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => $right]])->count();
          $this->assertSame(0, $count, "uninstall() must remove every '$right' row.");
      }
   }

   public function testUninstallThenReinstallRestoresSuperAdminAccess(): void {
       Profile::install(new Migration(self::MIGRATION_VERSION));
       Profile::uninstall();
       Profile::install(new Migration(self::MIGRATION_VERSION));

       $superAdminId = $this->profileId('Super-Admin');
      foreach ($this->allRights() as $right) {
          $row = $this->rightsRow($superAdminId, $right);
          $this->assertNotNull($row);
          $this->assertSame(ALLSTANDARDRIGHT, (int) $row['rights']);
      }
   }

   private function tabContent(\Profile $profile): array {
       ob_start();
       $shown = Profile::displayTabContentForItem($profile);

       return [$shown, (string) ob_get_clean()];
   }

   public function testProfileTabShowsEveryPluginRight(): void {
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDB($this->profileId('Technician')));

       $this->assertNotSame('', (new Profile())->getTabNameForItem($profile));
       [$shown, $html] = $this->tabContent($profile);
       $this->assertTrue($shown);
      foreach (\GlpiPlugin\Assetsign\Install\Backup::RIGHTS as $right) {
          $this->assertStringContainsString('name="_' . $right . '[', $html);
      }
   }

    /**
     * Fixe des droits de la session le temps d'un appel, puis les restaure.
     *
     * @param array<string, int> $rights
     */
   private function withSessionRights(array $rights, callable $callback): void {
       $saved = [];
      foreach ($rights as $name => $value) {
          $saved[$name] = $_SESSION['glpiactiveprofile'][$name] ?? null;
          $_SESSION['glpiactiveprofile'][$name] = $value;
      }
      try {
          $callback();
      } finally {
         foreach ($saved as $name => $value) {
            if ($value === null) {
                unset($_SESSION['glpiactiveprofile'][$name]);
            } else {
                $_SESSION['glpiactiveprofile'][$name] = $value;
            }
         }
      }
   }

   private function assertTabRefused(\Profile $profile): void {
       $this->assertSame('', (new Profile())->getTabNameForItem($profile));
       // ajax/common.tabs.php appelle directement le contenu : il doit refuser lui aussi.
       $this->assertSame([false, ''], $this->tabContent($profile));
   }

   public function testProfileTabIsRefusedWithoutTheCoreProfileRight(): void {
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDB($this->profileId('Technician')));

       $this->withSessionRights(['profile' => 0], fn () => $this->assertTabRefused($profile));
   }

    /**
     * Droit `profile` du coeur, mais ni droit du plugin ni droit `config` UPDATE : on ne delegue
     * pas des droits sur un module qu'on ne voit pas.
     */
   public function testProfileTabIsRefusedWithoutThePluginRightToANonAdministrator(): void {
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDB($this->profileId('Technician')));

       $this->withSessionRights(
           ['profile' => ALLSTANDARDRIGHT, Profile::RIGHT_ASSETSIGN => 0, 'config' => READ],
           fn () => $this->assertTabRefused($profile)
       );
   }

    /**
     * Issue #457 : un administrateur GLPI (`config` UPDATE) sans aucun droit du plugin (profil
     * renomme a l'installation) voit l'onglet, sinon personne ne peut plus accorder ces droits.
     */
   public function testProfileTabIsShownToAGlpiAdministratorWithoutThePluginRight(): void {
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDB($this->profileId('Technician')));

       $this->withSessionRights(
           ['profile' => ALLSTANDARDRIGHT, Profile::RIGHT_ASSETSIGN => 0, 'config' => READ | UPDATE],
           function () use ($profile): void {
               $this->assertNotSame('', (new Profile())->getTabNameForItem($profile));
               [$shown, $html] = $this->tabContent($profile);
               $this->assertTrue($shown);
               $this->assertStringContainsString('name="_' . Profile::RIGHT_CONFIG . '[', $html);
           }
       );
   }

    /**
     * Le droit `config` UPDATE n'ouvre l'onglet qu'avec le droit `profile` du coeur.
     */
   public function testProfileTabIsRefusedToAGlpiAdministratorWithoutTheCoreProfileRight(): void {
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDB($this->profileId('Technician')));

       $this->withSessionRights(
           ['profile' => 0, Profile::RIGHT_ASSETSIGN => 0, 'config' => ALLSTANDARDRIGHT],
           fn () => $this->assertTabRefused($profile)
       );
   }

   public function testProfileTabIsHiddenOnSimplifiedInterfaceProfiles(): void {
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDB($this->profileId('Self-Service')));

       $this->assertSame('', (new Profile())->getTabNameForItem($profile));
   }
}
