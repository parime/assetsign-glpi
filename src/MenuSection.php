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

use Glpi\Application\View\TemplateRenderer;
use Session;

/**
 * Issue #330 : organisation des sous-pages de l'unique entrée Parc > AssetSign (Menu).
 *
 * Six rubriques, chacune avec ses pages : Attributions (attributions, mouvements, départs,
 * retours en attente, campagnes d'attestation, refacturation), Dotations (issue #611, affichée une fois un profil créé),
 * Chartes (droit propre), Attestations d'effacement, Fiches de maintenance (droit propre,
 * Profile::RIGHT_MAINTENANCE) et Pilotage du parc (tableau de bord RSE, quantités, renouvellement, contrôle
 * d'intégrité, export des documents signés, inventaire physique, échéances). Chaque
 * page déclare elle-même son entrée et son droit (getMenuContent()) : une page, et une rubrique
 * sans page visible, n'apparaissent pas pour qui n'a pas le droit.
 */
final class MenuSection
{
    /**
     * @return array<string, array{label: string, icon: string, pages: list<class-string>}>
     */
   public static function groups(): array {
       return [
           'attributions' => [
               'label' => Assetsign::shortTypeName(2),
               'icon'  => Assetsign::getIcon(),
               // Issue #507 : matériel à récupérer, à côté des départs.
               // Issue #514 : refacturation, calculée sur les attributions signées.
               // Issue #323 : retours en attente, avant le matériel à récupérer (page masquée tant que
               // le suivi des retours n'est pas activé). 7 pages au plus : l'export des documents signés
               // est à côté du contrôle d'intégrité.
               'pages' => [Assetsign::class, Movement::class, Departure::class, ReturnShipment::class, Recovery::class, Campaign::class, UsageReport::class],
           ],
           // Issue #611 : matériel attendu et trouvé, par personne ou par lieu.
           // Issue #673 : regroupements de ces personnes et de ces lieux (Pilotage du parc a déjà ses 7 pages).
           'equipment' => [
               'label' => self::equipmentLabel(),
               'icon'  => self::menuOf(EquipmentAllocation::class) === null ? GroupingReport::getIcon() : EquipmentAllocation::getIcon(),
               'pages' => [EquipmentAllocation::class, GroupingReport::class],
           ],
           // Issue #606 : chartes atteintes d'un clic depuis toutes les pages d'AssetSign.
           'charters' => [
               'label' => Charter::shortTypeName(2),
               'icon'  => Charter::getIcon(),
               'pages' => [Charter::class],
           ],
           // Issue #326 : sortie du parc (effacement) et saisie d'un materiel (chaine de possession).
           'wipe' => [
               'label' => __('Sortie et saisie', 'assetsign'),
               'icon'  => WipeAttestation::getIcon(),
               // Issue #372 : demandes de sortie du parc (page masquee tant que l'approbation n'est pas activee).
               'pages' => [WipeAttestation::class, DisposalRequest::class, CustodyCase::class],
           ],
           'maintenance' => [
               // Issue #611 : libellé court, pour que les six rubriques tiennent sur une ligne.
               'label' => __('Maintenance', 'assetsign'),
               'icon'  => Maintenance::getIcon(),
               'pages' => [Maintenance::class],
           ],
           'fleet' => [
               'label' => __('Pilotage du parc', 'assetsign'),
               'icon'  => 'ti ti-chart-pie',
               // Issue #374 : calendrier des échéances, lu avec le pilotage du parc.
               // Issue #554 : quantités et stock.
               'pages' => [CsrDashboard::class, StockOverview::class, Renewal::class, IntegrityCheck::class, ProofExport::class, PhysicalInventory::class, Deadline::class],
           ],
           // Issue #377 : application mobile du technicien (rubrique masquée tant que l'option n'est pas activée).
           'mobile' => [
               'label' => __('Mobile', 'assetsign'),
               'icon'  => OfflineApp::getIcon(),
               'pages' => [OfflineApp::class],
           ],
       ];
   }

   /** La rubrique porte le nom des pages qu'elle contient vraiment : chacune dépend de son réglage. */
   private static function equipmentLabel(): string {
      if (self::menuOf(GroupingReport::class) === null) {
          return EquipmentAllocation::getTypeName();
      }

       return self::menuOf(EquipmentAllocation::class) === null
           ? GroupingReport::getTypeName()
           : __('Organisation', 'assetsign');
   }

    /**
     * Issue #336 : encadré d'aide « À quoi sert cette page ? » de chaque sous-page (charte
     * commune, section 8) : identifiant court (choix replié mémorisé), but de la page, ce qui est
     * attendu de l'utilisateur.
     *
     * @return array<class-string, array{page: string, purpose: string, expected: string}>
     */
   public static function helpTexts(): array {
       return [
           Assetsign::class => [
               'page'     => 'attributions',
               'purpose'  => __('Toutes les fiches d\'attribution du parc (remise, restitution, don, vente, destruction) et leur état de signature. Le plugin crée la fiche quand un matériel est affecté ou repris dans GLPI.', 'assetsign'),
               'expected' => __('Suivez les fiches en attente de signature : copiez un nouveau lien, relancez ou annulez au besoin. « Nouvelle attribution » crée une fiche à la main pour un matériel.', 'assetsign'),
           ],
           Movement::class => [
               'page'     => 'movements',
               'purpose'  => __('Les déplacements physiques de matériel sans bénéficiaire à faire signer : transfert entre sites, retour au stock, envoi en réparation.', 'assetsign'),
               'expected' => __('Enregistrez chaque déplacement avec son lieu de départ, sa destination et sa date ; il apparaît ensuite dans le passeport du matériel.', 'assetsign'),
           ],
           Departure::class => [
               'page'     => 'departures',
               'purpose'  => __('Les dossiers de départ des salariés : tout le matériel à restituer par une même personne, signé en une seule fois.', 'assetsign'),
               'expected' => __('Suivez l\'avancement des signatures et relancez si besoin. Un départ se prépare depuis l\'onglet AssetSign du compte de la personne.', 'assetsign'),
           ],
           ReturnShipment::class => [
               'page'     => 'returnshipments',
               'purpose'  => __('Le matériel dont le retour est demandé et pas encore contrôlé, du plus ancien au plus récent : en main propre, par colis ou déposé sur site.', 'assetsign'),
               'expected' => __('Ouvrez un retour pour enregistrer sa réception, contrôler chaque élément et terminer le contrôle. Un retour se demande depuis une fiche de restitution ou un dossier de départ.', 'assetsign'),
           ],
           Recovery::class => [
               'page'     => 'recovery',
               'purpose'  => __('Le matériel encore attribué à un compte désactivé, supprimé, ou dont la date de fin est passée ou proche : la question posée en audit sur la restitution des actifs.', 'assetsign'),
               'expected' => __('Pour chaque personne, préparez le départ : une restitution groupée lui est envoyée à signer. Rien n\'est fait sans votre action.', 'assetsign'),
           ],
           Campaign::class => [
               'page'     => 'campaigns',
               'purpose'  => __('Les campagnes demandent la même chose à plusieurs personnes à la fois : confirmer le matériel qu\'elles détiennent, signer une charte ou confirmer leur bureau.', 'assetsign'),
               'expected' => __('Lancez une campagne avec « Nouvelle campagne », puis suivez le taux de réponse et les écarts, et relancez les personnes sans réponse avant la date limite.', 'assetsign'),
           ],
           UsageReport::class => [
               'page'     => 'usagereport',
               'purpose'  => __('Combien de jours chaque matériel a été utilisé par chaque service sur une période, pour préparer une refacturation interne.', 'assetsign'),
               'expected' => __('Choisissez la période et l\'entité, vérifiez les lignes signalées, puis exportez en CSV pour appliquer vos tarifs. Rien n\'est modifié depuis cette page.', 'assetsign'),
           ],
           EquipmentAllocation::class => [
               'page'     => 'equipment',
               'purpose'  => __('Compare le matériel de chaque personne ou de chaque lieu à ce que son profil de dotation prévoit : ce qui manque et ce qui est en trop.', 'assetsign'),
               'expected' => __('Ouvrez un profil pour voir les personnes ou les lieux non conformes, puis attribuez ce qui manque, reprenez ce qui est en trop ou accordez une dérogation limitée dans le temps.', 'assetsign'),
           ],
           GroupingReport::class => [
               'page'     => 'groupings',
               'purpose'  => __('Combien de lieux, de personnes et de matériels a chaque regroupement (direction, service, projet), et ce que vaut ce matériel.', 'assetsign'),
               'expected' => __('Créez vos regroupements dans les intitulés, puis choisissez celui de chaque lieu et de chaque personne, dans leur fiche ou pour plusieurs à la fois avec « Actions ». Cliquez sur un nombre pour voir ce qu\'il compte. Rien n\'est modifié depuis cette page.', 'assetsign'),
           ],
           Charter::class => [
               'page'     => 'charters',
               'purpose'  => __('Les chartes informatiques que les personnes signent (responsabilité du matériel, usage de l\'IA, confidentialité...), avec leur responsable et leur prochaine révision.', 'assetsign'),
               'expected' => __('Ajoutez une charte, choisissez son responsable et la date de sa prochaine révision : il est prévenu à l\'approche de cette date, puis quand elle est dépassée. Le texte n\'est jamais modifié automatiquement.', 'assetsign'),
           ],
           WipeAttestation::class => [
               'page'     => 'wipe',
               'purpose'  => __('Les preuves d\'effacement des données d\'un matériel avant un don, une vente ou une destruction.', 'assetsign'),
               'expected' => __('Enregistrez une attestation pour chaque matériel qui quitte le parc. La liste du haut montre les matériels déjà sortis sans attestation, à rattraper.', 'assetsign'),
           ],
           DisposalRequest::class => [
               'page'     => 'disposalrequests',
               'purpose'  => __('Les sorties du parc proposées (don, vente, destruction, réforme) : qui les a demandées, qui les a approuvées ou refusées, quand et pourquoi.', 'assetsign'),
               'expected' => __('L\'approbateur répond dans le ticket de la demande. Après son accord, ouvrez le matériel et créez la fiche de sortie. Une sortie se propose depuis l\'onglet Attributions du matériel.', 'assetsign'),
           ],
           CustodyCase::class => [
               'page'     => 'custody',
               'purpose'  => __('Les matériels retirés à leur utilisateur pour un incident de sécurité ou une enquête, et leur chaîne de possession : qui les a pris, quand, où ils sont stockés et chaque remise d\'une personne à une autre.', 'assetsign'),
               'expected' => __('Une saisie s\'ouvre depuis l\'onglet « Chaîne de possession » du matériel, du ticket ou de l\'incident. Chaque transfert et la clôture sont signés par les deux personnes ; le PDF garde tout l\'historique et l\'empreinte de chaque version.', 'assetsign'),
           ],
           Maintenance::class => [
               'page'     => 'maintenance',
               'purpose'  => __('Les fiches internes de maintenance ou de préparation d\'un matériel : points de contrôle, commentaire et PDF.', 'assetsign'),
               'expected' => __('Créez une fiche en choisissant le matériel, puis remplissez les points de contrôle. Une fiche créée n\'est plus modifiée.', 'assetsign'),
           ],
           CsrDashboard::class => [
               'page'     => 'csr',
               'purpose'  => __('Les indicateurs environnementaux du parc des entités actives : empreinte de fabrication, réemploi, âge et filières de fin de vie.', 'assetsign'),
               'expected' => __('Rien à saisir ici : les chiffres viennent des données renseignées sur les matériels. Complétez-les pour améliorer le taux de couverture.', 'assetsign'),
           ],
           StockOverview::class => [
               'page'     => 'stock',
               'purpose'  => __('Combien de matériels sont en stock, attribués, en prêt ou en réparation, par type et par lieu ou entité, et ceux qui vont manquer.', 'assetsign'),
               'expected' => __('Cliquez sur un nombre pour voir les matériels concernés. Réglez les seuils de stock bas et les personnes à prévenir dans la configuration du plugin, onglet Compléments. Un ticket de réapprovisionnement peut être préparé depuis cette page : il n\'est créé que si vous l\'enregistrez.', 'assetsign'),
           ],
           Renewal::class => [
               'page'     => 'renewal',
               'purpose'  => __('Les matériels qui arrivent en fin d\'amortissement sur la période choisie, avec le budget de remplacement par année.', 'assetsign'),
               'expected' => __('Choisissez la période, puis cochez les matériels à remplacer pour en faire un ticket de changement, ou exportez toute la liste en CSV.', 'assetsign'),
           ],
           IntegrityCheck::class => [
               'page'     => 'integrity',
               'purpose'  => __('Vérifie que chaque fiche signée garde sa preuve : le PDF signé (ou le scan papier) existe toujours, son empreinte SHA-256 n\'a pas changé et il reste rattaché au matériel.', 'assetsign'),
               'expected' => __('Le contrôle tourne chaque semaine ; « Lancer le contrôle » le relance aussitôt. Ouvrez chaque fiche en anomalie pour comprendre ce qui a changé : rien n\'est corrigé automatiquement. L\'export CSV sert de preuve de contrôle.', 'assetsign'),
           ],
           ProofExport::class => [
               'page'     => 'proofexport',
               'purpose'  => __('Remettre d\'un coup les documents signés d\'une période (fiches, attestations, chartes, départs, effacements) dans une archive ZIP, avec un index des preuves de chacun.', 'assetsign'),
               'expected' => __('Choisissez la période et les types de document, puis exportez. Les PDF signés sont copiés tels quels et l\'index indique pour chacun son empreinte et le résultat du contrôle d\'intégrité. Conservez l\'archive comme un document confidentiel : elle contient des données personnelles.', 'assetsign'),
           ],
           PhysicalInventory::class => [
               'page'     => 'physicalinventory',
               'purpose'  => __('L\'inventaire physique, salle par salle : on scanne les étiquettes QR du matériel présent (ou on saisit son numéro de série) et le plugin le compare à ce que GLPI attend dans ce lieu.', 'assetsign'),
               'expected' => __('Créez une campagne pour un lieu, scannez chaque matériel avec la caméra du téléphone ou de la tablette, puis lisez le rapport : trouvé, absent, à un autre emplacement, en trop. Rien n\'est modifié dans le parc : corrigez vous-même les écarts. L\'export CSV sert de preuve d\'inventaire.', 'assetsign'),
           ],
           Deadline::class => [
               'page'     => 'deadlines',
               'purpose'  => __('Les échéances du mois au même endroit : retours de prêt, liens de signature qui expirent, fins de campagne d\'attestation, départs, fins de compte avec du matériel à récupérer et fins de garantie.', 'assetsign'),
               'expected' => __('Parcourez les mois, filtrez par entité, par technicien ou par type, puis ouvrez chaque fiche pour agir. Rien n\'est modifié depuis cette page.', 'assetsign'),
           ],
           OfflineApp::class => [
               'page'     => 'mobile',
               'purpose'  => __('Installer AssetSign sur votre téléphone ou votre tablette, et continuer à travailler là où il n\'y a pas de réseau : sous-sol, atelier, site isolé.', 'assetsign'),
               'expected' => __('Avec le réseau, choisissez les inventaires, les fiches et le matériel à emporter. Sans réseau, ouvrez l\'application et saisissez. De retour, ouvrez cette page et envoyez vos saisies à GLPI.', 'assetsign'),
           ],
       ];
   }

    /**
     * Issue #336 : encadré d'aide de « Mon matériel et mes documents » (front/mysignatures.php),
     * page ouverte à tout utilisateur connecté, hors des sous-pages de Parc > AssetSign.
     *
     * @return array{page: string, purpose: string, expected: string}
     */
   public static function myEquipmentHelp(): array {
       return [
           'page'     => 'my-equipment',
           'purpose'  => __('Le matériel qui vous est confié et les documents qui attendent votre signature.', 'assetsign'),
           'expected' => __('Signez les documents en attente. En cas de problème avec un matériel, signalez-le depuis cette page : un ticket est créé pour le service informatique.', 'assetsign'),
       ];
   }

    /**
     * Issue #569 : encadré d'aide de « Mon équipe » (TeamSpace).
     *
     * @return array{page: string, purpose: string, expected: string}
     */
   public static function teamHelp(): array {
       return [
           'page'     => 'my-team',
           'purpose'  => __('Les personnes dont vous êtes le responsable direct dans GLPI, avec leur matériel actuel et leurs documents signés.', 'assetsign'),
           'expected' => __('Ouvrez une personne pour voir ce qui lui est confié. Si elle quitte l\'organisation, déclarez son départ : le service informatique organise la restitution du matériel.', 'assetsign'),
       ];
   }

    /**
     * Entrée de menu d'une page, telle qu'elle la déclare (droits compris), ou null.
     *
     * @return array<string, mixed>|null
     */
   private static function menuOf(string $class): ?array {
       $menu = $class::getMenuContent();

       return is_array($menu) && $menu !== [] ? $menu : null;
   }

    /**
     * Pages que l'utilisateur connecté peut ouvrir, dans l'ordre des rubriques.
     *
     * @return array<class-string, array<string, mixed>>
     */
   public static function visiblePages(): array {
       $pages = [];
      foreach (self::groups() as $group) {
         foreach ($group['pages'] as $class) {
             $menu = self::menuOf($class);
            if ($menu !== null) {
                $pages[$class] = $menu;
            }
         }
      }

       return $pages;
   }

    /**
     * En tête d'une sous-page : l'encadré d'aide de la page (issue #336), puis les barres
     * d'onglets : les rubriques, puis les pages de la rubrique affichée quand elle en compte
     * plusieurs. $active est la page affichée. L'encadré n'est affiché que si l'utilisateur a le
     * droit d'ouvrir cette page (son entrée de menu est visible), en plus du contrôle de droit
     * déjà fait par la page elle-même.
     */
   public static function show(string $active): void {
       global $CFG_GLPI;

       $groups  = [];
       $current = [];
       $activeVisible = false;
      foreach (self::groups() as $key => $group) {
          $pages = [];
         foreach ($group['pages'] as $class) {
             $menu = self::menuOf($class);
            if ($menu !== null) {
               if ($class === $active) {
                   $activeVisible = true;
               }
                $pages[] = [
                    'label'  => (string) $menu['title'],
                    'icon'   => (string) ($menu['icon'] ?? ''),
                    'url'    => $CFG_GLPI['root_doc'] . $menu['page'],
                    'active' => $class === $active,
                ];
            }
         }
         if ($pages === []) {
             continue;
         }
          $isActive = in_array($active, $group['pages'], true);
          $groups[] = [
              'key'    => $key,
              'label'  => $group['label'],
              'icon'   => $group['icon'],
              'url'    => $pages[0]['url'],
              'active' => $isActive,
          ];
          if ($isActive && count($pages) > 1) {
             $current = $pages;
          }
      }
      if ($groups === []) {
          return;
      }
       $help = self::helpTexts()[$active] ?? null;
      if ($activeVisible && $help !== null) {
          TemplateRenderer::getInstance()->display('@assetsign/_page_help.html.twig', $help);
      }
       TemplateRenderer::getInstance()->display('@assetsign/_section_nav.html.twig', [
           'groups' => $groups,
           'pages'  => $current,
           'team_url' => TeamSpace::members((int) Session::getLoginUserID()) !== [] ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/myteam.php' : '',
           // Issue #606 : réglages du plugin, pour qui a le droit de les voir (même contrôle que la page).
           'config_url' => Session::haveRight(Config::$rightname, READ) ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php' : '',
       ]);
   }
}
