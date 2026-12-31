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

use CommonDBTM;
use Session;
use State;

/**
 * Issue #641 : choix enregistrés d'une liste à choix multiple de GLPI (États, accessoires...).
 *
 * La liste propose ce que GLPI montre à la personne. Un choix déjà enregistré mais supprimé de GLPI, désactivé
 * ou hors de ses entités s'affiche sous la liste, avec un libellé qui le dit : il n'est retiré que si quelqu'un
 * le décoche. À l'enregistrement, un identifiant ni proposé ni déjà enregistré est refusé.
 */
final class MultipleChoice
{
   /**
    * @param class-string<CommonDBTM> $itemtype
    * @param int|null $entitiesId entité réglée et ses sous-entités ; null : toutes les entités actives
    * @param array<string, mixed> $condition critères de la liste, sur les colonnes de l'élément
    */
   public function __construct(
      private readonly string $itemtype,
      private readonly ?int $entitiesId = null,
      private readonly array $condition = []
   ) {
   }

   public static function states(int $entitiesId): self {
      return new self(State::class, $entitiesId);
   }

   /**
    * Ce qu'attend le gabarit components/multiple_choice.html.twig.
    *
    * @param list<int> $stored
    * @param list<int> $hidden choix à ne pas proposer (déjà pris en compte ailleurs)
    * @return array{itemtype: string, entity: int, entity_sons: bool, condition: array<string, mixed>,
    *     values: list<int>, unusual: array<int, string>, hidden: list<int>}
    */
   public function formData(array $stored, array $hidden = []): array {
      $unusual = $this->unusualLabels($stored);

      return [
         'itemtype'    => $this->itemtype,
         'entity'      => $this->entitiesId ?? -1,
         'entity_sons' => $this->entitiesId !== null,
         'condition'   => $this->condition,
         'values'      => array_values(array_diff($stored, array_keys($unusual))),
         'unusual'     => $unusual,
         'hidden'      => $hidden,
      ];
   }

   /**
    * Trie les choix reçus : gardés s'ils sont proposés par la liste ou déjà enregistrés, refusés sinon.
    *
    * @param list<int> $posted
    * @param list<int> $stored
    * @return array{kept: list<int>, refused: list<int>}
    */
   public function check(array $posted, array $stored): array {
      $refused = array_values(array_diff($posted, $stored, $this->offered(array_values(array_diff($posted, $stored)))));

      return ['kept' => array_values(array_diff($posted, $refused)), 'refused' => $refused];
   }

   /**
    * Parmi ces identifiants, ceux que la liste de GLPI propose à la personne connectée.
    *
    * @param list<int> $ids
    * @return list<int>
    */
   public function offered(array $ids): array {
      $entities = $this->entitiesId === null
         ? ''
         : Session::getMatchingActiveEntities(array_map('intval', array_values(getSonsOf('glpi_entities', $this->entitiesId))));

      return array_keys($this->names($ids, $this->condition + getEntitiesRestrictCriteria($this->itemtype::getTable(), '', $entities, true)));
   }

   /**
    * Libellé des choix enregistrés que la liste ne propose pas (ou plus).
    *
    * @param list<int> $stored
    * @return array<int, string>
    */
   private function unusualLabels(array $stored): array {
      $missing = array_values(array_diff($stored, $this->offered($stored)));
      $existing = $this->names($missing);
      $active = $this->condition === [] ? [] : (new self($this->itemtype, $this->entitiesId))->offered($missing);
      $labels = [];
      foreach ($missing as $id) {
         $labels[$id] = match (true) {
            !isset($existing[$id])         => sprintf(__('supprimé de GLPI (n° %d)', 'assetsign'), $id),
            in_array($id, $active, true)   => sprintf(__('%s (désactivé)', 'assetsign'), $existing[$id]),
            default                        => sprintf(__('n° %d, non visible avec vos droits', 'assetsign'), $id),
         };
      }

      return $labels;
   }

   /**
    * @param list<int> $ids
    * @param array<int|string, mixed> $where
    * @return array<int, string>
    */
   private function names(array $ids, array $where = []): array {
      global $DB;

      if ($ids === []) {
         return [];
      }
      $names = [];
      foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $this->itemtype::getTable(), 'WHERE' => ['id' => $ids] + $where]) as $row) {
         $names[(int) $row['id']] = (string) $row['name'];
      }

      return $names;
   }
}
