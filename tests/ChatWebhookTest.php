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

namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Notification\ChatWebhook;

/**
 * Issue #231 : avis dans Teams, Slack ou Mattermost. Aucun appel reseau ici : on verifie l'adresse
 * acceptee, le corps envoye a chaque outil, le chiffrement de l'adresse et l'absence d'avis tant
 * que rien n'est configure.
 */
final class ChatWebhookTest extends AssetsignTestCase
{
   public function testUrlMustBeHttpsAndNotTheServerItself(): void {
       $this->assertNull(ChatWebhook::validateUrl('https://hooks.slack.example/services/T000/B000/XXXX'));
       $this->assertNull(ChatWebhook::validateUrl('https://mattermost.example.org/hooks/abc'));
       $this->assertSame('https_required', ChatWebhook::validateUrl('http://hooks.slack.example/services/x'));
       $this->assertSame('https_required', ChatWebhook::validateUrl('pas une adresse'));
       $this->assertSame('forbidden_host', ChatWebhook::validateUrl('https://127.0.0.1/hook'));
       $this->assertSame('forbidden_host', ChatWebhook::validateUrl('https://localhost/hook'));
       $this->assertSame('forbidden_host', ChatWebhook::validateUrl('https://169.254.169.254/latest/meta-data'));
   }

   public function testPayloadPerTool(): void {
       $teams = ChatWebhook::payload('teams', 'Titre', 'Texte', 'https://glpi.example/mysignatures.php', 'Ouvrir');
       $card = $teams['attachments'][0]['content'];
       $this->assertSame('AdaptiveCard', $card['type']);
       $this->assertSame('https://glpi.example/mysignatures.php', $card['actions'][0]['url']);

       $slack = ChatWebhook::payload('slack', 'A <b>', 'Texte & co', 'https://glpi.example/x', 'Ouvrir');
       $this->assertSame("*A &lt;b&gt;*\nTexte &amp; co\n<https://glpi.example/x|Ouvrir>", $slack['text']);

       $mattermost = ChatWebhook::payload('mattermost', 'Titre', 'Texte', 'https://glpi.example/x', 'Ouvrir');
       $this->assertSame("**Titre**\nTexte\n[Ouvrir](https://glpi.example/x)", $mattermost['text']);
   }

   public function testWebhookUrlIsEncryptedAndKeptWhenLeftEmpty(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chat webhook');
       $url = 'https://hooks.slack.example/services/T000/B000/SECRET';

       Config::upsertForEntity($entityId, ['chat_webhook_format' => 'slack', 'chat_webhook_url' => $url, 'chat_on_send' => 1]);
       $stored = (string) Config::getForEntity($entityId)->fields['chat_webhook_url'];
       $this->assertNotSame($url, $stored, 'Jamais en clair en base.');
       $this->assertSame($url, ChatWebhook::decryptUrl($stored));

       Config::upsertForEntity($entityId, ['chat_webhook_format' => 'slack', 'chat_webhook_url' => '']);
       $this->assertSame($stored, (string) Config::getForEntity($entityId)->fields['chat_webhook_url'], 'Champ vide : adresse conservée.');

       Config::upsertForEntity($entityId, ['chat_webhook_format' => 'slack', 'chat_webhook_url' => 'http://insecure.example/x']);
       $this->assertSame($stored, (string) Config::getForEntity($entityId)->fields['chat_webhook_url'], 'Adresse refusée : rien ne change.');

       Config::upsertForEntity($entityId, ['chat_webhook_format' => 'unknown', 'chat_webhook_remove' => 1]);
       $config = Config::getForEntity($entityId);
       $this->assertSame('', (string) $config->fields['chat_webhook_url']);
       $this->assertSame('', (string) $config->fields['chat_webhook_format']);
   }

   /**
    * La colonne de l'adresse est declaree a GLPI : la commande de changement de cle
    * (security:change_key) ne rechiffre que les colonnes de GLPIKey::getFields(). Elle rechiffre aussi
    * une valeur vide, qui ne doit pas passer pour une adresse enregistree.
    */
   public function testWebhookUrlColumnFollowsTheGlpiKeyChange(): void {
       $this->assertSame([Config::getTable() . '.chat_webhook_url'], ChatWebhook::securedFields());
       $glpiFields = (new \GLPIKey())->getFields();
      foreach (ChatWebhook::securedFields() as $field) {
          $this->assertContains($field, $glpiFields, 'colonne declaree a GLPI par setup.php');
      }

       $this->assertFalse(ChatWebhook::isConfigured(''));
       $this->assertFalse(ChatWebhook::isConfigured((new \GLPIKey())->encrypt('')));
       $this->assertTrue(ChatWebhook::isConfigured(ChatWebhook::encryptUrl('https://hooks.slack.example/services/T/B/X')));
   }

   public function testNoNoticeWithoutConfiguredTool(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chat sans outil');
       $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

       $this->assertFalse(ChatWebhook::notify($assetsign, 'sent'));
       $this->assertFalse(ChatWebhook::notify($assetsign, 'reminder'));
   }

   /**
    * Adresse interne écrite directement en base (sans passer par l'enregistrement, qui la refuse) :
    * l'avis n'est jamais envoyé, à l'envoi comme à la relance. Sans l'option de l'événement,
    * rien n'est tenté.
    */
   public function testAnInternalAddressStoredInTheDatabaseIsNeverCalled(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Chat adresse interne');
       Config::upsertForEntity($entityId, ['chat_webhook_format' => 'mattermost', 'chat_on_send' => 1, 'chat_on_reminder' => 1]);
       $config = Config::getForEntity($entityId);
       $DB->update(Config::getTable(), ['chat_webhook_url' => ChatWebhook::encryptUrl('https://127.0.0.1/hooks/fictif')], ['id' => $config->getID()]);
       $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT, $this->createTestUser('Chloe', 'Avisfictive'));
       $DB->update(Assetsign::getTable(), ['date_sent' => date('Y-m-d H:i:s', strtotime('-3 days'))], ['id' => $assetsign->getID()]);
       $assetsign->getFromDB($assetsign->getID());

       $this->assertFalse(ChatWebhook::notify($assetsign, 'sent'));
       $this->assertFalse(ChatWebhook::notify($assetsign, 'reminder'));
       $this->assertFalse(ChatWebhook::send(Config::getForEntity($entityId), 'Titre', 'Texte'));
       // Le refus est écrit au journal, comme l'annonce le message d'échec de l'envoi de test.
       $log = (string) @file_get_contents(GLPI_LOG_DIR . '/assetsign.log');
       $this->assertStringContainsString('Webhook mattermost refusé avant envoi : forbidden_host', $log);
   }

   public function testAnUnknownFormatOrAMissingAddressSendsNothing(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Chat format inconnu');
       Config::upsertForEntity($entityId, ['chat_webhook_format' => 'slack', 'chat_on_send' => 1]);
       $config = Config::getForEntity($entityId);

       $this->assertFalse(ChatWebhook::send($config, 'Titre', 'Texte'), 'Aucune adresse enregistrée.');

       $DB->update(Config::getTable(), [
           'chat_webhook_url'    => ChatWebhook::encryptUrl('https://hooks.slack.example/services/T000/B000/XXXX'),
           'chat_webhook_format' => 'irc',
       ], ['id' => $config->getID()]);
       $this->assertFalse(ChatWebhook::send(Config::getForEntity($entityId), 'Titre', 'Texte'), 'Format inconnu.');
   }
}
