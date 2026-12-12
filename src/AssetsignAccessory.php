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
 * Jonction assetsign <-> accessoires remis (chargeur, sacoche, ecran...).
 * Utilisee par la fiche Assetsign (front/assetsign.form.php), pas de front dedie.
 */
class AssetsignAccessory extends Compat\Base\AssetsignAccessoryBase
{
   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

   public static function attach(int $assetsigns_id, int $accessories_id, int $quantity = 1, string $comment = ''): void {
       global $DB;

       $existing = $DB->request([
           'FROM'  => self::getTable(),
           'WHERE' => ['plugin_assetsign_assetsigns_id' => $assetsigns_id, 'plugin_assetsign_accessories_id' => $accessories_id],
       ]);

      if (count(iterator_to_array($existing)) > 0) {
          $DB->update(self::getTable(), ['quantity' => $quantity, 'comment' => $comment], [
              'plugin_assetsign_assetsigns_id'     => $assetsigns_id,
              'plugin_assetsign_accessories_id' => $accessories_id,
          ]);
          return;
      }

       (new self())->add([
           'plugin_assetsign_assetsigns_id'     => $assetsigns_id,
           'plugin_assetsign_accessories_id' => $accessories_id,
           'quantity'                     => $quantity,
           'comment'                      => $comment,
       ]);
   }

   public static function detach(int $assetsigns_id, int $accessories_id): void {
       global $DB;
       $DB->delete(self::getTable(), [
           'plugin_assetsign_assetsigns_id'     => $assetsigns_id,
           'plugin_assetsign_accessories_id' => $accessories_id,
       ]);
   }

    /**
     * Issue #431 : statuts d'une restitution qui retiennent ses accessoires rendus (envoyee, en
     * attente ou signee). Un brouillon, une fiche annulee ou expiree n'a rien repris.
     */
   private const COUNTED_RETURN_STATUSES = [
       Assetsign::STATUS_PENDING,
       ...Assetsign::STATUSES_AWAITING_SIGNATURE,
       ...Assetsign::STATUSES_SIGNED,
       Assetsign::STATUS_COMPLETED_NO_SIGNATURE,
   ];

    /**
     * Issue #431 : une restitution reprend les accessoires remis lors de l'attribution $handoverId,
     * a la meme personne, coches « rendus » (decochables avant la signature). Les quantites deja
     * rendues sur une autre restitution issue de la meme attribution sont deduites ; un accessoire
     * hors de portee de l'entite de la restitution n'est pas repris.
     *
     * @return int nombre de lignes reprises
     */
   public static function copyFromHandover(Assetsign $return, int $handoverId): int {
       global $DB;

      if ((int) $return->fields['type'] !== Assetsign::TYPE_RETURN || !$return->isStillEditable()) {
          return 0;
      }
       $handover = new Assetsign();
      if (!$handover->getFromDB($handoverId)
          || (int) $handover->fields['type'] !== Assetsign::TYPE_HANDOVER
          || (int) $handover->fields['users_id'] !== (int) $return->fields['users_id']) {
          return 0;
      }
       $entity = (int) $return->fields['entities_id'];
       $ancestors = array_map('intval', array_values(getAncestorsOf('glpi_entities', $entity)));
       $returned = self::getReturnedQuantities($handoverId, $return->getID());
       $present = array_map(
           static fn (array $row): int => (int) $row['plugin_assetsign_accessories_id'],
           iterator_to_array($DB->request(['SELECT' => ['plugin_assetsign_accessories_id'], 'FROM' => self::getTable(), 'WHERE' => ['plugin_assetsign_assetsigns_id' => $return->getID()]]))
       );

       $copied = 0;
      foreach ($DB->request([
          'SELECT'     => [self::getTable() . '.*', Accessory::getTable() . '.entities_id', Accessory::getTable() . '.is_recursive'],
          'FROM'       => self::getTable(),
          'INNER JOIN' => [
              Accessory::getTable() => ['FKEY' => [self::getTable() => 'plugin_assetsign_accessories_id', Accessory::getTable() => 'id']],
          ],
          'WHERE'      => [self::getTable() . '.plugin_assetsign_assetsigns_id' => $handoverId],
          'ORDER'      => self::getTable() . '.id',
      ]) as $row) {
          $accessoriesId = (int) $row['plugin_assetsign_accessories_id'];
          $accessoryEntity = (int) $row['entities_id'];
         if ($accessoryEntity !== $entity && !((int) $row['is_recursive'] === 1 && in_array($accessoryEntity, $ancestors, true))) {
             continue;
         }
          $remaining = (int) $row['quantity'] - ($returned[$accessoriesId] ?? 0);
         if ($remaining <= 0 || in_array($accessoriesId, $present, true)) {
             continue;
         }
         if ((new self())->add([
             'plugin_assetsign_assetsigns_id'  => $return->getID(),
             'plugin_assetsign_accessories_id' => $accessoriesId,
             'quantity'                        => $remaining,
             'comment'                         => (string) ($row['comment'] ?? ''),
             'is_returned'                     => 1,
             'source_assetsigns_id'            => $handoverId,
         ])) {
             $copied++;
         }
      }
       return $copied;
   }

    /**
     * Quantites deja rendues, par accessoire, sur les restitutions (hors $excludeId) qui ont repris
     * les accessoires de l'attribution $handoverId.
     *
     * @return array<int, int>
     */
   public static function getReturnedQuantities(int $handoverId, int $excludeId = 0): array {
       global $DB;

       $sheets = Assetsign::getTable();
       $where = [
           self::getTable() . '.source_assetsigns_id' => $handoverId,
           self::getTable() . '.is_returned'          => 1,
           $sheets . '.type'                          => Assetsign::TYPE_RETURN,
           $sheets . '.status'                        => self::COUNTED_RETURN_STATUSES,
           $sheets . '.is_deleted'                    => 0,
       ];
       if ($excludeId > 0) {
          $where[] = ['NOT' => [$sheets . '.id' => $excludeId]];
       }
       $quantities = [];
       foreach ($DB->request([
          'SELECT'     => [self::getTable() . '.plugin_assetsign_accessories_id', self::getTable() . '.quantity'],
          'FROM'       => self::getTable(),
          'INNER JOIN' => [$sheets => ['FKEY' => [self::getTable() => 'plugin_assetsign_assetsigns_id', $sheets => 'id']]],
          'WHERE'      => $where,
       ]) as $row) {
          $id = (int) $row['plugin_assetsign_accessories_id'];
          $quantities[$id] = ($quantities[$id] ?? 0) + (int) $row['quantity'];
       }
       return $quantities;
   }

    /**
     * Issue #431 : coche « rendu » les lignes $returnedIds (ids de lignes de cette fiche) et
     * « non rendu » les autres.
     *
     * @param list<int> $returnedIds
     * @return int nombre de lignes non rendues
     */
   public static function setReturned(int $assetsigns_id, array $returnedIds): int {
       global $DB;

       $notReturned = 0;
      foreach ($DB->request(['SELECT' => ['id', 'is_returned'], 'FROM' => self::getTable(), 'WHERE' => ['plugin_assetsign_assetsigns_id' => $assetsigns_id]]) as $row) {
          $isReturned = in_array((int) $row['id'], $returnedIds, true) ? 1 : 0;
          $notReturned += 1 - $isReturned;
         if ($isReturned !== (int) $row['is_returned']) {
             $DB->update(self::getTable(), ['is_returned' => $isReturned], ['id' => (int) $row['id']]);
         }
      }
       return $notReturned;
   }

   public static function install(Migration $migration): void {
       global $DB;
       $table = self::getTable();

      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
                `plugin_assetsign_accessories_id` int unsigned NOT NULL,
                `quantity` int unsigned NOT NULL DEFAULT 1,
                `comment` varchar(255) DEFAULT NULL,
                `is_returned` tinyint NOT NULL DEFAULT 1,
                `source_assetsigns_id` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`,`plugin_assetsign_accessories_id`),
                KEY `plugin_assetsign_accessories_id` (`plugin_assetsign_accessories_id`),
                KEY `source_assetsigns_id` (`source_assetsigns_id`),
                CONSTRAINT `fk_ra_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_ra_accessory` FOREIGN KEY (`plugin_assetsign_accessories_id`) REFERENCES `glpi_plugin_assetsign_accessories` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
       // Issue #431 : sur une restitution, accessoire rendu ou non, et attribution d'origine.
      if (!$DB->fieldExists($table, 'is_returned')) {
          $migration->addField($table, 'is_returned', 'bool', ['value' => 1]);
          $migration->addField($table, 'source_assetsigns_id', 'fkey');
          $migration->addKey($table, 'source_assetsigns_id');
          $migration->migrationOneTable($table);
      }
   }
}
