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

use Migration;

/**
 * Gabarit de contrat / charte, editable dans Configuration > Intitulés seulement (issue #606).
 * Le contenu est du HTML brut insere tel quel dans le PDF (balise Twig |raw).
 */
class Template extends Compat\Base\TemplateBase
{
   public const RIGHTNAME = Profile::RIGHT_TEMPLATE;

   /** Issue #607 : colonnes « Entité » et « Sous-entités » de la liste (numéros du cœur de GLPI). */
   private const ENTITY_COLUMNS = [80, 86];

   /** Issue #607 : réglage interne, colonnes d'entité déjà ajoutées aux listes existantes. */
   public const ENTITY_COLUMNS_KEY = 'templates_entity_columns';

    /**
     * Texte pre-rempli propose a l'administrateur pour un NOUVEAU gabarit : pas
     * seulement pour le gabarit seme automatiquement a l'installation (cf.
     * install()). Sans cela, un administrateur qui cree son propre gabarit
     * partait d'un champ entierement vide, avec un risque reel de fiche de
     * remise/restitution sans aucune condition generale ni charte affichee au
     * beneficiaire : constate en conditions reelles. Le texte reste entierement
     * modifiable (ou effaçable) via le formulaire, ce n'est qu'une valeur de
     * depart. Chaque type porte son propre texte par defaut (cf.
     * Workflow\WorkflowTypeInterface::getDefaultTemplateContent()).
     */
   public static function getDefaultContentFor(int $type): array {
       return Workflow\WorkflowTypeRegistry::get($type)->getDefaultTemplateContent();
   }

   public static function getTypeName($nb = 0): string {
       return _n('Gabarit d\'attribution', 'Gabarits d\'attribution', $nb, 'assetsign');
   }

    /**
     * Issue #330 : intitulé natif, rangé dans Configuration > Intitulés (secteur 'config', comme
     * tout CommonDropdown) et non plus dans le menu Outils du plugin.
     */
   public static function getSectorizedDetails(): array {
       return ['config', \CommonDropdown::class, self::class];
   }

    // rawSearchOptions() (pas getSearchOptions(), `final` dans CommonDBTM) :
    // meme correctif que Assetsign::rawSearchOptions(), meme cause, meme
    // symptome (liste "Gabarits de remise" sans colonnes ni en-tetes).
   public function rawSearchOptions(): array {
       return [
           ['id' => 'common', 'name' => self::getTypeName(1)],
           ['id' => 1, 'table' => self::getTable(), 'field' => 'name', 'name' => __('Name'), 'datatype' => 'itemlink'],
           ['id' => 2, 'table' => self::getTable(), 'field' => 'type', 'name' => __('Type d\'attribution', 'assetsign'), 'datatype' => 'specific'],
           ['id' => 3, 'table' => self::getTable(), 'field' => 'is_default', 'name' => __('Par défaut', 'assetsign'), 'datatype' => 'bool'],
           ['id' => 4, 'table' => self::getTable(), 'field' => 'is_active', 'name' => __('Active'), 'datatype' => 'bool'],
           // Issue #607 : mêmes numéros, libellés et règles que les intitulés du cœur (CommonDropdown).
           [
               'id'            => 80,
               'table'         => 'glpi_entities',
               'field'         => 'completename',
               'name'          => \Entity::getTypeName(1),
               'datatype'      => 'dropdown',
               'massiveaction' => false,
           ],
           [
               'id'            => 86,
               'table'         => self::getTable(),
               'field'         => 'is_recursive',
               'name'          => __('Child entities'),
               'datatype'      => 'bool',
               'massiveaction' => false,
           ],
       ];
   }

   public static function getSpecificValueToDisplay($field, $values, array $options = []) {
      if (!is_array($values)) {
          $values = [$field => $values];
      }
      if ($field === 'type') {
          return Assetsign::getTypes()[$values['type']] ?? $values['type'];
      }
       return parent::getSpecificValueToDisplay($field, $values, $options);
   }

   public function showForm($ID, array $options = []): bool {
       $this->initForm($ID, $options);

       // Pour un NOUVEAU gabarit (pas encore en base), pre-selectionne le type
       // passe en parametre (?type=N) : a defaut,
       // TYPE_HANDOVER (premiere option du select).
       $newTemplateType = (int) ($_GET['type'] ?? $options['type'] ?? Assetsign::TYPE_HANDOVER);
       $isNew = $this->isNewID($ID);
       $source = null;
      if ($isNew) {
          // Issue #606 : « Dupliquer » ouvre un nouveau gabarit prérempli ; rien n'est écrit avant « Créer ».
          $source = $this->fillFromCopy((int) ($_GET['copy'] ?? $options['copy'] ?? 0));
          $newTemplateType = $source !== null ? (int) $source->fields['type'] : $newTemplateType;
          $this->fields['type'] = $newTemplateType;
      }

       // Pre-remplit avec un texte par defaut raisonnable plutot que de laisser
       // les champs vides : cf. getDefaultContentFor().
       $defaultContent = $isNew && $source === null
           ? self::getDefaultContentFor($newTemplateType)
           : ['content' => $this->fields['content'] ?? '', 'charter_content' => $this->fields['charter_content'] ?? ''];
      if ($isNew && $source === null) {
          // Issue #622 : un nouveau gabarit prend une charte de la liste, sans texte propre.
          $defaultContent['charter_content'] = '';
      }
       $charter = $this->getCharter();

       // Apercu initial (avant toute interaction JS, cf. live-preview.js) : reprend
       // exactement ce que le formulaire affiche par defaut, pour un nouveau
       // gabarit comme pour un existant.
       $previewType = $isNew ? $newTemplateType : (int) $this->fields['type'];
       $previewHtml = (new Pdf\HandoverPdfBuilder())->renderPreview((int) ($this->fields['entities_id'] ?? 0), $previewType, [
           'content'         => $defaultContent['content'],
           'charter_content' => $defaultContent['charter_content'],
           'charter'         => $charter,
           'include_content' => $isNew && $source === null ? true : (bool) $this->fields['include_content'],
           'include_charter' => $isNew && $source === null ? true : (bool) $this->fields['include_charter'],
       ]);

       \Glpi\Application\View\TemplateRenderer::getInstance()->display('@assetsign/template_form.html.twig', [
           'item'            => $this,
           'types'           => Assetsign::getTypes(),
           'csrf_token'      => \Session::getNewCSRFToken(),
           // Jeton DEDIE a l'apercu en direct, independant de celui du
           // formulaire lui-meme: cf. commentaire de Config::showConfigForm().
           // `true` (standalone) est OBLIGATOIRE ici : sans lui,
           // getNewCSRFToken() renvoie le meme jeton que l'appel precedent
           // (variable globale $CURRENTCSRFTOKEN du coeur GLPI), pas un jeton
           // independant.
           'preview_csrf_token' => \Session::getNewCSRFToken(true),
           'default_content' => $defaultContent,
           'charters'        => $this->charterChoices($charter),
           'charter_missing' => (int) ($this->fields['plugin_assetsign_charters_id'] ?? 0) > 0
               && ($charter === null || !$charter->isConfigured((int) $this->fields['entities_id'])),
           'charters_url'    => Charter::canView() ? Charter::getSearchURL() : '',
           'variables'       => self::getVariables((int) ($this->fields['entities_id'] ?? 0)),
           'preview_html'    => $previewHtml,
           'is_new'          => $isNew,
           'is_copy'         => $source !== null,
           'can_save'        => $isNew || $this->can((int) $ID, UPDATE),
           'can_purge'       => !$isNew && $this->can((int) $ID, PURGE),
           'list_url'        => self::getSearchURL(),
           'copy_url'        => !$isNew && self::canCreate() ? self::getFormURL() . '?copy=' . (int) $ID : '',
           // Issue #607 : dernier gabarit par défaut de sa catégorie à l'entité racine.
           'is_last_default' => !$isNew && $this->isLastRootDefault(),
           'intervention_type' => Assetsign::TYPE_INTERVENTION,
           'handover_type'   => Assetsign::TYPE_HANDOVER,
           'multi_entities'  => \Session::isMultiEntitiesMode(),
           'entity_name'     => \Dropdown::getDropdownName('glpi_entities', (int) $this->fields['entities_id']),
           'entity_dropdown_safe_html' => $isNew ? \Entity::dropdown([
               'name'    => 'entities_id',
               'value'   => (int) $this->fields['entities_id'],
               'entity'  => $_SESSION['glpiactiveentities'] ?? [],
               'rand'    => 606,
               'display' => false,
           ]) : '',
       ]);

       return true;
   }

    /**
     * Issue #606 : reprend dans ce nouveau gabarit le contenu d'un gabarit lisible par l'utilisateur
     * (jamais son statut par défaut). null si rien n'est à copier.
     */
   private function fillFromCopy(int $sourceId): ?self {
       $source = new self();
      if ($sourceId <= 0 || !$source->can($sourceId, READ)) {
          return null;
      }
       $copied = [
           'type', 'content', 'charter_content', 'plugin_assetsign_charters_id', 'include_content', 'include_charter',
           'doc_code', 'doc_revision', 'doc_revision_date', 'is_recursive',
       ];
       foreach ($copied as $field) {
          $this->fields[$field] = $source->fields[$field];
       }
       $this->fields['name'] = sprintf(__('%s (copy)'), $source->fields['name']);
       $this->fields['is_default'] = 0;
       $this->fields['is_active'] = 1;

       return $source;
   }

   public function prepareInputForAdd($input) {
      if ((int) ($input['entities_id'] ?? 0) === 0) {
          // Issue #607 : un gabarit de l'entité racine sert à toutes les entités (getDefaultFor()).
          $input['is_recursive'] = 1;
      }
      if (!$this->checkCharterChoice($input, (int) ($input['entities_id'] ?? 0))) {
          return false;
      }
       return self::normalizeDocControlInput($input);
   }

   public function prepareInputForUpdate($input) {
       $next = $input + $this->fields;
      if ($this->isLastRootDefault() && !self::isRootDefault($next, (int) $this->fields['type'])) {
          $this->explainLastDefault();
          return false;
      }
      if (!$this->checkCharterChoice($input, (int) $next['entities_id'])) {
          return false;
      }
      if ((int) $next['entities_id'] === 0 && array_key_exists('is_recursive', $input)) {
          $input['is_recursive'] = 1;
      }
       return self::normalizeDocControlInput($input);
   }

    /**
     * Issue #607 : appelée par CommonDBTM::delete() quelle que soit l'origine (formulaire, action
     * massive, API). La désinstallation retire la table sans passer ici, et la purge d'une entité ne
     * peut pas viser l'entité racine : les deux restent possibles.
     */
   public function pre_deleteItem(): bool {
      if ($this->isLastRootDefault()) {
          $this->explainLastDefault();
          return false;
      }
       return true;
   }

   public function post_addItem(): void {
       $this->replaceOtherDefaults();
       parent::post_addItem();
   }

   public function post_updateItem($history = true): void {
      if (array_intersect(['is_default', 'is_active', 'type'], $this->updates) !== []) {
          $this->replaceOtherDefaults();
      }
       parent::post_updateItem($history);
   }

    /**
     * Gabarit par défaut utilisable de l'entité racine, pour cette catégorie.
     *
     * @param array<string, mixed> $fields
     */
   private static function isRootDefault(array $fields, int $type): bool {
       return (int) $fields['entities_id'] === 0
           && (int) $fields['type'] === $type
           && !empty($fields['is_default'])
           && !empty($fields['is_active']);
   }

    /**
     * Issue #607 : ce gabarit est-il le seul gabarit par défaut (actif) de sa catégorie à l'entité
     * racine ? Sans lui, les fiches de cette catégorie n'auraient plus aucun texte.
     */
   public function isLastRootDefault(): bool {
       $type = (int) ($this->fields['type'] ?? -1);
      if (!isset(Assetsign::getTypes()[$type]) || !self::isRootDefault($this->fields, $type)) {
          return false;
      }

       return countElementsInTable(self::getTable(), [
           'type'        => $type,
           'entities_id' => 0,
           'is_default'  => 1,
           'is_active'   => 1,
           'NOT'         => ['id' => (int) $this->fields['id']],
       ]) === 0;
   }

   private function explainLastDefault(): void {
       \Session::addMessageAfterRedirect(htmlescape(sprintf(
           __('Le gabarit « %1$s » est le seul gabarit par défaut du type « %2$s » à l\'entité racine : il ne peut pas être supprimé, désactivé, déplacé ni perdre son statut par défaut. Choisissez d\'abord un autre gabarit par défaut pour ce type.', 'assetsign'),
           (string) $this->fields['name'],
           (string) Assetsign::getTypes()[(int) $this->fields['type']],
       )), false, ERROR);
   }

    /**
     * Un seul gabarit par défaut par catégorie et par entité : le dernier choisi remplace le
     * précédent, dans la limite des droits de l'utilisateur sur celui-ci.
     */
   private function replaceOtherDefaults(): void {
       global $DB;

      if (empty($this->fields['is_default']) || empty($this->fields['is_active'])) {
          return;
      }
       $others = $DB->request([
           'SELECT' => ['id', 'name'],
           'FROM'   => self::getTable(),
           'WHERE'  => [
               'type'        => (int) $this->fields['type'],
               'entities_id' => (int) $this->fields['entities_id'],
               'is_default'  => 1,
               'NOT'         => ['id' => (int) $this->fields['id']],
           ],
       ]);
      foreach ($others as $row) {
          $other = new self();
         if ($other->can((int) $row['id'], UPDATE) && $other->update(['id' => (int) $row['id'], 'is_default' => 0])) {
             \Session::addMessageAfterRedirect(htmlescape(sprintf(
                 __('Le gabarit « %s » n\'est plus le gabarit par défaut de ce type.', 'assetsign'),
                 (string) $row['name'],
             )), false, INFO);
         }
      }
   }

    /** Issue #622 : charte choisie dans la liste, null si le gabarit garde son texte propre. */
   public function getCharter(): ?Charter {
       $charter = new Charter();
       $id = (int) ($this->fields['plugin_assetsign_charters_id'] ?? 0);
       return $id > 0 && $charter->getFromDB($id) ? $charter : null;
   }

    /**
     * Issue #622 : chartes actives, avec un contenu, qui concernent l'entité et que l'utilisateur peut lire.
     *
     * @return array<int, Charter>
     */
   public static function selectableCharters(int $entitiesId): array {
       $charters = [];
      foreach (Charter::forEntity($entitiesId) as $charter) {
         if ($charter->can($charter->getID(), READ) && $charter->isConfigured($entitiesId)) {
             $charters[$charter->getID()] = $charter;
         }
      }
       return $charters;
   }

    /**
     * Choix du formulaire ; la charte déjà enregistrée y figure toujours.
     *
     * @return array<int, array{name: string, revision: string, source: string}>
     */
   private function charterChoices(?Charter $current): array {
       $charters = self::selectableCharters((int) ($this->fields['entities_id'] ?? 0));
      if ($current !== null) {
          $charters += [$current->getID() => $current];
      }
       return array_map(static fn (Charter $charter): array => [
           'name'     => (string) $charter->fields['name'],
           'revision' => (string) $charter->fields['revision'],
           'source'   => Charter::getSources()[$charter->getSource()],
       ], $charters);
   }

    /**
     * Issue #622 : une charte nouvellement choisie doit faire partie des choix de l'entité du gabarit.
     *
     * @param array<string, mixed> $input
     */
   private function checkCharterChoice(array &$input, int $entitiesId): bool {
      if (!array_key_exists('plugin_assetsign_charters_id', $input)) {
          return true;
      }
       $id = max(0, (int) $input['plugin_assetsign_charters_id']);
       $input['plugin_assetsign_charters_id'] = $id;
      if ($id === 0 || $id === (int) ($this->fields['plugin_assetsign_charters_id'] ?? 0) || isset(self::selectableCharters($entitiesId)[$id])) {
          return true;
      }
       \Session::addMessageAfterRedirect(__('Cette charte ne peut pas être choisie : elle doit être active, avoir un contenu et concerner l\'entité du gabarit.', 'assetsign'), false, ERROR);
       return false;
   }

    /**
     * Issue #622 : gabarits qui désignent une charte, par leur nom (leur nombre pour ceux que
     * l'utilisateur ne peut pas lire).
     *
     * @return list<string>
     */
   public static function namesUsingCharter(int $chartersId): array {
       global $DB;

       $names = [];
       $hidden = 0;
      foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => self::getTable(), 'WHERE' => ['plugin_assetsign_charters_id' => $chartersId], 'ORDER' => 'name']) as $row) {
         if ((new self())->can((int) $row['id'], READ)) {
             $names[] = (string) $row['name'];
         } else {
             $hidden++;
         }
      }
      if ($hidden > 0) {
          $names[] = sprintf(__('%d gabarit(s) d\'une autre entité', 'assetsign'), $hidden);
      }
       return $names;
   }

    /**
     * Issue #622 : variables proposées par le bouton de l'éditeur, avec les champs du plugin Fields retenus
     * dans la configuration de l'entité.
     *
     * @return list<array{value: string, label: string}>
     */
   public static function getVariables(int $entitiesId): array {
       $variables = [
           ['value' => '{beneficiaire}', 'label' => __('Bénéficiaire', 'assetsign')],
           ['value' => '{technicien}', 'label' => __('Technicien', 'assetsign')],
           ['value' => '{materiel}', 'label' => __('Matériel', 'assetsign')],
           ['value' => '{date}', 'label' => __('Date de la fiche', 'assetsign')],
           ['value' => '{entite}', 'label' => \Entity::getTypeName(1)],
           ['value' => '{lieu}', 'label' => __('Lieu du matériel', 'assetsign')],
           ['value' => '{lieu_beneficiaire}', 'label' => __('Lieu du bénéficiaire', 'assetsign')],
       ];
       $kept = FieldsPluginLogic::decodeContainerIds(Config::getForEntity($entitiesId)->fields['fields_containers'] ?? '[]');
       foreach (FieldsPluginValues::getContainers() as $container) {
          if (!in_array($container['id'], $kept, true)) {
             continue;
          }
          foreach ($container['fields'] as $field) {
             $variables[] = ['value' => $field['placeholder'], 'label' => $container['label'] . ' > ' . $field['label']];
          }
       }
       return $variables;
   }

    /** Liste des gabarits (Configuration > Intitulés), filtrée sur une catégorie. */
   public static function listUrlForType(int $type): string {
       return self::getSearchURL() . '?' . http_build_query([
           'criteria' => [['link' => 'AND', 'field' => 2, 'searchtype' => 'equals', 'value' => $type]],
       ]);
   }

    /**
     * Issue #606 : pour la page de configuration, le gabarit utilisé par chaque catégorie de fiche
     * dans cette entité et le lien vers la liste (vide sans le droit de l'ouvrir).
     *
     * @return array<int, array{name: string, url: string}>
     */
   public static function linksForConfig(int $entities_id): array {
       $links = [];
      foreach (array_keys(Assetsign::getTypes()) as $type) {
          $links[(int) $type] = [
              'name' => (string) (self::getDefaultFor((int) $type, $entities_id)?->fields['name'] ?? ''),
              'url'  => self::canView() ? self::listUrlForType((int) $type) : '',
          ];
      }
       return $links;
   }

    /**
     * Issue #274 : code du formulaire, revision et date de revision (en-tete de maitrise
     * documentaire). Textes coupes a la longueur du cartouche ; date vide ou invalide = aucune.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
   public static function normalizeDocControlInput(array $input): array {
      foreach (['doc_code', 'doc_revision'] as $key) {
         if (array_key_exists($key, $input)) {
             $input[$key] = mb_substr(trim((string) $input[$key]), 0, Pdf\DocumentControlHeader::MAX_LENGTH);
         }
      }
      if (array_key_exists('doc_revision_date', $input)) {
          $date = trim((string) $input['doc_revision_date']);
          $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
          $input['doc_revision_date'] = ($parsed !== false && $parsed->format('Y-m-d') === $date) ? $date : 'NULL';
      }
       return $input;
   }

    /**
     * Gabarit par défaut d'une catégorie pour une entité : le sien, sinon celui de l'entité parente
     * la plus proche qui le partage avec ses sous-entités (issue #607), sinon celui de la racine.
     */
   public static function getDefaultFor(int $type, int $entities_id): ?self {
       global $DB;

       $table = self::getTable();
       $rows = $DB->request([
           'SELECT'    => [$table . '.id'],
           'FROM'      => $table,
           'LEFT JOIN' => ['glpi_entities' => ['ON' => [$table => 'entities_id', 'glpi_entities' => 'id']]],
           'WHERE'     => [
               $table . '.type'       => $type,
               $table . '.is_default' => 1,
               $table . '.is_active'  => 1,
               'OR'                   => [
                   [$table . '.entities_id' => [$entities_id, 0]],
                   [
                       $table . '.entities_id'  => array_values(getAncestorsOf('glpi_entities', $entities_id)) ?: [0],
                       $table . '.is_recursive' => 1,
                   ],
               ],
           ],
           'ORDER'     => ['glpi_entities.level DESC', $table . '.id ASC'],
           'LIMIT'     => 1,
       ]);
      foreach ($rows as $row) {
          $template = new self();
          return $template->getFromDB((int) $row['id']) ? $template : null;
      }
       return null;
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
                `type` tinyint NOT NULL DEFAULT 0,
                `content` text,
                `charter_content` text,
                `plugin_assetsign_charters_id` int unsigned NOT NULL DEFAULT 0,
                `include_content` tinyint NOT NULL DEFAULT 1,
                `include_charter` tinyint NOT NULL DEFAULT 1,
                `doc_code` varchar(255) NOT NULL DEFAULT '',
                `doc_revision` varchar(255) NOT NULL DEFAULT '',
                `doc_revision_date` date DEFAULT NULL,
                `is_default` tinyint NOT NULL DEFAULT 0,
                `is_active` tinyint NOT NULL DEFAULT 1,
                `comment` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `type` (`type`),
                KEY `plugin_assetsign_charters_id` (`plugin_assetsign_charters_id`),
                KEY `is_default` (`is_default`),
                KEY `is_active` (`is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

          self::seedDefaultTemplate(\GlpiPlugin\Assetsign\Assetsign::TYPE_HANDOVER, 'Gabarit d\'attribution par défaut');
          self::seedDefaultTemplate(\GlpiPlugin\Assetsign\Assetsign::TYPE_RETURN, 'Gabarit de restitution par défaut');
          self::seedDefaultTemplate(\GlpiPlugin\Assetsign\Assetsign::TYPE_DON, 'Gabarit de don par défaut');
          self::seedDefaultTemplate(\GlpiPlugin\Assetsign\Assetsign::TYPE_VENTE, 'Gabarit de vente par défaut');
          self::seedDefaultTemplate(\GlpiPlugin\Assetsign\Assetsign::TYPE_DESTRUCTION, 'Gabarit de destruction par défaut');
          self::seedDefaultTemplate(\GlpiPlugin\Assetsign\Assetsign::TYPE_INTERVENTION, 'Gabarit de compte rendu d\'intervention par défaut');
      } else {
          // Montee de version : desactive les gabarits de l'ancien type "Echange"
          // (valeur 2, retiree : cf. Assetsign::TYPE_EXCHANGE) sans les supprimer,
          // pour ne pas perdre l'historique tout en les sortant de la liste active.
          $DB->update($table, ['is_active' => 0], ['type' => 2]);

         if (!$DB->fieldExists($table, 'include_content')) {
             // Valeur par defaut 1 (pas 0) sur les DEUX colonnes : sans cela, tous
             // les gabarits DEJA EN PRODUCTION verraient leurs mentions legales
             // disparaitre silencieusement du PDF des le prochain document genere
             // (cf. le commentaire equivalent sur getDefaultContentFor()).
             $migration->addField($table, 'include_content', 'bool', ['value' => 1, 'after' => 'charter_content']);
             $migration->addField($table, 'include_charter', 'bool', ['value' => 1, 'after' => 'include_content']);
             $migration->migrationOneTable($table);
         }

          // Issue #622 : charte de la liste. 0 : le gabarit garde le texte déjà saisi, rien ne change.
         if (!$DB->fieldExists($table, 'plugin_assetsign_charters_id')) {
             $migration->addField($table, 'plugin_assetsign_charters_id', 'int unsigned NOT NULL DEFAULT 0', ['after' => 'charter_content']);
             $migration->addKey($table, 'plugin_assetsign_charters_id');
             $migration->migrationOneTable($table);
         }

          // Issue #274 : code du formulaire et revision, pour l'en-tete de maitrise documentaire.
         if (!$DB->fieldExists($table, 'doc_code')) {
             $migration->addField($table, 'doc_code', 'string', ['value' => '', 'after' => 'include_charter']);
             $migration->addField($table, 'doc_revision', 'string', ['value' => '', 'after' => 'doc_code']);
             $migration->addField($table, 'doc_revision_date', 'date', ['after' => 'doc_revision']);
             $migration->migrationOneTable($table);
         }

          // Montee de version : seme le gabarit par defaut de tout type ajoute
          // apres l'installation initiale d'une instance existante (sans cela,
          // Template::getDefaultFor(...) renverrait null indefiniment pour ce
          // type, et toute fiche serait generee sans aucune condition affichee).
          self::seedIfMissing($table, \GlpiPlugin\Assetsign\Assetsign::TYPE_DON, 'Gabarit de don par défaut');
          self::seedIfMissing($table, \GlpiPlugin\Assetsign\Assetsign::TYPE_VENTE, 'Gabarit de vente par défaut');
          self::seedIfMissing($table, \GlpiPlugin\Assetsign\Assetsign::TYPE_DESTRUCTION, 'Gabarit de destruction par défaut');
          // Issue #536 : compte rendu d'intervention.
          self::seedIfMissing($table, \GlpiPlugin\Assetsign\Assetsign::TYPE_INTERVENTION, 'Gabarit de compte rendu d\'intervention par défaut');
      }

       // Issue #607 : un gabarit de la racine a toujours servi à toutes les entités ; la colonne
       // « Sous-entités » le dit aussi pour les gabarits créés avant.
       $DB->update($table, ['is_recursive' => 1], ['entities_id' => 0, 'is_recursive' => 0]);

       self::seedDefaultDisplayPreferences();
       self::addEntityColumnsToDisplayPreferences();
   }

    /**
     * Issue #607 : ajoute « Entité » et « Sous-entités » aux listes déjà réglées (vue globale et vues
     * personnelles). Une seule fois : une colonne retirée ensuite n'est jamais remise.
     */
   private static function addEntityColumnsToDisplayPreferences(): void {
       global $DB;

       $done = \Config::getConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::ENTITY_COLUMNS_KEY]);
      if (!empty($done[self::ENTITY_COLUMNS_KEY])) {
          return;
      }
       \Config::setConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::ENTITY_COLUMNS_KEY => '1']);

       $views = [];
      foreach ($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => ['itemtype' => self::class]]) as $row) {
          $views[$row['users_id'] . '|' . $row['interface']][(int) $row['num']] = $row;
      }
      foreach ($views as $view) {
          $first = reset($view);
          $rank = max(array_map('intval', array_column($view, 'rank')));
         foreach (array_diff(self::ENTITY_COLUMNS, array_keys($view)) as $num) {
             $DB->insert('glpi_displaypreferences', [
                 'itemtype'  => self::class,
                 'num'       => $num,
                 'rank'      => ++$rank,
                 'users_id'  => $first['users_id'],
                 'interface' => $first['interface'],
             ]);
         }
      }
   }

    /**
     * Meme raison que Assetsign::seedDefaultDisplayPreferences() : sans ca, la
     * liste "Gabarits de remise" n'affiche par defaut que la colonne ID.
     * Seme une seule fois (jamais si une ligne existe deja pour cet itemtype).
     */
   private static function seedDefaultDisplayPreferences(): void {
       global $DB;

       $alreadySeeded = $DB->request([
           'FROM'  => 'glpi_displaypreferences',
           'WHERE' => ['itemtype' => self::class],
           'LIMIT' => 1,
       ])->count() > 0;

      if ($alreadySeeded) {
          return;
      }

       $rank = 1;
      foreach ([1, 2, 3, 4, ...self::ENTITY_COLUMNS] as $searchOptionId) {
          $DB->insert('glpi_displaypreferences', [
              'itemtype'  => self::class,
              'num'       => $searchOptionId,
              'rank'      => $rank++,
              'users_id'  => 0,
              'interface' => 'central',
          ]);
      }
   }

   private static function seedIfMissing(string $table, int $type, string $name): void {
      if (countElementsInTable($table, ['type' => $type]) === 0) {
          self::seedDefaultTemplate($type, $name);
      }
   }

    /**
     * Seme un gabarit par defaut (entite racine, actif, par defaut pour son
     * type) avec le texte fourni par le type lui-meme (cf.
     * getDefaultContentFor()) : reutilise a l'installation initiale pour
     * chaque type existant, et lors d'une montee de version pour tout type
     * ajoute apres coup (cf. le seed differe du Don ci-dessus).
     */
   private static function seedDefaultTemplate(int $type, string $name): void {
       global $DB;

       $defaults = self::getDefaultContentFor($type);
       $DB->insert(self::getTable(), [
           'entities_id'     => 0,
           'is_recursive'    => 1,
           'name'            => $name,
           'type'            => $type,
           'content'         => $defaults['content'],
           'charter_content' => $defaults['charter_content'],
           'is_default'      => 1,
           'is_active'       => 1,
           'date_creation'   => date('Y-m-d H:i:s'),
       ]);
   }
}
