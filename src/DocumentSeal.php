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

use GlpiPlugin\Assetsign\Seal\PdfSealer;
use GlpiPlugin\Assetsign\Seal\PdfSealReader;
use GlpiPlugin\Assetsign\Seal\SealMessages;
use GlpiPlugin\Assetsign\Seal\TimestampClient;
use Migration;

/**
 * Issue #375 : scellement de chaque PDF signé d'une fiche avec le certificat de l'organisation, en
 * toute dernière écriture (Pdf\SignatureStamper), et résultat enregistré par empreinte du fichier.
 *
 * Un échec ne lève jamais d'exception : le PDF signé, non scellé, est rendu tel quel, la signature de
 * la personne suit son cours, et l'échec est enregistré puis affiché (fiche, accueil des
 * administrateurs, contrôle d'intégrité).
 */
final class DocumentSeal
{
   public const TABLE = 'glpi_plugin_assetsign_documentseals';

   public const STATUS_SEALED       = 1;
   public const STATUS_NO_TIMESTAMP = 2; // scellé, mais l'horodatage demandé a échoué
   public const STATUS_FAILED       = 3;

   /** Échecs récents signalés sur la page d'accueil des administrateurs (jours). */
   public const FAILURE_ALERT_DAYS = 7;

   /**
    * Scelle si l'entité l'a activé.
    *
    * @param (\Closure(int, string): string)|null $stringCipher chiffrement d'un PDF protégé (PdfRenderingHelpers)
    * @return array{pdf: string, status: int, error: string, signer: string, fingerprint: string, time: ?string, authority: string}|null
    *         null : scellement non activé
    */
   public static function seal(string $pdf, int $entities_id, ?\Closure $stringCipher = null): ?array {
      try {
         $settings = SealSettings::getForEntity($entities_id);
      } catch (\Throwable $e) {
         return self::failure($pdf, 'technical', $e);
      }

      return $settings === null || (int) $settings['is_active'] !== 1 ? null : self::sealWith($settings, $pdf, $stringCipher);
   }

   /**
    * @param array<string, mixed> $settings ligne de SealSettings
    * @param (\Closure(int, string): string)|null $stringCipher
    * @return array{pdf: string, status: int, error: string, signer: string, fingerprint: string, time: ?string, authority: string}
    */
   public static function sealWith(array $settings, string $pdf, ?\Closure $stringCipher = null): array {
      try {
         $certificate = SealSettings::certificate($settings);
         $certificate->assertUsable();
         $url = (string) $settings['timestamp_url'];
         $client = $url !== '' ? new TimestampClient($url) : null;
         $sealed = (new PdfSealer($pdf, $stringCipher))->seal($certificate, $client !== null ? $client->request(...) : null);
         // Relu avant d'être gardé : un scellement faux ne remplace jamais le PDF signé.
         $check = PdfSealReader::verify($sealed['pdf']);

         $error = '';
         if ($client !== null && !$sealed['timestamped']) {
            $error = $client->getError() ?? 'timestamp_too_large';
         }

         return [
            'pdf'         => $sealed['pdf'],
            'status'      => $error === '' ? self::STATUS_SEALED : self::STATUS_NO_TIMESTAMP,
            'error'       => $error,
            'signer'      => $check['signer'],
            'fingerprint' => $check['fingerprint'],
            'time'        => $check['timestamp'] !== null ? date('Y-m-d H:i:s', $check['timestamp']->time->getTimestamp()) : null,
            'authority'   => $check['timestamp']->authority ?? '',
         ];
      } catch (\GlpiPlugin\Assetsign\Seal\SealException $e) {
         return self::failure($pdf, $e->reason, $e);
      } catch (\Throwable $e) {
         return self::failure($pdf, 'technical', $e);
      }
   }

   /**
    * PDF d'origine et cause de l'échec. Le journal ne reçoit ni message d'OpenSSL ni donnée : le code,
    * et l'endroit pour une erreur inattendue.
    *
    * @return array{pdf: string, status: int, error: string, signer: string, fingerprint: string, time: null, authority: string}
    */
   private static function failure(string $pdf, string $reason, \Throwable $e): array {
      \Toolbox::logInFile('assetsign', sprintf(
         "Scellement en échec : %s (%s, %s:%d)\n",
         $reason,
         $e::class,
         basename($e->getFile()),
         $e->getLine()
      ));

      return [
         'pdf'         => $pdf,
         'status'      => self::STATUS_FAILED,
         'error'       => $reason,
         'signer'      => '',
         'fingerprint' => '',
         'time'        => null,
         'authority'   => '',
      ];
   }

   /**
    * Scelle le PDF signé d'une fiche et enregistre le résultat. Renvoie le PDF à garder.
    *
    * @param (\Closure(int, string): string)|null $stringCipher
    */
   public static function sealSheet(Assetsign $assetsign, string $pdf, ?\Closure $stringCipher = null): string {
      global $DB;

      $result = self::seal($pdf, (int) $assetsign->fields['entities_id'], $stringCipher);
      if ($result === null) {
         return $pdf;
      }
      try {
         $DB->insert(self::TABLE, [
            'plugin_assetsign_assetsigns_id' => $assetsign->getID(),
            'document_hash'       => hash('sha256', $result['pdf']),
            'status'              => $result['status'],
            'error_code'          => $result['error'],
            'signer'              => $result['signer'],
            'fingerprint'         => $result['fingerprint'],
            'date_timestamp'      => $result['time'],
            'timestamp_authority' => $result['authority'],
            'date_creation'       => date('Y-m-d H:i:s'),
         ]);
      } catch (\Throwable $e) {
         // Le PDF scellé reste bon ; seul son affichage dans GLPI manquera.
         \Toolbox::logInFile('assetsign', sprintf("Scellement non enregistré : %s\n", $e::class));
      }

      return $result['pdf'];
   }

   /**
    * Scellements d'une fiche, par empreinte de document, prêts à afficher.
    *
    * @return array<string, array<string, mixed>>
    */
   public static function getForSheet(int $assetsigns_id): array {
      global $DB;

      $seals = [];
      if ($assetsigns_id <= 0) {
         return $seals;
      }
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_assetsign_assetsigns_id' => $assetsigns_id], 'ORDER' => 'id']) as $row) {
         $seals[(string) $row['document_hash']] = $row + [
            'failed'  => (int) $row['status'] === self::STATUS_FAILED,
            'partial' => (int) $row['status'] === self::STATUS_NO_TIMESTAMP,
            'message' => (string) $row['error_code'] !== '' ? SealMessages::label((string) $row['error_code']) : '',
         ];
      }

      return $seals;
   }

   /**
    * Contrôle d'intégrité d'un fichier dont l'empreinte est intacte.
    *
    * @param array<string, mixed>|null $seal ligne enregistrée au moment de la signature
    * @return string|null anomalie (IntegrityCheck::ANOMALY_*)
    */
   public static function checkFile(string $path, ?array $seal): ?string {
      if ($seal === null) {
         return null;
      }
      if ((int) $seal['status'] === self::STATUS_FAILED) {
         return IntegrityCheck::ANOMALY_SEAL_FAILED;
      }
      try {
         PdfSealReader::verify((string) file_get_contents($path), (string) $seal['fingerprint']);
      } catch (\GlpiPlugin\Assetsign\Seal\SealException) {
         return IntegrityCheck::ANOMALY_SEAL_INVALID;
      }

      return null;
   }

   /** Fiches de ces entités dont le scellement a échoué récemment. @param list<int> $entityIds */
   public static function countRecentFailures(array $entityIds): int {
      global $DB;

      if ($entityIds === [] || !$DB->tableExists(self::TABLE)) {
         return 0;
      }
      $sheets = Assetsign::getTable();

      return (int) ($DB->request([
         'COUNT'      => 'cpt',
         'FROM'       => self::TABLE,
         'INNER JOIN' => [$sheets => ['ON' => [self::TABLE => 'plugin_assetsign_assetsigns_id', $sheets => 'id']]],
         'WHERE'      => [
            self::TABLE . '.status'        => self::STATUS_FAILED,
            self::TABLE . '.date_creation' => ['>', date('Y-m-d H:i:s', time() - self::FAILURE_ALERT_DAYS * DAY_TIMESTAMP)],
            $sheets . '.entities_id'       => $entityIds,
            $sheets . '.is_deleted'        => 0,
         ],
      ])->current()['cpt'] ?? 0);
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . '` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
                `document_hash` char(64) NOT NULL DEFAULT \'\',
                `status` tinyint NOT NULL DEFAULT 0,
                `error_code` varchar(64) NOT NULL DEFAULT \'\',
                `signer` varchar(255) NOT NULL DEFAULT \'\',
                `fingerprint` char(64) NOT NULL DEFAULT \'\',
                `date_timestamp` timestamp NULL DEFAULT NULL,
                `timestamp_authority` varchar(255) NOT NULL DEFAULT \'\',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plugin_assetsign_assetsigns_id` (`plugin_assetsign_assetsigns_id`),
                KEY `document_hash` (`document_hash`),
                KEY `date_creation` (`date_creation`),
                CONSTRAINT `fk_documentseal_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
      }
   }
}
