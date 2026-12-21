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

use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\ServiceCatalog\ServiceCatalog;

/**
 * Issue #479 : comportement de « Signaler un problème » dans « Mon matériel », réglé par entité.
 *
 * - MODE_TICKET : le plugin crée le ticket lui-même (fonctionnement historique, par défaut) ;
 * - MODE_DISABLED : boutons masqués, signalement refusé côté serveur ;
 * - MODE_CATALOG : renvoi vers l'accueil du Catalogue de services de GLPI ;
 * - MODE_FORM : renvoi vers le formulaire du catalogue choisi pour le type de problème.
 *
 * Adresses du cœur (GLPI 11 et 12) : ServiceCatalog::getSearchURL() (« /ServiceCatalog ») et
 * Form::getServiceCatalogLink() (« /Form/Render/{id} »). Préremplissage : le rendu d'un formulaire
 * applique Question::setDefaultValueFromParameters() aux paramètres d'URL nommés par l'UUID d'une
 * question. Seules les questions de type « Élément » (QuestionTypeItem) acceptent un identifiant
 * de matériel ; le plugin le transmet à celles dont le type d'élément est celui du matériel.
 */
final class ReportRouting
{
   public const MODE_TICKET   = 0;
   public const MODE_DISABLED = 1;
   public const MODE_CATALOG  = 2;
   public const MODE_FORM     = 3;

   public const MODES = [self::MODE_TICKET, self::MODE_DISABLED, self::MODE_CATALOG, self::MODE_FORM];

   /** Colonne de configuration du formulaire, par type de problème (MyEquipment::PROBLEM_*). */
   public const FORM_FIELDS = [
      MyEquipment::PROBLEM_BREAKDOWN => 'report_form_breakdown',
      MyEquipment::PROBLEM_DAMAGE    => 'report_form_damage',
      MyEquipment::PROBLEM_LOSS      => 'report_form_loss',
      MyEquipment::PROBLEM_THEFT     => 'report_form_theft',
   ];

   public static function normalizeMode(mixed $mode): int {
       $mode = (int) $mode;
       return in_array($mode, self::MODES, true) ? $mode : self::MODE_TICKET;
   }

    /** @return array<int, string> */
   public static function getModes(): array {
       return [
           self::MODE_TICKET   => __('Créer directement un ticket (fonctionnement actuel)', 'assetsign'),
           self::MODE_DISABLED => __('Désactiver le signalement', 'assetsign'),
           self::MODE_CATALOG  => __('Renvoyer vers l\'accueil du Catalogue de services', 'assetsign'),
           self::MODE_FORM     => __('Renvoyer vers un formulaire du Catalogue de services selon le problème', 'assetsign'),
       ];
   }

    /** Mode en vigueur pour une entité (réglage de l'entité, sinon hérité). */
   public static function modeForEntity(int $entitiesId): int {
       return self::normalizeMode(Config::getForEntity($entitiesId)->fields['report_mode'] ?? self::MODE_TICKET);
   }

   public static function catalogUrl(): string {
       return ServiceCatalog::getSearchURL();
   }

    /**
     * Formulaire utilisable pour un renvoi : il existe, il est actif, ni brouillon ni supprimé.
     */
   public static function usableForm(int $formsId): ?Form {
      if ($formsId <= 0) {
          return null;
      }
       $form = Form::getById($formsId);
      if (!$form instanceof Form) {
          return null;
      }
      if (empty($form->fields['is_active']) || !empty($form->fields['is_deleted']) || !empty($form->fields['is_draft'])) {
          return null;
      }
       return $form;
   }

    /**
     * Paramètres d'URL qui préremplissent les questions « Élément » du formulaire dont le type
     * d'élément est celui du matériel. Le nom d'un paramètre est l'UUID de la question, points
     * remplacés par des soulignés (PHP les remplace ainsi à la lecture, le cœur fait de même).
     *
     * @return array<string, string>
     */
   public static function prefillParameters(Form $form, string $itemtype, int $itemsId): array {
       $parameters = [];
      foreach ($form->getQuestions() as $question) {
          $type = $question->getQuestionType();
         if (!$type instanceof QuestionTypeItem || $type->getDefaultValueItemtype($question) !== $itemtype) {
             continue;
         }
          $parameters[str_replace('.', '_', (string) $question->fields['uuid'])] = (string) $itemsId;
      }
       return $parameters;
   }

    /**
     * Adresse vers laquelle renvoyer le déclarant, selon le mode de l'entité. Un formulaire non
     * choisi, supprimé ou désactivé renvoie vers l'accueil du catalogue (noté dans le journal).
     *
     * @param array{itemtype: string, items_id: int} $item matériel du déclarant (déjà vérifié)
     */
   public static function redirectUrl(int $entitiesId, string $problem, array $item): string {
       $config = Config::getForEntity($entitiesId);
      if (self::normalizeMode($config->fields['report_mode'] ?? self::MODE_TICKET) !== self::MODE_FORM) {
          return self::catalogUrl();
      }
       $field = self::FORM_FIELDS[$problem] ?? null;
       $formsId = $field !== null ? (int) ($config->fields[$field] ?? 0) : 0;
       $form = self::usableForm($formsId);
      if ($form === null) {
         if ($formsId > 0) {
             \Toolbox::logInFile('assetsign', sprintf("Signalement : formulaire #%d introuvable ou inactif, renvoi vers le catalogue\n", $formsId), true);
         }
          return self::catalogUrl();
      }
       $parameters = self::prefillParameters($form, $item['itemtype'], (int) $item['items_id']);
       $url = $form->getServiceCatalogLink();
       return $parameters === [] ? $url : $url . '?' . http_build_query($parameters);
   }
}
