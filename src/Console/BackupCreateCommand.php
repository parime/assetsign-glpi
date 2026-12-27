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

use GlpiPlugin\Assetsign\Install\Backup;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Sauvegarde à la demande : php bin/console plugins:assetsign:backup:create */
final class BackupCreateCommand extends AbstractBackupCommand
{
   protected function configure(): void {
       parent::configure();
       $this->setName('plugins:assetsign:backup:create');
       $this->setDescription(__('Sauvegarder les données du plugin', 'assetsign'));
   }

   protected function execute(InputInterface $input, OutputInterface $output): int {
      try {
          $name = $this->backup()->create(Backup::REASON_MANUAL);
      } catch (\GlpiPlugin\Assetsign\Install\BackupException $e) {
          $this->error(__('Échec de la sauvegarde : %s', 'assetsign'), $e);

          return Command::FAILURE;
      }
       $output->writeln('<info>' . sprintf(
           __('Sauvegarde écrite : %s', 'assetsign'),
           self::escape($this->backup()->directory . '/' . $name),
       ) . '</info>');
       $this->documentsNote();

       return Command::SUCCESS;
   }
}
