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
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Retour arrière : restaure la copie prise avant la dernière migration, simulation sans --apply :
 * php bin/console plugins:assetsign:backup:rollback [--apply]
 */
final class BackupRollbackCommand extends AbstractBackupCommand
{
   protected function configure(): void {
       parent::configure();
       $this->setName('plugins:assetsign:backup:rollback');
       $this->setDescription(
           __('Restaurer la copie prise avant la dernière mise à jour (simulation sans --apply)', 'assetsign'),
       );
       $this->addApplyOption();
   }

   protected function execute(InputInterface $input, OutputInterface $output): int {
       $name = $this->backup()->latestPreUpdate();
      if ($name === null) {
          $output->writeln(
              '<error>' . __('Aucune copie prise avant une mise à jour.', 'assetsign') . '</error>',
          );

          return Command::FAILURE;
      }

       return $this->restore($name, (bool) $input->getOption('apply'));
   }
}
