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
 * Catalogue de KITS reutilisables (cf. ROADMAP.md V3, issue #83, "Kits/accessoires
 * avec controle automatique au retour") : un kit est un GROUPE nomme d'accessoires
 * (cf. Accessory) censes voyager ensemble avec une remise (ex: "Kit ordinateur
 * portable standard" = Chargeur + Sacoche + Souris): permet de detecter
 * automatiquement, a la Restitution, qu'un des accessoires attendus n'est pas
 * revenu (cf. Assetsign::getKitCompleteness()), sans avoir a ressaisir a la main
 * la liste attendue a chaque remise.
 *
 * Meme motif que ChecklistItem (issue #74) : dropdown standard GLPI (CRUD/
 * recherche/droits generiques gratuits), une liste stockee en JSON directement
 * sur la ligne du catalogue (`accessories_id`, meme convention que
 * ChecklistItem::movement_types) : VOLONTAIREMENT pas une nouvelle table pivot :
 * un Kit n'a qu'une seule caracteristique propre (SA composition, une simple
 * liste d'identifiants Accessory), contrairement a AssetsignAccessory qui doit
 * en plus porter une quantite et un commentaire PAR REMISE (deux besoins
 * differents : cf. Kit::computeCompleteness(), la comparaison se fait par
 * simple PRESENCE d'un accessoire, jamais par quantite).
 */
class Kit extends CommonDropdown
{
   public static function getTypeName($nb = 0): string {
       return _n('Kit d\'accessoires', 'Kits d\'accessoires', $nb, 'assetsign');
   }

    /**
     * Issue #330 : intitulé natif, rangé dans Configuration > Intitulés (secteur 'config', comme
     * tout CommonDropdown) et non plus dans le menu Outils du plugin.
     */
   public static function getSectorizedDetails(): array {
       return ['config', \CommonDropdown::class, self::class];
   }

    /**
     * Issue #181 : elements du parc GLPI attendus dans ce kit, par type (ex. ['Monitor' => 1,
     * 'Peripheral' => 2]) - les objets reels sont choisis a l'attribution.
     *
     * @return array<string, int>
     */
   public function getExpectedItemLines(): array {
       $decoded = json_decode((string) ($this->fields['item_lines'] ?? ''), true);
      if (!is_array($decoded)) {
          return [];
      }
       $allowed = AssetsignItem::getAllowedItemtypes();
       $lines = [];
      foreach ($decoded as $itemtype => $quantity) {
         if (in_array($itemtype, $allowed, true) && (int) $quantity > 0) {
             $lines[(string) $itemtype] = (int) $quantity;
         }
      }
       return $lines;
   }

    /** @return int[] Identifiants Accessory attendus dans ce kit. */
   public function getExpectedAccessoryIds(): array {
       return self::decodeAccessoryIds((string) ($this->fields['accessories_id'] ?? ''));
   }

    /**
     * Extrait, sans instancier de Kit ni faire de requete supplementaire : la
     * meme forme (JSON -> tableau d'entiers uniques) que getExpectedAccessoryIds(),
     * mais utilisable directement sur une ligne brute deja chargee en lot (cf.
     * PassportEvent::attachKitSummaries(), qui lit plusieurs kits en UNE requete
     * et ne doit surtout pas en refaire une par kit rien que pour decoder ce
     * champ).
     * @return int[]
     */
   public static function decodeAccessoryIds(string $raw): array {
       $decoded = json_decode($raw, true);
       return is_array($decoded) ? array_values(array_unique(array_map('intval', $decoded))) : [];
   }

    /** @return array<int, string> Nom des accessoires attendus, indexes par id Accessory (pour l'affichage). */
   public function getExpectedAccessoryNames(): array {
       $names = [];
      foreach ($this->getExpectedAccessoryIds() as $accessories_id) {
          $names[$accessories_id] = \Dropdown::getDropdownName(Accessory::getTable(), $accessories_id);
      }
       return $names;
   }

    /**
     * Comparaison PURE (aucun acces base) entre les accessoires ATTENDUS par un
     * kit et ceux REELLEMENT restitues sur une fiche donnee : coeur de la
     * detection automatique du V3 "Kits/accessoires avec controle automatique au
     * retour" (issue #83), volontairement extrait en fonction pure pour rester
     * facilement testable sans base de donnees (meme esprit que
     * ChecklistItem::parseOptions()). Comparaison par simple PRESENCE de
     * l'identifiant Accessory, jamais par quantite : un kit exprime un TYPE
     * d'accessoire attendu, pas un nombre precis (contrairement a
     * AssetsignAccessory::quantity, qui reste une donnee de tracabilite PROPRE A
     * CHAQUE remise, jamais une exigence du kit lui-meme).
     * @param int[] $expectedAccessoryIds
     * @param int[] $actualAccessoryIds
     * @return array{expected_total: int, returned_count: int, missing_ids: int[], complete: bool}
     */
   public static function computeCompleteness(array $expectedAccessoryIds, array $actualAccessoryIds): array {
       $expected = array_values(array_unique(array_map('intval', $expectedAccessoryIds)));
       $actual   = array_values(array_unique(array_map('intval', $actualAccessoryIds)));

       $missing = array_values(array_diff($expected, $actual));

       return [
           'expected_total' => count($expected),
           'returned_count' => count($expected) - count($missing),
           'missing_ids'    => $missing,
           'complete'       => $missing === [],
       ];
   }

    /**
     * Couleur de badge associee a un resultat de computeCompleteness() : vert si
     * complet, orange si partiellement revenu, rouge si RIEN n'est revenu (perte
     * totale) : severite volontairement distincte du gris "configure mais pas
     * encore rempli" utilise par ChecklistItem (cf.
     * PassportEvent::attachChecklistSummaries()) : une Restitution sans AUCUN
     * accessoire du kit revenu est un signal reel de perte de materiel, pas un
     * simple "pas encore renseigne" (qui, lui, reste normal pour une checklist
     * a peine ouverte). Extrait ici pour rester la SEULE source de cette regle,
     * partagee par Assetsign::getKitCompleteness() (fiche unique) et
     * PassportEvent::attachKitSummaries() (frise batchee).
     * @param array{expected_total: int, returned_count: int, missing_ids: int[], complete: bool} $completeness
     */
   public static function colorForCompleteness(array $completeness): string {
       return match (true) {
           $completeness['complete']           => '#2fb344',
           $completeness['returned_count'] > 0 => '#f76707',
           default                              => '#dc3545',
       };
   }

    // Champ 'accessories_id' (liste des Accessory actifs) place
    // volontairement en dehors des types reconnus nativement par
    // templates/dropdown_form.html.twig : tombe sur l'unique point d'extension
    // prevu par le coeur GLPI pour un champ personnalise, displaySpecificTypeField()
    // ci-dessous : meme mecanisme exact que ChecklistItem::movement_types.
   public function getAdditionalFields(): array {
       return [
           [
               'name'  => 'accessories_id',
               'label' => __('Accessoires attendus dans ce kit', 'assetsign'),
               'type'  => 'assetsign_kit_accessories',
           ],
           // Issue #181 : elements du parc GLPI attendus, par type.
           [
               'name'  => 'item_lines',
               'label' => __('Éléments du parc attendus dans ce kit', 'assetsign'),
               'type'  => 'assetsign_kit_item_lines',
           ],
       ];
   }

   public function displaySpecificTypeField($ID, $field = [], array $options = []) {
      $type = $field['type'] ?? '';
      if ($type === 'assetsign_kit_item_lines') {
          $lines = $this->isNewItem() ? [] : $this->getExpectedItemLines();
          $itemLines = [];
         foreach (AssetsignItem::getAllowedItemtypes() as $itemtype) {
             $itemLines[] = [
                 'itemtype' => $itemtype,
                 'label'    => Assetsign::getItemtypeLabel($itemtype),
                 'count'    => (int) ($lines[$itemtype] ?? 0),
             ];
         }
          \Glpi\Application\View\TemplateRenderer::getInstance()->display('@assetsign/_kit_fields.html.twig', [
              'field'      => 'item_lines',
              'item_lines' => $itemLines,
          ]);
          return;
      }
      if ($type !== 'assetsign_kit_accessories') {
          return;
      }

       // Nouveau kit : rien de choisi par defaut, meme convention que ChecklistItem::movement_types.
       \Glpi\Application\View\TemplateRenderer::getInstance()->display('@assetsign/_kit_fields.html.twig', [
           'field'       => 'accessories',
           'label'       => $field['label'] ?? '',
           'accessories' => self::accessoryChoice()->formData($this->isNewItem() ? [] : $this->getExpectedAccessoryIds()),
           'can_edit'    => $this->isNewItem() ? (bool) self::canCreate() : $this->can($this->getID(), UPDATE),
       ]);
   }

    /**
     * 'accessories_id' arrive du formulaire sous forme de tableau PHP
     * ($_POST['accessories_id'][]) : encode en JSON avant l'ecriture, meme
     * convention que ChecklistItem::encodeMovementTypes().
     */
   public function prepareInputForAdd($input) {
       $input = parent::prepareInputForAdd($input);
       return $this->encodeAccessoryIds($input);
   }

   public function prepareInputForUpdate($input) {
       $input = parent::prepareInputForUpdate($input);
       return $this->encodeAccessoryIds($input);
   }

   /** Issue #641 : accessoires actifs des entités de la personne. */
   private static function accessoryChoice(): MultipleChoice {
       return new MultipleChoice(Accessory::class, null, ['is_active' => 1]);
   }

   private function encodeAccessoryIds(array|false $input): array|false {
      if ($input !== false && array_key_exists('item_lines', $input) && is_array($input['item_lines'])) {
          $lines = [];
         foreach ($input['item_lines'] as $itemtype => $quantity) {
            if ((int) $quantity > 0) {
                $lines[(string) $itemtype] = min(20, (int) $quantity);
            }
         }
          $input['item_lines'] = json_encode($lines);
      }
      if ($input === false || !array_key_exists('accessories_id', $input)) {
          return $input;
      }
       // Issue #641 : un accessoire deja dans le kit y reste, meme desactive ou non visible ; un autre doit etre propose.
       $checked = self::accessoryChoice()->check(
           StockThreshold::decodeIds($input['accessories_id']),
           $this->isNewItem() ? [] : $this->getExpectedAccessoryIds()
       );
      if ($checked['refused'] !== []) {
          \Session::addMessageAfterRedirect(
              htmlescape(__('Un accessoire qui n\'existe pas, est désactivé ou n\'est pas visible n\'a pas été ajouté au kit.', 'assetsign')),
              false,
              WARNING
          );
      }
       $input['accessories_id'] = json_encode($checked['kept']);
       return $input;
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
                `accessories_id` text,
                `item_lines` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

          // Exemple de kit pret a l'emploi, compose des accessoires deja semes par
          // Accessory::install() (execute avant Kit::install(), cf. hook.php) :
          // simple confort pour l'administrateur, jamais suppose exister par le
          // reste du code (un nom introuvable est simplement ignore, tableau vide
          // -> getExpectedAccessoryIds() renvoie [], jamais une erreur).
          // Issue #474 : noms dans la langue par defaut de GLPI, comme les accessoires.
          $names = SampleNames::translations(SampleNames::defaultLanguage());
          $seedAccessoryIds = [];
         foreach (SampleNames::KIT_ACCESSORIES as $source) {
             $row = $DB->request(['FROM' => Accessory::getTable(), 'WHERE' => ['name' => $names[$source] ?? $source], 'LIMIT' => 1])->current();
            if ($row !== null) {
                $seedAccessoryIds[] = (int) $row['id'];
            }
         }
         if ($seedAccessoryIds !== []) {
             $DB->insert($table, [
               'entities_id'    => 0,
               'is_recursive'   => 1,
               'name'           => $names[SampleNames::KIT] ?? SampleNames::KIT,
               'is_active'      => 1,
               'accessories_id' => json_encode($seedAccessoryIds),
               'date_creation'  => date('Y-m-d H:i:s'),
             ]);
         }
      }
       // Issue #181 : elements du parc attendus, par type.
      if (!$DB->fieldExists($table, 'item_lines')) {
          $migration->addField($table, 'item_lines', 'text', []);
          $migration->migrationOneTable($table);
      }
   }
}
