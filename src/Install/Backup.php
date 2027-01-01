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

namespace GlpiPlugin\Assetsign\Install;

use GLPIKey;
use Plugin;
use ProfileRight;

/**
 * Composant commun « Sauvegarde » (#37) : les données du plugin sont exportées avant la
 * désinstallation et avant chaque migration, et se restaurent en console (BackupRestore).
 *
 * Contenu d'une sauvegarde : les tables déclarées dans TABLES (structure et lignes), les réglages
 * des contextes CONFIG_CONTEXTS de la table de configuration du cœur et les droits RIGHTS de chaque
 * profil. Fichiers sous GLPI_PLUGIN_DOC_DIR/<clé>/backups (files/_plugins, hors de la racine web),
 * jamais servis par une page : seule la console du serveur les lit.
 *
 * Secrets : les champs et réglages chiffrés par la clé GLPI (hooks secured_fields et
 * secured_configs) sont copiés tels quels, donc chiffrés. Une colonne ou un réglage dont le nom
 * évoque un secret (mot de passe, jeton, clé d'API...) sans être déclaré chiffré n'est pas copié :
 * aucun secret en clair dans un fichier de sauvegarde.
 *
 * Seul le cœur est utilisé : $DB->request(), Config, ProfileRight, Plugin, GLPIKey. Le seul SQL
 * brut est la lecture de la structure des tables (readTableSchema(), admise par le contrôle
 * marketplace comme code d'installation).
 *
 * Repris du modèle parime/glpi-plugin-template (#37), comme les autres plugins. Adaptations
 * d'AssetSign (#511) :
 * - NOT_SECRET_COLUMNS, comme l'inventaire Docker : colonnes dont le nom évoque un secret sans en
 *   contenir (sinon perdues) ;
 * - TABLES dans l'ordre parents d'abord (clés étrangères) : la restauration retire toutes les
 *   tables, enfants d'abord, puis les recrée dans l'ordre du fichier ;
 * - liens de documents : les fiches signées, les pièces jointes et les photos sont des documents
 *   GLPI. Le fichier ne contient PAS ces documents (fichiers de files/ et table glpi_documents,
 *   qui restent dans GLPI à la désinstallation) : seulement les liens entre les objets du plugin et
 *   ces documents (glpi_documents_items), que la désinstallation retire. La restauration les remet
 *   par la classe du cœur, sans jamais supprimer ni modifier un document. L'en-tête du fichier le
 *   dit (DOCUMENT_FILES_INCLUDED), et la console l'affiche à chaque sauvegarde et restauration.
 */
final class Backup
{
    /**
     * Tables du plugin, structure et données, parents avant enfants (ordre inverse de la
     * suppression à la désinstallation, qui reprend cette liste). Toute nouvelle table s'ajoute ici :
     * BackupTest vérifie que toutes les tables du plugin présentes en base y figurent.
     */
   public const TABLES = [
        'glpi_plugin_assetsign_documentreferences',
        'glpi_plugin_assetsign_referencecounters',
        'glpi_plugin_assetsign_physicalinventories',
        'glpi_plugin_assetsign_physicalinventoryscans',
        'glpi_plugin_assetsign_integrityruns',
        'glpi_plugin_assetsign_creationfailures',
        'glpi_plugin_assetsign_configs',
        'glpi_plugin_assetsign_sealsettings',
        'glpi_plugin_assetsign_budgetsettings',
        'glpi_plugin_assetsign_budgetmappings',
        'glpi_plugin_assetsign_templates',
        'glpi_plugin_assetsign_environmentaldatas',
        'glpi_plugin_assetsign_residualvalues',
        'glpi_plugin_assetsign_kits',
        'glpi_plugin_assetsign_accessories',
        'glpi_plugin_assetsign_maintenancechecklistitems',
        'glpi_plugin_assetsign_maintenances',
        'glpi_plugin_assetsign_maintenancechecklistvalues',
        'glpi_plugin_assetsign_checklistitems',
        'glpi_plugin_assetsign_charters',
        'glpi_plugin_assetsign_campaigns',
        'glpi_plugin_assetsign_campaignmanagers',
        'glpi_plugin_assetsign_attestations',
        'glpi_plugin_assetsign_campaignqueues',
        'glpi_plugin_assetsign_arrivals',
        'glpi_plugin_assetsign_departures',
        'glpi_plugin_assetsign_assetsigns',
        'glpi_plugin_assetsign_sheetterms',
        'glpi_plugin_assetsign_checklistvalues',
        'glpi_plugin_assetsign_retentions',
        'glpi_plugin_assetsign_conditionphotos',
        'glpi_plugin_assetsign_replacements',
        'glpi_plugin_assetsign_damagemarkers',
        'glpi_plugin_assetsign_interventionreports',
        'glpi_plugin_assetsign_destructiondetails',
        'glpi_plugin_assetsign_dondetails',
        'glpi_plugin_assetsign_ventedetails',
        'glpi_plugin_assetsign_assetsignitems',
        'glpi_plugin_assetsign_assetsignaccessories',
        'glpi_plugin_assetsign_sheetsupplies',
        'glpi_plugin_assetsign_returnshipments',
        'glpi_plugin_assetsign_reservedloans',
        'glpi_plugin_assetsign_disposalrequests',
        'glpi_plugin_assetsign_tokens',
        'glpi_plugin_assetsign_externalsignatures',
        'glpi_plugin_assetsign_externalsignatureevents',
        'glpi_plugin_assetsign_custodycases',
        'glpi_plugin_assetsign_custodyevents',
        'glpi_plugin_assetsign_wipeattestations',
        'glpi_plugin_assetsign_movements',
        'glpi_plugin_assetsign_signatures',
        'glpi_plugin_assetsign_documentseals',
        'glpi_plugin_assetsign_budgetlines',
        'glpi_plugin_assetsign_reminders',
        'glpi_plugin_assetsign_events',
        'glpi_plugin_assetsign_proofexports',
        'glpi_plugin_assetsign_stockthresholds',
        'glpi_plugin_assetsign_equipmentprofiles',
        'glpi_plugin_assetsign_equipmentallocations',
        'glpi_plugin_assetsign_equipmentexemptions',
        'glpi_plugin_assetsign_floorplans',
        'glpi_plugin_assetsign_floorplanitems',
        'glpi_plugin_assetsign_floorplanoutlines',
        'glpi_plugin_assetsign_offlineentries',
        'glpi_plugin_assetsign_accessprofiles',
        'glpi_plugin_assetsign_badgeremovals',
        'glpi_plugin_assetsign_badgeaccesses',
        'glpi_plugin_assetsign_groupings',
        'glpi_plugin_assetsign_groupingallocations',
    ];

    /** Contextes de configuration du cœur propres au plugin (Compat\Http::CONFIG_CONTEXT). */
   public const CONFIG_CONTEXTS = ['plugin:assetsign'];

    /**
     * Droits du plugin, par profil : constantes RIGHT_* de Profile. Écrits en clair comme dans les
     * autres plugins ; BackupTest vérifie qu'ils correspondent.
     */
   public const RIGHTS = [
        'plugin_assetsign_assetsign',
        'plugin_assetsign_config',
        'plugin_assetsign_template',
        'plugin_assetsign_maintenance',
        'plugin_assetsign_custody',
        'plugin_assetsign_intervention',
        'plugin_assetsign_campaign',
        'plugin_assetsign_charter',
        'plugin_assetsign_exemption',
        'plugin_assetsign_inventory',
        'plugin_assetsign_tab_ticket_handover',
        'plugin_assetsign_tab_ticket_preparation',
        'plugin_assetsign_tab_ticket_custody',
        'plugin_assetsign_tab_asset_assetsign',
        'plugin_assetsign_tab_asset_maintenance',
        'plugin_assetsign_tab_asset_passport',
        'plugin_assetsign_tab_asset_movement',
        'plugin_assetsign_tab_asset_wipe',
        'plugin_assetsign_tab_asset_custody',
    ];

    /**
     * Colonnes « table.colonne » dont le nom évoque un secret sans en contenir : réglages du
     * passeport matériel (« pass… ») et empreinte SHA-256 des liens de signature (le lien lui-même
     * n'est jamais enregistré, l'empreinte ne permet pas de le retrouver ; sans elle, les liens en
     * attente restaurés ne fonctionneraient plus).
     */
   public const NOT_SECRET_COLUMNS = [
        'glpi_plugin_assetsign_configs.enable_passport',
        'glpi_plugin_assetsign_configs.passport_retention_years',
        'glpi_plugin_assetsign_configs.passport_visible_types',
        'glpi_plugin_assetsign_configs.enable_environmental_passport',
        'glpi_plugin_assetsign_tokens.token_hash',
        'glpi_plugin_assetsign_externalsignatures.token_hash',
    ];

    /**
     * Le fichier contient-il les documents eux-mêmes (PDF signés, pièces jointes, photos) ? Non :
     * seulement les liens entre les objets du plugin et les documents GLPI. Écrit dans l'en-tête.
     */
   public const DOCUMENT_FILES_INCLUDED = false;

    /** Liens de documents copiés : ceux des objets du plugin (« itemtype » de son espace de noms). */
   public const DOCUMENT_LINK_ITEMTYPE = 'GlpiPlugin\\Assetsign\\';

   public const REASON_UNINSTALL   = 'uninstall';
   public const REASON_PRE_UPDATE  = 'pre-update';
   public const REASON_MANUAL      = 'manual';
   public const REASON_PRE_RESTORE = 'pre-restore';

    /** Décision après restauration : données de la version du code, plus anciennes, ou plus récentes. */
   public const STATE_KEEP   = 'keep';
   public const STATE_UPDATE = 'update';
   public const STATE_REFUSE = 'refuse';

    /** Nom de colonne ou de réglage qui évoque un secret. */
   private const SECRET_NAME = '/(pass(word|wd)?|secret|token|api_?key|private_?key|credential)/i';

   private const PAGE_SIZE = 500;

   public readonly string $directory;

    /**
     * @param list<string> $tables
     * @param list<string> $configContexts
     * @param list<string> $rights
     * @param list<string> $notSecretColumns colonnes « table.colonne » copiées malgré leur nom
     * @param string|null $documentLinkPrefix espace de noms des objets dont les liens de documents
     *                                        sont copiés (null : aucun lien de document)
     */
   public function __construct(
        public readonly string $pluginKey,
        public readonly string $version,
        public readonly array $tables,
        public readonly array $configContexts,
        public readonly array $rights,
        ?string $directory = null,
        private readonly ?string $signingKey = null,
        public readonly array $notSecretColumns = [],
        public readonly ?string $documentLinkPrefix = null,
    ) {
      if (preg_match('/^[a-z0-9]+$/', $pluginKey) !== 1) {
          throw new \InvalidArgumentException(sprintf('Invalid plugin key "%s".', $pluginKey));
      }
      foreach ($tables as $table) {
         if (preg_match('/^glpi_plugin_' . $pluginKey . '_[a-z0-9_]+$/', $table) !== 1) {
             throw new \InvalidArgumentException(sprintf('Table "%s" does not belong to the plugin.', $table));
         }
      }
      foreach ($notSecretColumns as $column) {
         if (!in_array(strstr($column, '.', true), $tables, true)) {
             throw new \InvalidArgumentException(sprintf('Column "%s" does not belong to the plugin.', $column));
         }
      }
      if ($documentLinkPrefix !== null && $documentLinkPrefix !== 'GlpiPlugin\\' . ucfirst($pluginKey) . '\\') {
          throw new \InvalidArgumentException('The document link itemtype does not belong to the plugin.');
      }
      foreach ($configContexts as $context) {
         if ($context !== 'plugin:' . $pluginKey && !str_starts_with($context, 'plugin:' . $pluginKey . ':')) {
             throw new \InvalidArgumentException(sprintf('Context "%s" does not belong to the plugin.', $context));
         }
      }
       $this->directory = $directory ?? GLPI_PLUGIN_DOC_DIR . '/' . $pluginKey . '/backups';
   }

    /** Sauvegarde du plugin telle que déclarée par les constantes ci-dessus. */
   public static function forPlugin(): self {
       return new self(
           'assetsign',
           (string) Plugin::getPluginFilesVersion('assetsign'),
           self::TABLES,
           self::CONFIG_CONTEXTS,
           self::RIGHTS,
           null,
           null,
           self::NOT_SECRET_COLUMNS,
           self::DOCUMENT_LINK_ITEMTYPE,
       );
   }

   public static function isSecretName(string $name): bool {
       return preg_match(self::SECRET_NAME, $name) === 1;
   }

    /**
     * Nom du fichier : « pre-update-<version> » (une seule copie par version cible, jamais
     * écrasée), sinon « <raison>-<date>-<heure> ».
     */
   public static function fileName(string $reason, string $version, int $time): string {
       $suffix = $reason === self::REASON_PRE_UPDATE
           ? strtolower((string) preg_replace('/[^0-9A-Za-z.\-]/', '-', $version))
           : date('Ymd-His', $time);

       return $reason . '-' . $suffix . '.jsonl.gz';
   }

    /**
     * Que faire de l'état du plugin après restauration de données écrites par la version $header :
     * même version que le code, rien ; plus ancienne (ou copie d'avant migration), le plugin repasse
     * « à mettre à jour » pour rejouer la migration ; plus récente, refus.
     *
     * @param array<string, mixed> $header
     */
   public static function stateAfterRestore(array $header, string $codeVersion): string {
      if (($header['reason'] ?? null) === self::REASON_PRE_UPDATE) {
          return self::STATE_UPDATE;
      }
       $comparison = version_compare((string) ($header['version'] ?? ''), $codeVersion);

       return match (true) {
           $comparison > 0 => self::STATE_REFUSE,
           $comparison < 0 => self::STATE_UPDATE,
           default         => self::STATE_KEEP,
       };
   }

    /** Une structure de table lue dans un fichier n'est rejouée que si elle crée cette table. */
   public static function isCreateTableStatement(string $sql, string $table): bool {
       return preg_match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \(/', $sql) === 1;
   }

    /** Chemin d'une sauvegarde du dossier, d'après son seul nom (aucun chemin accepté). */
   public function path(string $name): string {
      if (!BackupFile::isValidName($name)) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf('Invalid backup file name "%s".', $name));
      }

       return $this->directory . '/' . $name;
   }

    /** Clé de signature des fichiers : la clé de chiffrement de l'instance. */
   public function signingKey(): string {
       return $this->signingKey ?? (string) (new GLPIKey())->get();
   }

    /** Le plugin a-t-il des données à sauvegarder (sinon : première installation) ? */
   public function hasData(): bool {
       global $DB;

      foreach ($this->tables as $table) {
         if ($DB->tableExists($table, false) && countElementsInTable($table) > 0) {
            return true;
         }
      }

       return $this->configContexts !== []
           && countElementsInTable('glpi_configs', ['context' => $this->configContexts]) > 0;
   }

    /**
     * Copie avant migration, à appeler au début de l'installation. Rien sans données (première
     * installation). Une copie déjà faite pour cette version n'est jamais remplacée : après une
     * migration en échec, elle garde l'état d'avant la première tentative.
     */
   public function beforeMigration(): ?string {
      if (!$this->hasData()) {
          return null;
      }
       $name = self::fileName(self::REASON_PRE_UPDATE, $this->version, time());
      if (is_file($this->directory . '/' . $name)) {
          return $name;
      }

       return $this->create(self::REASON_PRE_UPDATE);
   }

    /** Écrit une sauvegarde complète ; BackupException si elle n'a pas pu être écrite en entier. */
   public function create(string $reason): string {
       $name = self::fileName($reason, $this->version, time());
       $file = BackupFile::create($this->directory, $name, $this->signingKey(), [
           'plugin'  => $this->pluginKey,
           'version' => $this->version,
           'reason'  => $reason,
           'created' => date('c'),
           // Ce que le fichier contient, lu par la console : jamais les documents eux-mêmes.
           'document_files' => self::DOCUMENT_FILES_INCLUDED,
           'document_links' => $this->documentLinkPrefix !== null,
       ]);
      try {
          $this->writeTables($file);
          $this->writeConfig($file);
          $this->writeRights($file);
          $this->writeDocumentLinks($file);
      } catch (\Throwable $e) {
          $file->abort();
          throw $e instanceof \GlpiPlugin\Assetsign\Install\BackupException ? $e : new \GlpiPlugin\Assetsign\Install\BackupException($e->getMessage(), 0, $e);
      }
       $file->close();

       return $name;
   }

    /**
     * Sauvegardes présentes, la plus récente d'abord.
     *
     * @return list<array{
     *     name: string, reason: string, version: string, created: string, size: int, document_links: bool,
     * }>
     */
   public function list(): array {
       $list = [];
      foreach (glob($this->directory . '/*.jsonl.gz') ?: [] as $path) {
          $header = BackupFile::readHeader($path);
         if ($header === null || ($header['plugin'] ?? null) !== $this->pluginKey) {
            continue;
         }
          $list[] = [
              'name'    => basename($path),
              'reason'  => (string) ($header['reason'] ?? ''),
              'version' => (string) ($header['version'] ?? ''),
              'created' => (string) ($header['created'] ?? ''),
              'size'    => (int) filesize($path),
              'document_links' => ($header['document_links'] ?? false) === true,
          ];
      }
       usort($list, static fn (array $a, array $b): int => strcmp($b['created'], $a['created']));

       return $list;
   }

    /** Dernière copie d'avant migration (retour arrière). */
   public function latestPreUpdate(): ?string {
      foreach ($this->list() as $backup) {
         if ($backup['reason'] === self::REASON_PRE_UPDATE) {
            return $backup['name'];
         }
      }

       return null;
   }

   private function writeTables(BackupFile $file): void {
       global $DB;

       $secured = (new GLPIKey())->getFields();
      foreach ($this->tables as $table) {
         if (!$DB->tableExists($table, false)) {
            continue;
         }
          $columns = array_flip($this->exportedColumns($table, array_merge($secured, $this->notSecretColumns)));
          $file->write(['type' => 'table', 'table' => $table, 'create' => $this->readTableSchema($table)]);
         foreach ($this->rows($table, isset($columns['id'])) as $row) {
             $values = array_map(BackupFile::encodeValue(...), array_intersect_key($row, $columns));
             $file->write(['type' => 'row', 'table' => $table, 'values' => $values]);
         }
      }
   }

   private function writeConfig(BackupFile $file): void {
       global $DB;

      if ($this->configContexts === []) {
          return;
      }
       $glpikey = new GLPIKey();
       $criteria = ['FROM' => 'glpi_configs', 'WHERE' => ['context' => $this->configContexts], 'ORDER' => 'id'];
      foreach ($DB->request($criteria) as $row) {
          $context = (string) $row['context'];
          $name = (string) $row['name'];
         if (self::isSecretName($name) && !$glpikey->isConfigSecured($context, $name)) {
             continue;
         }
          $file->write([
              'type'    => 'config',
              'context' => $context,
              'name'    => $name,
              'value'   => BackupFile::encodeValue($row['value']),
          ]);
      }
   }

   private function writeRights(BackupFile $file): void {
       global $DB;

      if ($this->rights === []) {
          return;
      }
       $criteria = ['FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => $this->rights], 'ORDER' => 'id'];
      foreach ($DB->request($criteria) as $row) {
          $file->write([
              'type'        => 'right',
              'profiles_id' => (int) $row['profiles_id'],
              'name'        => (string) $row['name'],
              'rights'      => (int) $row['rights'],
          ]);
      }
   }

    /**
     * Liens entre les objets du plugin et les documents GLPI (fiches signées, pièces jointes,
     * photos) : la désinstallation les retire, les documents eux-mêmes restent dans GLPI.
     */
   private function writeDocumentLinks(BackupFile $file): void {
       global $DB;

      if ($this->documentLinkPrefix === null) {
          return;
      }
       $last = 0;
      do {
          $count = 0;
          $criteria = [
              'SELECT' => ['id', 'documents_id', 'itemtype', 'items_id', 'users_id', 'date_creation'],
              'FROM'   => 'glpi_documents_items',
              'WHERE'  => [
                  'itemtype' => ['LIKE', str_replace('\\', '\\\\', $this->documentLinkPrefix) . '%'],
                  'id'       => ['>', $last],
              ],
              'ORDER'  => 'id',
              'LIMIT'  => self::PAGE_SIZE,
          ];
          foreach ($DB->request($criteria) as $row) {
              $count++;
              $last = (int) $row['id'];
              $file->write([
                  'type'         => 'doclink',
                  'documents_id' => (int) $row['documents_id'],
                  'itemtype'     => (string) $row['itemtype'],
                  'items_id'     => (int) $row['items_id'],
                  'users_id'     => (int) $row['users_id'],
                  'date_creation' => $row['date_creation'],
              ]);
          }
      } while ($count === self::PAGE_SIZE);
   }

    /**
     * Colonnes copiées : toutes, sauf un nom de secret qui n'est pas chiffré par la clé GLPI (ni
     * déclaré sans secret dans NOT_SECRET_COLUMNS).
     *
     * @param array<mixed> $secured champs « table.colonne » chiffrés (GLPIKey::getFields()) ou sans secret
     * @return list<string>
     */
   private function exportedColumns(string $table, array $secured): array {
       global $DB;

       return array_values(array_filter(
           array_map('strval', array_keys($DB->listFields($table, false))),
           static fn (string $column): bool => !self::isSecretName($column)
                || in_array($table . '.' . $column, $secured, true),
       ));
   }

    /**
     * Lignes d'une table, par pages sur la clé « id » quand elle existe.
     *
     * @return \Generator<int, array<string, mixed>>
     */
   private function rows(string $table, bool $byId): \Generator {
       global $DB;

      if (!$byId) {
          yield from $DB->request(['FROM' => $table]);

          return;
      }
       // Au-dessous de tout identifiant : la première page part du début de la table.
       $last = -1;
      do {
          $count = 0;
          $criteria = ['FROM' => $table, 'WHERE' => ['id' => ['>', $last]], 'ORDER' => 'id', 'LIMIT' => self::PAGE_SIZE];
         foreach ($DB->request($criteria) as $row) {
             $count++;
             $last = $row['id'];
             yield $row;
         }
      } while ($count === self::PAGE_SIZE);
   }

    /** Structure de la table telle que la base la décrit. */
   private function readTableSchema(string $table): string {
       global $DB;

       $result = $DB->doQuery('SHOW CREATE TABLE ' . $DB->quoteName($table));
       $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
      if (!is_array($row) || !is_string($row['Create Table'] ?? null)) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf('Unable to read the structure of table "%s".', $table));
      }

       // Largeur d'affichage des entiers (« int(10) unsigned » chez MariaDB) retirée : sans effet sur
       // les données, elle fait signaler à tort une clé signée par les contrôles de requêtes du cœur.
       return (string) preg_replace('/\b((?:tiny|small|medium|big)?int)\(\d+\)/i', '$1', $row['Create Table']);
   }
}
