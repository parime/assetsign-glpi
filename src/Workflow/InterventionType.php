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

namespace GlpiPlugin\Assetsign\Workflow;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\TwigBlocks;

/**
 * Issue #536 : compte rendu d'intervention signe, rattache a un ticket. Variante du circuit des
 * fiches signees (gabarit par entite, PDF fige avec empreinte, lien de signature, signature sur
 * place, document GLPI) : la fiche porte sur le ticket (itemtype Ticket) et son contenu propre
 * (taches, duree, solution, reste a faire) vit dans InterventionReport.
 */
final class InterventionType implements WorkflowTypeInterface
{
   public function getId(): int {
       return Assetsign::TYPE_INTERVENTION;
   }

   public function getLabel(): string {
       return __('Compte rendu d\'intervention', 'assetsign');
   }

   public function getCanonicalLabel(): string {
       return 'Compte rendu d\'intervention';
   }

   public function getPdfHeadings(): array {
       return [
           'page_title'       => __('Compte rendu d\'intervention', 'assetsign'),
           'material_heading' => __('Intervention', 'assetsign'),
       ];
   }

   public function getDefaultTemplateContent(): array {
       // Pas de charte informatique : le compte rendu atteste une intervention, pas l'usage d'un
       // materiel.
       return [
           'content'         => TwigBlocks::render('workflow/default_texts.html.twig', 'intervention_content'),
           'charter_content' => '',
       ];
   }
}
