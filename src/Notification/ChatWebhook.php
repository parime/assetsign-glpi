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

namespace GlpiPlugin\Assetsign\Notification;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Config;

/**
 * Issue #231 : avis dans un outil de messagerie (Teams, Slack, Mattermost) par webhook entrant,
 * en plus des e-mails : a l'envoi d'une fiche et a chaque relance.
 *
 * Le message ne contient JAMAIS le lien de signature personnel (il porte un jeton secret et le
 * canal est partage) : seulement un lien vers « Mes signatures », qui exige la connexion du
 * beneficiaire. L'URL du webhook, qui vaut mot de passe, est chiffree en base (GLPIKey).
 * Un echec d'envoi est journalise et n'interrompt jamais l'envoi de la fiche ni la relance.
 *
 * Issue #591 : les webhooks natifs de GLPI (Configuration > Webhooks) ne peuvent pas remplacer cet
 * avis, en GLPI 11 (11.0.13) comme en GLPI 12 (12.0.0). Les types d'elements (Webhook::getAPIItemtypeData())
 * et les evenements (Webhook::getDefaultEventsList() : ajout, modification, suppression) sont des listes
 * ecrites dans le coeur, sans point d'extension, et Webhook::raise() ignore tout autre type.
 */
final class ChatWebhook
{
   public const FORMATS = ['teams', 'slack', 'mattermost'];

    /**
     * Colonne chiffree par GLPIKey, declaree dans Hooks::SECURED_FIELDS (setup.php) pour que la
     * commande de changement de cle de GLPI (security:change_key) la rechiffre.
     *
     * @return list<string>
     */
   public static function securedFields(): array {
       return [Config::getTable() . '.chat_webhook_url'];
   }

    /**
     * Vrai si une adresse est enregistree. La commande de changement de cle rechiffre aussi une
     * valeur vide : seule l'adresse dechiffree compte.
     */
   public static function isConfigured(string $stored): bool {
       return self::decryptUrl($stored) !== '';
   }

    /**
     * Code d'erreur si l'URL n'est pas acceptable, null sinon : https obligatoire (l'adresse vaut
     * mot de passe), puis les controles communs a tous les appels sortants (Compat\Http, #347 :
     * boucle locale, reseaux internes et metadonnees cloud refuses sauf autorisation de
     * l'administrateur). Le nom n'est resolu qu'a l'envoi.
     */
   public static function validateUrl(string $url): ?string {
       $parts = parse_url(trim($url));
      if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
          return 'https_required';
      }
       $refusal = Http::checkUrl(trim($url), false);
      if ($refusal === Http::ERROR_ALLOWLIST) {
          // Liste des adresses autorisees cote serveur de GLPI 11 (constante GLPI_SERVERSIDE_URL_ALLOWLIST).
          return Http::ERROR_ALLOWLIST;
      }
      if ($refusal !== null) {
          return 'forbidden_host';
      }
       return null;
   }

    /**
     * Corps JSON attendu par chaque outil.
     *
     * @return array<string, mixed>
     */
   public static function payload(string $format, string $title, string $text, string $url, string $button): array {
      if ($format === 'teams') {
          // Webhook des « Workflows » Teams : carte adaptative dans une piece jointe.
          return [
              'type'        => 'message',
              'attachments' => [[
                  'contentType' => 'application/vnd.microsoft.card.adaptive',
                  'content'     => [
                      '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', // NOSONAR : identifiant de schema de la doc Microsoft Adaptive Cards, jamais telecharge
                      'type'    => 'AdaptiveCard',
                      'version' => '1.4',
                      'body'    => [
                          ['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'wrap' => true],
                          ['type' => 'TextBlock', 'text' => $text, 'wrap' => true],
                      ],
                      'actions' => [['type' => 'Action.OpenUrl', 'title' => $button, 'url' => $url]],
                  ],
              ]],
          ];
      }
      if ($format === 'slack') {
          return ['text' => sprintf("*%s*\n%s\n<%s|%s>", self::slackEscape($title), self::slackEscape($text), $url, self::slackEscape($button))];
      }
       return ['text' => sprintf("**%s**\n%s\n[%s](%s)", $title, $text, $button, $url)];
   }

   public static function encryptUrl(string $url): string {
       return $url === '' ? '' : (new \GLPIKey())->encrypt($url);
   }

   public static function decryptUrl(string $stored): string {
       return $stored === '' ? '' : (string) (new \GLPIKey())->decrypt($stored);
   }

    /**
     * Avis pour une fiche : 'sent' (envoi) ou 'reminder' (relance).
     */
   public static function notify(Assetsign $assetsign, string $event): bool {
       $config = Config::getForEntity((int) $assetsign->fields['entities_id']);
       $enabled = $event === 'reminder' ? 'chat_on_reminder' : 'chat_on_send';
      if (empty($config->fields[$enabled]) || !in_array($config->fields['chat_webhook_format'] ?? '', self::FORMATS, true)) {
          return false;
      }

       $beneficiary = $assetsign->getBeneficiary();
       $name = trim(($beneficiary['firstname'] ?? '') . ' ' . ($beneficiary['realname'] ?? '')) ?: (string) ($beneficiary['name'] ?? '');
       $item = (string) ($assetsign->getTargetItem()['name'] ?? '');
      if ($event === 'reminder') {
          $title = __('Rappel : signature en attente', 'assetsign');
          $text = sprintf(
              __('La fiche « %1$s » de %2$s attend sa signature depuis le %3$s.', 'assetsign'),
              $item,
              $name,
              \Html::convDate((string) ($assetsign->fields['date_sent'] ?? ''))
          );
      } else {
          $title = __('Nouvelle fiche à signer', 'assetsign');
          $text = sprintf(__('La fiche « %1$s » attend la signature de %2$s.', 'assetsign'), $item, $name);
      }

       return self::send($config, $title, $text);
   }

    /**
     * Envoie un message ; vrai si l'outil l'a accepte (code HTTP 2xx).
     */
   public static function send(Config $config, string $title, string $text): bool {
       global $CFG_GLPI;

       $url = self::decryptUrl((string) ($config->fields['chat_webhook_url'] ?? ''));
       $format = (string) ($config->fields['chat_webhook_format'] ?? '');
      if ($url === '' || !in_array($format, self::FORMATS, true)) {
          return false;
      }
       // Adresse enregistrée puis refusée (liste GLPI_SERVERSIDE_URL_ALLOWLIST réglée après coup, par
       // exemple) : aucun appel réseau, cause écrite au journal comme pour un envoi en échec.
       $refusal = self::validateUrl($url);
      if ($refusal !== null) {
          \Toolbox::logInFile('assetsign', sprintf("Webhook %s refusé avant envoi : %s\n", $format, $refusal));
          return false;
      }
       $link = rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/assetsign/front/mysignatures.php';
       $error = '';
       $ok = Http::postJson($url, self::payload($format, $title, $text, $link, __('Ouvrir mes signatures', 'assetsign')), $error);
      if (!$ok) {
          \Toolbox::logInFile('assetsign', sprintf("Webhook %s refusé : %s\n", $format, $error));
      }
       return $ok;
   }

   private static function slackEscape(string $text): string {
       return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
   }
}
