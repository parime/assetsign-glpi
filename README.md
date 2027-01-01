# AssetSign : Remise, restitution, don et vente de matériel avec signature électronique

[![Licence: GPLv3](https://img.shields.io/badge/licence-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](composer.json) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/assetsign-glpi/ci.yml?branch=main&label=CI)](https://github.com/parime/assetsign-glpi/actions/workflows/ci.yml) [![Version](https://img.shields.io/github/v/release/parime/assetsign-glpi?label=version)](https://github.com/parime/assetsign-glpi/releases/latest) [![Téléchargements](https://img.shields.io/github/downloads/parime/assetsign-glpi/total?label=t%C3%A9l%C3%A9chargements)](https://github.com/parime/assetsign-glpi/releases) [![PHPStan niveau 6](https://img.shields.io/badge/PHPStan-niveau%206-brightgreen)](phpstan.neon.dist) [![Barrière qualité](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Couverture](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Sécurité](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Fiabilité](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![Maintenabilité](https://sonarcloud.io/api/project_badges/measure?project=parime_assetsign-glpi&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_assetsign-glpi) [![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/parime/assetsign-glpi/badge)](https://scorecard.dev/viewer/?uri=github.com/parime/assetsign-glpi)

<p align="center"><img src="docs/banner.png" alt="AssetSign : Signature, suivi, traçabilité" width="180"></p>

<p align="center"><strong>La preuve écrite de chaque remise de matériel, sans papier, sans tableur, sans y penser. Et le suivi de chaque appareil, de l'arrivée à la fin de vie.</strong></p>

Créé par **Vincent GUILLOTTE**.

🇫🇷 **Français** | [🇬🇧 English](README.en.md)

## Sommaire

- [Qu'est-ce que ce plugin ?](#quest-ce-que-ce-plugin-)
- [Ce qui le distingue](#ce-qui-le-distingue)
- [Installation](#installation)
- [Aperçu](#aperçu)
- [Documentation](#documentation)
- [Licence](#licence)

## Qu'est-ce que ce plugin ?

Quand un ordinateur, un écran, un téléphone ou tout autre matériel est remis à quelqu'un dans l'entreprise, il faut souvent une trace écrite : que le bénéficiaire reconnaît avoir reçu tel matériel, dans tel état, à telle date, et qu'il accepte les conditions d'usage (charte informatique, conditions générales...). En pratique, cette étape est souvent oubliée, faite sur papier et jamais archivée, ou gérée à la main dans un tableur : jusqu'au jour où un litige ou un audit la réclame, et qu'elle n'existe nulle part.

Ce plugin l'automatise entièrement à partir de GLPI, l'outil que vos techniciens utilisent déjà pour gérer le parc : sans nouvel écran à apprendre, sans service externe à payer :

1. Un technicien affecte un matériel à un utilisateur dans GLPI (comme il le fait déjà normalement).
2. Le plugin le détecte automatiquement et génère une **fiche de remise en PDF** (matériel, bénéficiaire, accessoires, conditions générales, charte informatique).
3. Le bénéficiaire reçoit un **e-mail** avec un lien vers cette fiche.
4. Il se connecte à GLPI avec son propre compte, **consulte le PDF et signe à l'écran** (souris, doigt ou stylet).
5. Le **PDF signé** est automatiquement archivé : sur la fiche du matériel *et* sur la fiche de l'utilisateur, consultable à tout moment.
6. Si le bénéficiaire ne signe pas, le plugin **relance automatiquement** puis marque le document comme expiré au bout d'un délai configurable.

Le même mécanisme fonctionne aussi en sens inverse : quand un matériel est **restitué** (désaffecté), une fiche de restitution peut être générée et signée de la même façon. Deux workflows supplémentaires existent aussi pour un **Don** ou une **Vente** de matériel, y compris à une personne ou une association extérieure à l'entreprise : voir le [guide d'utilisation](USER_GUIDE.md) pour le détail complet des fonctionnalités.

**Sécurité** : la page de signature n'est jamais accessible par un simple lien anonyme : il faut être connecté à GLPI, et le lien ne fonctionne que pour le bénéficiaire réel du document. Un autre utilisateur authentifié qui obtiendrait le lien par erreur (transfert d'e-mail, etc.) se voit refuser l'accès.

> Ce plugin a été conçu et **validé de bout en bout** dans un environnement GLPI réel (Docker) : affectation → détection → génération PDF → e-mail → connexion → consultation → signature → rattachement : chaque étape a été testée avec de vraies requêtes contre une instance GLPI, y compris les cas de refus d'accès.

## Ce qui le distingue

- **Le passeport de vie complet de chaque matériel**, pas juste la remise du jour : un nouvel onglet **Passeport matériel** reconstitue automatiquement : y compris rétroactivement, sur un parc déjà existant, sans ressaisie : la frise chronologique de tout ce qui lui est arrivé (remises, restitutions, dons, ventes, maintenances, achat, garantie, tickets liés), avec un **score de santé sur 100** calculé à partir de l'âge, des incidents, de l'état physique et du nombre de détenteurs successifs : pondérable par vos soins. La même vue existe côté utilisateur (« qu'a reçu cette personne depuis son arrivée ? »).
- **Zéro coût, zéro dépendance externe** : la signature à l'écran est intégrée (canvas natif, aucun service tiers, aucun abonnement), et chaque signature produit une vraie preuve consultable : signataire, adresse IP, empreinte SHA-256 du document, horodatage.
- **Pensé pour le multi-site et le multi-marque** : réglages, logo, charte et conditions générales indépendants par entité avec héritage automatique : une même instance GLPI peut servir plusieurs sociétés sans qu'elles se voient.
- **Au-delà de la remise** : don et vente de matériel (bénéficiaire interne ou externe à l'entreprise), fiches de maintenance/préparation avec checklist entièrement configurable, état des lieux visuel avec repères de dommage cliquables directement sur un schéma du matériel.
- **Départs et inventaire contradictoire** : au départ d'un salarié, une seule fiche de restitution groupée pour tout son matériel, signée en une fois (déclenchée à la main, à la désactivation du compte ou à l'approche de sa date de fin) ; campagnes d'**attestation annuelle de détention** où chacun confirme en signant la liste de son matériel ou signale un écart (ticket automatique) : preuve attendue en audit ISO 27001 (A.5.9, A.5.11). Campagnes de **confirmation du bureau** : chacun vérifie son lieu, montré sur le plan de l'étage, et un gestionnaire applique les corrections.
- **Document de remise complet, sans ressaisie** : les écrans, stations d'accueil, téléphones… déjà inventoriés dans GLPI s'ajoutent à la remise avec leur modèle, leur n° de série et leur n° d'inventaire ; ceux connectés au poste (onglet Connexions) sont proposés, ou ajoutés d'office. À l'attribution, une fenêtre permet de compléter et modifier la feuille (aperçu compris) puis de l'envoyer maintenant, plus tard ou pas du tout ; un mode entièrement manuel et l'option « ignorer l'inventaire automatique » évitent tout envoi non voulu.
- **Effacement des données attesté** : avant un don, une vente, une destruction ou une réattribution, le technicien enregistre et signe une attestation d'effacement (méthode, niveau NIST SP 800-88, disques repris de l'inventaire, rapport de l'outil avec empreinte SHA-256) ; l'entité peut l'exiger (avertissement ou blocage) : preuve attendue en audit ISO 27001 (A.7.14, A.8.10).
- **Tableau de bord RSE** : empreinte de fabrication du parc, impact évité par le réemploi, âge et durée de vie réelle, filières de fin de vie (dons, ventes, destructions) : uniquement à partir des données réellement saisies, avec leur taux de couverture.
- **S'installe sans rien casser** : fonctionne immédiatement avec vos actifs personnalisés existants, respecte les droits GLPI natifs, aucune donnée dupliquée hors de ce que le workflow de signature exige réellement.
- **Charte informatique, inventaire physique, renouvellement** : campagnes de signature de la charte (nouvelle signature demandée quand elle change) et conditions particulières par type de matériel (véhicule, téléphone, badge...) figées sur chaque fiche de remise ; inventaire physique salle par salle, étiquettes QR scannées avec la caméra du navigateur et rapport des matériels trouvés, absents, déplacés ou inconnus ; liste des matériels en fin d'amortissement avec budget prévisionnel par année, export CSV et ticket de changement groupé ; calendrier mensuel des échéances (retours de prêt, liens qui expirent, campagnes, départs, fins de compte, fins de garantie).
- **Matériel attendu et trouvé** : un profil de dotation par métier ou par type de salle (« un portable et un téléphone »), choisi pour une personne ou un lieu ; une page montre qui est conforme, ce qui manque et ce qui est en trop, avec export CSV. Une dérogation justifiée et limitée dans le temps couvre les exceptions.
- **Plan des locaux** : l'image d'un étage dans la fiche du lieu, le matériel placé dessus à la souris ou au clavier, les tickets ouverts signalés, et la recherche d'une personne ou d'un matériel. Les bureaux de l'étage montrent ce plan et y dessinent leur contour, cliquable. Au choix pour chaque plan : signaler les lieux non conformes à leur dotation ou sans dotation, et colorer les lieux selon leur regroupement. Désactivé par défaut.
- **Application mobile, utilisable sans réseau** : le technicien installe AssetSign sur son téléphone, emporte les inventaires et les fiches qu'il choisit, scanne et fait l'état des lieux (observations, points de contrôle, repères, photos) sans réseau, prépare des fiches de remise ou de restitution et contrôle les retours, puis envoie ses saisies à GLPI. Pas de doublon après une coupure, conflits signalés, données de l'appareil effacées à la déconnexion. Désactivée par défaut, HTTPS nécessaire.
- **Regroupements** : directions, services ou projets à plusieurs niveaux, avec un responsable, choisis pour chaque lieu et chaque personne ; une page donne pour chacun les lieux, les personnes, le nombre et la valeur des matériels par type, avec export CSV. Désactivé par défaut.
- **Badges d'accès** : remis et rendus contre signature, avec leurs profils d'accès sur le PDF signé ; au départ, à la perte ou au vol, le rappel de retirer les accès, confirmé par une personne, et la liste des badges à désactiver en CSV. Désactivé par défaut.
- **Libre-service pour chaque utilisateur** : « Mon matériel », « Mes documents à signer » et « Mes documents signés » (fiches, attestations, chartes, récapitulatifs de départ), sans droit particulier sur GLPI. En option, « Mon équipe » : un responsable voit le matériel et les documents signés de ses subordonnés directs et déclare un départ.
- **Interface en 8 langues** (français, anglais, espagnol, allemand, italien, polonais, portugais, russe), détectée automatiquement selon la langue du compte du destinataire.

## Installation

**Prérequis** : GLPI 11.0.8+ (recommandé : corrige plusieurs failles critiques du cœur GLPI lui-même) **ou GLPI 12** (même paquet), PHP 8.2+ (8.3+ avec GLPI 12), MariaDB/MySQL, un serveur SMTP configuré dans GLPI. L'**archive de release** contient déjà les dépendances (`vendor/`, Dompdf) : aucun Composer nécessaire. Depuis les sources (`git clone`), `vendor/` n'est pas versionné : Composer installe les dépendances de production (`composer install --no-dev`).

**1. Récupérer le code** dans `plugins/` de votre GLPI, sous le nom **`assetsign`** (GLPI en déduit la clé du plugin) :

```bash
cd /chemin/vers/glpi/plugins
git clone https://github.com/parime/assetsign-glpi.git assetsign
cd assetsign
composer install --no-dev --optimize-autoloader
```

Ou, sans Git ni Composer : téléchargez `assetsign-glpi-X.Y.Z.zip` depuis les [releases](https://github.com/parime/assetsign-glpi/releases) et extrayez-la dans `plugins/` (elle contient déjà un dossier `assetsign/`, pas de renommage à faire).

**2. Installer et activer**, depuis l'interface (**Configuration > Plugins**, « Assetsign & signature ») ou en ligne de commande :

```bash
php bin/console plugin:install assetsign
php bin/console plugin:activate assetsign
```

**3. Accorder les droits** : après une installation fraîche, seuls les profils administrateurs ont accès (Super-Admin et tout profil qui a le droit « Configuration » de GLPI en modification, quel que soit son nom). Admin et Technician reçoivent automatiquement un droit d'usage courant (suffisant pour traiter les remises au quotidien). Pour un autre profil, ou ajuster ce qui est accordé par défaut : **Administration > Profils** > profil concerné > onglet **« Assetsign & signature »**.

Arrivées et départs du personnel : en plus des droits AssetSign, le profil a besoin du droit GLPI **« Utilisateurs : Lire »** (comme le profil Technicien) et d'un accès à une entité où la personne est habilitée. Son entité par défaut peut rester la racine : le dossier est créé dans l'entité de la personne que le technicien voit. Aucun droit de configuration GLPI n'est nécessaire.

**4. Configurer** : la page **Configuration > Plugins > AssetSign** (clic sur le nom du plugin) regroupe tous les réglages, un formulaire par onglet (aperçu PDF en direct) : adresse d'expédition, types de matériel gérés, déclencheurs (par affectation ou par État). La configuration est indépendante par entité, avec héritage automatique.

**Sauvegarde des données** : avant une désinstallation et avant chaque mise à jour, le plugin sauvegarde ses tables, ses réglages, ses droits et les liens vers les documents sous `files/_plugins/assetsign/backups/` (si la sauvegarde échoue, rien n'est supprimé ni migré). Les PDF signés et les pièces jointes ne sont pas dans ce fichier : ce sont des documents GLPI, que la désinstallation garde et qui se sauvegardent avec GLPI. Restauration en console, toujours simulée d'abord : `php bin/console plugins:assetsign:backup:restore <fichier> [--apply]`. Détails : [INSTALLATION.md](INSTALLATION.md#sauvegarde-des-données-du-plugin).

📖 Le détail complet (schémas, captures d'écran, chaque réglage, script de mise à jour `update.sh`, pièges de cache Twig/OPcache) est dans **[INSTALLATION.md](INSTALLATION.md)**.

## Aperçu

**La fiche d'une remise, côté technicien** - observations et état des lieux visuel avec repères de dommage :

![Fiche de remise : observations et état des lieux visuel](docs/screenshots/assetsign-fiche.png)

**La page de signature, côté bénéficiaire** - consultation du PDF, remarque libre, signature à l'écran tracée ou tapée :

![Page de signature côté bénéficiaire](docs/screenshots/sign-page.png)

Toutes les autres captures d'écran (paramétrage, tableau de bord, listes, onglets, Intitulés...) sont dans le [guide d'utilisation](USER_GUIDE.md#aperçu).

## Documentation

Règles communes à tous les plugins de parime, à lire avant de contribuer : [charte commune des plugins](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md).

| Document | Pour qui / pour quoi |
|---|---|
| **[INSTALLATION.md](INSTALLATION.md)** | Prérequis, installation, premier réglage, mise à jour du plugin. |
| **[USER_GUIDE.md](USER_GUIDE.md)** | Utilisation au quotidien : fonctionnement détaillé, liste complète des fonctionnalités, tableau de bord, FAQ. |
| **[ARCHITECTURE.md](ARCHITECTURE.md)** | Pour les développeurs : structure du code, sous-systèmes, sécurité du dépôt, suite de tests automatisés. |
| **[TROUBLESHOOTING.md](TROUBLESHOOTING.md)** | Pièges rencontrés et décisions non évidentes prises en conditions réelles. |
| **[CONTRIBUTING.md](CONTRIBUTING.md)** | Workflow de contribution, vérifications avant de pousser, comment publier une release. |
| **[ROADMAP.md](ROADMAP.md)** | Ce qui est envisagé, pas encore engagé sur une date précise. |
| **[SECURITY.md](SECURITY.md)** | Comment signaler une vulnérabilité. |
| **[docs/ACCESSIBILITE.md](docs/ACCESSIBILITE.md)** | Constats de l'examen d'accessibilité et limites connues. |
| **[CHANGELOG.md](CHANGELOG.md)** | Historique des versions publiées. |

## Traductions

Le plugin est traduit en français, anglais, allemand, espagnol, italien, polonais, russe et portugais
(Brésil). **Les contributions de traduction sont bienvenues sur [Hosted Weblate](https://hosted.weblate.org/engage/assetsign-glpi/)** :
corriger un terme, améliorer le vocabulaire métier ou ajouter une langue se fait directement dans
le navigateur, sans Git. Weblate propose ensuite les traductions par une Pull Request, relue avant
d'être fusionnée.

La langue source des chaînes est le français. Pour traduire depuis l'anglais, ajoutez l'anglais en
langue secondaire dans votre profil Weblate (Préférences > Langues) : sa traduction s'affiche alors
à côté de chaque chaîne source française.

## Réutilisation et citation

Ce projet est sous licence **GPL-3.0-or-later**. Si vous reprenez du code, même partiellement, sans
forker le dépôt : conservez les en-têtes de copyright et le fichier [NOTICE](NOTICE), gardez la même
licence avec le code source, indiquez vos modifications et citez le projet d'origine
(https://github.com/parime/assetsign-glpi). Pour citer le projet, voir [CITATION.cff](CITATION.cff) (bouton « Cite this repository »
de GitHub). Les assistants de code trouveront ces consignes dans [AGENTS.md](AGENTS.md).

## Licence

[GPL-3.0-or-later](LICENSE) (GNU GPL version 3 ou ultérieure), conformément aux conventions des plugins GLPI.
