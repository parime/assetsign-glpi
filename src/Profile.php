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
use Migration;

/**
 * Declaration des droits du plugin dans la matrice de profils GLPI standard
 * (Administration > Profils) : rien de reinvente, ce sont des lignes
 * supplementaires dans la table native glpi_profilerights, affichees dans l'onglet
 * « AssetSign » des profils (matrice du coeur, enregistree par front/profile.form.php).
 */
class Profile extends \CommonGLPI
{
   public const RIGHT_ASSETSIGN      = 'plugin_assetsign_assetsign';
   public const RIGHT_CONFIG      = 'plugin_assetsign_config';
   public const RIGHT_TEMPLATE    = 'plugin_assetsign_template';
    // Droit dedie (pas RIGHT_ASSETSIGN) : la fiche de maintenance est un sous-systeme
    // structurellement separe du moteur de fiches signees (pas de bureaucratie
    // partagee, cycle de vie totalement different : cf. Maintenance.php), une
    // organisation peut vouloir l'ouvrir a des techniciens qui n'ont pas acces
    // aux assetsigns/signatures.
   public const RIGHT_MAINTENANCE = 'plugin_assetsign_maintenance';
    // Issue #326 : droit dedie a la chaine de possession d'un materiel saisi (incident, enquete) :
    // une piece saisie n'est visible que des personnes autorisees, pas de tous les techniciens
    // qui gerent les remises. Accorde seulement aux profils administrateurs a l'installation.
   public const RIGHT_CUSTODY = 'plugin_assetsign_custody';
    // Issue #536 : comptes rendus d'intervention signes, depuis l'onglet du ticket. Droit dedie : un
    // service peut l'ouvrir a des techniciens du support qui ne gerent pas les attributions.
   public const RIGHT_INTERVENTION = 'plugin_assetsign_intervention';

    // Issue #573 : suppression definitive d'une campagne d'attestation et de ses reponses. Droit dedie,
    // refuse par defaut hors profils administrateurs : le lancement et le suivi restent au droit des fiches.
   public const RIGHT_CAMPAIGN = 'plugin_assetsign_campaign';

    // Issue #590 : chartes informatiques et conditions particulieres. Droit dedie : leur responsable
    // n'a pas besoin de la configuration du plugin.
   public const RIGHT_CHARTER = 'plugin_assetsign_charter';

    // Issue #652 : accorder ou retirer une dérogation a un profil de dotation (CREATE). Droit dedie : elle
    // rend conforme une personne ou un lieu qui ne l'est pas.
   public const RIGHT_EXEMPTION = 'plugin_assetsign_exemption';

    // Issue #709 : campagnes d'inventaire physique : consulter (READ), créer, renommer, scanner et clôturer
    // (UPDATE), supprimer (PURGE). Droit dedie : il suivait celui des fiches, sans suppression possible.
   public const RIGHT_INVENTORY = 'plugin_assetsign_inventory';

    // Issue #645 : lecture de chaque onglet du plugin sur les tickets et sur les équipements (TabRight).
   public const RIGHT_TAB_TICKET_HANDOVER = 'plugin_assetsign_tab_ticket_handover';
   public const RIGHT_TAB_TICKET_PREPARATION = 'plugin_assetsign_tab_ticket_preparation';
   public const RIGHT_TAB_TICKET_CUSTODY = 'plugin_assetsign_tab_ticket_custody';
   public const RIGHT_TAB_ASSET_ASSETSIGN = 'plugin_assetsign_tab_asset_assetsign';
   public const RIGHT_TAB_ASSET_MAINTENANCE = 'plugin_assetsign_tab_asset_maintenance';
   public const RIGHT_TAB_ASSET_PASSPORT = 'plugin_assetsign_tab_asset_passport';
   public const RIGHT_TAB_ASSET_MOVEMENT = 'plugin_assetsign_tab_asset_movement';
   public const RIGHT_TAB_ASSET_WIPE = 'plugin_assetsign_tab_asset_wipe';
   public const RIGHT_TAB_ASSET_CUSTODY = 'plugin_assetsign_tab_asset_custody';

   private const ALL_RIGHTS = [self::RIGHT_ASSETSIGN, self::RIGHT_CONFIG, self::RIGHT_TEMPLATE, self::RIGHT_MAINTENANCE, self::RIGHT_CUSTODY, self::RIGHT_INTERVENTION, self::RIGHT_CAMPAIGN, self::RIGHT_CHARTER, self::RIGHT_EXEMPTION, self::RIGHT_INVENTORY];

    /**
     * Droits recus a la mise a niveau par les profils qui modifient deja la configuration du plugin, et par
     * eux seuls (hors administrateurs) : chartes (issue #590), derogations (issue #652).
     */
   private const RIGHTS_FROM_CONFIG = [self::RIGHT_CHARTER => ALLSTANDARDRIGHT, self::RIGHT_EXEMPTION => CREATE];

    /** Droits d'onglet : créés par TabRight::install(), jamais réécrits ensuite. */
   private const TAB_RIGHTS = [
       self::RIGHT_TAB_TICKET_HANDOVER,
       self::RIGHT_TAB_TICKET_PREPARATION,
       self::RIGHT_TAB_TICKET_CUSTODY,
       self::RIGHT_TAB_ASSET_ASSETSIGN,
       self::RIGHT_TAB_ASSET_MAINTENANCE,
       self::RIGHT_TAB_ASSET_PASSPORT,
       self::RIGHT_TAB_ASSET_MOVEMENT,
       self::RIGHT_TAB_ASSET_WIPE,
       self::RIGHT_TAB_ASSET_CUSTODY,
   ];

    /**
     * Droits operationnels (utilisation quotidienne : consulter/creer/modifier
     * des remises et des fiches de maintenance) accordes par defaut aux profils
     * "Admin" et "Technician" - ce sont eux qui traitent les remises/restitutions/
     * maintenances au quotidien, contrairement a RIGHT_CONFIG/RIGHT_TEMPLATE
     * (parametrage du plugin) qui restent reserves aux administrateurs. Sans ce
     * pre-reglage, un technicien fraichement installe n'a acces a AUCUNE
     * fonctionnalite du plugin (verifie en conditions reelles : rights=0 sur
     * les 4 droits pour tout profil autre que Super-Admin) et un Super-Admin
     * doit deviner qu'il faut aller les accorder a la main dans Administration
     * > Profils avant que qui que ce soit d'autre ne puisse s'en servir.
     * READ+CREATE+UPDATE (pas DELETE/PURGE, plus prudent par defaut : la
     * suppression d'une fiche signee reste une action reservee aux administrateurs).
     */
   private const DEFAULT_OPERATIONAL_PROFILES = ['Admin', 'Technician'];
   private const DEFAULT_OPERATIONAL_RIGHTS   = [self::RIGHT_ASSETSIGN, self::RIGHT_MAINTENANCE, self::RIGHT_INTERVENTION];

   public static function install(Migration $migration): void {
       global $DB;

       // \ProfileRight::addProfileRights() (coeur GLPI) fait un INSERT sans
       // verification d'existence prealable pour CHAQUE profil : correct la
       // toute premiere fois, mais install() est aussi rejoue a chaque montee
       // de version du plugin (cf. Plugin::checkPluginState(), qui marque le
       // plugin NOTUPDATED des que le numero de version change, puis relance
       // son install() au clic sur "Mettre a jour"). Un second appel a
       // addProfileRights() y echoue alors avec une erreur fatale ("Duplicate
       // entry ... for key 'unicity'"), constate en conditions reelles en
       // testant une montee de version. On reconstruit donc ici la meme
       // logique (un droit par profil) mais en ne creant que les couples
       // profil/droit manquants : ce qui couvre aussi le cas d'un nouveau
       // profil cree apres la premiere installation.
       $existing = [];
      foreach ($DB->request(['FROM' => \ProfileRight::getTable(), 'WHERE' => ['name' => [...self::ALL_RIGHTS, ...self::TAB_RIGHTS]]]) as $row) {
          $existing[$row['profiles_id'] . '|' . $row['name']] = (int) $row['rights'];
      }
       // Issues #590, #652 et #709 : profil => droits a donner a la creation de la ligne.
       $fromConfig = [];

       $operationalProfileNames = [];
      foreach ($DB->request(['FROM' => \Profile::getTable(), 'WHERE' => ['name' => self::DEFAULT_OPERATIONAL_PROFILES]]) as $profile) {
          $operationalProfileNames[(int) $profile['id']] = true;
      }

      foreach ($DB->request(['FROM' => \Profile::getTable()]) as $profile) {
         foreach (self::ALL_RIGHTS as $right) {
            if (!isset($existing[$profile['id'] . '|' . $right])) {
                // Uniquement a la creation de la ligne (jamais reecrit ensuite,
                // meme lors d'une montee de version) : un admin qui revoque ce
                // droit par la suite voit son choix respecte, pas ecrase au
                // prochain "Mettre a jour" du plugin.
                $isOperational = isset($operationalProfileNames[(int) $profile['id']])
                    && in_array($right, self::DEFAULT_OPERATIONAL_RIGHTS, true);

               $DB->insert(\ProfileRight::getTable(), [
                  'profiles_id' => $profile['id'],
                  'name'        => $right,
                  'rights'      => $isOperational ? (READ | CREATE | UPDATE) : 0,
               ]);
               $configures = (($existing[$profile['id'] . '|' . self::RIGHT_CONFIG] ?? 0) & UPDATE) !== 0;
               if (isset(self::RIGHTS_FROM_CONFIG[$right]) && $configures) {
                  $fromConfig[(int) $profile['id']][$right] = self::RIGHTS_FROM_CONFIG[$right];
               }
               if ($right === self::RIGHT_INVENTORY) {
                  $fromConfig[(int) $profile['id']][$right] = self::initialInventoryRights(
                      $existing[$profile['id'] . '|' . self::RIGHT_ASSETSIGN] ?? null,
                      isset($operationalProfileNames[(int) $profile['id']]),
                      $configures
                  );
               }
            }
         }
      }

       // Par le coeur : les sessions ouvertes de ces profils relisent leurs droits.
      foreach ($fromConfig as $profileId => $rights) {
          \ProfileRight::updateProfileRights($profileId, $rights);
      }

       // Octroie tous les droits standards aux profils administrateurs,
       // pour que le plugin soit immediatement utilisable apres installation.
       // updateProfileRights() est deja idempotent (verifie l'existence avant
       // d'inserer/mettre a jour), contrairement a addProfileRights() ci-dessus.
       // Volontairement rejoue a chaque montee de version (contrairement au
       // pre-reglage Admin/Technician ci-dessus) : un administrateur doit toujours
       // pouvoir tout faire, c'est le filet de securite du plugin.
      foreach (self::getAdministratorProfileIds() as $profileId) {
          \ProfileRight::updateProfileRights($profileId, array_fill_keys(self::ALL_RIGHTS, ALLSTANDARDRIGHT));
      }

       TabRight::install($existing);
   }

    /**
     * Issue #709 : droits d'inventaire à la création de la ligne. Lecture et modification reprennent celles
     * des fiches, qui les donnaient jusque-là ; la suppression n'est donnée qu'aux profils qui modifient la
     * configuration du plugin. Aux autres, un administrateur la donne.
     *
     * @param int|null $assetsignRights droits actuels sur les fiches, null à la première installation
     */
   private static function initialInventoryRights(?int $assetsignRights, bool $isOperational, bool $configures): int {
       $rights = $assetsignRights ?? ($isOperational ? READ | UPDATE : 0);

       return ($rights & (READ | UPDATE)) | ($configures ? PURGE : 0);
   }

    /**
     * Issue #512 (assistant de configuration) : un profil autre qu'un profil administrateur
     * peut-il au moins consulter les fiches signées ?
     */
   public static function otherProfilesHaveRights(): bool {
       $criteria = [
           'name'   => self::RIGHT_ASSETSIGN,
           'rights' => ['>', 0],
       ];
       $adminIds = self::getAdministratorProfileIds();
       if ($adminIds !== []) {
          $criteria['NOT'] = ['profiles_id' => $adminIds];
       }

       return countElementsInTable(\ProfileRight::getTable(), $criteria) > 0;
   }

    /**
     * Profils administrateurs, reconnus a leurs droits et non a leur libelle (issue #457 : avec des
     * profils renommes, `name = 'Super-Admin'` ne trouvait aucun profil et personne ne recevait les
     * droits du plugin) : ceux qui ont le droit `config` du coeur en modification, plus le profil
     * nomme « Super-Admin » s'il existe (comportement anterieur conserve).
     *
     * Aucune elevation : c'est le critere du coeur pour « controle toute l'instance ».
     * ProfileRight::prepareInputForAdd()/prepareInputForUpdate() laissent un detenteur de `config`
     * UPDATE accorder n'importe quel droit a n'importe quel profil, le sien compris : ce profil
     * pouvait deja s'accorder lui-meme tous les droits du plugin.
     *
     * @return list<int>
     */
   private static function getAdministratorProfileIds(): array {
       global $DB;

       $ids = [];
       $configAdmins = $DB->request([
           'SELECT' => ['profiles_id'],
           'FROM'   => \ProfileRight::getTable(),
           'WHERE'  => ['name' => 'config', 'rights' => ['&', UPDATE]],
       ]);
      foreach ($configAdmins as $row) {
          $ids[(int) $row['profiles_id']] = true;
      }
      foreach ($DB->request(['SELECT' => ['id'], 'FROM' => \Profile::getTable(), 'WHERE' => ['name' => 'Super-Admin']]) as $row) {
          $ids[(int) $row['id']] = true;
      }

       return array_keys($ids);
   }

   public function getTabNameForItem(\CommonGLPI $item, $withtemplate = 0) {
      return self::canManage($item) ? self::createTabEntry(Config::getTypeName(), 0, null, 'ti ti-signature') : '';
   }

   public static function displayTabContentForItem(\CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
       // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem().
      if (!self::canManage($item)) {
          return false;
      }
       $rights = self::getRightsMatrix();
       $moduleLabels = array_column($rights, 'label', 'field');
       TemplateRenderer::getInstance()->display('@assetsign/profile_rights.html.twig', [
           'item'   => $item,
           'title'  => Config::getTypeName(),
           'rights' => $rights,
           'tabs'   => [
               [
                   'title'        => __('Onglets des tickets', 'assetsign'),
                   'rights'       => TabRight::getRightsMatrix(TabRight::TICKET),
                   'requirements' => TabRight::getRequirements(TabRight::TICKET, $moduleLabels),
               ],
               [
                   'title'        => __('Onglets des équipements', 'assetsign'),
                   'rights'       => TabRight::getRightsMatrix(TabRight::ASSET),
                   'requirements' => TabRight::getRequirements(TabRight::ASSET, $moduleLabels),
               ],
           ],
       ]);

       return true;
   }

    /**
     * Une ligne par fonction du plugin. Les droits des onglets (issue #645) et celui du compte rendu
     * d'intervention, propre à un onglet du ticket, sont dans TabRight::getRightsMatrix() ; tous figurent
     * dans l'onglet (controle commun « profile-right »).
     *
     * @return list<array<string, mixed>>
     */
   public static function getRightsMatrix(): array {
       return [
           ['itemtype' => Assetsign::class, 'label' => Assetsign::shortTypeName(\Session::getPluralNumber()), 'field' => self::RIGHT_ASSETSIGN],
           ['itemtype' => Maintenance::class, 'label' => Maintenance::getTypeName(\Session::getPluralNumber()), 'field' => self::RIGHT_MAINTENANCE],
           ['itemtype' => Template::class, 'label' => Template::getTypeName(\Session::getPluralNumber()), 'field' => self::RIGHT_TEMPLATE],
           ['itemtype' => CustodyCase::class, 'label' => CustodyCase::getTypeName(\Session::getPluralNumber()), 'field' => self::RIGHT_CUSTODY],
           // Issue #573 : seule la suppression définitive est contrôlée par ce droit.
           ['rights' => [PURGE => _x('button', 'Delete permanently')], 'label' => __('Suppression des campagnes d\'attestation', 'assetsign'), 'field' => self::RIGHT_CAMPAIGN],
           // Issue #590 : lecture, ajout, modification et suppression des chartes.
           ['itemtype' => Charter::class, 'label' => __('Chartes informatiques et conditions particulières', 'assetsign'), 'field' => self::RIGHT_CHARTER],
           // Issue #652 : accorder et retirer une dérogation ; la voir suit la lecture des attributions.
           ['rights' => [CREATE => __('Create')], 'label' => __('Dotation - Dérogation', 'assetsign'), 'field' => self::RIGHT_EXEMPTION],
           // Issue #709 : la modification couvre la création, le nom, les scans et la clôture.
           ['rights' => [READ => __('Read'), UPDATE => __('Update'), PURGE => _x('button', 'Delete permanently')], 'label' => PhysicalInventory::getTypeName(\Session::getPluralNumber()), 'field' => self::RIGHT_INVENTORY],
           // Seule la modification du parametrage est controlee (Config::RIGHTNAME, UPDATE).
           ['rights' => [READ => __('Read'), UPDATE => __('Update')], 'label' => __('Setup'), 'field' => self::RIGHT_CONFIG],
       ];
   }

    /**
     * Droit « profile » du coeur, et acces au plugin : on ne delegue pas des droits sur un
     * module qu'on ne voit pas. Un profil en interface simplifiee n'a pas acces au plugin.
     *
     * Issue #457 : un administrateur GLPI (droit `config` UPDATE du coeur) voit toujours
     * l'onglet, meme sans droit du plugin. Sinon un profil renomme (ni « Super-Admin » ni
     * « Admin »/« Technician » a l'installation) ne recoit aucun droit AssetSign, et personne
     * ne peut plus les accorder. Meme regle que le coeur : ProfileRight::prepareInputForAdd()
     * et prepareInputForUpdate() laissent un detenteur de `config` UPDATE accorder des droits
     * qu'il ne detient pas, et les retirent a tout autre utilisateur. L'enregistrement reste
     * celui du coeur (front/profile.form.php : droit `profile` UPDATE, jeton CSRF), cette
     * methode ne decide que de l'affichage de l'onglet.
     */
   private static function canManage(\CommonGLPI $item): bool {
       return $item instanceof \Profile && !$item->isNewItem()
           && ($item->fields['interface'] ?? '') === 'central'
           && \Profile::canView()
           && (\Session::haveRightsOr(self::RIGHT_ASSETSIGN, [READ, UPDATE]) || \Session::haveRight('config', UPDATE));
   }

   public static function uninstall(): void {
       \ProfileRight::deleteProfileRights([...self::ALL_RIGHTS, ...self::TAB_RIGHTS]);
   }
}
