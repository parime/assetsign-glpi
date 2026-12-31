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

use Config;
use Document;
use Document_Item;
use GLPIKey;
use Plugin;
use Profile;
use ProfileRight;

/**
 * Restauration d'une sauvegarde du composant « Sauvegarde » (#37), lancée en console seulement.
 *
 * plan() est la simulation : fichier vérifié (signature, plugin, tables déclarées, structure qui
 * ne crée que la table attendue) et ce qui serait remplacé, sans rien écrire. restore() refait la
 * même vérification, sauvegarde l'état actuel (« pre-restore »), puis remet les tables, les
 * réglages (par Config du cœur) et les droits (par ProfileRight). Données plus anciennes que le
 * code : le plugin repasse « à mettre à jour » et GLPI rejoue la migration.
 *
 * AssetSign (#511) : toutes les tables déclarées sont retirées (enfants d'abord, clés étrangères)
 * avant d'être recréées dans l'ordre du fichier (parents d'abord) ; les liens de documents sont
 * remis par Document_Item du cœur, seulement vers un document encore présent et sans doublon. La
 * restauration ne supprime ni ne modifie jamais un document ni un lien de document. La simulation
 * compte les documents cités par la sauvegarde qui n'existent plus dans GLPI.
 */
final class BackupRestore
{
   private const UNEXPECTED_TABLE = 'Unexpected table "%s" in the backup.';

   public function __construct(private readonly Backup $backup) {
   }

    /**
     * Simulation : vérifie le fichier et décrit ce que la restauration remplacerait, sans rien écrire.
     *
     * @return array{
     *     header: array<string, mixed>,
     *     state: string,
     *     tables: array<string, array{backup: int, current: int}>,
     *     config: int,
     *     rights: int,
     *     document_links: int,
     *     documents: int,
     *     missing_documents: int,
     * }
     */
   public function plan(string $name): array {
       global $DB;

       $path = $this->backup->path($name);
       $header = BackupFile::verify($path, $this->backup->signingKey());
      if (($header['plugin'] ?? null) !== $this->backup->pluginKey) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException('This backup belongs to another plugin.');
      }

       $tables = [];
      foreach ($this->backup->tables as $table) {
          $current = $DB->tableExists($table, false) ? countElementsInTable($table) : 0;
          $tables[$table] = ['backup' => 0, 'current' => $current];
      }
       $counts = ['config' => 0, 'right' => 0, 'doclink' => 0];
       $documents = [];
      foreach (BackupFile::records($path) as $record) {
          $type = $record['type'] ?? null;
          $table = (string) ($record['table'] ?? '');
         if ($type === 'table' || $type === 'row') {
            if (!isset($tables[$table])) {
               throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf(self::UNEXPECTED_TABLE, $table));
            }
            if ($type === 'row') {
                $tables[$table]['backup']++;
               foreach ((array) ($record['values'] ?? []) as $column => $value) {
                  if (self::isDocumentColumn((string) $column) && is_numeric($value) && (int) $value > 0) {
                       $documents[(int) $value] = true;
                  }
               }
            } else if (!Backup::isCreateTableStatement((string) ($record['create'] ?? ''), $table)) {
                throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf(self::UNEXPECTED_TABLE, $table));
            }
         } else if (isset($counts[$type])) {
             $counts[$type]++;
            if ($type === 'doclink') {
                $documents[(int) ($record['documents_id'] ?? 0)] = true;
            }
         } else {
             throw new \GlpiPlugin\Assetsign\Install\BackupException('Unknown record in the backup file.');
         }
      }

       return [
           'header' => $header,
           'state'  => Backup::stateAfterRestore($header, $this->backup->version),
           'tables' => $tables,
           'config' => $counts['config'],
           'rights' => $counts['right'],
           'document_links'    => $counts['doclink'],
           'documents'         => count($documents),
           'missing_documents' => $this->countMissingDocuments(array_keys($documents)),
       ];
   }

    /**
     * Refus des données écrites par une version plus récente que le code installé.
     *
     * @param array<string, mixed> $plan résultat de plan()
     */
   public function checkVersion(array $plan): void {
      if (($plan['state'] ?? null) === Backup::STATE_REFUSE) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf(
              'This backup was made by version %s, newer than the installed code (%s).',
              (string) ($plan['header']['version'] ?? ''),
              $this->backup->version,
          ));
      }
   }

    /**
     * Restaure une sauvegarde après l'avoir vérifiée ; renvoie la simulation et le nom de la
     * sauvegarde de l'état remplacé.
     *
     * @return array{plan: array<string, mixed>, safety: string|null}
     */
   public function restore(string $name): array {
       global $DB;

       $plan = $this->plan($name);
       $this->checkVersion($plan);
       $plugin = new Plugin();
      if (!$plugin->getFromDBbyDir($this->backup->pluginKey)
           || in_array((int) $plugin->fields['state'], [Plugin::ANEW, Plugin::NOTINSTALLED], true)
       ) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException('Install the plugin before restoring its data.');
      }
       $safety = $this->backup->hasData() ? $this->backup->create(Backup::REASON_PRE_RESTORE) : null;

       // Toutes les tables déclarées retirées d'abord, enfants avant parents (clés étrangères) : le
       // fichier les recrée ensuite parents d'abord. L'état remplacé est dans $safety.
      foreach (array_reverse($this->backup->tables) as $table) {
          $DB->dropTable($table, true);
      }
       $DB->clearSchemaCache();

       $restored = [];
       $config = [];
       $rights = [];
      foreach (BackupFile::records($this->backup->path($name)) as $record) {
          $table = (string) ($record['table'] ?? '');
         switch ($record['type']) {
            case 'table':
               $this->recreateTable($table, (string) $record['create']);
               $restored[$table] = array_flip(array_keys($DB->listFields($table, false)));
                 break;
            case 'row':
                $values = array_map(BackupFile::decodeValue(...), (array) $record['values']);
                $DB->insert($table, array_intersect_key($values, $restored[$table] ?? []));
                 break;
            case 'config':
                $config[(string) $record['context']][(string) $record['name']] = $record['value'];
                 break;
            case 'doclink':
                $this->restoreDocumentLink($record);
                 break;
            default:
                $rights[(string) ($record['name'] ?? '')] = true;
                $this->restoreRight($record);
         }
      }
       // Tables déclarées absentes de la sauvegarde (ajoutées par une version plus récente) :
       // retirées, la migration les recrée.
      foreach (array_diff($this->backup->tables, array_keys($restored)) as $table) {
          $DB->dropTable($table, true);
      }
       $this->restoreConfig($config);

      if ($plan['state'] === Backup::STATE_UPDATE) {
          // Même règle pour les droits ajoutés depuis : la migration les recrée d'après ceux restaurés.
          ProfileRight::deleteProfileRights(array_values(array_diff($this->backup->rights, array_keys($rights))));
          $plugin->update(['id' => $plugin->getID(), 'state' => Plugin::NOTUPDATED]);
      }

       return ['plan' => $plan, 'safety' => $safety];
   }

    /**
     * Réglages remis par la classe Config du cœur (historique tenu) : une valeur chiffrée est
     * déchiffrée en mémoire seulement, Config::setConfigurationValues() la chiffre à nouveau.
     *
     * @param array<string, array<string, mixed>> $config
     */
   private function restoreConfig(array $config): void {
       $glpikey = new GLPIKey();
      foreach ($this->backup->configContexts as $context) {
          $values = [];
         foreach ($config[$context] ?? [] as $name => $value) {
            $value = (string) BackupFile::decodeValue($value);
            $values[$name] = $glpikey->isConfigSecured($context, $name)
                ? (string) $glpikey->decrypt($value)
                : $value;
         }
          $obsolete = array_diff(array_keys(Config::getConfigurationValues($context)), array_keys($values));
         if ($obsolete !== []) {
             Config::deleteConfigurationValues($context, array_values($obsolete));
         }
         if ($values !== []) {
             Config::setConfigurationValues($context, $values);
         }
      }
   }

    /**
     * Colonne qui désigne un document GLPI : documents_id, logo_documents_id, document_id,
     * document_id_signed (PDF signé d'une fiche), document_id_unsigned...
     */
   public static function isDocumentColumn(string $column): bool {
       return preg_match('/(^|_)documents?_id(_|$)/', $column) === 1;
   }

    /**
     * Documents cités par la sauvegarde qui n'existent plus dans GLPI (supprimés depuis) : la
     * sauvegarde ne les contient pas, elle ne peut pas les rendre.
     *
     * @param list<int> $ids
     */
   private function countMissingDocuments(array $ids): int {
       $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
       $found = 0;
      foreach (array_chunk($ids, 500) as $chunk) {
          $found += countElementsInTable(Document::getTable(), ['id' => $chunk]);
      }

       return count($ids) - $found;
   }

    /**
     * Lien entre un objet du plugin et un document, remis par la classe du cœur : seulement pour un
     * objet du plugin, vers un document encore présent, et s'il n'existe pas déjà.
     *
     * @param array<string, mixed> $record
     */
   private function restoreDocumentLink(array $record): void {
       $prefix = $this->backup->documentLinkPrefix;
       $itemtype = (string) ($record['itemtype'] ?? '');
       $link = [
           'documents_id' => (int) ($record['documents_id'] ?? 0),
           'itemtype'     => $itemtype,
           'items_id'     => (int) ($record['items_id'] ?? 0),
       ];
       if ($prefix === null
           || !str_starts_with($itemtype, $prefix)
           || !class_exists($itemtype)
           || $link['documents_id'] <= 0
           || $link['items_id'] <= 0
           || countElementsInTable(Document::getTable(), ['id' => $link['documents_id']]) === 0
           || countElementsInTable(Document_Item::getTable(), $link) > 0
       ) {
           return;
       }
       $users = (int) ($record['users_id'] ?? 0);
       $created = $record['date_creation'] ?? null;
       (new Document_Item())->add($link + [
           'users_id' => $users,
           'date_creation' => is_string($created) ? $created : null,
           '_disablenotif' => true,
       ]);
   }

    /**
     * Droit d'un profil remis par la classe du cœur, pour un droit du plugin et un profil existant.
     *
     * @param array<string, mixed> $record
     */
   private function restoreRight(array $record): void {
       $profileId = (int) ($record['profiles_id'] ?? 0);
       $name = (string) ($record['name'] ?? '');
      if (in_array($name, $this->backup->rights, true)
           && countElementsInTable(Profile::getTable(), ['id' => $profileId]) > 0
       ) {
          ProfileRight::updateProfileRights($profileId, [$name => (int) ($record['rights'] ?? 0)]);
      }
   }

    /** Table supprimée puis recréée depuis la structure sauvegardée (vérifiée par plan()). */
   private function recreateTable(string $table, string $create): void {
       global $DB;

      if (!in_array($table, $this->backup->tables, true) || !Backup::isCreateTableStatement($create, $table)) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf(self::UNEXPECTED_TABLE, $table));
      }
       $DB->dropTable($table, true);
      if ($DB->doQuery($create) === false) {
          throw new \GlpiPlugin\Assetsign\Install\BackupException(sprintf('Unable to recreate table "%s".', $table));
      }
       $DB->clearSchemaCache();
   }
}
