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

namespace GlpiPlugin\Assetsign\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Liste des sauvegardes : php bin/console plugins:assetsign:backup:list */
final class BackupListCommand extends AbstractBackupCommand
{
   protected function configure(): void {
       parent::configure();
       $this->setName('plugins:assetsign:backup:list');
       $this->setDescription(__('Lister les sauvegardes des données du plugin', 'assetsign'));
   }

   protected function execute(InputInterface $input, OutputInterface $output): int {
       $backups = $this->backup()->list();
       $output->writeln(sprintf(
           __('Dossier des sauvegardes : %s', 'assetsign'),
           self::escape($this->backup()->directory),
       ));
      if ($backups === []) {
          $output->writeln(__('Aucune sauvegarde pour l\'instant.', 'assetsign'));

          return Command::SUCCESS;
      }
       $table = new Table($output);
       $table->setHeaders([__('File'), __('Version'), __('Date'), __('Size'), __('Contenu', 'assetsign')]);
      foreach ($backups as $backup) {
          $table->addRow([
              self::escape($backup['name']),
              self::escape($backup['version']),
              self::escape($backup['created']),
              (string) $backup['size'],
              $backup['document_links']
                  ? __('Tables, réglages, droits et liens de documents (sans les fichiers)', 'assetsign')
                  : __('Tables, réglages et droits (sans les documents)', 'assetsign'),
          ]);
      }
       $table->render();
       $this->documentsNote();

       return Command::SUCCESS;
   }
}
