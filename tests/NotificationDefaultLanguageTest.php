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
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\Notification\TemplateLanguages;
use GlpiPlugin\Assetsign\NotificationTargetAttestation;
use Notification;
use Notification_NotificationTemplate;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Issue #473 : la traduction par défaut des modèles de notification du plugin est en anglais ; un
 * destinataire sans traduction propre (en_US) reçoit l'anglais, un francophone (fr_CA) le
 * français. La montée de version ne remplace qu'une traduction par défaut encore identique au
 * texte français livré. Aucun libellé traduit écrit en dur : les textes attendus sont lus dans les
 * traductions semées.
 */
final class NotificationDefaultLanguageTest extends AssetsignTestCase
{
   private const ITEMTYPES = [Assetsign::class, Attestation::class, Departure::class];

   /** @return list<NotificationTemplate> modèles d'e-mail des notifications du plugin */
   private function pluginTemplates(): array {
       global $DB;
       $templates = [];
      foreach ($DB->request(['FROM' => NotificationTemplate::getTable(), 'WHERE' => ['itemtype' => self::ITEMTYPES]]) as $row) {
          $template = new NotificationTemplate();
          $template->getFromDB((int) $row['id']);
          $templates[] = $template;
      }
       return $templates;
   }

   private function attestationTemplate(string $event): NotificationTemplate {
       $notification = new Notification();
       $this->assertTrue($notification->getFromDBByCrit(['itemtype' => Attestation::class, 'event' => $event]));
       $link = new Notification_NotificationTemplate();
       $this->assertTrue($link->getFromDBByCrit(['notifications_id' => $notification->getID(), 'mode' => Notification_NotificationTemplate::MODE_MAIL]));
       $template = new NotificationTemplate();
       $this->assertTrue($template->getFromDB((int) $link->fields['notificationtemplates_id']));
       return $template;
   }

   /** Remet le modèle dans l'état d'une version antérieure : français par défaut, sans fr_*. */
   private function backToFrenchDefault(NotificationTemplate $template, string $subjectSuffix = ''): array {
       global $DB;
       $french = $template->getByLanguage('fr_FR');
       $this->assertIsArray($french);
       $DB->delete(NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $template->getID(), 'language' => TemplateLanguages::FRENCH]);
       $DB->update(NotificationTemplateTranslation::getTable(), [
           'subject'      => $french['subject'] . $subjectSuffix,
           'content_html' => $french['content_html'],
       ], ['notificationtemplates_id' => $template->getID(), 'language' => '']);
       return $french;
   }

   public function testSeededLanguages(): void {
       $this->assertSame(
           ['' => 'en_GB', 'en_GB' => 'en_GB', 'es_ES' => 'es_ES', 'fr_FR' => 'fr_FR', 'fr_BE' => 'fr_FR', 'fr_CA' => 'fr_FR'],
           TemplateLanguages::rows(['en_GB', 'es_ES', 'fr_FR'])
       );
   }

   public function testRecipientWithoutOwnTranslationGetsEnglishAndFrenchSpeakersGetFrench(): void {
       $templates = $this->pluginTemplates();
       $this->assertNotSame([], $templates);
      foreach ($templates as $template) {
          $english = $template->getByLanguage('en_GB');
          $french = $template->getByLanguage('fr_FR');
          $this->assertIsArray($english);
          $this->assertIsArray($french);
          $this->assertNotSame($french['subject'], $english['subject'], (string) $template->fields['name']);
          $this->assertSame($english['subject'], $template->getByLanguage('en_US')['subject'], 'en_US : traduction par défaut, en anglais');
          $this->assertSame($english['subject'], $template->getByLanguage('pt_BR')['subject'], 'pt_BR : anglais');
          $this->assertSame($french['subject'], $template->getByLanguage('fr_CA')['subject'], 'fr_CA : français');
      }
   }

   public function testUpgradeMovesTheShippedFrenchDefaultToEnglish(): void {
       $template = $this->attestationTemplate('attestation_invitation');
       $english = $template->getByLanguage('en_GB');
       $french = $this->backToFrenchDefault($template);
       $this->assertSame($french['subject'], $template->getByLanguage('en_US')['subject'], 'état antérieur : français par défaut');

       NotificationTargetAttestation::install();

       $this->assertSame($english['subject'], $template->getByLanguage('en_US')['subject']);
       $this->assertSame($english['content_html'], $template->getByLanguage('en_US')['content_html']);
      foreach (TemplateLanguages::FRENCH as $language) {
          $this->assertSame($french['subject'], $template->getByLanguage($language)['subject'], $language);
      }
   }

   public function testUpgradeKeepsATemplateEditedByTheOrganisation(): void {
       global $DB;
       $template = $this->attestationTemplate('attestation_reminder');
       $french = $this->backToFrenchDefault($template, ' (PHPUnit modifié)');

       NotificationTargetAttestation::install();

       $this->assertSame($french['subject'] . ' (PHPUnit modifié)', $template->getByLanguage('en_US')['subject'], 'modèle modifié : non écrasé');
       $this->assertSame(0, count($DB->request([
           'FROM'  => NotificationTemplateTranslation::getTable(),
           'WHERE' => ['notificationtemplates_id' => $template->getID(), 'language' => TemplateLanguages::FRENCH],
       ])), 'aucune traduction française ajoutée par-dessus le texte de l\'organisation');
   }
}
