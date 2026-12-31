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

/**
 * Objet avec des champs confidentiels, listés par sa constante CONFIDENTIAL_FIELDS : l'API de GLPI ne les rend pas
 * et ils ne font pas partie de la saisie que GLPI remet dans le formulaire après un refus. Vérifié pour tous les
 * objets du plugin par ConfidentialFieldsTest.
 */
trait ConfidentialFields
{
   /** @param array<string, mixed> $fields */
   public static function unsetUndisclosedFields(&$fields) {
      parent::unsetUndisclosedFields($fields);
      $fields = array_diff_key($fields, array_flip(static::CONFIDENTIAL_FIELDS));
   }

   protected function saveInput() {
      $input = $this->input;
      if (is_array($input)) {
         $this->input = array_diff_key($input, array_flip(static::CONFIDENTIAL_FIELDS));
      }
      parent::saveInput();
      $this->input = $input;
   }
}
