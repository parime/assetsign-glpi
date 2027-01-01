[🇫🇷 Français](#-français) · [🇬🇧 English](#-english)

## 🇫🇷 Français

**Guide d'utilisation**

Ce guide suppose le plugin déjà installé et configuré : voir [INSTALLATION.md](INSTALLATION.md) sinon.

### Comment ça marche, vu par chaque personne

**L'administrateur** configure une fois pour toutes (Configuration > Plugins > AssetSign) : quels types de matériel sont concernés, quand une signature est déclenchée (affectation, réaffectation, restitution, ou changement d'État), les délais de relance, le logo et la charte à afficher sur les PDF.

**Le technicien** n'a rien de spécial à faire : il continue d'affecter le matériel dans GLPI comme d'habitude. Le plugin se charge du reste. Il peut consulter à tout moment l'historique des remises (menu Parc > AssetSign > Attributions) et relancer manuellement un bénéficiaire qui n'a pas encore signé.

**Le bénéficiaire** reçoit un e-mail, clique sur le lien, se connecte à GLPI s'il ne l'est pas déjà, relit le document et signe à l'écran. Une fois signé, il retrouve le PDF signé dans l'onglet Documents de son profil. Sans même ouvrir l'e-mail (ou s'il n'a pas d'adresse e-mail), un bandeau « Vous avez N documents à signer » l'attend sur la page d'accueil de GLPI dès sa connexion, avec un lien vers la page **Mes documents à signer**.

### Où trouver le plugin dans GLPI

AssetSign n'ajoute **qu'une entrée** aux menus de GLPI : **Parc > AssetSign**. En haut de chaque page, une barre d'onglets mène aux rubriques :

| Rubrique | Pages |
|---|---|
| **Attributions** | Attributions (liste et nouvelle remise), Mouvements, Gestion des départs (matériel à récupérer et dossiers de départ), Retours en attente (si le suivi des retours est activé), Campagnes d'attestation |
| **Dotations** | Matériel attendu et trouvé, par personne ou par lieu (affichée dès qu'un profil de dotation existe), Regroupements (si l'option est activée). Avec une seule des deux pages, la rubrique porte son nom ; avec les deux, « Organisation » |
| **Sortie et saisie** | Attestations d'effacement des données (et matériels sortis sans attestation), Demandes de sortie (si l'approbation est activée), Chaînes de possession des matériels saisis |
| **Maintenance** | Fiches de maintenance et de préparation de poste |
| **Pilotage du parc** | Tableau de bord RSE, Renouvellement du parc, Contrôle d'intégrité des preuves, Export des documents signés, Inventaires physiques, Échéances |

**Trois mots à ne pas confondre** :

- **Remise** : le fait de donner un matériel à une personne. C'est un type de fiche, comme la restitution, le don, la vente ou la destruction.
- **Fiche** : le document signé, quel que soit son type.
- **Attribution** : ce que GLPI enregistre, c'est-à-dire qui a le matériel (champ « Utilisateur »). La rubrique et l'onglet « Attributions » réunissent les fiches de ce suivi.

Les fiches et les PDF déjà signés gardent les mots de leur signature. Les gabarits et les courriels que vous avez adaptés ne changent pas.

Chaque onglet n'apparaît que si votre profil a le droit correspondant (par exemple, un profil qui n'a que le droit Maintenance ne voit que les fiches de maintenance). Les anciennes adresses (favoris) continuent de fonctionner.

En tête de chaque page, un encadré **« À quoi sert cette page ? »** rappelle son but et ce qui est attendu de vous ; la page « Mon matériel et mes documents » a le sien. Un clic sur son titre le replie, et le navigateur s'en souvient pour cette page.

**Tous les réglages** se font depuis la page du plugin : **Configuration > Plugins**, clic sur **AssetSign**. Un sélecteur en haut de la page choisit l'entité réglée ; l'onglet AssetSign de la fiche d'une entité mène à cette même page. Les listes (gabarits, accessoires, kits, points de contrôle) sont des intitulés de GLPI : **Configuration > Intitulés**. Depuis les pages de **Parc > AssetSign**, le bouton **Configuration**, à droite des onglets, ouvre directement cette page ; il n'apparaît que pour les profils qui ont le droit de la voir.

**Assistant de configuration** : à la première visite de la page du plugin par un administrateur, tant qu'un réglage indispensable manque, un assistant s'ouvre à la place de la page. Il liste les étapes (types de matériel, déclencheurs, modèles de fiche, nom et logo, signatures supplémentaires, charte informatique, notifications et envoi d'e-mails de GLPI, droits des profils) avec leur état, calculé à chaque affichage : **Fait** (vert), **À faire** (orange), **Facultatif** (gris). Chaque étape explique le réglage, donne le chemin du menu et un bouton **Ouvrir le réglage** ; la page de configuration affiche alors **Retour à l'assistant de configuration**. L'assistant ne modifie aucun réglage lui-même. **Passer** écarte une étape, **Passer l'assistant** et **Terminer** l'empêchent de se rouvrir seul ; l'encadré sous « Version du plugin » y ramène à tout moment.

### Choisir les onglets affichés, profil par profil

AssetSign ajoute des onglets aux tickets et aux équipements. **Administration > Profils**, le profil voulu, onglet **AssetSign** : chaque onglet y a sa ligne, sous son nom exact. Cochez **Lecture** pour le montrer à ce profil, décochez pour le masquer, puis enregistrez.

| Où | Onglet | Demande aussi la lecture de |
|---|---|---|
| Tickets | Remise de matériel | Attributions |
| Tickets | Préparation de poste | Fiches de maintenance |
| Tickets | Chaîne de possession | Chaînes de possession |
| Tickets | Compte rendu d'intervention | (rien d'autre) |
| Équipements | Attributions, Passeport matériel, Mouvements, Effacement des données | Attributions |
| Équipements | Maintenance | Fiches de maintenance |
| Équipements | Chaîne de possession | Chaînes de possession |

![Onglets des tickets et des équipements sur la fiche d'un profil](docs/screenshots/profil-onglets.png)

- **Cocher un onglet ne donne pas la fonction** : si le profil ne peut pas lire « Attributions », l'onglet « Remise de matériel » reste masqué, même coché. La dernière colonne du tableau dit ce qu'il faut accorder en plus, sur le même écran.
- **Masquer un onglet** retire aussi ses formulaires. Aucune donnée n'est supprimée, et les pages de **Parc > AssetSign** restent ouvertes à qui a la fonction. Les documents joints au ticket ou au matériel suivent toujours les droits de GLPI.
- **Compte rendu d'intervention** : sa ligne porte aussi « Créer » (le rédiger et l'envoyer) et « Mettre à jour » (le faire signer sur place).
- **Préparer un poste depuis un ticket** : la fiche se remplit dans l'onglet « Maintenance » du matériel ; laissez les deux onglets au même profil.
- **Pas concernés** : les onglets des utilisateurs et des lieux, et les pages de la personne elle-même (« Mon matériel et mes documents », signature).
- **Après la mise à jour**, chaque profil garde les onglets qu'il avait. Un onglet masqué le reste aux mises à jour suivantes. Seule exception, sur un profil administrateur : « Compte rendu d'intervention », rendu à chaque mise à jour comme les autres fonctions du plugin.

### Aperçu

**Le paramétrage, organisé par onglet, avec aperçu du PDF en direct** (avant même d'enregistrer) : voir [INSTALLATION.md](INSTALLATION.md#3-configurer) pour le détail des réglages :

![Page de configuration avec onglets et aperçu en direct](docs/screenshots/config.png)

**Où trouver un réglage de l'onglet Général** :

| Page | Ce qu'on y règle |
|---|---|
| Essentiel | Types de matériel gérés, logo, nom de l'entreprise, version du plugin, assistant, export et import |
| Envoi et relances | Expéditeur, e-mail de test, relances, validité du lien, avis dans Teams, Slack ou Mattermost |
| Signature et PDF | Signature obligatoire, tapée ou sur place, technicien de la fiche, protection et scellement des PDF, en-tête ISO |
| Espace des utilisateurs | Intitulé du menu en libre-service, bandeau d'accueil, valeur d'achat, « Signaler un problème », entité des tickets |
| Renouvellement et prêts | Prêts temporaires, amortissement, États d'un matériel retiré, monnaie, budget du bénéficiaire |
| Fonctions facultatives | Plans des locaux, application mobile, badges d'accès, regroupements, « Mon équipe », arrivants sans compte |

**Le PDF généré**, identique à ce que l'aperçu en direct affichait déjà avant signature :

![PDF de remise généré](docs/screenshots/pdf-genere.png)

**Une fiche de maintenance interne**, avec un type de saisie propre à chaque point de contrôle (case à cocher, texte libre, menu déroulant) :

![Formulaire de fiche de maintenance avec types de saisie variés](docs/screenshots/maintenance.png)

#### Les intitulés (Configuration > Intitulés)

Quatre listes déroulantes configurables par l'administrateur apparaissent comme n'importe quel autre intitulé natif de GLPI (Configuration > Intitulés), sans écran séparé à connaître :

**Accessoires de remise** - le catalogue proposé lors de l'ajout d'un accessoire sur une fiche (chargeur, sacoche, souris...) :

![Liste des accessoires de remise dans Intitulés](docs/screenshots/intitules-accessoires.png)

**Gabarits de remise** - un gabarit par type de fiche (remise, restitution, don, vente, destruction, compte rendu d'intervention), avec son propre texte de conditions générales et son statut par défaut. Ils se gèrent ici seulement ; chaque onglet de fiche de la configuration indique le gabarit utilisé et mène à cette liste.

- **Entité et sous-entités** : à la création, choisissez l'entité du gabarit. Une fiche utilise le gabarit par défaut de son entité, sinon celui de l'entité parente la plus proche qui a coché « Sous-entités », sinon celui de l'entité racine, qui sert toujours à toutes les entités. Les colonnes « Entité » et « Sous-entités » de la liste le montrent.
- **Gabarit par défaut** : un seul par type et par entité. Cocher « Gabarit par défaut pour ce type » sur un gabarit le retire au précédent.
- **Dernier gabarit par défaut** : à l'entité racine, le seul gabarit par défaut d'un type ne peut être ni supprimé, ni désactivé, ni déplacé, y compris par action massive ou par l'API. Un message l'explique ; choisissez d'abord un autre gabarit par défaut.
- **Champs montrés selon les cases** : les conditions générales, la charte et le texte propre au gabarit ne s'affichent que si leur case « Inclure ... dans le PDF » est cochée. La saisie est gardée quand la case est décochée. Attention : la charte historique des campagnes reprend le texte du gabarit d'attribution par défaut, case cochée ou non.
- **Dupliquer** : ouvre un nouveau gabarit prérempli, à adapter pour une autre entité par exemple. Rien n'est enregistré avant « Créer ».


![Liste des gabarits de remise dans Intitulés](docs/screenshots/intitules-gabarits.png)
![Choix de la charte et insertion d'une variable dans un gabarit](docs/screenshots/gabarit-charte-variables.png)

**Points de contrôle de maintenance** - chaque point définit son propre type de saisie (case à cocher, texte libre, ou menu déroulant avec ses propres options), configuré directement depuis cette liste :

![Liste des points de contrôle de maintenance dans Intitulés](docs/screenshots/intitules-checklist-maintenance.png)

**Profils de dotation** - le matériel attendu pour une personne ou un lieu, voir « Comparer le matériel à une dotation prévue ».

#### Les listes transverses (Parc > AssetSign > Attributions / Maintenance)

**Parc > AssetSign > Attributions ("Gestion des fiches")** : toutes les remises/restitutions/dons/ventes de tout le parc, quel que soit le matériel ou le bénéficiaire, avec téléchargement direct des PDF (non signé et signé) et annulation en action groupée. Cette liste sert de tableau de bord central pour le technicien qui n'a pas besoin de rouvrir chaque fiche matériel une par une :

![Liste transverse de toutes les remises](docs/screenshots/liste-assetsigns.png)

**Parc > AssetSign > Maintenance** : la même logique, mais pour les fiches de maintenance internes (sans bénéficiaire, avec un PDF téléchargeable systématique et une signature du technicien optionnelle, cf. plus bas) : un second point d'entrée vers la même liste que l'onglet Maintenance d'un matériel donné :

![Liste transverse de toutes les fiches de maintenance](docs/screenshots/liste-maintenance.png)

#### L'onglet « Assetsigns » sur la fiche d'un matériel

Chaque matériel géré par le plugin (ordinateur, écran, périphérique, téléphone, ou un actif personnalisé) gagne un onglet **Assetsigns** dans son menu latéral, à côté des onglets natifs de GLPI. Il liste l'historique des remises déjà faites sur ce matériel : avec, pour chaque ligne, un lien de téléchargement direct du PDF (non signé et/ou signé selon l'avancement) sans avoir à ouvrir la fiche : et propose un formulaire de création manuelle pour un Don ou une Vente : avec le choix entre un bénéficiaire interne (un compte GLPI existant, via le menu déroulant) ou externe (nom et contact en texte libre, pour une personne ou une association sans compte GLPI) :

![Onglet Assetsigns d'un ordinateur avec le formulaire de création Don/Vente](docs/screenshots/onglet-ordinateur-assetsign-creation.png)

Une fois une remise signée, la même fiche affiche son statut, ses dates, et le bénéficiaire réel :

![Onglet Assetsigns d'un ordinateur avec une remise déjà signée](docs/screenshots/onglet-ordinateur-assetsign-signee.png)

#### L'onglet « Maintenance » sur la fiche d'un matériel

Un second onglet dédié, indépendant des remises signées (pas de bénéficiaire, pas de jeton, pas d'e-mail), avec le formulaire de nouvelle fiche de maintenance directement accessible : chaque point de contrôle affiche son propre type de saisie (case à cocher, champ texte, menu déroulant) tel que défini dans Intitulés. Une fois créée, la fiche génère toujours un PDF téléchargeable (même mise en page que les fiches remise/don/vente, avec le logo de l'entité) ; si l'administrateur a activé la signature du technicien (Configuration > AssetSign > Maintenance), un pavé de signature apparaît sur ce même formulaire et doit être rempli avant de pouvoir créer la fiche : sans jeton ni e-mail, le technicien étant déjà connecté :

![Onglet Maintenance d'un ordinateur avec le formulaire de checklist](docs/screenshots/onglet-ordinateur-maintenance.png)

#### L'onglet « Effacement des données » sur la fiche d'un matériel

Avant de donner, vendre, détruire ou réattribuer un matériel, le technicien efface ses données puis l'atteste ici : date, méthode (réécriture, effacement sécurisé intégré au disque, effacement cryptographique, réinitialisation d'usine avec chiffrement actif, destruction physique), niveau de la norme NIST SP 800-88 atteint (Clear, Purge, Destroy, facultatif), supports effacés (les disques et volumes de l'inventaire GLPI sont proposés, d'autres peuvent être saisis), outil utilisé, résultat de la vérification et rapport de l'outil (facultatif : PDF, image ou texte, son empreinte SHA-256 est conservée). Il signe à l'écran : le PDF de l'attestation (avec l'en-tête de maîtrise documentaire si l'entité l'a activé) est joint au matériel, son empreinte SHA-256 est affichée sur la fiche. Une attestation n'est jamais modifiée ; saisie par erreur, elle s'annule avec un motif et ne compte plus.

Une attestation est **valable** si l'effacement a eu lieu après la dernière remise du matériel à une personne et si la vérification n'a pas échoué. Les fiches de don, de vente et de destruction la mentionnent dans leur PDF (le bénéficiaire en prend connaissance en signant). Dans Configuration > AssetSign > Effacement des données, l'administrateur peut l'exiger, par entité (désactivé par défaut) : **avertir** (la fiche est créée, avec un message) ou **bloquer** (un don, une vente ou une destruction n'est pas créé ; une réattribution reste en brouillon), pour le don, la vente, la destruction et la réattribution à une autre personne. La page Parc > AssetSign > Attestations d'effacement des données liste les attestations et les matériels déjà sortis sans attestation, pour rattrapage.

#### L'onglet « Passeport matériel » sur la fiche d'un matériel

Un troisième onglet, en lecture seule, qui répond à « qui a utilisé ce matériel depuis son achat ? ». En tête, une carte de synthèse (modèle, fabricant, n° série, État, utilisateur/entité actuels, achat, fin de garantie) donne une vue d'ensemble immédiate sans avoir à dérouler toute la frise : chaque information n'apparaît que si elle est réellement renseignée. Vient ensuite une frise chronologique agrégeant automatiquement les remises, restitutions, dons, ventes et fiches de maintenance de ce matériel (rien à ressaisir, ces événements viennent des onglets ci-dessus), avec un compteur de « vies » (nombre de bénéficiaires successifs et leurs périodes). Chaque événement conserve le nom du bénéficiaire au moment où il a eu lieu, même si le compte GLPI correspondant est supprimé plus tard : ce nom peut être anonymisé après un délai configurable (Configuration > AssetSign > Passeport matériel), la date et le type d'événement restant alors seuls visibles. La fonctionnalité elle-même peut être désactivée par entité, et les types d'événement affichés dans la frise sont filtrables, depuis ce même onglet de configuration.

Pour du matériel déjà présent avant l'installation de cette fonctionnalité, la frise ne reste pas vide : à la première consultation, le plugin retrouve automatiquement dans l'historique natif de GLPI (les mêmes changements d'Utilisateur/d'État déjà utilisés pour déclencher les remises automatiques) tout ce qui s'est passé auparavant. Un bouton **« Forcer la recherche dans l'historique »** permet de relancer cette recherche à tout moment (par exemple après avoir modifié les États déclencheurs), sans jamais créer de doublon.

La frise complète aussi automatiquement les dates connues depuis l'onglet **Infocom** du matériel (achat, commande, livraison, mise en service, garantie, réforme, prix d'achat) : répond à « que s'est-il passé avant même la première attribution ? ». Rien n'est recopié : seules les dates effectivement renseignées apparaissent (un matériel sans aucune information financière/administrative n'affiche simplement rien de plus). Désactivable par entité (Configuration > AssetSign > Passeport matériel).

La date de réforme peut d'ailleurs être **renseignée automatiquement** plutôt que saisie à la main : dans Configuration > AssetSign > onglet **Réforme**, choisissez les États du matériel qui doivent déclencher l'écriture de cette date (même liste à choix multiple que pour Attribution/Restitution/Don/Vente : tapez quelques lettres pour trouver un État, la croix le retire). Aucune fiche n'est créée pour autant : seul le champ natif GLPI « Réforme » (onglet Finances/Infocom) est écrit à la date du jour, exactement ce que la frise ci-dessus affiche déjà en lecture seule. Une date déjà renseignée (saisie manuelle ou déclenchement précédent) n'est jamais écrasée.

Deux autres dates de l'onglet Gestion peuvent se renseigner seules (Configuration > AssetSign > onglet **Compléments**, deux cases par entité, désactivées par défaut) :

- **Date de mise en service** : posée à la première remise signée du matériel, seulement si le champ est vide.
- **Date du dernier inventaire physique** : posée à la remise signée, à la restitution signée et au scan d'un inventaire physique. La date ne fait qu'avancer ; rien n'est posé pour un élément déclaré manquant au contrôle du retour, ni retiré si vous supprimez ensuite une ligne du rapport d'inventaire.

Le matériel remis avec le poste est traité comme le matériel principal ; pour une fiche signée sur papier, c'est la date de la signature papier qui compte. Rien n'est écrit sans une personne autorisée à modifier à la fois le matériel et ses informations financières : la personne qui scanne ou, à la signature, le **technicien de la fiche** (le bénéficiaire, souvent en libre-service, n'a pas ces droits et n'en reçoit aucun). Si les dates restent vides, vérifiez dans Administration > Profils que ce technicien a le droit de créer et de modifier les informations financières. Chaque date écrite apparaît dans l'onglet Historique du matériel.

Les **tickets liés** au matériel apparaissent également dans la frise, en lecture seule (rien n'est recopié ni modifiable depuis cet onglet) : chaque technicien ne voit que les tickets auxquels il a réellement accès, exactement comme sur l'onglet Tickets natif du matériel. Désactivable par entité, dans le même onglet de configuration.

La carte de synthèse affiche aussi des **indicateurs temporels** : l'âge du matériel (depuis son achat si la date est connue dans Infocom, sinon depuis son entrée dans GLPI : le libellé précise toujours laquelle des deux), le temps réellement utilisé (cumul des périodes où le matériel a été attribué à quelqu'un, en pourcentage de son âge) et le temps passé en stock. La durée de chaque « vie » (période d'attribution à une même personne) est également affichée directement dans la liste.

![Fiche d'identité du Passeport matériel avec indicateurs temporels](docs/screenshots/passeport-fiche-identite.png)

Un **score de santé** (0 à 100, 100 = état idéal) est calculé à partir de quatre facteurs : l'âge, le nombre de tickets liés (incidents), l'état physique (marqueurs de dégât relevés lors des états des lieux) et le nombre de changements de détenteur. Le détail du calcul (pourcentage de dégradation par facteur) est affiché sous le score :

![Score de santé avec détail du calcul par facteur](docs/screenshots/passeport-score-sante.png)

L'importance de chaque facteur se règle dans Configuration > AssetSign > Passeport matériel : les poids sont **relatifs** (pas besoin de les faire sommer à 100 exactement), et mettre un poids à 0 désactive simplement ce facteur. Le score peut aussi être désactivé entièrement.

![Réglages des poids du score de santé dans la configuration](docs/screenshots/passeport-reglages-poids.png)

Un bouton **« Imprimer une étiquette QR code »** (désactivable par entité, Configuration > AssetSign > Compléments : réglage distinct du QR code des fiches PDF) ouvre une page dédiée, pensée pour l'impression, avec le nom/n° de série du matériel, le QR code et un bouton « Imprimer ». Une fois l'étiquette collée sur le matériel, la scanner avec un téléphone ouvre directement cet onglet Passeport matériel dans GLPI (connexion habituelle requise si nécessaire, comme n'importe quel lien GLPI : aucun accès anonyme).

**Plusieurs étiquettes d'un coup** : dans la liste d'un type de matériel (ordinateurs, moniteurs, téléphones, actifs personnalisés…), cochez les matériels puis choisissez l'action de masse **« Imprimer les étiquettes QR »** : une planche A4 (3 étiquettes par ligne, cadre de découpe) s'ouvre avec un bouton « Imprimer ». Jusqu'à 500 matériels ; un matériel que vous ne pouvez pas voir, ou dont l'entité a désactivé l'étiquette, est ignoré et compté. Aucun identifiant ne passe dans l'adresse de la page : la sélection reste dans votre session.

**Mise en page et texte des étiquettes** (Configuration > AssetSign > Compléments, « Mise en page des étiquettes QR ») : format de planche (A4 3 x 8, 2 x 7, 4 x 10... ou personnalisé), taille du QR code et du texte, texte sous le QR, à côté ou aucun, cadre de découpe. Le texte s'écrit ligne par ligne avec des marqueurs : `{name}`, `{serial}`, `{otherserial}`, `{manufacturers_id}` (nom du fabricant), `{entity}`, `{type}` ; une ligne dont tous les marqueurs sont vides n'est pas imprimée (par exemple « N° série : {serial} » pour un matériel sans numéro de série). Sur la planche, « Réglages de la planche » permet d'ajuster ces réglages pour une seule impression. À l'impression, choisissez la taille réelle (sans mise à l'échelle) et aucune marge. L'étiquette d'un matériel propose aussi **« Télécharger en PNG »** (image à 300 ppp, pour une imprimante d'étiquettes ou un document).

#### L'onglet « Assetsigns » sur la fiche d'un utilisateur

Le même onglet Assetsigns existe aussi côté utilisateur (fiche d'un compte GLPI, Administration > Utilisateurs) : filtré cette fois par bénéficiaire plutôt que par matériel, avec une colonne supplémentaire indiquant à quel matériel chaque ligne correspond (une même personne ayant pu recevoir plusieurs matériels différents dans le temps) : pratique pour retrouver d'un coup d'œil tout ce qu'une personne a reçu, télécharger directement chaque PDF, sans avoir à connaître à l'avance sur quel matériel chercher. Un raccourci **"Assigner un matériel à cet utilisateur"** permet en plus d'affecter directement un matériel depuis cet écran (choix du type puis du matériel) : l'affectation déclenche automatiquement la création d'une remise, exactement comme changer le champ "Utilisateur" depuis la fiche du matériel :

![Onglet Assetsigns sur la fiche d'un utilisateur](docs/screenshots/onglet-utilisateur-assetsign.png)

#### L'onglet « Passeport utilisateur » sur la fiche d'un utilisateur

Vue symétrique du Passeport matériel : une frise chronologique de tout ce qu'une personne a reçu, rendu, donné ou acheté, de son entrée dans l'entreprise à sa désactivation/suppression. Chaque ligne indique le nom et le numéro de série du matériel concerné (repli explicite si l'un des deux manque, par exemple un matériel supprimé depuis) et renvoie vers la fiche d'origine. Comme pour le Passeport matériel, l'historique antérieur à l'installation de cette fonctionnalité est retrouvé automatiquement (même bouton « Forcer la recherche dans l'historique » disponible ici, sur l'ensemble du matériel déjà eu par cette personne).

### Fonctionnalités

- Détection automatique de l'affectation/réaffectation/restitution d'un matériel, sans action manuelle du technicien.
- **Nouvelle remise depuis la liste** (Parc > AssetSign > Attributions) : « Nouvelle remise » ouvre une recherche du matériel (nom, n° de série ou n° d'inventaire, parmi le matériel que vous pouvez voir), puis un bandeau récapitulatif (statut, utilisateur, marque et modèle, numéros, lien vers la fiche du matériel) et le choix de l'action en cartes : remise, restitution, don, vente ou destruction. Une carte indisponible indique pourquoi (droit sur le matériel, réglage de l'entité, aucun utilisateur à qui reprendre le matériel). La fiche créée s'ouvre directement. La page s'ouvre sur les attributions en attente de signature de vos entités ; sur chaque ligne, colonne « Actions » : Copier un nouveau lien, Relancer et Annuler (droit de modification des attributions).
- **Ce que montre la liste des fiches** : les compteurs du haut sont des filtres (brouillons, en attente, signées, expirées) et celui du filtre affiché est mis en évidence. « Toutes les fiches » enlève tout filtre. Sans aucune fiche en attente, la liste complète s'affiche avec un message. Un lien contenant un filtre, votre dernière recherche de la session et votre recherche enregistrée par défaut gardent la priorité. La fiche d'un dossier de départ propose un lien vers ce dossier, d'où elle se relance et s'annule. La colonne « Actions » se retire ou se remet avec le sélecteur de colonnes de GLPI ; elle reste vide dans les exports.
- **Qui a préparé, à qui le matériel était affecté, qui l'a remis** : la section « Préparation et remise » de chaque fiche distingue la personne qui a préparé le document, l'utilisateur et les groupes auxquels le matériel était affecté avant la remise (relevés à la création, même si le matériel change ensuite de mains) et la personne qui le remet en main propre. Cette dernière est par défaut celle qui prépare ; changez-la dans la fenêtre d'envoi ou sur la fiche, jusqu'à la signature. Dans la liste, ajoutez les colonnes « Préparé par », « Utilisateur précédent », « Groupe précédent » et « Remis en main propre par » avec le sélecteur de colonnes de GLPI. Le PDF présente la partie qui remet à gauche et le bénéficiaire à droite. Configuration du plugin, onglet Compléments : quatre cases masquent chacune de ces informations ou les adresses e-mail sur les prochains PDF. Une fiche plus ancienne indique « Non enregistré » : rien n'est deviné. Pour une signature électronique des deux parties, activez la signature du technicien : c'est le technicien de la fiche qui signe.
- Génération PDF (fiche de remise ou de restitution) avec gabarits personnalisables (conditions générales, charte informatique) : un nouveau gabarit part d'un texte par défaut modifiable plutôt que d'un champ vide. Dans l'éditeur, le bouton **Insérer une variable** liste les variables et place celle choisie à l'endroit du curseur (au clavier : `Alt` + `F10` pour atteindre la barre d'outils, puis les flèches et `Entrée`). Le même bouton existe pour le format de référence des fiches et les étiquettes QR. Variables disponibles (`{beneficiaire}`, `{technicien}`, `{materiel}`, `{date}`, `{entite}`, `{lieu}` pour le lieu du matériel, `{lieu_beneficiaire}` pour celui du bénéficiaire ; vides sans lieu), remplacées automatiquement sur le PDF : un seul gabarit rédigé une fois plutôt qu'une variante par cas.
- **Le texte est figé à l'envoi de la fiche** (ou à l'impression de la version papier d'un brouillon) : conditions générales, charte informatique, cases qui les affichent, adresse de la charte, code et révision du formulaire. La page de signature, le PDF signé et la version papier reprennent ce texte, même si le gabarit est modifié ou supprimé ensuite. Un brouillon suit le gabarit en vigueur. Une fiche envoyée avant la mise à jour du plugin n'a pas de copie : elle continue de lire le gabarit jusqu'à sa signature. Les variables du texte restent remplacées à chaque production du document.
- Signature à l'écran intégrée (aucun service externe requis, aucun coût de licence) : souris, doigt ou stylet, avec prévisualisation du PDF avant de signer.
- Relances automatiques en cas d'inaction, avec limite de nombre configurable, puis expiration automatique du lien passé un certain délai.
- **Lire une fiche** : l'essentiel est en haut (état, matériel, personne, dates, actions possibles, matériel et accessoires remis). Le reste est dans des blocs repliés : kit, état des lieux, photos, contrôle qualité, observations, prêt, version papier, preuve de signature… Chaque bloc dit ce qu'il contient, par exemple « 2 photos » ou « 1 / 3 ». Cliquez sur son titre pour l'ouvrir. Après une action, réussie ou non, la page revient sur le bloc concerné, ouvert.
- **Renoncer à une fiche** : un brouillon propose **Ne pas faire signer** : la fiche part à la corbeille et rien n'est envoyé. Une fiche déjà envoyée propose **Annuler la demande** : le lien de signature cesse de fonctionner et la fiche reste visible, annulée. Dans les deux cas, l'attribution du matériel dans GLPI ne change pas.
- **Phrase à accepter avant de signer** : elle cite seulement ce que le document contient (conditions générales, conditions particulières, charte informatique).
- Relance manuelle à tout moment depuis la fiche d'une remise, ou en action groupée sur plusieurs remises sélectionnées depuis la liste (Parc > AssetSign > Attributions).
- Alerte au technicien quelques jours avant l'expiration réelle du lien (configurable par entité, désactivable) : pour pouvoir relancer le bénéficiaire autrement (appel, passage sur place) avant qu'il ne soit trop tard, plutôt que d'apprendre l'inaction une fois le lien déjà expiré.
- Rattachement automatique du PDF signé au matériel *et* à l'utilisateur (onglet Documents natif de GLPI).
- Preuve de signature consultable directement sur la fiche de chaque remise signée (menu Parc > AssetSign > Attributions) : signataire, adresse IP, navigateur, empreinte SHA-256 du document : utile en cas de contestation, sans avoir à rouvrir le PDF pour retrouver ces informations.
- Historique complet et horodaté de chaque remise, avec preuve de signature (adresse IP, date/heure, empreinte du document).
- Accessoires remis (chargeur, sacoche, écran additionnel...) : catalogue configurable, associable à chaque remise avec quantité et commentaire.
- Marque et modèle du matériel affichés automatiquement sur le PDF quand l'information existe dans GLPI.
- **Matériel inventorié remis avec** (section de la fiche) : ajoutez un élément déjà inventorié dans GLPI (écran, station d'accueil, téléphone, actif personnalisé…) en choisissant son type puis l'élément ; le PDF reprend son type, son nom, sa marque/son modèle, son n° de série et son n° d'inventaire. Les éléments connectés au matériel dans GLPI (onglet Connexions) sont proposés avec un bouton « Ajouter les éléments connectés » ; en cochant « Ajouter d'office le matériel connecté au document » (Configuration > Compléments), ils sont ajoutés automatiquement aux fiches créées par une affectation. Un même élément ne peut figurer que sur une seule fiche en attente de signature, et un badge orange signale un élément affecté dans GLPI à une autre personne que le bénéficiaire. Les valeurs sont relues dans GLPI jusqu'à la signature, puis figées.
- **Attribution dans GLPI du matériel remis avec** : avec le réglage « Attribuer aussi dans GLPI le matériel remis avec » (Configuration > Compléments, activé par défaut), chaque élément ajouté à une fiche de remise est attribué au bénéficiaire dans GLPI : champ Utilisateur et statut (« Le même que le matériel principal » par défaut, un statut choisi, ou « Ne pas changer le statut »). Cela se fait à l'envoi de la fiche (un brouillon peut encore être corrigé sans effet), ou dès l'ajout si la fiche est déjà envoyée. Un élément affecté à une autre personne lui est retiré au profit du bénéficiaire (le badge orange le signale avant) ; aucune fiche séparée n'est créée pour l'élément.
- **Fenêtre de confirmation à l'attribution** : quand vous attribuez un matériel depuis sa fiche (champ Utilisateur puis Sauvegarder), la fiche n'est pas envoyée tout de suite. Une fenêtre s'ouvre : les éléments connectés au poste sont pré-cochés (décochez ceux qui ne partent pas), vous pouvez ajouter un écran, un clavier, une souris, un casque, un hub, un téléphone… déjà inventorié, ou un accessoire du catalogue, puis choisir « Envoyer pour signature », « Plus tard » (la fiche reste en brouillon, avec un bouton « Envoyer pour signature » dans l'onglet du matériel et sur la fiche) ou « Ne pas faire signer ». Réglage « Demander confirmation avant d'envoyer la fiche de remise » (Configuration > Compléments), activé par défaut. Les attributions faites sans technicien devant l'écran (inventaire automatique, actions massives) sont envoyées directement, comme avant.
- **Mode d'envoi** (Configuration > Compléments, « Envoi des fiches déclenchées automatiquement ») : *Confirmation* (fenêtre ci-dessus, par défaut), *Manuel* (aucune fiche ne part seule : toutes, restitutions comprises, attendent en brouillon avec un bouton « Envoyer pour signature » dans l'onglet Attributions du matériel) ou *Immédiat* (envoi sans rien demander). L'option « Ignorer les changements faits par l'inventaire automatique » évite qu'un agent qui ne remonte plus l'utilisateur déclenche une restitution puis une nouvelle attribution.
- **Restitution du matériel remis avec** : la fiche de restitution d'un poste reprend automatiquement l'écran, le dock, le casque… remis avec lui. Le bloc « Contrôle du retour » permet d'indiquer pour chacun Rendu, Manquant ou Abîmé (avec un commentaire) ; l'état figure sur le PDF. À l'enregistrement, un élément rendu ou abîmé n'a plus d'utilisateur dans GLPI et prend le statut choisi (Configuration > Compléments : « Statut d'un élément rendu », « Statut d'un élément rendu abîmé ») ; un élément manquant reste à la personne et un ticket « Matériel non rendu » lié à l'élément est ouvert (option activée par défaut).
- **Passeport de l'élément remis avec** : l'onglet « Passeport matériel » d'un écran, d'un casque… remis avec un poste montre « Remise : remis avec Ordinateur « PC-123 » » puis, au retour, « Restitution : rendu / rendu abîmé / manquant », avec le bénéficiaire et un lien vers la fiche. Les fiches déjà envoyées avant cette version sont reprises automatiquement à l'ouverture du passeport.
- **Kits avec des éléments du parc** : dans un kit (Configuration > Intitulés > Kits d'accessoires), « Éléments du parc attendus dans ce kit » fixe un nombre par type (ex. 1 écran, 2 périphériques). Quand ce kit est appliqué à une fiche : depuis la fiche ou la fenêtre de confirmation, chaque ligne affiche « 1/2 » et propose le matériel disponible de ce type à ajouter en un clic.
- **Remise depuis un ticket** : sur un ticket de demande de matériel, l'onglet « Remise de matériel » permet de choisir un demandeur et un matériel disponible puis « Préparer la fiche » : le matériel lui est attribué dans GLPI, lié au ticket, et la fiche s'ouvre en brouillon pour être complétée et envoyée. Une fiche existante peut aussi être rattachée à un ticket ouvert du bénéficiaire (« Rattacher à un ticket »). À la signature, un suivi avec le document signé est ajouté au ticket, qui est résolu si « Résoudre le ticket lié quand la fiche est signée » est coché (Configuration > Compléments) ; si un champ obligatoire du ticket manque, une note privée le signale.
- **Matériel disponible** : pour ajouter un élément à une fiche, la liste « Matériel disponible » propose d'abord le matériel sans utilisateur ou au statut « en stock » (Configuration > Compléments, « Statuts considérés comme en stock »), regroupé par type, avec son n° de série ; « Chercher dans tout le parc » permet de choisir n'importe quel autre élément.
- **Fiches à envoyer** : les fiches restées en brouillon (« Plus tard », mode manuel, préparées sans technicien par l'inventaire) apparaissent dans un encadré de la page d'accueil, avec un bouton « Envoyer pour signature ». Le technicien qui a préparé la fiche reçoit aussi un rappel par e-mail après quelques jours (Configuration > Signature, « Rappeler au technicien une fiche restée en brouillon après… », 3 jours par défaut, 0 pour désactiver), puis chaque semaine.
- **Modifier une fiche avant l'envoi** : sur une fiche en brouillon (bouton « Modifier la fiche » de la fenêtre, ou « Voir » dans l'onglet), le bloc « Préparer la fiche avant l'envoi » permet de changer le bénéficiaire et le modèle de document, et d'ouvrir l'**aperçu du document** tel qu'il partira ; le matériel remis avec, les accessoires, les observations, le kit et l'état des lieux se complètent sur la même page.
- Logo de l'entreprise personnalisable par simple envoi de fichier depuis le poste de l'administrateur : aperçu en direct du rendu final avant même d'enregistrer. Utile pour un GLPI partagé entre plusieurs sociétés/marques : chaque entité peut avoir son propre logo, et une entité (ex. la racine, ou une filiale) peut cocher « Imposer ce logo à toutes les entités enfants » pour forcer le même logo sur toute sa descendance, y compris les sous-entités de ses entités enfants : même si celles-ci ont déjà envoyé leur propre logo.
- **Export et import de la configuration** (onglet Général > « Exporter ou importer la configuration ») : télécharge dans un fichier JSON les réglages d'une entité, ses gabarits par défaut et son logo, pour reproduire la configuration sur une autre instance (recette vers production) ou la sauvegarder avant une modification. L'import se fait en deux temps : choix du fichier et de l'entité cible, puis **simulation** (tableau des réglages qui changent, gabarits créés ou modifiés, logo remplacé, compte rendu de ce qui est ignoré) à confirmer avant toute écriture. Les statuts et blocs du plugin Fields sont désignés par leur nom et recherchés dans l'entité cible ; un nom introuvable est ignoré et signalé. Les secrets (adresse du webhook de messagerie, configuration du fournisseur de signature) ne sont jamais exportés : à ressaisir. Le logo est contrôlé comme à l'envoi (PNG, JPG, GIF ou WEBP réels, SVG refusé, 1 Mo et 3000 × 3000 pixels au plus). Export : droit de lecture de la configuration ; import : droit de modification (et droit sur les gabarits pour importer ceux-ci). Chaque import appliqué est consigné dans le journal des événements de GLPI et dans `files/_log/assetsign.log`.
- **Charte d'un gabarit** (Configuration > Intitulés > gabarits de remise, champ « Charte informatique ») : choisissez une charte active de la liste Parc > AssetSign > Chartes informatiques.
  - **Dans le PDF** : un lien direct si la charte est un article de la base de connaissances ou un document GLPI, son texte sinon. Le nom de la charte, sa révision et son empreinte sont toujours écrits, pour prouver la version signée. La page de signature propose aussi le lien.
  - **Si l'article ou le document change entre l'envoi et la signature**, le PDF signé indique les deux empreintes.
  - **Personne externe sans compte GLPI** : elle ne peut pas ouvrir le lien. Le texte de l'article est recopié ; un document est désigné par son nom et son empreinte, remettez-le vous-même.
  - **Gabarits d'avant la mise à jour** : rien ne change. Leur texte de charte est conservé, reste modifiable et continue de sortir dans le PDF, avec l'adresse de la charte réglée pour l'entité, tant qu'aucune charte de la liste n'est choisie.
  - Une charte choisie dans un gabarit ne peut être ni désactivée ni supprimée : choisissez d'abord une autre charte dans ce gabarit.
  - L'export de la configuration désigne la charte par son nom ; à l'import, elle est retrouvée si elle existe dans l'entité de destination.
- **Plusieurs chartes informatiques** (Parc > AssetSign > Chartes informatiques) : responsabilité du matériel, usage de l'IA, confidentialité... Chaque charte a un nom, une révision (indicatif et date) et un contenu : son propre texte, un article de la base de connaissances ou un document GLPI (rien n'est recopié, et les droits de GLPI s'appliquent : une personne qui ne peut pas lire l'article ou ouvrir le document ne peut pas signer, la page le lui explique ; en interface simplifiée, seuls les articles de la FAQ sont visibles). Quand la charte change, indiquez une nouvelle révision : chacun devra la signer de nouveau, les signatures précédentes restent dans l'historique. Chacun retrouve ses chartes dans « Mon matériel et mes documents », bloc « Mes chartes informatiques » : lien vers la charte, révision en vigueur, révision signée et date (PDF), ou bouton « Signer ». La charte unique d'avant devient automatiquement la première charte, avec ses signatures.
  - **Où** : la page **Parc > AssetSign > Chartes informatiques** liste les chartes, leur responsable et leur prochaine révision. La rubrique « Chartes informatiques » de la configuration ne garde que le réglage général de l'entité et mène à cette page.
  - **Responsable et prochaine révision** (facultatifs) : choisissez une personne active qui a accès à l'entité de la charte, et une date. Le responsable reçoit un e-mail 30 jours avant cette date, puis un autre si elle est dépassée, une seule fois à chaque étape. Les badges « À jour », « À réviser bientôt » et « Révision en retard » l'indiquent aussi dans la liste. Le texte n'est jamais modifié automatiquement : relisez la charte, puis indiquez une nouvelle date.
  - **Réglages propres à une charte** : signature périodique (en mois), délai pour signer (en jours) et nouvelle signature automatique quand la charte change. Sans choix, la charte suit le réglage général. Avec une période propre, la première campagne part au prochain passage de la tâche planifiée, si aucune n'a eu lieu pendant cette période.
  - **Conformité globale** (facultatif) : dans la fiche de la charte, rubrique « Personnes qui doivent signer », choisissez tous les utilisateurs actifs, un ou plusieurs groupes (sous-groupes compris ou non) ou un ou plusieurs profils. Sans ce choix, rien ne change. La liste des chartes affiche alors « X sur Y en règle » ; un clic ouvre la liste des personnes.
    - *En règle* : la personne a signé la version en vigueur, dans n'importe quelle campagne. Pour la charte d'avant les chartes multiples, une fiche de remise signée par la personne compte aussi, si elle porte le texte en vigueur.
    - *Autres états* : demande en cours, ancienne version signée, jamais signée. Une personne ignorée dans une campagne de cette version est comptée à part, hors du taux, comme dans la campagne.
    - *Qui est compté* : les comptes actifs habilités dans l'entité de la charte (et ses sous-entités si elle les concerne), une seule fois chacun. Le chiffre et la liste portent sur les entités que vous voyez ; la page indique combien.
    - *Faire signer les personnes manquantes* : filtrez la liste, cochez des personnes (ou prenez toutes celles qui ne sont pas en règle et n'ont pas de demande en cours), puis « Préparer une campagne ». Rien n'est envoyé avant « Lancer la campagne ». Cette campagne garde les personnes choisies : la synchronisation n'en ajoute pas d'autres.
    - *Avec GRC Manager* : il affiche le taux de la dernière campagne de l'entité, et non la conformité globale. Après une campagne de rattrapage, c'est donc le taux de celle-ci.
  - **Droit « Chartes informatiques et conditions particulières »** (Administration > Profils > onglet AssetSign : lecture, création, mise à jour, purge). À la mise à niveau, seuls les profils qui pouvaient modifier la configuration du plugin le reçoivent, en entier. Accordez-le aux autres profils si besoin, par exemple la lecture seule.
- **Conditions particulières par type de matériel** (Configuration > Plugins > AssetSign, Fiches signées > Remise) : un véhicule, un téléphone, un badge ou un ordinateur de télétravail peut avoir ses propres engagements. Cliquez sur **Ajouter des conditions**, choisissez le matériel (un type d'élément entier, ou un type précis comme « Ordinateur : Portable »), donnez un titre, une révision et un texte. Cinq exemples aident à démarrer (véhicule, téléphone mobile, télétravail, badge, matériel coûteux) : ils sont à adapter et à faire valider par votre service juridique, ce ne sont pas des conseils juridiques.
  - Les conditions s'ajoutent sous les conditions générales de la fiche de **remise**, sur la page de signature, dans le PDF et sur la version papier, **une seule fois par type**, matériel remis avec compris. Un type précis passe avant « tous les types », puis l'entité la plus proche passe avant ses entités parentes ; elles ne se cumulent pas. Sans réglage, les fiches ne changent pas.
  - **Le texte est figé à l'envoi de la fiche** (ou à l'impression de la version papier d'un brouillon). Modifier, désactiver ou renommer les conditions ensuite ne change ni les fiches envoyées, ni les fiches signées, ni leur PDF. Des conditions déjà portées par une fiche se désactivent, elles ne se suppriment plus.
  - **Nouvelle version** : indiquez une nouvelle révision. La page « Campagnes d'attestation » (menu Attributions) propose alors de la faire signer aux personnes qui détiennent encore le matériel et ont signé une version précédente. Rien ne part sans votre clic. L'historique des révisions et des signatures est dans Parc > AssetSign > Chartes informatiques, « Historique des versions », puis « Historique des conditions particulières ».
  - Elles suivent l'export et l'import de la configuration avec les gabarits par défaut ; le type de matériel est retrouvé par son nom.
- Fonctionne avec les **actifs personnalisés** créés dans GLPI (Configuration > Actifs personnalisés), en plus des types standards (ordinateurs, écrans, périphériques, téléphones) : aucune modification du plugin nécessaire.
- Configuration indépendante par entité, avec héritage automatique (une entité sans réglage propre hérite de celui de son entité parente la plus proche).
- Interface disponible en français, anglais, espagnol, allemand et italien (détectée automatiquement selon la langue du compte GLPI du destinataire pour les e-mails).
- Tableau de bord GLPI natif : voir la section [Tableau de bord](#tableau-de-bord) ci-dessous.
- Menu dédié **Parc > AssetSign > Attributions ("Gestion des fiches")** : vue transverse de toutes les remises/restitutions (tous matériels et bénéficiaires confondus), avec téléchargement direct du PDF (non signé et signé) et annulation d'une ou plusieurs demandes en attente (individuellement ou en action groupée).
- Conditions générales et charte informatique activables **indépendamment** sur chaque gabarit (deux cases à cocher) : un gabarit peut par exemple n'afficher que la charte, ou aucune des deux sections, sans avoir à vider le texte.
- Bouton « Retour à l'accueil GLPI » proposé au bénéficiaire une fois sa signature enregistrée (et sur l'écran d'erreur d'un lien invalide/expiré), pour ne pas le laisser sur une page sans issue.
- Objet et corps des e-mails adaptés automatiquement au type de fiche (remise ou restitution) via la balise `##remise.type##` - un seul jeu de notifications pour tous les types, au lieu d'un texte figé qui parlait toujours de « remise » même pour une restitution.
- Balises de lieu dans les gabarits d'e-mails : `##assetsign.location##` (lieu GLPI du matériel) et
  `##assetsign.user.location##` (lieu de la fiche utilisateur du bénéficiaire), vides si aucun lieu n'est renseigné.
- Champ « Observations » libre et optionnel (désactivé par défaut, activable par entité) : permet de noter un état constaté du matériel, repris sur le PDF tant que la fiche n'est pas signée.
- **Don de matériel**, **Vente de matériel** et **Destruction de matériel** : trois workflows supplémentaires, désactivables par entité, déclenchables soit manuellement depuis l'onglet Remise d'un matériel (boutons dédiés « Créer une fiche de don »/« Créer une fiche de vente »/« Créer une fiche de destruction »), soit **automatiquement par changement d'État** (comme Remise/Restitution), au choix de l'administrateur parmi ses propres États. La Vente ajoute un prix et une date de vente ; le Don, un organisme bénéficiaire (avec justificatif joint en pièce jointe, facultatif) ; la Destruction, un prestataire (avec certificat de destruction joint, facultatif) : tous repris sur le PDF dès qu'ils sont renseignés. Quand l'une de ces fiches est déclenchée automatiquement (organisme/prestataire/prix inconnu à cet instant), elle n'y fait simplement pas encore référence, et ces informations restent modifiables après coup depuis la fiche.
- **Bénéficiaire interne ou externe** (Don/Vente/Destruction uniquement) : la création manuelle propose un choix : un compte GLPI existant (workflow signé habituel, e-mail + signature à l'écran), ou une personne/organisation **externe à l'entreprise** (nom et contact en texte libre, aucune signature électronique requise puisqu'un tiers sans compte GLPI ne peut pas se connecter pour signer : le PDF généré fait alors directement foi). Si un changement d'État déclenche automatiquement un don/une vente/une destruction sur un matériel **sans utilisateur assigné** (aucun bénéficiaire interne connu), le plugin ne peut rien créer tout seul mais affiche un message invitant à créer la fiche manuellement avec le bon bénéficiaire.
- **État des lieux visuel** (désactivable par entité) : 3 vues de référence (arrière, avant, dessous) toujours affichées sur la fiche dès que le réglage est actif : un technicien (depuis la fiche admin) **ou le bénéficiaire lui-même (depuis sa page de signature, avant de signer)** peut cliquer dessus pour déposer un repère, avec description et gravité optionnelles, repris sur le PDF.
- **Remarque libre du bénéficiaire** : un champ texte optionnel sur la page de signature, que le bénéficiaire remplit lui-même avant de signer (ex. signaler un souci constaté à la réception) : repris sur le PDF sous "Remarque du bénéficiaire", et visible en lecture seule sur la fiche admin.
- **Délégation de la signature** (bénéficiaire interne uniquement, désactivable par entité) : quand le bénéficiaire désigné est indisponible durablement (congés, arrêt maladie, départ...), la signature peut être confiée à un autre compte GLPI. Deux modes activables indépendamment (Configuration > AssetSign > Délégation de signature) : un technicien/administrateur délègue depuis la fiche Assetsign (bouton « Déléguer la signature »), ou le bénéficiaire se délègue lui-même depuis sa page de signature (motif obligatoire dans ce cas) ; le second mode nécessite le premier. Le bénéficiaire d'origine reste tracé comme signataire prévu (jamais modifié) ; le lien de signature qui lui a été envoyé devient invalide dès la délégation, seul le nouveau lien envoyé au délégué fonctionne : un administrateur peut à tout moment révoquer la délégation pour rendre la main au bénéficiaire d'origine. Le PDF signé, la preuve de signature et l'historique de la fiche portent tous une mention explicite de la délégation (qui a réellement signé, par qui, quand, pour quel motif).
- **Signatures multiples : contre-signature du responsable hiérarchique** (Remise uniquement, désactivable par entité, onglet Configuration > AssetSign > Signatures supplémentaires) : exige, en plus de la signature du bénéficiaire, celle de son responsable hiérarchique : le compte renseigné dans le champ « Superviseur » de la fiche utilisateur du bénéficiaire (Administration > Utilisateurs), jamais choisi manuellement par le technicien. Le bénéficiaire signe d'abord, normalement ; le document, déjà signé une fois, est ensuite transmis automatiquement par e-mail au responsable pour contre-signature (fiche affichée « Signé par le bénéficiaire, en attente du responsable » entre-temps), avant d'être considéré comme définitivement signé. Le PDF final porte les **deux** signatures (bénéficiaire puis responsable), chacune avec sa propre preuve (signataire, adresse IP, horodatage). Sans responsable renseigné pour le bénéficiaire, la fiche garde un seul signataire comme aujourd'hui : aucun blocage ni aucune fiche orpheline pour une donnée d'annuaire manquante. Non disponible sur les restitutions, dons, ventes, destructions, fiches de maintenance ou mouvements.
- **Signature du technicien sur les fiches de remise et de restitution** (désactivée par défaut, deux réglages par entité, onglet Configuration > AssetSign > Signatures supplémentaires : « Faire signer le technicien sur les fiches de remise » et « Faire signer le technicien sur les fiches de restitution ») : le technicien de la fiche (la personne qui l'a générée, ou le technicien responsable du matériel si l'entité l'a choisi) signe en dernier, une fois que le bénéficiaire et, le cas échéant, le responsable qui contresigne ont signé. Entre-temps, la fiche est affichée « Signé par le bénéficiaire, en attente du technicien » : elle n'est ni relancée ni expirée, et rien de ce qui suit une signature (e-mail « signée », ticket lié, retrait de l'utilisateur d'une restitution, passation) n'a encore lieu. Le technicien ouvre la fiche, vérifie le PDF signé par le bénéficiaire, signe dans le pavé « Signature du technicien » (le même que sur les fiches de maintenance, sans lien ni e-mail) et clique sur **Signer la fiche** ; seul le technicien de la fiche voit ce pavé, et le serveur refuse toute signature d'un autre compte. La fiche passe alors à « Signé » ; le PDF final (lien « Télécharger (signé, technicien compris) ») porte toutes les signatures, le titre GLPI du technicien sous la sienne, et un tableau des preuves : signataire, adresse IP, horodatage et empreinte SHA-256 du document signé à chaque étape (celle du PDF final est enregistrée dans GLPI, section « Preuve de signature », et vérifiée par le contrôle d'intégrité). L'exigence est figée à l'envoi de la fiche : activer ou désactiver le réglage ne change pas les fiches déjà envoyées. Ne s'applique pas aux fiches d'un dossier de départ (signées en une fois depuis le dossier), ni aux dons, ventes, destructions, maintenances ou mouvements. Les fiches qui attendent un technicien apparaissent dans son bandeau « documents à signer » et sa page « Mes documents à signer », avec un lien direct vers le pavé. **Technicien indisponible** (départ, absence, compte désactivé) : la fiche ne reste jamais bloquée ; un compte qui peut déjà modifier la fiche voit, sous « Technicien indisponible », **Réattribuer** (vers un autre compte actif ayant accès à l'entité de la fiche, qui signe alors à sa place) et **Annuler la fiche** ; les deux actions sont tracées dans l'historique de la fiche et du matériel. Une fiche sans technicien renseigné reste à une seule signature.
- **Départ d'un salarié : restitution groupée** : depuis l'onglet Assetsign d'un compte utilisateur, « Préparer le départ » crée une seule fiche groupée qui liste tout le matériel affecté à la personne (ordinateurs, écrans, téléphones…). Elle reçoit **une seule** invitation et signe **une seule fois** - elle-même depuis GLPI (lien e-mail ou page « Mes documents à signer »), ou sur place sur l'écran du technicien si la signature sur place est activée. Chaque matériel garde sa propre fiche de restitution signée (preuve, PDF, passeport), plus un PDF récapitulatif du départ ; le gestionnaire du parc est prévenu à la signature. Pas de doublon : un seul départ ouvert par personne, une restitution déjà en attente est rattachée plutôt que recréée, et le matériel déjà rendu n'est pas redemandé. Deux déclencheurs automatiques facultatifs (onglet Restitution de la configuration) : désactivation du compte GLPI, et date de fin du compte à J-X (action automatique « assetsignDepartures », qui relance aussi les départs non signés). Suivi dans Parc > AssetSign > Attributions > Gestion des départs.
- **Matériel à récupérer** (en haut de Parc > AssetSign > Attributions > **Gestion des départs**) : une partie repliée, dont le titre donne le nombre de personnes et de matériels ; cliquez dessus pour l'ouvrir. Elle ne s'ouvre pas quand il n'y a rien à récupérer. On y trouve le matériel encore attribué à un compte GLPI désactivé, supprimé, dont la date de fin est passée ou arrive dans le délai choisi, dans vos entités. Le délai par défaut est le réglage « Délai d'alerte avant la date de fin (jours) » de l'entité (Configuration, onglet Restitution, 30 jours par défaut, de 1 à 365) ; les choix 7, 15, 30, 60 et 90 jours de la page servent à consulter, sans rien enregistrer. Pour chaque personne : l'état du compte, sa date de fin, chaque matériel avec la date de sa dernière remise signée, et si un départ est déjà en cours. « Préparer le départ » lance la restitution groupée décrite ci-dessus ; rien n'est fait automatiquement. Il faut pouvoir lire les attributions et les utilisateurs (droit GLPI « Utilisateurs : Lire ») ; sans ce second droit, la page montre seulement les dossiers de départ. L'ancienne adresse de la page mène ici. Deux cartes du tableau de bord de GLPI (Assetsign & signature) donnent le nombre de personnes et de matériels à récupérer.

  ![Gestion des départs, matériel à récupérer déplié](docs/screenshots/gestion-departs.png)

- **Passation directe d'un détenteur à un autre** (remplacement, changement de poste) : sur la page **Nouvelle remise** (Parc > AssetSign > Attributions), choisissez le matériel puis la carte **Passation** et le nouveau détenteur. Deux fiches liées partent pour signature : la restitution, signée par le détenteur actuel, et la remise, signée par le nouveau (lien e-mail, page « Mes documents à signer », signature sur place ou version papier, comme toute fiche). **Le matériel reste attribué au détenteur actuel dans GLPI jusqu'à ce que les deux fiches soient signées**, dans n'importe quel ordre ; il passe ensuite automatiquement au nouveau détenteur, avec le matériel remis avec (écran, station d'accueil…), sans créer de nouvelle fiche. Si l'une des deux fiches est annulée ou expire, l'autre est annulée aussi et rien ne change dans GLPI. Sur chaque fiche, l'encadré « Passation » montre les deux personnes, l'état de chaque fiche et un lien vers l'autre. La carte est indisponible (avec la raison affichée) si le matériel n'a pas d'utilisateur, si vous ne pouvez pas modifier le matériel, si la signature à la réaffectation est désactivée pour l'entité ou si le matériel est dans un dossier de départ en cours.
- **Remplacement d'un matériel par un autre** (panne, garantie, renouvellement) : sur la page **Nouvelle remise**, choisissez le matériel à remplacer puis la carte **Remplacement** (ou cliquez sur **Remplacer** dans la liste du Renouvellement du parc). Choisissez le nouveau matériel parmi le matériel libre de vos entités, le motif, le statut à donner à l'ancien matériel (en stock, en réparation, à réformer…) et son état constaté. Cochez ensuite ce qui doit suivre sur le nouveau matériel (groupe, lieu, contact, contrats, documents) : l'aperçu montre la valeur de l'ancien et celle du nouveau, et rien n'est reporté sans être coché. La personne reçoit **une seule fiche** : la remise du nouveau matériel, avec une section « Matériel restitué » pour l'ancien. **Rien ne change dans GLPI avant la signature** ; à la signature, le nouveau matériel lui est attribué avec les reports cochés et l'ancien lui est retiré avec le statut choisi. Les contrats et documents sont ajoutés au nouveau matériel sans être retirés de l'ancien. Le passeport de chaque matériel garde le lien (« Remplace », « Remplacé par »).
- **Attestation annuelle de détention (campagne)** : menu Parc > AssetSign > Attributions > Campagnes d'attestation, « Nouvelle campagne » : périmètre (entité, sous-entités, groupes et profils facultatifs) et date limite. Chaque personne du périmètre qui détient du matériel géré reçoit sa liste, établie au lancement, et peut **confirmer en signant** (PDF d'attestation signé) ou **signaler un écart** (matériel manquant, en trop ou inconnu, avec un commentaire) : un ticket est alors ouvert à son nom, rattaché au matériel listé, et l'auteur de la campagne est prévenu. Avant le lancement, la page affiche le **nombre de personnes concernées** par vos choix, calculé comme au lancement. Dans le suivi, les écarts viennent en premier. Relances automatiques jusqu'à la date limite (action automatique « assetsignCampaigns »), relance manuelle des non-répondants, clôture. Suivi : taux de réponse, écarts, personnes sans réponse ; export CSV et PDF comme preuve d'audit (ISO 27001 A.5.9). Les personnes sans e-mail retrouvent leur attestation dans « Mes documents à signer ».
  - **Retrouver une campagne** : les filtres sont dans l'en-tête du tableau : nom, responsable et statut (ouvertes, ouvertes avec date limite dépassée, clôturées). Ouvrez une campagne pour voir sa configuration, en lecture seule : type, entité, sous-entités, groupes et profils inclus et exclus, date limite, date et auteur du lancement.
  - **Choisir qui reçoit la demande** : au lancement, « Inclure » et « Exclure » acceptent chacun plusieurs groupes et plusieurs profils.
    - *Inclure* : listes vides, toutes les personnes de l'entité sont visées. Être dans un seul des groupes choisis suffit. Avec des groupes **et** des profils, il faut un des groupes et un des profils. Une personne présente dans plusieurs groupes ne reçoit qu'une demande.
    - *Exclure* : un seul groupe ou profil exclu suffit pour ne pas recevoir la demande, même si la personne est aussi dans une sélection à inclure. Exemple : trois groupes à inclure, et le profil « Super-Admin » à exclure.
    - Les sous-groupes ne sont pas compris : ajoutez-les à la liste.
    - Un profil compte s'il est donné à la personne dans l'entité de la campagne (ou une sous-entité incluse). Pour l'exclusion, un profil hérité d'une entité parente compte aussi. Un profil donné seulement dans une autre entité ne compte pas.
    - Ces choix sont fixés au lancement. Si une personne passe ensuite dans un groupe ou un profil exclu, rien ne change avant « Synchroniser la liste » : elle est alors retirée si elle n'a pas répondu, et peut être réintégrée. Si elle a répondu, sa réponse et son PDF signé sont conservés.
    - Les personnes ajoutées ou ignorées à la main ne suivent pas ces choix : la synchronisation ne les change jamais.
    - Si un groupe ou un profil choisi est supprimé de GLPI, la campagne continue mais sa liste ne peut plus être synchronisée : ajoutez ou ignorez les personnes une par une.
    - Pour voir ces listes, votre profil GLPI doit avoir le droit de lire les groupes et les profils.

    ![Groupes et profils à inclure et à exclure](docs/screenshots/campagne-groupes-profils.png)

  - **Aide « ? »** : cliquez sur le « ? » à côté d'un titre ou d'un choix pour lire son explication ; un nouveau clic, ou la touche Échap, la referme. Ce qui va être envoyé, supprimé ou ce qui bloque reste toujours affiché.

    ![Nouvelle campagne : une aide par choix, plusieurs responsables](docs/screenshots/aide-nouvelle-campagne.png)

  - **Historique des versions de la charte** : sur la page d'une campagne qui fait signer une charte, le lien ouvre les versions de cette charte seulement. L'historique de toutes les chartes est dans Parc > AssetSign > Chartes informatiques, « Historique des versions ».
  - **Responsables de la campagne** (facultatif) : une ou plusieurs personnes, choisies au lancement ou changées sur la page de la campagne tant qu'elle est ouverte. Chacune a les mêmes possibilités. Leur compte doit être actif et habilité dans l'entité de la campagne (ou une sous-entité si elles sont incluses). Dans « Mon matériel et mes documents », y compris en libre-service, elles voient le taux de réponse et qui a répondu, pas les commentaires. Elles ne peuvent clôturer la campagne que si tout le monde a répondu, ou après le jour de la date limite. Les personnes qui ont le droit de modification AssetSign peuvent toujours la clôturer à tout moment. Un responsable dont le compte est désactivé ou n'est plus habilité n'a plus accès à la campagne ; la page le signale.
  - **Envoi par lots** : les premières invitations partent au clic, les autres en tâche de fond, par lots (action automatique « assetsignCampaignQueue », chaque minute). La page de la campagne montre l'avancement et peut être quittée. Après une coupure, l'envoi reprend où il en était, sans doublon. Un envoi qui échoue trois fois est mis de côté : « Réessayer les envois en échec » le relance. La relance groupée fonctionne de la même façon. Si l'action automatique ne tourne pas, la page le signale : gardez-la ouverte, elle fait avancer les envois.

    ![Avancement des invitations sur la page de la campagne](docs/screenshots/campagne-avancement.png)

  - **Renommer** : bouton « Renommer » de la page de la campagne, avec le droit de modification, même si elle est clôturée. Les PDF déjà signés gardent l'ancien nom.
  - **Synchroniser le matériel** d'une campagne de détention ouverte, quand le parc a changé depuis le lancement : « Synchroniser le matériel des personnes en attente » montre d'abord combien de personnes sont concernées et ce qui est ajouté, retiré ou corrigé. Rien ne change avant « Mettre à jour le matériel ».
    - Seules les personnes sans réponse sont mises à jour : une attestation signée ou un écart signalé ne change jamais.
    - L'invitation déjà reçue reste valable : son lien ouvre la liste à jour, avec la date de mise à jour. Une case, décochée par défaut, envoie aussi une relance à ces personnes.
    - Une page de signature restée ouverte sur l'ancienne liste refuse la signature et demande de relire : la personne signe toujours la liste qu'elle a sous les yeux.
    - Une personne qui n'a plus aucun matériel passe dans « Personnes ignorées », d'où elle peut être réintégrée.

    ![Aperçu avant de synchroniser le matériel](docs/screenshots/campagne-synchroniser-materiel.png)

  - **Valeur d'achat du matériel** (option par entité, désactivée par défaut : Configuration > AssetSign > Général, « Montrer à chaque personne la valeur d'achat de son matériel ») : la valeur de l'onglet Gestion s'affiche dans « Mon matériel » et sur la page de signature de la campagne. Sans valeur renseignée, rien ne s'affiche. Le montant est dans la devise de l'entité du matériel. Il figure dans le PDF signé, avec la mention « pour information », car la personne l'a vu en signant ; il n'est ni dans les e-mails, ni dans les exports de la campagne.
  - **Modifier la liste des personnes** d'une campagne ouverte, depuis sa page ou, pour la personne responsable, depuis « Mon matériel et mes documents » :
    - *Ajouter une personne* : choisissez-la et indiquez un justificatif. Elle reçoit la même demande que les autres. Son compte doit être actif et habilité dans l'entité de la campagne ; pour une attestation de détention, elle doit détenir du matériel géré.
    - *Ignorer* (bouton sur la ligne d'une personne sans réponse) : le justificatif est obligatoire. Elle n'est plus relancée, son lien ne permet plus de signer et elle ne compte plus dans le taux de réponse. Elle apparaît dans « Personnes ignorées », avec le motif, l'auteur et la date ; « Réintégrer » la remet dans la campagne. Une personne qui a déjà répondu ne peut pas être ignorée.
    - *Synchroniser la liste* : « Voir les changements » compare la liste au périmètre choisi au lancement (entité, groupes, profils) et montre qui serait ajouté, réintégré ou retiré. Rien ne change avant « Appliquer les changements ». Les réponses, les personnes ajoutées à la main et celles ignorées à la main sont conservées. Une personne qui n'a plus de matériel reste dans la liste, pour pouvoir signaler l'écart.
    - Chaque action figure dans « Historique de la campagne », en bas de la page de la campagne, et les changements dans les exports CSV et PDF.
  - **Supprimer une campagne** (un test, par exemple) : en bas de sa page, avec le droit « Suppression des campagnes d'attestation » (Administration > Profils > onglet AssetSign), accordé par défaut aux seuls profils administrateurs. Si des personnes ont répondu, un avertissement indique le nombre de réponses signées et une case est à cocher. Les PDF signés ne sont pas détruits : ils restent dans l'onglet Documents de la fiche de chaque personne, avec leur empreinte SHA-256 en commentaire, mais n'apparaissent plus dans AssetSign. La suppression est inscrite dans les journaux de GLPI.
- **Entité des tickets du plugin** (Configuration, onglet Général) : par défaut (« Entité d'origine (déclarant ou dossier) »), chaque ticket ouvert par AssetSign reste dans son entité d'origine : l'entité sélectionnée par l'utilisateur pour un signalement depuis « Mon matériel » (panne, casse, perte, vol), l'entité du dossier pour les autres (arrivée, départ, matériel non rendu au contrôle du retour, prêt en retard, écart signalé sur une attestation, charte non signée à l'échéance). Choisissez une entité, par exemple celle du service informatique, pour y centraliser **tous** ces tickets. Seule une personne qui peut modifier la configuration du plugin règle ce choix, parmi ses propres entités ; le déclarant ne choisit rien, et le matériel comme les dossiers gardent leur entité. GLPI n'ajoute une personne à un ticket (demandeur, observateur, technicien) que si elle a un profil sur l'entité du ticket : sans profil sur l'entité choisie, elle ne voit pas le ticket et n'en reçoit pas les notifications ; son nom figure alors dans la description pour que l'équipe la recontacte. Pour remettre du matériel depuis un ticket d'arrivée (onglet « Remise de matériel »), la personne arrivante doit avoir un profil sur cette entité.
- **Tableau de bord RSE** (Parc > AssetSign > Pilotage du parc, et trois cartes pour le tableau de bord natif de GLPI) : empreinte de fabrication du parc (avec le taux de matériels renseignés), impact évité par le réemploi (matériels utilisés au-delà de leur durée d'amortissement, même calcul que le passeport matériel), âge moyen du parc et durée de vie réelle des matériels réformés, filières de fin de vie des 12 derniers mois (dons, ventes, destructions) et taux de seconde vie. Uniquement des données réellement saisies : aucune moyenne ni estimation ajoutée.
- **Fiches de maintenance/préparation** : formulaire interne (sans bénéficiaire, sans jeton, sans e-mail) avec une checklist de points de contrôle entièrement configurable par l'administrateur (Configuration > Intitulés) et un commentaire libre : accessible depuis l'onglet Maintenance de chaque matériel *et* directement depuis la liste des fiches (Parc > AssetSign > Maintenance > Nouvelle fiche, avec sélection du matériel). Chaque point de contrôle définit son propre **type de saisie** (case à cocher, texte libre, ou menu déroulant avec des options définies par l'administrateur) : pas seulement des cases à cocher. **État des lieux visuel disponible aussi sur ces fiches** (même réglage que ci-dessous) : les repères sont déposés au moment de la création (une fiche de maintenance est un constat figé, jamais modifiée après coup : contrairement à une remise, aucune fenêtre d'édition ultérieure n'est proposée), puis simplement affichés en lecture seule sur la fiche une fois créée.
- **PDF de la fiche de maintenance, toujours généré** (Configuration > AssetSign > Maintenance) : même mise en page que les fiches remise/don/vente (logo de l'entité, style identique), téléchargeable depuis la fiche, l'onglet Maintenance, ou la liste transverse. **Signature du technicien optionnelle** (case à cocher, désactivée par défaut) : si activée, un pavé de signature identique à celui d'une vente apparaît sur le formulaire de création et devient obligatoire : mais contrairement au bénéficiaire d'une remise, le technicien signe **directement sur ce même formulaire, en une seule requête** (aucun jeton, aucun e-mail, aucune page séparée, puisqu'il est déjà connecté). La preuve de signature (signataire, adresse IP, empreinte SHA-256 du PDF, horodatage) est enregistrée et consultable sur la fiche, comme pour une remise signée.
- **Aperçu du PDF en temps réel** sur les pages de configuration et de gabarit : cocher/décocher une case ou modifier un texte met à jour l'aperçu affiché, avant même d'enregistrer : rendu strictement identique au vrai PDF (mêmes gabarits Twig, mêmes données).
- **Paramétrage organisé par onglet** (Configuration > AssetSign > Configuration) : un onglet par type de fiche (Général, Remise, Restitution, Don, Vente, Destruction, Réforme, Compléments, Maintenance), chacun avec ses propres réglages, son aperçu et un lien vers le gabarit utilisé (Configuration > Intitulés) : un seul formulaire, un seul enregistrement malgré la navigation par onglets.
- **Nom de l'entreprise et protection du PDF** (onglet Général) : un nom d'entreprise optionnel affiché à côté du logo sur les fiches PDF, et une case « Protéger le PDF » qui chiffre le document généré pour empêcher sa copie/modification dans un lecteur qui respecte cette restriction (la consultation et l'impression restent toujours possibles).
- **En-tête de maîtrise documentaire (ISO)** (onglet Général, désactivé par défaut) : un cartouche répété en haut de chaque page des PDF, attendu par les organisations certifiées : entreprise, type de document (texte libre, ex. « Enregistrement »), titre du document, code du formulaire, révision et date de révision, date de création du modèle, « Page X sur Y ». Le code, la révision et sa date se règlent dans le gabarit de chaque type (bloc « Maîtrise documentaire » des onglets Attribution, Restitution... ou de la page du gabarit) : changez la révision quand le texte du gabarit change, elle vaut pour toutes les fiches générées ensuite. L'aperçu à droite montre le cartouche avant l'enregistrement. Les fiches de maintenance, attestations, récapitulatifs de départ et rapports de campagne portent aussi le cartouche, sans code ni révision (ils n'ont pas de gabarit). Les PDF déjà générés ne changent pas.
- **Titre sous la signature et métadonnées des PDF** : sous chaque signature figure le titre GLPI du signataire (champ « Titre » de sa fiche utilisateur, ex. « Technicien support »), à défaut « Utilisateur » ou « Technicien ». Chaque PDF porte aussi des métadonnées lues par les GED : titre (nom du document), auteur (nom de l'entreprise, à défaut l'entité), sujet (signataire), créateur « GLPI x - AssetSign y ». La case « Protéger le PDF » interdit la copie et la modification sans mot de passe d'ouverture ; l'empreinte SHA-256 enregistrée reste la preuve d'intégrité.
- **Technicien de la fiche** (onglet Général, désactivé par défaut) : case « le technicien responsable du matériel, s'il est renseigné ». Cochée, le champ « Technicien » du matériel désigne le technicien de la fiche (variable `{technicien}` des gabarits, notifications, brouillons à envoyer) ; sans technicien responsable, ou décochée, c'est la personne qui génère la fiche.
- **QR code optionnel sur les fiches PDF** (désactivable, onglet Compléments) : renvoie directement vers la fiche correspondante dans GLPI, pratique pour la retrouver depuis un contrôle physique du matériel.
- **Étiquette QR code imprimable sur le matériel** (désactivable par entité, onglet Compléments : réglage distinct du précédent) : bouton sur l'onglet Passeport matériel ouvrant une page dédiée à imprimer et coller sur le matériel ; scannée, elle renvoie directement vers ce même onglet Passeport matériel.
- **Symbole monétaire personnalisable** (onglet Vente) : affiché après le prix sur le PDF (`€` par défaut, modifiable en `$`, `CHF`...) : utile pour toute organisation hors zone euro.
- **Bouton « Envoyer un e-mail de test »** (onglet Général) : vérifie que l'envoi d'e-mail fonctionne avec la configuration actuelle, sans attendre une vraie fiche à signer.
- **Suivi de version** (en tête de l'onglet Général) : compare la version installée à la dernière version publiée sur GitHub, pour repérer immédiatement un environnement resté sur une ancienne version.
- **Filigrane configurable sur l'aperçu en direct** (texte + opacité, onglet Compléments) : distingue visuellement un aperçu non enregistré d'un vrai PDF : n'apparaît jamais sur le document final.
- **Référence de document** (onglet Compléments, par entité, héritée par les sous-entités) : chaque fiche reçoit à sa création une référence lisible, par exemple `RM-2026-000124` avec le format `{prefixe}-{annee}-{seq}` et le préfixe `RM`. Marqueurs : `{prefixe}`, `{annee}`, `{mois}`, `{jour}`, `{seq}` (numéro séquentiel, nombre de chiffres réglable), `{type}` (REM remise, RES restitution, DON, VEN vente, DES destruction), `{aleatoire}` (6 caractères au hasard). Le format doit contenir `{seq}` ou `{aleatoire}` ; en dehors des marqueurs, seuls les lettres sans accent, les chiffres, le tiret et le souligné sont admis. Le prochain numéro est modifiable, et l'option « Recommencer à 1 chaque année » exige `{annee}` dans le format. Un exemple s'affiche en direct sous le champ. La référence figure sur le PDF, dans le commentaire du document GLPI, dans l'historique du matériel et dans la liste des fiches (colonne « Référence », recherchable). Elle est attribuée une fois pour toutes, même à une fiche jamais signée ; un numéro déjà émis n'est jamais réémis, même après abaissement du prochain numéro ou réinstallation du plugin (à la désinstallation, compteurs et registre des références sont archivés dans `files/_plugins/assetsign_document_references.json`, puis restaurés à la réinstallation). Format vide (par défaut) : la référence est l'identifiant interne de la fiche, comme avant ; les fiches existantes gardent leur référence. Conseil : une entité qui a sa propre configuration a son propre compteur, donnez-lui un préfixe distinct.

### Ce qui n'est *pas* encore implémenté

- **Fournisseur de signature externe** pour un niveau de signature électronique renforcé (eIDAS "avancée"/"qualifiée"). Seule la signature à l'écran intégrée est disponible aujourd'hui : elle correspond à un niveau de signature électronique "simple", pas à une signature cryptographique.
- Couverture de tests automatisés : volontairement partielle aujourd'hui, à étendre au fil des évolutions (voir [ARCHITECTURE.md](ARCHITECTURE.md#tests-automatisés)).

Voir aussi [ROADMAP.md](ROADMAP.md) pour ce qui est envisagé.

### « Mon équipe » : l'espace du responsable

**Désactivé par défaut, car il montre des données de personnes** (identité, matériel, documents signés) à leur responsable. Avant de l'activer, vérifiez que le champ « Superviseur » des fiches utilisateur est à jour et informez les personnes concernées, selon les règles de votre organisation.

- **Activer** : Configuration > Plugins > AssetSign, onglet Général, « Ouvrir « Mon équipe » aux responsables ». C'est le réglage de l'entité **des personnes** qui compte, repris par les sous-entités sans réglage propre.
- **Où** : page « Mon matériel et mes documents » (libre-service ou interface standard), encadré « Mon équipe », et à droite des onglets d'AssetSign pour qui y a accès. Il n'apparaît que si quelqu'un est à afficher. Aucun droit AssetSign n'est nécessaire.
- **Ce que voit le responsable** : nom, prénom, matricule et courriel des personnes actives dont il est le responsable **direct** ; pour chacune, le matériel actuel et les documents signés (PDF). Les comptes rendus d'intervention n'y figurent pas : ils racontent un ticket. Les PDF sont les documents d'origine, signatures comprises.
- **Ce qu'il ne voit pas** : les équipes de ses subordonnés, les comptes désactivés ou hors de leurs dates de validité, les personnes, le matériel et les documents des entités auxquelles son profil n'a pas accès. Tout est vérifié à chaque page et à chaque téléchargement.
- **Déclarer un départ** : le responsable indique la date. Le dossier de départ habituel est ouvert, marqué « Déclaré par le responsable » avec son nom, et le ticket « Récupération du matériel » si l'option est active. Il n'y a pas d'étape de validation : **la personne est aussitôt invitée à signer la restitution**. L'équipe peut annuler le dossier (Parc > AssetSign > Attributions > Gestion des départs). Le compte n'est pas désactivé et le matériel n'est pas désaffecté. Une personne sans matériel suivi n'a rien à restituer : le responsable est invité à prévenir directement le service informatique.

### Photos de l'état des lieux

Sur une fiche de **remise** ou de **restitution**, le bloc **Photos de l'état des lieux** sert à
photographier le matériel. Sur un téléphone, **Prendre une photo** ouvre directement l'appareil
photo ; **Ou choisir des photos** permet d'en joindre plusieurs déjà prises. Formats JPEG, PNG ou
WebP, 10 Mo au plus par photo, 12 photos par fiche. Chaque photo est enregistrée comme un document
GLPI de l'entité de la fiche ; elle est réencodée à l'envoi, ce qui retire la position GPS et les
autres métadonnées de l'appareil.

Sur la fiche de restitution, les photos prises à la remise (à gauche, avec le lien vers la fiche de
remise) et celles du retour (à droite) s'affichent côte à côte, ligne par ligne : on compare d'un
coup d'œil. Les photos s'ajoutent ou se retirent tant que la fiche n'est pas signée (droit de
modification AssetSign) ; une fois signée, elles ne changent plus. Une personne qui ne peut pas lire
la fiche de remise (autre entité, par exemple) ne voit que les photos de la restitution.

Le PDF signé cite l'empreinte SHA-256 de chaque photo : elle prouve que les photos jointes dans GLPI
sont bien celles d'origine. Pour imprimer aussi les photos dans le PDF, cochez **Reproduire les
photos de l'état des lieux dans le PDF signé** dans la configuration de l'entité (désactivé par
défaut : le PDF devient plus lourd).

### Contrôle d'intégrité des preuves

Parc > AssetSign > Pilotage du parc > **Contrôle d'intégrité des preuves**. Chaque semaine, la
tâche planifiée `assetsignIntegrity` vérifie toutes les fiches signées (ou en attente de
contre-signature) : le PDF signé ou le scan papier existe toujours dans GLPI et sur le disque, son
empreinte SHA-256 est celle enregistrée dans la preuve de signature, et le document reste rattaché
au matériel. Une fiche marquée signée sans PDF ni preuve est aussi signalée, comme un PDF dont le
scellement a échoué ou n'est plus valide. Le bouton **Lancer le
contrôle** le relance aussitôt (droit de modification AssetSign) ; l'export CSV de la liste des
anomalies sert de preuve de contrôle lors d'un audit. Rien n'est corrigé automatiquement : ouvrez la
fiche en cause pour comprendre ce qui a changé. Les 60 derniers contrôles sont conservés, chaque
utilisateur n'en voit que la part de ses entités.

### Scellement des PDF signés

Désactivé par défaut. Configuration > Plugins > AssetSign > onglet **Général** > **Régler le
scellement** (droit de modification de la configuration). Les réglages valent pour l'entité choisie et
ses sous-entités qui n'ont pas les leurs.

Chaque PDF signé à l'écran d'une fiche (remise, restitution, don, vente, destruction, compte rendu
d'intervention) est scellé avec le certificat de votre organisation, en toute dernière étape. Un lecteur
PDF montre alors si le fichier a été modifié depuis. Tout se fait sur le serveur GLPI, sans prestataire.

1. Préparez un fichier **.p12** ou **.pfx** qui contient le certificat et sa clé privée : clé RSA de
   2048 bits au moins, ou à courbe elliptique. Il peut venir de votre autorité interne ou être acheté.
   Si GLPI signale un chiffrement ancien, exportez-le de nouveau en choisissant AES-256.
2. Importez-le avec son mot de passe. GLPI vérifie le fichier, la clé, les dates et l'usage du
   certificat, puis affiche son nom, son émetteur et sa date de fin. La clé privée est chiffrée avec la
   clé de GLPI : elle n'est jamais réaffichée, ni exportée avec la configuration. Le mot de passe n'est
   pas enregistré. Les sauvegardes du plugin gardent la clé sous sa forme chiffrée.
3. Cliquez sur **Télécharger un PDF d'essai scellé** et ouvrez-le dans votre lecteur PDF.
4. Cochez **Sceller chaque PDF signé**.

**Ce que vaut ce scellement.** Il suit le profil PAdES de base, niveau **B-B** (norme ETSI EN 319 142-1),
ou **B-T** avec un horodatage. Il engage l'organisation : il ne remplace pas la signature de la personne
et n'est pas un cachet « qualifié » au sens du règlement eIDAS. Avec un certificat interne, un lecteur
PDF peut afficher « identité inconnue » tant que votre autorité n'y est pas déclarée ; les modifications
sont détectées quand même. Les niveaux de conservation longue (B-LT, B-LTA) ne sont pas faits.

**Horodatage (facultatif).** Indiquez l'adresse d'un service RFC 3161 : le vôtre ou celui d'un
fournisseur. Aucune adresse n'est proposée, et rien n'est appelé si le champ est vide. À chaque
signature, GLPI lui envoie une empreinte SHA-256, jamais le document ni un nom. GLPI contrôle la réponse
(empreinte, certificat, signature), mais pas que l'autorité est reconnue : c'est à vous de la choisir.
L'adresse suit les mêmes règles que les autres appels du plugin (adresses internes refusées sauf
autorisation). Les services qui demandent un identifiant ne sont pas pris en charge.

**En cas de problème.** La signature de la personne n'est jamais perdue. Si le scellement échoue, le PDF
signé est gardé sans scellement, et la fiche l'affiche en rouge avec la cause ; si seul l'horodatage
échoue, le PDF est scellé et la fiche dit « sans horodatage ». Ces PDF ne sont pas scellés après coup.
La page d'accueil des administrateurs du plugin signale les échecs récents et l'expiration prochaine du
certificat (30 jours avant, réglable). Un certificat périmé ne scelle plus.

Ne sont pas scellés : les papiers numérisés, les fiches de maintenance, les mouvements, les attestations
et les autres documents.

### Export en lot des documents signés

Pour remettre d'un coup les preuves d'une période (contrôle interne, litige, archivage annuel) :
**Parc > AssetSign > Pilotage du parc > Export des documents signés**. Choisissez la période, les types
de document et au besoin l'entité, la personne, le type de fiche, la signature (en ligne ou sur
papier) ou le matériel, puis **Exporter**. Vous pouvez aussi cocher des fiches dans la liste des
fiches et choisir l'action **Exporter les fiches signées (ZIP)**.

L'archive contient les fichiers signés, tels qu'ils sont enregistrés, et `index-des-preuves.csv` :
pour chaque document, sa référence, la personne, le matériel, la date et la méthode de signature,
l'empreinte SHA-256 enregistrée, celle du fichier placé dans l'archive et le résultat du contrôle
d'intégrité. Un fichier absent est signalé dans l'index.

Au-delà de 50 documents ou 50 Mo, l'archive est préparée en arrière-plan (tâche
`assetsignProofExport`) puis proposée sur la même page, à vous seul. Elle est supprimée après
7 jours (réglable : Configuration du plugin, onglet Compléments). L'archive contient des données
personnelles : conservez-la comme un document confidentiel.

### Licences logicielles et consommables

Une fiche de remise peut aussi citer des **licences logicielles** et des **consommables** déjà enregistrés dans GLPI. Activez-les dans Configuration > AssetSign > onglet **Compléments** (deux cases par entité, désactivées par défaut).

- **Remise** : dans la section « Licences logicielles et consommables » de la fiche (ou dans la fenêtre de confirmation), choisissez l'élément, la quantité pour un consommable, puis **Ajouter**. À l'envoi, GLPI affecte la licence à la personne et sort les consommables du stock. Une licence que la personne avait déjà n'est pas affectée une seconde fois.
- **Droits et stock** : il faut dans GLPI le droit de voir les licences ou les consommables pour les ajouter, et celui de les modifier pour que l'affectation se fasse. Sans ce droit, ou s'il n'y a plus assez de stock, l'élément reste sur la fiche et un badge dit « Non affecté ». Tant que la fiche n'est pas signée, une personne autorisée peut cliquer sur **Réessayer l'affectation dans GLPI** ; ensuite, faites-le depuis la licence ou le consommable.
- **Erreur** : retirer la ligne ou annuler la fiche avant la signature défait ce que cette fiche avait affecté. Une fiche expirée, ou remplacée parce que le matériel change de main, ne défait rien.
- **Restitution** : les licences de la dernière remise que la personne a toujours sont reprises ; vous pouvez en ajouter d'autres parmi les siennes. Cochez « Rendue » puis **Enregistrer les licences rendues** : elles sont libérées à la signature, pas avant. Si vous perdez entre-temps le droit de modifier les licences, elles ne sont pas libérées. Les consommables ne se restituent pas.
- **Départ d'une personne** : le dossier et son PDF citent les licences des fiches. Avec la case « Signaler un départ incomplet… » (onglet **Restitution**), le dossier et la liste des départs indiquent « Incomplet » tant qu'une licence reste affectée ; la signature du matériel n'est pas bloquée.

La **clé de licence** n'apparaît jamais, ni sur les documents, ni dans les e-mails, ni dans l'historique. Une passation directe d'une personne à une autre ne prend pas de licence ni de consommable.

### Restitution à distance : colis et suivi

Pour le matériel d'une personne en télétravail ou sur un autre site. Activez **Suivre le retour du matériel** dans Configuration > AssetSign > onglet **Restitution** (réglage par entité, désactivé par défaut), puis renseignez l'adresse de retour, les consignes d'emballage, les délais et le responsable du parc.

1. **Demander** : sur une fiche de restitution envoyée ou un dossier de départ, bloc « Retour du matériel », choisissez le mode (en main propre, par colis, dépôt sur site) et la date attendue. Pour un départ, un seul suivi vaut pour tout le dossier. Par colis, la personne reçoit un e-mail avec les consignes et l'adresse.
2. **Envoyer** : la personne ouvre « Mon matériel et mes documents », partie « Matériel à renvoyer », et indique le transporteur, le numéro de suivi et la date. Elle peut les corriger jusqu'à la réception. Un technicien peut aussi le faire pour elle.
3. **Recevoir et contrôler** : cliquez sur **Matériel reçu**, contrôlez chaque élément sur la fiche de restitution, puis cliquez sur **Terminer le contrôle**. C'est possible même si la personne a déjà signé ; le PDF signé ne change pas.
4. **Signer** : pour une fiche renvoyée par colis, le technicien qui a reçu le matériel signe en dernier, après le contrôle. Un dossier de départ n'a pas de signature du technicien : la réception et le contrôle y sont enregistrés avec leur date.

- **Relances** : la personne est relancée tant que le colis n'est pas envoyé, par défaut 2 et 7 jours après la date attendue. S'il n'est toujours pas reçu 14 jours après la date attendue (ou après l'envoi), le responsable du parc et le technicien sont prévenus une fois. Les messages partent avec l'action automatique `assetsignReminders` et se modifient dans Configuration > Notifications. Il n'y a pas de relance pour une remise en main propre ou un dépôt.
- **Lien de suivi** : indiquez l'adresse https de la page de suivi du transporteur, avec `{tracking}` à la place du numéro. Le plugin n'appelle aucun transporteur : il affiche seulement ce lien.
- **Retours en attente** (Parc > AssetSign > Attributions) : tous les retours pas encore contrôlés, le plus ancien d'abord.

### Signature à distance sans compte GLPI

Pour une personne qui n'a pas de compte GLPI (don, vente ou destruction à un bénéficiaire externe) ou qui
ne peut pas se connecter. **Désactivée par défaut**, par entité et par type de fiche : Configuration >
AssetSign > Signatures supplémentaires.

1. Sur la fiche, bloc **Signature à distance sans compte GLPI**, cliquez sur **Envoyer le lien**. Le lien
   part à l'adresse du contact de la fiche, ou à une adresse du compte GLPI : elle ne se saisit pas à la main.
   Vous ne voyez jamais le lien.
2. Appelez la personne à un numéro que vous connaissez, puis cliquez sur **Afficher un code à donner** et
   dictez-lui les 8 chiffres. Le code vaut 30 minutes et ne s'affiche qu'une fois.
3. La personne ouvre le lien, saisit le code, relit le PDF, coche la case d'acceptation et signe.

- **Un lien = une signature.** Il expire après 3 jours (réglable de 1 à 14) et cesse de fonctionner dès que
  la fiche est signée, annulée ou déléguée, dès que vous envoyez un nouveau lien, ou avec **Révoquer le lien**.
- **5 codes erronés bloquent le lien** : envoyez-en un nouveau. Trop d'échecs depuis une même adresse IP la
  bloquent 15 minutes.
- **Code par e-mail** (option) : la page propose de l'envoyer à la même adresse que le lien. C'est plus
  simple, mais cela prouve seulement l'accès à cette messagerie.
- **Preuve** : le PDF signé et la section « Preuve de signature » disent comment l'identité a été vérifiée.
  Le **Journal du lien** garde chaque action : envoi, code, document affiché, signature, refus.
- **À prévoir** : les notifications par e-mail actives et une adresse GLPI en `https://`. Derrière un
  serveur mandataire, GLPI doit recevoir l'adresse IP réelle des visiteurs, sinon ils partagent la même limite.
- La personne n'est pas connectée à GLPI et ne reçoit pas de copie du PDF signé : envoyez-la-lui si besoin.
  Les fiches d'un dossier de départ se signent toujours depuis le dossier.

### Prêts de matériel réservé

Les réservations restent celles de GLPI (Outils > Réservations). Le plugin les lit, sans jamais les modifier, pour faire signer une **fiche de prêt au retrait**. Activez-le dans Configuration > AssetSign > onglet **Remise** (case par entité, désactivée par défaut).

- **Au retrait** : ouvrez la réservation et cliquez sur **Préparer la fiche de prêt**, ou passez par Parc > AssetSign > Attributions > **Voir les prêts** (réservations en cours et des 7 prochains jours). Vérifiez le bénéficiaire, le matériel et la date de retour, puis **Envoyer pour signature**, ou **Compléter d'abord (brouillon)** pour ajouter des accessoires. Le matériel est affecté à la personne dans GLPI ; il faut le droit de le modifier.
- **Une réservation, une fiche** : le bouton mène ensuite à la fiche existante. Si cette fiche est annulée ou expire, une nouvelle peut être préparée.
- **Matériel pas encore rendu** : tant qu'il est affecté à quelqu'un d'autre, ou déjà en prêt, la page le dit et la fiche n'est pas créée.
- **Réservation modifiée ensuite** : la fiche ne change pas toute seule. Prolongée ou raccourcie : **Reprendre la date de la réservation** met la fiche à jour (le document déjà signé reste tel quel). Supprimée : le prêt continue avec la date de la fiche. Autre bénéficiaire ou autre matériel : annulez la fiche si elle n'est pas signée, sinon faites la restitution.
- **Au retour** : le jour prévu (ou quelques jours avant, délai réglable), un bouton **Préparer la restitution** apparaît sur la fiche et dans la liste des prêts. Rien n'est créé ni clôturé sans votre clic. Il faut aussi « Signature lors de la restitution » (onglet **Restitution**).

La page montre tous les prêts en cours, réservés ou non, et ceux **en retard**. Le rappel par e-mail et le ticket de retard sont ceux des prêts temporaires (onglet **Général**).

### Remettre du matériel à un arrivant sans compte

Pour préparer la fiche d'une personne qui arrive avant que son compte GLPI soit créé. À activer par entité dans Configuration > AssetSign, onglet **Général**, case **Préparer la fiche d'un arrivant avant la création de son compte GLPI** (désactivée par défaut).

1. **Préparer** : Parc > AssetSign > Attributions > **Nouvelle remise**, choisissez le matériel, puis **Arrivant sans compte**. Saisissez le prénom et le nom, et cliquez sur **Préparer la fiche**. Le matériel doit être libre.
2. **Attendre le compte** : la fiche porte la pastille **En attente de rattachement**, avec le nombre de jours écoulés. Un compteur en haut de la liste des fiches ouvre toutes ces fiches. Elle ne peut être ni envoyée ni signée, même sur papier.
3. **Rattacher** : une fois le compte créé, ouvrez la fiche. Les comptes au nom proche sont proposés, aucun n'est choisi d'avance ; vous pouvez aussi en chercher un autre. Vérifiez qu'il s'agit bien de la personne, cochez la confirmation et cliquez sur **Rattacher à ce compte**. Le matériel lui est attribué dans GLPI et le nom saisi est effacé.
4. **Envoyer** : relisez la fiche, puis envoyez-la pour signature comme les autres.

- **La personne n'arrive plus** : le bouton **Arrivée annulée** met la fiche à la corbeille et efface le nom saisi.
- **Deux personnes du même nom** : rien n'est jamais rattaché automatiquement, le choix vous revient. L'identifiant de chaque compte est affiché.
- **Compte absent de la liste** : il doit être actif, avoir commencé sa période de validité et avoir un profil dans l'entité de la fiche.

### Refacturer l'usage du matériel aux services

Parc > AssetSign > Attributions > **Refacturation** compte les jours pendant lesquels chaque matériel a été utilisé, service par service, d'après les fiches signées. Il faut le droit de lire les attributions, et seules vos entités sont comptées.

1. Choisissez la période (le mois précédent est proposé) et, si besoin, une entité, puis cliquez sur **Calculer**.
2. Regardez les lignes **À vérifier** : le matériel n'est plus affecté à la personne dans GLPI, mais aucune restitution n'est signée. Il continue donc de compter.
3. **Exporter les totaux** ou **Exporter le détail** (CSV) : même calcul qu'à l'écran. Appliquez vos tarifs dans le fichier ; le plugin n'en connaît aucun.

Comment les jours sont comptés :

- **Remise et retour** : le jour de remise compte, le jour de retour ne compte pas. Remis le 5 et rendu le 8 : 3 jours.
- **Remise en cours** : elle compte jusqu'à la fin de la période, ou jusqu'à aujourd'hui compris si la période n'est pas terminée.
- **Service** : le groupe par défaut de la personne, sinon son groupe quand il est unique. Sinon, les jours vont dans **Sans service**, sans être répartis. Si l'entité lit le service dans un champ du compte (voir « Imputer le matériel au budget du service »), c'est le service noté sur la fiche à la signature qui compte.
- **Changement de service** : les jours sont partagés d'après l'historique de la fiche utilisateur ; le jour du changement compte pour le nouveau service. Si cet historique a été purgé, tout est compté au service actuel.

Le nom des bénéficiaires n'apparaît que si vous cochez **Ajouter le nom du bénéficiaire**. Chaque export est noté dans les journaux de GLPI (Administration > Journaux).

### Comparer le matériel à une dotation prévue

Un **profil de dotation** dit quel matériel une personne ou un lieu doit avoir : un portable et un téléphone pour un directeur, un écran et un point d'accès pour une salle de réunion. AssetSign compare ensuite avec le matériel de GLPI. Tant qu'aucun profil n'existe, rien ne s'affiche.

![Page Dotations : personnes comparées à leur profil](docs/screenshots/dotations.png)

1. **Créer le profil** : Configuration > Intitulés > AssetSign > **Profils de dotation**. Choisissez l'entité, « Utilisateur » ou « Lieu », puis ajoutez une ligne par matériel attendu : le type (« tous les types » d'ordinateur, ou « Portable » seulement) et la quantité. Les actifs personnalisés de GLPI sont proposés aussi. Un profil sans ligne signifie : aucun matériel attendu.
2. **Le choisir** : onglet **Dotation** de la fiche d'un utilisateur ou d'un lieu. Pour plusieurs à la fois, cochez-les dans la liste des utilisateurs ou des lieux, puis Actions > **Modifier** > **Profil de dotation** ; « Aucun » retire le profil. La liste des profils indique ce que chacun décrit, s'il est actif, et ouvre d'un clic les utilisateurs ou les lieux qui l'ont.
3. **Suivre** : Parc > AssetSign > **Dotations**. Pour chaque profil, combien sont conformes, à combien il manque du matériel, combien en ont trop. Cliquez sur un nombre pour voir la liste, filtrez par nom, profil, regroupement (ceux qu'il contient compris, si l'option est activée), résultat ou groupe, puis exportez en CSV. Le « ? » à côté de « Profils de dotation » explique comment le résultat est calculé.
4. **Corriger** : **Attribuer** ouvre « Nouvelle remise » pour cette personne, avec le matériel en stock parmi ce qui manque. Rien n'est attribué automatiquement.

Chaque personne qui a un profil le voit dans « Mon matériel », à côté du nombre de matériels, avec une icône : conforme, conforme avec exception ou non conforme.

#### Savoir qui partage un bureau

1. Dans un profil de dotation qui décrit un **lieu**, remplissez **Nombre de personnes prévu dans ce lieu** : 1 pour un bureau individuel, 2 pour un bureau partagé, 0 pour une réserve. Vide : pas de contrôle.
2. Ouvrez Parc > AssetSign > **Dotations** > **Lieux**. La colonne **Personnes** liste celles dont c'est le lieu dans GLPI et donne l'écart : « 1 personne de trop », « 2 places libres » ou « Nombre prévu ». L'onglet **Dotation** du lieu et l'export CSV disent la même chose.

Cet écart ne rend pas un lieu « non conforme » : le résultat ne parle que du matériel. Une personne que vous ne pouvez pas voir dans GLPI est comptée sans être nommée.

#### Accorder une dérogation

Une exception est admise pour un temps, par exemple en attendant une livraison ? Une **dérogation** rend la personne ou le lieu « Conforme (avec exception) », en vert, jusqu'à une date limite.

1. **Accorder** : page **Dotations**, bouton **Dérogation** de la ligne, ou onglet **Dotation** de la fiche. Écrivez le justificatif et la durée en jours. Le bouton n'apparaît que pour une personne ou un lieu non conforme.
2. **Suivre** : la date limite et le justificatif sont visibles dans la liste, dans la fiche et dans l'export CSV. Ce qui manque et ce qui est en trop restent affichés. Le filtre « Conforme (avec exception) » donne toutes les dérogations en cours. Dans « Mon matériel », la personne voit le résultat et la date limite, pas le justificatif.
3. **Fin** : à la date limite, le résultat réel revient sans action. Pour arrêter avant, ouvrez la dérogation puis **Retirer cette dérogation avant sa date limite**, avec une raison. L'historique garde qui a accordé ou retiré, quand et pourquoi.

![Dérogation accordée à une personne](docs/screenshots/derogation.png)

- **Durée maximale** : dans le profil de dotation, **Durée maximale d'une dérogation (jours)**. 90 par défaut, 0 pour interdire les dérogations, 1825 au plus. Un changement ne touche pas les dérogations déjà accordées.
- **Droit** : « Dotation - Dérogation », case « Créer » (Administration > Profils > onglet AssetSign). Il permet d'accorder et de retirer ; il faut aussi pouvoir lire les attributions et la personne ou le lieu. À l'installation, seuls les profils administrateurs l'ont ; à la mise à jour, aussi ceux qui modifient la configuration du plugin.
- **Changement de profil** : une dérogation vaut pour un seul profil de dotation. Changer ou supprimer ce profil la termine ; elle ne revient pas si vous remettez l'ancien.
- **Taux de conformité** : il compte les exceptions en cours ; leur nombre a sa propre colonne.

Ce qui compte :

- **Pour une personne** : le matériel dont elle est l'utilisateur dans GLPI (champ « Utilisateur »), prêts compris.
- **Pour un lieu** : le matériel placé exactement dans ce lieu et sans utilisateur. Une case du profil permet de compter aussi celui qui a un utilisateur.
- **Personnes d'un lieu** : les comptes actifs dont ce lieu est choisi dans leur fiche GLPI (pas ceux d'un sous-lieu). Voir « Savoir qui partage un bureau ».
- **Ne comptent pas** : la corbeille, les gabarits et les statuts réglés comme sortis du parc. Un matériel en réparation compte.
- **Jamais deux fois** : un matériel répond d'abord à la ligne de son type précis, puis à celle de « tous les types ». Le reste est « en trop », pour les types attendus par le profil et ceux qu'AssetSign gère dans l'entité du matériel.
- **Sans profil** : compté à part, jamais « non conforme ».

Droits : la page demande la lecture des attributions et des utilisateurs (ou des lieux) ; choisir un profil demande leur modification. Un matériel que vous ne pouvez pas voir dans GLPI est compté sans être nommé, et la ligne le signale. Le choix du profil est noté dans l'historique de la fiche ; il disparaît avec le compte ou le lieu et ne contient aucun nom.

### Regrouper les lieux et les personnes par direction ou par service

Un **regroupement** réunit des lieux et des personnes sous une direction, un service ou un projet, à plusieurs niveaux : « Informatique », puis « Projets » et « Opérations » à l'intérieur. AssetSign compte ensuite ce que chacun a : lieux, personnes, matériels et valeur. Option par entité, désactivée par défaut : Configuration > Plugins > AssetSign > Général > **Regrouper les lieux et les personnes par direction ou par service**.

![Page Regroupements : lieux, personnes, matériels et valeur](docs/screenshots/regroupements.png)

1. **Créer les regroupements** : Configuration > Intitulés > AssetSign > **Regroupements**. Donnez un nom, un regroupement parent si besoin, un **responsable** et une **couleur** pour les plans (facultatifs). Cochez « Sous-entités » pour qu'il serve aussi dans les entités filles.
2. **Les choisir** : champ **Regroupement** de la fiche d'un lieu ou d'un utilisateur, puis **Sauvegarder**. Pour plusieurs à la fois, cochez-les dans la liste, puis Actions > **Modifier** > **Regroupement** ; « Aucun » le retire. Un lieu ou une personne n'a qu'un seul regroupement.
3. **Suivre** : Parc > AssetSign > **Regroupements**. Cliquez sur un nombre pour voir la liste, sur un nom pour le détail par type de matériel. Filtrez par entité ou par type, puis exportez en CSV.

**Un lieu sans choix prend le regroupement du lieu qui le contient.** Il suffit donc de régler un bâtiment ou un étage, sans passer par chaque bureau. La fiche du lieu dit d'où vient son regroupement ; un choix fait sur un bureau passe devant celui du bâtiment. Une personne n'hérite de rien : ni de son lieu, ni de son responsable.

Ce qui compte :

- **Un matériel compte une seule fois** : dans le regroupement de son utilisateur, à défaut dans celui de son lieu. La liste indique laquelle des deux raisons s'applique.
- **Deux nombres** : celui du regroupement seul et, s'il en contient d'autres, celui « avec les enfants ».
- **Sans regroupement** : une ligne à part, pour voir ce qui reste à classer.
- **Personnes** : les comptes actifs. Le matériel d'un compte désactivé reste compté dans son regroupement.
- **Matériels** : les mêmes que dans « Quantités et stock », donc sans la corbeille, les gabarits ni le matériel sorti du parc.
- **Valeur** : le prix d'achat de l'onglet **Gestion** du matériel, additionné par devise. Un matériel sans prix est signalé à part, jamais compté à zéro. La valeur résiduelle s'ajoute si une entité l'utilise.

Quand quelque chose change :

- **Supprimer un regroupement** : ses regroupements enfants remontent d'un niveau, et ses lieux et ses personnes n'en ont plus. Pour **fusionner**, GLPI propose à la suppression de le remplacer par un autre : tout y est alors déplacé.
- **Supprimer définitivement un lieu ou une personne** retire son choix. Si la personne était responsable d'un regroupement, celui-ci reste, sans responsable.
- **Transférer un matériel** dans une autre entité : il suit toujours son utilisateur, à défaut son lieu. GLPI recrée le lieu dans l'autre entité : choisissez-y son regroupement.

Droits : la page demande la lecture des attributions. Les lieux, les personnes, les matériels et les valeurs ne sont comptés que si vous pouvez les lire dans GLPI (onglet Gestion pour les valeurs) : deux personnes peuvent donc voir des nombres différents. Choisir un regroupement demande la modification du lieu ou de l'utilisateur, et le choix est noté dans son historique.

### Suivre les badges d'accès

Un badge se remet et se rend contre signature, comme un ordinateur. AssetSign note en plus ce que le badge ouvre, et rappelle de retirer ces accès quand il le faut. Option par entité, désactivée par défaut : Configuration > Plugins > AssetSign > Général > **Suivre les badges d'accès**.

**AssetSign n'envoie rien à votre système de contrôle d'accès** : vous y faites le changement, puis vous le confirmez dans GLPI.

![Accès d'un badge, dans l'onglet Attributions](docs/screenshots/badge-acces.png)

1. **Choisir le type d'actif** : prenez l'actif personnalisé qui représente vos badges, ou cliquez sur **Créer le type « Badge d'accès »**. Ce bouton crée le type dans GLPI et active le suivi. Seul votre profil a alors des droits sur les badges : donnez-les aux autres profils avec **Droits et champs de ce type**.
2. **Créer les profils d'accès** : Configuration > Intitulés > **Profils d'accès**, par exemple « Zone technique » ou « Bureaux 2e étage ».
3. **Créer les badges** dans le menu Parc. Mettez le numéro dans « Numéro de série », pas dans le nom.
4. **Donner les accès** : fiche du badge, onglet **Attributions**, bloc **Accès du badge**. La date de fin est facultative. Les accès figurent sur la fiche de remise et sur le PDF signé.

Quand retirer les accès :

- **Départ d'une personne** : le dossier de départ liste ses badges et leurs accès. Une fois les accès retirés, cochez **Accès retirés dans le système de contrôle d'accès**, puis **Confirmer** : votre nom et la date sont gardés. Vous pouvez le faire avant le retour du badge.
- **Perte ou vol** : **Déclarer perdu** ou **Déclarer volé** sur le badge. Une perte ou un vol signalé par la personne dans « Mon matériel » le déclare aussi.
- **Date de fin passée** : seuls les accès dépassés sont à retirer.

**Badges à désactiver** : Parc > AssetSign > Attributions > **Gestion des départs**, bouton **Badges à désactiver**. La liste réunit les badges perdus ou volés, manquants au retour, rendus sans confirmation, d'une personne partie ou avec un accès dépassé. **Exporter en CSV** donne le fichier à remettre à l'équipe du contrôle d'accès.

![Badges à désactiver](docs/screenshots/badges-a-desactiver.png)

Bon à savoir :

- **Confirmation cochée par erreur** : **Annuler cette confirmation**, dans l'onglet du badge, tant qu'il n'a pas été remis à quelqu'un d'autre.
- **Badge remis à une autre personne** : une confirmation d'avant ne compte plus, il faudra confirmer de nouveau au retour suivant.
- **Fiche déjà signée** : ses accès ne changent plus, même si vous modifiez le badge.
- **Badge supprimé définitivement** : ses accès et ses confirmations sont supprimés aussi. La corbeille les garde.
- **Zones et sécurité des locaux** : elles se gèrent dans GRC Manager, pas ici.

Droits : modifier les accès, déclarer une perte ou confirmer un retrait demande la modification des attributions et du badge. Chacun ne voit dans la liste que les badges qu'il peut ouvrir dans GLPI. Le numéro du badge s'affiche en entier pour les personnes qui peuvent lire le badge et pour celle qui le détient ; ailleurs (tickets, messages), seuls ses trois derniers caractères apparaissent.

### Placer le matériel sur le plan des locaux

L'onglet **Plan** d'un lieu montre où se trouve le matériel : déposez l'image de l'étage, puis placez-y les ordinateurs, imprimantes et bornes de ce lieu et des lieux qu'il contient. Option par entité, désactivée par défaut : Configuration > Plugins > AssetSign > Général > **Placer le matériel sur le plan des locaux**. Vous y choisissez aussi les types de matériel affichés.

![Plan d'un étage : matériel placé et tickets ouverts](docs/screenshots/plan-lieu.png)

1. **Déposer le plan** : ouvrez le lieu (Configuration > Intitulés > Lieux), onglet **Plan**, choisissez l'image puis **Déposer le plan**. Préférez un plan par étage.
2. **Placer le matériel** : activez **Modifier les positions**, puis faites glisser un matériel de la liste « À placer » sur le plan. La position est enregistrée aussitôt.
3. **Sans souris** : choisissez le matériel dans la liste, saisissez sa position en % depuis la gauche et depuis le haut, puis **Placer ici**. Un repère sélectionné se déplace aussi avec les flèches du clavier.
4. **Chercher** : tapez le nom d'une personne ou d'un matériel ; les repères trouvés sont mis en avant.
5. **Depuis la fiche du matériel** : le lien **Situer sur le plan** ouvre le plan sur son repère. S'il n'est pas encore placé, le lien devient **Placer sur le plan**.

Un matériel qui a un ticket ouvert porte un repère orange, avec une icône et le nombre de tickets.

Bon à savoir :

- **Formats** : PNG et JPEG ; WebP seulement si le PHP du serveur sait le lire (la page indique les formats acceptés). 10 Mo et 24 millions de pixels au plus, ou moins si le serveur limite davantage les envois.
- **SVG et PDF refusés** : un fichier SVG peut contenir du code qui s'exécuterait dans GLPI. Exportez le plan en PNG depuis votre logiciel de dessin.
- **Remplacer le plan** garde les positions. Si la nouvelle image est cadrée autrement, un message vous demande de les vérifier.
- **Matériel déplacé** dans un autre lieu ou mis à la corbeille : son repère disparaît. Il revient à la même place si le matériel revient dans le lieu. Une suppression définitive efface la position.
- **Plan d'un étage, matériel dans un bureau** : si le bureau n'a pas de plan, c'est celui de l'étage qui est utilisé.

#### Montrer où se trouve un bureau ou un secteur

Déposez le plan sur l'étage : les secteurs et les bureaux qu'il contient l'affichent dans leur onglet **Plan**, quel que soit le nombre de niveaux. Un encadré indique de quel lieu vient le plan. Un plan déposé sur le bureau lui-même passe devant ; si vous le supprimez, celui de l'étage revient.

![Contours des bureaux sur le plan d'un étage](docs/screenshots/plan-contours.png)

1. Ouvrez le bureau, onglet **Plan**, puis **Dessiner le contour de ce lieu**.
2. Cliquez ou touchez chaque angle du bureau sur le plan, puis faites glisser les points pour les ajuster. **Partir d'un rectangle** va plus vite pour une pièce simple.
3. **Enregistrer le contour**. **Modifier** et **Effacer** restent disponibles ensuite, aussi depuis la liste « Lieux du plan ».

**Tous les bureaux d'un étage à la suite** : sur la fiche de l'étage, onglet **Plan**, ouvrez **Lieux à dessiner**. Les lieux sans contour viennent d'abord, à tous les niveaux ; la recherche réduit la liste. Choisissez un lieu, tracez-le, puis **Enregistrer et dessiner le suivant**. La liste ne propose que les lieux que vous pouvez modifier.

![Liste « Lieux à dessiner » sur la fiche de l'étage](docs/screenshots/plan-lieux-a-dessiner.png)

Au clavier : **Ajouter un point**, flèches pour le déplacer (Maj : plus vite), Suppr pour le retirer, Échap pour abandonner.

- **Cliquer sur un contour** ouvre la fiche du lieu. **Afficher le nom des lieux** écrit le nom dans chaque contour ; ce choix est gardé dans votre navigateur.
- **Matériel** : la fiche d'un bureau ne montre que le matériel de ce bureau, au même endroit que sur le plan de l'étage. Le plan complet est sur la fiche de l'étage.
- **Plan remplacé** : les contours sont gardés, vérifiez-les. **Bureau déplacé** hors de l'étage : son contour disparaît du plan, et revient avec lui.

Droits : dessiner un contour demande les mêmes droits que déposer un plan sur ce lieu. Chacun ne voit que les lieux auxquels il a accès dans GLPI.

#### Voir les dotations et les regroupements sur le plan

![Plan d'un étage : lieux non conformes, sans dotation, et couleurs des regroupements](docs/screenshots/plan-dotation-regroupements.png)

Sur la fiche du lieu qui porte le plan, onglet **Plan**, ouvrez **Affichage de ce plan**. Trois options, désactivées par défaut, se règlent plan par plan et valent pour tous ceux qui l'ouvrent :

- **Signaler les lieux dont la dotation n'est pas conforme** : une icône rouge dans le contour du lieu, placée à côté de son nom. Le résultat est celui de la page **Dotations** ; un lieu couvert par une dérogation n'est pas signalé.
- **Mettre en évidence les lieux sans dotation définie** : surbrillance, trait en tirets et icône « ? ». Un profil désactivé compte comme une absence de dotation, la liste le précise.
- **Colorer les lieux selon leur regroupement** : chaque contour prend la couleur de son regroupement, en transparence. La couleur se choisit dans la fiche du regroupement (Configuration > Intitulés > AssetSign > **Regroupements**, champ **Couleur sur les plans**). Un bureau suit le regroupement de son étage ou de son bâtiment.

Une option grisée indique ce qu'il faut faire avant : créer un profil de dotation de lieu, ou activer les regroupements.

- **Légende** : au-dessus du plan, avec le nombre de lieux dessinés de chaque sorte. Un regroupement sans couleur garde le bleu des autres contours ; un lien permet de lui en choisir une.
- **Sans souris, ou sans distinguer les couleurs** : la liste « Lieux du plan » écrit la même chose pour chaque lieu, avec un lien vers sa dotation. Un lecteur d'écran l'annonce aussi sur le contour.
- **Secteur qui contient des bureaux dessinés** : sa couleur reste pâle, pour ne pas se mélanger à celles des bureaux.
- **Impression** : les couleurs, les icônes et la légende sont gardées.

Droits : choisir l'affichage demande les mêmes droits que déposer le plan. Chacun ne voit que les lieux, les profils et les regroupements auxquels il a accès.

#### Localiser un matériel ou le bureau d'une personne

Un bouton ouvre le plan sur le bon bureau, dès que ce lieu a un contour sur un plan :

- **Fiche d'un matériel**, onglet AssetSign : **Localiser le matériel** (lieu du matériel) et **Localiser le bureau de la personne** (champ « Lieu » de la fiche de son utilisateur).
- **Fiche d'un utilisateur**, onglet AssetSign : **Localiser le bureau de la personne**.
- **« Mon équipe »**, en libre-service : **Localiser**, à gauche de « Matériel et documents ».

![Bureau recherché, mis en évidence sur le plan](docs/screenshots/plan-localiser.png)

Le lieu recherché a un contour épais et une épingle avec son nom, placée à côté du matériel ; il est aussi signalé « Lieu recherché » dans la liste des lieux.

**Pas de bouton ?** Vérifiez que le champ « Lieu » est rempli, que le contour de ce lieu est dessiné, et que vous avez accès à ce lieu, à celui du plan et, pour une personne, à sa fiche.

**Ce que voit un responsable** : l'image du plan, le nom et le contour du bureau de la personne, rien d'autre. Le matériel et les autres lieux ne sont pas envoyés. Il n'a besoin d'aucun droit sur les lieux, et la règle de « Mon équipe » est vérifiée à chaque affichage, image comprise. Ce qui est écrit sur l'image elle-même reste visible : déposez un plan sans nom de personne.

Droits : voir le plan demande la lecture des attributions et du lieu ; déposer, remplacer ou supprimer le plan demande la modification des deux ; placer un matériel demande la modification des attributions et de ce matériel. Chacun ne voit que le matériel et les tickets qu'il peut ouvrir dans GLPI : deux personnes peuvent donc voir des repères différents. L'image est aussi un document de GLPI, soumis aux droits des documents.

### Faire confirmer son bureau à chaque personne

Une campagne « Confirmation du bureau d'appartenance » demande à chaque personne si le lieu de sa fiche GLPI est bien son bureau. Elle est proposée quand l'option « Placer le matériel sur le plan des locaux » est active. Aucune signature n'est demandée.

![Une personne vérifie son bureau, entouré sur le plan de l'étage](docs/screenshots/campagne-bureau.png)

1. **Lancer** : Parc > AssetSign > Attributions > Campagnes d'attestation, « Nouvelle campagne », type « Confirmation du bureau d'appartenance ». Choisissez l'entité, les groupes ou profils et la date limite. Tous les comptes actifs du périmètre reçoivent la demande, même sans matériel.
2. **Répondre** : la personne ouvre le lien reçu, ou « Mes documents à signer ». Elle voit le nom complet de son lieu et, si son contour est dessiné, son seul bureau entouré sur le plan, sans matériel ni nom d'autres personnes. Elle clique sur **C'est bien mon bureau**, ou sur **Ce n'est pas mon bureau** pour choisir le bon ou le décrire.
3. **Corriger** : la fiche GLPI ne change pas toute seule. Dans le suivi de la campagne, **Appliquer à la fiche GLPI** enregistre le bureau proposé ; il faut le droit de modifier la fiche de la personne. Un bureau seulement décrit se corrige à la main dans la fiche.

Le suivi et l'export CSV indiquent, pour chaque personne :

- **Confirmé**, **À corriger**, **Corrigé** ou **Sans réponse** ;
- **Sans contour sur le plan** : la personne peut répondre d'après le nom du lieu ; le dessin reste à faire. Une fiche sans lieu est signalée aussi, et la personne est invitée à proposer son bureau ;
- **Lieu changé depuis la réponse** : le lieu de la fiche n'est plus celui que la personne avait vu.

Relances, clôture, ajout ou retrait de personnes et synchronisation fonctionnent comme pour les autres campagnes. Une réponse enregistrée n'est pas une preuve signée : elle ne figure pas dans l'export des preuves.

**Annuaire (LDAP)** : si GLPI reprend le lieu des personnes depuis l'annuaire, corrigez-le aussi dans l'annuaire. Sinon la prochaine synchronisation remet l'ancien lieu, et le suivi repasse à « À corriger ».

### Imputer le matériel au budget du service

À la remise signée, le budget de l'onglet **Gestion** du matériel devient celui du service de la personne. À la restitution signée, il revient au budget de stock. Option par entité, désactivée par défaut : Configuration > Plugins > AssetSign > Général > **Régler les budgets**.

1. Cochez **Mettre à jour le budget du matériel à la signature** et choisissez **où lire le service** : le groupe GLPI de la personne, ou un champ de son compte (catégorie, titre, matricule). Ce champ est en général rempli par l'annuaire. Évitez un champ qui contient un numéro propre à chaque personne.
2. Choisissez le **budget de stock**. Sans budget de stock, le budget du matériel rendu ne change pas.
3. Ajoutez une ligne par service avec son budget. Plusieurs services peuvent mener au même budget.

Vous ne voyez que les budgets et les services que votre profil permet de lire. Une entité sans réglages propres reprend ceux de son entité parente. Ces réglages ne font pas partie de l'export de configuration.

- **Ce que montre la fiche** : le bloc **Budget du service** donne le service, puis, pour chaque matériel, le budget et le résultat. Le service est gardé sur la fiche à la signature : un changement de service ensuite n'y touche pas.
- **Qui doit avoir le droit** : la personne qui envoie la fiche doit pouvoir modifier le matériel et sa gestion financière. Le droit est vérifié à l'envoi, matériel par matériel. La personne qui signe n'en a pas besoin. Pour une fiche signée sur papier sans envoi, c'est la personne qui joint le document signé.
- **Fiche envoyée automatiquement** (tâche planifiée, inventaire) : personne n'a envoyé la fiche, donc aucun budget n'est modifié. La fiche le dit.
- **Service inconnu ou sans budget** : rien n'est modifié ni bloqué, la fiche se signe normalement.
- **Élément déclaré manquant** : son budget ne change pas.
- **Retour par colis ou dépôt** : le budget change après le contrôle du retour.
- **Passation** : le matériel passe au budget du nouveau détenteur après les deux signatures, sans passer par le stock.
- **Fiche annulée ou refusée** : aucun budget ne change.
- **Historique** : l'historique du matériel indique l'ancien et le nouveau budget, le numéro de la fiche et la personne qui l'a envoyée.

### Faire approuver une sortie du parc

Pour qu'un responsable donne son accord avant un don, une vente, une destruction ou une réforme. À activer par entité dans Configuration > AssetSign > **Sortie du parc**, onglet **Approbation** (désactivé par défaut) : cochez les sorties concernées, puis choisissez la personne ou le groupe qui approuve. L'approbateur doit avoir le droit de valider les demandes dans son profil GLPI.

1. **Proposer** : sur le matériel, onglet **Attributions**, bloc « Sortie du parc à faire approuver », choisissez la sortie, indiquez le motif, puis cliquez sur **Proposer la sortie**. GLPI crée un ticket, y rattache le matériel et demande sa validation. Votre profil doit permettre de créer un ticket et d'en demander la validation.
2. **Répondre** : l'approbateur reçoit la notification de validation de GLPI et répond dans le ticket. Un refus demande un motif. La personne qui a proposé la sortie ne peut pas y répondre, même si elle fait partie du groupe.
3. **Créer la fiche** : après l'accord, le bouton « Créer une fiche de… » apparaît sur le matériel. Un accord sert à une seule fiche ; si elle est annulée ou expire, il peut resservir. La fiche est rattachée au ticket.

- **Changement de statut** : si un statut du matériel crée d'habitude la fiche, rien n'est créé tant que la sortie n'est pas approuvée ; un message l'indique.
- **Réforme** : elle n'a pas de fiche. La date de réforme de l'onglet Gestion n'est posée par le plugin qu'après l'accord, par le statut du matériel ou par le bouton **Enregistrer la date de réforme**.
- **Historique** : la demande, la réponse et la sortie sont dans l'historique du matériel et du ticket, et dans Parc > AssetSign > Sortie et saisie > **Demandes de sortie**.
- Supprimer le ticket ou sa validation ferme la demande : il faut en proposer une nouvelle.

### Quantités et stock

Parc > AssetSign > Pilotage du parc > **Quantités et stock**. Le tableau compte vos matériels par
type et par lieu (ou par entité, et par modèle si vous le cochez) : en stock, attribués, en prêt,
prêts en retard, en réparation, autres. Chaque matériel n'est compté que dans une colonne, sauf les
prêts en retard, déjà compris dans les prêts. **Cliquez sur un nombre** pour voir les matériels
concernés ; **Exporter (CSV)** enregistre le tableau. Plus bas, les accessoires du catalogue
d'AssetSign : remis, rendus et non rendus.

Pour être prévenu avant la rupture : Configuration du plugin, onglet **Compléments**, rubrique
**Quantités et stock bas**. Choisissez un type et la quantité à partir de laquelle prévenir, puis les
personnes ou groupes à prévenir. Le stock compté est celui de l'entité et de toutes ses
sous-entités. La tâche planifiée `assetsignStockAlerts` vérifie chaque jour et envoie un seul e-mail
par baisse (les notifications de GLPI doivent être activées). Les types au seuil bas s'affichent en
haut de la page, avec **Préparer un ticket** : le ticket de réapprovisionnement est prérempli, il
n'est créé que si vous l'enregistrez.

### Renouvellement du parc

**Parc > AssetSign > Pilotage du parc > Renouvellement du parc** liste les matériels dont l'amortissement se
termine dans la période choisie, avec le budget par année et un export CSV de toute la liste.

![Choix des matériels du renouvellement](docs/screenshots/renouvellement-parc.png)

Pour ouvrir un ticket de changement :

1. Filtrez la liste (nom, numéro de série, utilisateur, type, année). « Masquer les matériels déjà dans un
   changement en cours » évite de prendre deux fois le même.
2. Cochez les matériels. Le choix suit d'une page et d'un filtre à l'autre ; les noms cochés restent affichés en
   haut de la liste et se retirent d'un clic.
3. Cliquez sur « Créer le changement avec les matériels cochés ». Chaque matériel est rattaché au changement.

**Maximum par changement** : 10 par défaut, de 1 à 100 (Configuration > Plugins > AssetSign > onglet Général,
« Nombre maximal de matériels par ticket de changement »), par entité. Au-delà, la création est refusée avec une
explication et le choix est rendu. GLPI rattache les matériels un par un : un nombre élevé rallonge la création.

**Changement mensuel** (facultatif, même onglet) : il prend les fins d'amortissement les plus anciennes, dans la
limite du même maximum, sans les matériels d'un changement en cours. Le texte du changement dit combien d'autres
matériels restent à renouveler.

### Inventaire physique par scan des étiquettes QR

Parc > AssetSign > Pilotage du parc > **Inventaires physiques**. Créez une campagne pour un lieu
(une salle, un étage ; ses sous-lieux sont inclus si la case est cochée), puis ouvrez-la sur le
téléphone ou la tablette : **Démarrer la caméra** et visez les étiquettes QR imprimées par le plugin.
Chaque matériel reconnu s'ajoute aussitôt à la liste ; un matériel sans étiquette se saisit à la
main (numéro de série, numéro d'inventaire ou nom). La caméra exige une connexion HTTPS ; le
décodage se fait dans le navigateur, rien n'est envoyé ailleurs qu'à GLPI.

Avant de scanner, indiquez le **lieu où vous vous trouvez** : la liste propose le lieu de la campagne
et, si elle les inclut, ses sous-lieux. Il est enregistré avec chaque scan (caméra comprise) et reste
choisi jusqu'à ce que vous le changiez. Un matériel que GLPI range ailleurs que dans ce lieu ou ses
sous-lieux est classé *À un autre emplacement*, même s'il reste dans le périmètre de la campagne.
Si vous gardez le lieu de la campagne, tout son périmètre convient.

Le **rapport de rapprochement** classe chaque matériel : *Trouvé* (scanné, rangé dans ce lieu dans
GLPI), *À un autre emplacement* (scanné ici, mais GLPI le place ailleurs), *Absent* (attendu dans
ce lieu, pas scanné), *En trop* (code qui ne correspond à aucun matériel de vos entités). L'export
CSV sert de preuve d'inventaire ; **Clôturer la campagne** fige le rapport. Le plugin ne corrige
jamais le parc : corrigez les écarts depuis la fiche du matériel. Seule la date du dernier inventaire
physique du matériel scanné peut être posée, si l'entité l'a choisi (désactivé par défaut). Seul le
matériel de vos entités est pris en compte.

- **Filtrer le rapport** : un filtre par colonne (résultat, matériel, numéro de série, emplacement
  dans GLPI, lieu du scan, scan), sans tenir compte des accents ni des majuscules. Les filtres
  restent en place pendant les scans. L'export CSV contient toujours toutes les lignes.
- **Supprimer une ligne** (erreur de saisie) : la corbeille au bout de la ligne, avec confirmation,
  tant que la campagne est ouverte et avec le droit de modification. Un matériel attendu redevient
  *Absent* et peut être scanné de nouveau. La ligne reste visible sous le rapport, dans « Lignes
  supprimées du rapport », avec le nom de la personne et la date. Un matériel *Absent* n'a pas de
  corbeille : il n'a pas été scanné.
- **Renommer une campagne** : bouton « Renommer » à côté de son nom, campagne ouverte ou clôturée. Les scans et
  le rapport ne changent pas.
- **Supprimer une campagne** (un essai, par exemple) : « Supprimer cette campagne », en bas de sa page. Si elle est
  clôturée ou contient des scans, la page dit ce qui disparaît, propose l'export CSV et demande de cocher une case.
  La suppression est définitive et inscrite dans les journaux de GLPI ; les fiches du matériel ne changent pas.
- **Droits** : ligne « Inventaires physiques » (Administration > Profils > onglet AssetSign). « Lecture » pour
  consulter et exporter ; « Mettre à jour » pour créer, renommer, scanner et clôturer ; « Supprimer définitivement » pour
  supprimer une campagne. À la mise à jour, chaque profil garde la lecture et la modification qu'il avait par les
  droits des attributions ; seuls les profils administrateurs et ceux qui modifient la configuration du plugin
  reçoivent la suppression. Les autres l'obtiennent si un administrateur la coche.

### Calendrier des échéances

Parc > AssetSign > Pilotage du parc > **Échéances**. Une vue du mois qui regroupe ce que le plugin
sait déjà dater, pour vos entités :

- les **retours de prêt** prévus (prêts pas encore rendus) ;
- les **liens de signature qui expirent** (fiches encore en attente de signature) ;
- les **dates limites des campagnes d'attestation** encore ouvertes, avec le nombre de réponses
  attendues ;
- les **départs** ouverts, à leur date de départ ;
- les **fins de compte** d'une personne qui détient encore du matériel géré sans départ préparé
  (les mêmes personnes que « Matériel à récupérer », dans la gestion des départs) ;
- les **fins de garantie** renseignées dans la gestion financière du matériel géré (début de
  garantie plus sa durée), hors matériel retiré du parc.

La grille montre chaque échéance sous forme de pastille de couleur avec son icône ; la liste en
dessous donne la date, le type, la personne, le technicien et le détail, et chaque intitulé ouvre la
fiche concernée (fiche, campagne, départ, compte de la personne, onglet Gestion du matériel). Une
échéance passée d'une chose encore à faire (prêt non rendu, campagne ou départ toujours ouverts)
est marquée **En retard**. Les boutons **Mois précédent**, **Mois en cours** et **Mois suivant**
changent de mois ; les filtres **Entité** (quand plusieurs entités sont actives), **Technicien**
(technicien de la fiche, du départ ou du matériel, lanceur de la campagne) et **Types d'échéance**
restent appliqués d'un mois à l'autre. Une journée chargée montre ses quatre premières échéances et
renvoie à la liste pour les autres. Rien n'est modifié depuis cette page.

Les mêmes échéances apparaissent aussi dans le **planning de GLPI** (Assistance > Planning), filtre
**Échéances** : chaque technicien y retrouve, en journées entières, celles dont il est le technicien
(les fins de compte, sans technicien, restent dans la page du plugin). Un clic ouvre la fiche ; elles
ne se déplacent pas dans le planning et n'occupent pas la journée dans la recherche de
disponibilités. Elles suivent aussi l'export iCal du planning.

Droits : lecture AssetSign. Les fins de compte demandent en plus la lecture des utilisateurs, les
fins de garantie la lecture de la gestion financière et du type de matériel. Un technicien ne voit
que les échéances des entités auxquelles il a accès.

### Travailler sans réseau avec l'application mobile

Le technicien installe AssetSign sur son téléphone, sa tablette ou son ordinateur, et continue à travailler là où il n'y a pas de réseau. Option par entité, désactivée par défaut : Configuration > Plugins > AssetSign, onglet **Général**, « Proposer l'application mobile, utilisable sans réseau ». La page est ensuite dans **Parc > AssetSign > Mobile**, pour les profils qui peuvent modifier les attributions.

**Avant de commencer : HTTPS.** Les navigateurs n'autorisent le travail sans réseau que si l'adresse de GLPI commence par `https://`, avec un certificat reconnu par l'appareil. Sinon, la page l'explique et le reste du plugin fonctionne normalement.

![Page Mobile : envoi, choix du travail à emporter, installation](docs/screenshots/mobile-page.png)

1. **Installer (facultatif)** : bouton **Installer sur cet appareil**, ou menu du navigateur sur Android, bouton Partager puis « Sur l'écran d'accueil » sur iPhone et iPad.
2. **Avec le réseau, choisir ce que vous emportez** : cochez les inventaires physiques ouverts et les fiches de remise ou de restitution pas encore signées. Pour préparer de nouvelles fiches, recherchez le matériel et ajoutez les personnes à qui le remettre. Puis **Garder sur cet appareil**.
3. **Sans réseau, ouvrir l'application** : l'écran « AssetSign hors ligne » s'affiche. Dans un inventaire, scannez les étiquettes ou tapez un numéro. Sur une fiche, notez les observations, cochez les points de contrôle, posez les repères de défaut et prenez les photos ; les repères carrés sont ceux déjà dans GLPI. Tout est gardé au fur et à mesure. Quand le réseau est là, **Retour à AssetSign dans GLPI** ramène à la page Mobile.
4. **De retour, envoyer** : quand le réseau revient, l'application vous le dit ; cliquez sur **Envoyer maintenant**, ou sur **Envoyer à GLPI** dans **Parc > AssetSign > Mobile**. GLPI vérifie chaque saisie : vos droits, l'entité, l'état de la fiche ou de l'inventaire.

![Saisie hors ligne sur un téléphone](docs/screenshots/mobile-hors-ligne.png)

**Préparer une fiche sans réseau** : **Préparer une fiche**, puis le matériel, **Remise** ou **Restitution**, et le destinataire pour une remise. Une restitution est au nom de la personne qui a le matériel dans GLPI. À l'envoi, GLPI attribue ou reprend le matériel et crée la fiche **en brouillon** : rien n'est envoyé à la personne. Un lien ouvre chaque fiche créée ; relisez-la, complétez-la, puis envoyez-la ou faites-la signer. Une seule fiche par matériel et par sortie.

![Préparer une fiche sans réseau](docs/screenshots/mobile-preparer-fiche.png)

**Contrôler un retour sans réseau** : sur une restitution emportée, notez chaque matériel rendu, manquant ou abîmé, avec un commentaire, et cochez les accessoires rendus. À l'envoi, GLPI applique les mêmes règles que sur la fiche : matériel remis en stock, ticket pour un matériel manquant si l'option est active. Les licences et consommables se contrôlent sur la fiche, avec le réseau.

**Envoi sans clic** : cochez « Sur cet appareil, envoyer mes saisies toutes seules quand le réseau revient » sur la page Mobile. L'application doit être ouverte à l'écran ; rien ne part tant qu'une saisie est ouverte, et un conflit attend toujours votre choix. Le choix ne vaut que pour cet appareil et s'efface à la déconnexion.

**Coupure pendant l'envoi** : recommencez. Une saisie déjà reçue n'est pas enregistrée une deuxième fois.

**Fiche ou matériel modifié entre-temps** : rien n'est écrasé. Si un collègue a remis le matériel à quelqu'un d'autre, la fiche n'est pas créée tant que vous ne l'avez pas confirmé. La page montre votre saisie et la version de GLPI côte à côte, et vous choisissez. Une saisie refusée (inventaire clôturé, fiche signée, droit retiré) reste sur l'appareil avec l'explication.

**Dates** : la date officielle est celle où GLPI reçoit la saisie. L'heure de l'appareil est notée à côté, dans le rapport d'inventaire et dans l'historique de la fiche, avec la mention « non certifiée ».

**Ce que l'appareil garde** : le nom et les lieux des inventaires emportés ; le numéro des fiches, le nom et le numéro de série du matériel, les observations, les points de contrôle, les repères de défaut et le contrôle du retour ; pour les fiches à préparer, le nom, le numéro de série et l'utilisateur actuel du matériel ajouté, et le nom des personnes ajoutées ; vos saisies et vos photos jusqu'à leur envoi ; votre numéro de compte et les textes de l'écran. Sur les fiches emportées, pas le nom de la personne qui reçoit le matériel ; ni mot de passe, ni page de GLPI.

**Quand c'est effacé** :
- après la durée réglée (7 jours par défaut, 30 au plus), saisies non envoyées comprises ;
- quand vous vous déconnectez de GLPI (un message prévient s'il reste des saisies) ;
- quand un autre compte se connecte à GLPI sur cet appareil, y compris quand un administrateur prend l'identité d'un utilisateur ;
- avec le bouton **Effacer les données de cet appareil** ;
- quand l'option est retirée de toutes les entités, à l'ouverture suivante d'une page d'AssetSign.

Une session qui expire toute seule n'efface rien, pour ne pas perdre le travail fait sans réseau. Sans réseau, GLPI ne peut pas vérifier qui tient l'appareil : verrouillez-le avec un code, et retirez de la liste de la page les inventaires et les fiches dont vous n'avez plus besoin.

**La signature se fait avec le réseau.** La personne doit voir le document exact qu'elle signe, et la preuve (empreinte du PDF, date) est calculée par GLPI. Sans réseau, faites l'état des lieux, envoyez-le, puis utilisez **Faire signer sur place**.

### Chaîne de possession d'un matériel saisi

Quand un ordinateur, un téléphone ou un disque est retiré à son utilisateur pour un incident de
sécurité ou une enquête, ouvrez sa **chaîne de possession** depuis l'onglet **Chaîne de possession**
du matériel, du ticket ou de l'incident de sécurité (quand le plugin GRC est installé) : date et heure,
motif, état constaté, numéro de scellé, photos, lieu de stockage. La personne qui remet le matériel
et celle qui le reçoit **signent toutes les deux sur l'écran** ; une personne sans compte GLPI
(enquêteur externe, prestataire) se saisit par son nom.

Chaque **transfert** (de A à B, avec le nouveau lieu de stockage) et la **clôture** (restitution à
l'utilisateur, conservation ou destruction) se signent de la même façon depuis la fiche. Une étape
enregistrée ne se modifie plus et la fiche ne se supprime pas. Après chaque étape, un **nouveau PDF**
reprend tout l'historique avec les deux signatures de chaque étape, l'empreinte SHA-256 des photos et
celle de chaque version précédente du document : les versions précédentes restent jointes, une
version retouchée se voit à la lecture de la suivante. Le PDF est joint à la fiche, au matériel, au
ticket et à l'incident (le registre des preuves de GRC l'inscrit avec son empreinte).

La liste de toutes les pièces saisies est dans Parc > AssetSign > Sortie et saisie > **Chaînes de
possession**. Ces écrans exigent le **droit dédié « Chaînes de possession »** (Administration >
Profils > onglet AssetSign), accordé aux seuls profils administrateurs (droit « Configuration » en modification) à
l'installation : le droit des remises ne
suffit pas. Exemple fictif : « Portable PC-0042 saisi le 3 mars, scellé n° 17, remis par le
technicien à l'équipe d'investigation, stocké dans l'armoire forte du site de Lyon ».

### Durée de conservation des fiches terminées

Configuration > AssetSign, rubrique **Fiches signées**, page **Durée de conservation** (par entité).
Désactivée par défaut. Commencez par le mode **Simulation** : la tâche automatique
`assetsignRetention` compte chaque jour les fiches qui seraient anonymisées, sans rien modifier
(résultat dans son journal et dans Administration > Journaux). En mode **Active**, une fiche
terminée depuis plus du délai choisi perd le bénéficiaire, les traces de signature et les
commentaires libres ; le matériel, les dates, le type, le statut et l'état des lieux restent. Les
PDF signés sont gardés, sauf si vous cochez leur suppression et sa confirmation. La page montre ce
qui est effacé et gardé, et combien de fiches seraient concernées avec le délai saisi. Fixez le
délai avec votre délégué à la protection des données.

### Compte rendu d'intervention signé

Après une intervention (sur site ou à distance), ouvrez l'onglet **Compte rendu d'intervention** du
ticket. L'écran montre ce que contiendra le compte rendu, repris du ticket tel qu'il est : demandeurs,
techniciens, matériels liés, tâches avec leur date et leur durée (les tâches **publiques** seulement,
sauf si vous cochez « Inclure aussi les tâches privées »), solution et temps passé. Choisissez qui
signe (un demandeur du ticket qui a un compte GLPI), complétez le **reste à faire** et vos
**remarques**, puis cliquez sur **Générer le PDF et l'envoyer pour signature**.

Le demandeur reçoit le lien de signature habituel (e-mail, bandeau « Mes documents à signer ») ; il
peut aussi signer **sur place**, sur votre écran, avec le bouton « Faire signer sur place » de l'onglet
(si la signature sur place est activée pour l'entité). Le compte rendu suit le circuit des fiches
signées : PDF figé avec empreinte, relances, expiration, version papier. Le contenu est figé à
l'envoi : une tâche ajoutée ensuite au ticket n'y apparaît pas. À la signature, le **PDF signé est
joint au ticket** (onglet Documents, visible du demandeur) **et aux matériels** du compte rendu, et un
suivi l'annonce dans le ticket ; le ticket n'est **jamais résolu automatiquement**. Rien n'est créé
sans action du technicien.

Le texte d'attestation affiché au-dessus de la signature se règle par entité dans Configuration >
Intitulés > Gabarits de remise, type **Compte rendu d'intervention**. L'onglet exige le **droit
« Comptes rendus d'intervention »** (Administration > Profils > onglet AssetSign : lire, créer, faire
signer sur place), accordé à l'installation aux profils Admin et Technician. Exemple fictif :
« Ticket 1234, imprimante du 2e étage : rouleau remplacé en 1 h 15, reste à faire : commander un
rouleau de rechange ».

### Alternative au cron GLPI

Le CronTask GLPI (**Administration > Actions automatiques** > `assetsignReminders` / `assetsignExpire` / `assetsignExpiryWarning`) est actif par défaut et suffit dans la plupart des cas.

Si vous préférez piloter ces actions depuis un ordonnanceur externe (cron système, tâche planifiée...) plutôt que de dépendre du cycle interne de GLPI, trois commandes console existent :

```bash
php bin/console plugins:assetsign:run-reminders
php bin/console plugins:assetsign:run-expiration
php bin/console plugins:assetsign:warn-expiring
```

**Si vous utilisez ces commandes depuis un ordonnanceur externe, désactivez les CronTask GLPI correspondants** pour éviter un double envoi des relances : les deux mécanismes appellent exactement la même logique, ils ne sont pas complémentaires.

### Tableau de bord

Quatre cartes natives (widgets « grand nombre ») apparaissent dans le groupe **« AssetSign »** de l'éditeur de tableau de bord GLPI (menu Tableau de bord > Modifier > Ajouter une carte) :

- Assetsigns en attente de signature
- Assetsigns signés
- Assetsigns expirés
- Échecs de création (30 derniers jours) : un échec de création automatique (rare : génération PDF, envoi du jeton...) n'interrompt jamais la sauvegarde du matériel qui l'a déclenché, mais reste sinon invisible sans consulter le fichier de log du plugin ; cette carte le rend visible d'un coup d'œil.

Chaque carte renvoie vers la liste filtrée correspondante en un clic, et respecte l'entité active sélectionnée.

### FAQ

**Un compte GLPI est-il obligatoire pour signer ?**
Oui pour un bénéficiaire interne (workflow Remise/Restitution/Don/Vente habituel). Pour Don et Vente uniquement, un bénéficiaire externe (nom/contact en texte libre, sans compte GLPI) peut être choisi lors de la création manuelle : dans ce cas, aucune signature électronique n'est demandée : le PDF généré fait directement foi. Si votre administrateur a activé la [signature à distance sans compte GLPI](#signature-à-distance-sans-compte-glpi), ces personnes peuvent signer avec un lien et un code.

**Et si le bénéficiaire ne peut pas se connecter à GLPI (pas de mot de passe, pas de poste) ?**
Faites-le signer sur place, si votre administrateur a activé « Autoriser la signature sur place » (Configuration > AssetSign, onglet Général, désactivé par défaut). Sur la fiche Assetsign, le bouton **Faire signer sur place** ouvre la page de signature sur votre écran (tablette, PC du guichet) : remettez-le au bénéficiaire, qui relit le document et signe. Le PDF signé indique « Signature recueillie sur place, en présence de » votre nom : vous attestez ainsi de son identité. Si la signature a été déléguée, c'est le délégué qui signe.

**Et si la signature électronique n'est pas possible du tout (pas d'écran, personne extérieure, préférence pour le papier) ?**
Utilisez la version papier. Sur la fiche, le bloc **Version papier (signature à la main)** propose :
- **Imprimer pour signature à la main** : la fiche pré-remplie (matériel, bénéficiaire, accessoires, conditions, charte) avec un cadre vide par signataire (bénéficiaire ou délégué, responsable qui contresigne s'il y en a un, technicien), où chacun écrit la date, le lieu et signe ; en dernière page, l'état des lieux à compléter (cases Excellent, Bon, Moyen, Endommagé pour chaque élément, schémas du matériel, légende numérotée des dommages, notes) ;
- **Imprimer l'état des lieux seul** : cette dernière page uniquement (une page A4), par exemple pour un contrôle au retour.

Imprimer ne signe rien : la fiche garde son statut, seule l'impression est notée (sur la fiche et dans l'historique du matériel). Une fois le papier signé, scannez-le ou photographiez-le, puis, dans le même bloc, choisissez le fichier (PDF, JPEG ou PNG, 20 Mo au plus), indiquez la date de signature écrite sur le papier et cliquez sur **Joindre et marquer signée sur papier**. La fiche passe à **Signé sur papier** (pastille turquoise, distincte de « Signé ») ; le lien de signature électronique éventuellement envoyé ne fonctionne plus. La section « Preuve de signature » indique la méthode « À la main, sur papier », qui a joint le scan, quand, et l'empreinte SHA-256 du fichier, qui permet de vérifier plus tard qu'il n'a pas été remplacé. Le scan est rattaché au matériel et au bénéficiaire (qui le retrouve dans « Mon matériel »). Ces actions demandent le droit de modifier les attributions ; elles ne sont plus proposées une fois la fiche signée, expirée, annulée ou en attente de contre-signature.

**Et si l'utilisateur n'a pas d'adresse e-mail dans GLPI ?**
Il est quand même prévenu. Dès qu'un document attend sa signature, un bandeau « Vous avez N documents à signer » s'affiche sur sa page d'accueil GLPI (interface standard comme simplifiée), avec un lien vers la page **Mes documents à signer** : il y voit chaque document en attente et clique sur « Signer » pour l'ouvrir et le signer, exactement comme depuis le lien de l'e-mail. En interface simplifiée, la page a aussi sa propre entrée dans le bandeau principal, à côté de Tickets, Réservations et FAQ : « Mon matériel et mes documents » par défaut, intitulé modifiable par un administrateur de GLPI (Configuration > Plugins > AssetSign, onglet Général). Le délégué d'une signature et le responsable qui doit contre-signer y voient aussi les documents qui les concernent. Le bandeau peut être désactivé par entité (Configuration > AssetSign, onglet Général).

**Que se passe-t-il si le bénéficiaire ne signe jamais ?**
Le plugin relance automatiquement jusqu'à la limite configurée, puis marque la demande comme expirée une fois le délai de validité du lien dépassé. Le technicien peut aussi relancer manuellement à tout moment avant l'expiration.

**Le lien de signature peut-il être transféré ou réutilisé par quelqu'un d'autre ?**
Non. La page de signature vérifie que l'utilisateur connecté est bien le bénéficiaire réel de cette remise précise : un autre utilisateur authentifié qui obtiendrait le lien par erreur se voit refuser l'accès. Le jeton est aussi à usage unique et se désactive après un nombre de tentatives invalides.

**Un changement de nom de l'utilisateur (mariage, divorce...) déclenche-t-il une nouvelle demande de signature ?**
Non. Seuls les changements sur le matériel lui-même (affectation, État) déclenchent une remise : modifier une fiche utilisateur n'a aucun effet sur les remises déjà signées ou en cours.

**Si je modifie la fiche d'un matériel sans toucher au champ Utilisateur ni à l'État, est-ce qu'une remise se déclenche par erreur ?**
Non. Le plugin ne réagit qu'aux changements réels des champs qu'il surveille (Utilisateur, État selon la configuration) : modifier un autre champ (nom, emplacement...) n'a aucun effet.

**Comment savoir si des échecs silencieux de création se sont produits ?**
La carte de tableau de bord « Échecs de création (30 derniers jours) » les rend visibles sans avoir à consulter les logs du plugin à la main.

**Peut-on gérer plusieurs sociétés/marques avec des logos et chartes différents ?**
Oui, via la configuration indépendante par entité avec héritage. Voir la case « Imposer ce logo à toutes les entités enfants » dans [INSTALLATION.md](INSTALLATION.md#3-configurer) pour forcer un même logo sur toute une descendance d'entités.

**Le plugin fonctionne-t-il avec mes actifs personnalisés (assets custom) ?**
Oui, automatiquement dès qu'ils sont actifs dans GLPI (Configuration > Actifs personnalisés) : aucune modification du plugin n'est nécessaire, ils apparaissent dans la liste des types de matériel gérés.

## 🇬🇧 English

**User guide**

This guide assumes the plugin is already installed and configured: see [INSTALLATION.md](INSTALLATION.md) otherwise.

### How it works, from each person's point of view

**The administrator** configures it once and for all (Setup > Plugins > AssetSign): which equipment types are covered, when a signature is triggered (assignment, reassignment, return, or status change), reminder delays, and the logo and charter to display on the PDFs.

**The technician** has nothing special to do: they keep assigning equipment in GLPI as usual. The plugin takes care of the rest. They can check the handover history at any time (menu Assets > AssetSign > Assignments) and manually send a reminder to a recipient who hasn't signed yet.

**The recipient** gets an e-mail, clicks the link, logs in to GLPI if not already, reviews the document and signs on screen. Once signed, they find the signed PDF in the Documents tab of their profile. Even without opening the e-mail (or without any e-mail address), a "You have N documents to sign" banner awaits them on the GLPI home page as soon as they log in, with a link to the **My documents to sign** page.

### Where to find the plugin in GLPI

AssetSign adds **a single entry** to GLPI's menus: **Assets > AssetSign**. At the top of each page, a tab bar leads to the sections:

| Section | Pages |
|---|---|
| **Assignments** | Assignments (list and new handover), Movements, Departure management (equipment to recover and departure files), Pending returns (if return tracking is enabled), Attestation campaigns |
| **Expected equipment** | Expected and found equipment, by person or by location (shown as soon as an equipment profile exists), Groupings (if the option is enabled). With only one of the two pages, the section bears its name; with both, "Organisation" |
| **Exit and seizure** | Data wiping attestations (and equipment that left without one), Disposal requests (if approval is enabled), Chains of custody of seized items |
| **Maintenance** | Maintenance and workstation preparation records |
| **Fleet management** | CSR dashboard, Fleet renewal, Integrity check of signed proofs, Export of signed documents, Physical inventories |

**Three words not to confuse**:

- **Handover**: giving a piece of equipment to a person. It is one type of form, like return, donation, sale or destruction.
- **Form** (or sheet): the signed document, whatever its type.
- **Assignment**: what GLPI records, that is, who has the equipment ("User" field). The "Assignments" section and tab gather the forms of this follow-up.

Forms and PDFs already signed keep the words of their signature. Templates and e-mails you have adapted do not change.

Each tab only appears if your profile has the matching right (for instance, a profile with only the Maintenance right only sees maintenance records). Old addresses (bookmarks) keep working.

At the top of each page, a **"What is this page for?"** box recalls its purpose and what is expected from you; the "My equipment and documents" page has its own. Clicking its title folds it, and the browser remembers it for that page.

**All settings** are made from the plugin's page: **Setup > Plugins**, click **AssetSign**. A selector at the top of the page picks the entity being configured; the AssetSign tab of an entity record leads to this same page. Lists (templates, accessories, kits, checklist items) are GLPI dropdowns: **Setup > Dropdowns**. From the **Assets > AssetSign** pages, the **Configuration** button, to the right of the tabs, opens this page directly; it only appears for profiles that have the right to see it.

**Setup assistant**: the first time an administrator opens the plugin's page, while an essential setting is missing, an assistant opens instead of the page. It lists the steps (item types, triggers, form templates, name and logo, additional signatures, IT charter, GLPI notifications and email sending, profile rights) with their status, computed at each display: **Done** (green), **To do** (orange), **Optional** (grey). Each step explains the setting, gives the menu path and an **Open the setting** button; the settings page then shows **Back to the setup assistant**. The assistant never changes a setting itself. **Skip** sets a step aside, **Skip the assistant** and **Finish** stop it from opening on its own; the box under "Plugin version" brings it back at any time.

### Choosing which tabs each profile sees

AssetSign adds tabs to tickets and to assets. **Administration > Profiles**, the profile, **AssetSign** tab: each tab has its own row there, under its exact name. Tick **Read** to show it to this profile, untick to hide it, then save.

| Where | Tab | Also needs read access to |
|---|---|---|
| Tickets | Equipment handover | Handovers |
| Tickets | Workstation preparation | Maintenance forms |
| Tickets | Chain of custody | Chains of custody |
| Tickets | Intervention report | (nothing else) |
| Assets | Handovers, Equipment Passport, Movements, Data wiping | Handovers |
| Assets | Maintenance | Maintenance forms |
| Assets | Chain of custody | Chains of custody |

- **Ticking a tab does not grant the feature**: if the profile cannot read "Handovers", the "Equipment handover" tab stays hidden even when ticked. The last column says what else to grant, on the same screen.
- **Hiding a tab** also removes its forms. No data is deleted, and the **Assets > AssetSign** pages stay open to those who have the feature. Documents attached to the ticket or the asset always follow GLPI rights.
- **Intervention report**: its row also has "Create" (write and send it) and "Update" (have it signed on site).
- **Preparing a workstation from a ticket**: the record is filled in from the "Maintenance" tab of the asset; give both tabs to the same profile.
- **Not concerned**: the tabs of users and locations, and the person's own pages ("My equipment and documents", signature).
- **After the update**, each profile keeps the tabs it had. A hidden tab stays hidden in later updates. The only exception, on an administrator profile, is "Intervention report", granted again at each update like the other features of the plugin.

### Screenshots

**Settings, organized by tab, with a live PDF preview** (even before saving): see [INSTALLATION.md](INSTALLATION.md#3-configurer) for the setting details:

![Page de configuration avec onglets et aperçu en direct](docs/screenshots/config.png)

**Where to find a setting of the General tab**:

| Page | What you set there |
|---|---|
| Essentials | Managed equipment types, logo, company name, plugin version, setup assistant, export and import |
| Sending and reminders | Sender, test e-mail, reminders, link validity, notices in Teams, Slack or Mattermost |
| Signature and PDF | Required, typed or on-site signature, technician of the form, PDF protection and sealing, ISO header |
| User area | Self-service menu label, home page banner, purchase value, "Report a problem", entity of the tickets |
| Renewal and loans | Temporary loans, depreciation, statuses of a retired item, currency, recipient's budget |
| Optional features | Floor plans, mobile application, access badges, groupings, "My team", newcomers without an account |

**The generated PDF**, identical to what the live preview already showed before signing:

![PDF de remise généré](docs/screenshots/pdf-genere.png)

**An internal maintenance record**, with an input type specific to each checklist item (checkbox, free text, dropdown):

![Formulaire de fiche de maintenance avec types de saisie variés](docs/screenshots/maintenance.png)

#### Dropdowns (Configuration > Dropdowns)

Four dropdown lists configurable by the administrator appear like any other native GLPI dropdown (Configuration > Dropdowns), with no separate screen to learn:

**Handover accessories** - the catalog offered when adding an accessory to a record (charger, bag, mouse...):

![Liste des accessoires de remise dans Intitulés](docs/screenshots/intitules-accessoires.png)

**Handover templates** - one template per record type (handover, return, donation, sale, destruction, intervention report), with its own terms-and-conditions text and default status. They are managed here only; each record tab of the configuration names the template in use and links to this list.

- **Entity and child entities**: when creating a template, choose its entity. A record uses the default template of its entity, otherwise the one of the nearest parent entity that ticked "Child entities", otherwise the one of the root entity, which always serves every entity. The "Entity" and "Child entities" columns of the list show it.
- **Default template**: only one per type and per entity. Ticking "Default template for this type" on a template removes it from the previous one.
- **Last default template**: in the root entity, the only default template of a type cannot be deleted, deactivated or moved, including by massive action or through the API. A message explains why; first choose another default template.
- **Fields shown according to the checkboxes**: the general terms, the charter and the text specific to the template are only shown when their "Include ... in the PDF" box is ticked. What you typed is kept when the box is unticked. Note: the historic charter of campaigns uses the text of the default handover template, whether the box is ticked or not.
- **Duplicate**: opens a new pre-filled template, to adapt it for another entity for example. Nothing is saved before "Create".


![Liste des gabarits de remise dans Intitulés](docs/screenshots/intitules-gabarits.png)
![Choosing the charter and inserting a variable in a template](docs/screenshots/gabarit-charte-variables.png)

**Maintenance checklist items** - each item defines its own input type (checkbox, free text, or dropdown with its own options), configured directly from this list:

![Liste des points de contrôle de maintenance dans Intitulés](docs/screenshots/intitules-checklist-maintenance.png)

**Equipment profiles** - the equipment expected for a person or a location, see "Comparing equipment with what is expected".

#### Cross-asset lists (Assets > AssetSign > Assignments / Maintenance)

**Assets > AssetSign > Assignments ("Record management")**: every handover/return/donation/sale across the whole fleet, regardless of the equipment or recipient, with direct download of the PDFs (unsigned and signed) and bulk cancellation. This list acts as a central dashboard for the technician, who doesn't need to reopen each equipment record one by one:

![Liste transverse de toutes les remises](docs/screenshots/liste-assetsigns.png)

**Assets > AssetSign > Maintenance**: the same logic, but for internal maintenance records (no recipient, with a PDF always downloadable and an optional technician signature, see below): a second entry point to the same list as the Maintenance tab of a given piece of equipment:

![Liste transverse de toutes les fiches de maintenance](docs/screenshots/liste-maintenance.png)

#### The "Assetsigns" tab on an equipment record

Every piece of equipment managed by the plugin (computer, monitor, peripheral, phone, or a custom asset) gains an **Assetsigns** tab in its side menu, next to GLPI's native tabs. It lists the history of handovers already done on that equipment: with, for each row, a direct PDF download link (unsigned and/or signed depending on progress) with no need to open the record: and offers a manual creation form for a Donation or a Sale: with a choice between an internal recipient (an existing GLPI account, via the dropdown) or an external one (free-text name and contact, for a person or association with no GLPI account):

![Onglet Assetsigns d'un ordinateur avec le formulaire de création Don/Vente](docs/screenshots/onglet-ordinateur-assetsign-creation.png)

Once a handover is signed, the same record displays its status, its dates, and the actual recipient:

![Onglet Assetsigns d'un ordinateur avec une remise déjà signée](docs/screenshots/onglet-ordinateur-assetsign-signee.png)

#### The "Maintenance" tab on an equipment record

A second dedicated tab, independent from signed handovers (no recipient, no token, no e-mail), with the new maintenance record form directly accessible: each checklist item shows its own input type (checkbox, text field, dropdown) as defined in Dropdowns. Once created, the record always generates a downloadable PDF (same layout as handover/donation/sale records, with the entity's logo); if the administrator has enabled the technician signature (Configuration > AssetSign > Maintenance), a signature pad appears on that same form and must be filled in before the record can be created: no token or e-mail, since the technician is already logged in:

![Onglet Maintenance d'un ordinateur avec le formulaire de checklist](docs/screenshots/onglet-ordinateur-maintenance.png)

#### The "Data wiping" tab on an equipment record

Before donating, selling, destroying or reassigning equipment, the technician wipes its data and records it here: date, method (overwrite, drive built-in secure erase, cryptographic erase, factory reset with encryption enabled, physical destruction), NIST SP 800-88 level reached (Clear, Purge, Destroy, optional), wiped media (drives and volumes from the GLPI inventory are offered, others can be typed in), tool used, verification result and tool report (optional: PDF, image or text, its SHA-256 fingerprint is kept). The technician signs on screen: the attestation PDF (with the document-control header if the entity enabled it) is attached to the equipment and its SHA-256 fingerprint is shown. An attestation is never modified; if entered by mistake, it is cancelled with a reason and no longer counts.

An attestation is **valid** if the wiping took place after the equipment was last handed over to someone and the verification did not fail. Donation, sale and destruction forms mention it in their PDF (the recipient sees it when signing). In Configuration > AssetSign > Data wiping, the administrator can require it per entity (disabled by default): **warn** (the form is created, with a message) or **block** (a donation, sale or destruction is not created; a reassignment stays as a draft), for donation, sale, destruction and reassignment to another person. The Assets > AssetSign > Data wiping attestations page lists the attestations and the equipment that already left without one, to catch up.

#### The "Asset Passport" tab on an equipment record

A third, read-only tab that answers "who has used this equipment since it was purchased?". At the top, a summary card (model, manufacturer, serial number, status, current user/entity, purchase, warranty end) gives an immediate overview without having to scroll through the whole timeline: each piece of information only appears if it's actually filled in. Next comes a timeline automatically aggregating this equipment's handovers, returns, donations, sales and maintenance records (nothing to re-enter, these events come from the tabs above), with a "lives" counter (number of successive recipients and their periods). Every event keeps the recipient's name as it was at the time it happened, even if the matching GLPI account is deleted later: that name can be anonymized after a configurable delay (Configuration > AssetSign > Asset Passport), leaving only the date and event type visible. The feature itself can be disabled per entity, and the event types shown in the timeline are filterable, from that same configuration tab.

For equipment that already existed before this feature was installed, the timeline doesn't stay empty: on first viewing, the plugin automatically finds everything that happened before in GLPI's native history (the same User/Status changes already used to trigger automatic handovers). A **"Force search in history"** button lets you re-run that search at any time (for example after changing the triggering statuses), without ever creating a duplicate.

The timeline also automatically fills in the dates known from the equipment's **Financial and administrative information** tab (purchase, order, delivery, start of use, warranty, decommission, purchase price): answering "what happened even before the first assignment?". Nothing is duplicated: only dates that are actually filled in appear (equipment with no financial/administrative information simply shows nothing extra). Can be disabled per entity (Configuration > AssetSign > Asset Passport).

The decommission date can also be **filled in automatically** rather than entered by hand: under Configuration > AssetSign > the **Decommission** tab, choose which equipment statuses should trigger writing that date (the same multiple-choice list as for Attribution/Return/Donation/Sale: type a few letters to find a status, the cross removes it). No record is created either way: only GLPI's native "Decommission date" field (Financial info tab) gets written with today's date, exactly what the timeline above already shows read-only. A date already filled in (manual entry or a previous trigger) is never overwritten.

The equipment's **linked tickets** also appear in the timeline, read-only (nothing is copied or editable from this tab): each technician only sees the tickets they actually have access to, exactly as on the equipment's native Tickets tab. Can be disabled per entity, in the same configuration tab.

The summary card also shows **time indicators**: the equipment's age (since its purchase if the date is known in the financial info, otherwise since it entered GLPI: the label always specifies which of the two), the time actually in use (sum of the periods it was assigned to someone, as a percentage of its age) and the time spent in stock. The length of each "life" (period assigned to the same person) is also shown directly in the list.

![Fiche d'identité du Passeport matériel avec indicateurs temporels](docs/screenshots/passeport-fiche-identite.png)

A **health score** (0 to 100, 100 = ideal condition) is computed from four factors: age, the number of linked tickets (incidents), physical condition (damage markers recorded during condition reports) and the number of holder changes. The calculation breakdown (degradation percentage per factor) is shown under the score:

![Score de santé avec détail du calcul par facteur](docs/screenshots/passeport-score-sante.png)

How much each factor matters is set in Configuration > AssetSign > Asset Passport: the weights are **relative** (no need to make them add up to exactly 100), and setting a weight to 0 simply disables that factor. The score itself can also be disabled entirely.

![Réglages des poids du score de santé dans la configuration](docs/screenshots/passeport-reglages-poids.png)

A **"Print a QR code label"** button (can be disabled per entity, Configuration > AssetSign > Extras: a setting separate from the PDF QR code) opens a dedicated, print-friendly page with the equipment's name/serial number, the QR code, and a "Print" button. Once the label is stuck onto the equipment, scanning it with a phone opens this same Asset Passport tab directly in GLPI (the usual GLPI login is required if needed, like any GLPI link: no anonymous access).

**Several labels at once**: in the list of an equipment type (computers, monitors, phones, custom assets…), tick the items and choose the **"Print QR labels"** massive action: an A4 sheet (3 labels per row, cutting frame) opens with a "Print" button. Up to 500 items; an item you cannot see, or whose entity has disabled the label, is skipped and counted. No identifier goes into the page address: the selection stays in your session.

#### The "Assetsigns" tab on a user's record

The same Assetsigns tab also exists on the user side (a GLPI account's record, Administration > Users): filtered this time by recipient rather than by equipment, with an extra column showing which equipment each row corresponds to (the same person may have received several different pieces of equipment over time): handy for seeing at a glance everything a person has received, and downloading each PDF directly, with no need to know in advance which equipment to look under. A **"Assign equipment to this user"** shortcut also lets you assign equipment directly from this screen (choose the type, then the equipment): the assignment automatically triggers the creation of a handover, exactly like changing the "User" field from the equipment record:

![Onglet Assetsigns sur la fiche d'un utilisateur](docs/screenshots/onglet-utilisateur-assetsign.png)

#### The "User Passport" tab on a user's record

A view symmetrical to the Asset Passport: a timeline of everything a person has received, returned, donated or bought, from when they joined the company to their deactivation/deletion. Each row shows the name and serial number of the equipment involved (with an explicit fallback if either is missing, e.g. equipment deleted since) and links back to the original record. As with the Asset Passport, history predating the installation of this feature is found automatically (the same "Force search in history" button is available here, across all the equipment this person has ever had).

### Features

- Automatic detection of equipment assignment/reassignment/return, with no manual action from the technician.
- **New handover from the list** (Assets > AssetSign > Assignments): "New handover" opens a search for the equipment (name, serial number or inventory number, among the equipment you can see), then a summary banner (status, user, make and model, numbers, link to the equipment record) and the choice of the action as cards: handover, return, donation, sale or destruction. An unavailable card says why (right on the equipment, entity setting, no user to take the equipment back from). The created record opens directly. The page opens on the assignments awaiting signature in your entities; on each row, in the "Actions" column: Copy a new link, Send reminder and Cancel (right to modify assignments).
- **What the assignment list shows**: the counters at the top are filters (drafts, pending, signed, expired) and the one currently applied is highlighted. "All handovers" removes any filter. When nothing is awaiting signature, the whole list is shown with a message. A link that carries a filter, your last search of the session and your default saved search take precedence. A record that belongs to a departure file offers a link to that file, from which it is reminded and cancelled. The "Actions" column can be removed or added back with GLPI's column selector; it stays empty in exports.
- **Who prepared it, who the equipment was assigned to, who handed it over**: the "Preparation and handover" section of each record tells apart the person who prepared the document, the user and groups the equipment was assigned to before the handover (recorded at creation, even if the equipment changes hands later) and the person who hands it over in person. The latter defaults to the person who prepares the record; change it in the sending window or on the record, until it is signed. In the list, add the "Prepared by", "Previous user", "Previous group" and "Handed over in person by" columns with GLPI's column selector. The PDF shows the handing-over party on the left and the recipient on the right. Plugin configuration, Extras tab: four checkboxes hide each of these details, or email addresses, on future PDFs. An older record says "Not recorded": nothing is guessed. For an electronic signature by both parties, enable the technician signature: the technician of the record is the one who signs.
- PDF generation (handover or return record) with customizable templates (terms and conditions, IT charter): a new template starts from an editable default text rather than a blank field. In the editor, the **Insert a variable** button lists the variables and puts the chosen one at the cursor (with the keyboard: `Alt` + `F10` to reach the toolbar, then the arrow keys and `Enter`). The same button exists for the reference format of the forms and for QR labels. Available variables (`{beneficiaire}`, `{technicien}`, `{materiel}`, `{date}`, `{entite}`, `{lieu}` for the equipment location, `{lieu_beneficiaire}` for the beneficiary's; empty without a location), automatically replaced on the PDF: one template written once rather than a variant per case.
- Built-in on-screen signature (no external service required, no license cost): mouse, finger or stylus, with a PDF preview before signing.
- Automatic reminders in case of inaction, with a configurable maximum count, then automatic link expiration after a certain delay.
- **Reading a form**: the essentials are at the top (status, equipment, person, dates, possible actions, equipment and accessories handed over). The rest is in folded blocks: kit, condition report, photos, quality control, notes, loan, paper version, proof of signature… Each block says what it holds, for example "2 photos" or "1 / 3". Click its title to open it. After an action, successful or not, the page comes back to the block concerned, open.
- **Giving up on a form**: a draft offers **Do not request a signature**: the form goes to the trash and nothing is sent. A form already sent offers **Cancel the request**: the signature link stops working and the form stays visible, cancelled. In both cases, the assignment of the equipment in GLPI does not change.
- **Sentence to accept before signing**: it only names what the document contains (general terms, specific terms, IT charter).
- Manual reminder at any time from a handover's record, or as a bulk action on several selected handovers from the list (Assets > AssetSign > Assignments).
- Alert to the technician a few days before the link actually expires (configurable per entity, can be disabled): to allow following up with the recipient another way (call, in-person visit) before it's too late, rather than finding out about the inaction once the link has already expired.
- Automatic attachment of the signed PDF to the equipment **and** the user (GLPI's native Documents tab).
- Signature proof viewable directly on the record of every signed handover (menu Assets > AssetSign > Assignments): signer, IP address, browser, document SHA-256 fingerprint: useful in case of a dispute, with no need to reopen the PDF to find this information.
- **Employee departure: grouped return**: from a user account's Assetsign tab, "Prepare the departure" creates a single grouped form listing all the equipment assigned to the person (computers, monitors, phones…). They receive **one** invitation and sign **once** - themselves from GLPI (email link or the "My documents to sign" page), or in person on the technician's screen if in-person signing is enabled. Each item keeps its own signed return form (proof, PDF, passport), plus a summary PDF of the departure; the asset manager is notified once it is signed. No duplicates: one open departure per person, a return already pending is attached rather than recreated, and equipment already returned is not requested again. Two optional automatic triggers (Return tab of the configuration): GLPI account deactivation, and the account end date at D-X (automatic action "assetsignDepartures", which also sends reminders for unsigned departures). Tracking in Assets > AssetSign > Assignments > Departure management.
- **Equipment to recover** (at the top of Assets > AssetSign > Assignments > **Departure management**): a folded part whose title gives the number of people and items; click it to open it. It does not open when there is nothing to recover. It lists the equipment of your entities still assigned to a GLPI account that is disabled, deleted, or whose end date has passed or falls within the chosen time frame. The default time frame is the entity setting "Alert time frame before the end date (days)" (30 days by default); the other choices are for viewing only. For each person: account status, end date, each item with the date of its last signed handover, and whether a departure is already open. "Prepare the departure" starts the grouped return described above; nothing happens automatically. You need read access to assignments and to users; without the second one, the page shows the departure files only. The former address of the page leads here.
- **Direct handover from one holder to another** (replacement, change of position): on the **New handover** page (Assets > AssetSign > Assignments), choose the equipment, then the **Handover between holders** card and the new holder. Two linked forms are sent for signature: the return, signed by the current holder, and the handover, signed by the new one (email link, "My documents to sign" page, in-person signature or paper version, like any form). **The equipment stays assigned to the current holder in GLPI until both forms are signed**, in any order; it then automatically moves to the new holder, together with the equipment handed over with it (monitor, docking station…), without creating a new form. If either form is cancelled or expires, the other is cancelled too and nothing changes in GLPI. On each form, the "Handover between holders" box shows both people, the status of each form and a link to the other one. The card is unavailable (with the reason shown) if the equipment has no user, if you cannot edit the equipment, if signing on reassignment is disabled for the entity or if the equipment is part of an ongoing departure file.
- **Annual holding attestation (campaign)**: Assets > AssetSign > Assignments > Attestation campaigns, "New campaign" - scope (entity, sub-entities, optional groups and profiles) and deadline. Each person in scope who holds managed equipment receives their list, drawn up at launch, and can **confirm by signing** (signed attestation PDF) or **report a discrepancy** (missing, extra or unknown item, with a comment): a ticket is then opened in their name, linked to the listed equipment, and the campaign author is notified. Before launch, the page shows the **number of people concerned** by your choices, calculated as at launch. In the follow-up, discrepancies come first. Automatic reminders until the deadline (automatic action "assetsignCampaigns"), manual reminder of non-respondents, closing. Tracking: response rate, discrepancies, people who have not answered; CSV and PDF export as audit evidence (ISO 27001 A.5.9). People without an email find their attestation in "My documents to sign".
  - **Find a campaign**: the filters are in the table header: name, manager and status (open, open past the deadline, closed). Open a campaign to see its settings, read-only: type, entity, sub-entities, included and excluded groups and profiles, deadline, launch date and author.
  - **Choose who receives the request**: at launch, "Include" and "Exclude" each accept several groups and several profiles.
    - *Include*: with empty lists, everyone in the entity is concerned. Being in one of the chosen groups is enough. With groups **and** profiles, a person needs one of the groups and one of the profiles. A person in several groups receives only one request.
    - *Exclude*: a single excluded group or profile is enough not to receive the request, even if the person is also in an included selection. Example: three groups to include, and the "Super-Admin" profile to exclude.
    - Sub-groups are not covered: add them to the list.
    - A profile counts if the person holds it in the campaign entity (or an included sub-entity). For exclusion, a profile inherited from a parent entity counts too. A profile held only in another entity does not count.
    - These choices are fixed at launch. If a person later moves to an excluded group or profile, nothing changes before "Synchronise the list": they are then removed if they have not answered, and can be reinstated. If they have answered, their answer and signed PDF are kept.
    - People added or ignored by hand do not follow these choices: synchronisation never changes them.
    - If a chosen group or profile is deleted from GLPI, the campaign goes on but its list can no longer be synchronised: add or ignore people one by one.
    - To see these lists, your GLPI profile must have the right to read groups and profiles.

    ![Groups and profiles to include and to exclude](docs/screenshots/campagne-groupes-profils.png)

  - **"?" help**: click the "?" next to a title or a choice to read its explanation; click again, or press Escape, to close it. What is about to be sent or deleted, and what blocks you, always stays visible.

    ![New campaign: one help per choice, several managers](docs/screenshots/aide-nouvelle-campagne.png)

  - **Charter version history**: on the page of a campaign that has a charter signed, the link opens the versions of that charter only. The history of all charters is in Assets > AssetSign > IT charters, "Version history".
  - **Campaign managers** (optional): one or more people, chosen at launch or changed on the campaign page while it is open. Each of them can do the same things. Their accounts must be active and authorized in the campaign entity (or a sub-entity when included). In "My equipment and documents", including the self-service portal, they see the response rate and who answered, not the comments. They can close the campaign only once everyone has answered or after the deadline day. People with the AssetSign update right can still close it at any time. A manager whose account is disabled or no longer authorized loses access to the campaign; the page says so.
  - **Sending in batches**: the first invitations go out when you click, the others in the background, in batches (automatic action "assetsignCampaignQueue", every minute). The campaign page shows the progress and can be closed. After an interruption, sending resumes where it stopped, without duplicates. A message that fails three times is set aside: "Retry the failed messages" sends it again. The group reminder works the same way. If the automatic action is not running, the page says so: keep it open, it moves the sending forward.

    ![Progress of the invitations on the campaign page](docs/screenshots/campagne-avancement.png)

  - **Rename**: "Rename" button on the campaign page, with the update right, even once closed. PDFs already signed keep the old name.
  - **Synchronise the equipment** of an open holding campaign, when the inventory has changed since the launch: "Synchronise the equipment of pending people" first shows how many people are concerned and what is added, removed or corrected. Nothing changes before "Update the equipment".
    - Only people who have not answered are updated: a signed attestation or a reported discrepancy never changes.
    - The invitation already received remains valid: its link opens the up-to-date list, with the date of the update. A box, unticked by default, also sends these people a reminder.
    - A signing page left open on the old list refuses the signature and asks the person to read it again: people always sign the list they are looking at.
    - A person who no longer holds any equipment moves to "Ignored people", from where they can be reinstated.

    ![Preview before synchronising the equipment](docs/screenshots/campagne-synchroniser-materiel.png)

  - **Purchase value of the equipment** (option per entity, disabled by default: Setup > AssetSign > General, "Show each person the purchase value of their equipment"): the value of the Management tab is shown in "My equipment" and on the signing page of the campaign. When no value is entered, nothing is shown. The amount uses the currency of the item's entity. It appears in the signed PDF, marked "for information", because the person saw it when signing; it is neither in the emails nor in the campaign exports.
  - **Change the list of people** of an open campaign, from its page or, for the campaign manager, from "My equipment and documents":
    - *Add a person*: choose them and enter a reason. They receive the same request as the others. Their account must be active and authorised in the campaign entity; for a holding attestation, they must hold managed equipment.
    - *Ignore* (button on the row of a person who has not answered): a reason is required. They are no longer reminded, their link no longer allows signing and they no longer count in the response rate. They appear under "Ignored people", with the reason, author and date; "Reinstate" puts them back in the campaign. A person who has already answered cannot be ignored.
    - *Synchronise the list*: "View the changes" compares the list with the scope chosen at launch (entity, groups, profiles) and shows who would be added, reinstated or removed. Nothing changes before "Apply the changes". Answers, people added by hand and people ignored by hand are kept. A person who no longer holds equipment stays in the list, so they can report the discrepancy.
    - Every action is shown in "Campaign history", at the bottom of the campaign page, and the changes in the CSV and PDF exports.
  - **Delete a campaign** (a test, for instance): at the bottom of its page, with the "Deletion of attestation campaigns" right (Administration > Profiles > AssetSign tab), granted by default to administrator profiles only. If people have answered, a warning gives the number of signed answers and a box must be ticked. Signed PDFs are not destroyed: they stay in the Documents tab of each person's record, with their SHA-256 hash in the comment, but no longer appear in AssetSign. The deletion is recorded in the GLPI logs.
- **Entity of the plugin's tickets** (Configuration, General tab): by default ("Original entity (reporter or record)"), every ticket opened by AssetSign stays in its original entity: the entity selected by the user for a report from "My equipment" (breakdown, damage, loss, theft), the entity of the record for the others (arrival, departure, item not returned at the return check, overdue loan, discrepancy reported on an attestation, charter unsigned at the deadline). Choose an entity, for example the IT department's, to gather **all** these tickets there. Only someone allowed to modify the plugin configuration sets this, among their own entities; the reporter chooses nothing, and items and records keep their entity. GLPI only adds a person to a ticket (requester, observer, technician) if they have a profile on the ticket's entity: without a profile on the chosen entity, they do not see the ticket nor receive its notifications; their name is then written in the description so the team can get back to them. To hand over equipment from an arrival ticket ("Equipment handover" tab), the newcomer needs a profile on this entity.
- **CSR dashboard** (Assets > AssetSign > Fleet management, plus three cards for GLPI's native dashboard): manufacturing footprint of the fleet (with the share of items filled in), impact avoided through reuse (items used beyond their depreciation period, same calculation as the equipment passport), average age of the fleet and actual lifetime of decommissioned items, end-of-life channels over the last 12 months (donations, sales, destructions) and second-life rate. Only data actually entered: no average or estimate added.
- Full, timestamped history of every handover, with signature proof (IP address, date/time, document fingerprint).
- Accessories handed over (charger, bag, additional monitor...): configurable catalog, attachable to each handover with a quantity and a comment.
- Equipment brand and model automatically shown on the PDF when the information exists in GLPI.
- Company logo customizable by simply uploading a file from the administrator's machine: live preview of the final rendering even before saving. Useful for a GLPI instance shared between several companies/brands: each entity can have its own logo, and an entity (e.g. the root, or a subsidiary) can check "Force this logo on all child entities" to force the same logo across its whole descendance, including the sub-entities of its child entities: even if those have already uploaded their own logo.
- **Configuration export and import** (General tab > "Export or import the configuration"): downloads an entity's settings, default templates and logo as a JSON file, to reproduce the configuration on another instance (staging to production) or back it up before a change. Importing takes two steps: choose the file and the target entity, then review a **simulation** (settings that change, templates created or modified, logo replaced, report of what is skipped) and confirm before anything is written. Statuses and Fields plugin blocks are referenced by name and looked up in the target entity; a name that cannot be found is skipped and reported. Secrets (chat webhook address, signature provider configuration) are never exported: enter them again. The logo is checked as on upload (real PNG, JPG, GIF or WEBP, SVG rejected, at most 1 MB and 3000 × 3000 pixels). Export requires the configuration read right; import requires the update right (and the template rights to import templates). Each applied import is recorded in the GLPI event log and in `files/_log/assetsign.log`.
- **Charter of a template** (Setup > Dropdowns > handover templates, "IT charter" field): choose an active charter from the Assets > AssetSign > IT charters list.
  - **In the PDF**: a direct link if the charter is a knowledge base article or a GLPI document, its text otherwise. The charter's name, revision and fingerprint are always printed, to prove which version was signed. The signature page also offers the link.
  - **If the article or document changes between sending and signing**, the signed PDF shows both fingerprints.
  - **External person without a GLPI account**: they cannot open the link. The text of the article is copied; a document is identified by its name and fingerprint, so hand it over yourself.
  - **Templates from before the upgrade**: nothing changes. Their charter text is kept, can still be edited and is still printed in the PDF, with the charter address set for the entity, as long as no charter from the list is chosen.
  - A charter chosen in a template can be neither disabled nor deleted: choose another charter in that template first.
  - The configuration export identifies the charter by its name; on import, it is found again if it exists in the target entity.
- **Several IT charters** (Assets > AssetSign > IT charters): equipment responsibility, AI use, confidentiality... Each charter has a name, a revision (label and date) and content: its own text, a knowledge base article or a GLPI document (nothing is copied, and GLPI rights apply: someone who cannot read the article or open the document cannot sign, and the page tells them so; in the simplified interface, only FAQ articles are visible). When the charter changes, enter a new revision: everyone will have to sign it again, previous signatures stay in the history. Everyone finds their charters in "My equipment and documents", "My IT charters" block: link to the charter, current revision, signed revision and date (PDF), or a "Sign" button. The former single charter automatically becomes the first charter, with its signatures.
  - **Where**: the **Assets > AssetSign > IT charters** page lists the charters, their owner and their next review. The "IT charters" section of the setup only keeps the general setting of the entity and links to this page.
  - **Owner and next review** (optional): choose an active person who has access to the charter's entity, and a date. The owner receives an e-mail 30 days before this date, then another one if it has passed, only once at each step. The "Due for review soon" and "Review overdue" badges also show it in the list. The text is never changed automatically: review the charter, then enter a new date.
  - **Settings of a single charter**: periodic signature (in months), time to sign (in days) and automatic new signature when the charter changes. Without a choice, the charter follows the general setting. With its own period, the first campaign starts the next time the scheduled task runs, if none took place during that period.
  - **Overall compliance** (optional): in the charter form, section "People who must sign", choose all active users, one or more groups (with or without subgroups) or one or more profiles. Without this choice, nothing changes. The list of charters then shows "X of Y compliant"; a click opens the list of people.
    - *Compliant*: the person has signed the version in force, in any campaign. For the charter that predates multiple charters, a handover form signed by the person also counts, if it carries the text in force.
    - *Other statuses*: request pending, old version signed, never signed. A person ignored in a campaign of this version is counted separately, outside the rate, as in the campaign.
    - *Who is counted*: active accounts authorised in the charter's entity (and in its sub-entities if the charter applies to them), once each. The figure and the list cover the entities you can see; the page says how many.
    - *Have the missing people sign*: filter the list, tick people (or take all those who are not compliant and have no pending request), then "Prepare a campaign". Nothing is sent before "Launch the campaign". This campaign keeps the people you chose: synchronisation adds nobody else.
    - *With GRC Manager*: it shows the rate of the entity's latest campaign, not the overall compliance. After a catch-up campaign, it therefore shows that campaign's rate.
  - **"IT charters and specific terms" right** (Administration > Profiles > AssetSign tab: read, create, update, purge). On upgrade, only the profiles that could edit the plugin's setup receive it, in full. Grant it to other profiles if needed, for example read only.
- **Specific terms by equipment type** (Setup > Plugins > AssetSign, Signed sheets > Handover): a vehicle, a phone, a badge or a remote work computer can have its own commitments. Click **Add terms**, choose the equipment (a whole item type, or a precise type such as "Computer: Laptop"), then enter a title, a revision and a text. Five examples help you start (vehicle, mobile phone, remote work, badge, expensive equipment): adapt them and have them validated by your legal department, they are not legal advice.
  - The terms are added below the general terms of the **handover** sheet, on the signing page, in the PDF and on the paper version, **only once per type**, including the equipment handed over with the main item. A precise type comes before "all types", then the closest entity comes before its parents; they are not cumulated. Without any setting, sheets do not change.
  - **The text is frozen when the sheet is sent** (or when the paper version of a draft is printed). Editing, deactivating or renaming the terms afterwards changes neither sent sheets, nor signed sheets, nor their PDF. Terms already carried by a sheet can be deactivated but no longer deleted.
  - **New version**: enter a new revision. The "Attestation campaigns" page (Assignments menu) then offers to have it signed by the people who still hold the equipment and signed an earlier version. Nothing is sent without your click. The history of revisions and signatures is in Assets > AssetSign > IT charters, "Version history", then "Specific terms history".
  - They are exported and imported with the default templates; the equipment type is found by its name.
- Works with **custom assets** created in GLPI (Configuration > Custom assets), in addition to the standard types (computers, monitors, peripherals, phones): no plugin modification needed.
- Independent configuration per entity, with automatic inheritance (an entity with no setting of its own inherits from its closest parent entity).
- Interface available in French, English, Spanish, German and Italian (automatically detected from the recipient's GLPI account language for e-mails).
- Native GLPI dashboard: see the [Dashboard](#dashboard) section below.
- Dedicated **Assets > AssetSign > Assignments ("Record management")** menu: a cross-asset view of every handover/return (all equipment and recipients combined), with direct PDF download (unsigned and signed) and cancellation of one or several pending requests (individually or as a bulk action).
- Terms and conditions and IT charter can be enabled **independently** on each template (two checkboxes): a template can, for example, show only the charter, or neither section, with no need to empty out the text.
- A "Back to GLPI home" button is offered to the recipient once their signature is recorded (and on the error screen for an invalid/expired link), so they're never left on a dead-end page.
- E-mail subject and body automatically adapted to the record type (handover or return) via the `##remise.type##` tag: a single set of notifications for every type, instead of fixed text that always talked about a "handover" even for a return.
- Location tags in e-mail templates: `##assetsign.location##` (GLPI location of the equipment) and
  `##assetsign.user.location##` (location on the beneficiary's user record), empty when no location is set.
- Free, optional "Observations" field (disabled by default, can be enabled per entity): lets you note the equipment's observed condition, carried over to the PDF as long as the record isn't signed.
- **Equipment donation** and **equipment sale**: two additional workflows, can be disabled per entity, triggerable either manually from an equipment's Handover tab (dedicated "Create a donation record"/"Create a sale record" buttons), or **automatically by a status change** (like Handover/Return), from statuses the administrator chooses themselves. A Sale adds a price and a sale date, carried over to the PDF as soon as they're filled in: when the Sale is triggered automatically (price unknown at that point), the record simply doesn't reference it yet, and the price/date remain editable afterwards from the record.
- **Internal or external beneficiary** (Donation/Sale only): manual creation offers a choice: an existing GLPI account (the usual signed workflow, e-mail + on-screen signature), or a person/organization **outside the company** (free-text name and contact, no electronic signature required since a third party with no GLPI account can't log in to sign: the generated PDF then serves directly as proof). If a status change automatically triggers a donation/sale on equipment **with no assigned user** (no known internal recipient), the plugin can't create anything on its own but shows a message inviting you to create the record manually with the right recipient.
- **Visual condition report** (can be disabled per entity): 3 reference views (back, front, underside) always shown on the record as soon as the setting is active: a technician (from the admin record) **or the recipient themselves (from their signature page, before signing)** can click on them to drop a marker, with an optional description and severity, carried over to the PDF.
- **Free recipient remark**: an optional text field on the signature page, filled in by the recipient themselves before signing (e.g. reporting an issue noticed on receipt): carried over to the PDF under "Recipient remark", and visible read-only on the admin record.
- **Maintenance/preparation records**: an internal form (no recipient, no token, no e-mail) with a checklist of items fully configurable by the administrator (Configuration > Dropdowns) and a free comment: accessible from every equipment's Maintenance tab **and** directly from the record list (Assets > AssetSign > Maintenance > New record, with equipment selection). Each checklist item defines its own **input type** (checkbox, free text, or dropdown with options defined by the administrator): not just checkboxes. **Visual condition report also available on these records** (same setting as above): markers are dropped at creation time (a maintenance record is a frozen snapshot, never edited afterwards: unlike a handover, no later editing window is offered), then simply shown read-only on the record once created.
- **Maintenance record PDF, always generated** (Configuration > AssetSign > Maintenance): same layout as handover/donation/sale records (entity logo, identical style), downloadable from the record, the Maintenance tab, or the cross-asset list. **Optional technician signature** (checkbox, disabled by default): if enabled, a signature pad identical to a sale's appears on the creation form and becomes mandatory: but unlike a handover's recipient, the technician signs **directly on that same form, in a single request** (no token, no e-mail, no separate page, since they're already logged in). The signature proof (signer, IP address, PDF SHA-256 fingerprint, timestamp) is recorded and viewable on the record, just like a signed handover.
- **Real-time PDF preview** on the configuration and template pages: checking/unchecking a box or editing a text updates the displayed preview, even before saving: rendering strictly identical to the real PDF (same Twig templates, same data).
- **Settings organized by tab** (Configuration > AssetSign > Configuration): one tab per record type (General, Handover, Return, Donation, Sale, Extras, Maintenance), each with its own settings, its preview and a link to the template in use (Setup > Dropdowns): a single form, a single save despite the tabbed navigation.
- **Company name and PDF protection** (General tab): an optional company name shown next to the logo on PDF records, and a "Protect the PDF" checkbox that encrypts the generated document to prevent copying/editing in a reader that respects this restriction (viewing and printing always remain possible).
- **Document control header (ISO)** (General tab, disabled by default): a title block repeated at the top of every PDF page, expected by certified organisations: company, document type (free text, e.g. "Record"), document title, form code, revision and revision date, template creation date, "Page X of Y". The code, revision and its date are set in the template of each type ("Document control" block of the Handover, Return... tabs or of the template page): change the revision when the template text changes, it applies to every form generated afterwards. The preview on the right shows the title block before saving. Maintenance forms, attestations, departure summaries and campaign reports also carry the title block, without code or revision (they have no template). PDFs already generated do not change.
- **Title under the signature and PDF metadata**: under each signature appears the signer's GLPI title ("Title" field of the user record, e.g. "Support technician"), otherwise "User" or "Technician". Each PDF also carries metadata read by document management systems: title (document name), author (company name, otherwise the entity), subject (signer), creator "GLPI x - AssetSign y". The "Protect the PDF" checkbox forbids copying and editing without an opening password; the recorded SHA-256 fingerprint remains the integrity proof.
- **Technician of the form** (General tab, disabled by default): checkbox "the technician in charge of the asset, if set". When checked, the asset's "Technician" field sets the technician of the form (`{technicien}` template variable, notifications, drafts to send); without a technician in charge, or when unchecked, it is the person who generates the form.
- **Optional QR code on PDF records** (can be disabled, Extras tab): links directly to the matching record in GLPI, handy for finding it during a physical check of the equipment.
- **Printable QR code label on equipment** (can be disabled per entity, Extras tab: a setting separate from the one above): a button on the Asset Passport tab opens a dedicated page to print and stick onto the equipment; scanning it links directly back to that same Asset Passport tab.
- **Customizable currency symbol** (Sale tab): shown after the price on the PDF (`€` by default, changeable to `$`, `CHF`...): useful for any organization outside the euro zone.
- **"Send a test e-mail" button** (General tab): checks that e-mail sending works with the current configuration, without waiting for a real record to sign.
- **Version tracking** (at the top of the General tab): compares the installed version to the latest one published on GitHub, to immediately spot an environment still on an old version.
- **Configurable watermark on the live preview** (text + opacity, Extras tab): visually distinguishes an unsaved preview from a real PDF: never appears on the final document.
- **Document reference** (Extras tab, per entity, inherited by sub-entities): each form receives a readable reference when it is created, for example `RM-2026-000124` with the format `{prefixe}-{annee}-{seq}` and the prefix `RM`. Markers: `{prefixe}` (prefix), `{annee}` (year), `{mois}` (month), `{jour}` (day), `{seq}` (sequential number, configurable number of digits), `{type}` (REM handover, RES return, DON donation, VEN sale, DES destruction), `{aleatoire}` (6 random characters). The format must contain `{seq}` or `{aleatoire}`; apart from the markers, only unaccented letters, digits, hyphen and underscore are allowed. The next number can be edited, and "Restart at 1 every year" requires `{annee}` in the format. A live example is shown under the field. The reference appears on the PDF, in the comment of the GLPI document, in the asset history and in the list of assignments ("Reference" column, searchable). It is assigned once and for all, even to a form that is never signed; a number already issued is never issued again, even after lowering the next number or reinstalling the plugin (on uninstall, counters and the reference registry are archived in `files/_plugins/assetsign_document_references.json`, then restored on reinstall). Empty format (default): the reference is the internal ID of the form, as before; existing forms keep their reference. Tip: an entity with its own configuration has its own counter, give it a distinct prefix.

### What is **not** implemented yet

- **External signature provider** for a stronger electronic signature level (eIDAS "advanced"/"qualified"). Only the built-in on-screen signature is available today: it corresponds to a "simple" electronic signature level, not a cryptographic signature.
- Automated test coverage: deliberately partial today, to be extended as the plugin evolves (see [ARCHITECTURE.md](ARCHITECTURE.md#tests-automatisés)).

See also [ROADMAP.md](ROADMAP.md) for what's under consideration.

### "My team": the manager's space

**Disabled by default, because it shows personal data** (identity, equipment, signed documents) to people's manager. Before enabling it, check that the "Supervisor" field of user records is up to date and inform the people concerned, according to your organisation's rules.

- **Enable it**: Configuration > Plugins > AssetSign, General tab, "Open "My team" to managers". The setting that counts is the one of **the people's** entity, also used by child entities without their own setting.
- **Where**: "My equipment and documents" page (self-service or standard interface), "My team" box, and to the right of the AssetSign tabs for those who can open them. It only appears if there is somebody to show. No AssetSign right is needed.
- **What the manager sees**: last name, first name, administrative number and email of the active people whose **direct** manager they are; for each one, the current equipment and the signed documents (PDF). Intervention reports are left out: they describe a ticket. The PDFs are the original documents, signatures included.
- **What they do not see**: their reports' own teams, accounts that are disabled or outside their validity dates, and the people, equipment and documents of entities their profile cannot access. Everything is checked on every page and every download.
- **Declare a departure**: the manager gives the date. The usual departure file is opened, marked "Declared by the manager" with their name, along with the "Equipment recovery" ticket if that option is on. There is no approval step: **the person is immediately invited to sign the return**. The team can cancel the file (Assets > AssetSign > Assignments > Departure management). The account is not disabled and the equipment is not unassigned. A person without tracked equipment has nothing to return: the manager is told to contact IT directly.

### Condition report photos

On a **handover** or **return** record, the **Condition report photos** block is used to take
pictures of the equipment. On a phone, **Take a photo** opens the camera directly; **Or choose
photos** attaches several existing pictures. JPEG, PNG or WebP, 10 MB at most per photo, 12 photos
per record. Each photo is saved as a GLPI document of the record's entity; it is re-encoded on
upload, which removes the GPS position and the other camera metadata.

On the return record, the photos taken at handover (left, with a link to the handover record) and
those taken at return (right) are shown side by side, row by row, for an at-a-glance comparison.
Photos can be added or removed until the record is signed (AssetSign update right); once signed,
they no longer change. Someone who cannot read the handover record (another entity, for instance)
only sees the return photos.

The signed PDF lists the SHA-256 hash of each photo: it proves the photos attached in GLPI are the
original ones. To also print the photos in the PDF, tick **Print the condition report photos in the
signed PDF** in the entity configuration (off by default: the PDF gets heavier).

### Integrity check of signed proofs

Assets > AssetSign > Fleet management > **Integrity check of signed proofs**. Every week, the
`assetsignIntegrity` automatic action checks every signed sheet (or sheet awaiting
countersignature): the signed PDF or paper scan still exists in GLPI and on disk, its SHA-256 hash
matches the one recorded in the signature proof, and the document is still attached to the asset. A
sheet marked as signed without any PDF or proof is reported too, as is a PDF whose seal failed or is no
longer valid. The **Run the check** button runs
it immediately (AssetSign update right); the CSV export of the anomalies is evidence of the check
for an audit. Nothing is fixed automatically: open the sheet concerned to see what changed. The last
60 checks are kept, and each user only sees the part covering their entities.

### Sealing signed PDFs

Disabled by default. Configuration > Plugins > AssetSign > **General** tab > **Set up sealing**
(configuration update right). The settings apply to the chosen entity and to its sub-entities without
their own.

Each PDF signed on screen from a sheet (handover, return, donation, sale, destruction, intervention
report) is sealed with your organisation's certificate, as the very last step. A PDF reader then shows
whether the file has been changed since. Everything happens on the GLPI server, with no provider.

1. Prepare a **.p12** or **.pfx** file holding the certificate and its private key: RSA key of at least
   2048 bits, or elliptic curve. It can come from your internal authority or be purchased. If GLPI
   reports an old encryption, export it again and choose AES-256.
2. Import it with its password. GLPI checks the file, the key, the dates and the certificate usage, then
   shows its name, issuer and end date. The private key is encrypted with the GLPI key: it is never shown
   again, nor exported with the configuration. The password is not stored. Plugin backups keep the key
   in its encrypted form.
3. Click **Download a sealed test PDF** and open it in your PDF reader.
4. Tick **Seal every signed PDF**.

**What this seal is worth.** It follows the PAdES baseline profile, level **B-B** (ETSI EN 319 142-1), or
**B-T** with a timestamp. It commits the organisation: it does not replace the person's signature and is
not a "qualified" seal under the eIDAS regulation. With an internal certificate, a PDF reader may show
"unknown identity" until your authority is declared in it; changes are detected all the same. The
long-term levels (B-LT, B-LTA) are not produced.

**Timestamp (optional).** Enter the address of an RFC 3161 service: your own or a provider's. No address
is suggested, and nothing is called when the field is empty. At each signature, GLPI sends it a SHA-256
digest, never the document or a name. GLPI checks the reply (digest, certificate, signature) but not that
the authority is a recognised one: choosing it is up to you. The address follows the same rules as the
plugin's other calls (internal addresses refused unless allowed). Services that require credentials are
not supported.

**If something goes wrong.** The person's signature is never lost. If sealing fails, the signed PDF is
kept unsealed and the sheet shows it in red with the cause; if only the timestamp fails, the PDF is sealed
and the sheet says "no timestamp". These PDFs are not sealed afterwards. The home page of the plugin
administrators reports recent failures and the upcoming expiry of the certificate (30 days before,
adjustable). An expired certificate no longer seals.

Not sealed: scanned papers, maintenance records, movements, attestations and other documents.

### Bulk export of signed documents

To hand over all the proofs of a period at once (internal review, dispute, yearly archiving):
**Assets > AssetSign > Fleet management > Export of signed documents**. Choose the period, the document
types and, if needed, the entity, person, form type, signature (online or on paper) or item, then
**Export**. You can also tick forms in the list of forms and use the mass action
**Export signed forms (ZIP)**.

The archive holds the signed files, exactly as stored, and `index-des-preuves.csv`: for each
document, its reference, person, item, signature date and method, the recorded SHA-256, the SHA-256
of the file placed in the archive and the result of the integrity check. A missing file is reported
in the index.

Above 50 documents or 50 MB, the archive is built in the background (`assetsignProofExport` task)
and then offered on the same page, to you only. It is deleted after 7 days (configurable: plugin
configuration, Extras tab). The archive holds personal data: keep it as a confidential document.

### Software licences and consumables

A handover form can also list **software licences** and **consumables** already recorded in GLPI. Turn them on in Configuration > AssetSign > **Extras** tab (two checkboxes per entity, off by default).

- **Handover**: in the "Software licences and consumables" section of the form (or in the confirmation window), choose the item, the quantity for a consumable, then **Add**. When the form is sent, GLPI assigns the licence to the person and takes the consumables out of stock. A licence the person already had is not assigned a second time.
- **Rights and stock**: in GLPI you need the right to view licences or consumables to add them, and the right to update them for the assignment to be made. Without it, or when stock is too low, the item stays on the form and a badge says "Not assigned". Until the form is signed, someone with the right can click **Retry the assignment in GLPI**; after that, do it from the licence or the consumable.
- **Mistake**: removing the line or cancelling the form before it is signed undoes what this form had assigned. A form that expires, or is replaced because the equipment changes hands, undoes nothing.
- **Return**: the licences of the last handover that the person still has are carried over; you can add others among theirs. Tick "Returned" then **Save returned licences**: they are released on signature, not before. If you lose the right to update licences in the meantime, they are not released. Consumables are not returned.
- **Departure**: the departure file and its PDF list the licences of its forms. With the "Report a departure as incomplete…" checkbox (**Return** tab), the file and the list of departures show "Incomplete" while a licence is still assigned; signing for the equipment is not blocked.

The **licence key** never appears, neither on documents, nor in e-mails, nor in the history. A direct transfer from one person to another takes no licence or consumable.

### Remote return: parcel and tracking

For the equipment of a person working from home or on another site. Enable **Track the return of equipment** in Setup > AssetSign > **Return** tab (per entity, disabled by default), then fill in the return address, the packing instructions, the delays and the fleet manager.

1. **Request**: on a return form that has been sent, or on a departure file, "Return of equipment" block, choose the mode (in person, by parcel, on-site drop-off) and the expected date. For a departure, a single tracking covers the whole file. By parcel, the person receives an email with the instructions and the address.
2. **Send**: the person opens "My equipment and documents", "Equipment to send back" section, and enters the carrier, the tracking number and the date. They can correct them until reception. A technician can also do it for them.
3. **Receive and check**: click **Equipment received**, check each item on the return form, then click **Finish the check**. This is possible even if the person has already signed; the signed PDF does not change.
4. **Sign**: for a form returned by parcel, the technician who received the equipment signs last, after the check. A departure file has no technician signature: reception and check are recorded there with their date.

- **Reminders**: the person is reminded until the parcel is sent, by default 2 and 7 days after the expected date. If it has still not been received 14 days after the expected date (or after it was sent), the fleet manager and the technician are notified once. Messages are sent by the `assetsignReminders` automatic action and can be changed in Setup > Notifications. There is no reminder for a return in person or a drop-off.
- **Tracking link**: enter the https address of the carrier's tracking page, with `{tracking}` in place of the number. The plugin never calls a carrier: it only shows this link.
- **Pending returns** (Assets > AssetSign > Assignments): every return not yet checked, oldest first.

### Remote signature without a GLPI account

For a person who has no GLPI account (donation, sale or destruction with an external beneficiary) or who
cannot log in. **Off by default**, per entity and per sheet type: Configuration > AssetSign > Additional
signatures.

1. On the sheet, in the **Remote signature without a GLPI account** block, click **Send the link**. It goes
   to the contact address of the sheet, or to an address of the GLPI account: it cannot be typed by hand.
   You never see the link.
2. Call the person on a number you already know, click **Show a code to give** and read out the 8 digits.
   The code is valid for 30 minutes and is shown only once.
3. The person opens the link, enters the code, reads the PDF, ticks the acceptance box and signs.

- **One link = one signature.** It expires after 3 days (1 to 14) and stops working as soon as the sheet is
  signed, cancelled or delegated, when you send a new link, or with **Revoke the link**.
- **5 wrong codes lock the link**: send a new one. Too many failures from one IP address block it for 15
  minutes.
- **Code by e-mail** (option): the page offers to send it to the same address as the link. It is simpler,
  but only proves access to that mailbox.
- **Proof**: the signed PDF and the "Signature proof" section state how the identity was checked. The **Link
  log** keeps every action: link sent, code, document shown, signature, refusals.
- **You need** e-mail notifications enabled and a GLPI address in `https://`. Behind a reverse proxy, GLPI
  must receive the visitors' real IP address, otherwise they share the same limit.
- The person is not logged in to GLPI and does not receive a copy of the signed PDF: send it if needed.
  Sheets of a departure file are still signed from that file.

### Loans of reserved equipment

Reservations stay in GLPI (Tools > Reservations). The plugin reads them, and never changes them, to have a **loan form signed at pick-up**. Turn it on in Configuration > AssetSign > **Handover** tab (one checkbox per entity, off by default).

- **At pick-up**: open the reservation and click **Prepare the loan form**, or go through Assets > AssetSign > Handovers > **View loans** (current reservations and those of the next 7 days). Check the beneficiary, the equipment and the return date, then **Send for signature**, or **Complete it first (draft)** to add accessories. The equipment is assigned to the person in GLPI; you need the right to update it.
- **One reservation, one form**: the button then leads to the existing form. If that form is cancelled or expires, a new one can be prepared.
- **Equipment not returned yet**: while it is assigned to someone else, or already on loan, the page says so and no form is created.
- **Reservation changed afterwards**: the form does not change by itself. Extended or shortened: **Use the reservation date** updates the form (a document already signed stays as it is). Deleted: the loan goes on with the date on the form. Another beneficiary or other equipment: cancel the form if it is not signed, otherwise do the return.
- **On return**: on the planned day (or a few days before, configurable), a **Prepare the return** button appears on the form and in the list of loans. Nothing is created or closed without your click. "Signature on return" (**Return** tab) is also needed.

The page shows all current loans, reserved or not, and the **overdue** ones. The reminder e-mail and the overdue ticket are those of temporary loans (**General** tab).

### Handing over equipment to a newcomer without an account

To prepare the form of someone who arrives before their GLPI account exists. Enable it per entity in Setup > AssetSign, **General** tab, **Prepare a newcomer's form before their GLPI account is created** (disabled by default).

1. **Prepare**: Assets > AssetSign > Handovers > **New handover**, choose the item, then **Newcomer without an account**. Enter the first and last name and click **Prepare the form**. The item must be free.
2. **Wait for the account**: the form shows the **Waiting to be linked** badge with the number of days elapsed. A counter at the top of the list opens all these forms. It can be neither sent nor signed, not even on paper.
3. **Link**: once the account exists, open the form. Accounts with a similar name are suggested, none is chosen in advance; you can also search for another one. Check that it is the right person, tick the confirmation and click **Link to this account**. The item is assigned to them in GLPI and the name you typed is erased.
4. **Send**: read the form again, then send it for signature like any other.

- **The person is no longer coming**: the **Arrival cancelled** button moves the record to the trash bin and erases the name you typed.
- **Two people with the same name**: nothing is ever linked automatically, the choice is yours. The login of each account is shown.
- **Account missing from the list**: it must be active, within its validity dates and have a profile in the entity of the form.

### Charging equipment usage back to departments

Assets > AssetSign > Handovers > **Chargeback** counts the days each item was used, department by department, from the signed forms. You need the right to read handovers, and only your entities are counted.

1. Choose the period (the previous month is suggested) and an entity if needed, then click **Calculate**.
2. Look at the **To check** rows: the item is no longer assigned to the person in GLPI, but no return has been signed. It therefore keeps counting.
3. **Export the totals** or **Export the details** (CSV): same calculation as on screen. Apply your rates in the file; the plugin knows none.

How days are counted:

- **Handover and return**: the handover day counts, the return day does not. Handed over on the 5th and returned on the 8th: 3 days.
- **Current handover**: it counts until the end of the period, or up to and including today if the period is not over.
- **Department**: the person's default group, or their only group if they have a single one. Otherwise the days go to **No department** and are not shared out. If the entity reads the department from an account field (see "Charging equipment to the department's budget"), the department recorded on the form when it was signed is used.
- **Change of department**: days are split using the history of the user record; the day of the change counts for the new department. If that history has been purged, everything is counted for the current department.

Beneficiary names only appear if you tick **Add the beneficiary's name**. Each export is recorded in the GLPI logs (Administration > Logs).

### Comparing equipment with what is expected

An **equipment profile** says what equipment a person or a location should have: a laptop and a phone for a director, a screen and an access point for a meeting room. AssetSign then compares it with the assets in GLPI. As long as no profile exists, nothing is displayed.

![Expected equipment page: people compared with their profile](docs/screenshots/dotations.png)

1. **Create the profile**: Setup > Dropdowns > AssetSign > **Equipment profiles**. Choose the entity, "User" or "Location", then add one line per expected item: the type ("all types" of computer, or "Laptop" only) and the quantity. GLPI custom assets are offered too. A profile without any line means: no equipment expected.
2. **Choose it**: **Expected equipment** tab of a user or a location. For several at once, tick them in the list of users or locations, then Actions > **Update** > **Equipment profile**; "None" removes the profile. The list of profiles shows what each one describes, whether it is active, and opens the users or locations that have it in one click.
3. **Follow up**: Assets > AssetSign > **Expected equipment**. For each profile, how many are compliant, how many are missing equipment, how many have too much. Click a number to see the list, filter by name, profile, grouping (with the ones it contains, if the option is enabled), result or group, then export to CSV. The "?" next to "Equipment profiles" explains how the result is calculated.
4. **Correct**: **Assign** opens "New handover" for this person, with the assets in stock among what is missing. Nothing is assigned automatically.

Everyone who has a profile sees it in "My equipment", next to the number of assets, with an icon: compliant, compliant with exception or not compliant.

#### Knowing who shares an office

1. In an equipment profile that describes a **location**, fill in **Expected number of people in this location**: 1 for an individual office, 2 for a shared one, 0 for a storeroom. Empty: no check.
2. Open Assets > AssetSign > **Expected equipment** > **Locations**. The **People** column lists those who have this location in GLPI and gives the gap: "1 person too many", "2 free places" or "Expected number". The **Expected equipment** tab of the location and the CSV export say the same.

This gap does not make a location "not compliant": the result is only about equipment. A person you cannot see in GLPI is counted without being named.

#### Granting an exemption

An exception is accepted for a while, for instance until a delivery? An **exemption** makes the person or the location "Compliant (with exception)", in green, until a deadline.

1. **Grant it**: **Expected equipment** page, **Exemption** button of the row, or **Expected equipment** tab of the record. Write the reason and the duration in days. The button only appears for a person or a location that is not compliant.
2. **Follow it**: the deadline and the reason are shown in the list, on the record and in the CSV export. What is missing and what is extra stay displayed. The "Compliant (with exception)" filter lists all running exemptions. In "My equipment", the person sees the result and the deadline, not the reason.
3. **End**: at the deadline, the real result comes back by itself. To stop earlier, open the exemption, then **Withdraw this exemption before its deadline**, with a reason. The history keeps who granted or withdrew it, when and why.

![Exemption granted to a person](docs/screenshots/derogation.png)

- **Longest duration**: in the equipment profile, **Longest duration of an exemption (days)**. 90 by default, 0 to forbid exemptions, 1825 at most. A change does not affect exemptions already granted.
- **Right**: "Expected equipment - Exemption", "Create" box (Administration > Profiles > AssetSign tab). It allows granting and withdrawing; reading assignments and the person or the location is also required. On installation, only administrator profiles have it; on upgrade, so do those that can edit the plugin's setup.
- **Change of profile**: an exemption applies to a single equipment profile. Changing or deleting that profile ends it; it does not come back if you choose the old one again.
- **Compliance rate**: it includes running exceptions; their number has its own column.

What counts:

- **For a person**: the assets whose user in GLPI is this person ("User" field), loans included.
- **For a location**: the assets placed exactly in this location and without a user. A box in the profile also counts those that have a user.
- **People of a location**: the active accounts that have this location in their GLPI record (not those of a sub-location). See "Knowing who shares an office".
- **Not counted**: the trash bin, templates and the statuses set as out of the fleet. An asset under repair counts.
- **Never twice**: an asset first meets the line of its specific type, then the "all types" line. The rest is "extra", for the types expected by the profile and those AssetSign manages in the entity of the asset.
- **No profile**: counted separately, never "not compliant".

Rights: the page requires reading assignments and users (or locations); choosing a profile requires updating them. An asset you cannot see in GLPI is counted without being named, and the line says so. The choice of the profile is recorded in the history of the user or location; it disappears with the account or the location and contains no name.

### Grouping locations and people by division or department

A **grouping** gathers locations and people under a division, a department or a project, on several levels: "IT", then "Projects" and "Operations" inside it. AssetSign then counts what each one has: locations, people, assets and value. Per-entity option, disabled by default: Setup > Plugins > AssetSign > General > **Group locations and people by division or department**.

![Groupings page: locations, people, assets and value](docs/screenshots/regroupements.png)

1. **Create the groupings**: Setup > Dropdowns > AssetSign > **Groupings**. Give a name, a parent grouping if needed, a **manager** and a **color** for floor plans (optional). Tick "Child entities" to use it in the child entities too.
2. **Choose them**: **Grouping** field of a location or a user, then **Save**. For several at once, tick them in the list, then Actions > **Update** > **Grouping**; "None" removes it. A location or a person has only one grouping.
3. **Follow up**: Assets > AssetSign > **Groupings**. Click a number to see the list, or a name for the detail by asset type. Filter by entity or type, then export to CSV.

**A location without a choice takes the grouping of the location that contains it.** So you only set a building or a floor, not every office. The location says where its grouping comes from; a choice made on an office comes before that of the building. A person inherits nothing, neither from their location nor from their manager.

What counts:

- **An asset counts only once**: in its user's grouping, otherwise in its location's. The list shows which of the two reasons applies.
- **Two numbers**: the one of the grouping alone and, if it contains others, the one "with children".
- **Without grouping**: a separate row, to see what is left to sort.
- **People**: active accounts. The assets of a disabled account still count in its grouping.
- **Assets**: the same as in "Quantities and stock", so without the trash bin, templates and assets out of the fleet.
- **Value**: the purchase price in the **Management** tab of the asset, added up by currency. An asset without a price is reported separately, never counted as zero. The residual value is added if an entity uses it.

When something changes:

- **Deleting a grouping**: its child groupings move up one level, and its locations and people no longer have one. To **merge**, GLPI offers on deletion to replace it with another: everything is then moved there.
- **Permanently deleting a location or a person** removes its choice. If the person managed a grouping, it stays, without a manager.
- **Transferring an asset** to another entity: it still follows its user, otherwise its location. GLPI recreates the location in the other entity: choose its grouping there.

Rights: the page requires reading assignments. Locations, people, assets and values are only counted if you can read them in GLPI (Management tab for values), so two people may see different numbers. Choosing a grouping requires updating the location or the user, and the choice is recorded in its history.

### Tracking access badges

A badge is handed over and returned with a signature, like a computer. AssetSign also records what the badge opens and reminds you to remove that access when needed. Per-entity option, disabled by default: Setup > Plugins > AssetSign > General > **Track access badges**.

**AssetSign sends nothing to your access control system**: you make the change there, then confirm it in GLPI.

![Access of a badge, in the Handovers tab](docs/screenshots/badge-acces.png)

1. **Choose the asset type**: pick the custom asset that stands for your badges, or click **Create the "Access badge" type**. This button creates the type in GLPI and turns tracking on. Only your profile then has rights on the badges: give them to the other profiles with **Rights and fields of this type**.
2. **Create the access profiles**: Setup > Dropdowns > **Access profiles**, for example "Technical area" or "2nd floor offices".
3. **Create the badges** in the Assets menu. Put the number in "Serial number", not in the name.
4. **Give the access**: badge record, **Handovers** tab, **Badge access** block. The end date is optional. The access appears on the handover sheet and on the signed PDF.

When to remove the access:

- **Someone leaves**: the departure record lists their badges and what each one opens. Once the access is removed, tick **Access removed in the access control system**, then **Confirm**: your name and the date are kept. You can do this before the badge comes back.
- **Loss or theft**: **Report as lost** or **Report as stolen** on the badge. A loss or theft reported by the person in "My equipment" does it too.
- **End date passed**: only the access past its date has to be removed.

**Badges to deactivate**: Assets > AssetSign > Assignments > **Departure management**, **Badges to deactivate** button. The list gathers badges that are lost or stolen, missing on return, returned without confirmation, held by someone who has left, or with an access past its end date. **Export as CSV** gives the file for the access control team.

![Badges to deactivate](docs/screenshots/badges-a-desactiver.png)

Good to know:

- **Confirmation ticked by mistake**: **Cancel this confirmation**, in the badge tab, as long as the badge has not been handed to someone else.
- **Badge handed to another person**: an earlier confirmation no longer counts, so you confirm again at the next return.
- **Sheet already signed**: its access no longer changes, even if you edit the badge.
- **Badge permanently deleted**: its access and confirmations are deleted too. The trash bin keeps them.
- **Areas and security of the premises**: these are managed in GRC Manager, not here.

Rights: editing the access, reporting a loss or confirming a removal requires update rights on assignments and on the badge. In the list, everyone only sees the badges they can open in GLPI. The badge number is shown in full to people who can read the badge and to the person who holds it; elsewhere (tickets, messages), only its last three characters appear.

### Placing equipment on a floor plan

The **Floor plan** tab of a location shows where the equipment is: upload the image of the floor, then place on it the computers, printers and access points of this location and of the locations it contains. Per-entity option, disabled by default: Setup > Plugins > AssetSign > General > **Place equipment on a floor plan of the premises**. You also choose there which types of equipment are shown.

![Floor plan: placed equipment and open tickets](docs/screenshots/plan-lieu.png)

1. **Upload the plan**: open the location (Setup > Dropdowns > Locations), **Floor plan** tab, choose the image, then **Upload the floor plan**. One plan per floor works best.
2. **Place the equipment**: turn on **Edit positions**, then drag an item from the "To be placed" list onto the plan. The position is saved at once.
3. **Without a mouse**: choose the item in the list, enter its position in % from the left and from the top, then **Place here**. A selected marker can also be moved with the arrow keys.
4. **Search**: type the name of a person or an item; the matching markers are highlighted.
5. **From the equipment record**: the **Locate on the floor plan** link opens the plan on its marker. If the item is not placed yet, the link becomes **Place on the floor plan**.

An item with an open ticket has an orange marker, with an icon and the number of tickets.

Good to know:

- **Formats**: PNG and JPEG; WebP only if the server's PHP can read it (the page lists the accepted formats). At most 10 MB and 24 million pixels, or less if the server limits uploads further.
- **SVG and PDF are refused**: an SVG file can contain code that would run inside GLPI. Export the plan to PNG from your drawing software.
- **Replacing the plan** keeps the positions. If the new image is framed differently, a message asks you to check them.
- **Equipment moved** to another location or put in the trash bin: its marker disappears. It comes back to the same place if the item returns to the location. A permanent deletion erases the position.
- **Plan of a floor, equipment in an office**: if the office has no plan, the plan of the floor is used.

#### Showing where an office or an area is

Upload the plan to the floor: the areas and offices it contains show it in their **Floor plan** tab, however many levels there are. A box says which location the plan comes from. A plan uploaded to the office itself takes precedence; if you delete it, the plan of the floor comes back.

![Office outlines on a floor plan](docs/screenshots/plan-contours.png)

1. Open the office, **Floor plan** tab, then **Draw the outline of this location**.
2. Click or tap each corner of the office on the plan, then drag the points to adjust them. **Start from a rectangle** is quicker for a simple room.
3. **Save the outline**. You can change or erase it later, also from the "Locations on the floor plan" list.

**All the offices of a floor in a row**: on the record of the floor, **Floor plan** tab, open **Locations to draw**. Locations without an outline come first, at every level; the search narrows the list. Choose a location, trace it, then **Save and draw the next one**. The list only offers the locations you can change.

!["Locations to draw" list on the record of the floor](docs/screenshots/plan-lieux-a-dessiner.png)

With the keyboard: **Add a point**, arrow keys to move it (Shift: faster), Delete to remove it, Escape to discard.

- **Clicking an outline** opens the record of the location. **Show location names** writes the name inside each outline; this choice is kept in your browser.
- **Equipment**: the record of an office only shows the equipment of that office, at the same place as on the plan of the floor. The full plan is on the record of the floor.
- **Plan replaced**: outlines are kept, check them. **Office moved** out of the floor: its outline disappears from the plan, and comes back with it.

Rights: drawing an outline requires the same rights as uploading a plan to that location. Everyone only sees the locations they can access in GLPI.

#### Showing expected equipment and groupings on the floor plan

![Floor plan: locations that are not compliant, without expected equipment, and grouping colors](docs/screenshots/plan-dotation-regroupements.png)

On the record of the location that has the plan, **Floor plan** tab, open **Display of this floor plan**. Three options, disabled by default, are set for each plan and apply to everyone who opens it:

- **Flag locations whose equipment is not compliant**: a red icon inside the outline of the location, next to its name. The result is that of the **Expected equipment** page; a location covered by an exemption is not flagged.
- **Highlight locations with no expected equipment defined**: highlighting, dashed line and "?" icon. A disabled profile counts as no expected equipment, and the list says so.
- **Color locations by grouping**: each outline takes the color of its grouping, semi-transparent. The color is chosen in the grouping (Setup > Dropdowns > AssetSign > **Groupings**, **Color on floor plans** field). An office follows the grouping of its floor or building.

A greyed-out option says what to do first: create an equipment profile for locations, or enable groupings.

- **Legend**: above the plan, with the number of drawn locations of each kind. A grouping without a color keeps the blue of the other outlines; a link lets you choose one.
- **Without a mouse, or without telling colors apart**: the "Locations on the floor plan" list says the same for each location, with a link to its expected equipment. A screen reader also announces it on the outline.
- **Area that contains drawn offices**: its color stays pale, so that it does not mix with those of the offices.
- **Printing**: colors, icons and the legend are kept.

Rights: choosing the display requires the same rights as uploading the plan. Everyone only sees the locations, profiles and groupings they can access.

#### Locating equipment or a person's office

A button opens the floor plan on the right office, as soon as this location has an outline on a plan:

- **Equipment record**, AssetSign tab: **Locate the equipment** (location of the item) and **Locate the person's office** ("Location" field of its user's record).
- **User record**, AssetSign tab: **Locate the person's office**.
- **"My team"**, in self-service: **Locate**, to the left of "Equipment and documents".

![Office you are looking for, highlighted on the floor plan](docs/screenshots/plan-localiser.png)

The location you are looking for has a thick outline and a pin with its name, placed beside the equipment; it is also marked "Location you are looking for" in the list of locations.

**No button?** Check that the "Location" field is filled in, that the outline of this location is drawn, and that you can access this location, the one of the plan and, for a person, their record.

**What a manager sees**: the image of the plan, the name and the outline of the person's office, nothing else. The equipment and the other locations are not sent. No right on locations is needed, and the "My team" rule is checked on every display, image included. Anything written on the image itself remains visible: upload a plan without people's names.

Rights: viewing the plan requires reading assignments and the location; uploading, replacing or deleting it requires updating both; placing an item requires updating assignments and this item. Each person sees only the equipment and tickets they can open in GLPI, so two people may see different markers. The image is also a GLPI document, subject to the rights on documents.

### Asking everyone to confirm their office

An "Office confirmation" campaign asks each person whether the location in their GLPI record really is their office. It is offered when the "Place equipment on a floor plan of the premises" option is on. No signature is requested.

![A person checks their office, outlined on the floor plan](docs/screenshots/campagne-bureau.png)

1. **Launch**: Assets > AssetSign > Assignments > Attestation campaigns, "New campaign", type "Office confirmation". Choose the entity, the groups or profiles and the deadline. Every active account in the scope receives the request, even without equipment.
2. **Answer**: the person opens the link they received, or "My documents to sign". They see the full name of their location and, if its outline is drawn, only their own office circled on the floor plan, without equipment or other people's names. They click **This is my office**, or **This is not my office** to choose the right one or describe it.
3. **Correct**: the GLPI record does not change by itself. In the campaign follow-up, **Apply to the GLPI record** saves the proposed office; this requires the right to update the person's record. An office that was only described is corrected by hand in the record.

The follow-up and the CSV export show, for each person:

- **Confirmed**, **To correct**, **Corrected** or **No answer**;
- **No outline on the floor plan**: the person can answer from the name of the location; the outline is still to be drawn. A record without a location is flagged too, and the person is invited to propose their office;
- **Location changed since the answer**: the location in the record is no longer the one the person saw.

Reminders, closing, adding or removing people and synchronisation work as in the other campaigns. A recorded answer is not signed evidence: it is not part of the evidence export.

**Directory (LDAP)**: if GLPI takes people's location from the directory, correct it there too. Otherwise the next synchronisation restores the old location, and the follow-up goes back to "To correct".

### Charging equipment to the department's budget

When a handover is signed, the budget in the item's **Management** tab becomes that of the person's department. When a return is signed, it goes back to the stock budget. Per-entity option, disabled by default: Setup > Plugins > AssetSign > General > **Set up budgets**.

1. Tick **Update the asset's budget on signature** and choose **where to read the department**: the person's GLPI group, or a field of their account (category, title, administrative number). That field is usually filled in by the directory. Avoid a field holding a number specific to each person.
2. Choose the **stock budget**. Without one, the budget of returned items does not change.
3. Add one line per department with its budget. Several departments can lead to the same budget.

You only see the budgets and departments your profile allows you to read. An entity without its own settings uses those of its parent entity. These settings are not part of the configuration export.

- **What the form shows**: the **Department budget** block gives the department, then the budget and the result for each item. The department is kept on the form when it is signed: a later change of department does not alter it.
- **Who needs the right**: the person who sends the form must be able to edit the item and its financial information. The right is checked on sending, item by item. The person who signs does not need it. For a form signed on paper without being sent, it is the person who attaches the signed document.
- **Form sent automatically** (scheduled task, inventory): nobody sent the form, so no budget is changed. The form says so.
- **Unknown department, or department without a budget**: nothing is changed or blocked, the form is signed as usual.
- **Item declared missing**: its budget does not change.
- **Return by parcel or drop-off**: the budget changes once the return has been checked.
- **Direct transfer between two people**: the item moves to the new holder's budget after both signatures, without going through stock.
- **Form cancelled or refused**: no budget changes.
- **History**: the item's history gives the old and the new budget, the form number and the person who sent it.

### Having a disposal approved

To have a manager agree before a donation, a sale, a destruction or a decommissioning. Enable it per entity in Setup > AssetSign > **Leaving the inventory**, **Approval** tab (disabled by default): tick the disposals concerned, then choose the person or group who approves. The approver needs the right to approve requests in their GLPI profile.

1. **Propose**: on the item, **Handovers** tab, "Disposal to be approved" block, choose the disposal, enter the reason, then click **Propose the disposal**. GLPI creates a ticket, links the item to it and requests its approval. Your profile must allow you to create a ticket and request its approval.
2. **Answer**: the approver receives the GLPI approval notification and answers in the ticket. A refusal needs a reason. The person who proposed the disposal cannot answer, even as a member of the group.
3. **Create the record**: once approved, the "Create a … record" button appears on the item. One approval allows a single record; if it is cancelled or expires, the approval can be used again. The record is linked to the ticket.

- **Status change**: if a status of the item usually creates the record, nothing is created until the disposal is approved; a message says so.
- **Decommissioning**: it has no record. The plugin only sets the decommission date of the Management tab after approval, through the item's status or the **Save the decommission date** button.
- **History**: the request, the answer and the disposal are in the history of the item and of the ticket, and in Assets > AssetSign > Exit and seizure > **Disposal requests**.
- Deleting the ticket or its approval closes the request: a new one must be proposed.

### Quantities and stock

Assets > AssetSign > Fleet management > **Quantities and stock**. The table counts your assets by type
and by location (or by entity, and by model if you tick the box): in stock, assigned, on loan,
overdue loans, in repair, other. Each asset is counted in a single column, except overdue loans,
already included in the loans. **Click a number** to see the assets concerned; the CSV export saves
the table. Further down, the accessories of the AssetSign catalogue: handed out, returned and not
returned.

To be warned before running out: plugin configuration, **Extras** tab, **Quantities and low stock**
section. Choose a type and the quantity at which to notify, then the people or groups to notify. The
stock counted is that of the entity and all its sub-entities. The `assetsignStockAlerts` automatic
action checks every day and sends a single e-mail per drop (GLPI notifications must be enabled).
Types at their low threshold are shown at the top of the page, with **Prepare a ticket**: the
restocking ticket is pre-filled and only created if you save it.

### Fleet renewal

**Assets > AssetSign > Fleet management > Fleet renewal** lists the devices whose depreciation ends within the
chosen period, with the budget per year and a CSV export of the whole list.

![Choosing the devices to renew](docs/screenshots/renouvellement-parc.png)

To open a change ticket:

1. Filter the list (name, serial number, user, type, year). "Hide devices already in an open change" avoids taking
   the same one twice.
2. Tick the devices. Your choice is kept from one page and one filter to the next; the ticked names stay above the
   list and can be removed with one click.
3. Click "Create the change with the ticked devices". Each device is linked to the change.

**Maximum per change**: 10 by default, from 1 to 100 (Setup > Plugins > AssetSign > General tab, "Maximum number of
devices per change ticket"), per entity. Beyond it, the creation is refused with an explanation and your choice is
given back. GLPI links devices one at a time: a high number makes the creation longer.

**Monthly change** (optional, same tab): it takes the oldest depreciation ends, up to the same maximum, leaving out
devices of an open change. The text of the change says how many other devices remain to be renewed.

### Physical inventory by scanning QR labels

Assets > AssetSign > Fleet management > **Physical inventories**. Create a campaign for a location
(a room, a floor; its sub-locations are included when the box is ticked), then open it on a phone or
tablet: **Start the camera** and point it at the QR labels printed by the plugin. Each recognised
item is added to the list at once; an item without a label can be typed in (serial number,
inventory number or name). The camera requires an HTTPS connection; decoding happens in the
browser, nothing is sent anywhere but GLPI.

Before scanning, choose **where you are**: the list offers the campaign location and, when the
campaign includes them, its sub-locations. It is saved with every scan (camera included) and stays
selected until you change it. An item that GLPI places outside this location and its sub-locations
is classified *At another location*, even if it is still within the campaign scope. If you keep the
campaign location, its whole scope is accepted.

The **reconciliation report** classifies each item: *Found* (scanned, stored in this location in
GLPI), *At another location* (scanned here, but GLPI places it elsewhere), *Missing* (expected in
this location, not scanned), *Extra* (a code matching no item of your entities). The CSV export is
the inventory evidence; **Close the campaign** freezes the report. The plugin never changes the
fleet: fix the gaps from the item's form. Only items of your entities are taken into
account.

- **Filter the report**: one filter per column (result, item, serial number, location in GLPI, scan
  location, scan), ignoring accents and case. Filters stay in place while you scan. The CSV export
  always contains every row.
- **Delete a row** (typing mistake): the bin at the end of the row, with a confirmation, while the
  campaign is open and with the update right. An expected item becomes *Missing* again and can be
  scanned again. The row stays visible below the report, under "Rows deleted from the report", with
  the person's name and the date. A *Missing* item has no bin: it was not scanned.
- **Rename a campaign**: "Rename" button next to its name, whether the campaign is open or closed. Scans and report
  do not change.
- **Delete a campaign** (a trial, for example): "Delete this campaign", at the bottom of its page. If it is closed or
  contains scans, the page says what disappears, offers the CSV export and asks you to tick a box. The deletion is
  permanent and recorded in the GLPI logs; the items' records do not change.
- **Rights**: "Physical inventories" row (Administration > Profiles > AssetSign tab). "Read" to view and export;
  "Update" to create, rename, scan and close; "Delete permanently" to delete a campaign. On upgrade, each profile
  keeps the read and update access it had through the assignment rights; only administrator profiles and those that
  can change the plugin setup receive the deletion. Others get it when an administrator ticks it.

### Working offline with the mobile app

The technician installs AssetSign on a phone, tablet or computer and keeps working where there is no network. Per-entity option, disabled by default: Setup > Plugins > AssetSign, **General** tab, "Offer the mobile app, usable offline". The page is then in **Assets > AssetSign > Mobile**, for profiles that can edit assignments.

**Before you start: HTTPS.** Browsers only allow offline work when the GLPI address starts with `https://`, with a certificate the device trusts. Otherwise the page explains it, and the rest of the plugin works as usual.

![Mobile page: sending, choosing what to take, installation](docs/screenshots/mobile-page.png)

1. **Install (optional)**: **Install on this device** button, or the browser menu on Android, or Share then "Add to Home Screen" on iPhone and iPad.
2. **While online, choose what to take**: tick the open physical inventories and the handover or return sheets that are not signed yet. To prepare new sheets, search for the equipment and add the people to hand it to. Then **Keep on this device**.
3. **Offline, open the app**: the "AssetSign offline" screen appears. In an inventory, scan the labels or type a number. On a sheet, write the notes, tick the checkpoints, place the damage markers and take the photos; square markers are the ones already in GLPI. Everything is kept as you go. When the network is there, **Back to AssetSign in GLPI** leads back to the Mobile page.
4. **Back online, send**: when the network is back, the app tells you; click **Send now**, or **Send to GLPI** in **Assets > AssetSign > Mobile**. GLPI checks every entry: your rights, the entity, the state of the sheet or inventory.

![Offline entry on a phone](docs/screenshots/mobile-hors-ligne.png)

**Prepare a sheet offline**: **Prepare a sheet**, then the equipment, **Handover** or **Return**, and the recipient for a handover. A return is in the name of the person who has the equipment in GLPI. When you send, GLPI assigns or takes back the equipment and creates the sheet **as a draft**: nothing is sent to the person. A link opens each sheet created; check it, complete it, then send it or have it signed. One sheet per piece of equipment and per trip.

![Preparing a sheet offline](docs/screenshots/mobile-preparer-fiche.png)

**Check a return offline**: on a return sheet you took, note each piece of equipment as returned, missing or damaged, with a comment, and tick the accessories returned. When you send, GLPI applies the same rules as on the sheet: equipment back in stock, ticket for missing equipment if the option is on. Licences and consumables are checked on the sheet, online.

**Sending without a click**: tick "On this device, send my entries by themselves when the network is back" on the Mobile page. The app must be open on screen; nothing is sent while an entry is open, and a conflict always waits for your choice. The choice only applies to this device and is erased when you sign out.

**Connection lost while sending**: just start again. An entry already received is not saved a second time.

**Sheet or equipment changed in the meantime**: nothing is overwritten. If a colleague handed the equipment to someone else, the sheet is not created until you confirm it. The page shows your entry and the GLPI version side by side, and you choose. A refused entry (closed inventory, signed sheet, right removed) stays on the device with the explanation.

**Dates**: the official date is when GLPI receives the entry. The device time is noted next to it, in the inventory report and in the history of the sheet, marked "not certified".

**What the device keeps**: the name and locations of the inventories taken; the number of the sheets, the name and serial number of the equipment, the notes, checkpoints, damage markers and return check; for the sheets to prepare, the name, serial number and current user of the equipment added, and the names of the people added; your entries and photos until they are sent; your account number and the texts of the screen. On the sheets taken, not the name of the person receiving the equipment; no password, no GLPI page.

**When it is erased**:
- after the configured period (7 days by default, 30 at most), unsent entries included;
- when you sign out of GLPI (a message warns you if entries remain);
- when another account signs in to GLPI on this device, including when an administrator impersonates a user;
- with the **Erase the data on this device** button;
- when the option is removed from every entity, the next time an AssetSign page is opened.

A session that expires by itself erases nothing, so that offline work is not lost. Offline, GLPI cannot check who is holding the device: lock it with a code, and remove the inventories and sheets you no longer need from the list on the page.

**Signing requires the network.** The person must see the exact document they sign, and the proof (PDF fingerprint, date) is computed by GLPI. Offline, fill in the condition report, send it, then use **Have it signed on site**.

### Chain of custody of a seized item

When a computer, a phone or a disk is taken from its user for a security incident or an
investigation, open its **chain of custody** from the **Chain of custody** tab of the item, of the
ticket or of the security incident (when the GRC plugin is installed): date and time, reason,
observed condition, seal number, photos, storage location. The person handing the item over and the
person receiving it **both sign on the screen**; a person without a GLPI account (external
investigator, contractor) is entered by name.

Each **transfer** (from A to B, with the new storage location) and the **closure** (return to the
user, retention or destruction) are signed the same way from the record. A recorded step can no
longer be changed and the record cannot be deleted. After each step, a **new PDF** contains the whole
history with both signatures of each step, the SHA-256 hash of the photos and that of every previous
version of the document: previous versions stay attached, and a tampered version shows when reading
the next one. The PDF is attached to the record, the item, the ticket and the incident (the GRC
evidence register records it with its hash).

The list of all seized items is in Assets > AssetSign > Exit and seizure > **Chains of custody**.
These screens require the **dedicated "Chains of custody" right** (Administration > Profiles >
AssetSign tab), granted only to administrator profiles ("Setup" update right) on installation: the handover
right is not enough.

### Retention period of finished sheets

Setup > AssetSign, **Signed sheets** section, **Retention period** page (per entity). Disabled by
default. Start with **Simulation** mode: the `assetsignRetention` automatic action counts every
day the sheets that would be anonymised, without changing anything (result in its log and in
Administration > Logs). In **Active** mode, a sheet finished for longer than the chosen period
loses the beneficiary, the signature traces and the free comments; the asset, dates, type, status
and condition report stay. Signed PDFs are kept unless you tick their deletion and its
confirmation. The page shows what is erased and kept, and how many sheets the entered period
would affect. Set the period with your data protection officer.

### Signed intervention report

After an intervention (on site or remote), open the **Intervention report** tab of the ticket. The
screen shows what the report will contain, taken from the ticket as it is: requesters, technicians,
linked items, tasks with their date and duration (**public** tasks only, unless you tick "Also include
private tasks"), solution and time spent. Choose who signs (a requester of the ticket who has a GLPI
account), fill in the **remaining work** and your **remarks**, then click **Generate the PDF and send
it for signature**.

The requester gets the usual signature link (e-mail, "My documents to sign" banner); they can also
sign **on the spot**, on your screen, with the "Have it signed on site" button of the tab (when in-person
signature is enabled for the entity). The report follows the signed sheet workflow: frozen PDF with
its hash, reminders, expiry, paper version. Its content is frozen when it is sent: a task added to
the ticket afterwards does not appear in it. Once signed, the **signed PDF is attached to the ticket**
(Documents tab, visible to the requester) **and to the items** of the report, and a follow-up
announces it in the ticket; the ticket is **never solved automatically**. Nothing is created without
an action from the technician.

The statement text shown above the signature is set per entity in Setup > Dropdowns >
handover templates, type **Intervention report**. The tab requires the **"Intervention reports" right**
(Administration > Profiles > AssetSign tab: read, create, sign in person), granted on installation to
the Admin and Technician profiles.

### Alternative to the GLPI cron

The GLPI CronTask (**Administration > Automatic actions** > `assetsignReminders` / `assetsignExpire` / `assetsignExpiryWarning`) is active by default and is enough in most cases.

If you'd rather drive these actions from an external scheduler (system cron, scheduled task...) instead of depending on GLPI's internal cycle, three console commands exist:

```bash
php bin/console plugins:assetsign:run-reminders
php bin/console plugins:assetsign:run-expiration
php bin/console plugins:assetsign:warn-expiring
```

**If you use these commands from an external scheduler, disable the matching GLPI CronTasks** to avoid sending reminders twice: the two mechanisms call exactly the same logic, they are not complementary.

### Dashboard

Four native cards ("big number" widgets) appear in the **"AssetSign"** group of the GLPI dashboard editor (menu Dashboard > Edit > Add a card):

- Assetsigns awaiting signature
- Assetsigns signed
- Assetsigns expired
- Creation failures (last 30 days): an automatic creation failure (rare: PDF generation, token sending...) never interrupts saving the equipment that triggered it, but otherwise stays invisible without checking the plugin's log file; this card makes it visible at a glance.

Each card links to the matching filtered list in one click, and respects the currently selected active entity.

### FAQ

**Is a GLPI account required to sign?**
Yes, for an internal recipient (the usual Handover/Return/Donation/Sale workflow). For Donation and Sale only, an external recipient (free-text name/contact, no GLPI account) can be chosen during manual creation: in that case, no electronic signature is requested: the generated PDF serves directly as proof. If your administrator turned on [remote signature without a GLPI account](#remote-signature-without-a-glpi-account), these people can sign with a link and a code.

**What if the recipient cannot log in to GLPI (no password, no workstation)?**
Have them sign on site, if your administrator has enabled "Allow on-site signature" (Configuration > AssetSign, General tab, off by default). On the Assetsign record, the **Have it signed on site** button opens the signature page on your screen (tablet, front-desk PC): hand it to the recipient, who reads the document and signs. The signed PDF states "Signature collected on site, in the presence of" your name: you thereby vouch for their identity. If the signature was delegated, the delegate signs.

**What if an electronic signature is not possible at all (no screen, outside person, paper preferred)?**
Use the paper version. On the record, the **Paper version (handwritten signature)** block offers:
- **Print for handwritten signature**: the pre-filled form (equipment, recipient, accessories, terms, charter) with an empty box per signer (recipient or delegate, countersigning manager if any, technician), where each writes the date and place and signs; on the last page, the condition report to fill in (Excellent, Good, Fair, Damaged boxes for each item, equipment diagrams, numbered damage key, notes);
- **Print the condition report only**: that last page alone (one A4 page), for example for a check on return.

Printing signs nothing: the record keeps its status, only the printing is noted (on the record and in the equipment history). Once the paper is signed, scan or photograph it, then in the same block choose the file (PDF, JPEG or PNG, 20 MB at most), enter the signature date written on the paper and click **Attach and mark as signed on paper**. The record becomes **Signed on paper** (teal badge, distinct from "Signed"); any electronic signature link already sent stops working. The "Signature proof" section shows the "By hand, on paper" method, who attached the scan, when, and the file's SHA-256 fingerprint, which lets you check later that it was not replaced. The scan is linked to the equipment and to the recipient (who finds it in "My equipment"). These actions require the right to modify assignments; they are no longer offered once the record is signed, expired, cancelled or awaiting countersignature.

**What if the user has no e-mail address in GLPI?**
They are still notified. As soon as a document is waiting for their signature, a "You have N documents to sign" banner is shown on their GLPI home page (standard and simplified interface alike), with a link to the **My documents to sign** page: they see every pending document there and click "Sign" to open and sign it, exactly as from the e-mail link. In the simplified interface, the page also has its own entry in the main navigation bar, next to Tickets, Reservations and FAQ: "My equipment and documents" by default, a label a GLPI administrator can change (Setup > Plugins > AssetSign, General tab). A signature delegate and the manager who must countersign also see the documents that concern them there. The banner can be turned off per entity (Configuration > AssetSign, General tab).

**What happens if the recipient never signs?**
The plugin sends automatic reminders up to the configured limit, then marks the request as expired once the link's validity period is exceeded. The technician can also send a manual reminder at any time before expiration.

**Can the signature link be forwarded or reused by someone else?**
No. The signature page checks that the logged-in user is actually the real recipient of that specific handover: another authenticated user who obtained the link by mistake is denied access. The token is also single-use and deactivates after a number of invalid attempts.

**Does a user's name change (marriage, divorce...) trigger a new signature request?**
No. Only changes to the equipment itself (assignment, status) trigger a handover: editing a user's record has no effect on handovers already signed or in progress.

**If I edit an equipment's record without touching the User field or the status, does a handover trigger by mistake?**
No. The plugin only reacts to actual changes on the fields it watches (User, status depending on configuration): editing another field (name, location...) has no effect.

**How do I know if silent creation failures have occurred?**
The "Creation failures (last 30 days)" dashboard card makes them visible without having to check the plugin's logs by hand.

**Can several companies/brands with different logos and charters be managed?**
Yes, via the independent per-entity configuration with inheritance. See the "Force this logo on all child entities" checkbox in [INSTALLATION.md](INSTALLATION.md#3-configurer) to force the same logo across a whole descendance of entities.

**Does the plugin work with my custom assets?**
Yes, automatically as soon as they're active in GLPI (Configuration > Custom assets): no plugin modification is needed, they appear in the list of managed equipment types.
