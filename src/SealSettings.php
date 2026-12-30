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

use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Seal\SealCertificate;
use Migration;

/**
 * Issue #375 : réglages du scellement des PDF signés, une ligne par entité, à défaut ceux de l'entité
 * parente la plus proche. Désactivé par défaut.
 *
 * Table à part, et classe qui n'est volontairement pas un CommonDBTM : ni la recherche, ni l'API, ni
 * l'historique de GLPI, ni l'export de configuration (ConfigTransfer) n'y donnent accès. La clé
 * privée est chiffrée par la clé de GLPI (GLPIKey) ; le mot de passe du fichier importé ne sert qu'à
 * l'ouvrir et n'est jamais enregistré.
 */
final class SealSettings
{
   public const TABLE = 'glpi_plugin_assetsign_sealsettings';
   public const PAGE = '/plugins/assetsign/front/sealsettings.php';
   public const DEFAULT_ALERT_DAYS = 30;
   public const MAX_ALERT_DAYS = 365;

   /**
    * Colonne chiffrée, déclarée dans Hooks::SECURED_FIELDS (setup.php) pour que le changement de clé
    * de GLPI (security:change_key) la rechiffre.
    *
    * @return list<string>
    */
   public static function securedFields(): array {
      return [self::TABLE . '.private_key'];
   }

   /**
    * Ligne propre à l'entité, sinon celle de l'ancêtre le plus proche, sinon null.
    *
    * @return array<string, mixed>|null
    */
   public static function getForEntity(int $entities_id): ?array {
      global $DB;

      $candidates = [$entities_id, ...array_map('intval', array_values(getAncestorsOf('glpi_entities', $entities_id)))];
      if (!$DB->tableExists(self::TABLE)) {
         return null;
      }
      $row = $DB->request([
         'SELECT'     => self::TABLE . '.*',
         'FROM'       => self::TABLE,
         'INNER JOIN' => ['glpi_entities' => ['ON' => [self::TABLE => 'entities_id', 'glpi_entities' => 'id']]],
         'WHERE'      => [self::TABLE . '.entities_id' => $candidates],
         'ORDER'      => 'glpi_entities.level DESC',
         'LIMIT'      => 1,
      ])->current();

      return is_array($row) ? $row : null;
   }

   /** Certificat enregistré, clé déchiffrée. @param array<string, mixed> $row */
   public static function certificate(array $row): SealCertificate {
      if ((string) ($row['certificate'] ?? '') === '') {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('certificate_missing');
      }
      try {
         $key = (string) (new \GLPIKey())->decrypt((string) ($row['private_key'] ?? ''));
      } catch (\Throwable $e) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('key_unreadable', $e);
      }

      $chain = json_decode((string) ($row['chain'] ?? '[]'), true);

      return SealCertificate::fromPem(
         (string) $row['certificate'],
         $key,
         array_map('strval', array_values(is_array($chain) ? $chain : []))
      );
   }

   /**
    * Enregistre les réglages propres à l'entité. Rien n'est écrit s'il y a une erreur.
    *
    * @param array<string, mixed> $input is_active, timestamp_url, alert_days, remove_certificate, certificate_password
    * @param array<string, mixed>|null $file entrée de $_FILES
    * @return string|null code d'erreur (SealMessages), null si tout est enregistré
    */
   public static function save(int $entities_id, array $input, ?array $file = null): ?string {
      global $DB;

      $own = self::ownRow($entities_id);
      $url = trim((string) ($input['timestamp_url'] ?? ''));
      $error = $url === '' ? null : self::checkTimestampUrl($url);
      if ($error !== null) {
         return $error;
      }
      $values = [
         'timestamp_url' => $url,
         'alert_days'    => max(1, min(self::MAX_ALERT_DAYS, (int) ($input['alert_days'] ?? self::DEFAULT_ALERT_DAYS))),
         'users_id'      => (int) \Session::getLoginUserID(),
         'date_mod'      => date('Y-m-d H:i:s'),
      ];
      $hasCertificate = (string) ($own['certificate'] ?? '') !== '';
      try {
         if ($file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $values += self::readUpload($file, (string) ($input['certificate_password'] ?? ''));
            $hasCertificate = true;
         } else if (!empty($input['remove_certificate'])) {
            $values += ['certificate' => null, 'private_key' => null, 'chain' => null];
            $hasCertificate = false;
         }
      } catch (\GlpiPlugin\Assetsign\Seal\SealException $e) {
         return $e->reason;
      }
      $active = !empty($input['is_active']);
      if ($active && !$hasCertificate) {
         return 'certificate_missing';
      }
      $values['is_active'] = $active ? 1 : 0;

      if ($own === null) {
         $DB->insert(self::TABLE, $values + ['entities_id' => $entities_id, 'date_creation' => date('Y-m-d H:i:s')]);
      } else {
         $DB->update(self::TABLE, $values, ['id' => (int) $own['id']]);
      }
      self::logChange($entities_id, isset($values['certificate'])
         ? sprintf('certificat importé (empreinte %s)', SealCertificate::describe($values['certificate'])['fingerprint'])
         : ($active ? 'réglages enregistrés, scellement actif' : 'réglages enregistrés, scellement inactif'));

      return null;
   }

   /**
    * @param array<string, mixed> $file
    * @return array{certificate: string, private_key: string, chain: string}
    */
   private static function readUpload(array $file, #[\SensitiveParameter] string $password): array {
      $path = (string) ($file['tmp_name'] ?? '');
      $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
      if ((int) ($file['error'] ?? 0) !== UPLOAD_ERR_OK
         || !in_array($extension, ['p12', 'pfx'], true)
         || !is_file($path)
         || (int) filesize($path) > SealCertificate::MAX_FILE_BYTES
      ) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('file_not_pkcs12');
      }
      $certificate = SealCertificate::fromPkcs12((string) file_get_contents($path), $password);
      $certificate->assertUsable();

      return [
         'certificate' => $certificate->certificatePem,
         'private_key' => (new \GLPIKey())->encrypt($certificate->exportPrivateKey()),
         'chain'       => (string) json_encode($certificate->chain),
      ];
   }

   /** Mêmes contrôles que les autres adresses sortantes ; le nom n'est résolu qu'à l'appel. */
   public static function checkTimestampUrl(string $url): ?string {
      if (strlen($url) > 255) {
         return 'url_too_long';
      }
      $parts = parse_url($url);
      if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']))) {
         return 'url_credentials';
      }

      return Http::checkUrl($url, false);
   }

   /** Supprime les réglages propres de l'entité : ceux de l'entité parente s'appliquent de nouveau. */
   public static function deleteForEntity(int $entities_id): void {
      global $DB;

      if (self::ownRow($entities_id) !== null) {
         $DB->delete(self::TABLE, ['entities_id' => $entities_id]);
         self::logChange($entities_id, 'réglages propres supprimés');
      }
   }

   /** @return array<string, mixed>|null */
   private static function ownRow(int $entities_id): ?array {
      $row = self::getForEntity($entities_id);

      return $row !== null && (int) $row['entities_id'] === $entities_id ? $row : null;
   }

   /** Trace sans aucun secret : qui, quelle entité, quel certificat (empreinte publique). */
   private static function logChange(int $entities_id, string $what): void {
      \Toolbox::logInFile('assetsign', sprintf(
         "Scellement, entité %d, utilisateur %d : %s\n",
         $entities_id,
         (int) \Session::getLoginUserID(),
         $what
      ));
   }

   /**
    * Ce que l'écran peut montrer : ni clé, ni certificat complet.
    *
    * @return array<string, mixed>
    */
   public static function display(int $entities_id): array {
      $row = self::getForEntity($entities_id);
      $own = $row !== null && (int) $row['entities_id'] === $entities_id;
      $data = [
         'exists'        => $row !== null,
         'own'           => $own,
         'inherited_from' => $row !== null && !$own ? \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']) : '',
         'is_active'     => (int) ($row['is_active'] ?? 0) === 1,
         'timestamp_url' => (string) ($row['timestamp_url'] ?? ''),
         'alert_days'    => (int) ($row['alert_days'] ?? self::DEFAULT_ALERT_DAYS),
         'certificate'   => null,
         'state'         => 'missing',
         'days_left'     => 0,
      ];
      if ((string) ($row['certificate'] ?? '') === '') {
         return $data;
      }
      try {
         $data['certificate'] = SealCertificate::describe((string) $row['certificate']);
      } catch (\GlpiPlugin\Assetsign\Seal\SealException) {
         return $data;
      }
      $left = $data['certificate']['valid_to_time'] - time();
      $data['days_left'] = max(0, (int) floor($left / DAY_TIMESTAMP));
      $data['state'] = match (true) {
         $left < 0                                          => 'expired',
         $left < $data['alert_days'] * DAY_TIMESTAMP        => 'expiring',
         default                                            => 'valid',
      };

      return $data;
   }

   /**
    * Certificats périmés ou bientôt périmés des réglages actifs de ces entités.
    *
    * @param list<int> $entityIds
    * @return list<array{entities_id: int, entity: string, state: string, days_left: int, valid_to: string}>
    */
   public static function expiring(array $entityIds): array {
      global $DB;

      $alerts = [];
      if ($entityIds === [] || !$DB->tableExists(self::TABLE)) {
         return $alerts;
      }
      foreach ($DB->request(['SELECT' => 'entities_id', 'FROM' => self::TABLE, 'WHERE' => ['is_active' => 1, 'entities_id' => $entityIds]]) as $row) {
         $data = self::display((int) $row['entities_id']);
         if (in_array($data['state'], ['expired', 'expiring'], true)) {
            $alerts[] = [
               'entities_id' => (int) $row['entities_id'],
               'entity'      => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
               'state'       => $data['state'],
               'days_left'   => $data['days_left'],
               'valid_to'    => $data['certificate']['valid_to'],
            ];
         }
      }

      return $alerts;
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_active` tinyint NOT NULL DEFAULT 0,
                `certificate` text,
                `private_key` text,
                `chain` mediumtext,
                `timestamp_url` varchar(255) NOT NULL DEFAULT \'\',
                `alert_days` int unsigned NOT NULL DEFAULT ' . self::DEFAULT_ALERT_DAYS . ',
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`),
                KEY `date_mod` (`date_mod`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
