# Installation

## Prérequis

- GLPI 11.0.x - **11.0.8 ou plus récent recommandé** (corrige plusieurs failles de sécurité critiques du cœur GLPI lui-même : RCE, injection SQL, contournement MFA : sans lien avec ce plugin, mais applicable à toute instance GLPI 11).
- **ou** GLPI 12.x : même paquet, aucune manipulation particulière (installation et suite de tests vérifiées en CI sur GLPI 12.0.0, version finale du 7 octobre 2026).
- PHP 8.2+ (testé en CI avec PHP 8.2 et PHP 8.5 ; GLPI 12 exige PHP 8.3+)
- MariaDB / MySQL
- Un serveur SMTP configuré dans GLPI (pour l'envoi des e-mails de remise et de relance)
- Composer **seulement pour une installation depuis les sources** (`git clone`) ou pour développer sur le plugin : l'archive de release contient déjà les dépendances, voir ci-dessous.

Le dossier `vendor/` (Dompdf et ses dépendances, dépendances de production uniquement) **n'est pas versionné** dans ce dépôt, comme dans tous les plugins de la [charte commune](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md) (section 4). L'**archive de release** l'embarque déjà, sans aucun fichier de développement : c'est la méthode recommandée sur un serveur sans Composer. Depuis les sources (`git clone`), installez-le avec `composer install --no-dev` ; `composer.lock` est versionné, pour que chacun obtienne exactement les mêmes versions. Les dépendances de développement (PHPUnit, PHPStan...) ne servent qu'aux tests : voir [ARCHITECTURE.md](ARCHITECTURE.md#tests-automatisés).

## Installation

### 1. Récupérer le code sur le serveur GLPI

Trois façons de faire, au choix :

**a) `git clone`** (pratique pour ensuite `git pull` lors des mises à jour ; demande Composer) :
```bash
cd /chemin/vers/glpi/plugins
git clone https://github.com/parime/assetsign-glpi.git assetsign
cd assetsign
composer install --no-dev --optimize-autoloader
```

**b) Archive de release** - téléchargez `assetsign-glpi-X.Y.Z.zip` depuis la [page des releases](https://github.com/parime/assetsign-glpi/releases) et extrayez-la dans `plugins/` :
```bash
cd /chemin/vers/glpi/plugins
unzip assetsign-glpi-X.Y.Z.zip
```
L'archive contient déjà un dossier `assetsign/` à la racine, avec ses dépendances (`vendor/`) : pas d'étape supplémentaire de renommage ni de `composer install`.

**c) Sans `git` ni `unzip` disponibles sur le serveur** (ex: conteneur minimal) : récupère l'archive de la branche `main` via `curl` et l'extension PHP `ZipArchive` (quasi toujours présente, GLPI lui-même en dépend) :
```bash
cd /chemin/vers/glpi/plugins
curl -L -o assetsign.zip https://github.com/parime/assetsign-glpi/archive/refs/heads/main.zip
php -r '$z = new ZipArchive; $z->open("assetsign.zip"); $z->extractTo("."); $z->close();'
mv assetsign-glpi-main assetsign
rm assetsign.zip
```
Contrairement à l'archive de release (b), celle-ci contient un dossier `assetsign-glpi-main/` à renommer : c'est l'archive brute générée par GitHub pour la branche, pas une release construite par ce dépôt. Elle exclut malgré tout les fichiers de développement/CI (`tests/`, `.github/`...) grâce au même mécanisme `.gitattributes` que les releases, mais **ne contient pas `vendor/`** : lancez ensuite `composer install --no-dev --optimize-autoloader` dans `assetsign/`, ou préférez l'archive de release (b).

Important, dans les trois cas : le dossier doit impérativement s'appeler **`assetsign`** - GLPI déduit la clé du plugin (`plugin_version_assetsign()`, etc.) du nom du dossier dans `plugins/`.

### 2. Installer et activer dans GLPI

Depuis l'interface (**Configuration > Plugins**) : trouvez « Assetsign & signature », cliquez **Installer** puis **Activer**.

Ou en ligne de commande :
```bash
php bin/console plugin:install assetsign
php bin/console plugin:activate assetsign
```

### 3. Accorder les droits aux profils qui en ont besoin

**Après une installation fraîche, seuls les profils administrateurs ont accès au plugin** : le profil Super-Admin et tout profil qui a le droit « Configuration » de GLPI en modification, quel que soit son nom (profils renommés compris). Ces profils retrouvent tous les droits du plugin à chaque mise à jour. Les profils **Admin** et **Technician** reçoivent automatiquement un droit d'usage courant (consulter/créer/modifier des remises et des fiches de maintenance, mais pas les supprimer ni toucher à la configuration) : c'est suffisant pour qu'un technicien puisse traiter les remises au quotidien sans intervention supplémentaire. Tout autre profil (Self-Service, Read-Only, Hotliner, Supervisor...) reste sans aucun droit tant que vous ne le lui accordez pas explicitement.

Pour donner accès à un profil supplémentaire, ou pour ajuster ce qui est accordé par défaut à Admin/Technician : **Administration > Profils**, ouvrez le profil concerné, onglet **« Assetsign & signature »**, cochez les droits voulus (attributions, maintenance, gabarits, inventaires physiques, configuration...) et enregistrez. Le même écran choisit les onglets du plugin que ce profil voit sur les tickets et sur les équipements (« Lecture » de chaque onglet, en plus de la fonction qu'il affiche ; voir [USER_GUIDE.md](USER_GUIDE.md#choisir-les-onglets-affichés-profil-par-profil)). Ce réglage est propre à chaque profil et n'est jamais réappliqué automatiquement par une future mise à jour du plugin : vos choix sont conservés.

### 4. Configurer

Tous les réglages se font depuis la page du plugin : **Configuration > Plugins**, clic sur **AssetSign** (ou sur l'icône Configurer). Un sélecteur en haut de la page choisit l'entité réglée ; l'onglet AssetSign de la fiche d'une entité mène à cette même page. Les intitulés (gabarits, accessoires, kits, points de contrôle) sont dans **Configuration > Intitulés**. Pour l'usage quotidien, le plugin n'ajoute qu'une entrée au menu : **Parc > AssetSign**.

Le formulaire de configuration est organisé en sept rubriques, chacune avec ses pages. L'onglet **Général** en a six : Essentiel, Envoi et relances, Signature et PDF, Espace des utilisateurs, Renouvellement et prêts, Fonctions facultatives. Après « Enregistrer », la page se rouvre au même endroit. Chaque page est affichée avec un aperçu du PDF qui se met à jour automatiquement dès qu'un réglage change, avant même d'enregistrer :

![Page de configuration avec onglets et aperçu en direct](docs/screenshots/config.png)

**La configuration est indépendante par entité, avec héritage automatique.** Deux façons d'y accéder, qui affichent le même formulaire :
- la page **Administration > Assetsign & signature > Configuration**, qui édite l'entité actuellement active dans le sélecteur en haut de l'écran ;
- l'onglet **« Assetsign & signature »** directement sur la fiche d'une entité (Configuration > Entités > *nom de l'entité*), pour éditer précisément la configuration de cette entité-là.

Une entité qui n'a jamais été configurée hérite automatiquement des réglages de son entité parente la plus proche qui en a une (pas forcément la racine : une organisation à plusieurs niveaux peut configurer une entité intermédiaire et voir ses entités enfants en hériter). Une entité peut aussi n'écraser qu'une partie des réglages (par exemple juste son adresse d'expédition) tout en restant sur le même logo que le reste du groupe : voir la case **« Imposer ce logo à toutes les entités enfants »**, qui permet justement à une entité parente de forcer un réglage précis sur toute sa descendance même quand celle-ci a sa propre configuration.

Depuis ce formulaire, réglez notamment :

- l'adresse d'expédition, les délais de relance, la durée de validité du lien de signature,
- **les types de matériel gérés** : retirez de la liste ce que vous ne voulez pas voir passer par le plugin (par défaut : ordinateurs, écrans, périphériques, téléphones). Vos actifs personnalisés apparaissent aussi automatiquement dans cette liste dès qu'ils sont actifs.
- **les déclencheurs par affectation** (première affectation, réaffectation, restitution) : basés sur le champ "Utilisateur" du matériel, ce qui convient à la plupart des GLPI. Un transfert direct entre deux personnes est traité comme une remise normale au nouveau détenteur.
- **les déclencheurs par État** (optionnel) : si votre organisation pilote plutôt le cycle de vie du matériel via son État (ex. "En prêt" / "Disponible") que via l'affectation directe, choisissez ici, parmi vos propres États existants, ceux qui doivent déclencher une remise, une restitution, un don ou une vente. Cliquez dans la liste, tapez quelques lettres, choisissez ; la croix retire un État.

Si les deux mécanismes sont configurés et se déclenchent en même temps, une seule assetsign est créée : le déclenchement par affectation est prioritaire.

Vérifiez aussi que les notifications GLPI sont actives (**Configuration > Notifications**, mode "Email"), et que le serveur SMTP est configuré. Les notifications et les modèles d'e-mails du plugin y portent tous un nom qui commence par « AssetSign - » (par exemple « AssetSign - Relance de signature ») : filtrez la liste sur « AssetSign » pour les retrouver.

## Vérifier que ça fonctionne

1. Affectez un ordinateur à un utilisateur ayant **un compte GLPI actif et une adresse e-mail valide**.
2. Une entrée apparaît dans **Assetsign & signature > Assetsigns** avec le statut « Envoyé ».
3. L'utilisateur reçoit un e-mail avec un lien vers la page de signature.
4. S'il n'est pas déjà connecté, GLPI le redirige vers la page de connexion, puis le ramène sur le lien d'origine une fois authentifié.
5. Il consulte le PDF, signe à l'écran, valide.
6. Le PDF signé apparaît dans l'onglet **Documents** du matériel *et* de la fiche utilisateur ; le statut de la remise passe à « Signé ».

## Mettre à jour le plugin

Une modification du code (nouvelle fonctionnalité, correctif) ne se signale jamais automatiquement côté GLPI : ce dépôt est hors du Marketplace officiel. La marche à suivre :

1. Sur le serveur GLPI, récupérez le nouveau code par la même méthode qu'à l'installation (voir [Installation](#installation) ci-dessus) :
   - `git pull` si vous avez cloné le dépôt (`update.sh`, à l'étape 2, réinstalle alors les dépendances avec `composer install --no-dev`) ;
   - ou re-téléchargez l'archive ZIP en remplaçant le dossier `assetsign/` par son contenu ;
   - ou, sans `git` disponible, re-jouez la méthode `curl` + `ZipArchive` (méthode c) en écrasant l'ancien dossier :
     ```bash
     cd /chemin/vers/glpi/plugins
     rm -rf assetsign
     curl -L -o assetsign.zip https://github.com/parime/assetsign-glpi/archive/refs/heads/main.zip
     php -r '$z = new ZipArchive; $z->open("assetsign.zip"); $z->extractTo(".");  $z->close();'
     mv assetsign-glpi-main assetsign
     rm assetsign.zip
     ```
     `rm -rf assetsign` avant de ré-extraire (plutôt que d'extraire par-dessus) : une simple extraction par-dessus ne supprime jamais un fichier qu'une version plus récente aurait retiré, ne laissant que des fichiers orphelins inoffensifs mais jamais un dossier réellement à jour.
2. Lancez `sh update.sh` (depuis `plugins/assetsign/`) : pour une copie clonée avec git, il installe d'abord les dépendances (`composer install --no-dev`) ; puis il regroupe les trois étapes qu'il est facile d'oublier ou de faire dans le mauvais ordre : migration de la base (`plugin:install --force`, sans risque si déjà à jour), réactivation, et vidage du cache GLPI (`cache:clear`).

Le détail de ce que fait `update.sh`, et pourquoi chaque étape est nécessaire :
- **Migration de la base** (`php bin/console plugin:install assetsign --force`) : nécessaire si le changement ajoute une table ou un champ. GLPI ne le fait jamais tout seul après un simple remplacement de fichiers, même si le numéro de version dans `setup.php` (`PLUGIN_ASSETSIGN_VERSION`) a été incrémenté (il l'est systématiquement à chaque changement de structure) : sans cette étape, GLPI affiche bien le plugin comme "à mettre à jour" sur **Configuration > Plugins**, mais les nouvelles tables/colonnes n'existent pas tant que le bouton (ou cette commande) n'a pas été actionné.
- **Vidage du cache** (`php bin/console cache:clear`) : indispensable dès qu'un fichier `.twig` a changé (gabarit de PDF, de page de configuration, d'e-mail...). En environnement de production réel (pas un `git clone` sur poste de dev), GLPI désactive volontairement l'auto-rechargement de Twig (`Glpi\Application\Environment::shouldExpectResourcesToChange()` renvoie `false`) : sans ce vidage, l'ancienne version compilée du gabarit continue d'être servie indéfiniment, **sans aucune erreur ni avertissement** - le nouveau fichier est bien sur le disque, mais jamais rendu. Piège rencontré en conditions réelles (constaté après une mise à jour où la page de configuration affichait encore l'ancien texte d'aperçu, sans aucun onglet, malgré un `git pull` réussi et le bon numéro de version sur disque) et documenté dans [TROUBLESHOOTING.md](TROUBLESHOOTING.md).
- **OPcache**, si activé sur le serveur (fréquent en production, indépendant du cache GLPI ci-dessus) : `update.sh` tente désormais de le vider automatiquement lui-même (3 essais avec courte pause) en appelant `front/opcache_reset.php` juste après la réactivation du plugin : ce endpoint s'exécute dans le pool web (Apache/PHP-FPM), où OPcache est une mémoire réellement partagée entre tous les workers, contrairement au processus CLI de `update.sh` lui-même. Si cet appel échoue (serveur web injoignable en `localhost`, `curl`/`wget` absents...), `update.sh` l'indique clairement et affiche alors le rappel habituel : un redémarrage manuel de PHP-FPM/Apache peut rester nécessaire pour que le nouveau **code PHP** soit réellement rechargé (droits root généralement requis, `update.sh` ne peut pas le faire lui-même dans ce cas).

## Sauvegarde des données du plugin

Le plugin sauvegarde ses données avant de les modifier ou de les supprimer : une désinstallation
faite par erreur ou une mise à jour qui échoue à mi-chemin (MariaDB n'annule pas une modification
de structure) ne coûte pas l'historique des remises et des preuves de signature. Composant commun à
tous nos plugins (modèle `glpi-plugin-template`).

**Ce qui est dans le fichier** : toutes les tables du plugin (structure et lignes : fiches,
signatures et leurs empreintes, campagnes, attestations, arrivées, départs, passeport, chaînes de
possession, gabarits, configuration par entité...), ses réglages globaux, ses droits dans chaque
profil, et les **liens** entre ses fiches et les documents GLPI (pièces jointes, photos de l'état
des lieux, justificatifs).

**Ce qui n'est PAS dans le fichier : les documents eux-mêmes.** Les PDF signés, les pièces jointes
et les photos sont des documents GLPI (**Gestion > Documents**, fichiers sous `files/`). La
désinstallation ne les supprime pas : ils restent rattachés au matériel et aux utilisateurs. Ils se
sauvegardent avec GLPI (base de données et dossier `files/`), comme tous les documents de GLPI.
Chaque sauvegarde et chaque restauration le rappellent en console, et la liste des sauvegardes
indique le contenu de chaque fichier. La sauvegarde ne supprime jamais rien : ni document, ni
fiche, ni ancienne sauvegarde.

Ne sont pas non plus dans le fichier : l'historique GLPI des fiches, leurs notes et les recherches
enregistrées, que la désinstallation retire ; les réglages des actions automatiques (recréés avec
leurs valeurs par défaut à la réinstallation) ; les modèles de notification.

**Quand** :

- **avant la désinstallation** : export complet. S'il échoue (disque plein, dossier non
  inscriptible), la désinstallation s'arrête avec un message, **rien n'est supprimé** et le plugin
  reste installé ;
- **avant chaque mise à jour** : copie `pre-update-<version>.jsonl.gz`. Elle n'est **jamais
  écrasée** : si la mise à jour échoue puis est relancée, la copie garde l'état d'avant la première
  tentative. Si la copie échoue, la mise à jour n'est pas lancée ;
- **à la demande** : `php bin/console plugins:assetsign:backup:create`.

**Où** : `files/_plugins/assetsign/backups/` (sous le dossier des fichiers de GLPI, hors de la
racine web), lisible par le seul compte du serveur web. Aucune page de GLPI ne liste ni ne
télécharge ces fichiers : tout passe par la console du serveur.

**Restaurer** (console, dans le dossier de GLPI, avec le compte du serveur web, par exemple
`sudo -u www-data`) :

```sh
php bin/console plugins:assetsign:backup:list                        # sauvegardes présentes et leur contenu
php bin/console plugins:assetsign:backup:restore <fichier>           # simulation : rien n'est écrit
php bin/console plugins:assetsign:backup:restore <fichier> --apply   # restauration
php bin/console plugins:assetsign:backup:rollback [--apply]          # copie d'avant la dernière mise à jour
```

- Après une désinstallation, **réinstallez et activez d'abord le plugin** (les commandes n'existent
  que pour un plugin activé), puis restaurez le fichier `uninstall-<date>-<heure>.jsonl.gz`.
- La simulation affiche, table par table, le nombre de lignes de la sauvegarde et le nombre de
  lignes actuelles qu'elles remplaceraient, puis le nombre de documents cités par les fiches et
  **combien sont introuvables dans GLPI** (supprimés depuis la sauvegarde). Restaurez d'abord ces
  documents depuis la sauvegarde de GLPI : sinon les fiches concernées reviennent sans leur fichier.
- Avec `--apply`, l'état remplacé est d'abord sauvegardé (`pre-restore-<date>-<heure>.jsonl.gz`).
  Les liens vers les documents sont remis seulement vers un document encore présent, sans doublon ;
  aucun document n'est créé, modifié ni supprimé.
- Des données plus anciennes que le plugin installé (ou une copie d'avant mise à jour) repassent
  le plugin **à mettre à jour** : lancez sa mise à jour (**Configuration > Plugins**, ou
  `sh update.sh`) pour rejouer la migration. Des données d'une version plus récente sont refusées.
- Les fichiers sont signés avec la clé de chiffrement de GLPI (`config/glpicrypt.key`) : un fichier
  modifié, tronqué ou venu d'une autre instance de GLPI est refusé avant toute écriture. Pour
  restaurer sur un autre serveur, il faut la même clé.

**Si le plugin ne s'active plus après une mise à jour ratée** : GLPI ne charge les commandes que
d'un plugin activé. Pour lancer le retour arrière, sur une base sauvegardée, remettez le plugin à
l'état « activé » pour la version de ses fichiers (affichée dans **Configuration > Plugins**) :

```sql
UPDATE glpi_plugins SET state = 1, version = '<version des fichiers>' WHERE directory = 'assetsign';
```

puis `php bin/console plugins:assetsign:backup:rollback` (simulation) et
`php bin/console plugins:assetsign:backup:rollback --apply`. Le plugin repasse « à mettre à
jour » ; corrigez la cause de l'échec, puis relancez la mise à jour.

**Secrets** : l'adresse du webhook de messagerie (Teams, Slack, Mattermost), chiffrée par la clé de
GLPI, reste chiffrée dans la sauvegarde. Une valeur dont le nom évoque un secret sans être chiffrée
n'est pas copiée. L'empreinte SHA-256 des liens de signature en attente est gardée (le lien lui-même
n'est jamais enregistré et l'empreinte ne permet pas de le retrouver), ainsi que les réglages du
passeport matériel.

**Données personnelles, conservation** : une sauvegarde contient des données personnelles (noms
des bénéficiaires, signatures, adresses IP de signature, départs et arrivées). Traitez ces fichiers
comme la base de GLPI : accès limité, mention dans le registre des traitements, durée de
conservation de votre politique. Le plugin ne supprime jamais une sauvegarde : retirez à la main
celles qui ne servent plus. Une restauration rend aussi les données que l'anonymisation du
passeport avait effacées depuis : relancez-la (action automatique `passportAnonymize`) après une
restauration ancienne.
