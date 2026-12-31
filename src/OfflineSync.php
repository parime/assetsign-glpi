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

use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use Migration;

/**
 * Issue #377 : reception des saisies faites sans reseau (front/offlinesync.php).
 *
 * Chaque saisie porte un identifiant unique tire par l'appareil, enregistre dans la meme transaction que
 * son effet : renvoyee apres une coupure, elle n'est pas appliquee deux fois. Droits, entite et activation
 * de l'option sont controles pour chaque saisie, a l'heure de la reception. Une fiche modifiee entre-temps
 * n'est jamais ecrasee : la personne choisit (RESULT_CONFLICT).
 *
 * L'heure de l'appareil est gardee a titre d'information, toujours annoncee comme non certifiee ; les
 * dates qui font foi sont celles du serveur.
 */
final class OfflineSync
{
   public const TABLE = 'glpi_plugin_assetsign_offlineentries';

   public const KIND_SCAN      = 'scan';
   public const KIND_CONDITION = 'condition';
   public const KIND_PHOTO     = 'photo';
    /** Accessoires et materiels rendus, sur une restitution. */
   public const KIND_RETURN    = 'return';
    /** Fiche a creer ; `items_id` est celui du materiel, puis au registre celui de la fiche creee. */
   public const KIND_SHEET     = 'sheet';

    /** Enregistree (ou deja enregistree) : l'appareil peut l'oublier. */
   public const RESULT_DONE     = 'done';
    /** Fiche modifiee entre-temps : a la personne de choisir. */
   public const RESULT_CONFLICT = 'conflict';
    /** Rien n'est ecrit ; la saisie reste sur l'appareil avec l'explication. */
   public const RESULT_REFUSED  = 'refused';
    /** Saisie d'un autre compte : l'appareil doit etre vide. */
   public const RESULT_ACCOUNT  = 'account';

    /** Bien au-dela de la conservation sur l'appareil (OfflineApp::MAX_RETENTION_DAYS). */
   private const REGISTER_DAYS = 90;

    /**
     * @param array<mixed> $input uuid, account, kind, items_id, device_time, payload (JSON)
     * @param string|null $photoPath fichier televerse, deja verifie par l'appelant
     * @param list<int> $activeEntities
     * @return array{result: string, message: string, replayed?: bool, server?: array<string, mixed>, url?: string}
     */
   public static function push(array $input, ?string $photoPath, int $usersId, array $activeEntities): array {
       global $DB;

       $uuid = self::text($input, 'uuid');
       $payload = json_decode(self::text($input, 'payload'), true);
      if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $uuid) || !is_array($payload)) {
          return self::refused(__('Saisie illisible : elle n\'a pas été enregistrée.', 'assetsign'));
      }
      if ($usersId <= 0 || self::text($input, 'account') !== (string) $usersId) {
          return ['result' => self::RESULT_ACCOUNT, 'message' => __('Ces saisies ont été faites avec un autre compte GLPI : elles sont effacées de cet appareil.', 'assetsign')];
      }
       $known = self::findKnown($uuid, $usersId);
      if ($known !== null) {
          return $known;
      }

       $entry = [
           'kind'        => self::text($input, 'kind'),
           'items_id'    => max(0, (int) self::text($input, 'items_id')),
           'date_device' => self::parseDeviceTime(self::text($input, 'device_time')),
       ];
       $DB->beginTransaction();
       try {
          // D'abord l'identifiant : un second envoi simultane attend ici, puis echoue sur la cle unique.
          $DB->insert(self::TABLE, $entry + ['uuid' => $uuid, 'users_id' => $usersId, 'date_creation' => self::now()]);
          $result = match ($entry['kind']) {
              self::KIND_SCAN      => self::applyScan($entry, $payload, $usersId, $activeEntities),
              self::KIND_CONDITION => self::applyCondition($entry, $payload),
              self::KIND_PHOTO     => self::applyPhoto($entry, $photoPath, $usersId),
              self::KIND_RETURN    => self::applyReturn($entry, $payload),
              self::KIND_SHEET     => OfflineCreation::apply($entry['items_id'], $payload, $entry['date_device']),
              default              => self::refused(__('Saisie illisible : elle n\'a pas été enregistrée.', 'assetsign')),
          };
            if ($result['result'] !== self::RESULT_DONE) {
                $DB->rollBack();
                return $result;
            }
            $sheetId = (int) ($result['sheet'] ?? 0);
            unset($result['sheet']);
            $DB->update(
                self::TABLE,
                ['message' => mb_substr($result['message'], 0, 255)] + ($sheetId > 0 ? ['items_id' => $sheetId] : []),
                ['uuid' => $uuid]
            );
            $DB->delete(self::TABLE, ['date_creation' => ['<', date('Y-m-d H:i:s', strtotime(self::now()) - self::REGISTER_DAYS * DAY_TIMESTAMP)]]);
            $DB->commit();
            return $result + self::sheetUrl($entry['kind'], $sheetId);
       } catch (\Throwable $e) {
          $DB->rollBack();
          $known = self::findKnown($uuid, $usersId);
          if ($known !== null) {
             return $known;
          }
          trigger_error('AssetSign, saisie hors ligne : ' . $e->getMessage(), E_USER_WARNING);
          return self::refused(__('Cette saisie n\'a pas pu être enregistrée. Elle reste sur cet appareil : réessayez.', 'assetsign'));
       }
   }

    /** @param array<mixed> $input */
   public static function text(array $input, string $key): string {
       $value = $input[$key] ?? '';
       return is_scalar($value) ? (string) $value : '';
   }

   private static function now(): string {
       return (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
   }

    /** @return array{result: string, message: string} */
   public static function refused(string $message): array {
       return ['result' => self::RESULT_REFUSED, 'message' => $message];
   }

    /**
     * Saisie deja recue : meme reponse que la premiere fois, rien n'est ecrit.
     *
     * @return array{result: string, message: string, replayed?: bool, url?: string}|null
     */
   private static function findKnown(string $uuid, int $usersId): ?array {
       global $DB;

       $row = $DB->request(['SELECT' => ['users_id', 'message', 'kind', 'items_id'], 'FROM' => self::TABLE, 'WHERE' => ['uuid' => $uuid]])->current();
      if (!is_array($row)) {
          return null;
      }
       return (int) $row['users_id'] === $usersId
           ? ['result' => self::RESULT_DONE, 'message' => (string) $row['message'], 'replayed' => true] + self::sheetUrl((string) $row['kind'], (int) $row['items_id'])
           : self::refused(__('Saisie illisible : elle n\'a pas été enregistrée.', 'assetsign'));
   }

    /**
     * Adresse de la fiche creee, pour l'ouvrir juste apres l'envoi.
     *
     * @return array{url?: string}
     */
   private static function sheetUrl(string $kind, int $sheetId): array {
       $sheet = new Assetsign();
       return $kind === self::KIND_SHEET && $sheetId > 0 && $sheet->can($sheetId, READ) ? ['url' => $sheet->getLinkURL()] : [];
   }

    /** Heure annoncee par l'appareil (ISO 8601, UTC), dans le fuseau de GLPI ; null si elle est illisible. */
   public static function parseDeviceTime(string $value): ?string {
       $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $value, new \DateTimeZone('UTC'));
      if ($date === false || $date->format('Y-m-d\TH:i:s.v\Z') !== $value || (int) $date->format('Y') < 2000 || (int) $date->format('Y') > 2037) {
          return null;
      }
       return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
   }

   private static function disabledMessage(): string {
       return __('L\'application mobile n\'est pas activée pour l\'entité de cet élément.', 'assetsign');
   }

    /**
     * @param array{kind: string, items_id: int, date_device: ?string} $entry
     * @param array<mixed> $payload code, locations_id
     * @param list<int> $activeEntities
     * @return array{result: string, message: string}
     */
   private static function applyScan(array $entry, array $payload, int $usersId, array $activeEntities): array {
       $campaign = new PhysicalInventory();
      if (!$campaign->getFromDB($entry['items_id']) || !$campaign->can($entry['items_id'], UPDATE)) {
          return self::refused(__('Inventaire introuvable, ou hors de portée avec votre profil et votre entité actuels.', 'assetsign'));
      }
      if (!OfflineApp::isEnabledFor((int) $campaign->fields['entities_id'])) {
          return self::refused(self::disabledMessage());
      }
       $scan = $campaign->recordOfflineScan(
           self::text($payload, 'code'),
           $usersId,
           $activeEntities,
           (int) self::text($payload, 'locations_id'),
           $entry['date_device']
       );
       // Deja scanne (par un collegue, par exemple) : le materiel est dans l'inventaire, rien a refaire.
       return [
           'result'  => in_array($scan['result'], ['recorded', 'duplicate'], true) ? self::RESULT_DONE : self::RESULT_REFUSED,
           'message' => $scan['message'],
       ];
   }

    /**
     * Fiche de la saisie, ou l'explication du refus.
     *
     * @param array{kind: string, items_id: int, date_device: ?string} $entry
     */
   private static function sheetOrRefusal(array $entry): Assetsign|string {
       $sheet = new Assetsign();
      if (!$sheet->getFromDB($entry['items_id']) || !$sheet->can($entry['items_id'], UPDATE) || !ConditionPhoto::isApplicable($sheet)) {
          return __('Fiche introuvable, ou hors de portée avec votre profil et votre entité actuels.', 'assetsign');
      }
      if (!OfflineApp::isEnabledFor((int) $sheet->fields['entities_id'])) {
          return self::disabledMessage();
      }
      if (!empty($sheet->fields['is_deleted']) || !$sheet->isStillEditable()) {
          return __('Cette fiche a été signée, a expiré ou a été annulée entre-temps : elle ne change plus.', 'assetsign');
      }
       return $sheet;
   }

    /**
     * @param array{kind: string, items_id: int, date_device: ?string} $entry
     * @param array<mixed> $payload base, et facultatifs : observations, checklist, markers
     * @return array{result: string, message: string, server?: array<string, mixed>}
     */
   private static function applyCondition(array $entry, array $payload): array {
       $sheet = self::sheetOrRefusal($entry);
      if (is_string($sheet)) {
          return self::refused($sheet);
      }
       $device = OfflineApp::sheetForDevice($sheet);
       $checklist = is_array($payload['checklist'] ?? null) ? self::validChecklist($device['checklist'], $payload['checklist']) : [];
       $observations = array_key_exists('observations', $payload) && $device['observations_enabled'] ? self::text($payload, 'observations') : null;
      if (($observations !== null || $checklist !== []) && self::text($payload, 'base') !== $device['base']) {
          return [
              'result'  => self::RESULT_CONFLICT,
              'message' => __('Cette fiche a été modifiée dans GLPI depuis que vous l\'avez emportée. Rien n\'a été remplacé : choisissez la version à garder.', 'assetsign'),
              'server'  => $device,
          ];
      }

      if ($observations !== null) {
          $sheet->update(['id' => $sheet->getID(), 'observations' => $observations]);
      }
       $sheet->setChecklistValues($checklist);
      if ($device['views'] !== [] && is_array($payload['markers'] ?? null)) {
          DamageMarker::createMarkersForAssetsign($sheet->getID(), array_slice($payload['markers'], 0, 100));
      }
       $sheet->refreshDamageAnnotationPdf();
       self::trace($sheet, $entry['date_device'], __('État des lieux saisi sans réseau.', 'assetsign'));

       return ['result' => self::RESULT_DONE, 'message' => sprintf(__('Fiche %s : état des lieux enregistré.', 'assetsign'), Assetsign::displayReference($sheet->fields))];
   }

    /**
     * Seulement les points encore applicables, et pour une liste, une de ses options.
     *
     * @param list<array{id: int, name: string, type: int, options: list<string>, value: ?string}> $points
     * @param array<mixed> $values
     * @return array<int, string>
     */
   private static function validChecklist(array $points, array $values): array {
       $valid = [];
      foreach ($points as $point) {
         if (!array_key_exists($point['id'], $values)) {
             continue;
         }
          $value = self::text($values, (string) $point['id']);
         if ($point['type'] === ChecklistItem::TYPE_SELECT && !in_array($value, $point['options'], true)) {
             continue;
         }
          $valid[$point['id']] = $value;
      }
       return $valid;
   }

    /**
     * Controle du retour d'une restitution : memes enregistrements que les deux formulaires de la fiche.
     *
     * @param array{kind: string, items_id: int, date_device: ?string} $entry
     * @param array<mixed> $payload base, items (id de ligne => state, comment), accessories (id de ligne => 0 ou 1)
     * @return array{result: string, message: string, server?: array<string, mixed>}
     */
   private static function applyReturn(array $entry, array $payload): array {
       $sheet = self::sheetOrRefusal($entry);
      if (is_string($sheet)) {
          return self::refused($sheet);
      }
       $device = OfflineApp::sheetForDevice($sheet);
      if ($device['returns'] === null) {
          return self::refused(__('Le contrôle du retour n\'est plus modifiable sur cette feuille.', 'assetsign'));
      }
      if (self::text($payload, 'base') !== $device['returns']['base']) {
          return [
              'result'  => self::RESULT_CONFLICT,
              'message' => __('Le contrôle du retour de cette fiche a été modifié dans GLPI depuis que vous l\'avez emportée. Rien n\'a été remplacé : choisissez la version à garder.', 'assetsign'),
              'server'  => $device,
          ];
      }

       $controller = new AssetsignFormController();
       $messages = [];
       $items = self::returnedLines($device['returns']['items'], $payload['items'] ?? null);
      if ($items !== []) {
          $messages[] = $controller->saveReturnCheck($sheet, [
              'return_state'   => array_map(static fn (array $line): int => (int) self::text($line, 'state'), $items),
              'return_comment' => array_map(static fn (array $line): string => self::text($line, 'comment'), $items),
          ]);
      }
       $accessories = is_array($payload['accessories'] ?? null) ? $payload['accessories'] : [];
      if (array_intersect(array_column($device['returns']['accessories'], 'id'), array_keys($accessories)) !== []) {
          // Le formulaire attend toutes les lignes rendues : celles non touchees sans reseau gardent leur valeur.
          $returned = array_filter(
              $device['returns']['accessories'],
              static fn (array $line): bool => array_key_exists($line['id'], $accessories)
                  ? self::text($accessories, (string) $line['id']) === '1'
                  : $line['returned']
          );
          $messages[] = $controller->saveAccessoryReturn($sheet, ['returned_accessories' => array_column($returned, 'id')]);
      }
       self::trace($sheet, $entry['date_device'], __('Contrôle du retour saisi sans réseau.', 'assetsign'));

       return [
           'result'  => self::RESULT_DONE,
           'message' => sprintf(__('Fiche %1$s : %2$s', 'assetsign'), Assetsign::displayReference($sheet->fields), implode(' ', $messages)),
       ];
   }

    /**
     * Seulement les lignes encore sur la fiche, chacune avec un etat et un commentaire complets.
     *
     * @param list<array{id: int, name: string, serial: string, state: int, comment: string}> $lines
     * @return array<int, array{state: string, comment: string}>
     */
   private static function returnedLines(array $lines, mixed $values): array {
       $kept = [];
      foreach ($lines as $line) {
          $value = is_array($values) ? ($values[$line['id']] ?? null) : null;
         if (is_array($value)) {
             $kept[$line['id']] = [
                 'state'   => self::text($value + ['state' => $line['state']], 'state'),
                 'comment' => self::text($value + ['comment' => $line['comment']], 'comment'),
             ];
         }
      }
       return $kept;
   }

    /**
     * @param array{kind: string, items_id: int, date_device: ?string} $entry
     * @return array{result: string, message: string}
     */
   private static function applyPhoto(array $entry, ?string $photoPath, int $usersId): array {
       $sheet = self::sheetOrRefusal($entry);
      if (is_string($sheet)) {
          return self::refused($sheet);
      }
      if ($photoPath === null) {
          return self::refused(__('Échec de l\'envoi de la photo.', 'assetsign'));
      }
      try {
          ConditionPhoto::addToSheet($sheet, $photoPath, $usersId);
      } catch (\RuntimeException $e) {
          return self::refused($e->getMessage());
      }
       $sheet->refreshDamageAnnotationPdf();
       self::trace($sheet, $entry['date_device'], __('Photo prise sans réseau.', 'assetsign'));

       return ['result' => self::RESULT_DONE, 'message' => sprintf(__('Fiche %s : photo ajoutée.', 'assetsign'), Assetsign::displayReference($sheet->fields))];
   }

    /** Historique de la fiche : sa date est celle du serveur, l'heure de l'appareil est citee a cote. */
   public static function trace(Assetsign $sheet, ?string $deviceDate, string $what): void {
       $sheet->logMessage($what . ' ' . ($deviceDate !== null
           ? sprintf(__('Heure de l\'appareil : %s (non certifiée).', 'assetsign'), \Html::convDateTime($deviceDate))
           : __('Heure de l\'appareil inconnue.', 'assetsign')));
   }

   public static function install(Migration $migration): void {
       global $DB;

      if (!$DB->tableExists(self::TABLE)) {
          $migration->displayMessage('Création de la table ' . self::TABLE);
          $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `uuid` char(36) NOT NULL,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `kind` varchar(20) NOT NULL DEFAULT \'\',
                `items_id` int unsigned NOT NULL DEFAULT 0,
                `message` varchar(255) NOT NULL DEFAULT \'\',
                `date_device` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uuid` (`uuid`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
