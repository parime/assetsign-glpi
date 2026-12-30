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
 * Preuve de signature, independante du prestataire utilise.
 * Une ligne par signature (Assetsign OU Maintenance) : horodatage, empreinte du
 * PDF final, metadonnees de preuve fournies par le prestataire (certificat,
 * journal de consultation...).
 *
 * Rattachee a EXACTEMENT UNE fiche parente parmi trois possibles (colonnes
 * `plugin_assetsign_assetsigns_id`/`plugin_assetsign_maintenances_id`/
 * `plugin_assetsign_movements_id`, toutes nullables), meme convention que
 * DamageMarker (cf. sa docblock de classe) :
 * - Assetsign : beneficiaire, via le flux jeton + page de signature publique
 *   (front/sign.php), preuve enregistree par markSigned().
 * - Maintenance : technicien deja authentifie, signature directement sur le
 *   formulaire de creation (pas de jeton, pas d'email), preuve enregistree
 *   par Maintenance::createWithChecklist() quand la signature est activee
 *   pour l'entite (Config::enable_maintenance_signature).
 * - Movement (issue #75) : meme patron que Maintenance (personne deja
 *   authentifiee, pas de jeton, pas d'email), preuve enregistree par
 *   Movement::create() quand la signature est activee pour l'entite
 *   (Config::enable_movement_signature).
 */
class Signature extends Compat\Base\SignatureBase
{
   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

    /** Methodes de signature : tracee a l'ecran, nom tape (#275), a la main sur papier (#276). */
   public const METHOD_DRAWN = 'drawn';
   public const METHOD_TYPED = 'typed';
   public const METHOD_PAPER = 'paper';

    /** Issue #506 : preuve de la signature du technicien de la fiche (cf. TechnicianSignature). */
   public const ROLE_TECHNICIAN = 'technician';

    /** Issue #553 : signature sans compte GLPI, identité vérifiée par un code (envoyé par e-mail ou donné par le technicien). */
   public const IDENTITY_CODE_EMAIL = 'code_email';
   public const IDENTITY_CODE_TEAM  = 'code_team';

   public static function recordProofForAssetsign(Assetsign $assetsign, array $proof): int {
       return self::insertProof(['plugin_assetsign_assetsigns_id' => $assetsign->getID()], $proof);
   }

   public static function recordProofForMaintenance(Maintenance $maintenance, array $proof): int {
       return self::insertProof(['plugin_assetsign_maintenances_id' => $maintenance->getID()], $proof);
   }

   public static function recordProofForMovement(Movement $movement, array $proof): int {
       return self::insertProof(['plugin_assetsign_movements_id' => $movement->getID()], $proof);
   }

   private static function insertProof(array $parentColumn, array $proof): int {
       global $DB;

       return $DB->insert(self::getTable(), $parentColumn + [
           'signer_name'   => $proof['signer_name'] ?? null,
           'signer_email'  => $proof['signer_email'] ?? null,
           'ip_address'    => $proof['ip_address'] ?? null,
           'user_agent'    => $proof['user_agent'] ?? null,
           'document_hash' => $proof['document_hash'] ?? null,
           'signed_at'     => $proof['signed_at'] ?? date('Y-m-d H:i:s'),
           // Signature sur place (issue #152) : technicien en presence duquel la signature a ete
           // recueillie, vide pour une signature faite par le signataire depuis sa propre session.
           'witness_name'  => $proof['witness_name'] ?? null,
           'signature_method' => in_array($proof['signature_method'] ?? '', [self::METHOD_TYPED, self::METHOD_PAPER], true)
               ? $proof['signature_method']
               : self::METHOD_DRAWN,
           // Issue #506 : role du signataire ('technician' pour le technicien de la fiche ; vide pour
           // le beneficiaire et le responsable, distingues par leur ordre comme avant).
           'signer_role'   => ($proof['signer_role'] ?? '') === self::ROLE_TECHNICIAN ? self::ROLE_TECHNICIAN : '',
           // Issue #553 : vide pour toute signature faite avec un compte GLPI ou sur papier.
           'identity_check' => in_array($proof['identity_check'] ?? '', [self::IDENTITY_CODE_EMAIL, self::IDENTITY_CODE_TEAM], true)
               ? $proof['identity_check']
               : '',
           'date_creation' => date('Y-m-d H:i:s'),
       ]) ? $DB->insertId() : 0;
   }

    /** Preuve de signature la plus recente pour une remise, ou null si non signee. */
   public static function getForAssetsign(int $assetsigns_id): ?array {
       return self::getMostRecent(['plugin_assetsign_assetsigns_id' => $assetsigns_id]);
   }

    /**
     * TOUTES les preuves de signature d'une remise, de la plus ancienne a la
     * plus recente (issue #143, signatures multiples) : contrairement a
     * getForAssetsign() ci-dessus (une seule, la plus recente), necessaire
     * des qu'une contre-signature est possible - deux lignes existent alors
     * (beneficiaire puis responsable), la plus recente seule ne suffit plus
     * a rendre compte de qui a signe quoi.
     *
     * @return array<int, array<string, mixed>>
     */
   public static function getAllForAssetsign(int $assetsigns_id): array {
       global $DB;
       return iterator_to_array($DB->request([
           'FROM'  => self::getTable(),
           'WHERE' => ['plugin_assetsign_assetsigns_id' => $assetsigns_id],
           // id en second : deux signatures dans la meme seconde gardent leur ordre reel.
           'ORDER' => ['date_creation ASC', 'id ASC'],
       ]));
   }

    /** Preuve de signature la plus recente pour une fiche de maintenance, ou null si non signee. */
   public static function getForMaintenance(int $maintenances_id): ?array {
       return self::getMostRecent(['plugin_assetsign_maintenances_id' => $maintenances_id]);
   }

    /** Preuve de signature la plus recente pour un mouvement, ou null si non signe. */
   public static function getForMovement(int $movements_id): ?array {
       return self::getMostRecent(['plugin_assetsign_movements_id' => $movements_id]);
   }

   private static function getMostRecent(array $criteria): ?array {
       global $DB;
       $rows = iterator_to_array($DB->request([
           'FROM'  => self::getTable(),
           'WHERE' => $criteria,
           'ORDER' => 'date_creation DESC',
           'LIMIT' => 1,
       ]));
       return count($rows) ? reset($rows) : null;
   }

   public static function install(Migration $migration): void {
       global $DB;
       $table = self::getTable();

      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          // plugin_assetsign_assetsigns_id NULLABLE des la creation (pas seulement
          // sur les installations mises a jour ci-dessous) : une ligne peut
          // desormais appartenir a une Maintenance a la place, cf. commentaire
          // de classe. Meme schema, que l'installation soit neuve ou mise a jour.
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_assetsigns_id` int unsigned DEFAULT NULL,
                `plugin_assetsign_maintenances_id` int unsigned DEFAULT NULL,
                `plugin_assetsign_movements_id` int unsigned DEFAULT NULL,
                `signer_name` varchar(255) DEFAULT NULL,
                `signer_email` varchar(255) DEFAULT NULL,
                `ip_address` varchar(46) DEFAULT NULL,
                `user_agent` varchar(512) DEFAULT NULL,
                `document_hash` char(64) DEFAULT NULL,
                `signed_at` timestamp NULL DEFAULT NULL,
                `witness_name` varchar(255) DEFAULT NULL,
                `signature_method` varchar(20) NOT NULL DEFAULT 'drawn',
                `signer_role` varchar(20) NOT NULL DEFAULT '',
                `identity_check` varchar(20) NOT NULL DEFAULT '',
                `date_creation` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `plugin_assetsign_assetsigns_id` (`plugin_assetsign_assetsigns_id`),
                KEY `plugin_assetsign_maintenances_id` (`plugin_assetsign_maintenances_id`),
                KEY `plugin_assetsign_movements_id` (`plugin_assetsign_movements_id`),
                CONSTRAINT `fk_signature_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_signature_maintenance` FOREIGN KEY (`plugin_assetsign_maintenances_id`) REFERENCES `glpi_plugin_assetsign_maintenances` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_signature_movement` FOREIGN KEY (`plugin_assetsign_movements_id`) REFERENCES `glpi_plugin_assetsign_movements` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      } else {
          // Audit code mort : 'provider'/'provider_reference'/'proof_data'
          // n'etaient jamais lus (seuls signer_name/signer_email/ip_address/
          // user_agent/document_hash/signed_at sont affiches, cf.
          // assetsign_form.html.twig) : provider_reference en particulier ne
          // recevait jamais que null, CanvasProvider (seul fournisseur reel)
          // ne renseignant pas de reference externe.
         foreach (['provider', 'provider_reference', 'proof_data'] as $obsoleteField) {
            if ($DB->fieldExists($table, $obsoleteField)) {
               $migration->dropField($table, $obsoleteField);
            }
         }

          // Installation existante (mise a jour depuis une version qui ne
          // connaissait que les preuves de Assetsign) : meme demarche que
          // DamageMarker::install() (assouplir la contrainte NOT NULL
          // d'origine, puis ajouter la nouvelle colonne + sa cle etrangere),
          // en SQL brut execute IMMEDIATEMENT (pas via Migration::addField(),
          // qui met la modification en FILE D'ATTENTE jusqu'a la toute fin de
          // l'installation, cf. le commentaire equivalent dans DamageMarker::
          // install() pour le piege deja rencontre).
         // Signature sur place (issue #152) : technicien temoin, cf. insertProof().
         // Ajoutee AVANT signature_method, qui se place apres elle : une base
         // anterieure a #152 echouait sinon sur "Unknown column 'witness_name'".
         if (!$DB->fieldExists($table, 'witness_name')) {
             $migration->addField($table, 'witness_name', 'string', ['after' => 'signed_at', 'null' => true]);
             $migration->migrationOneTable($table);
         }
         // Issue #275 : methode de signature (trace ou nom tape), ajoutee immediatement.
         if (!$DB->fieldExists($table, 'signature_method')) {
             $DB->doQuery("ALTER TABLE `$table` ADD `signature_method` varchar(20) NOT NULL DEFAULT 'drawn' AFTER `witness_name`");
         }
         // Issue #506 : role du signataire (vide pour toutes les preuves existantes).
         if (!$DB->fieldExists($table, 'signer_role')) {
             $DB->doQuery("ALTER TABLE `$table` ADD `signer_role` varchar(20) NOT NULL DEFAULT '' AFTER `signature_method`");
         }
         // Issue #553 : signature sans compte GLPI, identité vérifiée par un code.
         if (!$DB->fieldExists($table, 'identity_check')) {
             $DB->doQuery("ALTER TABLE `$table` ADD `identity_check` varchar(20) NOT NULL DEFAULT '' AFTER `signer_role`");
         }
         if (!$DB->fieldExists($table, 'plugin_assetsign_maintenances_id')) {
             $migration->displayMessage("Mise à jour de $table pour les preuves de signature de Maintenance");
             $DB->doQuery("ALTER TABLE `$table` MODIFY `plugin_assetsign_assetsigns_id` int unsigned DEFAULT NULL");
             $DB->doQuery("ALTER TABLE `$table` ADD COLUMN `plugin_assetsign_maintenances_id` int unsigned DEFAULT NULL AFTER `plugin_assetsign_assetsigns_id`");
             $DB->doQuery("ALTER TABLE `$table` ADD KEY `plugin_assetsign_maintenances_id` (`plugin_assetsign_maintenances_id`)");
             $DB->doQuery("ALTER TABLE `$table` ADD CONSTRAINT `fk_signature_maintenance` FOREIGN KEY (`plugin_assetsign_maintenances_id`) REFERENCES `glpi_plugin_assetsign_maintenances` (`id`) ON DELETE CASCADE");
         }

         // Installation existante ne connaissant pas encore les preuves de
         // signature de Movement (issue #75) : meme demarche que ci-dessus pour
         // Maintenance, en SQL brut execute IMMEDIATEMENT (Migration::addField()
         // met la modification en FILE D'ATTENTE jusqu'a la toute fin de
         // l'installation, cf. le commentaire equivalent plus haut) - necessaire
         // ici pour que la contrainte de cle etrangere vers
         // glpi_plugin_assetsign_movements (creee juste avant, cf. hook.php) soit
         // ajoutee dans la MEME requete que la colonne, sans depende de l'ordre
         // d'execution d'une file d'attente.
         if (!$DB->fieldExists($table, 'plugin_assetsign_movements_id')) {
             $migration->displayMessage("Mise à jour de $table pour les preuves de signature de mouvement");
             $DB->doQuery("ALTER TABLE `$table` ADD COLUMN `plugin_assetsign_movements_id` int unsigned DEFAULT NULL AFTER `plugin_assetsign_maintenances_id`");
             $DB->doQuery("ALTER TABLE `$table` ADD KEY `plugin_assetsign_movements_id` (`plugin_assetsign_movements_id`)");
             $DB->doQuery("ALTER TABLE `$table` ADD CONSTRAINT `fk_signature_movement` FOREIGN KEY (`plugin_assetsign_movements_id`) REFERENCES `glpi_plugin_assetsign_movements` (`id`) ON DELETE CASCADE");
         }
      }
   }
}
