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

/**
 * Fonctions procedurales appelees directement par le coeur de GLPI.
 * Volontairement minces : elles delegue immediatement aux classes namespacees
 * dans src/ qui portent la vraie logique metier.
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Cache\CacheManager;
use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Arrival;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignAccessory;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\ChecklistItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\CreationFailure;
use GlpiPlugin\Assetsign\DamageMarker;
use GlpiPlugin\Assetsign\Dashboard\CardProvider;
use GlpiPlugin\Assetsign\Dashboard\CsrIndicators;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DestructionDetails;
use GlpiPlugin\Assetsign\DocumentReference;
use GlpiPlugin\Assetsign\DonDetails;
use GlpiPlugin\Assetsign\EnvironmentalData;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\Grouping;
use GlpiPlugin\Assetsign\GroupingAllocation;
use GlpiPlugin\Assetsign\Install\Backup;
use GlpiPlugin\Assetsign\Kit;
use GlpiPlugin\Assetsign\Loan;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\MaintenanceChecklistItem;
use GlpiPlugin\Assetsign\Movement;
use GlpiPlugin\Assetsign\NotificationTargetAssetsign;
use GlpiPlugin\Assetsign\NotificationTargetAttestation;
use GlpiPlugin\Assetsign\NotificationTargetCharter;
use GlpiPlugin\Assetsign\NotificationTargetDeparture;
use GlpiPlugin\Assetsign\NotificationTargetStockThreshold;
use GlpiPlugin\Assetsign\PassportEvent;
use GlpiPlugin\Assetsign\PendingSignatures;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Reminder;
use GlpiPlugin\Assetsign\ResidualValue;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\StockThreshold;
use GlpiPlugin\Assetsign\Template;
use GlpiPlugin\Assetsign\Token;
use GlpiPlugin\Assetsign\VenteDetails;
use GlpiPlugin\Assetsign\WipeAttestation;

// ----------------------------------------------------------------------------------
// Callbacks de hooks (item_add / item_update / pre_item_purge)
// ----------------------------------------------------------------------------------

/**
 * Un echec cote plugin (fournisseur de signature mal configure, generation PDF
 * qui plante, etc.) ne doit JAMAIS faire echouer l'operation GLPI sous-jacente :
 * ces fonctions sont appelees de maniere synchrone par CommonDBTM::add()/
 * update() (Plugin::doHook()), une exception non rattrapee ici remonterait
 * jusque dans la sauvegarde de l'item GLPI lui-meme (ex: un technicien qui
 * reaffecte un simple ordinateur se prendrait une erreur 500 sur SA sauvegarde
 * a cause d'un probleme qui ne concerne que le plugin).
 */
/**
 * Issue #157 : desactivation d'un compte utilisateur -> dossier de depart (si active dans la
 * configuration, cf. Departure::onUserUpdate()). Jamais bloquant pour la mise a jour du compte.
 */
function plugin_assetsign_user_update(CommonDBTM $item): void {
   if (!$item instanceof User) {
      return;
   }
   try {
       Departure::onUserUpdate($item);
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf(
           "Echec de la preparation du depart pour l'utilisateur #%d : %s\n%s",
           $item->getID(),
           $e->getMessage(),
           $e->getTraceAsString()
       ));
   }
   // Issue #221 : la reactivation d'un compte peut preparer une arrivee (retour d'un salarie).
   try {
       Arrival::onUserUpdate($item);
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf(
           "Echec de la preparation de l'arrivee pour l'utilisateur #%d : %s\n%s",
           $item->getID(),
           $e->getMessage(),
           $e->getTraceAsString()
       ));
   }
}

/**
 * Hook ITEM_ADD sur User (setup.php) - issue #221 : la creation d'un compte peut preparer
 * l'arrivee de la personne (si active dans la configuration, cf. Arrival::onUserAdd()). Jamais
 * bloquant pour la creation du compte.
 */
function plugin_assetsign_user_add(CommonDBTM $item): void {
   if (!$item instanceof User) {
      return;
   }
   try {
       Arrival::onUserAdd($item);
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf(
           "Echec de la preparation de l'arrivee pour l'utilisateur #%d : %s\n%s",
           $item->getID(),
           $e->getMessage(),
           $e->getTraceAsString()
       ));
   }
}

function plugin_assetsign_item_assignment(CommonDBTM $item): void {
   try {
       Assetsign::handleItemAssignment($item);
   } catch (\Throwable $e) {
       \Toolbox::logInFile(
           'assetsign',
           sprintf(
               "Echec du declenchement assetsign pour %s #%d : %s\n%s",
               $item->getType(),
               $item->getID(),
               $e->getMessage(),
               $e->getTraceAsString()
           ),
           true
       );
       // Type Assetsign attendu inconnu a ce niveau (l'exception peut venir de
       // n'importe quel point de handleItemAssignment()) : null, cf.
       // CreationFailure::record(). Le fichier de log ci-dessus reste la seule
       // source de la trace complete ; cette ligne ne sert qu'a rendre
       // l'echec COMPTABLE sur la carte de tableau de bord dediee.
       CreationFailure::record(
           $item->getType(),
           $item->getID(),
           (int) ($item->fields['entities_id'] ?? 0),
           null,
           $e->getMessage()
       );
   }
}

/**
 * Actions de masse : « Imprimer les étiquettes QR » sur les listes de matériel gérées (issue #278).
 *
 * @return array<string, string>
 */
function plugin_assetsign_MassiveActions(string $itemtype): array {
   return \GlpiPlugin\Assetsign\QrLabelBatch::massiveActionsFor($itemtype);
}

/**
 * Issues #650 et #673 : champs « Profil de dotation » et « Regroupement » de l'action « Modifier » des listes d'utilisateurs et de lieux.
 *
 * @param array{itemtype: string, options: array<string, mixed>} $params
 */
function plugin_assetsign_MassiveActionsFieldsDisplay(array $params): bool {
   return EquipmentAllocation::showMassiveUpdateField($params['itemtype'], $params['options'])
      || GroupingAllocation::showMassiveUpdateField($params['options']);
}

/**
 * Issues #611 et #673 : colonnes « Profil de dotation » et « Regroupement » des listes d'utilisateurs et de lieux.
 *
 * @return list<array<string, mixed>>
 */
function plugin_assetsign_getAddSearchOptionsNew(string $itemtype): array {
   return [...EquipmentAllocation::searchOptionsFor($itemtype), ...GroupingAllocation::searchOptionsFor($itemtype)];
}

/**
 * Issue #170 : sur la fiche du materiel qui vient d'etre attribue, ouvre la fenetre de confirmation
 * de la feuille d'attribution (brouillon). Le hook est appele a l'interieur du <form> du materiel :
 * la fenetre (qui contient ses propres formulaires) est donc inseree a la fin du <body> par JS.
 */
function plugin_assetsign_post_item_form(array $params): void {
    $item = $params['item'] ?? null;
   // Issue #373 : fiche de prêt depuis une réservation ; une erreur ne casse jamais le formulaire.
   if ($item instanceof Reservation) {
      try {
          \GlpiPlugin\Assetsign\ReservedLoan::showOnReservation($item);
      } catch (\Throwable $e) {
          \Toolbox::logInFile('assetsign', sprintf("Fiche de pret de la reservation : %s\n", $e->getMessage()), true);
      }
       return;
   }
   // Issue #270 : lien « Situer sur le plan » ; une erreur ne casse jamais le formulaire.
   if ($item instanceof CommonDBTM) {
      try {
          $planLink = FloorPlan::linkFor($item);
         if ($planLink !== null) {
             TemplateRenderer::getInstance()->display('@assetsign/_floorplan_link.html.twig', $planLink);
         }
      } catch (\Throwable $e) {
          \Toolbox::logInFile('assetsign', sprintf("Lien vers le plan : %s\n", $e->getMessage()), true);
      }
   }
   // Issue #673 : regroupement d'un utilisateur ou d'un lieu ; une erreur ne casse jamais le formulaire.
   if ($item instanceof User || $item instanceof Location) {
      try {
          $grouping = GroupingAllocation::formField($item);
         if ($grouping !== null) {
             TemplateRenderer::getInstance()->display('@assetsign/_grouping_field.html.twig', $grouping);
         }
      } catch (\Throwable $e) {
          \Toolbox::logInFile('assetsign', sprintf("Regroupement de la fiche : %s\n", $e->getMessage()), true);
      }
   }
   // Issue #268 : accès du badge et rappel « à désactiver » ; une erreur ne casse jamais le formulaire.
   if ($item instanceof CommonDBTM) {
      try {
          $badge = \GlpiPlugin\Assetsign\Badge::summaryFor($item);
         if ($badge !== null) {
             TemplateRenderer::getInstance()->display('@assetsign/_badge_summary.html.twig', $badge);
         }
      } catch (\Throwable $e) {
          \Toolbox::logInFile('assetsign', sprintf("Acces du badge : %s\n", $e->getMessage()), true);
      }
   }
   if (!$item instanceof CommonDBTM || $item->isNewItem() || !Session::haveRight(Assetsign::$rightname, UPDATE)) {
       return;
   }
    $draft = Assetsign::popQueuedConfirmationFor($item);
   if ($draft === null) {
       return;
   }
    echo '<script>$(function () { $("body").append(' . json_encode($draft->renderConfirmationModal())
        . '); bootstrap.Modal.getOrCreateInstance(document.getElementById("assetsign-confirm-modal")).show(); });</script>';
}

/** Suppression définitive d'un utilisateur ou d'un lieu : profil de dotation (issue #611) et regroupement (issue #673). */
function plugin_assetsign_target_purge(CommonDBTM $target): void {
   EquipmentAllocation::onTargetPurge($target);
   GroupingAllocation::onTargetPurge($target);
   if ($target instanceof User) {
       Grouping::onManagerPurge($target);
       \GlpiPlugin\Assetsign\CampaignManagers::onUserPurge($target);
   }
}

/** Modification d'un utilisateur ou d'un lieu : profil de dotation (issue #650) et regroupement (issue #673). */
function plugin_assetsign_target_update(CommonDBTM $target): void {
   EquipmentAllocation::onTargetUpdate($target);
   GroupingAllocation::onTargetUpdate($target);
}

/** Suppression définitive d'un lieu : ce qui précède, plan (issue #270) et contours (issue #657). */
function plugin_assetsign_location_purge(Location $location): void {
   plugin_assetsign_target_purge($location);
   FloorPlan::onLocationPurge($location);
}

function plugin_assetsign_item_pre_purge(CommonDBTM $item): void {
   try {
       Assetsign::archiveForPurgedItem($item);
       \GlpiPlugin\Assetsign\Badge::onPurge($item);
   } catch (\Throwable $e) {
       \Toolbox::logInFile(
           'assetsign',
           sprintf(
               "Echec de l'archivage des assetsigns pour %s #%d : %s\n%s",
               $item->getType(),
               $item->getID(),
               $e->getMessage(),
               $e->getTraceAsString()
           ),
           true
       );
   }
}

/**
 * Hooks::DASHBOARD_CARDS callback (registered in setup.php).
 *
 * Plugin::doHookFunction() chains every plugin registered on this hook through the same
 * accumulator ($ret = call_user_func($function, $ret) for each one in turn, never array_merge()-
 * ing the results itself), so a callback declared with no parameter and returning only its own
 * cards silently discards every other plugin's contribution whenever it runs later in the chain
 * (confirmed live on an instance running this plugin alongside glpi-vulnerability-manager, whose
 * own cards disappeared from the "Ajouter une carte" picker because of this exact bug on this
 * plugin's side, same root cause fixed there first). $cards has to accept null, not just default
 * to an empty array: Grid.php calls Plugin::doHookFunction(Hooks::DASHBOARD_CARDS) with no $parm,
 * so the very first plugin in the chain is invoked with an explicit null argument, which does not
 * fall through to a `array $cards = []` default (PHP only applies a default when the argument is
 * omitted, not when null is passed for a non-nullable type).
 */
function plugin_assetsign_dashboard_cards(?array $cards = null): array {
    $cards ??= [];
    $group = __('Assetsign & signature', 'assetsign');

    return $cards + [
        'assetsign_pending' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Fiches en attente de signature', 'assetsign'),
            'provider'   => CardProvider::class . '::pending',
            'filters'    => [],
        ],
        'assetsign_signed' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Fiches signées', 'assetsign'),
            'provider'   => CardProvider::class . '::signed',
            'filters'    => [],
        ],
        'assetsign_expired' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Fiches expirées', 'assetsign'),
            'provider'   => CardProvider::class . '::expired',
            'filters'    => [],
        ],
        'assetsign_creation_failures' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Échecs de création (30 derniers jours)', 'assetsign'),
            'provider'   => CardProvider::class . '::failures',
            'filters'    => [],
        ],
        // Issue #142 : indicateurs RSE (detail sur front/csr.php).
        'assetsign_csr_carbon' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('RSE : empreinte de fabrication du parc', 'assetsign'),
            'provider'   => CsrIndicators::class . '::carbonCard',
            'filters'    => [],
        ],
        'assetsign_csr_avoided' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('RSE : impact évité par le réemploi', 'assetsign'),
            'provider'   => CsrIndicators::class . '::avoidedCard',
            'filters'    => [],
        ],
        'assetsign_csr_second_life' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('RSE : taux de seconde vie', 'assetsign'),
            'provider'   => CsrIndicators::class . '::secondLifeCard',
            'filters'    => [],
        ],
        // Issue #507 (ISO 27001 A.5.11) : matériel à récupérer (détail sur front/departure.php).
        'assetsign_recovery_people' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Personnes dont le matériel est à récupérer', 'assetsign'),
            'provider'   => CardProvider::class . '::recoveryPeople',
            'filters'    => [],
        ],
        'assetsign_recovery_items' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Matériels à récupérer', 'assetsign'),
            'provider'   => CardProvider::class . '::recoveryItems',
            'filters'    => [],
        ],
        // Issue #554 : quantités du parc (détail sur front/stock.php).
        'assetsign_stock_available' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Matériels en stock', 'assetsign'),
            'provider'   => CardProvider::class . '::stockAvailable',
            'filters'    => [],
        ],
        'assetsign_stock_assigned' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Matériels attribués', 'assetsign'),
            'provider'   => CardProvider::class . '::stockAssigned',
            'filters'    => [],
        ],
        'assetsign_stock_loaned' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Matériels en prêt', 'assetsign'),
            'provider'   => CardProvider::class . '::stockLoaned',
            'filters'    => [],
        ],
        'assetsign_stock_overdue' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Matériels en prêt, retour en retard', 'assetsign'),
            'provider'   => CardProvider::class . '::stockOverdue',
            'filters'    => [],
        ],
        'assetsign_stock_low' => [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Types de matériel en stock bas', 'assetsign'),
            'provider'   => CardProvider::class . '::stockLow',
            'filters'    => [],
        ],
    ];
}

/**
 * Hooks::DISPLAY_CENTRAL callback (setup.php) : bandeau "documents a signer" sur la page
 * d'accueil, interface standard ET simplifiee (issue #150) - seul moyen pour un utilisateur
 * sans adresse e-mail d'apprendre qu'un document l'attend. Rien n'est affiche s'il n'y a rien a
 * signer ou si le reglage est desactive pour l'entite active.
 *
 * Appele a l'interieur d'un <table> par le coeur (Central::showGlobalDashboard(),
 * templates/pages/helpdesk/index.html.twig), d'ou la ligne <tr><td>. Comme les callbacks
 * item_add plus haut, une erreur du plugin ne doit jamais casser la page d'accueil de GLPI.
 */
/**
 * Encart de la page d'accueil : une ligne du tableau central de GLPI (components/central_row).
 *
 * @param array<string, mixed> $variables
 */
function plugin_assetsign_central_row(string $template, array $variables): void {
    TemplateRenderer::getInstance()->display('@assetsign/components/central_row.html.twig', [
        'template'  => $template,
        'variables' => $variables,
    ]);
}

/**
 * Issue #523 : entree d'AssetSign au premier niveau du bandeau de l'interface simplifiee.
 *
 * @param array<string, mixed> $menu
 * @return array<string, mixed>
 */
function plugin_assetsign_redefine_menus(array $menu): array {
    return \GlpiPlugin\Assetsign\HelpdeskMenu::redefineForSession($menu);
}

function plugin_assetsign_display_central(): void {
    global $CFG_GLPI;

    // Issue #179 : feuilles restees en brouillon, a envoyer (independant du bandeau ci-dessous).
   try {
       $drafts = Assetsign::getDraftsToSend((int) Session::getLoginUserID());
      if ($drafts !== []) {
          plugin_assetsign_central_row('@assetsign/drafts_to_send.html.twig', [
              'drafts'     => $drafts,
              'total'      => Assetsign::countDraftsToSend((int) Session::getLoginUserID()),
              // Liste des feuilles filtree sur le statut Brouillon (option de recherche 5 = statut).
              'list_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.php?criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=' . Assetsign::STATUS_DRAFT,
              'form_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.form.php',
              'csrf_token' => Session::getNewCSRFToken(),
          ]);
      }
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf("Feuilles a envoyer : %s\n", $e->getMessage()), true);
   }

    // Issue #375 : certificat de scellement bientôt périmé, scellements en échec (administrateurs du plugin).
   try {
      if (Session::haveRight(Config::$rightname, UPDATE)) {
          $entities = array_map('intval', array_values($_SESSION['glpiactiveentities'] ?? []));
          $expiring = \GlpiPlugin\Assetsign\SealSettings::expiring($entities);
          $failures = \GlpiPlugin\Assetsign\DocumentSeal::countRecentFailures($entities);
         if ($expiring !== [] || $failures > 0) {
             plugin_assetsign_central_row('@assetsign/seal_alerts.html.twig', [
                 'expiring'      => $expiring,
                 'failures'      => $failures,
                 'days'          => \GlpiPlugin\Assetsign\DocumentSeal::FAILURE_ALERT_DAYS,
                 'settings_url'  => $CFG_GLPI['root_doc'] . \GlpiPlugin\Assetsign\SealSettings::PAGE,
                 'integrity_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/integrity.php',
             ]);
         }
      }
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf("Alertes de scellement : %s\n", $e->getMessage()), true);
   }

    // Issue #193 : prets en cours, echeance la plus proche en premier.
   try {
       $loans = Loan::getActiveLoans(200);
      if ($loans !== []) {
          plugin_assetsign_central_row('@assetsign/loans_in_progress.html.twig', [
              'loans'         => array_slice($loans, 0, 10),
              'overdue_count' => count(array_filter($loans, static fn (array $l): bool => $l['overdue'])),
              // Liste des feuilles avec une date de retour prevue (option de recherche 14), triee par echeance.
              'list_url'      => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.php?criteria[0][field]=14&criteria[0][searchtype]=morethan&criteria[0][value]=2000-01-01&sort=14&order=ASC',
              'form_url'      => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.form.php',
          ]);
      }
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf("Prets en cours : %s\n", $e->getMessage()), true);
   }

   try {
       $count = PendingSignatures::countForUser((int) Session::getLoginUserID());
      if ($count === 0) {
          return;
      }
      if (!Config::getForEntity((int) Session::getActiveEntity())->fields['enable_pending_signatures_banner']) {
          return;
      }

       plugin_assetsign_central_row('@assetsign/pending_signatures_banner.html.twig', [
           'count' => $count,
           'url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/mysignatures.php',
       ]);
   } catch (\Throwable $e) {
       \Toolbox::logInFile('assetsign', sprintf("Bandeau des documents a signer : %s\n", $e->getMessage()), true);
   }
}

// ----------------------------------------------------------------------------------
// Intitulés (Configuration > Intitulés)
// ----------------------------------------------------------------------------------

/**
 * Appelee par Plugin::getDropdowns() (hook AUTO_GET_DROPDOWN) : ajoute Gabarits de
 * assetsign a la page Configuration > Intitulés plutot que dans le menu Administration,
 * comme n'importe quelle autre liste deroulante de GLPI.
 */
function plugin_assetsign_getDropdown(): array {
    return [
        Template::class                 => Template::getTypeName(2),
        Accessory::class                => Accessory::getTypeName(2),
        Kit::class                      => Kit::getTypeName(2),
        // Issue #611 : matériel attendu d'une personne ou d'un lieu.
        EquipmentProfile::class         => EquipmentProfile::getTypeName(2),
        MaintenanceChecklistItem::class => MaintenanceChecklistItem::getTypeName(2),
        ChecklistItem::class            => ChecklistItem::getTypeName(2),
    ] + (\GlpiPlugin\Assetsign\Badge::isUsedAnywhere()
        // Issue #268 : profils d'accès, seulement si une entité suit ses badges.
        ? [\GlpiPlugin\Assetsign\AccessProfile::class => \GlpiPlugin\Assetsign\AccessProfile::getTypeName(2)]
        : [])
        // Issue #673 : regroupements, seulement si une entité les utilise.
        + (Grouping::isUsedAnywhere() ? [Grouping::class => Grouping::getTypeName(2)] : []);
}

// ----------------------------------------------------------------------------------
// Installation / desinstallation
// ----------------------------------------------------------------------------------

function plugin_assetsign_install(): bool {
    // Issue #511 : copie des données avant migration (mise à jour seulement : rien à copier à la
    // première installation). Une copie déjà prise pour cette version, avant une migration en échec,
    // est gardée. Si elle échoue, rien n'est modifié.
   try {
       Backup::forPlugin()->beforeMigration();
   } catch (\GlpiPlugin\Assetsign\Install\BackupException $e) {
       Session::addMessageAfterRedirect(htmlescape(sprintf(
           __('La sauvegarde avant la mise à jour a échoué, la mise à jour n\'a donc pas été lancée : %s', 'assetsign'),
           $e->getMessage(),
       )), false, ERROR);

       return false;
   }

    // Jeton partage pour front/opcache_reset.php (revue de securite marketplace GLPI, low,
    // #98) : la restriction par REMOTE_ADDR==127.0.0.1/::1 seule est contournable derriere un
    // reverse-proxy en mode loopback (REMOTE_ADDR vaut alors 127.0.0.1 pour tout le trafic
    // externe), permettant un appel repete non authentifie (petit deni de service CPU). Genere
    // une seule fois, persiste dans GLPI_PLUGIN_DOC_DIR (= GLPI_VAR_DIR/_plugins, constante GLPI
    // deja dediee au stockage de documents plugin, hors racine web) plutot que dans un fichier du
    // plugin lui-meme (qui pourrait etre ecrase par une future mise a jour du code). Lu a la fois
    // par ce endpoint (verification hash_equals()) et par update.sh (meme systeme de fichiers,
    // execute sur la meme machine).
    $opcacheTokenFile = GLPI_PLUGIN_DOC_DIR . '/assetsign_opcache_token';
   if (!is_file($opcacheTokenFile)) {
       @mkdir(dirname($opcacheTokenFile), 0700, true);
       file_put_contents($opcacheTokenFile, bin2hex(random_bytes(32)));
       @chmod($opcacheTokenFile, 0600);
   }

    $migration = new Migration(str_replace('.', '', PLUGIN_ASSETSIGN_VERSION));

    Config::install($migration);
    // Issue #273 : compteurs et registre des references de document (conserves a la desinstallation).
    DocumentReference::install($migration);
    Template::install($migration);
    Accessory::install($migration);
    // Apres Accessory::install() (le kit d'exemple seme ci-dessous reference des
    // accessoires par nom) et avant Assetsign::install() : la nouvelle colonne
    // plugin_assetsign_kits_id de ce dernier (issue #83, "Kits/accessoires avec
    // controle automatique au retour") reste sans contrainte de cle etrangere
    // (meme choix que plugin_assetsign_templates_id, cf. son propre commentaire
    // dans Assetsign::install()), mais autant que la table existe deja pour
    // rester coherent avec l'ordre du reste de cette liste.
    Kit::install($migration);
    CreationFailure::install($migration);
    // Avant Assetsign::install() : la contrainte de cle etrangere ajoutee par ce
    // dernier vers glpi_plugin_assetsign_checklistitems (table des resultats de
    // checklist qualite) exige que cette table existe deja - meme piege documente
    // plus bas pour DamageMarker/Maintenance.
    ChecklistItem::install($migration);
    Assetsign::install($migration);
    // Issue #157 : dossiers de depart (restitution groupee), apres Assetsign::install()
    // qui ajoute la colonne de rattachement plugin_assetsign_departures_id.
    Departure::install($migration);
    // Issue #221 : dossiers d'arrivee.
    Arrival::install($migration);
    // Issue #158 : campagnes d'attestation annuelle de detention.
    Campaign::install($migration);
    // Issue #517 : chartes multiples, après Campaign::install() (colonnes de rattachement des
    // campagnes existantes à la charte historique).
    Charter::install($migration);
    Attestation::install($migration);
    // Issue #633 : invitations et relances groupees en attente d'envoi.
    \GlpiPlugin\Assetsign\CampaignQueue::install($migration);
    AssetsignAccessory::install($migration);
    // Issue #558 : conditions particulières figées sur les fiches (clé étrangère vers les fiches).
    \GlpiPlugin\Assetsign\SpecificTerms::install($migration);
    // Issue #589 : texte du gabarit figé sur les fiches.
    \GlpiPlugin\Assetsign\GeneralTerms::install($migration);
    // Issue #166 : objets du parc GLPI remis avec le materiel (n° de serie, modele...).
    AssetsignItem::install($migration);
    // Issue #557 : licences logicielles et consommables des fiches.
    \GlpiPlugin\Assetsign\SheetSupply::install($migration);
    // Issue #323 : retours a distance (fiches de restitution et dossiers de depart).
    \GlpiPlugin\Assetsign\ReturnShipment::install($migration);
    // Issue #373 : fiches de prêt des réservations de GLPI.
    \GlpiPlugin\Assetsign\ReservedLoan::install($migration);
    // Issue #553 : signature à distance sans compte GLPI (clé étrangère vers les fiches).
    \GlpiPlugin\Assetsign\ExternalSignature::install($migration);
    // Issue #372 : demandes de sortie du parc, approuvees par la validation des tickets.
    \GlpiPlugin\Assetsign\DisposalRequest::install($migration);
    VenteDetails::install($migration);
    // Meme motif 1-vers-1 que VenteDetails ci-dessus (issue #78, "fin de vie
    // structuree") : Don et Destruction ont chacun leur propre table dediee.
    DonDetails::install($migration);
    DestructionDetails::install($migration);
    // Issue #536 : comptes rendus d'intervention (cle etrangere vers les fiches).
    \GlpiPlugin\Assetsign\InterventionReport::install($migration);
    MaintenanceChecklistItem::install($migration);
    Maintenance::install($migration);
    // Apres Maintenance : la contrainte de cle etrangere ajoutee par
    // DamageMarker::install() vers glpi_plugin_assetsign_maintenances exige que
    // cette table existe deja (piege reel rencontre en testant - l'ALTER
    // TABLE echouait silencieusement, laissant la colonne
    // plugin_assetsign_maintenances_id absente sans qu'aucune erreur ne
    // remonte jusqu'a l'ecran d'installation).
    DamageMarker::install($migration);
    // Issue #369 : photos de l'etat des lieux (cle etrangere vers glpi_plugin_assetsign_assetsigns).
    \GlpiPlugin\Assetsign\ConditionPhoto::install($migration);
    PassportEvent::install($migration);
    // Issue #538 : remplacement d'un materiel par un autre (apres Assetsign::install(), cle etrangere).
    \GlpiPlugin\Assetsign\Replacement::install($migration);
    // Aucune contrainte de cle etrangere (reference itemtype/items_id arbitraire,
    // comme Movement/PassportEvent - jamais un type natif GLPI precis) : aucun
    // ordre requis par rapport aux tables ci-dessus, placee ici pour rester
    // groupee avec les autres indicateurs V2 du Passeport (issue #77).
    ResidualValue::install($migration);
    // Meme motif (aucune contrainte de cle etrangere, itemtype/items_id
    // arbitraire) que ResidualValue juste au-dessus - passeport environnemental
    // (cf. ROADMAP.md V3, issue #80).
    EnvironmentalData::install($migration);
    Token::install($migration);
    // Avant Signature::install() : la contrainte de cle etrangere ajoutee par ce
    // dernier vers glpi_plugin_assetsign_movements (issue #75) exige que cette
    // table existe deja - meme piege deja documente pour DamageMarker/Maintenance
    // et ChecklistItem/Assetsign plus haut.
    Movement::install($migration);
    Signature::install($migration);
    // Issue #375 : scellement des PDF signés (cle etrangere vers glpi_plugin_assetsign_assetsigns).
    \GlpiPlugin\Assetsign\SealSettings::install($migration);
    \GlpiPlugin\Assetsign\DocumentSeal::install($migration);
    // Issue #509 : budget du service du beneficiaire (cle etrangere vers glpi_plugin_assetsign_assetsigns).
    \GlpiPlugin\Assetsign\BudgetSettings::install($migration);
    \GlpiPlugin\Assetsign\BudgetAllocation::install($migration);
    \GlpiPlugin\Assetsign\IntegrityCheck::install($migration);
    // Issue #510 : registre des fiches anonymisees (cle etrangere vers glpi_plugin_assetsign_assetsigns).
    \GlpiPlugin\Assetsign\Retention::install($migration);
    // Issue #368 : campagnes d'inventaire physique et leurs scans.
    \GlpiPlugin\Assetsign\PhysicalInventory::install($migration);
    // Issue #322 : attestations d'effacement des donnees (apres Config::install(), dont elle
    // complete les types visibles du passeport).
    WipeAttestation::install($migration);
    // Issue #326 : chaines de possession des materiels saisis et leurs etapes signees.
    \GlpiPlugin\Assetsign\CustodyCase::install($migration);
    \GlpiPlugin\Assetsign\CustodyEvent::install($migration);
    Reminder::install($migration);
    // Issue #555 : archives de documents signes preparees en arriere-plan.
    \GlpiPlugin\Assetsign\ProofExport::install($migration);
    // Issue #554 : seuils de stock bas par type de materiel.
    StockThreshold::install($migration);
    // Issue #611 : profils de dotation et personnes ou lieux qui en ont un.
    EquipmentProfile::install($migration);
    EquipmentAllocation::install($migration);
    // Issue #652 : dérogations à ces profils.
    \GlpiPlugin\Assetsign\EquipmentExemption::install($migration);
    // Issue #270 : plans des lieux et position du matériel.
    FloorPlan::install($migration);
    // Issue #377 : saisies hors ligne déjà reçues (un renvoi après une coupure n'est pas appliqué deux fois).
    \GlpiPlugin\Assetsign\OfflineSync::install($migration);
    // Issue #268 : badges d'accès (profils, accès d'un badge, retraits confirmés).
    \GlpiPlugin\Assetsign\AccessProfile::install($migration);
    \GlpiPlugin\Assetsign\BadgeRemoval::install($migration);
    \GlpiPlugin\Assetsign\BadgeAccess::install($migration);
    // Issue #673 : regroupements, et personnes ou lieux qui en ont un.
    Grouping::install($migration);
    GroupingAllocation::install($migration);
    Profile::install($migration);

    $migration->executeMigration();

    NotificationTargetAssetsign::install();
    NotificationTargetDeparture::install();
    NotificationTargetAttestation::install();
    NotificationTargetStockThreshold::install();
    NotificationTargetCharter::install();
    \GlpiPlugin\Assetsign\NotificationTargetReturnShipment::install();
    \GlpiPlugin\Assetsign\NotificationTargetExternalSignature::install();

    plugin_assetsign_register_crontasks();

    // Vide le cache des gabarits Twig compiles (files/_cache/.../templates/) a
    // chaque installation/mise a jour du plugin : sans ca, un fichier .twig
    // modifie continue silencieusement de servir son ancienne version compilee
    // en production (Glpi\Application\Environment::shouldExpectResourcesToChange()
    // renvoie false), meme apres un `git pull` reussi et malgre le bon numero de
    // version sur disque. Bug reel constate : plugin:install --force + cache:clear
    // manuel avaient tous les deux ete faits mais dans un contexte ou "manuel"
    // signifiait "oublie/mal cible" - l'automatiser ici retire ce risque humain.
    (new CacheManager())->resetAllCaches();

    return true;
}

/**
 * Tâches automatiques du plugin, enregistrées à l'installation et réenregistrées quand la
 * désinstallation s'arrête (le cœur les retire avant d'appeler plugin_assetsign_uninstall()).
 */
function plugin_assetsign_register_crontasks(): void {
    CronTask::register(
        Assetsign::class,
        'assetsignReminders',
        HOUR_TIMESTAMP,
        [
            'comment' => 'Envoie les relances de signature dues (J+3, J+7, puis hebdomadaire)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        Assetsign::class,
        'assetsignExpire',
        DAY_TIMESTAMP,
        [
            'comment' => 'Marque comme expirees les attributions dont le delai de signature est depasse',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        Assetsign::class,
        'assetsignExpiryWarning',
        DAY_TIMESTAMP,
        [
            'comment' => 'Alerte le technicien des attributions sur le point d\'expirer (avant que ce soit trop tard pour agir)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #193 : prets temporaires (rappel avant echeance, ticket de retard).
    CronTask::register(
        Loan::class,
        'assetsignLoans',
        DAY_TIMESTAMP,
        [
            'comment' => 'Rappelle les prets arrivant a echeance et ouvre un ticket pour les retours en retard',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #179 : rappel au technicien des feuilles restees en brouillon.
    CronTask::register(
        Assetsign::class,
        'assetsignDraftReminder',
        DAY_TIMESTAMP,
        [
            'comment' => 'Rappelle au technicien les feuilles restees en brouillon',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        Arrival::class,
        'assetsignArrivals',
        DAY_TIMESTAMP,
        [
            'comment' => 'Prepare les arrivees a l\'approche de la date de debut du compte (si active)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        Departure::class,
        'assetsignDepartures',
        DAY_TIMESTAMP,
        [
            'comment' => 'Prepare les departs a date de fin de compte (si active) et relance les departs non signes',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #222 : changement groupe mensuel des materiels a renouveler (si active par entite).
    CronTask::register(
        \GlpiPlugin\Assetsign\Renewal::class,
        'assetsignRenewal',
        DAY_TIMESTAMP,
        [
            'comment' => 'Cree chaque mois un ticket de changement listant les materiels en fin d\'amortissement (si active)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        Campaign::class,
        'assetsignCampaigns',
        DAY_TIMESTAMP,
        [
            'comment' => 'Relance les attestations de detention en attente jusqu\'a la date limite de leur campagne',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #633 : suite des invitations et des relances groupees des campagnes, par lots.
    CronTask::register(
        Campaign::class,
        'assetsignCampaignQueue',
        MINUTE_TIMESTAMP,
        [
            'comment' => 'Envoie par lots les invitations et les relances groupees des campagnes',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #590 : rappels de revision des chartes a leur responsable.
    CronTask::register(
        Charter::class,
        'assetsignCharterReviews',
        DAY_TIMESTAMP,
        [
            'comment' => 'Previent le responsable d\'une charte a l\'approche de sa prochaine revision, puis quand la date est depassee',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        Token::class,
        'assetsignCleanupTokens',
        DAY_TIMESTAMP,
        [
            'comment' => 'Purge les tokens de signature invalides ou perimes depuis plus de ' . Token::CLEANUP_RETENTION_DAYS . ' jours',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #371 : controle d'integrite hebdomadaire des preuves signees (rapport seulement).
    CronTask::register(
        \GlpiPlugin\Assetsign\IntegrityCheck::class,
        'assetsignIntegrity',
        WEEK_TIMESTAMP,
        [
            'comment' => 'Controle que chaque fiche signee a son PDF, une empreinte inchangee et un document rattache',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #510 : duree de conservation des fiches terminees (sans effet tant qu'elle est desactivee).
    CronTask::register(
        \GlpiPlugin\Assetsign\Retention::class,
        'assetsignRetention',
        DAY_TIMESTAMP,
        [
            'comment' => 'Anonymise les fiches terminees au-dela de la duree de conservation (Config::sheet_retention_years, si activee)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #555 : archives de documents signes demandees (gros volumes) et archives expirees.
    CronTask::register(
        \GlpiPlugin\Assetsign\ProofExport::class,
        'assetsignProofExport',
        5 * MINUTE_TIMESTAMP,
        [
            'comment' => 'Prepare les archives de documents signes demandees et supprime les archives expirees',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    // Issue #554 : alerte de stock bas (sans effet tant qu'aucun seuil n'est regle).
    CronTask::register(
        StockThreshold::class,
        'assetsignStockAlerts',
        DAY_TIMESTAMP,
        [
            'comment' => 'Previent quand le stock d\'un type de materiel atteint son seuil bas (une seule fois par baisse)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
    CronTask::register(
        PassportEvent::class,
        'passportAnonymize',
        DAY_TIMESTAMP,
        [
            'comment' => 'Anonymise l\'identite des beneficiaires dans le Passeport materiel au-dela du delai configure (Config::passport_retention_years)',
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );
}

/**
 * Arrêt de la désinstallation avant toute suppression : le cœur ignore la valeur renvoyée par
 * plugin_assetsign_uninstall(), seule une exception l'interrompt (le plugin reste installé).
 * Les tâches automatiques, déjà retirées par le cœur, sont réenregistrées.
 */
function plugin_assetsign_abort_uninstall(string $message, ?\Throwable $previous = null): never {
    Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    plugin_assetsign_register_crontasks();

    throw new \GlpiPlugin\Assetsign\Install\BackupException($message, 0, $previous);
}

function plugin_assetsign_uninstall(): bool {
    global $DB;

    // Issue #511 : export complet des données du plugin avant toute suppression, restaurable par
    // plugins:assetsign:backup:restore. Le fichier ne contient pas les documents eux-mêmes (PDF
    // signés, pièces jointes), qui restent dans GLPI, mais les liens vers eux.
    $backup = Backup::forPlugin();
   try {
       $name = $backup->create(Backup::REASON_UNINSTALL);
   } catch (\GlpiPlugin\Assetsign\Install\BackupException $e) {
       plugin_assetsign_abort_uninstall(sprintf(
           __('La sauvegarde des données a échoué, rien n\'a donc été supprimé : %s', 'assetsign'),
           $e->getMessage(),
       ), $e);
   }

    // Issue #273 : compteurs et registre des references de document archives avant toute
    // suppression (restaures a la reinstallation) ; sans archive, la desinstallation est refusee.
   if (!DocumentReference::archive()) {
       plugin_assetsign_abort_uninstall(sprintf(
           __('Désinstallation interrompue : impossible d\'archiver les références de document dans %s.', 'assetsign'),
           DocumentReference::getArchivePath(),
       ));
   }
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Données du plugin sauvegardées dans %s avant la désinstallation. Les documents (PDF signés, pièces jointes, photos) ne sont pas dans ce fichier : ils restent dans GLPI.', 'assetsign'),
        $backup->directory . '/' . $name,
    )), false, INFO);

    $migration = new Migration(str_replace('.', '', PLUGIN_ASSETSIGN_VERSION));

    // Issue #555 : archives en attente de telechargement.
    \GlpiPlugin\Assetsign\ProofExport::removeFiles();

    // Lignes des tables du cœur rattachées aux objets du plugin, qui disparaissent avec lui
    // (contrôle commun parime/glpi-plugin-security) : liens de documents (les documents eux-mêmes,
    // attestations signées comprises, restent liés au matériel et aux utilisateurs), préférences
    // d'affichage, notes, recherches enregistrées, historique. Liens par la classe du cœur, pour
    // que ses propres nettoyages s'exécutent.
    $pluginItemtype = ['LIKE', 'GlpiPlugin\\\\Assetsign\\\\%'];
    (new Document_Item())->deleteByCriteria(['itemtype' => $pluginItemtype], true);
   foreach (['glpi_displaypreferences', 'glpi_notepads', 'glpi_savedsearches'] as $table) {
        $DB->delete($table, ['itemtype' => $pluginItemtype]);
   }
    $DB->delete('glpi_logs', ['OR' => [['itemtype' => $pluginItemtype], ['itemtype_link' => $pluginItemtype]]]);

    // Tables retirées enfants d'abord (clés étrangères) : ordre inverse de la liste de la
    // sauvegarde (Backup::TABLES, parents d'abord), qui est la seule liste des tables du plugin.
   foreach (array_reverse(Backup::TABLES) as $table) {
       $migration->dropTable($table);
   }

    // Issue #347 : reglage global des appels sortants (table de configuration du cœur).
    \Config::deleteConfigurationValues(\GlpiPlugin\Assetsign\Compat\Http::CONFIG_CONTEXT, [
        \GlpiPlugin\Assetsign\Assetsign::ACTIONS_COLUMN_KEY,
        Template::ENTITY_COLUMNS_KEY,
        EquipmentProfile::COLUMNS_KEY,
        \GlpiPlugin\Assetsign\Compat\Http::CONFIG_ALLOW_PRIVATE,
        // Issue #396 : reglage du composant « Version du plugin », et son etat dans le cache de GLPI.
        \GlpiPlugin\Assetsign\Config::VERSION_CHECK_KEY,
        \GlpiPlugin\Assetsign\ProofExport::DAYS_KEY,
        // Issue #523 : intitule de l'entree du bandeau de l'interface simplifiee.
        \GlpiPlugin\Assetsign\HelpdeskMenu::CONFIG_KEY,
    ]);
    // Issue #512 : état de l'assistant de configuration (étapes passées, assistant terminé).
    \GlpiPlugin\Assetsign\SetupWizard::uninstall();
    \GlpiPlugin\Assetsign\PluginVersion::uninstall('assetsign');
    Profile::uninstall();
    NotificationTargetAssetsign::uninstall();
    NotificationTargetDeparture::uninstall();
    NotificationTargetAttestation::uninstall();
    NotificationTargetStockThreshold::uninstall();
    NotificationTargetCharter::uninstall();
    \GlpiPlugin\Assetsign\NotificationTargetReturnShipment::uninstall();
    \GlpiPlugin\Assetsign\NotificationTargetExternalSignature::uninstall();

    // Retire toutes les taches planifiees enregistrees par ce plugin
    CronTask::Unregister('assetsign');

    return true;
}
