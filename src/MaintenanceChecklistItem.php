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

namespace GlpiPlugin\Assetsign;

use CommonDropdown;
use Migration;

/**
 * Catalogue des points de controle proposes sur une fiche de maintenance
 * (nettoyage, mise a jour, controle batterie...). Dropdown standard GLPI,
 * meme motif qu'Accessory.php : ajout/suppression/reordonnancement par
 * l'administrateur sans toucher au code (Configuration > Intitulés).
 *
 * Chaque point definit aussi son propre type de saisie (case a cocher /
 * texte libre / menu deroulant a options libres) : c'est l'administrateur,
 * pas le code, qui decide comment un point donne doit etre renseigne.
 */
class MaintenanceChecklistItem extends CommonDropdown
{
   public const TYPE_CHECKBOX = 0;
   public const TYPE_TEXT     = 1;
   public const TYPE_SELECT   = 2;

    // Issue #223 : un point de controle sert a la maintenance, a la preparation d'un poste
    // (masterisation) ou aux deux. Colonne `checklist_usage` : USAGE est un mot reserve MySQL.
   public const USAGE_MAINTENANCE = 0;
   public const USAGE_PREPARATION = 1;
   public const USAGE_BOTH        = 2;

    /** @return array<int, string> */
   public static function getUsageLabels(): array {
       return [
           self::USAGE_MAINTENANCE => __('Maintenance', 'assetsign'),
           self::USAGE_PREPARATION => __('Préparation de poste', 'assetsign'),
           self::USAGE_BOTH        => __('Maintenance et préparation de poste', 'assetsign'),
       ];
   }

   public static function getTypeName($nb = 0): string {
       return _n('Point de contrôle de maintenance', 'Points de contrôle de maintenance', $nb, 'assetsign');
   }

    /**
     * Issue #451 : points proposés à l'installation, enregistrés en français, qui servent de clé
     * stable de traduction. Valeur en base => libellé dans la langue de la session.
     *
     * @return array<string, string>
     */
   public static function getDefaultLabels(): array {
       return [
           'Nettoyage physique'                  => __('Nettoyage physique', 'assetsign'),
           'Mise à jour des pilotes'             => __('Mise à jour des pilotes', 'assetsign'),
           'Mise à jour du système'              => __('Mise à jour du système', 'assetsign'),
           'Contrôle de la batterie'             => __('Contrôle de la batterie', 'assetsign'),
           'Contrôle antivirus'                  => __('Contrôle antivirus', 'assetsign'),
           'Vérification des ports/connectiques' => __('Vérification des ports/connectiques', 'assetsign'),
           'Mise à jour du BIOS'                 => __('Mise à jour du BIOS', 'assetsign'),
           'Système et applications à jour'      => __('Système et applications à jour', 'assetsign'),
           'Antivirus installé et actif'         => __('Antivirus installé et actif', 'assetsign'),
           'Étiquette d\'inventaire posée'       => __('Étiquette d\'inventaire posée', 'assetsign'),
           'Nettoyage de l\'écran et du clavier' => __('Nettoyage de l\'écran et du clavier', 'assetsign'),
       ];
   }

    /**
     * Issue #451 : libellé affiché d'un point de contrôle. Les points proposés à l'installation
     * sont traduits ; un point créé ou renommé par un administrateur est rendu tel quel.
     */
   public static function displayName(string $name): string {
       return self::getDefaultLabels()[$name] ?? $name;
   }

    /**
     * Issue #330 : intitulé natif, rangé dans Configuration > Intitulés (secteur 'config', comme
     * tout CommonDropdown) et non plus dans le menu Outils du plugin.
     */
   public static function getSectorizedDetails(): array {
       return ['config', \CommonDropdown::class, self::class];
   }

    /** @return array<int, string> Libelles des types de saisie disponibles, par constante TYPE_*. */
   public static function getInputTypeLabels(): array {
       return [
           self::TYPE_CHECKBOX => __('Case à cocher', 'assetsign'),
           self::TYPE_TEXT     => __('Texte libre', 'assetsign'),
           self::TYPE_SELECT   => __('Menu déroulant', 'assetsign'),
       ];
   }

    /** @return string[] Options du menu deroulant (une par ligne dans le champ 'options'), sans lignes vides. */
   public static function parseOptions(string $raw): array {
       $lines = array_map('trim', explode("\n", str_replace("\r", '', $raw)));
       return array_values(array_filter($lines, static fn ($line) => $line !== ''));
   }

    // Champs 'type' et 'options' places volontairement en dehors des types
    // reconnus nativement par templates/dropdown_form.html.twig (text,
    // dropdownValue, bool...) : cela fait tomber leur rendu sur l'unique
    // point d'extension prevu par le cœur GLPI pour un champ totalement
    // personnalise, displaySpecificTypeField() ci-dessous (meme mecanisme
    // que CommonDevice::displaySpecificTypeField() dans le cœur).
   public function getAdditionalFields(): array {
       return [
           [
               'name'  => 'type',
               'label' => __('Type de saisie', 'assetsign'),
               'type'  => 'assetsign_checklist_type',
           ],
           [
               'name'  => 'options',
               'label' => __('Options du menu déroulant (une par ligne)', 'assetsign'),
               'type'  => 'assetsign_checklist_options',
           ],
           [
               'name'  => 'checklist_usage',
               'label' => __('Utilisé pour', 'assetsign'),
               'type'  => 'assetsign_checklist_usage',
           ],
           [
               'name'  => 'is_mandatory',
               'label' => __('Obligatoire', 'assetsign'),
               'type'  => 'bool',
           ],
       ];
   }

   public function displaySpecificTypeField($ID, $field = [], array $options = []) {
      switch ($field['type'] ?? '') {
         case 'assetsign_checklist_type':
            \Dropdown::showFromArray('type', self::getInputTypeLabels(), [
                'value' => (int) ($this->fields['type'] ?? self::TYPE_CHECKBOX),
            ]);
              break;

         case 'assetsign_checklist_usage':
            \Dropdown::showFromArray('checklist_usage', self::getUsageLabels(), [
                'value' => (int) ($this->fields['checklist_usage'] ?? self::USAGE_MAINTENANCE),
            ]);
              break;

         case 'assetsign_checklist_options':
             \Glpi\Application\View\TemplateRenderer::getInstance()->display('@assetsign/components/checklist_options_field.html.twig', [
                 'options' => (string) ($this->fields['options'] ?? ''),
             ]);
              break;
      }
   }

   public static function install(Migration $migration): void {
       global $DB;
       $table = self::getTable();

      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 0,
                `name` varchar(255) NOT NULL DEFAULT '',
                `comment` text,
                `is_active` tinyint NOT NULL DEFAULT 1,
                `type` tinyint NOT NULL DEFAULT 0,
                `options` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

         foreach ([
              'Nettoyage physique',
              'Mise à jour des pilotes',
              'Mise à jour du système',
              'Contrôle de la batterie',
              'Contrôle antivirus',
              'Vérification des ports/connectiques',
          ] as $name) {
            $DB->insert($table, [
              'entities_id'   => 0,
              'is_recursive'  => 1,
              'name'          => $name,
              'is_active'     => 1,
              'type'          => self::TYPE_CHECKBOX,
              'date_creation' => date('Y-m-d H:i:s'),
             ]);
         }
      }

       // Installation existante (mise a jour) : le type 'integer' (et non
       // 'tinyint' brut) est necessaire pour que Migration::addField() pose
       // vraiment un DEFAULT 0/NOT NULL : piege deja rencontre ailleurs dans
       // ce plugin (cf. TROUBLESHOOTING.md).
      if (!$DB->fieldExists($table, 'type')) {
          $migration->addField($table, 'type', 'integer', ['value' => self::TYPE_CHECKBOX]);
      }
      if (!$DB->fieldExists($table, 'options')) {
          $migration->addField($table, 'options', 'text');
      }
      if (!$DB->fieldExists($table, 'checklist_usage')) {
          $migration->addField($table, 'checklist_usage', 'integer', ['value' => self::USAGE_MAINTENANCE]);
      }
      if (!$DB->fieldExists($table, 'is_mandatory')) {
          $migration->addField($table, 'is_mandatory', 'bool', ['value' => 0]);
      }
       $migration->migrationOneTable($table);

       // Issue #223 : points de preparation de poste proposes une seule fois (obligatoires,
       // modifiables ensuite dans Configuration > Intitules).
      if (countElementsInTable($table, ['checklist_usage' => self::USAGE_PREPARATION]) === 0) {
         foreach ([
              'Mise à jour du BIOS',
              'Système et applications à jour',
              'Antivirus installé et actif',
              'Étiquette d\'inventaire posée',
              'Nettoyage de l\'écran et du clavier',
          ] as $name) {
            $DB->insert($table, [
              'entities_id'     => 0,
              'is_recursive'    => 1,
              'name'            => $name,
              'is_active'       => 1,
              'type'            => self::TYPE_CHECKBOX,
              'checklist_usage' => self::USAGE_PREPARATION,
              'is_mandatory'    => 1,
              'date_creation'   => date('Y-m-d H:i:s'),
             ]);
         }
      }
   }
}
