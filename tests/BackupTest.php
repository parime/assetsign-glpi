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

declare(strict_types=1);

namespace GlpiPlugin\Assetsign\Tests;

use Config;
use CronTask;
use Document;
use Document_Item;
use Glpi\Plugin\Hooks;
use GLPIKey;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Console\BackupCreateCommand;
use GlpiPlugin\Assetsign\Console\BackupListCommand;
use GlpiPlugin\Assetsign\Console\BackupRestoreCommand;
use GlpiPlugin\Assetsign\Console\BackupRollbackCommand;
use GlpiPlugin\Assetsign\Install\Backup;
use GlpiPlugin\Assetsign\Install\BackupException;
use GlpiPlugin\Assetsign\Install\BackupFile;
use GlpiPlugin\Assetsign\Install\BackupRestore;
use GlpiPlugin\Assetsign\Notification\ChatWebhook;
use GlpiPlugin\Assetsign\Profile;
use PHPUnit\Framework\TestCase;
use Plugin;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Composant commun « Sauvegarde » (modèle de plugin #37, ici #511) dans un vrai GLPI : export d'une
 * table du plugin, des réglages et des droits, secrets jamais en clair, copie avant migration
 * jamais écrasée, restauration et sa simulation, refus, commandes console, tables liées par clé
 * étrangère, liens de documents (jamais les documents eux-mêmes), puis aller-retour sur une vraie
 * table du plugin (adresse de webhook chiffrée).
 *
 * Sans transaction (CREATE et DROP TABLE la valident) : la table de test, les réglages et les
 * fichiers écrits sont retirés après chaque test. Vérifications sur les données et les codes de
 * sortie, jamais sur les libellés.
 */
final class BackupTest extends TestCase
{
    private const TABLE   = 'glpi_plugin_assetsign_backuptests';
    private const CHILD   = 'glpi_plugin_assetsign_backuptestchildren';
    private const CONTEXT = 'plugin:assetsign';
    private const KEY     = 'integration-test-signing-key';

    private string $dir;

    /** @var array<string, string> */
    private array $config = [];

    /** @var array<string, mixed> */
    private array $hooks = [];

    protected function setUp(): void
    {
        parent::setUp();
        global $DB, $PLUGIN_HOOKS;

        $this->dir = sys_get_temp_dir() . '/assetsign-backup-' . bin2hex(random_bytes(4));
        $this->config = Config::getConfigurationValues(self::CONTEXT);
        $this->hooks = $PLUGIN_HOOKS;
        $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['assetsign'] = [self::TABLE . '.password'];
        $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['assetsign'] = ['smtp_password'];

        $DB->dropTable(self::CHILD, true);
        $DB->dropTable(self::TABLE, true);
        $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `password` text,
            `api_token` varchar(255) DEFAULT NULL,
            `secrets` text,
            `payload` blob,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $DB->clearSchemaCache();
        Config::deleteConfigurationValues(self::CONTEXT, array_keys($this->config));
    }

    protected function tearDown(): void
    {
        global $DB, $PLUGIN_HOOKS;

        $DB->dropTable(self::CHILD, true);
        $DB->dropTable(self::TABLE, true);
        $DB->clearSchemaCache();
        Config::deleteConfigurationValues(self::CONTEXT, array_keys(Config::getConfigurationValues(self::CONTEXT)));
        if ($this->config !== []) {
            Config::setConfigurationValues(self::CONTEXT, $this->config);
        }
        $PLUGIN_HOOKS = $this->hooks;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function backup(string $version = PLUGIN_ASSETSIGN_VERSION): Backup
    {
        return new Backup(
            'assetsign',
            $version,
            [self::TABLE],
            [self::CONTEXT],
            Backup::RIGHTS,
            $this->dir,
            self::KEY,
            [self::TABLE . '.secrets'],
        );
    }

    private function seed(): void
    {
        global $DB;

        $glpikey = new GLPIKey();
        $DB->insert(self::TABLE, [
            'name'      => 'Ada Example',
            'password'  => $glpikey->encrypt('S3cret-pass'),
            'api_token' => 'valeur-en-clair',
            'secrets'   => 'nom-du-secret-fictif',
            'payload'   => "\xff\x00bin",
        ]);
        $DB->insert(self::TABLE, [
            'name'      => 'Eve Example',
            'password'  => null,
            'api_token' => null,
            'secrets'   => null,
            'payload'   => null,
        ]);
        Config::setConfigurationValues(self::CONTEXT, [
            'example_label' => 'Atelier fictif',
            'smtp_password' => 'Smtp-S3cret',
            'webhook_token' => 'clear-webhook-token',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request(['FROM' => self::TABLE, 'ORDER' => 'id'])));
    }

    private function content(string $name): string
    {
        return (string) gzdecode((string) file_get_contents($this->dir . '/' . $name));
    }

    public function testComponentDeclaresTheRightsOfThePlugin(): void
    {
        global $DB;

        $this->assertSame(
            [
                Profile::RIGHT_ASSETSIGN,
                Profile::RIGHT_CONFIG,
                Profile::RIGHT_TEMPLATE,
                Profile::RIGHT_MAINTENANCE,
                Profile::RIGHT_CUSTODY,
                Profile::RIGHT_INTERVENTION,
                Profile::RIGHT_CAMPAIGN,
                Profile::RIGHT_CHARTER,
                Profile::RIGHT_EXEMPTION,
                Profile::RIGHT_INVENTORY,
                Profile::RIGHT_TAB_TICKET_HANDOVER,
                Profile::RIGHT_TAB_TICKET_PREPARATION,
                Profile::RIGHT_TAB_TICKET_CUSTODY,
                Profile::RIGHT_TAB_ASSET_ASSETSIGN,
                Profile::RIGHT_TAB_ASSET_MAINTENANCE,
                Profile::RIGHT_TAB_ASSET_PASSPORT,
                Profile::RIGHT_TAB_ASSET_MOVEMENT,
                Profile::RIGHT_TAB_ASSET_WIPE,
                Profile::RIGHT_TAB_ASSET_CUSTODY,
            ],
            Backup::RIGHTS,
        );
        $this->assertSame([Http::CONFIG_CONTEXT], Backup::CONFIG_CONTEXTS);
        $this->assertSame(Backup::NOT_SECRET_COLUMNS, Backup::forPlugin()->notSecretColumns);
        $this->assertSame('GlpiPlugin\\Assetsign\\', Backup::forPlugin()->documentLinkPrefix);
        $this->assertFalse(Backup::DOCUMENT_FILES_INCLUDED);

        // Toutes les tables du plugin présentes en base sont sauvegardées (une table oubliée serait
        // perdue à la désinstallation, qui supprime la même liste).
        $tables = [];
        foreach ($DB->listTables('glpi_plugin_assetsign_%') as $row) {
            $tables[] = (string) $row['TABLE_NAME'];
        }
        $tables = array_diff($tables, [self::TABLE, self::CHILD]);
        sort($tables);
        $declared = Backup::TABLES;
        sort($declared);
        $this->assertSame($declared, array_values($tables));

        // Aucune colonne ne disparaît sans le vouloir : un nom qui évoque un secret est chiffré par
        // la clé GLPI ou déclaré sans secret.
        // Déclaration réelle de setup.php (issue #375), remplacée par setUp() pour la table de test.
        $secured = array_merge($this->hooks[Hooks::SECURED_FIELDS]['assetsign'], (new GLPIKey())->getFields(), Backup::NOT_SECRET_COLUMNS);
        foreach (Backup::TABLES as $table) {
            foreach (array_keys($DB->listFields($table, false)) as $column) {
                if (Backup::isSecretName((string) $column)) {
                    $this->assertContains($table . '.' . $column, $secured);
                }
            }
        }
        $this->assertStringEndsWith('/_plugins/assetsign/backups', Backup::forPlugin()->directory);
        $this->assertSame(PLUGIN_ASSETSIGN_VERSION, Backup::forPlugin()->version);
    }

    public function testBackupContainsDataButNoSecretInClear(): void
    {
        $this->seed();
        $backup = $this->backup();
        $this->assertTrue($backup->hasData());

        $name = $backup->create(Backup::REASON_MANUAL);
        $content = $this->content($name);
        $plan = (new BackupRestore($backup))->plan($name);

        $this->assertStringContainsString('Ada Example', $content);
        $this->assertStringContainsString('Atelier fictif', $content);
        // Encrypted by the GLPI key: kept, still encrypted.
        $this->assertStringNotContainsString('S3cret-pass', $content);
        $this->assertStringNotContainsString('Smtp-S3cret', $content);
        $this->assertStringContainsString((string) self::rows()[0]['password'], $content);
        // Nom de secret déclaré sans secret (NOT_SECRET_COLUMNS) : copié.
        $this->assertStringContainsString('nom-du-secret-fictif', $content);
        // Secret names not declared as encrypted: never copied.
        $this->assertStringNotContainsString('valeur-en-clair', $content);
        $this->assertStringNotContainsString('clear-webhook-token', $content);
        $this->assertStringNotContainsString('webhook_token', $content);

        $this->assertSame(['backup' => 2, 'current' => 2], $plan['tables'][self::TABLE]);
        $this->assertSame(2, $plan['config']);
        $this->assertGreaterThan(0, $plan['rights']);
        $this->assertSame(Backup::STATE_KEEP, $plan['state']);
        $this->assertSame($name, $backup->list()[0]['name']);
    }

    public function testRestorePutsBackStructureDataAndSettings(): void
    {
        global $DB;

        $this->seed();
        $backup = $this->backup();
        $name = $backup->create(Backup::REASON_MANUAL);
        $before = self::rows();

        $DB->delete(self::TABLE, ['name' => 'Eve Example']);
        $DB->doQuery('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `payload`');
        $DB->clearSchemaCache();
        Config::setConfigurationValues(self::CONTEXT, ['example_label' => 'Changed', 'extra' => '1']);

        $result = (new BackupRestore($backup))->restore($name);

        $after = self::rows();
        $this->assertNotNull($result['safety']);
        $this->assertFileExists($this->dir . '/' . $result['safety']);
        $this->assertCount(2, $after);
        $this->assertSame($before[0]['name'], $after[0]['name']);
        $this->assertSame($before[0]['password'], $after[0]['password']);
        $this->assertSame("\xff\x00bin", $after[0]['payload']);
        $this->assertSame('nom-du-secret-fictif', $after[0]['secrets']);
        // The clear secret was not saved: it is not restored either.
        $this->assertNull($after[0]['api_token']);
        $config = Config::getConfigurationValues(self::CONTEXT);
        $this->assertSame('Atelier fictif', $config['example_label']);
        // Stored encrypted again (not twice): the GLPI key gives the original value back.
        $this->assertSame('Smtp-S3cret', (new GLPIKey())->decrypt($config['smtp_password']));
        $this->assertArrayNotHasKey('extra', $config);
        $this->assertArrayNotHasKey('webhook_token', $config);
        $this->assertTrue(Plugin::isPluginActive('assetsign'));
    }

    public function testCopyBeforeMigrationIsMadeOnceAndNeverOverwritten(): void
    {
        global $DB;

        $backup = $this->backup('9.9.9');
        $DB->doQuery('TRUNCATE TABLE `' . self::TABLE . '`');
        $this->assertFalse($backup->hasData());
        $this->assertNull($backup->beforeMigration());

        $this->seed();
        $name = $backup->beforeMigration();
        $this->assertSame('pre-update-9.9.9.jsonl.gz', $name);
        $first = $this->content($name);

        // Failed migration, data changed, installation run again: the first copy stays.
        $DB->update(self::TABLE, ['name' => 'Half migrated'], ['name' => 'Ada Example']);
        $this->assertSame($name, $backup->beforeMigration());
        $this->assertSame($first, $this->content($name));
        $this->assertSame($name, $backup->latestPreUpdate());
    }

    public function testRestoreOfOlderDataMarksThePluginToBeUpdated(): void
    {
        $this->seed();
        $name = $this->backup('0.0.1')->create(Backup::REASON_UNINSTALL);
        $plugin = new Plugin();
        $plugin->getFromDBbyDir('assetsign');
        $state = (int) $plugin->fields['state'];

        try {
            $result = (new BackupRestore($this->backup()))->restore($name);
            $plugin->getFromDBbyDir('assetsign');

            $this->assertSame(Backup::STATE_UPDATE, $result['plan']['state']);
            $this->assertSame(Plugin::NOTUPDATED, (int) $plugin->fields['state']);
        } finally {
            $plugin->update(['id' => $plugin->getID(), 'state' => $state]);
        }
    }

    /**
     * Issue #645 : un droit ajouté depuis la sauvegarde est retiré ; la migration le recrée d'après les
     * droits restaurés, comme une table ajoutée.
     */
    public function testRestoreOfOlderDataLetsTheMigrationCreateNewerRights(): void
    {
        global $DB;

        $this->seed();
        $added = 'plugin_assetsign_phpunit_added';
        $name = $this->backup('0.0.1')->create(Backup::REASON_MANUAL);
        $kept = countElementsInTable('glpi_profilerights', ['name' => Backup::RIGHTS]);
        $DB->insert('glpi_profilerights', ['profiles_id' => 1, 'name' => $added, 'rights' => READ]);
        $plugin = new Plugin();
        $plugin->getFromDBbyDir('assetsign');
        $state = (int) $plugin->fields['state'];

        try {
            $newer = new Backup('assetsign', PLUGIN_ASSETSIGN_VERSION, [self::TABLE], [self::CONTEXT], [...Backup::RIGHTS, $added], $this->dir, self::KEY, [self::TABLE . '.secrets']);
            (new BackupRestore($newer))->restore($name);

            $this->assertSame(0, countElementsInTable('glpi_profilerights', ['name' => $added]));
            $this->assertSame($kept, countElementsInTable('glpi_profilerights', ['name' => Backup::RIGHTS]));
        } finally {
            \ProfileRight::deleteProfileRights([$added]);
            $plugin->update(['id' => $plugin->getID(), 'state' => $state]);
        }
    }

    public function testRestoreRefusesNewerDataForeignTablesAndTamperedFiles(): void
    {
        $this->seed();
        $newer = $this->backup('99.0.0')->create(Backup::REASON_MANUAL);
        $restore = new BackupRestore($this->backup());
        $this->assertSame(Backup::STATE_REFUSE, $restore->plan($newer)['state']);
        $this->assertBackupRefused(fn () => $restore->restore($newer));

        // Correctly signed, but with a table the plugin did not declare or another statement.
        foreach (
            [
                ['type' => 'table', 'table' => 'glpi_users', 'create' => 'CREATE TABLE `glpi_users` (`id` int)'],
                ['type' => 'table', 'table' => self::TABLE, 'create' => 'CREATE TABLE `glpi_users` (`id` int)'],
                ['type' => 'row', 'table' => 'glpi_users', 'values' => ['id' => 1]],
                ['type' => 'unknown'],
            ] as $i => $record
        ) {
            $file = BackupFile::create($this->dir, "manual-forged-$i.jsonl.gz", self::KEY, [
                'plugin'  => 'assetsign',
                'version' => PLUGIN_ASSETSIGN_VERSION,
                'reason'  => 'manual',
            ]);
            $file->write($record);
            $file->close();
            $this->assertBackupRefused(fn () => $restore->plan("manual-forged-$i.jsonl.gz"));
        }

        $other = BackupFile::create($this->dir, 'manual-other.jsonl.gz', self::KEY, ['plugin' => 'otherplugin']);
        $other->close();
        $this->assertBackupRefused(fn () => $restore->plan('manual-other.jsonl.gz'));

        $signedElsewhere = new Backup(
            'assetsign',
            PLUGIN_ASSETSIGN_VERSION,
            [self::TABLE],
            [self::CONTEXT],
            [],
            $this->dir,
            'other-instance-key',
        );
        $this->assertBackupRefused(fn () => (new BackupRestore($signedElsewhere))->plan($newer));
        $this->assertBackupRefused(fn () => $restore->plan('../../config/glpicrypt.key'));
        $this->assertSame('Ada Example', self::rows()[0]['name']);
    }

    public function testCommands(): void
    {
        $this->seed();
        $backup = $this->backup();

        $rollback = new CommandTester(new BackupRollbackCommand($backup));
        $this->assertSame(Command::FAILURE, $rollback->execute([]));

        $create = new CommandTester(new BackupCreateCommand($backup));
        $this->assertSame(Command::SUCCESS, $create->execute([]));
        $name = $backup->list()[0]['name'];
        $this->assertStringContainsString($name, $create->getDisplay());

        $list = new CommandTester(new BackupListCommand($backup));
        $this->assertSame(Command::SUCCESS, $list->execute([]));
        $this->assertStringContainsString($name, $list->getDisplay());

        global $DB;
        $DB->delete(self::TABLE, ['name' => 'Eve Example']);

        $restore = new CommandTester(new BackupRestoreCommand($backup));
        $this->assertSame(Command::SUCCESS, $restore->execute(['file' => $name]));
        $this->assertCount(1, self::rows(), 'Simulation must not write');
        $this->assertSame(Command::SUCCESS, $restore->execute(['file' => $name, '--apply' => true]));
        $this->assertCount(2, self::rows());
        $this->assertSame(Command::FAILURE, $restore->execute(['file' => 'missing.jsonl.gz']));

        $backup->beforeMigration();
        $this->assertSame(Command::SUCCESS, $rollback->execute([]));
        $this->assertStringContainsString('pre-update-', $rollback->getDisplay());

        $empty = new Backup('assetsign', '1.0.0', [], [], [], $this->dir . '/empty', self::KEY);
        $this->assertSame(Command::SUCCESS, (new CommandTester(new BackupListCommand($empty)))->execute([]));
        $unwritable = new Backup('assetsign', '1.0.0', [], [], [], '/proc/assetsign/backups', self::KEY);
        $this->assertSame(Command::FAILURE, (new CommandTester(new BackupCreateCommand($unwritable)))->execute([]));
    }

    /**
     * Tables liées par une clé étrangère (comme les fiches et leurs signatures) : la restauration
     * retire l'enfant avant le parent, puis recrée le parent avant l'enfant.
     */
    public function testRestoreHandlesForeignKeys(): void
    {
        global $DB;

        $this->seed();
        $DB->doQuery('CREATE TABLE `' . self::CHILD . '` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `plugin_assetsign_backuptests_id` int unsigned NOT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `fk_backuptestchild` FOREIGN KEY (`plugin_assetsign_backuptests_id`)
                REFERENCES `' . self::TABLE . '` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $DB->clearSchemaCache();
        $parent = (int) self::rows()[0]['id'];
        $DB->insert(self::CHILD, ['plugin_assetsign_backuptests_id' => $parent]);
        $backup = new Backup('assetsign', PLUGIN_ASSETSIGN_VERSION, [self::TABLE, self::CHILD], [], [], $this->dir, self::KEY);
        $name = $backup->create(Backup::REASON_MANUAL);

        $DB->delete(self::TABLE, ['id' => $parent]);
        $this->assertSame(0, countElementsInTable(self::CHILD));

        (new BackupRestore($backup))->restore($name);

        $this->assertSame(2, countElementsInTable(self::TABLE));
        $this->assertSame(1, countElementsInTable(self::CHILD, ['plugin_assetsign_backuptests_id' => $parent]));
    }

    /**
     * Les documents (PDF signés, pièces jointes) ne sont jamais dans le fichier : seulement les
     * liens des objets du plugin vers eux, remis sans doublon et seulement vers un document présent.
     * La simulation compte les documents cités qui n'existent plus.
     */
    public function testDocumentLinksAreSavedButNeverTheDocuments(): void
    {
        global $DB;

        $backup = new Backup(
            'assetsign',
            PLUGIN_ASSETSIGN_VERSION,
            [self::TABLE],
            [],
            [],
            $this->dir,
            self::KEY,
            [],
            Backup::DOCUMENT_LINK_ITEMTYPE,
        );
        // Liens déjà présents sur l'instance de test : comptés à part.
        $baseline = (new BackupRestore($backup))->plan($backup->create(Backup::REASON_MANUAL));
        $marker = 'contenu-du-pdf-' . bin2hex(random_bytes(4));
        $DB->insert(Document::getTable(), [
            'name'     => 'Fiche signée fictive.pdf',
            'filename' => 'fiche-fictive.pdf',
            'filepath' => 'PDF/fiche-fictive-' . $marker . '.pdf',
            'comment'  => $marker,
            'sha1sum'  => sha1($marker),
        ]);
        $documentId = (int) $DB->insertId();
        $gone = $documentId + 100000;
        $links = [
            ['documents_id' => $documentId, 'itemtype' => Assetsign::class, 'items_id' => 987654],
            // Document supprimé de GLPI depuis : compté comme introuvable, jamais recréé.
            ['documents_id' => $gone, 'itemtype' => Assetsign::class, 'items_id' => 987655],
            // Lien d'un objet du cœur : pas celui du plugin, hors de la sauvegarde.
            ['documents_id' => $documentId, 'itemtype' => 'Computer', 'items_id' => 987656],
        ];
        foreach ($links as $link) {
            $DB->insert(Document_Item::getTable(), $link + ['users_id' => 0]);
        }

        try {
            $name = $backup->create(Backup::REASON_UNINSTALL);
            $content = $this->content($name);
            $header = BackupFile::verify($this->dir . '/' . $name, self::KEY);
            $this->assertFalse($header['document_files']);
            $this->assertTrue($header['document_links']);
            $this->assertTrue($backup->list()[0]['document_links']);
            $this->assertStringNotContainsString($marker, $content);
            $this->assertStringNotContainsString('987656', $content);

            $plan = (new BackupRestore($backup))->plan($name);
            $this->assertSame($baseline['document_links'] + 2, $plan['document_links']);
            $this->assertSame($baseline['documents'] + 2, $plan['documents']);
            $this->assertSame($baseline['missing_documents'] + 1, $plan['missing_documents']);

            // Comme la désinstallation : liens des objets du plugin retirés, document gardé.
            $DB->delete(Document_Item::getTable(), ['items_id' => [987654, 987655]]);
            (new BackupRestore($backup))->restore($name);
            (new BackupRestore($backup))->restore($name);

            $this->assertSame(1, countElementsInTable(Document_Item::getTable(), $links[0]));
            $this->assertSame(0, countElementsInTable(Document_Item::getTable(), $links[1]));
            $this->assertSame(1, countElementsInTable(Document::getTable(), ['id' => $documentId]));
        } finally {
            $DB->delete(Document_Item::getTable(), ['items_id' => [987654, 987655, 987656]]);
            $DB->delete(Document::getTable(), ['id' => $documentId]);
        }
    }

    /**
     * Hooks of hook.php with the real backup directory: copy before migration on install, and
     * refusal of the install and of the uninstall, before any deletion, when the backup fails.
     * The backup directory is replaced by a plain file for the test (refused even for root).
     */
    public function testHooksSaveBeforeMigrationAndRefuseWithoutBackup(): void
    {
        require_once dirname(__DIR__) . '/hook.php';
        Config::setConfigurationValues(self::CONTEXT, ['example_label' => 'Atelier fictif']);
        $backup = Backup::forPlugin();
        $directory = $backup->directory;
        $copy = $directory . '/' . Backup::fileName(Backup::REASON_PRE_UPDATE, $backup->version, time());
        $existed = is_file($copy);
        $directoryExisted = is_dir($directory);
        $aside = $directory . '.test-' . bin2hex(random_bytes(4));
        $this->assertTrue($backup->hasData());

        try {
            $this->assertTrue(plugin_assetsign_install());
            $this->assertFileExists($copy);
            $copyContent = (string) file_get_contents($copy);
            // Installation run again (after a failed migration): the first copy is kept as is.
            $this->assertTrue(plugin_assetsign_install());
            $this->assertSame($copyContent, (string) file_get_contents($copy));

            // Directory unusable: a plain file where the directory should be.
            rename($directory, $aside);
            file_put_contents($directory, '');
            // Without the copy, the install must refuse to migrate.
            $this->assertFalse(plugin_assetsign_install());

            CronTask::unregister('assetsign');
            try {
                plugin_assetsign_uninstall();
                $this->fail('Uninstall went on without backup');
            } catch (BackupException) {
                $this->assertSame('Atelier fictif', Config::getConfigurationValues(self::CONTEXT)['example_label']);
                $this->assertGreaterThan(0, countElementsInTable('glpi_profilerights', ['name' => Profile::RIGHT_ASSETSIGN]));
                foreach (Backup::TABLES as $table) {
                    $this->assertTrue($GLOBALS['DB']->tableExists($table, false), $table);
                }
                // Tâches automatiques retirées par le cœur avant l'appel : réenregistrées.
                $this->assertGreaterThan(0, countElementsInTable('glpi_crontasks', [
                    'itemtype' => Assetsign::class,
                    'name'     => 'assetsignReminders',
                ]));
            }
        } finally {
            if (is_file($directory)) {
                unlink($directory);
            }
            if (is_dir($aside)) {
                rename($aside, $directory);
            }
            if (!$existed) {
                @unlink($copy);
            }
            // Directory created by the test (as the user running PHPUnit): removed, so that GLPI
            // creates it again with its own user.
            if (!$directoryExisted && is_dir($directory)) {
                @rmdir($directory);
            }
            unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
        }
    }

    /**
     * Aller-retour sur une vraie table du plugin (réglages par entité), comme après une
     * désinstallation : l'adresse du webhook, chiffrée par la clé GLPI, n'apparaît jamais en clair
     * et revient intacte ; les réglages du passeport (« pass… ») ne sont pas pris pour des secrets.
     */
    public function testRealTableRoundTripKeepsWebhookEncrypted(): void
    {
        global $DB, $PLUGIN_HOOKS;

        // Déclarations réelles du plugin (setup.php : adresse du webhook chiffrée), pas celles de setUp().
        $PLUGIN_HOOKS = $this->hooks;
        $configs = 'glpi_plugin_assetsign_configs';
        $this->assertContains($configs . '.chat_webhook_url', ChatWebhook::securedFields());

        $url = 'https://chat.example.invalid/hooks/' . bin2hex(random_bytes(6));
        $row = $DB->request(['FROM' => $configs, 'ORDER' => 'id', 'LIMIT' => 1])->current();
        $this->assertIsArray($row, 'The plugin settings table has a row');
        $id = (int) $row['id'];
        $DB->update($configs, [
            'chat_webhook_url'         => (new GLPIKey())->encrypt($url),
            'passport_retention_years' => 7,
        ], ['id' => $id]);
        $backup = new Backup(
            'assetsign',
            PLUGIN_ASSETSIGN_VERSION,
            [$configs],
            [],
            [],
            $this->dir,
            self::KEY,
            array_values(array_filter(
                Backup::NOT_SECRET_COLUMNS,
                static fn (string $column): bool => str_starts_with($column, $configs . '.'),
            )),
        );

        try {
            $name = $backup->create(Backup::REASON_UNINSTALL);
            $this->assertStringNotContainsString($url, $this->content($name));

            $DB->update($configs, ['chat_webhook_url' => '', 'passport_retention_years' => 1], ['id' => $id]);
            (new BackupRestore($backup))->restore($name);

            $after = $DB->request(['FROM' => $configs, 'WHERE' => ['id' => $id]])->current();
            $this->assertIsArray($after);
            $this->assertSame($url, (new GLPIKey())->decrypt((string) $after['chat_webhook_url']));
            $this->assertSame(7, (int) $after['passport_retention_years']);
        } finally {
            $DB->update($configs, [
                'chat_webhook_url'         => $row['chat_webhook_url'],
                'passport_retention_years' => $row['passport_retention_years'],
            ], ['id' => $id]);
        }
    }

    private function assertBackupRefused(callable $action): void
    {
        try {
            $action();
            $this->fail('Backup accepted');
        } catch (BackupException) {
            $this->addToAssertionCount(1);
        }
    }
}
