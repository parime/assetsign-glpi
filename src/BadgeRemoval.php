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

namespace GlpiPlugin\Assetsign;

use CommonDBTM;
use Migration;
use Session;

/**
 * Issue #268 : retrait des accès d'un badge, noté par une personne après l'avoir fait dans le système de
 * contrôle d'accès (qui, quand, pourquoi). Le plugin n'envoie rien : il garde la confirmation.
 *
 * Une perte ou un vol est une ligne ouverte (sans date de retrait) jusqu'à cette confirmation. Les autres
 * motifs sont calculés (BadgeWatch) ; leur ligne est écrite à la confirmation.
 */
final class BadgeRemoval
{
   public const TABLE = 'glpi_plugin_assetsign_badgeremovals';

   public const REASON_STOLEN   = 1;
   public const REASON_LOST     = 2;
   public const REASON_MISSING  = 3;
   public const REASON_LEFT     = 4;
   public const REASON_RETURNED = 5;
   public const REASON_EXPIRED  = 6;

   /** Motifs déclarés par une personne ; les autres se déduisent du badge. */
   public const DECLARED = [self::REASON_STOLEN, self::REASON_LOST];

   /** @return array<int, string> du plus urgent au moins urgent */
   public static function reasonLabels(): array {
      return [
         self::REASON_STOLEN   => __('Volé', 'assetsign'),
         self::REASON_LOST     => __('Perdu', 'assetsign'),
         self::REASON_MISSING  => __('Manquant au retour', 'assetsign'),
         self::REASON_LEFT     => __('Personne partie', 'assetsign'),
         self::REASON_RETURNED => __('Rendu, retrait non confirmé', 'assetsign'),
         self::REASON_EXPIRED  => __('Date de fin passée', 'assetsign'),
      ];
   }

   /**
    * Lignes de plusieurs badges du même type, la plus récente d'abord.
    *
    * @param list<int> $itemsIds
    * @return array<int, list<array<string, mixed>>>
    */
   public static function rowsFor(string $itemtype, array $itemsIds): array {
      global $DB;

      $rows = [];
      if ($itemsIds !== []) {
         foreach ($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['itemtype' => $itemtype, 'items_id' => $itemsIds],
            'ORDER' => ['id DESC'],
         ]) as $row) {
            $rows[(int) $row['items_id']][] = $row;
         }
      }

      return $rows;
   }

   /**
    * Perte ou vol. L'appelant a vérifié le droit sur le badge, ou que la personne le détient.
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function declare(CommonDBTM $item, int $reason): void {
      global $DB;

      if (!in_array($reason, self::DECLARED, true)) {
         throw new \RuntimeException(__('Motif inconnu.', 'assetsign'));
      }
      $now = date('Y-m-d H:i:s');
      $open = self::openDeclaration($item);
      $values = [
         'reason'            => $reason,
         'date_declared'     => $now,
         'users_id_declared' => (int) Session::getLoginUserID(),
         'date_mod'          => $now,
      ];
      if ($open !== null) {
         $DB->update(self::TABLE, $values, ['id' => $open['id']]);
      } else {
         $DB->insert(self::TABLE, $values + [
            'itemtype'      => $item::class,
            'items_id'      => $item->getID(),
            'users_id'      => (int) ($item->fields['users_id'] ?? 0),
            'date_creation' => $now,
         ]);
      }
      BadgeAccess::log($item, $reason === self::REASON_STOLEN
         ? __('Badge déclaré volé : accès à retirer', 'assetsign')
         : __('Badge déclaré perdu : accès à retirer', 'assetsign'));
   }

   /** Badge retrouvé avant que ses accès soient retirés. */
   public static function withdrawDeclaration(CommonDBTM $item): void {
      global $DB;

      $open = self::openDeclaration($item);
      if ($open === null) {
         throw new \RuntimeException(__('Ce badge n\'est plus déclaré perdu ou volé.', 'assetsign'));
      }
      $DB->delete(self::TABLE, ['id' => $open['id']]);
      BadgeAccess::log($item, __('Badge retrouvé : déclaration annulée', 'assetsign'));
   }

   /** @return array<string, mixed>|null */
   private static function openDeclaration(CommonDBTM $item): ?array {
      foreach (self::rowsFor($item::class, [$item->getID()])[$item->getID()] ?? [] as $row) {
         if ($row['date_removed'] === null) {
            return $row;
         }
      }

      return null;
   }

   /**
    * « Accès retirés dans le système de contrôle d'accès », confirmé par la personne connectée. Seuls les
    * accès dont la date est passée sont concernés quand c'est l'unique motif ; tous, sinon.
    *
    * @param int $leavingUserId personne dont on traite le départ : son badge peut être retiré avant la date
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function confirm(CommonDBTM $item, int $leavingUserId = 0): void {
      global $DB;

      $state = BadgeWatch::forItem($item);
      $reason = $state['reasons'][0] ?? null;
      $holder = $state['users_id'];
      if ($leavingUserId > 0 && !in_array($reason, self::DECLARED, true)) {
         $reason = self::REASON_LEFT;
         $holder = $leavingUserId;
      }
      if ($reason === null) {
         throw new \RuntimeException(__('Ce badge n\'a pas d\'accès à retirer.', 'assetsign'));
      }
      $now = date('Y-m-d H:i:s');
      $userId = (int) Session::getLoginUserID();
      $values = ['date_removed' => $now, 'users_id_removed' => $userId, 'date_mod' => $now];
      $open = self::openDeclaration($item);
      if ($open !== null) {
         $id = (int) $open['id'];
         $DB->update(self::TABLE, $values + ['users_id' => $holder], ['id' => $id]);
      } else {
         $DB->insert(self::TABLE, $values + [
            'itemtype'          => $item::class,
            'items_id'          => $item->getID(),
            'users_id'          => $holder,
            'reason'            => $reason,
            'date_declared'     => $now,
            'users_id_declared' => $userId,
            'date_creation'     => $now,
         ]);
         $id = (int) $DB->insertId();
      }
      $where = ['itemtype' => $item::class, 'items_id' => $item->getID(), BadgeAccess::REMOVAL_FIELD => 0];
      if ($reason === self::REASON_EXPIRED) {
         $where['date_end'] = ['<', date('Y-m-d')];
      }
      $DB->update(BadgeAccess::TABLE, [BadgeAccess::REMOVAL_FIELD => $id], $where);
      BadgeAccess::log($item, sprintf(
         __('Accès retirés dans le système de contrôle d\'accès, confirmé (motif : %s)', 'assetsign'),
         self::reasonLabels()[$reason]
      ));
   }

   /** Annule la dernière confirmation, cochée par erreur : le badge redevient « à désactiver ». */
   public static function undo(CommonDBTM $item): void {
      global $DB;

      $last = self::lastConfirmed($item, true);
      if ($last === null || !$last['can_undo']) {
         throw new \RuntimeException(__('Cette confirmation ne peut plus être annulée.', 'assetsign'));
      }
      $DB->update(BadgeAccess::TABLE, [BadgeAccess::REMOVAL_FIELD => 0], [BadgeAccess::REMOVAL_FIELD => $last['id']]);
      if (in_array($last['reason'], self::DECLARED, true)) {
         $DB->update(self::TABLE, ['date_removed' => null, 'users_id_removed' => 0], ['id' => $last['id']]);
      } else {
         $DB->delete(self::TABLE, ['id' => $last['id']]);
      }
      BadgeAccess::log($item, __('Confirmation du retrait des accès annulée', 'assetsign'));
   }

   /**
    * Dernier retrait confirmé d'un badge, avec ce qui a été retiré.
    *
    * @return array{id: int, reason: int, reason_label: string, date: string, user: string, names: list<string>, can_undo: bool}|null
    */
   public static function lastConfirmed(CommonDBTM $item, bool $canEdit): ?array {
      global $DB;

      foreach (self::rowsFor($item::class, [$item->getID()])[$item->getID()] ?? [] as $row) {
         if ($row['date_removed'] === null) {
            continue;
         }
         $names = [];
         foreach ($DB->request([
            'SELECT' => ['name'],
            'FROM'   => BadgeAccess::TABLE,
            'WHERE'  => [BadgeAccess::REMOVAL_FIELD => (int) $row['id']],
            'ORDER'  => ['name'],
         ]) as $access) {
            $names[] = (string) $access['name'];
         }
         $handover = BadgeWatch::lastHandoverDate($item);

         return [
            'id'           => (int) $row['id'],
            'reason'       => (int) $row['reason'],
            'reason_label' => self::reasonLabels()[(int) $row['reason']] ?? '',
            'date'         => (string) $row['date_removed'],
            'user'         => getUserName((int) $row['users_id_removed']),
            'names'        => $names,
            // Badge remis depuis à quelqu'un : ses accès d'avant ne doivent pas revenir.
            'can_undo'     => $canEdit && ($handover === null || $handover <= $row['date_removed'])
               && ((int) $row['reason'] === self::REASON_EXPIRED || BadgeAccess::forDisplay($item) === []),
         ];
      }

      return null;
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::TABLE;
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(255) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `reason` tinyint NOT NULL DEFAULT 0,
                `date_declared` timestamp NULL DEFAULT NULL,
                `users_id_declared` int unsigned NOT NULL DEFAULT 0,
                `date_removed` timestamp NULL DEFAULT NULL,
                `users_id_removed` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `item` (`itemtype`,`items_id`),
                KEY `users_id` (`users_id`),
                KEY `users_id_declared` (`users_id_declared`),
                KEY `users_id_removed` (`users_id_removed`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
