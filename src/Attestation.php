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

use Document;
use Document_Item;
use Glpi\Application\View\TemplateRenderer;
use Glpi\RichText\RichText;
use GlpiPlugin\Assetsign\Pdf\PdfLanguage;
use GlpiPlugin\Assetsign\Pdf\PdfRenderingHelpers;
use GlpiPlugin\Assetsign\Pdf\SignatureImageValidator;
use Html;
use Item_Ticket;
use Migration;
use NotificationEvent;
use Ticket;
use User;

/**
 * Issue #158 : attestation de détention d'une personne dans une campagne (Campaign). La liste du
 * matériel est figée au lancement (`items`, JSON) : la personne atteste ce que l'inventaire GLPI
 * lui attribuait à cette date. Deux réponses possibles, depuis sa propre session GLPI (lien de
 * l'e-mail ou page « Mes documents à signer », pour les personnes sans e-mail) :
 *
 * - confirmer et signer : PDF d'attestation signé (Document GLPI lié à l'attestation et au
 *   compte), empreinte SHA-256 conservée ;
 * - signaler un écart (matériel manquant, en trop ou inconnu) avec un commentaire : un ticket GLPI
 *   est ouvert au nom de la personne, rattaché au matériel listé, et le gestionnaire du parc qui a
 *   lancé la campagne est prévenu.
 *
 * Issue #670 : dans une campagne de confirmation du bureau, la réponse passe par OfficeConfirmation, sans
 * signature ni ticket ; `locations_id` et `location_name` gardent le lieu sur lequel porte la réponse.
 */
class Attestation extends Compat\Base\AttestationBase
{
   use Notification\NotifiedItemtype;
   use PdfRenderingHelpers;

   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

   public static function shortTypeName(int $nb = 0): string {
       return _n('Attestation de détention', 'Attestations de détention', $nb, 'assetsign');
   }

   /**
    * @return array<int, string>
    */
   public static function getStatusLabels(): array {
       return [
           CampaignLogic::ATTESTATION_PENDING     => __('En attente', 'assetsign'),
           CampaignLogic::ATTESTATION_CONFIRMED   => __('Confirmée', 'assetsign'),
           CampaignLogic::ATTESTATION_DISCREPANCY => __('Écart signalé', 'assetsign'),
           CampaignLogic::ATTESTATION_IGNORED     => __('Ignorée', 'assetsign'),
       ];
   }

   /**
    * @return array<string, string>
    */
   public static function getGapLabels(): array {
       return [
           CampaignLogic::GAP_MISSING => __('Je n\'ai plus un matériel de la liste', 'assetsign'),
           CampaignLogic::GAP_EXTRA   => __('Je détiens un matériel absent de la liste', 'assetsign'),
           CampaignLogic::GAP_UNKNOWN => __('Je ne reconnais pas un matériel de la liste', 'assetsign'),
       ];
   }

   /**
    * @return list<array{itemtype: string, items_id: int, type_label: string, name: string, serial: string, otherserial: string}>
    */
   public function getItems(): array {
       $items = json_decode((string) ($this->fields['items'] ?? ''), true);
      if (!is_array($items)) {
           return [];
      }
       // Issue #471 : le libelle de l'instantane est fige dans la langue du lancement de la
       // campagne (souvent le francais) ; il est recalcule depuis l'itemtype, dans la langue de
       // la session (ecran, PDF) ou du destinataire (e-mails).
       return array_values(array_map(
           static fn (array $item): array => ($item['itemtype'] ?? '') !== ''
               ? ['type_label' => Assetsign::getItemtypeLabel((string) $item['itemtype'])] + $item
               : $item,
           array_filter($items, 'is_array')
       ));
   }

   /**
    * Issue #631 : liste montrée à la personne, avec la valeur d'achat si l'entité l'a choisi. Une fois
    * signée, la liste garde les valeurs du jour de la signature.
    *
    * @return list<array<string, mixed>>
    */
   public function getItemsToSign(): array {
       $items = $this->getItems();
       return (int) $this->fields['status'] === CampaignLogic::ATTESTATION_PENDING && PurchaseValue::isShownFor((int) $this->fields['entities_id'])
           ? PurchaseValue::add($items)
           : $items;
   }

   /**
    * Issue #628 : la liste a pu être synchronisée depuis l'ouverture de la page.
    *
    * @param list<array<string, mixed>> $items
    * @param string|null $seen empreinte de la liste affichée ; null : pas d'écran (tests, appels internes)
    * @throws \RuntimeException la personne n'a pas la dernière liste sous les yeux
    */
   private function assertListSeen(array $items, ?string $seen): void {
      if ($seen !== null && !$this->isCharter() && !hash_equals(CampaignLogic::itemsFingerprint($items), $seen)) {
          throw new \RuntimeException(__('La liste a été mise à jour depuis l\'ouverture de la page : relisez-la, puis répondez de nouveau.', 'assetsign'));
      }
   }

   public function getCampaign(): ?Campaign {
       $campaign = new Campaign();
       return $campaign->getFromDB((int) $this->fields['plugin_assetsign_campaigns_id']) ? $campaign : null;
   }

   /**
    * Ouverte à une réponse : en attente et campagne encore ouverte.
    */
   public function isAnswerable(): bool {
       $campaign = $this->getCampaign();
       return (int) $this->fields['status'] === CampaignLogic::ATTESTATION_PENDING
           && $campaign !== null && $campaign->isOpen();
   }

   public function getUrl(): string {
       $base = rtrim($GLOBALS['CFG_GLPI']['url_base'] ?? '', '/');
       return $base . '/plugins/assetsign/front/attestation.form.php?id=' . $this->getID();
   }

   /**
    * @param array{ip?: string, user_agent?: string} $meta
    * @param string|null $seen empreinte de la liste affichée (CampaignLogic::itemsFingerprint())
    */
   public function confirm(string $signaturePngDataUrl, array $meta, ?string $seen = null): void {
      if (!$this->isAnswerable()) {
          throw new \RuntimeException(__('Cette attestation n\'attend plus de réponse.', 'assetsign'));
      }
       $this->assertSignable();
       $items = $this->getItemsToSign();
       $this->assertListSeen($items, $seen);
       SignatureImageValidator::assertValid($signaturePngDataUrl);

       $signedAt = date('Y-m-d H:i:s');
       $user = new User();
       $user->getFromDB((int) $this->fields['users_id']);
       $campaign = $this->getCampaign();
       $config = Config::getForEntity((int) $this->fields['entities_id']);
       $charterItem = $campaign?->getCharter();

       // Issue #208 : dans la langue de la personne qui atteste.
       $html = PdfLanguage::run(PdfLanguage::forUser((int) $this->fields['users_id']), fn (): string => TemplateRenderer::getInstance()->render('@assetsign/pdf/attestation.html.twig', [
           'html_lang'       => PdfLanguage::htmlLang(),
           // Issue #204 : charte figée au lancement de la campagne, déjà assainie (getCharterContent()).
           'is_charter'        => $campaign?->isCharter() ?? false,
           'is_terms'          => $campaign?->isTerms() ?? false,
           'charter_safe_html' => RichText::getSafeHtml((string) ($campaign?->fields['charter_content'] ?? '')),
           // Issue #517 : nom et révision de la charte signée.
           'charter_name'      => (string) ($charterItem?->fields['name'] ?? ''),
           'charter_revision'  => (string) ($campaign?->fields['charter_revision'] ?? ''),
           'company_name'    => (string) ($config->fields['company_name'] ?? ''),
           // Issue #481 : logo de l'entité (ou imposé par une entité parente), absent jusqu'ici.
           'logo_data_uri'   => $this->getLogoDataUri((int) $this->fields['entities_id']),
           'campaign_name'   => $campaign !== null ? (string) $campaign->fields['name'] : '',
           'user_name'       => trim(\formatUserName(0, $user->fields['name'] ?? '', $user->fields['realname'] ?? '', $user->fields['firstname'] ?? '')),
           // Libelle de type traduit a la lecture (getItems(), issue #471).
           'items'           => array_map(static fn (array $item): array => ['type_label' => Assetsign::getItemtypeLabel((string) ($item['itemtype'] ?? ''))] + $item, $items),
           'signature_image' => $signaturePngDataUrl,
           'signed_at'       => Html::convDateTime($signedAt),
           'ip_address'      => $meta['ip'] ?? '',
           // Issue #280 : titre GLPI du signataire (« Utilisateur » a defaut).
           'signer_title'    => Pdf\PdfMetadata::signerTitle($user->fields),
           // Issue #274 : en-tete de maitrise documentaire (null si desactive pour l'entite).
           'doc_header'      => Pdf\DocumentControlHeader::forEntity((int) $this->fields['entities_id']),
       ]));
       $binary = $this->renderPdf($html, (bool) ($config->fields['protect_pdf'] ?? false), Pdf\PdfMetadata::build(
           match (true) {
               $campaign?->isTerms() ?? false   => 'Conditions particulières',
               $campaign?->isCharter() ?? false => 'Charte informatique',
               default                          => 'Attestation de détention de matériel',
           },
           (int) $this->fields['entities_id'],
           Pdf\PdfMetadata::personName($user->fields)
       ));
       $documentsId = $this->storePdf($binary, $user, $campaign);

       $this->update([
           'id'             => $this->getID(),
           'status'         => CampaignLogic::ATTESTATION_CONFIRMED,
           'date_answered'  => $signedAt,
           'documents_id'   => $documentsId,
           'signature_hash' => hash('sha256', $binary),
           'ip_address'     => $meta['ip'] ?? '',
           // La liste du PDF, même si une synchronisation est passée pendant sa création.
           'items'          => json_encode($items),
       ]);
   }

   /**
    * @param list<string> $gaps types d'écart (CampaignLogic::GAP_*)
    */
   public function reportDiscrepancy(array $gaps, string $comment, ?string $seen = null): void {
      if (!$this->isAnswerable()) {
          throw new \RuntimeException(__('Cette attestation n\'attend plus de réponse.', 'assetsign'));
      }
       $this->assertSignable();
       $this->assertListSeen($this->getItemsToSign(), $seen);
      if ($this->isCharter()) {
          // Une charte se signe ou reste sans réponse (ticket des non-signataires à l'échéance).
          throw new \RuntimeException(__('Une charte informatique ne permet pas de signaler un écart.', 'assetsign'));
      }
       $gaps = CampaignLogic::sanitizeGaps($gaps);
       $comment = trim($comment);
      if ($comment === '') {
          throw new \RuntimeException(__('Décrivez l\'écart constaté : quel matériel, et ce qui ne correspond pas.', 'assetsign'));
      }

       $campaign = $this->getCampaign();
       $gapLabels = self::getGapLabels();
       // Issue #456 : entité des tickets du plugin si l'administrateur l'a réglée, sinon celle de
       // l'attestation ; sans profil sur cette entité, le déclarant est nommé dans la description.
       $entitiesId = TicketEntity::resolve((int) $this->fields['entities_id']);
       $content = TwigBlocks::content([
           TwigBlocks::p(sprintf(
               __('Écart d\'inventaire signalé lors de la campagne « %s ».', 'assetsign'),
               $campaign !== null ? $campaign->fields['name'] : ''
           )),
           $gaps !== [] ? TwigBlocks::list(array_map(static fn ($gap): string => $gapLabels[$gap], $gaps)) : null,
           TwigBlocks::lines($comment),
           TwigBlocks::p(__('Matériel listé :', 'assetsign')),
           TwigBlocks::list(array_map(
               static fn (array $item): string => trim($item['type_label'] . ' ' . $item['name'] . ' ' . $item['serial']),
               $this->getItems()
           )),
           ...TicketEntity::missingActorBlocks($entitiesId, [TicketEntity::ROLE_REQUESTER => (int) $this->fields['users_id']]),
       ]);

       $ticket = new Ticket();
       $ticketId = (int) $ticket->add([
           'name'                => sprintf(__('Écart d\'inventaire : %s', 'assetsign'), getUserName((int) $this->fields['users_id'])),
           'content'             => $content,
           'entities_id'         => $entitiesId,
           'type'                => Ticket::DEMAND_TYPE,
           '_users_id_requester' => (int) $this->fields['users_id'],
       ]);
      if ($ticketId > 0) {
         foreach ($this->getItems() as $item) {
             (new Item_Ticket())->add(['tickets_id' => $ticketId, 'itemtype' => $item['itemtype'], 'items_id' => $item['items_id']]);
         }
      }

       $this->update([
           'id'            => $this->getID(),
           'status'        => CampaignLogic::ATTESTATION_DISCREPANCY,
           'date_answered' => date('Y-m-d H:i:s'),
           'gaps'          => json_encode($gaps),
           'comment'       => $comment,
           'tickets_id'    => $ticketId,
       ]);
       NotificationEvent::raiseEvent('attestation_discrepancy', $this);
   }

   public function sendReminder(): void {
       $this->update([
           'id'                 => $this->getID(),
           'reminder_count'     => (int) $this->fields['reminder_count'] + 1,
           'date_last_reminder' => date('Y-m-d H:i:s'),
       ]);
       NotificationEvent::raiseEvent(($this->getCampaign()?->getEventPrefix() ?? 'attestation') . '_reminder', $this);
   }

   /** Issue #204 : attestation d'une campagne de charte informatique. */
   public function isCharter(): bool {
       return $this->getCampaign()?->isCharter() ?? false;
   }

   /** Issue #670 : confirmation du bureau d'appartenance. */
   public function isOffice(): bool {
       return $this->getCampaign()?->isOffice() ?? false;
   }

   /** @throws \RuntimeException la campagne ne se signe pas : la réponse passe par OfficeConfirmation */
   private function assertSignable(): void {
      if ($this->isOffice()) {
          throw new \RuntimeException(__('Cette demande porte sur votre bureau : répondez avec les boutons de la page.', 'assetsign'));
      }
   }

   private function storePdf(string $binary, User $user, ?Campaign $campaign): int {
       $tmpName = 'assetsign_attestation_' . bin2hex(random_bytes(16)) . '.pdf';
      if (file_put_contents(GLPI_TMP_DIR . '/' . $tmpName, $binary) === false) {
          return 0;
      }
       $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
       $document = new Document();
       $documentsId = (int) $document->add([
           'name'          => sprintf(
               match (true) {
                   $campaign?->isTerms() ?? false   => __('Conditions particulières signées - %s', 'assetsign'),
                   $campaign?->isCharter() ?? false => __('Charte informatique signée - %s', 'assetsign'),
                   default                          => __('Attestation de détention - %s', 'assetsign'),
               },
               $user->getFriendlyName()
           ),
           'entities_id'   => $this->fields['entities_id'],
           '_filename'     => [$tmpName],
           '_tag_filename' => [$tmpName],
       ]);
       // Messages techniques de Document::add() sans intérêt pour la personne qui atteste.
       $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      if ($documentsId > 0) {
         foreach ([[self::class, $this->getID()], ['User', $user->getID()]] as [$itemtype, $itemsId]) {
             (new Document_Item())->add(['documents_id' => $documentsId, 'itemtype' => $itemtype, 'items_id' => $itemsId]);
         }
      }
       return $documentsId;
   }

   public static function install(Migration $migration): void {
       global $DB;

       $table = self::getTable();
      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_campaigns_id` int unsigned NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `status` tinyint NOT NULL DEFAULT 0,
                `origin` tinyint NOT NULL DEFAULT 0,
                `added_reason` varchar(255) NOT NULL DEFAULT '',
                `users_id_added` int unsigned NOT NULL DEFAULT 0,
                `is_ignored_by_sync` tinyint NOT NULL DEFAULT 0,
                `ignored_reason` varchar(255) NOT NULL DEFAULT '',
                `users_id_ignored` int unsigned NOT NULL DEFAULT 0,
                `date_ignored` timestamp NULL DEFAULT NULL,
                `items` longtext,
                `date_items` timestamp NULL DEFAULT NULL,
                `gaps` text,
                `comment` text,
                `locations_id` int unsigned NOT NULL DEFAULT 0,
                `location_name` text,
                `locations_id_proposed` int unsigned NOT NULL DEFAULT 0,
                `users_id_applied` int unsigned NOT NULL DEFAULT 0,
                `date_applied` timestamp NULL DEFAULT NULL,
                `tickets_id` int unsigned NOT NULL DEFAULT 0,
                `documents_id` int unsigned NOT NULL DEFAULT 0,
                `signature_hash` varchar(64) NOT NULL DEFAULT '',
                `ip_address` varchar(255) NOT NULL DEFAULT '',
                `reminder_count` int unsigned NOT NULL DEFAULT 0,
                `date_last_reminder` timestamp NULL DEFAULT NULL,
                `date_answered` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_campaigns_id`, `users_id`),
                KEY `users_id` (`users_id`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
       // Issue #587 : personnes ajoutées ou ignorées après le lancement.
      if (!$DB->fieldExists($table, 'origin')) {
          $migration->addField($table, 'origin', "tinyint NOT NULL DEFAULT '0'", ['after' => 'status']);
          $migration->addField($table, 'added_reason', "varchar(255) NOT NULL DEFAULT ''", ['after' => 'origin']);
          $migration->addField($table, 'users_id_added', 'fkey', ['after' => 'added_reason']);
          $migration->addField($table, 'is_ignored_by_sync', "tinyint NOT NULL DEFAULT '0'", ['after' => 'users_id_added']);
          $migration->addField($table, 'ignored_reason', "varchar(255) NOT NULL DEFAULT ''", ['after' => 'is_ignored_by_sync']);
          $migration->addField($table, 'users_id_ignored', 'fkey', ['after' => 'ignored_reason']);
          $migration->addField($table, 'date_ignored', 'timestamp', ['after' => 'users_id_ignored']);
          $migration->migrationOneTable($table);
      }
       // Issue #628 : dernière synchronisation du matériel listé.
      if (!$DB->fieldExists($table, 'date_items')) {
          $migration->addField($table, 'date_items', 'timestamp', ['after' => 'items']);
          $migration->migrationOneTable($table);
      }
       // Issue #670 : lieu sur lequel porte la réponse, bureau proposé, correction appliquée.
      if (!$DB->fieldExists($table, 'locations_id')) {
          $migration->addField($table, 'locations_id', 'fkey', ['after' => 'comment']);
          $migration->addField($table, 'location_name', 'text', ['after' => 'locations_id']);
          $migration->addField($table, 'locations_id_proposed', 'fkey', ['after' => 'location_name']);
          $migration->addField($table, 'users_id_applied', 'fkey', ['after' => 'locations_id_proposed']);
          $migration->addField($table, 'date_applied', 'timestamp', ['after' => 'users_id_applied']);
          $migration->migrationOneTable($table);
      }
   }
}
