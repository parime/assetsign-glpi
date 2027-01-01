# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.66.0] - 2027-01-01

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Plan : dotation des lieux** (#701). Deux options par plan, désactivées par défaut : une icône dans le contour des
  lieux non conformes à leur dotation, à côté de leur nom, et la mise en évidence des lieux sans dotation définie. Le
  résultat est celui de la page Dotations. La légende donne le nombre de lieux, et la liste des lieux dit la même chose
  en toutes lettres, avec un lien vers la dotation.
- **Plan : couleur des regroupements** (#703). Une couleur se choisit dans la fiche du regroupement ; une option par
  plan, désactivée par défaut, colore les contours en transparence, avec une légende. Un bureau prend le regroupement
  de son étage ou de son bâtiment.
- **Plusieurs responsables par campagne** (#696), choisis dans une liste à choix multiple de GLPI, au lancement ou
  ensuite. Chacun suit la campagne, change la liste des personnes et la clôture, comme l'unique responsable d'avant, qui
  est repris à la mise à jour. Les changements figurent dans l'historique de la campagne. Un responsable dont le compte
  n'est plus actif ou habilité est signalé sur la page. API : `users_id_manager` accepte une personne ou une liste ; la
  lecture donne `managers`.

### Changed

- **Explications derrière un « ? »** (#696, #698, #700) : types de campagne, responsables, choix des personnes, règles de
  calcul de la page Dotations. Le bouton s'ouvre au clic, au toucher ou au clavier. Les avertissements restent visibles.
- **Nouvelle campagne** (#696) : la liste des chartes n'apparaît que pour une campagne de charte.
- **Liste des campagnes** (#698) : les filtres sont dans l'en-tête du tableau. L'historique des versions de la charte
  s'ouvre depuis la campagne concernée et ne montre que sa charte ; celui de toutes les chartes reste dans « Chartes
  informatiques ».

## [2.65.0] - 2027-01-01

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Dotations : filtre par regroupement** (#711). La liste des utilisateurs et celle des lieux se filtrent par
  regroupement, ceux qu'il contient compris, ou « Sans regroupement ». Un bureau suit le regroupement de son bâtiment.
  Le filtre vaut pour toutes les pages de la liste et pour l'export CSV.
- **Qui partage quel bureau** (#695). Un profil de dotation de lieu peut indiquer le nombre de personnes prévu ; vide,
  rien n'est contrôlé. Pour chaque lieu, la page Dotations, l'onglet Dotation et l'export CSV donnent les personnes
  dont c'est le lieu dans GLPI, et l'écart : personnes de trop ou places libres. Le résultat du matériel ne change pas.
- **Inventaires physiques : renommer et supprimer une campagne** (#709). La suppression a son propre droit. Si la
  campagne est clôturée ou contient des scans, la page dit ce qui disparaît, propose l'export CSV et demande une
  confirmation ; la suppression est inscrite dans les journaux de GLPI.
- **Inventaires physiques : droits par profil** (#709) : lecture, modification et suppression, sur leur propre ligne de
  l'onglet AssetSign des profils. À la mise à jour, chaque profil garde sa lecture et sa modification ; seuls les
  profils administrateurs et ceux qui modifient la configuration du plugin reçoivent la suppression.

### Changed

- **Un seul bouton « Gestion des départs »** (#702), à la place de « Départs » et « Matériel à récupérer ». Le matériel
  à récupérer est en haut de la page, replié ; son titre donne le nombre de personnes et de matériels, et il ne se
  déplie pas quand il n'y a rien. Chaque partie garde ses droits. Les anciennes adresses mènent à la nouvelle page.

## [2.64.0] - 2027-01-01

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Saisie conservée après un refus.** Quand GLPI refuse un formulaire du plugin (campagne, charte, conditions
  particulières, gabarit, maintenance, mouvement, effacement, saisie de matériel, remplacement, budgets, retours...),
  les champs déjà remplis reviennent, avec la raison du refus au-dessus du formulaire. Les fichiers et les signatures
  dessinées sont à refaire, la page le rappelle.

### Changed

- **Question avant chaque suppression.** Retirer un matériel, un accessoire ou une fourniture d'une fiche, supprimer
  une photo, une archive de preuves ou une correspondance de budget, revenir aux réglages de l'entité parente pour le
  cachet, révoquer un lien de signature ou annuler une arrivée demande maintenant confirmation.

## [2.63.1] - 2027-01-01

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Envoi vers une messagerie** : en cas d'échec, le journal du plugin indique le serveur et la cause.

## [2.63.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Réglages généraux plus faciles à trouver.** L'onglet Général de la configuration, devenu très long, est rangé en
  six pages : Essentiel, Envoi et relances, Signature et PDF, Espace des utilisateurs, Renouvellement et prêts,
  Fonctions facultatives. Aucun réglage ne change. Après « Enregistrer », la page se rouvre au même endroit.
- **L'étape suivante est indiquée.** Une fois les plans activés, un lien mène aux lieux pour y déposer une image. Après une remise ou une restitution, le message dit si la fiche est en brouillon ou déjà envoyée. Un
  matériel sans fiche propose « Nouvelle remise », une action désactivée mène à son réglage, et une demande
  ouverte ou signée ramène à « Mon matériel et mes documents ».
- **Mêmes mots partout.** L'entrée du menu en libre-service s'appelle par défaut « Mon matériel et mes documents »,
  comme la page qu'elle ouvre ; un intitulé personnalisé est conservé. La page des campagnes parle aussi des chartes
  et des bureaux, et prévient que les demandes partent dès le lancement.
- **Un mot par notion.** « Remise » est le fait de donner un matériel, « fiche » le document à signer, et
  « attribution » ce que GLPI enregistre : qui a le matériel. Les écrans, les courriels livrés avec le plugin et le
  guide suivent cette règle. Les textes que vous avez adaptés et les documents déjà signés ne changent pas.
- **Fiche deux fois plus courte.** L'essentiel est en haut : état, actions, matériel et accessoires remis. Le reste
  est dans des blocs repliés qui disent ce qu'ils contiennent. Après une action, même refusée, la page revient sur
  le bloc concerné, ouvert.
- **Brouillon : une seule façon de renoncer.** « Ne pas faire signer » met la fiche à la corbeille sans rien
  envoyer. « Annuler la demande » n'apparaît que sur une fiche déjà envoyée, et prévient que le lien cesse de
  fonctionner.
- **Campagnes.** Avant le lancement, la page affiche combien de personnes seront invitées, avec le calcul du
  lancement. Dans le suivi, ce qui est à corriger vient en premier.
- **La suite est indiquée** après la création d'un profil de dotation, et la page hors ligne propose de revenir à
  GLPI quand le réseau est là.
- **Contrôles harmonisés** entre les actions de la fiche, et entre les deux pages de signature.

### Fixed

- **Phrase acceptée à la signature** : elle citait la charte informatique même quand le document n'en contient pas,
  par exemple à une restitution. Elle cite maintenant seulement ce que le document contient. Le PDF, son empreinte
  et les documents déjà signés ne changent pas.
- **« Localiser » sur le plan** : l'épingle avec le nom du lieu ne recouvre plus le repère du matériel.
- **Onglet « Plan » d'un lieu** : il affichait une erreur quand tous les lieux de l'étage avaient déjà leur contour.
- **Message d'envoi** : il parlait d'une fiche de remise même pour une restitution, un don ou une vente.
- **Remise sans destinataire** : le message annonçait à tort « Matériel repris à son utilisateur ». Rien n'est
  enregistré, et le message demande de choisir la personne.
- **Petits écrans (320 px)** : « Mes documents signés », « Mon équipe », les campagnes et leur suivi, les départs et le
  matériel à récupérer s'affichent ligne par ligne, sans défilement horizontal. La configuration, le suivi d'une
  campagne, le matériel à récupérer, la page Mobile et la fiche ne débordent plus.
- **Onglets sur une seule ligne à 1280 px** dans toutes les langues du plugin (allemand, espagnol, italien, polonais,
  portugais et russe passaient à la ligne).

## [2.62.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Application mobile : préparer des fiches et contrôler les retours sans réseau** (#377). Avant de partir, le
  technicien ajoute le matériel et les personnes dont il aura besoin ; sur place, il prépare la remise ou la
  restitution. À l'envoi, GLPI crée la fiche en brouillon avec ses contrôles habituels : rien ne part à la personne.
  Si le matériel a changé d'utilisateur ou de fiche entre-temps, rien n'est créé sans son accord. Sur une
  restitution emportée, il note le matériel et les accessoires rendus, manquants ou abîmés. Les repères de défaut
  déjà enregistrés s'affichent (carrés, à lire seulement), à côté de ceux posés sur place (ronds). Quand le réseau
  revient, un message propose l'envoi ; l'envoi sans clic se choisit appareil par appareil, et reste désactivé par défaut.
- **Regroupements de lieux et de personnes, avec leurs statistiques** (#673). Un intitulé « Regroupements », à
  plusieurs niveaux et avec un responsable, représente une direction, un service ou un projet. Chaque lieu et chaque
  personne en a un seul, choisi dans sa fiche ou pour plusieurs à la fois avec « Actions > Modifier ». Un lieu sans
  regroupement prend celui du lieu qui le contient, et sa fiche dit d'où il vient. La page « Regroupements » donne,
  pour chacun, les lieux, les personnes, le nombre et la valeur des matériels par type, seul et avec ses enfants ;
  chaque nombre ouvre sa liste, et le tableau s'exporte en CSV. Un matériel compte une seule fois : dans le
  regroupement de son utilisateur, à défaut dans celui de son lieu. Un matériel sans prix est signalé à part, jamais
  compté à zéro. Option par entité, désactivée par défaut (Configuration > Général).

## [2.61.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Campagne « Confirmation du bureau d'appartenance »** (#670). Chaque personne voit le lieu de sa fiche GLPI,
  entouré sur le plan de l'étage quand son contour est dessiné, puis répond « C'est bien mon bureau » ou « Ce n'est
  pas mon bureau » en proposant le bon. Aucune signature. La fiche GLPI ne change pas toute seule : un gestionnaire
  applique la correction depuis le suivi de la campagne. Le suivi et l'export CSV distinguent les bureaux
  confirmés, à corriger, corrigés, sans réponse et sans contour, et signalent un lieu changé depuis la réponse.
  Envois, relances, choix et synchronisation des personnes sont ceux des autres campagnes. Proposée quand l'option
  « Placer le matériel sur le plan des locaux » est active (désactivée par défaut).
- **Localiser un matériel ou le bureau d'une personne sur le plan** (#668). Boutons « Localiser le matériel » et
  « Localiser le bureau de la personne » dans l'onglet AssetSign du matériel et sur la fiche de l'utilisateur, et
  « Localiser » dans « Mon équipe ». Le plan s'ouvre sur le lieu cherché : contour épais, épingle avec son nom, et
  mention « Lieu recherché » dans la liste. Un bouton n'apparaît que si le lieu a un contour sur un plan que l'on
  peut voir. En libre-service, le responsable ne voit que l'image du plan et le bureau de la personne, sans le
  matériel ni les autres lieux. Suit les options des plans et de « Mon équipe », désactivées par défaut.

### Fixed

- **Fiche utilisateur, onglet AssetSign** : le texte du bouton « Préparer une passation groupée » ne déborde
  plus ; le bouton passe à la ligne quand la place manque, en français, en anglais et en allemand.
- **Mes signatures à 320 px de large** (zoom 400 %) : les documents à signer s'empilent, et le bouton « Signer »
  est visible sans défilement horizontal.
- **Documentation** : ligne « Expected and found equipment » ajoutée à `README.en.md` (#611) et capture de la liste
  des gabarits refaite.
- **Tests** : `TemplateCharterTest` et `MenuSectionTest` ne dépendent plus des autres tests ni des options laissées
  actives sur l'instance.

## [2.60.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Badges d'accès** (#268), désactivé par défaut (Configuration > Général). Un badge est un actif personnalisé de
  GLPI, à choisir ou à créer d'un clic : il se remet et se rend contre signature comme tout matériel. S'y ajoutent
  ses profils d'accès (nouvel intitulé, date de fin facultative), repris sur la feuille de remise et le PDF signé ;
  au départ d'une personne, la liste de ses badges et des accès à retirer, avec une case confirmée par une
  personne (qui, quand) ; le même rappel en cas de perte ou de vol ; et la liste des badges à désactiver, dans
  « Matériel à récupérer », avec export CSV pour l'équipe du contrôle d'accès. Rien n'est envoyé à ce système.
  Le numéro du badge n'apparaît en clair que pour les personnes qui peuvent lire le badge ou qui le détiennent.

### Fixed

- Import de configuration : sur une installation où les types d'événements du Passeport n'avaient jamais été réglés,
  l'import ne masque plus tout l'historique.

## [2.59.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Plan d'un étage visible dans ses bureaux, et contour de chaque lieu** (#657). Un lieu sans plan montre celui
  du plus proche lieu qui le contient, avec un lien vers ce lieu ; un plan déposé sur le lieu passe devant, et le
  retirer fait revenir le plan hérité. Depuis un bureau ou un secteur, son contour se dessine sur le plan à la
  souris, au doigt ou au clavier. Les contours sont semi-transparents et ouvrent la fiche du lieu ; leur nom
  s'affiche en option, et une liste texte les reprend. Chacun ne voit que les lieux auxquels il a accès dans GLPI.
  Depuis la fiche de l'étage, la liste « Lieux à dessiner », avec recherche, montre d'abord les lieux sans contour ;
  « Enregistrer et dessiner le suivant » passe au lieu suivant sans recharger la page.
  Suit l'option « Placer le matériel sur le plan des locaux », désactivée par défaut.

## [2.58.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Application mobile, utilisable sans réseau** (#377). Nouvelle page Parc > AssetSign > Mobile, désactivée par
  défaut (Configuration > Plugins > AssetSign > Général) : le technicien installe AssetSign sur son appareil,
  emporte les inventaires physiques et les fiches pas encore signées qu'il choisit, puis saisit sans réseau : scan
  des étiquettes, observations, points de contrôle, repères de défaut et photos. De retour, il envoie ses saisies ;
  GLPI refait ses contrôles pour chacune, n'enregistre pas deux fois une saisie renvoyée après une coupure et
  montre les deux versions quand la fiche a changé entre-temps. La date officielle est celle du serveur ; l'heure
  de l'appareil est notée à côté, « non certifiée ». Les données de l'appareil sont effacées après la durée
  réglée (7 jours par défaut), à la déconnexion, au changement de compte ou d'un clic. HTTPS nécessaire. La
  signature reste à faire avec le réseau.

## [2.57.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Accessibilité : examen initial et corrections** (#346). Pages de signature : langue de la page juste,
  lien vers le document PDF, messages et erreurs annoncés et reliés aux champs, focus gardé ou replacé,
  explication du bouton de validation, champs et cases plus visibles. État des lieux visuel utilisable au
  clavier (bouton « Ajouter un repère », flèches, Entrée, Échap), repères nommés, dommage majeur distingué
  par un carré et plus seulement par la couleur, y compris dans le PDF. En-têtes de tableau et champs de
  score santé nommés, débordements corrigés à 320 px de large. Constats et limites :
  [docs/ACCESSIBILITE.md](docs/ACCESSIBILITE.md).

### Fixed

- **État des lieux visuel** : la vue « Dessous » d'un ordinateur portable portait une infobulle « Enregistré dans
  ce PC » restée dans l'image ; elle est retirée, à l'écran comme dans les PDF.

## [2.56.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Dérogations aux profils de dotation** (#652). Depuis la page « Dotations » ou l'onglet « Dotation » d'un
  utilisateur ou d'un lieu, une personne autorisée accorde une exception, avec un justificatif et une durée en
  jours. Jusqu'à la date limite, le résultat est « Conforme (avec exception) », en vert, sur tous les écrans et
  dans l'export ; le résultat réel revient ensuite tout seul. Elle se retire avant terme, avec une raison, et
  l'historique est gardé. La durée maximale se règle sur chaque profil de dotation : 90 jours par défaut, 0 pour
  interdire. Nouveau droit « Dotation - Dérogation » (Administration > Profils > AssetSign), donné à la mise à
  jour aux seuls profils qui modifient la configuration du plugin. Le taux de conformité compte les exceptions.

### Fixed

- **Allemand** : « Conforme » s'affichait « Unverändert » (inchangé) sur les dotations ; c'est maintenant « Konform ».

## [2.55.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Onglets des tickets et des équipements choisis profil par profil** (#645). Administration > Profils, onglet
  AssetSign : une ligne « Lecture » par onglet, sous son nom exact, pour les tickets (remise de matériel,
  préparation de poste, chaîne de possession, compte rendu d'intervention) et pour les équipements
  (attributions, maintenance, passeport matériel, mouvements, effacement des données, chaîne de possession).
  Un onglet masqué emporte ses formulaires ; les pages du menu AssetSign et celles de chaque personne ne
  changent pas. À la mise à jour, chaque profil garde les onglets qu'il avait.
- **Liste des profils de dotation plus complète** (#647) : ce que le profil décrit (utilisateur ou lieu), s'il
  est actif, et un bouton qui ouvre la liste des utilisateurs ou des lieux qui ont ce profil. Les colonnes
  s'ajoutent une fois aux vues déjà réglées ; elles se retirent comme les autres colonnes de GLPI.
- **Libre-service : profil de dotation dans « Mon matériel »** (#649). Après le nombre de matériels, le nom du
  profil de la personne et une icône, conforme ou non conforme. Rien ne s'affiche sans profil actif.
- **Profil de dotation dans l'action « Modifier » de GLPI** (#650), sur les listes d'utilisateurs et de lieux,
  pour choisir ou retirer le profil de plusieurs éléments à la fois. Elle remplace l'action « Choisir le profil
  de dotation ».

### Changed

- **Gabarit d'attribution : les champs d'une case décochée sont cachés** (#654). Sans « Inclure les conditions
  générales dans le PDF », le texte des conditions générales ne s'affiche plus ; sans « Inclure la charte
  informatique dans le PDF », ni la liste des chartes ni le texte propre au gabarit. Rien n'est effacé : la
  saisie revient en recochant la case. Sur le gabarit d'attribution par défaut, une phrase rappelle que la
  charte historique des campagnes reprend son texte, case cochée ou non.
- **Contrôles d'accès, affichage des saisies libres (XSS) et téléversements vérifiés aussi sur GLPI 12** par
  l'intégration continue, avec les mêmes exigences que sur GLPI 11. Aucun changement à l'écran.

## [2.54.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Campagnes : plusieurs groupes et profils, à inclure et à exclure** (#636). Les listes à choix multiple de
  GLPI remplacent les deux listes simples du formulaire de lancement. Une personne présente dans plusieurs
  groupes ne reçoit qu'une demande, et un seul groupe ou profil exclu suffit pour ne pas être invité. La
  synchronisation suit ces choix ; une réponse déjà donnée, une personne ajoutée ou ignorée à la main ne
  changent jamais. La sélection figure sur la page de la campagne et dans son rapport PDF. Les campagnes
  existantes gardent leur groupe et leur profil, avec le même résultat. Si un groupe ou un profil choisi est
  supprimé de GLPI, la synchronisation le signale et ne change rien. Une liste n'est proposée qu'avec le
  droit de lecture GLPI correspondant (« Groupes », « Profils »). Par l'API de GLPI, `people_scope` remplace
  `groups_id` et `profiles_id`, encore acceptés à la création.

### Changed

- **Réglages plus courts : des listes à choix multiple à la place des séries de cases** (#641). Les États du
  matériel (attribution, restitution, don, vente, destruction, réforme, « en réparation », « en stock »,
  matériel retiré), les types de matériel gérés ou affichés sur les plans et les accessoires d'un kit se
  choisissent dans la liste de GLPI, avec recherche. Les choix enregistrés sont repris tels quels. Un choix
  supprimé de GLPI, désactivé ou non visible s'affiche sous la liste et reste enregistré tant qu'on ne le décoche pas. Sans
  droit de modification, les listes sont grisées et le bouton « Enregistrer » n'est plus proposé.
- **Contrôles d'accès vérifiés aussi sur GLPI 12** par l'intégration continue, avec les mêmes exigences que sur
  GLPI 11. Aucun changement à l'écran.

### Fixed

- **Textes illisibles dans les palettes sombres de GLPI** (#643). Aide des formulaires, textes et boutons de
  couleur, étiquettes et fonds clairs des écrans du plugin suivent maintenant le thème, en palette sombre
  comme en palette claire. Les écrans de GLPI ne sont pas modifiés.

## [2.53.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Plan des locaux dans la fiche d'un lieu** (#270). Option par entité, désactivée par défaut (Configuration >
  Plugins > AssetSign > Général). L'onglet « Plan » d'un lieu reçoit l'image de l'étage ; le matériel de ce lieu
  et de ceux qu'il contient s'y place à la souris ou au clavier. Un matériel avec un ticket ouvert a un repère
  d'une autre couleur, avec une icône et un texte. Recherche d'une personne ou d'un matériel, et lien « Situer
  sur le plan » sur la fiche du matériel. Remplacer l'image garde les positions. Formats PNG et JPEG, et WebP
  si le serveur le permet ; un plan SVG ou PDF est à exporter en PNG.
- **Campagnes de détention : synchroniser le matériel des personnes en attente** (#628). Quand le parc a changé
  depuis le lancement, un aperçu montre combien de personnes sont concernées et ce qui est ajouté, retiré ou
  corrigé ; rien ne change avant confirmation. Une attestation signée ou un écart signalé ne change jamais. Le
  lien déjà reçu ouvre la liste à jour, et une page restée ouverte sur l'ancienne liste demande de relire avant
  de signer. Relance de ces personnes au choix.
- **Valeur d'achat montrée aux personnes** (#631). Option par entité, désactivée par défaut (Configuration >
  AssetSign > Général) : la valeur de l'onglet Gestion s'affiche dans « Mon matériel » et à la signature
  d'une campagne de détention, dans la devise de l'entité du matériel. Sans valeur, rien ne s'affiche. Le
  montant vu en signant figure dans le PDF signé, pour information.
- **Renommer une campagne** (#626) depuis sa page, même clôturée. Le changement est noté dans l'historique ;
  les PDF déjà signés gardent l'ancien nom.

### Changed

- **Campagnes : invitations et relances groupées envoyées par lots** (#633). Le lancement rend la main en
  quelques secondes ; la suite part en tâche de fond (action automatique « assetsignCampaignQueue », ajoutée
  par la mise à jour) et la page de la campagne montre l'avancement. Après une coupure, l'envoi reprend sans
  doublon. Destinataires et contenu des messages inchangés.

## [2.52.0] - 2026-12-31

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Budget du service sur le matériel, à la signature** (#509). Option par entité, désactivée par défaut
  (Configuration > AssetSign > Général > Régler les budgets) : chaque service est relié à un budget de GLPI,
  et un budget de stock reçoit le matériel rendu. Le service se lit dans le groupe GLPI de la personne ou
  dans un champ de son compte rempli par l'annuaire. À l'attribution signée, le budget de l'onglet Gestion
  suit ce service ; à la restitution signée, il revient au budget de stock, sauf pour un élément déclaré
  manquant. La fiche garde le service et montre le résultat pour chaque matériel ; sans correspondance,
  rien n'est modifié ni bloqué. Le changement est noté dans l'historique du matériel, et la refacturation
  utilise la même définition du service.
- **Scellement des PDF signés avec le certificat de l'organisation, sans prestataire** (#375). Option par
  entité, désactivée par défaut (Configuration > AssetSign > Général > Régler le scellement). Chaque PDF
  signé d'une fiche est scellé sur le serveur, au format PAdES de base (niveau B-B, ETSI EN 319 142-1) :
  un lecteur PDF montre toute modification faite ensuite. Horodatage facultatif par un service RFC 3161
  choisi par l'organisation (niveau B-T) : seule une empreinte lui est envoyée, et rien n'est appelé sans
  adresse. La clé privée est chiffrée avec la clé de GLPI, jamais réaffichée ni exportée avec la
  configuration ; le mot de passe du fichier n'est pas enregistré. Un échec ne perd jamais la signature :
  la fiche l'affiche avec sa cause. Le contrôle d'intégrité vérifie aussi le scellement, et la page
  d'accueil des administrateurs prévient avant l'expiration du certificat.
- **Profils de dotation : matériel attendu d'une personne ou d'un lieu** (#611). Un profil (Configuration >
  Intitulés > Profils de dotation) liste les types de matériel attendus et leur quantité, actifs personnalisés
  compris. Il se choisit dans l'onglet « Dotation » d'un utilisateur ou d'un lieu, ou pour plusieurs à la fois
  depuis la liste. Parc > AssetSign > Dotations montre alors qui est conforme, ce qui manque et ce qui est en
  trop, avec filtres et export CSV ; « Attribuer » ouvre une nouvelle attribution avec le matériel en stock.
  La page écrit ce qui compte, et rien n'est compté deux fois. Une personne sans profil est comptée à part.
  Rien ne s'affiche tant qu'aucun profil n'existe, et rien n'est modifié automatiquement.
- **Gabarit d'attribution : charte choisie dans la liste** (#622). Le gabarit propose les chartes informatiques
  actives. Le PDF porte un lien direct vers l'article de la base de connaissances ou le document GLPI, ou le texte
  de la charte, avec son nom, sa révision et son empreinte ; si la charte change entre l'envoi et la signature, le
  PDF signé le dit. Les textes déjà saisis dans les gabarits sont conservés et restent imprimés tant qu'aucune
  charte n'est choisie. Un bouton « Insérer une variable », utilisable au clavier, remplace la longue aide des
  gabarits, du format de référence et des étiquettes QR.

### Changed

- L'onglet « Fiches de maintenance » de Parc > AssetSign s'appelle « Maintenance », pour que toutes les
  rubriques tiennent sur une ligne (#611). Les liens « Mon équipe » et « Configuration » sont juste dessous.

### Fixed

- **Renouvellement du parc : création du changement avec un grand parc** (#615). Le bouton prenait tous les
  matériels de la liste et GLPI les rattache un par un : avec 1 500 matériels, la page dépassait 8 minutes et le
  changement restait incomplet. Les matériels se cochent maintenant dans la liste, filtrée et affichée page par
  page, avec un maximum par changement réglable par entité (10 par défaut), contrôlé aussi par le serveur. Un
  matériel déjà dans un changement en cours est signalé. Le changement mensuel suit le même maximum : il prend
  les plus anciens et dit combien de matériels restent.

## [2.51.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Fiche d'un arrivant sans compte GLPI, puis rattachement confirmé** (#513). Une case par entité,
  désactivée par défaut (Configuration > AssetSign > onglet Général). « Nouvelle attribution » propose
  alors « Arrivant sans compte » : le technicien saisit le prénom et le nom, et la fiche est préparée.
  Elle porte la pastille « En attente de rattachement », avec son ancienneté, et ne peut être ni envoyée
  ni signée. Quand le compte existe, la fiche propose les comptes au nom proche ; une personne choisit et
  confirme, rien n'est rattaché automatiquement. Le matériel est alors attribué au compte dans GLPI et le
  nom saisi est effacé. Il l'est aussi si l'arrivée est annulée.
- **Refacturation : jours d'usage du matériel par service** (#514). Parc > AssetSign > Attributions >
  Refacturation donne, sur une période (le mois précédent par défaut) et une entité, le nombre de jours
  d'usage de chaque matériel et le total par service, d'après les fiches signées. La règle de calcul est
  écrite dans la page. Export CSV des totaux ou du détail, avec le même calcul qu'à l'écran ; le nom du
  bénéficiaire n'y figure que sur demande et chaque export est noté dans les journaux de GLPI. La page
  compte des jours, sans montant.
- **Signature à distance sans compte GLPI** (#553). Option par entité et par type de fiche, désactivée par
  défaut (Configuration > AssetSign > Signatures supplémentaires). La personne reçoit un lien à usage unique
  par e-mail, saisit un code à 8 chiffres donné par le technicien (ou envoyé par e-mail si l'entité
  l'accepte), relit le PDF et signe. Le lien expire, se bloque après 5 codes erronés et peut être révoqué ;
  la fiche en garde le journal, et le PDF signé dit comment l'identité a été vérifiée.

## [2.50.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Gabarits : colonnes « Entité » et « Sous-entités », duplication** (#606, #607). La liste des gabarits
  (Configuration > Intitulés) montre l'entité de chaque gabarit et s'il sert aux sous-entités. À la
  création, l'entité se choisit dans le formulaire ; « Dupliquer » ouvre un nouveau gabarit prérempli.
  Un gabarit partagé avec les sous-entités sert maintenant aux entités filles sans gabarit propre, avant
  celui de l'entité racine.
- **Configuration accessible depuis Parc > AssetSign** (#606). Un bouton « Configuration » s'affiche à
  droite des onglets pour les profils qui ont le droit de la voir, et les chartes informatiques ont
  leur propre onglet, à un clic de chaque page.
- **Conformité globale d'une charte informatique** (#605). Dans la fiche d'une charte, choisissez les
  personnes qui doivent la signer : tous les utilisateurs actifs, des groupes (sous-groupes compris ou
  non) ou des profils. La page Parc > AssetSign > Chartes informatiques indique alors combien d'entre
  elles ont signé la version en vigueur, quelle que soit la campagne. Un clic ouvre la liste des
  personnes avec leur état (en règle, demande en cours, ancienne version signée, jamais signée, ignorée),
  à filtrer par nom, état ou groupe. Cochez des personnes pour préparer une campagne qui ne s'adresse
  qu'à elles : rien n'est envoyé avant son lancement. Le chiffre porte sur les entités visibles, et la
  page le dit. Sans choix, rien ne change.
- **Sortie du parc approuvée avant la fiche** (#372). Option par entité, désactivée par défaut
  (Configuration > AssetSign > Sortie du parc > Approbation) : choix des sorties concernées (don, vente,
  destruction, réforme) et de la personne ou du groupe qui approuve. Le technicien propose la sortie depuis
  le matériel, avec son motif ; GLPI crée un ticket et demande sa validation à l'approbateur, avec les
  notifications habituelles des validations. La fiche de sortie (ou la date de réforme) n'est possible
  qu'après l'accord, un refus demande un motif, et la personne qui propose n'approuve pas sa propre
  demande. Rien n'est créé ni modifié automatiquement sur le matériel. Les demandes et leurs réponses
  restent visibles sur le matériel et dans Parc > AssetSign > Sortie et saisie > Demandes de sortie.
- **Restitution à distance : colis, numéro de suivi et relances** (#323). Option par entité, désactivée par
  défaut (Configuration > AssetSign > Restitution). Sur une fiche de restitution ou un dossier de départ,
  le technicien choisit le mode de retour : en main propre, par colis ou dépôt sur site. Par colis, la
  personne reçoit les consignes d'emballage et l'adresse de retour, puis indique le transporteur et le
  numéro de suivi depuis « Mon matériel et mes documents ». Sans envoi, GLPI la relance aux délais choisis,
  une seule fois par étape ; si le colis n'arrive pas, le responsable du parc et le technicien sont
  prévenus. La personne peut signer avant l'envoi : le contrôle élément par élément reste possible à la
  réception, et la fiche se termine avec la signature du technicien qui a reçu le matériel. La page
  « Retours en attente » (Parc > AssetSign > Attributions) les classe du plus ancien au plus récent.
  Aucun transporteur n'est appelé : le lien de suivi vient d'un modèle d'adresse https.
- **Fiche de prêt signée au retrait d'un matériel réservé** (#373). Une case par entité, désactivée par
  défaut (Configuration > AssetSign > Attribution). Depuis la réservation de GLPI, ou depuis Parc >
  AssetSign > Attributions > « Voir les prêts », le technicien prépare une fiche déjà remplie
  (bénéficiaire, matériel, date de retour prévue) et l'envoie à la signature. Une réservation donne une
  seule fiche ; une fiche annulée ou expirée peut être refaite. La réservation n'est jamais modifiée :
  si elle est prolongée, changée ou supprimée, l'écart est affiché et sa date se reprend d'un clic. La
  page liste les retraits à préparer, les prêts en cours et en retard ; à l'échéance, ou quelques jours
  avant (réglable), la restitution est proposée, jamais créée ni clôturée automatiquement. Le rappel et
  le ticket de retard restent ceux des prêts temporaires.

### Changed

- La page « Export des documents signés » est maintenant dans Parc > AssetSign > Pilotage du parc, à côté
  du contrôle d'intégrité (#323).
- **Gabarits gérés dans les intitulés seulement** (#606). La page de configuration n'édite plus les
  gabarits : chaque onglet de fiche indique le gabarit utilisé et mène à la liste. L'onglet « Compte
  rendu d'intervention », qui ne contenait que son gabarit, disparaît.
- **Un seul gabarit par défaut par type et par entité** (#607). Le dernier choisi remplace le précédent.
  À l'entité racine, le seul gabarit par défaut d'un type ne peut plus être supprimé, désactivé, déplacé
  ni perdre son statut, dans l'interface, par action massive ou par l'API ; un message explique pourquoi.
- **« Signaler un problème » : réglage allégé** (#609). Les quatre listes de formulaires du catalogue ne
  s'affichent que si le renvoi vers un formulaire est choisi. Leur valeur est gardée quand elles sont
  masquées.

## [2.49.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Licences logicielles et consommables sur les fiches de remise et de restitution** (#557). Deux cases
  par entité, désactivées par défaut (Configuration > AssetSign > Compléments). À l'envoi de la remise,
  la licence est affectée à la personne et les consommables sortent du stock avec les affectations de
  GLPI, une seule fois, jamais au-delà du stock, et seulement si la personne qui agit a le droit de GLPI
  correspondant ; sinon la fiche reste possible et l'écran dit ce qui n'a pas été fait. Retirer la ligne
  ou annuler la fiche avant la signature défait cette affectation. À la restitution, les licences remises
  sont reprises, le technicien confirme celles qui sont rendues et elles sont libérées à la signature ;
  un consommable ne se restitue pas. La clé de licence n'apparaît nulle part. Le passeport et le dossier
  de départ citent ces licences, et une troisième case (onglet Restitution) signale un départ
  « Incomplet » tant qu'une licence reste affectée à la personne.
- **Dates de mise en service et du dernier inventaire physique renseignées seules** (#508). Deux cases
  par entité, désactivées par défaut (Configuration > AssetSign > Compléments). La mise en service est
  posée à la première attribution signée, seulement si le champ est vide ; le dernier inventaire
  physique à l'attribution signée, à la restitution signée et au scan d'un inventaire physique, et ne
  fait qu'avancer. Rien n'est posé pour un élément déclaré manquant au retour. L'écriture demande le
  droit de modifier le matériel et ses informations financières : celui de la personne qui scanne ou,
  à la signature, du technicien de la fiche. Elle est tracée dans l'historique du matériel.

### Fixed

- **Liste des attributions** : les filtres de statut (liste ouverte par défaut, compteurs, tableau de
  bord) se combinent en bloc avec les autres filtres de la liste.

## [2.48.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Chartes informatiques : responsable, prochaine révision et réglages propres** (#590). Chaque charte
  peut avoir un responsable et une date de prochaine révision : il reçoit un e-mail 30 jours avant,
  puis un autre si la date est dépassée, une seule fois à chaque étape. Le texte n'est jamais modifié
  automatiquement. Chaque charte peut aussi avoir sa période de signature, son délai pour signer et sa
  nouvelle signature automatique ; sans choix, elle suit le réglage général, comme avant. Les chartes
  se gèrent maintenant dans Parc > AssetSign > Attributions > Chartes, et la configuration garde le
  réglage général. Un nouveau droit « Chartes informatiques et conditions particulières »
  s'ajoute à l'onglet AssetSign des profils : à la mise à niveau, seuls les profils qui pouvaient
  modifier la configuration du plugin le reçoivent.
- **Campagnes ouvertes : ajouter, ignorer et synchroniser les personnes** (#587). La personne
  responsable de la campagne, ou une personne qui a le droit de modification AssetSign, peut ajouter
  une personne (compte actif et habilité dans l'entité de la campagne, sans doublon) ou en ignorer une
  qui n'a pas répondu, avec un justificatif obligatoire. Une personne ignorée n'est plus relancée et
  ne peut plus signer ; elle sort du taux de réponse, reste comptée à part avec le motif, l'auteur et
  la date, et peut être réintégrée. « Synchroniser la liste » compare au périmètre d'origine et montre
  les changements avant de les appliquer. Une réponse déjà donnée est toujours conservée. Chaque action
  est inscrite dans l'historique, visible sur la page de la campagne. L'export CSV gagne quatre colonnes
  à la fin (modification de la liste, justificatif, auteur, date) et le rapport PDF une section
  « Modifications de la liste » s'il y en a. Une campagne clôturée ne se modifie pas.

### Changed

- **Notifications du plugin faciles à trouver** (#591). Dans Configuration > Notifications, les types
  d'éléments, les évènements, les modèles et les notifications du plugin commencent par
  « AssetSign - », par exemple « AssetSign - Relance de signature », et ces types sont proposés dans
  les filtres et à la création d'une notification ou d'un modèle. La mise à jour ne renomme que les
  noms d'origine : un nom modifié par l'administrateur est gardé, comme l'activation, les
  destinataires et les textes. L'avis dans un outil de messagerie (Teams, Slack, Mattermost) ne
  change pas : les webhooks de GLPI 11 et 12 n'acceptent pas les types d'éléments d'un plugin.

### Fixed

- **Mise à jour bloquée par une notification ajoutée** (#591). Une deuxième notification créée par
  l'administrateur sur un évènement du plugin faisait échouer la mise à jour suivante.

## [2.47.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Conditions générales figées à l'envoi** (#589). Le texte du gabarit (conditions générales, charte
  informatique, cases d'affichage, adresse de la charte, code et révision du formulaire) est copié sur
  la fiche à l'envoi à la signature, ou à l'impression de la version papier d'un brouillon : la
  personne signe le texte qui lui a été envoyé, même si le gabarit change entre-temps. Les brouillons
  suivent le gabarit en vigueur ; les fiches envoyées avant la mise à jour et les fiches signées ne
  changent pas.

## [2.46.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Conditions particulières par type de matériel** (#558). Véhicule, téléphone, badge, ordinateur de
  télétravail... : un texte propre à un type de matériel s'ajoute sous les conditions générales de la
  fiche de remise, une seule fois par type, sur la page de signature, dans le PDF et sur la version
  papier. Réglage par entité, avec héritage et révision, dans la page du plugin (Fiches signées,
  Attribution) ; cinq exemples à adapter et à faire valider. Le texte est figé à l'envoi : le modifier
  ensuite ne change ni les fiches envoyées, ni les fiches signées, ni leur PDF. Une nouvelle version
  est proposée à la signature des détenteurs actuels depuis la page des campagnes, jamais envoyée
  automatiquement. Export et import avec les gabarits. Sans réglage, les fiches ne changent pas.

## [2.45.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **« Mon équipe » pour les responsables** (#569). Dans « Mon matériel et mes documents »,
  libre-service compris, un responsable (champ « Superviseur » de la fiche utilisateur de GLPI) voit
  les personnes actives dont il est le responsable direct (nom, prénom, matricule, courriel), ouvre
  pour chacune son matériel actuel et ses documents signés, et peut déclarer son départ : le dossier
  de départ habituel est ouvert, le service informatique le suit et peut l'annuler, aucun compte ni
  matériel n'est modifié. **Désactivé par défaut** car cette page montre des données de personnes :
  à activer par entité dans la configuration du plugin, onglet Général. Le lien hiérarchique,
  l'activité du compte et les entités sont vérifiés à chaque requête, téléchargements compris.

## [2.44.0] - 2026-12-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Campagnes d'attestation : filtres, responsable, configuration visible et suppression** (#573).
  La liste se filtre par statut (ouvertes, ouvertes avec date limite dépassée, clôturées), par nom et
  par responsable. La page d'une campagne montre sa configuration en lecture seule. Un responsable,
  choisi au lancement ou plus tard, suit l'état de sa campagne depuis « Mon matériel et mes
  documents », sans droit sur AssetSign ; il ne peut la clôturer que si la date limite est passée ou
  si tout le monde a répondu. Nouveau droit par profil « Suppression des campagnes d'attestation »,
  refusé par défaut hors profils administrateurs : si des personnes ont répondu, un avertissement et
  une case à cocher sont exigés ; les PDF signés restent dans les documents de GLPI, avec leur
  empreinte SHA-256 en commentaire. Suppressions et clôtures sont inscrites dans les journaux de GLPI.
- **Quantités et stock par type de matériel** (#554). Parc > AssetSign > Pilotage du parc, page
  « Quantités et stock » : pour chaque type (et modèle, en option), par lieu ou par entité, nombre de
  matériels en stock, attribués, en prêt (dont en retard), en réparation ou autre ; un clic sur un
  nombre ouvre la liste des matériels ; exports CSV. Les accessoires du catalogue d'AssetSign sont
  comptés à part : remis, rendus, non rendus. Seuils de stock bas par type et par entité
  (sous-entités comprises), statuts « en réparation », personnes et groupes à prévenir dans la
  configuration du plugin, onglet Compléments. La tâche automatique `assetsignStockAlerts` envoie une
  notification GLPI modifiable, une seule fois par baisse ; depuis la page, « Préparer un ticket »
  ouvre un ticket de réapprovisionnement prérempli, jamais créé d'office. Cinq cartes pour le tableau
  de bord de GLPI. Tout est limité aux entités actives et aux types de matériel que l'utilisateur
  peut lire.
- **Inventaire physique : lieu du technicien, correction et filtres** (#570). En saisie manuelle comme
  à la caméra, le technicien choisit le lieu où il se trouve, parmi le lieu de la campagne et ses
  sous-lieux si elle les inclut ; il est enregistré avec chaque scan, affiché dans le rapport et ajouté
  à l'export CSV. Un matériel que GLPI range hors de ce lieu est classé « À un autre emplacement ».
  Une ligne saisie par erreur se supprime du rapport, avec confirmation, tant que la campagne est
  ouverte (droit de modification AssetSign) ; elle reste listée sous le rapport avec son auteur et la
  date. Un filtre par colonne aide à retrouver un matériel dans un grand rapport.
- **Qui a préparé, à qui le matériel était affecté, qui l'a remis** (#572). Chaque fiche enregistre
  trois informations distinctes : la personne qui l'a préparée, l'utilisateur et les groupes auxquels
  le matériel était affecté avant la remise (relevés à la création, jamais recalculés ensuite) et la
  personne qui le remet en main propre (par défaut celle qui prépare, modifiable jusqu'à la
  signature). Elles figurent sur la fiche, dans quatre colonnes à ajouter à la liste des attributions
  et sur le PDF : la partie qui remet à gauche, le bénéficiaire à droite, avec un emplacement de
  signature pour chacun sur le document à signer à la main. Quatre réglages par entité (onglet
  Compléments) masquent chaque information ou les adresses e-mail. Les fiches antérieures indiquent
  « Non enregistré » et les PDF déjà signés ne changent pas.

### Changed

- Affichage des éléments liés (matériels, personnes, tickets) aligné sur les droits de GLPI.
- « Relancer », « Copier un nouveau lien » et « Annuler » suivent les droits de GLPI sur la fiche.
- **Liste des attributions allégée** (#571). Le tableau « Attributions en attente de signature »,
  qui répétait la liste, est retiré : « Copier un nouveau lien », « Relancer » et « Annuler » sont
  maintenant sur les lignes de la liste, colonne « Actions » (ajoutée une fois aux colonnes déjà
  choisies, avec le matériel). La page s'ouvre sur les attributions en attente ; sans aucune fiche en
  attente, elle affiche la liste complète et le dit. Nouveau compteur « Toutes les attributions », et
  le compteur du filtre affiché est mis en évidence. Les liens avec un filtre, la dernière recherche
  de la session et la recherche enregistrée par défaut restent prioritaires.
- La colonne « Matériel » de la liste affiche le nom du matériel (lien si l'utilisateur peut le lire)
  au lieu de son numéro interne ; une colonne PDF sans document est vide au lieu d'afficher « 0 ».
- Les cartes du tableau de bord ouvrent la liste filtrée sur les fiches qu'elles comptent.
- Actions proposées sur un matériel ou un ticket alignées sur les droits de GLPI.

### Fixed

- Inventaire physique : la clôture d'une campagne demande de nouveau confirmation (#570).

## [2.43.0] - 2026-12-29

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Export en lot des documents signés** (#555). Parc > AssetSign > Attributions, page « Export des
  documents signés » : archive ZIP des fiches signées, attestations de détention, chartes,
  récapitulatifs de départ et attestations d'effacement, filtrée par période, entité, type de fiche,
  signature (en ligne ou sur papier), personne et matériel ; action de masse « Exporter les fiches
  signées (ZIP) » sur la liste des fiches. Les fichiers signés sont copiés tels quels. L'archive
  contient un index CSV des preuves : référence, type, bénéficiaire, matériel, date, méthode,
  empreinte SHA-256 enregistrée, empreinte du fichier réellement placé dans l'archive et résultat du
  contrôle d'intégrité ; un fichier absent ou illisible y est signalé. Chaque document est vérifié
  un par un (droit de lecture et entité). Jusqu'à 50 documents et 50 Mo, l'archive est envoyée
  aussitôt puis supprimée ; au-delà (2 000 documents et 1 Go au plus), la tâche automatique
  `assetsignProofExport` la prépare hors de la racine web, pour son demandeur seulement, qui doit
  toujours avoir accès à chaque document au téléchargement. Elle est supprimée après un délai
  réglable (7 jours par défaut, Configuration, onglet Compléments) et à la désinstallation. Chaque
  export est inscrit dans les journaux de GLPI.

## [2.42.0] - 2026-12-28

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Durée de conservation des fiches terminées** (#510, RGPD). Configuration, rubrique Fiches
  signées, page « Durée de conservation », par entité : désactivée par défaut, mode simulation (la
  tâche automatique `assetsignRetention` compte chaque jour les fiches concernées sans rien modifier)
  ou mode actif, délai de 1 à 100 ans (5 par défaut). Passé le délai, une fiche terminée perd
  l'identité du bénéficiaire (compte, bénéficiaire extérieur, délégué, responsable qui
  contresigne), les traces de signature (nom, e-mail, adresse IP, navigateur, témoin), les
  commentaires libres, ses liens de signature et son historique propre ; le matériel, la
  référence, le type, le statut, les dates, le technicien, l'état des lieux et l'empreinte du PDF
  restent. Jamais une fiche en cours ni la dernière fiche d'un matériel encore attribué. La page
  affiche avant activation ce qui est effacé, ce qui est gardé et pourquoi, et un aperçu du
  nombre de fiches et de PDF concernés qui suit le délai saisi. Les PDF signés sont gardés par
  défaut ; leur suppression définitive est une option à part, enregistrée seulement avec une case
  de confirmation. Chaque passage est consigné dans les journaux de GLPI ; une fiche anonymisée
  porte un bandeau et une ligne d'historique ; le contrôle d'intégrité ignore les fiches dont les
  PDF ont été supprimés à dessein.

- **Remplacement d'un matériel par un autre : une seule fiche signée** (#538). Sur la page
  Nouvelle attribution, carte « Remplacement », ou bouton « Remplacer » de chaque ligne du
  Renouvellement du parc : choix du nouveau matériel libre (même type ou autre type géré), motif
  (panne, garantie, renouvellement, autre), statut à donner à l'ancien matériel, état constaté, puis
  report case par case vers le nouveau matériel, avec un aperçu des valeurs de l'ancien et du
  nouveau : groupe, lieu, contact, contrats, documents (rien n'est reporté sans être coché). La
  fiche est une remise ordinaire du nouveau matériel (même PDF, lien, signature sur place ou
  papier, délégation, droits) qui porte une section « Matériel restitué » : la personne signe une
  seule fois. Rien ne change dans GLPI avant la signature ; à la signature, le nouveau matériel lui
  est attribué avec les reports cochés, l'ancien lui est retiré avec le statut choisi, sans fiche
  supplémentaire, et chaque passeport garde le lien (« Remplace », « Remplacé par »). Une fiche
  annulée ou expirée ne change rien. Réservé au droit de modification des attributions et des deux
  matériels.

- **Compte rendu d'intervention signé, rattaché au ticket** (#536). Nouvel onglet « Compte rendu
  d'intervention » sur les tickets : le technicien voit ce que contiendra le compte rendu (demandeurs,
  techniciens, matériels liés, tâches publiques avec date et durée, solution, temps passé ; tâches
  privées seulement sur demande), choisit le demandeur qui signe, complète le reste à faire et ses
  remarques, puis l'envoie. C'est une variante du circuit des fiches signées, pas un nouveau moteur :
  gabarit par entité (Configuration, Fiches signées, onglet « Compte rendu d'intervention »), PDF figé
  avec empreinte, lien de signature et notification, signature sur place depuis l'onglet, relances,
  expiration et version papier. Le contenu est figé à l'envoi. À la signature, le PDF signé est joint
  au ticket et aux matériels du compte rendu, un suivi public l'annonce ; le ticket n'est jamais résolu
  automatiquement. Droit dédié « Comptes rendus d'intervention » (lire, créer, faire signer sur place),
  accordé à l'installation aux profils Admin et Technician. Référence de document : code « CRI ».

- **Matériel à récupérer : délai d'alerte réglable par entité** (#507). Configuration, onglet
  Restitution : « Délai d'alerte avant la date de fin (jours) », de 1 à 365, 30 par défaut, hérité
  des entités parentes comme les autres réglages. La page l'utilise par défaut ; les choix 7, 15,
  30, 60 et 90 jours restent proposés pour consulter, sans rien enregistrer. Les cartes du tableau
  de bord suivent le réglage de l'entité active, ou le plus grand délai des entités actives quand
  plusieurs le sont, pour ne cacher aucune personne. Seul un profil qui peut modifier la
  configuration du plugin change le réglage.

- **Matériel à récupérer** (#507, ISO 27001 A.5.11, restitution des actifs) : nouvelle page
  Parc > AssetSign > Attributions > Matériel à récupérer. Elle liste le matériel géré par AssetSign,
  dans vos entités, encore attribué à un compte GLPI désactivé, supprimé, dont la date de fin est
  passée ou arrive dans le délai choisi (7 à 90 jours, 30 par défaut) : personne, état du compte,
  date de fin, matériel, date de la dernière attribution signée, départ en cours ou non. Elle
  couvre ce que les déclencheurs de départ ne voient pas : compte désactivé avant l'installation du
  plugin ou l'activation du déclencheur, compte supprimé, date de fin passée sans désactivation.
  Le bouton « Préparer le départ » de chaque personne lance le départ manuel existant ; rien n'est
  fait automatiquement et rien n'est stocké (calcul à la volée sur les champs du compte). Page
  réservée aux profils qui lisent les attributions et les utilisateurs. Deux cartes pour le tableau
  de bord de GLPI (« Personnes dont le matériel est à récupérer », « Matériels à récupérer »)
  mènent à la page.
- **Signature du technicien sur les fiches d'attribution et de restitution** (#506, en option) :
  deux réglages par entité, désactivés par défaut et hérités comme les autres (Configuration >
  AssetSign, onglet « Signatures supplémentaires ») : « Faire signer le technicien sur les fiches
  d'attribution » et « … de restitution ». Une fois le bénéficiaire (et le responsable qui
  contresigne, s'il y en a un) signé, la fiche passe à « Signé par le bénéficiaire, en attente du
  technicien » ; le technicien de la fiche la signe ensuite depuis la fiche, déjà connecté, avec le
  pavé de signature des fiches de maintenance (sans lien ni e-mail). Elle ne devient « Signée »
  qu'après sa signature : notification « signée », ticket lié, désaffectation d'une restitution et
  passation attendent cette étape, et la fiche n'est ni relancée ni expirée entre-temps. Le PDF
  final porte toutes les signatures, le titre GLPI du technicien sous la sienne, et un tableau des
  preuves (signataire, adresse IP, horodatage, empreinte SHA-256 de chaque document signé) ; il est
  contrôlé par le contrôle d'intégrité des preuves. Seul le technicien de la fiche peut signer,
  contrôlé côté serveur. L'exigence est figée à l'envoi de la fiche : les fiches déjà envoyées, et
  celles d'un dossier de départ, ne changent pas. Technicien indisponible : qui peut déjà modifier
  la fiche peut la réattribuer à un autre technicien (compte actif ayant accès à l'entité de la
  fiche) ou l'annuler, les deux actions étant tracées dans l'historique GLPI. Les fiches qui
  attendent un technicien apparaissent dans son bandeau et sa page « Mes documents à signer ». Une fiche sans
  technicien renseigné reste à une seule signature. Réglages désactivés : rien ne change.
- **Calendrier des échéances** (#374). Nouvel onglet « Échéances » de Parc > AssetSign > Pilotage
  du parc : une vue du mois qui regroupe les retours de prêt prévus, les liens de signature qui
  expirent, les dates limites des campagnes d'attestation ouvertes, les départs, les fins de compte
  d'une personne qui détient encore du matériel sans départ préparé et les fins de garantie du
  matériel géré. Pastilles de couleur par type dans la grille, liste détaillée avec un lien vers
  chaque fiche, mention « En retard » pour ce qui reste à faire, filtres par entité, technicien et
  type conservés d'un mois à l'autre. Les échéances d'un technicien apparaissent aussi dans le
  planning de GLPI (Assistance > Planning, filtre « Échéances », journées entières non modifiables,
  export iCal compris), sans occuper sa journée dans la recherche de disponibilités. Lecture seule,
  sans réglage ; chaque technicien ne voit que ses entités. Les calculs existants sont réutilisés (prêts en cours, matériel à récupérer) et la
  fin de garantie n'est plus calculée qu'à un seul endroit, partagé avec le passeport du matériel.
- **Assistant de première configuration** (#512), composant commun de la charte
  (parime/glpi-plugin-template#37). Configuration > Plugins > AssetSign : à la première visite d'un
  administrateur, tant qu'une étape reste à faire, l'assistant s'ouvre à la place de la page (une
  fois par session). Huit étapes pour l'entité réglée : types de matériel, déclencheurs, modèles de
  fiche, nom et logo, signatures supplémentaires, charte informatique, notifications et envoi
  d'e-mails de GLPI, droits des profils. L'état de chacune (Fait, À faire, Facultatif) est calculé à
  chaque affichage à partir de la configuration réelle, avec un badge de couleur et une icône, le
  chemin du menu et un bouton vers l'onglet concerné ; la page de configuration propose alors le
  retour à l'assistant. « Passer » écarte une étape ; « Passer l'assistant » et « Terminer »
  l'empêchent de se rouvrir seul ; un encadré sous « Version du plugin » y ramène. L'assistant ne
  modifie aucun réglage ; son propre état est retiré à la désinstallation. Un lien vers une page
  d'une rubrique de la configuration (#tab-delegation...) ouvre désormais la bonne page.
- **Sauvegarde des données du plugin avant la désinstallation et avant chaque mise à jour, avec
  restauration** (#511). Composant commun du modèle de plugin (parime/glpi-plugin-template#41),
  comme l'inventaire Docker : export complet sous `files/_plugins/assetsign/backups/` avant la
  désinstallation (arrêtée avant toute suppression si l'export ou l'archive des références de
  document échoue, actions automatiques réenregistrées), copie `pre-update-<version>` avant chaque
  migration (jamais écrasée après un échec ; mise à jour non lancée si la copie échoue), commandes
  console `plugins:assetsign:backup:list`, `create`, `restore` et `rollback`, simulées sans
  `--apply`. Fichiers signés avec la clé de GLPI, hors de la racine web, jamais servis par une page ;
  adresse du webhook copiée chiffrée. Propre à AssetSign : le fichier contient les liens entre les
  fiches et les documents GLPI, jamais les documents eux-mêmes (PDF signés, pièces jointes, photos),
  ce que l'en-tête, la liste et chaque restauration affichent ; la simulation compte les documents
  cités devenus introuvables ; tables liées par clé étrangère restaurées dans l'ordre. Procédure SQL
  documentée pour lancer le retour arrière quand le plugin ne s'active plus.

### Changed

- **CI : une PR de documentation seule ne lance plus les jobs lourds** (glpi-plugin-security
  v1.15.6). README et autres `.md` de la racine, `.md` et captures de `docs/`, fragments de
  CHANGELOG, formulaires d'issue et fiche du catalogue : installations dans un vrai GLPI, PHPUnit,
  parcours des pages, mise à jour et tests d'intégration sont sautés (« skipped », accepté pour un
  contrôle exigé). Tout autre fichier, même inconnu, lance tout ; push, nuit et lancement manuel
  aussi. Les contrôles légers (charte, fiche du catalogue par xmllint, archive, secrets, Semgrep,
  CodeQL) et l'analyse SonarQube Cloud tournent toujours. « Quality Gate » échoue désormais si un
  job attendu échoue ou est annulé : avant, il était sauté, ce que GitHub compte comme réussi.

### Documentation

- **Fiche du catalogue : section « Avec nos autres plugins »** (`assetsign.xml`). Une liste dit ce
  qu'AssetSign fait avec Configuration GLPI Auto (déclencheurs, nom de l'entreprise et lien de la
  charte renseignés, catégories et gabarits d'arrivée et de départ repris) et avec GRC Manager
  (preuves ISO 27001, version approuvée de la charte, départs dans les revues des accès, chaîne de
  possession sur les incidents), et présente Inventaire Docker et FinOps en complément. Les
  phrases « Logiciel libre (GPL), auto-hébergé. Interface et e-mails en 8 langues. » et « ni
  abonnement » sont retirées : elles n'apprenaient rien.
- **Badge de traduction retiré des README** : le badge Weblate s'affichait cassé en tête de
  `README.md` et `README.en.md`. Il quitte la ligne des badges et la section des traductions, qui
  garde son lien texte vers Hosted Weblate.
- **Captures d'écran du catalogue refaites** : sept nouvelles captures pour la fiche du plugin sur
  la marketplace GLPI (`assetsign.xml`), sur des données entièrement fictives (« Démo SA ») :
  page de signature, fiche de remise PDF signée, « Mes équipements et documents » en interface
  simplifiée avec son entrée dans le bandeau, signature d'une charte informatique, inventaire
  physique avec son rapport de rapprochement, renouvellement du parc et passeport du matériel.
  Les captures du README (fiche de remise, page de signature) et le PDF du guide sont mis à jour.
  Les nouvelles captures sont déclarées dans `assetsign.xml` par une seconde PR, une fois les
  fichiers présents sur main (la CI vérifie que chaque URL du XML répond).
  Les sept captures sont déclarées dans `assetsign.xml` à la place des anciennes.

### Fixed

- **Commentaires CSRF** : le hook `csrf_compliant`, ignoré par GLPI depuis la version 11.0, est
  retiré de `setup.php` ; les commentaires de `front/config.php`, `front/configtransfer.php` et
  `TROUBLESHOOTING.md` décrivent le contrôle central des deux versions (jeton sous GLPI 11, en-têtes
  `Origin` et `Sec-Fetch-Site` sous GLPI 12). Aucun changement de comportement.

### Security

- **Contrôles de sécurité communs v1.18.1** (parime/glpi-plugin-security#62) : images Docker de la
  CI tirées avec miroir et relances (action `docker-pull`), et seuil du cliquet de couverture
  (`.github/coverage-baseline.txt`, 90,8 %).
- **Contrôles de sécurité communs v1.17.0** (depuis v1.16.1, parime/glpi-plugin-security#62) :
  cliquet de couverture des tests (la couverture globale, tests unitaires et d'intégration, ne peut
  plus passer de plus de 0,5 point sous le seuil `.github/coverage-baseline.txt`, qui ne fait que
  monter), OpenSSF Scorecard (`.github/workflows/scorecard.yml`), rapport qualité joint à chaque
  version publiée (couverture, notes SonarQube Cloud, PHPStan, tests, Scorecard, contrôles du
  commit), badges OpenSSF Scorecard et niveau PHPStan dans les README.
- **Contrôles de sécurité communs v1.16.1** (depuis v1.15.6) : règle Semgrep bloquante contre un
  secret déchiffré par `GLPIKey::decrypt()` écrit dans un fichier ou un journal, essai CSRF de la
  matrice d'accès commune valable sous GLPI 12 (en-têtes `Origin` et `Sec-Fetch-Site`
  d'un autre site), téléchargement d'axe-core fiable pour le parcours des pages (registre npm,
  jsDelivr puis unpkg, empreinte vérifiée).
- **Contrôles de sécurité communs v1.15.5** (parime/glpi-plugin-security#80) : le badge Weblate
  sort du jeu commun de badges du README et donne un avertissement s'il revient.

## [2.41.0] - 2026-12-24

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Entrée dans le bandeau de l'interface simplifiée** (#523) : AssetSign a sa propre entrée au
  premier niveau du bandeau principal, à côté de Tickets, Réservations et FAQ, au lieu du
  sous-menu « Assetsign & Signatures » du menu Plugins. Elle mène à « Mon matériel et mes
  documents » (signatures à faire, documents signés, chartes informatiques) et reste surlignée
  sur cette page. Intitulé par défaut « Mes équipements et documents », traduit dans la langue de
  chaque personne ; un administrateur de GLPI peut le remplacer (Configuration > Plugins >
  AssetSign, onglet Général, 50 caractères au plus, une valeur pour toutes les entités). L'entrée
  apparaît pour toute personne connectée en interface simplifiée, comme la page. L'interface
  standard ne change pas. Le crochet des plugins de GLPI pour l'interface simplifiée ne sait
  ranger une entrée que dans le menu Plugins : l'entrée passe par le crochet de redéfinition des
  menus, que GLPI 11 et 12 appliquent au bandeau de l'interface simplifiée.

## [2.40.0] - 2026-12-24

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Documentation

- **Présentation du plugin revue** (catalogue des plugins GLPI et README) : description courte et
  longue réécrites en sections avec de vraies listes Markdown, apostrophes typographiques que le
  catalogue n'échappe pas, et mises à jour avec les fonctions existantes qu'elles ne citaient pas
  (renouvellement du parc, inventaire physique, documents signés en libre-service, campagnes de
  charte, arrivées, prêts, passations, effacement des données, intégrité des preuves). Mots-clés :
  15 par langue, alignés FR/EN. Capture du passeport matériel ajoutée au catalogue. Le plugin est
  traduit en 8 langues, pas 5 comme l'annonçaient le catalogue et le README.

## [2.39.0] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Inventaire physique : saisie à la douchette sans souris** (#519) : le champ « Saisie manuelle »
  a le focus à l'ouverture de la campagne et le garde après chaque saisie, validée par Entrée (flux
  d'une douchette CODE128) ou par le bouton Enregistrer. Les codes partent l'un après l'autre sans
  recharger la page : on peut enchaîner les scans rapidement sans en perdre ni en envoyer deux
  fois. Le résultat de chaque scan s'affiche discrètement sous le champ et le rapport se met à jour
  seul.
- **Numéros d'inventaire en doublon** (#519) : le message d'avertissement disparaît. Si au moins un
  des matériels portant ce numéro est attendu dans le lieu, il est (ou ils sont) marqué(s)
  « Trouvé » ; sinon le code est ajouté au rapport avec le nouveau statut « En trop (doublon) »,
  repris dans l'export CSV. Nouvelle colonne `is_duplicate` dans la table des scans (migration).
- **Migration de la charte unique** (#517) : la charte d'avant (texte du gabarit d'attribution
  par défaut et lien vers la charte complète) devient automatiquement la première charte,
  « Charte informatique », révision 1, avec ses campagnes et ses signatures existantes. Elle est
  active si des campagnes de charte ou la signature périodique existaient, inactive sinon.

### Fixed

- **Inventaire physique : scans par la caméra refusés** (#519) : sur GLPI 11 et 12, chaque envoi
  de la caméra recevait « L'action que vous avez réalisée n'est pas autorisée » (jeton CSRF attendu
  dans l'en-tête `X-Glpi-Csrf-Token` des requêtes AJAX). Le jeton y est désormais envoyé.
- **Accès refusé sur l'arrivée ou le départ avec un profil non super-admin** (#522) : « Préparer
  l'arrivée » et « Préparer le départ » exigeaient l'accès à l'entité **par défaut** de la personne,
  souvent restée la racine (import LDAP, compte créé sans règle d'entité). Un technicien limité à
  une entité fille, avec tous les droits AssetSign, obtenait donc un 403 alors que GLPI lui laissait
  ouvrir la fiche de la personne. Le contrôle est désormais celui de GLPI (droit « Utilisateurs :
  Lire », entités où la personne est habilitée) et le dossier est créé dans une entité de la
  personne que le technicien voit. Une personne hors de son périmètre reste refusée, avec un message
  qui nomme la cause. Droits minimaux documentés dans le README.

### Added

- **Plusieurs chartes informatiques** (#517) : responsabilité du matériel, usage de l'IA,
  éthique, confidentialité... Chaque charte a un nom, une révision (indicatif et date) et un
  contenu. Les signatures sont suivies par charte et par révision : une nouvelle révision demande
  une nouvelle signature, les signatures précédentes restent dans l'historique de la charte. Les
  chartes se gèrent dans la Configuration du plugin, nouvelle rubrique « Chartes informatiques »
  (avec les réglages de signature périodique et de re-signature), sans nouveau menu. Le lancement
  d'une campagne de charte propose la charte à faire signer ; le renouvellement automatique et la
  re-signature automatique traitent chaque charte active de l'entité.
- **« Mes chartes informatiques »** dans « Mon matériel et mes documents » (interface simplifiée
  comprise) : les chartes qui concernent la personne, avec le lien vers la charte, la révision en
  vigueur, la révision signée et sa date (PDF), ou le bouton « Signer ». Sans campagne en cours, la
  personne peut signer la révision en vigueur à tout moment (signature à la demande, sans relance
  ni ticket). Le même état apparaît sur la fiche Utilisateur, onglet du plugin.
- **Charte tirée de la base de connaissances ou d'un document GLPI** (#517) : le contenu d'une
  charte peut être son propre texte, un article de la base de connaissances ou un document GLPI,
  sans recopie. Les droits de GLPI s'appliquent à chaque lecteur : une personne qui ne peut pas
  lire l'article ou ouvrir le document ne le voit ni sur la page de signature ni dans
  l'historique, et la page lui explique qu'elle ne peut pas signer. Un texte figé (titre et texte
  de l'article, ou nom et empreinte du document) reste la preuve de ce qui a été signé ; un
  article modifié change l'empreinte et l'administrateur est invité à indiquer une nouvelle
  révision.

## [2.38.4] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- **États parents dans les exclusions du renouvellement du parc** (#504) : les listes d'États de la
  Configuration affichent le nom complet (« Retiré > Perdu / Vol »), triées pour que chaque État
  parent précède ses sous-États ; un parent ne se confond plus avec un sous-État de même nom.
  Un État parent exclu du renouvellement (coché ici ou réglé dans l'onglet Sortie du parc) exclut
  aussi tous ses sous-États, y compris ceux créés plus tard ; ils apparaissent cochés et grisés,
  avec la mention « inclus par le parent ».

## [2.38.3] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- **Archive publiée sans consignes des assistants de code** : `AGENTS.md`, destiné aux assistants
  de code qui travaillent sur le dépôt, est un fichier de développement ; il est exclu de l'archive
  (`export-ignore`). Aucun changement du plugin.

### Security

- **Contrôles de sécurité communs v1.15.4** : le contrôle de l'archive publiée refuse aussi les
  consignes destinées aux assistants de code (`AGENTS.md`, `CLAUDE.md`, `.cursorrules`).

## [2.38.2] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Security

- **Contrôles de sécurité communs v1.15.3** : l'archive publiée est contrôlée aussi pour les
  documents et scripts internes (`composer.lock` de dev, `CHARTE.md`, `tools/`, brouillons sous
  `docs/`), et un contrôle dans un vrai GLPI vérifie que tout secret chiffré par GLPIKey est déclaré
  à GLPI (rechiffré par `php bin/console security:change_key`).

## [2.38.1] - 2026-12-23

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- Renouvellement du parc (#498) : les matériels dont l'État signifie qu'ils ne sont plus dans le
  parc (perdu, volé, recyclé, donné...) sont exclus des listes, des compteurs et des montants. Les
  États se choisissent dans la Configuration (onglet Général, section Renouvellement du parc) ; les
  États qui déclenchent un don, une vente, une destruction ou la réforme sont aussi exclus. Les
  matériels à la corbeille et les gabarits restent exclus.
- Devise réglable (#498) : le symbole monétaire (euro par défaut) et sa position (avant ou après le
  montant) s'appliquent aux montants du renouvellement du parc, au changement mensuel et au prix des
  fiches de vente. Les nombres suivent le format choisi dans les préférences GLPI.

## [2.38.0] - 2026-12-22

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- Documents signés (#494) : dans « Mon matériel et mes documents » (libre-service), une section
  « Mes documents signés » liste tous les documents que l'utilisateur a signés, y compris pour du
  matériel déjà rendu : date de signature, nature du document (remise, restitution, don, vente,
  attestation de détention, charte informatique, récapitulatif de départ), matériel ou campagne
  concernés, et un bouton « PDF ». La même liste figure dans l'onglet « Attributions » de la fiche
  d'un utilisateur, pour qu'un technicien récupère ses documents signés. Un document n'est servi
  qu'à la personne concernée, ou à un utilisateur qui a le droit de lecture du plugin sur l'entité
  du document.

## [2.37.1] - 2026-12-22

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Security

- Adresse du webhook Teams, Slack ou Mattermost reprise au changement de clé de GLPI : sa colonne,
  chiffrée par la clé de GLPI, est désormais déclarée à GLPI, si bien que la commande de changement
  de clé (`glpi:security:change_key`) la rechiffre comme les autres secrets. Sans cela, les avis
  n'étaient plus envoyés après un changement de clé. Une entité sans webhook n'apparaît plus comme
  configurée après un changement de clé. Si la clé de GLPI a déjà été changée depuis
  l'enregistrement d'un webhook, saisissez à nouveau son adresse dans la configuration du plugin.

## [2.37.0] - 2026-12-22

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- Passation groupée (#380) : tout le matériel d'un détenteur passe à une autre personne en une
  fois, depuis la carte « Passation groupée » de l'onglet AssetSign de l'utilisateur ou le lien de
  la page « Nouvelle attribution ». Un aperçu liste son matériel par entité, coché quand il peut
  être transféré, sinon grisé avec la raison (droit de modification, type non géré par l'entité,
  passation désactivée, départ en cours, fiche déjà en cours, attestation d'effacement exigée) ; le
  matériel hors du périmètre de l'utilisateur n'est pas listé, seulement compté. À la validation,
  chaque matériel est contrôlé de nouveau, puis la passation directe (#370) est réutilisée : une
  restitution pour le détenteur actuel et une remise pour la nouvelle personne par entité, le
  premier ordinateur en matériel principal et le reste en matériel remis avec (une passation par
  matériel si l'entité n'attribue pas le matériel remis avec). L'attribution GLPI ne change
  qu'après les deux signatures et chaque matériel reçoit son événement de passeport. Le PDF unique
  réunissant les deux signatures, proposé dans l'issue, n'est pas encore fait.
- Signalement et Catalogue de services (#479) : un réglage par entité (Configuration du plugin,
  onglet Général) choisit ce que fait « Signaler un problème » dans « Mon matériel » :
  - créer directement le ticket, comme avant (par défaut, rien ne change à la mise à jour) ;
  - désactiver le signalement : boutons masqués et signalement refusé côté serveur, la liste du
    matériel et les documents restent visibles ;
  - renvoyer vers l'accueil du Catalogue de services de GLPI ;
  - renvoyer vers un formulaire du catalogue choisi pour chaque problème (panne, casse, perte,
    vol). Le matériel est prérempli dans les questions « Élément » du formulaire qui portent sur
    son type (paramètre d'URL du cœur) ; les autres questions ne peuvent pas être préremplies.
    Sans formulaire choisi, ou formulaire désactivé : accueil du catalogue.
  Les sous-entités sans réglage propre reprennent celui de leur entité parente.
- PDF de passation unique (#482) : quand l'ancien détenteur a signé la restitution et le nouveau
  détenteur la remise, un seul PDF « Passation de matériel » est généré et joint aux deux fiches,
  au matériel et aux deux personnes. Il liste le matériel transmis, les deux détenteurs et les deux
  signatures datées (image, mode de signature, témoin, empreinte SHA-256 du PDF signé de chaque
  fiche), dans la langue du nouveau détenteur. Un bouton « Télécharger le PDF de passation » apparaît
  dans l'encadré de passation des deux fiches. L'image de la première signature est gardée le temps
  de la seconde, puis effacée (y compris si la passation est annulée).
  qu'après les deux signatures et chaque matériel reçoit son événement de passeport.

### Fixed

- Schéma de la configuration après une mise à jour (#449) : 31 colonnes ajoutées par les
  migrations avaient un autre type qu'à l'installation neuve (`int` signé au lieu de
  `int unsigned`, `varchar(255)` au lieu de `varchar(7)` pour les couleurs du score de santé).
  La mise à jour aligne désormais ces types et conserve les réglages enregistrés ; seule une
  valeur que le nouveau type ne peut pas contenir, déjà refusée par le plugin, reprend sa
  valeur par défaut.

## [2.36.2] - 2026-12-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- Logo absent du PDF de l'attestation de détention (#481) : le logo de l'entité, visible dans
  l'aperçu, n'était pas transmis au PDF signé de l'attestation de détention (et de la charte
  informatique), ni au rapport de campagne ni au récapitulatif de départ ; seul le nom de la
  société y figurait. Ces trois documents portent désormais le logo, comme les fiches de remise,
  de maintenance, d'effacement et la chaîne de détention. Un test génère ces PDF avec un logo PNG
  transparent et entrelacé et vérifie que l'image y est bien incluse.

- Langue des exemples (#474) : les accessoires (« Chargeur », « Souris »…) et le kit d'exemple
  créés à l'installation étaient toujours en français. Une nouvelle installation les crée dans la
  langue par défaut de GLPI. Une installation existante n'est pas renommée d'office : la page du
  plugin (onglet Général) propose « Renommer dans la langue par défaut », avec confirmation, à qui
  peut modifier ces intitulés ; seules les lignes encore nommées exactement comme à la livraison
  sont renommées.

## [2.36.1] - 2026-12-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- Langue des e-mails (#473) : la traduction par défaut des modèles de notification du plugin
  (fiches, campagnes d'attestation et chartes, départs) était en français. GLPI s'en sert pour un
  destinataire dont la langue n'a pas de traduction propre (en_US, pt_BR, pl_PL…), qui recevait donc
  l'e-mail en français. Elle est maintenant en anglais ; le français a ses propres traductions
  (fr_FR, fr_BE, fr_CA) et les autres langues sont conservées. À la mise à jour, seule une
  traduction par défaut encore identique au texte français livré par le plugin est remplacée : un
  modèle modifié par l'organisation reste tel quel. Les langues ajoutées depuis l'installation
  (ru_RU) sont aussi ajoutées aux modèles des campagnes et des départs.
- Langue des types de matériel (#471) : dans les campagnes d'attestation, les fiches de remise,
  les prêts, les kits, le passeport et les tickets créés par le plugin, les types de matériel
  (« Ordinateur », « Écran », « Périphérique », « Téléphone ») restaient en français quelle que
  soit la langue de la personne, et dans les e-mails des campagnes quelle que soit celle du
  destinataire. Ils suivent maintenant la langue de la session, celle du destinataire pour les
  e-mails et celle du bénéficiaire pour les PDF. Les libellés déjà enregistrés (instantanés des
  campagnes lancées, lignes des fiches) sont recalculés à l'affichage depuis le type GLPI, qui
  était déjà enregistré : aucune migration n'est nécessaire. Les événements déjà écrits dans le
  passeport (« Remis avec Ordinateur... ») gardent leur texte d'origine.

## [2.36.0] - 2026-12-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- Tests (#465) : lecture des impacts du plugin Carbon (tables simulées le temps du test),
  volumes proposés pour une attestation d'effacement, valeurs et onglets de la liste des fiches,
  colonnes par défaut semées sans écraser une personnalisation, volume des tâches planifiées,
  action de masse des étiquettes QR, onglets du passeport, repères d'état des lieux modifiés ou
  supprimés, lancement d'une campagne d'inventaire physique. Aucun changement de comportement.

### Fixed

- Relances (#467) : une fiche en retard sur son calendrier de relances (tâche planifiée arrêtée
  quelques jours, délais raccourcis, maximum relevé) recevait une relance à chaque passage de la
  tâche `assetsignReminders` jusqu'à avoir rattrapé le calendrier. Le bénéficiaire recevait une
  rafale d'e-mails. Elle reçoit maintenant une seule relance de rattrapage, puis la suivante
  quand le délai de l'étape s'est écoulé depuis la précédente, comme les relances d'un départ.
  Une relance manuelle (« Relancer maintenant ») repousse aussi la relance automatique suivante.
  Nouvelle colonne `date_last_reminder`, vide pour les fiches existantes.

## [2.35.0] - 2026-12-20

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- Entité des tickets de signalement (Configuration, onglet Général) : les tickets ouverts depuis
  « Mon matériel » (panne, casse, perte, vol) peuvent être créés dans une entité choisie, par
  exemple celle du service informatique, quelle que soit l'entité sélectionnée par l'utilisateur
  (#456). Par défaut, « Entité active du déclarant » : rien ne change. Le choix est réservé au
  droit de modifier la configuration, parmi les entités de la personne qui règle, et refusé pour
  une entité inexistante ; le déclarant ne choisit rien et le matériel ne change pas d'entité.
  Sans profil sur l'entité choisie, GLPI ne l'ajoute pas comme demandeur : son nom est écrit dans
  la description, aucun droit ne lui est donné.
- Le même réglage, renommé « Entité des tickets du plugin », s'applique à **tous** les tickets
  ouverts par AssetSign (#456) : arrivée, départ, matériel non rendu au contrôle du retour, prêt en
  retard, écart signalé sur une attestation, charte non signée à l'échéance. Par défaut, « Entité
  d'origine (déclarant ou dossier) » : chaque ticket reste dans l'entité de son dossier, rien ne
  change. Les dossiers et le matériel gardent leur entité. Toute personne que GLPI n'ajoute pas au
  ticket faute de profil sur l'entité (demandeur, personne concernée, technicien) est nommée dans
  la description ; aucun droit n'est donné. Sur une attestation, le lien vers le ticket n'est
  proposé qu'à qui peut l'ouvrir, le numéro reste affiché.

### Fixed

- Ticket de départ sans date de départ : le titre n'affiche plus « (départ le ) » vide.
- Onglet « AssetSign » des profils : un administrateur GLPI (droit « Configuration » en
  modification) le voit toujours, même sans droit AssetSign. Avec des profils renommés à
  l'installation, plus personne ne recevait les droits du plugin ni ne pouvait les accorder,
  et la page de paramétrage répondait « Vous n'avez pas les autorisations » (#457). Les autres
  profils gardent la règle : droit « Profils » et accès à AssetSign ; l'enregistrement reste
  celui du cœur (droit « Profils » en modification, jeton CSRF).
- Droits accordés à l'installation : les profils administrateurs sont reconnus à leurs droits et
  non plus à leur nom (#457). Tout profil qui a le droit « Configuration » de GLPI en modification
  reçoit tous les droits AssetSign, comme le profil « Super-Admin », à l'installation et à chaque
  mise à jour. Avec des profils renommés, aucun profil ne recevait ces droits. Aucune élévation :
  ce droit permet déjà, dans GLPI, de s'accorder n'importe quel droit. Le préréglage d'usage
  d'« Admin » et « Technician » ne change pas, et aucun autre profil ne reçoit de droit. Pour
  rejouer l'installation sur une instance déjà installée : `php bin/console plugin:install
  assetsign --force`, puis `php bin/console plugin:activate assetsign`.

### Changed

- signature_pad 5.1.9 : bibliothèque de signature embarquée mise à jour (fichier du paquet npm officiel,
  empreinte vérifiée contre `package-lock.json`). Correctif amont uniquement (le dernier segment d'un
  trait est maintenant dessiné jusqu'au dernier point), aucun changement d'API.

## [2.34.0] - 2026-12-16

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Tests

- Couverture des objets métier : mouvements (signature à la création avec empreinte de l'image et
  document rattaché au matériel, onglet du matériel, formulaires, refus d'un fichier non reçu par
  HTTP), dossiers de départ (relances selon les délais et le maximum réglés, déclencheur « date de
  fin du compte » sans doublon, tâche automatique, signature en présence d'un témoin), indicateurs
  RSE et cartes du tableau de bord limités aux entités actives, commandes console, campagnes
  d'attestation (relances des seules réponses en attente, arrêt à la date limite, filtre par
  profil), maintenance (repères de dégâts, photo locale jamais jointe), chaîne de possession
  (colonnes, onglet soumis au droit dédié), catalogues (gabarits, points de contrôle, kits) et
  mise à jour sur une base existante (aucun doublon, gabarits, points de préparation et colonnes
  par défaut semés s'ils manquent, gabarits de l'ancien type « Échange » désactivés sans être
  supprimés).
- Couverture des contrôleurs et de la preuve de signature : actions du formulaire des fiches
  (envoi d'un brouillon avec les seuls éléments cochés et la date de prêt, prêt, bénéficiaire
  inactif refusé, ticket réservé aux demandes du bénéficiaire, contrôle du retour, droit de
  modification exigé, connexions, kit, passation, photos non reçues par HTTP refusées une à une),
  contrôleurs de la chaîne de possession (seuls les champs attendus de chaque étape sont lus) et de
  l'attestation d'effacement (matériel inconnu ou hors liste blanche refusé), page de signature
  selon le rôle du jeton (document servi au bénéficiaire et au responsable, signature tapée
  interdite par l'entité, contre-signature sans signature du bénéficiaire, délégation en
  libre-service), purge des jetons, registre des références (jamais réutilisées après purge) et
  restauration de leur archive à la réinstallation, dates refusées de la version papier, appels
  sortants (hôte invalide ou non résolu, code d'erreur, serveur injoignable, adresse interne
  enregistrée en base jamais appelée) et contenu du PDF (repères de l'état des lieux sur leur vue,
  logo de l'entité, logo inutilisable ignoré).

### Security

- **Contrôles de sécurité communs v1.15.2** (parime/glpi-plugin-security#71) : la règle Semgrep
  sur la liste d'adresses autorisées ne signale plus `Toolbox::callCurl()` appelé avec
  `check_url_safeness` à `true`, déjà contrôlé par GLPI lui-même. Archive publiée allégée de
  l'outillage de développement (`tools/`) et de la note de conception interne (`docs/design/`).
- Webhook de messagerie refusé par la liste `GLPI_SERVERSIDE_URL_ALLOWLIST` : l'enregistrement n'affiche
  que le message de la liste, et l'envoi de test d'une adresse déjà enregistrée puis refusée indique
  cette cause au lieu d'un échec générique ; le refus est écrit au journal assetsign, sans appel
  réseau (constat de la recette navigateur).
- **Contrôles de sécurité communs v1.15.0** : règles Semgrep sur les exports CSV (formules
  neutralisées) et sur la liste d'adresses autorisées de GLPI pour les appels HTTP sortants ;
  analyse SonarQube Cloud par le même workflow commun ; `sonar-project.properties` exclu de
  l'archive publiée.
- Exports CSV (campagne d'attestation, contrôle d'intégrité, inventaire physique, renouvellement du
  parc) : chaque cellule, en-têtes compris, passe par un point unique, `Security\CsvCell`. Une
  cellule qui commence par `=`, `+`, `-`, `@`, une tabulation ou un retour chariot est préfixée d'une
  apostrophe, pour qu'un tableur ne l'interprète pas comme une formule ; les nombres restent
  intacts. L'export du renouvellement du parc (nom du matériel, utilisateur, type) n'était pas
  protégé ; les trois copies de la neutralisation dans les autres exports sont retirées.
- Appels HTTP sortants (webhooks de messagerie, vérification de la dernière version) : respecte la
  liste `GLPI_SERVERSIDE_URL_ALLOWLIST` de GLPI 11 (protocole et hôte ; le port n'est pas contrôlé,
  pour ne pas couper les connecteurs existants), comme les webhooks, flux RSS et calendriers
  externes du cœur (`Toolbox::isUrlSafe()`). Une adresse refusée n'est jamais appelée, en plus du
  refus des adresses internes, qui ne change pas ; les redirections restent jamais suivies. Le
  refus est expliqué à l'enregistrement de l'adresse du webhook. GLPI 12 n'a plus cette liste
  (contextes `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS`, déjà pris en charge).

### Changed

- CI : gettext et les autres paquets sont installés même quand un dépôt tiers du runner GitHub
  (packages.microsoft.com, 403 sur Ubuntu 26.04) fait échouer `apt-get update` ; contrôles communs
  passés à v1.15.1 (même correctif dans les tests d'intégration).
- Tests : couverture de la configuration. Installation neuve (configuration de l'entité racine
  semée) et mise à jour d'une base restée au premier schéma : mêmes colonnes et valeurs par défaut
  qu'une installation neuve, réglages existants conservés. Onglet de l'entité réservé au droit de
  configuration, logos refusés (envoi en échec, fichier non reçu par le formulaire, dimensions),
  logo imposé par l'entité parente la plus proche, types d'actifs personnalisés actifs seulement.
  Import et export : fichiers malformés refusés (liste, version, exclusions, statuts, gabarits,
  logo vide ou trop lourd), fichier lu seulement s'il vient d'un envoi, nom de fichier d'export
  sans caractère spécial, logo exporté seulement s'il s'agit d'une image, gabarit modifié mis à jour
  seulement avec le droit de modification.
- Tests : couverture des notifications (attestations de détention et chartes, dossiers de départ,
  fiches) : destinataires retenus pour chaque cible du plugin (personne qui atteste, auteur de la
  campagne, personne qui part, technicien, délégué, responsable), aucun destinataire sans adresse
  ni pour un utilisateur supprimé, balises des modèles, et installation, réparation (traduction
  manquante, ancienne cible « technicien en charge ») et désinstallation des notifications.

### Fixed

- Points de contrôle proposés à l'installation (maintenance et préparation de poste) traduits dans
  la langue de la personne : onglet Maintenance, fiche, PDF et message des points obligatoires
  manquants, triés sur le libellé affiché. Les points créés ou renommés par un administrateur restent
  tels quels ; rien n'est modifié en base (#451).

## [2.33.1] - 2026-12-12

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Security

- Formulaires : un type de matériel reçu d'un formulaire n'est plus instancié que s'il figure dans la liste
  blanche des matériels gérés par le plugin (nouveau `Security\AssetTypes`), et non plus dès qu'il s'agit
  d'une classe GLPI. Concerne les fiches de maintenance, mouvements, données environnementales, valeur
  résiduelle, reprise de l'historique du passeport, chaîne de possession, attestation d'effacement, étiquette
  QR code, création manuelle de fiche et affectation depuis l'onglet utilisateur (#438).
- Noms des fichiers temporaires (PDF, photos, justificatifs) et identifiants de formulaire tirés par
  `random_bytes()` / `random_int()` au lieu de `uniqid()` / `mt_rand()` (#438).
- CI : chemins des scripts Python normalisés et confinés au dépôt, workflows réutilisables épinglés par SHA,
  téléchargements limités à https, yamllint en version figée (#438).

## [2.33.0] - 2026-12-12

### Added

- Traduction russe (ru_RU) de l'interface et des notifications par défaut, contribuée par @UncleTomsCabi (#428).
- Restitution : les accessoires remis lors de l'attribution (chargeur, sacoche, souris...) sont repris
  automatiquement sur la fiche de restitution, qu'elle vienne du menu AssetSign, d'un changement de statut,
  d'une passation ou d'un dossier de départ (#431). Ils sont cochés « rendus » ; la personne qui prépare la
  fiche décoche ceux qui n'ont pas été rendus, et le document indique « Rendu » ou « Non rendu ». Seuls les
  accessoires remis à la même personne et visibles dans l'entité de la fiche sont repris ; ceux déjà rendus
  sur une restitution précédente ne le sont plus.

### Fixed

- Restitution déclenchée par l'État du matériel (« Déclenchement par État du matériel ») : une fois la fiche
  signée (en ligne, sur place ou sur papier), l'utilisateur est retiré du matériel dans GLPI, comme pour une
  restitution préparée depuis le menu AssetSign. Vaut aussi pour les fiches déjà en attente. Rien ne change si
  le matériel a entre-temps été attribué à quelqu'un d'autre, ni pour les fiches d'un départ ou d'une passation.
  Une ligne de l'historique du matériel et de la fiche trace le retrait (#430).

### Changed

- **CI : analyse SonarQube Cloud** (parime/glpi-plugin-security#62). La couverture des tests
  PHPUnit (pcov, vrai GLPI) est transmise à SonarQube Cloud, réglages dans
  `sonar-project.properties`, badges qualité dans les README.
- PHPStan 2.4.0 (outil de développement, #432) : deux conditions redondantes du suivi des détenteurs
  simplifiées, sans changement de comportement. Le test de l'arrivée simule un technicien connecté,
  comme l'exige désormais GLPI 11.0.x pour retenir un demandeur à la création d'un ticket.

## [2.32.1] - 2026-12-05

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- Configuration : le bouton « Envoyer un e-mail de test » a un contraste suffisant, y compris sous GLPI 12
  (contour et texte de la couleur principale ; le gris « secondaire » restait sous 4,5:1 en petite taille).

### Changed

- signature_pad 5.1.8 : bibliothèque de signature embarquée mise à jour (fichier du paquet npm officiel,
  empreinte vérifiée contre `package-lock.json`). Correctifs amont uniquement (pointeur après `off()`/`on()`,
  dessin de nouveau possible après `clear()` pendant un trait, ordre de redessin), aucun changement d'API.

## [2.32.0] - 2026-12-01

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Variable « lieu » dans les e-mails et le PDF de remise et de restitution (#376).** Gabarits de PDF
  (conditions générales, charte) : `{lieu}` (lieu GLPI du matériel) et `{lieu_beneficiaire}` (lieu de la
  fiche utilisateur du bénéficiaire). Gabarits d'e-mails : balises `##assetsign.location##` et
  `##assetsign.user.location##`. Valeur vide sans lieu (ou pour un bénéficiaire externe), échappée dans le
  PDF ; aide des écrans de gabarit et guide d'utilisation mis à jour.

## [2.31.2] - 2026-11-30

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- PHPStan 2.3.7 (outil de développement) : trois tests redondants retirés dans les fonctions d'envoi
  de fichier (document de fiche, logo, document de mouvement). Aucun changement de comportement.
- signature_pad 5.1.5 : bibliothèque de signature embarquée mise à jour (fichier du paquet npm officiel,
  empreinte vérifiée contre `package-lock.json`).

## [2.31.1] - 2026-11-27

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- **Erreur à l'ouverture d'un ticket ou d'un matériel après la mise à jour en 2.31.0 (#410).**
  « Unknown column 'glpi_plugin_assetsign_custodycases.is_recursive' » dès que l'entité active
  avait une entité parente : l'onglet « Chaîne de possession » filtrait avec les entités parentes,
  mais la table n'avait pas la colonne `is_recursive` (installation neuve comme mise à jour ;
  invisible avec la seule entité racine). La mise à jour ajoute la colonne et son index, aussi sur
  une base déjà passée en 2.31.0. Un test balaie désormais chaque filtre « entités parentes » du
  plugin et vérifie la colonne de la table visée, et l'onglet est testé depuis une sous-entité.

## [2.31.0] - 2026-11-24

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Chaîne de possession d'un matériel saisi (#326, ISO 27001 A.5.28 collecte des preuves).**
  Onglet « Chaîne de possession » sur les matériels gérés, les tickets et, quand le plugin GRC est
  actif, ses incidents de sécurité : ouverture de la saisie (motif, état constaté, numéro de scellé,
  photos, lieu de stockage, ticket et incident liés), puis transferts et clôture (restitution,
  conservation ou destruction). Chaque étape est signée sur place par la personne qui remet et par
  celle qui reçoit (compte GLPI ou nom saisi), puis ne se modifie plus ; la fiche ne se supprime
  pas. Après chaque étape, une nouvelle version du PDF reprend tout l'historique, les empreintes
  SHA-256 des signatures et des photos et celles des versions précédentes, qui restent jointes ; le
  PDF est lié à la fiche, au matériel, au ticket et à l'incident. Liste dans Parc > AssetSign, la
  rubrique « Attestations d'effacement des données » devenant « Sortie et saisie ». Droit dédié
  « Chaînes de possession » sur le profil (Super-Admin seul à l'installation) ; écrans absents du
  passeport du matériel.

- **Test des classes `*-subtle` / `*-emphasis`** (parime/glpi-plugin-template#10).
  GLPI et Tabler ne définissent `bg-X-subtle` et `text-X-emphasis` que pour les couleurs de thème
  (primary, success, warning, danger...) : un badge de couleur nommée (orange, blue, green...)
  s'afficherait sans fond. AssetSign n'utilise aujourd'hui que des couleurs de thème ;
  `tests/SubtleColorClassesTest.php` échoue dès que le code (Twig, PHP, JS) utilise une classe de
  ce type que ni Tabler ni `public/css/assetsign.css` ne définissent, y compris les couleurs de
  l'inventaire physique (`PhysicalInventory::getStatusColors()`).

### Changed

- Tests : plus aucune assertion ne compare un libellé traduit (#397). Les blocs du passeport et des
  PDF portent des attributs `data-assetsign-*` stables que les tests vérifient ; les quelques tests
  qui vérifient un message traduit forcent la langue anglaise puis la restaurent. Le contrôle
  commun « Assertions de test sans libellé traduit » devient bloquant.
- Contrôles de sécurité communs v1.11.3 : l'encadré « Version du plugin » est vérifié comme premier
  bloc de la page de configuration (écart `config-version-premier`, parime/glpi-plugin-template#18) ;
  il l'était déjà, en tête du premier onglet.
- **Configuration rangée en 6 rubriques (#401).** Les 18 onglets de Configuration > Plugins >
  AssetSign (sur cinq lignes) deviennent 6 rubriques sur une ligne : Général ; Fiches signées
  (Attribution, Restitution, Compléments, Délégation de signature, Contre-signature) ; Sortie du parc
  (Don, Vente, Destruction, Réforme, Effacement des données) ; Maintenance et mouvements ;
  Passeports (matériel, environnemental, valeur résiduelle) ; Pilotage du parc (Score de santé, Aide
  à la décision). Les pages de la rubrique ouverte s'affichent dans une seconde barre, accessible au
  clavier ; aucun réglage ne change, l'aperçu en direct suit la page ouverte.
- **Encadré « Version du plugin » commun à tous les plugins (#396).** En tête de l'onglet Général
  de la configuration : version installée, dernière version publiée sur GitHub et badge « À jour »,
  « Mise à jour disponible » (liens vers les notes de version et l'archive) ou « Dernière version
  inconnue » **avec la raison** (GitHub injoignable, limite de requêtes atteinte, délai de 3 s
  dépassé, aucune version publiée, réponse illisible, vérification désactivée) et la date de la
  dernière vérification réussie. Auparavant, un échec de lecture de GitHub n'affichait rien.
  Résultat gardé 12 h (ETag), dernier résultat réussi réutilisé si GitHub ne répond pas, proxy de
  GLPI. La vérification ne dépend plus de l'action automatique « checkupdate » de GLPI : elle a son
  propre réglage « Vérifier les nouvelles versions sur GitHub », actif par défaut, global, réservé
  aux administrateurs de GLPI, à désactiver sur un serveur sans accès à Internet. Aucune
  information sur l'instance n'est envoyée.
- **CI : contrôles de sécurité communs glpi-plugin-security v1.11.2** (encadré « Version du plugin »
  exigé). Une PR qui ne touche que la documentation saute les contrôles qui démarrent un vrai GLPI
  (`heavy-paths`) ; un nouveau commit sur une PR annule l'exécution précédente de la CI et des
  contrôles communs, jamais un push de main ou dev.
- **AssetSign est passé d'Outils à Parc (#392).** L'unique entrée d'usage du plugin est désormais
  **Parc > AssetSign** : remise, restitution, mouvements, départs, campagnes d'attestation,
  attestations d'effacement, fiches de maintenance et pilotage du parc (indicateurs RSE,
  renouvellement, contrôle d'intégrité, inventaire physique) sont la vie du matériel, qu'un
  gestionnaire cherche à côté des ordinateurs. Les quatre rubriques, les droits et les adresses
  `front/*.php` ne changent pas ; le fil d'Ariane et le menu actif suivent (« Parc > AssetSign >
  page »). Le menu étant gardé en session, **se reconnecter** pour voir la nouvelle entrée.
- **Configuration sans liens vers l'exploitation (#392).** Les boutons « Voir les attestations… »,
  « Voir les fiches de maintenance » et « Voir les mouvements » des onglets Effacement,
  Maintenance et Mouvements de la page de configuration sont remplacés par une phrase qui indique
  où trouver la liste (Parc > AssetSign > …) : la page de configuration ne contient que des
  réglages. Les contrôles communs d'ergonomie et de parcours des pages redeviennent bloquants.
- CI : contrôles de sécurité communs glpi-plugin-security v1.10.1 (secrets, dépendances, CodeQL,
  test de mise à jour depuis la version publiée, tests d'intégration en français, parcours de toutes
  les pages) ; étape Trivy et job Dependency Review de la CI du plugin retirés, couverts par le
  workflow commun (npm audit et composer audit gardés).

### Fixed

- **Test instable du PDF papier (#393).** La lecture des PDF dans les tests découpait les flux
  par une expression régulière « stream ... endstream » : quand les données compressées, qui
  changent avec la minute d'impression, finissaient par un retour chariot, le flux était coupé, ne
  se décompressait plus et la page disparaissait (« 0 page au lieu de 1 », dans les trois jobs qui
  imprimaient la même minute). Les flux sont maintenant lus selon leur longueur `/Length`, le nombre
  de pages vient de l'arbre des pages, et un échec affiche un diagnostic (taille, flux, début du
  PDF). Le code du plugin n'est pas en cause : le PDF produit était valide.

## [2.30.0] - 2026-11-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Inventaire physique par scan des étiquettes QR, salle par salle** (#368) : nouvelle page Outils >
  AssetSign > Pilotage du parc > Inventaires physiques. Une campagne vise un lieu (et ses sous-lieux
  au choix) ; le technicien scanne les étiquettes QR du plugin avec la caméra du téléphone ou de la
  tablette (décodage dans le navigateur, bibliothèque jsQR 1.4.0 livrée avec le plugin, aucun CDN),
  ou saisit le numéro de série, d'inventaire ou le nom. Le rapport rapproche les scans du matériel
  GLPI : trouvé, absent, à un autre emplacement, en trop ; export CSV comme preuve d'inventaire,
  clôture de la campagne. Droits AssetSign et entités de l'utilisateur respectés ; lecture seule
  sur le parc : seules la campagne et ses scans sont écrits, aucun écart n'est corrigé
  automatiquement. Tables `glpi_plugin_assetsign_physicalinventories` et
  `glpi_plugin_assetsign_physicalinventoryscans` (installation, mise à jour, désinstallation).

## [2.29.0] - 2026-11-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Photos de l'état des lieux, comparaison avant/après** (#369) : sur une fiche de remise ou de
  restitution, bloc « Photos de l'état des lieux » pour photographier le matériel (bouton « Prendre
  une photo » qui ouvre l'appareil photo d'un téléphone, ou choix de fichiers). Chaque photo devient
  un Document GLPI de l'entité de la fiche ; type (JPEG, PNG, WebP) et taille (10 Mo, 24 mégapixels,
  12 photos par fiche) contrôlés, image réencodée : la position GPS et les autres métadonnées EXIF
  sont retirées, comme tout contenu caché à la suite de l'image. Sur la restitution, les photos de
  la remise et celles du retour s'affichent côte à côte. Le PDF signé cite l'empreinte SHA-256 de
  chaque photo ; les photos elles-mêmes n'y sont imprimées que si le nouveau réglage « Reproduire
  les photos de l'état des lieux dans le PDF signé » est activé (désactivé par défaut). Ajout et
  suppression avec le droit de modification, tant que la fiche n'est pas signée ; affichage limité
  aux fiches lisibles (droits et entités).

## [2.28.0] - 2026-11-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Contrôle d'intégrité périodique des preuves signées** (#371) : nouvelle page Outils > AssetSign
  > Pilotage du parc > Contrôle d'intégrité des preuves, et tâche planifiée hebdomadaire
  `assetsignIntegrity`. Pour chaque fiche signée, elle vérifie que le PDF signé (ou le scan papier)
  existe toujours, que son empreinte SHA-256 est celle de la preuve de signature et qu'il reste
  rattaché au matériel ; une fiche signée sans PDF ni preuve est aussi signalée. Bouton « Lancer le
  contrôle », historique des 60 derniers contrôles limité aux entités de l'utilisateur, export CSV
  des anomalies comme preuve d'audit. Rien n'est corrigé automatiquement.

## [2.27.0] - 2026-11-21

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Passation directe d'un détenteur à un autre** (#370) : nouvelle carte « Passation » de la page
  Nouvelle attribution (Outils > AssetSign > Attributions), pour un matériel déjà attribué. On
  choisit le nouveau détenteur : le plugin crée deux fiches liées, la restitution signée par le
  détenteur actuel et la remise signée par le nouveau, envoyées toutes les deux (lien, e-mail,
  signature sur place ou sur papier comme d'habitude). Le matériel reste attribué au détenteur
  actuel dans GLPI tant que les deux fiches ne sont pas signées, dans n'importe quel ordre ; il
  passe ensuite au nouveau détenteur, avec le matériel remis avec (écran, station d'accueil…), sans
  créer de nouvelle fiche. Si l'une des deux fiches est annulée ou expire, l'autre est annulée et
  rien ne change dans GLPI. Un encadré « Passation » sur chaque fiche montre les deux signataires,
  l'état de chaque fiche et le lien vers l'autre ; l'historique du matériel et des fiches trace la
  demande et l'attribution. Réglage utilisé : « réaffectation » de l'entité ; droit de modification
  du matériel requis.

## [2.26.1] - 2026-11-18

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- CI : contrôles de sécurité communs glpi-plugin-security v1.9.0 (charte commune et contrôle des menus bloquants par défaut).

### Fixed

- **Mise à jour depuis une version antérieure à la signature sur place** (#152) : la migration
  ajoutait `signature_method` après la colonne `witness_name` avant d'avoir créé celle-ci, et
  échouait sur « Unknown column 'witness_name' » ; le plugin restait « à mettre à jour ».
  `witness_name` est maintenant ajoutée en premier.

## [2.26.0] - 2026-11-17

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Encadré d'aide** (#336, #344) : « À quoi sert cette page ? » en tête de chaque page d'usage
  (Attributions, Mouvements, Départs, Campagnes d'attestation, Attestations d'effacement, Fiches
  de maintenance, Tableau de bord RSE, Renouvellement du parc, Mon matériel et mes documents) :
  but de la page et ce qui est attendu de l'utilisateur, repliable, choix mémorisé par page.
  Affiché seulement à qui peut ouvrir la page ; textes dans les 18 langues. Partiels communs
  `_page_help.html.twig` et `_badge.html.twig` repris du modèle (charte commune, section 8).

### Changed

- **`vendor/` hors du dépôt, `src/` à plat** (#335, charte commune, section 4) : `vendor/` n'est
  plus versionné. L'archive de release l'installe (`composer install --no-dev
  --optimize-autoloader`) et contient toujours Dompdf et ses dépendances, sans aucun outil de
  développement ; une installation depuis les sources demande désormais `composer install
  --no-dev` (README, INSTALLATION.md), que `update.sh` lance après un `git pull`. Les classes
  passent de `src/GlpiPlugin/Assetsign/` à `src/`, espace de noms `GlpiPlugin\Assetsign\`
  inchangé : l'organisation attendue par l'autochargement natif de GLPI 11. Ni les noms de
  classes, ni les tables, ni le comportement ne changent. Mise à jour par archive : remplacer le
  dossier `assetsign/` (ne pas extraire par-dessus l'ancien).
- CI : charte commune en mode bloquant (#342) : licence, en-têtes, documentation et langues sont désormais contrôlés sans tolérance.
- CI : contrôles de sécurité communs v1.8.2 (scripts communs bien pris à la version appelée).
- **Traductions** (#334, #345) : `locales/assetsign.pot`, lu par Hosted Weblate, est régénéré
  depuis le code et la CI échoue désormais s'il n'est pas à jour (comparaison des chaînes, sans les
  emplacements). Les msgid restent en français (pas de migration imposée par la charte commune) ;
  règle et commande documentées dans CONTRIBUTING.md et AGENTS.md, langue secondaire anglaise
  expliquée aux traducteurs dans les README.
- **Licence** (#333, #340, #343) : identifiant unique `GPL-3.0-or-later` dans `setup.php` et
  `composer.json` (comme `CITATION.cff` et `NOTICE`), en-tête de licence `tools/HEADER` en tête de
  chaque fichier PHP et Twig du plugin (charte commune, section 1), ainsi que des tests, scripts
  shell, JavaScript et CSS (contrôle `licence-headers-check` de la CI officielle GLPI, activé par
  `tools/HEADER`). Les bibliothèques tierces PDF.js et signature_pad passent de
  `public/js/sign/vendor/` à `public/lib/sign/`, dossier exclu de ce contrôle : elles gardent leur
  propre licence. Aucun changement de fonctionnement.

- **CI** : contrôles des points d'entrée, de la matrice d'accès et des exigences marketplace repris
  par les contrôles communs (glpi-plugin-security v1.8.0, issue parime/glpi-plugin-security#11) ;
  les copies de `.github/scripts/` sont retirées. Les fichiers de réglage restent dans ce dépôt.

- CI : contrôles de sécurité communs v1.7.1 (exceptions de menus de la charte, correction du jeu de données du contrôle de désinstallation).

## [2.25.0] - 2026-11-15

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Security

- Appels HTTP sortants (#347, suite de #335) : un seul point de passage (`Compat\Http::request()`)
  pour les webhooks de messagerie et la vérification de version. Client HTTP du cœur GLPI (proxy),
  délai d'expiration total, redirections jamais suivies, schémas http et https seulement, adresses
  internes refusées (boucle locale, réseaux privés, lien local dont les métadonnées cloud
  169.254.169.254) après résolution du nom, avec connexion épinglée sur l'adresse contrôlée. Un
  administrateur de GLPI peut autoriser les adresses internes depuis la page du plugin (messagerie
  hébergée sur le réseau) ; en GLPI 12, ajouter aussi `GlpiPlugin\Assetsign\Config` à
  `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS`. Aucun jeton GLPI (session, application,
  cookie) n'est transmis.

### Fixed

- Test du cartouche « Page X sur Y » instable : le nombre réel de pages est lu dans le PDF au lieu
  d'être déduit de l'extraction du texte, qui pouvait perdre une page (aucun changement du plugin).

### Changed

- CI : le contrôle « Sécurité commune » ne tourne plus sur chaque push de branche de travail, seulement sur les PR et les branches principales (moins d'exécutions en double et de notifications d'échec).
- Une seule entrée de menu : **Outils > AssetSign** (#330). Les trois entrées précédentes
  (Attributions, Fiches de maintenance, Pilotage du parc) deviennent ses sous-pages, avec une barre
  d'onglets commune en tête de page : Attributions (attributions, mouvements, départs, campagnes),
  Attestations d'effacement des données, Fiches de maintenance, Pilotage du parc (tableau de bord
  RSE, renouvellement). Chaque onglet n'apparaît qu'avec son droit, comme avant ; les anciennes
  adresses (favoris) fonctionnent toujours.
- Tous les réglages se font depuis la page du plugin (Configuration > Plugins > AssetSign), avec un
  sélecteur d'entité en tête de page. L'onglet AssetSign de la fiche d'une entité mène à cette page
  au lieu d'en recopier le formulaire. Les intitulés (gabarits, accessoires, kits, points de
  contrôle) sont rattachés à Configuration > Intitulés, et la page du plugin à Configuration >
  Plugins (fil d'Ariane et menu actif).
- Traductions collaboratives sur Hosted Weblate : section « Traductions » des README avec le badge
  d'avancement et le lien pour contribuer.
- Documentation : lien vers la charte commune des plugins ([CHARTE.md](https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md))
  dans `AGENTS.md` et les README ; contrôles de sécurité communs v1.7.0 (charte commune et
  menus, en avertissement).

## [2.24.0] - 2026-11-14

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- Attestation d'effacement des données avant un don, une vente, une destruction ou une réattribution
  (#322, ISO 27001 A.7.14 et A.8.10) : onglet « Effacement des données » sur chaque matériel (date,
  méthode, niveau NIST SP 800-88 facultatif, supports repris de l'inventaire GLPI, outil, résultat de
  la vérification, rapport de l'outil joint avec son empreinte SHA-256), signée par le technicien,
  PDF avec l'en-tête de maîtrise documentaire et empreinte SHA-256 ; annulation avec motif ; événement
  du passeport matériel ; mention dans le PDF des fiches de don, de vente et de destruction ; page de
  rattrapage des matériels sortis sans attestation. Réglage par entité (désactivé par défaut,
  exporté avec la configuration) : avertir ou bloquer, pour le don, la vente, la destruction ou la
  réattribution à une autre personne.

### Changed

- Fichiers de citation et d'attribution : `CITATION.cff`, `NOTICE`, `AGENTS.md` (consignes de licence
  pour les assistants de code) et section « Réutilisation et citation » des README.

## [2.23.0] - 2026-11-14

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Version papier : PDF pré-rempli à signer à la main, état des lieux imprimable** (#276) : pour les cas où la signature électronique n'est pas possible. Sur une fiche pas encore signée (brouillon, en attente, envoyée, consultée, ou remise à un bénéficiaire externe), le bloc « Version papier » propose « Imprimer pour signature à la main » : le même document pré-rempli (matériel, bénéficiaire, accessoires, conditions, charte), avec un cadre vide par signataire (bénéficiaire ou délégué, responsable qui contresigne, technicien : nom et titre imprimés ; date, lieu et signature à la main), une zone « Observations ou réserves », puis sur une nouvelle page l'état des lieux imprimable (une page A4 : cases Excellent, Bon, Moyen, Endommagé pour chaque élément remis, schémas de l'état des lieux visuel avec les points déjà relevés, légende des dommages numérotée, notes manuscrites, cadres de signature). « Imprimer l'état des lieux seul » produit cette page uniquement. Imprimer ne signe rien et ne change pas le statut : l'impression est tracée sur la fiche (dernière impression, par qui) et dans l'historique du matériel. Retour du papier signé : « Joindre et marquer signée sur papier » (PDF, JPEG ou PNG, 20 Mo au plus, type vérifié sur le contenu du fichier, date de signature indiquée sur le papier ni future ni antérieure à la fiche) fait passer la fiche au nouveau statut **« Signé sur papier »**, distinct de la signature électronique (pastille turquoise et icône dédiée dans la fiche, l'onglet du matériel et « Mon matériel »). Preuve : empreinte SHA-256 du scan (vérifiée sur le fichier enregistré), méthode « À la main, sur papier », qui a joint le scan et quand, adresse IP et navigateur de l'envoi ; le lien de signature électronique déjà envoyé cesse de fonctionner ; le ticket lié reçoit le scan. Le scan est joint au matériel et au bénéficiaire, téléchargeable depuis la fiche, l'onglet Attributions, la liste (nouvelle colonne « Scan signé sur papier ») et la page « Mon matériel » du bénéficiaire. Une fiche signée sur papier compte comme signée partout (compteurs, tableau de bord, départs, prêts, indicateurs RSE). Réservé au droit de modification des attributions ; aucun changement de statut sans cette action explicite du technicien.

## [2.22.0] - 2026-11-14

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **En-tête de maîtrise documentaire (ISO) sur chaque page des PDF** (#274) : cartouche optionnel par entité (Configuration > Général, désactivé par défaut) avec l'entreprise (à défaut le nom de l'entité), le type de document (texte libre, ex. « Enregistrement »), le titre du document, le code du formulaire, la révision et sa date, la date de création du modèle et « Page X sur Y » (total exact, y compris au-delà de 10 pages). Code, révision et date de révision se règlent dans le gabarit de chaque type, pas à chaque fiche. Appliqué aux fiches d'attribution, restitution, don, vente, destruction, maintenance, aux attestations, au récapitulatif de départ et au rapport de campagne. Aperçu en direct avant enregistrement ; réglages compris dans l'export et l'import de la configuration (un fichier exporté avant cette version laisse le code et la révision des gabarits en place). Les documents déjà générés ne changent pas.
- **Titre GLPI sous chaque signature** (#280) : le champ « Titre » de l'utilisateur (ex. « Technicien support ») est imprimé sous la signature du bénéficiaire, du délégué, du responsable qui contresigne, du technicien (maintenance), et sur les attestations et récapitulatifs de départ ; à défaut « Utilisateur » ou « Technicien ».
- **Métadonnées des PDF** (#280) : titre (nom du document), auteur (émetteur : nom de l'entreprise de la configuration, à défaut l'entité), sujet (signataire), créateur « GLPI x - AssetSign y », pour le classement dans une GED. Toujours posées, PDF protégé compris.
- **Technicien de la fiche = technicien responsable du matériel** (#280, option par entité, onglet Général, désactivée par défaut) : le champ « Technicien » du matériel devient le technicien de la fiche (variable `{technicien}`, notifications, brouillons) ; sans technicien responsable, c'est toujours la personne qui génère la fiche.

### Changed

- **Protection du PDF** (#280) : l'option existante « Protéger le PDF » (onglet Général) couvre la demande : copie et modification interdites, impression permise, aucun mot de passe d'ouverture ; l'empreinte SHA-256 reste la preuve d'intégrité. Désormais couverte par un test des droits du PDF.

## [2.21.1] - 2026-11-14

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- PDF.js 6.5.438 (aperçu du PDF sur la page de signature) : mise à jour proposée par Dependabot, fichiers
  vendorisés remplacés et vérifiés (empreinte du paquet npm, rendu d'un PDF sur GLPI 12).

## [2.21.0] - 2026-11-08

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Mise en page des étiquettes QR** (#278) : format de planche (A4 2 x 4, 3 x 7, 3 x 8, 2 x 7, 4 x 10 ou personnalisé : largeur, hauteur, marge, espacement), taille du QR code et du texte, texte sous le QR, à côté ou absent, cadre de découpe. Réglage par entité (Configuration > Compléments), ajustable sur la planche pour une impression. La planche est découpée en pages A4 (une page imprimée = une planche d'étiquettes, marges d'impression à zéro) ; l'étiquette unitaire s'imprime à sa taille réelle.
- **Texte de l'étiquette paramétrable** (#278) : une ligne par ligne imprimée, marqueurs `{name}`, `{serial}`, `{otherserial}`, `{manufacturers_id}` (nom du fabricant), `{entity}`, `{type}` ; une ligne dont tous les marqueurs sont vides est retirée. Texte toujours échappé à l'affichage. Texte vide = type, nom et n° de série, comme avant.
- **Télécharger en PNG** (#278) sur l'étiquette unitaire : image à 300 ppp dessinée dans le navigateur, même mise en page que l'impression.

## [2.20.0] - 2026-11-04

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Export et import de la configuration** (#279) : depuis l'onglet Général de la configuration, page « Exporter ou importer la configuration ». Fichier JSON (format repris des Blueprints de Configuration GLPI Auto : `format_version`, `plugin_version`, `exported_at`, section `config`) avec les réglages de l'entité, ses gabarits par défaut et son logo. Import en deux temps : simulation (différences réglage par réglage, gabarits, logo, compte rendu de ce qui est ignoré) puis confirmation ; chaque import appliqué est consigné dans le journal des événements GLPI et `files/_log/assetsign.log`.
- **Nouvelle attribution depuis la liste** (issue #282) : le bouton « Nouvelle attribution » de
  Outils > Attributions ouvre une recherche du matériel (nom, n° de série ou n° d'inventaire),
  puis un bandeau récapitulatif (statut et utilisateur en pastilles, marque et modèle, numéros,
  lien « Ouvrir la fiche du matériel ») et le choix de l'action en cartes : remise, restitution,
  don, vente, destruction. Une carte indisponible dit pourquoi. La fiche créée s'ouvre
  directement. Seul le matériel lisible par l'utilisateur (droit du type, entités) est proposé ;
  bouton et page réservés au droit de modification des attributions.
- **Fiches en attente de signature** en tête de la liste (entités actives seulement), avec Copier
  un nouveau lien, Relancer et Annuler.
- Le bandeau récapitulatif du matériel figure aussi en tête de la fiche d'attribution, si le
  matériel est lisible par l'utilisateur.
- **Référence de document paramétrable** (#273) : chaque fiche reçoit à sa création une référence lisible au format de l'entité (Configuration > Compléments), par exemple `RM-2026-000124`. Marqueurs `{prefixe}`, `{annee}`, `{mois}`, `{jour}`, `{seq}`, `{type}` (REM, RES, DON, VEN, DES), `{aleatoire}` ; nombre de chiffres du numéro, prochain numéro modifiable, remise à 1 chaque année ; exemple affiché en direct. La référence figure sur le PDF, dans le commentaire du document GLPI, dans l'historique du matériel et dans la liste des attributions (colonne recherchable). Format vide par défaut : la référence reste l'identifiant interne, comme avant, et les fiches existantes gardent la leur. Numérotation sûre en concurrence (mise à jour conditionnelle du compteur et clé unique au registre des références) ; compteurs et registre archivés à la désinstallation (fichier dans `files/_plugins`) puis restaurés à la réinstallation, un numéro émis n'est jamais réémis. Format filtré à l'enregistrement : lettres sans accent, chiffres, tiret et souligné seulement (ni balise, ni chemin, ni formule).

### Changed

- La carte « Nouvelle attribution » (destinataire, type, matériel) de la liste est remplacée par
  le bouton ci-dessus ; l'affectation depuis l'onglet d'un utilisateur ne change pas.
- Zones de signature : fond blanc forcé, y compris avec une palette sombre de GLPI.

### Security

- Import de configuration (#279) : export réservé au droit de lecture de la configuration, import au droit de modification, entité vérifiée, CSRF sur chaque action (POST). Schéma strict (clé inconnue = fichier refusé, types, bornes et longueurs contrôlés), 3 Mo au plus, aucun chemin de fichier lu dans le fichier. Statuts et blocs Fields désignés par leur nom et recherchés parmi ceux visibles depuis l'entité cible, jamais par identifiant ; gabarits importés seulement avec le droit sur les gabarits. Secrets (adresse du webhook, configuration du fournisseur) jamais exportés et ignorés à l'import. Logo contrôlé sur son contenu réel (signature d'image et type MIME détecté concordants, SVG refusé, 1 Mo et 3000 × 3000 pixels au plus). Simulation gardée en session derrière un jeton aléatoire à usage unique.

## [2.19.0] - 2026-11-03

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Étiquettes QR en lot** (#278) : action de masse « Imprimer les étiquettes QR » dans les listes de matériel gérées, planche A4 de 3 étiquettes par ligne (QR code, type, nom, n° de série). Même droit que l'étiquette unitaire ; chaque matériel est revérifié (droit de lecture GLPI, entité, étiquette activée), un matériel refusé est ignoré et compté ; 500 matériels au plus ; sélection gardée en session derrière un jeton aléatoire, jamais dans l'URL.

### Fixed

- **CI** : le workflow principal (`ci.yml`) ne démarrait plus depuis le 01/11/2026 : un « : » dans un nom d'étape non cité rendait le YAML invalide. Nom cité ; style (phpcs) et test des arrivées à date fixe rattrapés.
- Traductions : deux phrases (« Attestation de détention - %s », « Restitution de départ - %s ») étaient définies deux fois dans chaque catalogue, ce qui empêchait `msgfmt` de les compiler.

## [2.18.0] - 2026-11-01

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Security

- **Logo** (issue #281) : une image déclarant plus de 3000 × 3000 pixels est refusée à l'envoi
  (un petit fichier piégé pouvait épuiser la mémoire au rendu et bloquer toutes les fiches de
  l'entité) ; un logo déjà enregistré trop grand est ignoré dans le PDF au lieu de le faire échouer.

### Added

- **Signer en tapant son nom** (issue #275) : sur la page de signature, un onglet « Taper mon nom »
  complète le tracé à l'écran (utile sans écran tactile, accessibilité). Le nom est rendu en
  écriture manuscrite ; la preuve et le PDF indiquent la méthode utilisée. Option par entité,
  activée par défaut.
- **Copier un nouveau lien de signature** (issue #277) : sur une fiche en attente, crée un lien
  à envoyer soi-même par Teams, chat ou SMS (utile sans e-mail). Le lien s'affiche une seule
  fois avec un bouton Copier ; l'ancien lien cesse de fonctionner. Aucun e-mail n'est envoyé.
- **Polonais (pl_PL)** : interface, e-mails et documents PDF.
- **Portugais du Brésil (pt_BR)**, et le portugais du Portugal (pt_PT) qui le reprend.
- **Variantes régionales** : en_US, es_MX et les espagnols d'Amérique latine, fr_CA, fr_BE. GLPI
  ne se replie pas d'une variante vers sa langue de base : un utilisateur réglé en es_MX voyait le
  plugin en anglais. Copies tenues à jour par `tools/sync-locale-variants.sh`, vérifiées en CI.

### Added

- **Arrivées et départs avec Configuration GLPI Auto** (issue grcmanager #362) : quand ce plugin est
  actif, le ticket d'arrivée ou de départ reprend sa catégorie (« Onboarding / Création de compte »,
  « Offboarding / Suppression ») et une tâche avec la liste de contrôle de son gabarit (arrivée ou
  départ d'un collaborateur). Pour l'arrivée, le gabarit remplace les tâches proposées par défaut,
  jamais une liste saisie par l'administrateur. Les objets sont repérés par identifiant, pas par
  leur nom.
- Si un ticket ouvert existe déjà pour la même personne et le même mouvement (créé par Configuration
  GLPI Auto, par un formulaire ou à la main), il est rattaché au dossier avec un suivi au lieu d'un
  second ticket. Sans Configuration GLPI Auto, rien ne change. Aucun droit n'est élargi.

### Changed

- **Liste des attributions** (issue #282) : compteurs cliquables en tête (brouillons à envoyer,
  en attente de signature, signées, expirées) et « Nouvelle attribution » : choisir le
  destinataire et le matériel prépare la feuille sans ouvrir la fiche du matériel. Les boutons
  de création manuelle (don, vente, destruction) portent l'icône de leur type.
- **Onglets plus lisibles** (issue #282) : l'onglet Attributions d'un matériel s'ouvre sur un
  bandeau récapitulatif (statut et utilisateur en pastilles, marque et modèle, numéros) ; chaque
  fiche affiche son type avec une icône et son statut en couleur ; un onglet vide explique quand
  les fiches sont créées. Le Passeport matériel présente l'identité en tuiles et le score de santé
  en grand, avec une barre par facteur.
- Plus aucun tiret cadratin dans les textes affichés, les traductions et la documentation : il est
  remplacé par « : », une virgule ou « - » selon le cas (même règle que GRC Manager et
  Configuration GLPI Auto, vérifiée en CI par glpi-plugin-security).

## [2.17.1] - 2026-10-29

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Fixed

- Archive publiée : les fichiers de développement `.yamllint.yml` et `phpstan.glpi12.neon` n'y
  figurent plus (présents depuis la 2.16.0, sans effet sur le fonctionnement). Contrôle commun de
  l'archive à chaque PR (glpi-plugin-security v1.4.0).

## [2.17.0] - 2026-10-29

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Liaison avec le plugin Carbon** (pluginsGLPI/carbon, 1.3 sur GLPI 11, 1.4 sur GLPI 12)
  quand il est actif (#228). Aucune dépendance : assetsign lit ses tables en lecture seule.
  - Passeport matériel : bloc « Plugin Carbon » avec l'empreinte de fabrication (scope 3),
    l'impact d'usage (scope 2) et l'énergie et les émissions des 12 derniers mois.
  - Empreinte de fabrication : la saisie manuelle reste prioritaire, celle de Carbon complète
    les matériels sans saisie. Elle alimente le bénéfice du réemploi (impact évité, avec sa
    source) et le tableau de bord RSE (nombre de matériels couverts par Carbon).
  - Score de santé : nouveau facteur « Consommation d'énergie » (moyenne journalière sur
    12 mois, entièrement dégradé à partir de 1 kWh/jour). Poids 0 par défaut : les scores
    existants ne changent pas tant qu'il n'est pas réglé.

### Changed

- Contenu par défaut des e-mails (signature, relances, délégation, cosignature, prêt,
  attestations, charte, départs) dans des gabarits Twig (`templates/notifications/`) au lieu
  de HTML écrit en PHP (#236, recommandation de la revue de la marketplace) : 262 chaînes HTML
  en moins. Le contenu semé à l'installation est identique à l'octet près.
- Plus aucun HTML écrit en PHP (#236) : contenus des tickets, tâches et suivis générés (arrivée,
  départ, écart d'attestation, charte non signée, prêt en retard, signalement d'un problème),
  textes par défaut des fiches, champs des points de contrôle, encarts de la page d'accueil,
  boutons « Ajouter » des listes, badges et liens des listes passent par des gabarits Twig. Le
  texte est toujours échappé par Twig.

### Fixed

- Bouton des listes Accessoires, Kits et Points de contrôle : « Ajouter » restait en français
  dans les autres langues.
- Pied de page des e-mails par défaut (« Généré automatiquement par GLPI ») dans la langue de
  l'e-mail, et non plus toujours en français. Vaut pour les nouvelles installations : un modèle
  déjà créé se modifie dans Configuration > Notifications.
- CI : les tests de la liaison avec le plugin Fields (champs personnalisés dans le PDF)
  s'ignoraient faute du plugin et ne tournaient nulle part. La CI installe Fields 1.24.6
  (archive officielle vérifiée par empreinte) et refuse désormais tout test ignoré ; le test
  qui supposait une interface en français est corrigé.

## [2.16.0] - 2026-10-27

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Changed

- **Menu Outils en trois rubriques** au lieu de sept entrées, comme le plugin GRC Manager :
  **Attributions** (attributions, mouvements, départs, campagnes d'attestation, plus les gabarits,
  accessoires et points de contrôle), **Fiches de maintenance** (droit dédié, inchangée) et
  **Pilotage du parc** (tableau de bord RSE, renouvellement du parc). Les pages d'une rubrique
  partagent une barre d'onglets et le fil d'Ariane « Rubrique > Page » ; aucune page n'est retirée.

## [2.15.0] - 2026-10-27

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Onglet « AssetSign » dans les profils** (Administration > Profils) : matrice des quatre droits du
  plugin (remises, fiches de maintenance, gabarits, configuration). Ils n'étaient jusqu'ici réglables
  qu'en base, faute d'onglet. Visible avec le droit « Profils » du cœur et l'accès au plugin, profils
  en interface standard uniquement. Contrôle commun « profile-right » (glpi-plugin-security v1.1.0).
- **Version de la charte depuis GRC Manager** (grcmanager #283) : quand le plugin GRC Manager est
  actif, la version approuvée la plus récente de sa politique « Charte informatique » figure en
  tête de la charte signée dans les campagnes. Une nouvelle version approuvée change l'empreinte de
  la charte : les anciens signataires sont à faire re-signer (#224). Lecture seule de la table de
  GRC Manager, sans dépendance : rien ne change sans lui.

### Fixed

- **Désinstallation complète** : les liens de documents vers les objets du plugin, ses préférences
  d'affichage, notes, recherches enregistrées et lignes d'historique sont retirés des tables du
  cœur. Les documents eux-mêmes (attestations signées) restent liés au matériel et aux utilisateurs.

### Security

- Contrôles de sécurité communs aux plugins GLPI branchés sur la CI
  ([parime/glpi-plugin-security](https://github.com/parime/glpi-plugin-security)) : règles Semgrep,
  contenu des onglets sans droit, cibles de notification, restes après désinstallation.

## [2.14.0] - 2026-10-25

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Préparation de poste (masterisation)** (issue #223) :
  - onglet Maintenance du matériel : choix « Maintenance » ou **« Préparation de poste »**. La
    préparation a ses propres points de contrôle, dont 5 proposés à l'installation et modifiables :
    BIOS, système et applications, antivirus, étiquette d'inventaire, nettoyage ;
  - **points obligatoires** (nouvelle option des points de contrôle, utilisable aussi pour la
    maintenance) : la fiche ne peut pas être validée tant qu'un point marqué * manque. Le navigateur
    le signale, et le serveur refuse aussi la fiche ;
  - **photos du matériel prêt** : sur smartphone, le champ ouvre directement l'appareil photo. Les
    photos (JPEG, PNG, WebP) sont jointes au matériel, à la fiche et au ticket ;
  - **ticket du nouvel arrivant** : un nouvel onglet « Préparation de poste » sur le ticket mène au
    matériel lié, avec la préparation et le ticket présélectionnés. À la validation, le PDF et les
    photos sont joints au ticket, avec un suivi privé. Le ticket n'est jamais fermé ni modifié ;
  - liste des fiches et recherche : colonnes « Nature » et « Ticket ».
- **Renouvellement du parc** (issue #222), menu Outils > Renouvellement du parc : les matériels dont
  l'amortissement se termine dans les 3, 6, 12 ou 24 prochains mois (fins déjà passées comprises),
  d'après la fiche financière GLPI (mise en service, ou à défaut achat, et durée d'amortissement, ou
  à défaut la durée par défaut de la Configuration). Budget estimé par année d'après la valeur
  d'achat, export CSV, et bouton « Créer le ticket de changement » : un changement groupé qui liste
  les matériels et le budget, chacun lié au changement. Option de Configuration pour le créer
  automatiquement chaque mois. Rien n'est modifié sur les matériels.

- **Versions de la charte informatique** (issue #224) : chaque campagne de charte enregistre
  l'empreinte de la version diffusée (une simple différence d'espaces ne compte pas). Quand le
  texte change, la page des campagnes l'indique (« La charte informatique a changé : N personne(s)
  ont signé une ancienne version ») avec le bouton « Leur faire signer la nouvelle version », qui
  lance une campagne limitée à ces personnes. Option de Configuration pour la lancer
  automatiquement, une seule fois par version. Page « Historique des versions de la charte » pour
  l'auditeur : texte de chaque version, date de première diffusion, campagnes et nombre de
  signataires. Les campagnes existantes reçoivent leur empreinte à la mise à jour.

- **Mode guichet pour la signature sur place** (issue #230) : la page de signature ouverte par « Faire signer sur place » propose un bouton « Plein écran (tablette) ». Après la signature, l'écran se verrouille : il indique à qui rendre l'appareil et seul le bouton « Reprendre la main (technicien) » en sort, vers la fiche. Le bouton Précédent du navigateur ne ramène plus dans la session du technicien, et l'ancien lien vers l'accueil GLPI n'est plus proposé dans ce mode.

- **Avis dans Teams, Slack ou Mattermost** (issue #231), Configuration > onglet Général, section « Avis
  dans un outil de messagerie » : un message est publié dans un canal (webhook entrant) quand une
  fiche est envoyée et à chaque relance, en plus des e-mails. Il ne contient jamais le lien de
  signature personnel, seulement un lien vers « Mes signatures », qui demande la connexion du
  bénéficiaire. L'adresse du webhook, qui vaut mot de passe, est chiffrée en base et jamais
  réaffichée ; seules les adresses https sont acceptées, jamais le serveur lui-même. Réglage par
  entité, avec bouton « Envoyer un message de test ». Un échec d'envoi est journalisé et
  n'empêche ni l'envoi de la fiche ni la relance.

### Changed

- **Écrans en Twig** (issue #236) : cartes « Arrivée » et « Départ » de l'onglet Attributions d'un
  utilisateur, rendues par un gabarit commun, et champs particuliers de la fiche d'un kit (éléments
  du parc et accessoires attendus).
- **Exigences du Marketplace GLPI vérifiées par la CI** : plus de SQL brut hors installation (l'heure de la base pour les jetons passe par le constructeur de requêtes de GLPI), et le HTML écrit en PHP ne peut plus augmenter : les nouveaux écrans s'écrivent en Twig (`.github/scripts/check-marketplace-readiness.php`, référence dans `.github/twig-baseline.txt`).

## [2.13.0] - 2026-10-24

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Champs du plugin Fields sur la fiche PDF** (issue #229) : dans Configuration > Compléments, l'administrateur coche les blocs du plugin Fields (pluginsGLPI/fields) à imprimer ; leurs champs renseignés s'ajoutent au tableau du matériel, et `{champ:nom_du_champ}` les insère dans le texte du gabarit. Aucun bloc par défaut : la fiche est remise au bénéficiaire et un bloc peut porter des informations internes. Sans le plugin Fields, rien ne change.

- **Arrivée d'un salarié** (issue #221), le pendant du départ :
  - bouton « Préparer l'arrivée » dans l'onglet « Attributions » de la fiche utilisateur : un
    ticket « Arrivée de … » pour l'équipe, avec une tâche par étape (poste, licences, accès,
    remise du matériel). La liste se modifie par entité (Configuration, onglet Attribution) ;
  - la personne est demandeuse du ticket, sans notification : son matériel se remet depuis
    l'onglet « Remise de matériel » du ticket, avec la fiche à signer ;
  - GLPI refuse comme demandeur un compte pas encore valide (date de début à venir, aucun profil
    dans l'entité) : une note privée prévient l'équipe, et la tâche planifiée `assetsignArrivals`
    ajoute la personne dès que son compte devient valide ;
  - déclencheurs facultatifs, désactivés par défaut : création du compte (un compte importé dont
    la date de début est passée depuis plus de 30 jours est ignoré), réactivation du compte,
    approche de la date de début (tâche planifiée). Pas de connecteur propre à un logiciel RH :
    le SIRH alimente l'annuaire, synchronisé avec les comptes GLPI ;
  - un seul dossier en cours par personne, tant que son ticket n'est ni résolu ni clos.

## [2.12.0] - 2026-10-24

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Added

- **Signature de la charte informatique** (issue #204), preuve de sensibilisation pour ISO 27001
  A.5.10 et A.6.3 :
  - nouveau type de campagne « Signature de la charte informatique » (Outils > Campagnes) :
    chaque personne du périmètre, matériel ou pas, signe la charte en vigueur (charte du gabarit
    d'attribution par défaut et lien vers la charte complète), figée au lancement ; PDF signé
    dans sa langue, relances habituelles, page « Mes documents à signer » ;
  - à la date limite, un ticket liste les personnes qui ne l'ont pas signée (aucun compte n'est
    bloqué) ;
  - renouvellement automatique par entité (Configuration : période en mois, délai pour signer),
    par la tâche planifiée `assetsignCampaigns`.

- **Une seule campagne de charte en cours par entité** : lancer une nouvelle campagne de charte
  alors qu'une autre est encore en cours (ouverte et non échue) sur la même entité est refusé, avec
  son nom. Sinon chacun devait signer deux fois et le taux de signature ne suivait que la plus
  récente. Une campagne échue reste ouverte aux signatures tardives sans bloquer la suivante.

### Changed

- **Audit de code (issue #205)** : PHPStan passe au niveau 6 (paramètres et retours typés,
  génériques précisés) ; seule la forme des valeurs de tableaux reste à documenter. Condition
  toujours vraie retirée de la détection des réaffectations. Revue sans autre constat : aucun code
  mort, chaque exception PHPStan/Semgrep encore justifiée, `global` explicite et aucune
  redirection construite depuis la requête dans les pages, dépendances à jour et auditées en CI.

- **Tests** : préconditions explicites. La création automatique des informations financières
  (activée par l'assistant de Configuration-glpi-auto) est désactivée en mémoire le temps de chaque
  test, et le test du bandeau d'accueil ne vérifie plus que le bandeau des signatures. 32 tests
  échouaient sur une instance configurée par l'assistant, sans défaut du plugin.

## [2.11.0] - 2026-10-22

- Publiée dans le catalogue de la marketplace GLPI (`assetsign.xml`).

### Security

- **Test XSS de bout en bout** : une charge piégée est écrite dans chaque champ texte libre (feuilles,
  éléments, marqueurs, passeport, campagnes, attestations, maintenances, mouvements, gabarits,
  kits, accessoires, points de contrôle, configuration, nom du matériel et du bénéficiaire) ;
  aucune page ni onglet, y compris la page de signature, ne doit la restituer sans échappement.
- **Test de contrôle d'accès étendu à toutes les pages** : la matrice de bout en bout couvre
  désormais les 34 pages du plugin, en lecture comme en écriture. Les écritures refusées sont
  vérifiées en base : aucun objet de l'autre entité ne doit changer. La CI échoue si une nouvelle
  page n'y figure pas, sauf justification explicite (`tests/security/not-covered.txt`).
- Points de contrôle (maintenance, mouvements) : seuls ceux des entités de l'utilisateur sont
  proposés et appliqués. Ceux des autres entités apparaissaient dans ses fiches.
- **Test des téléversements de bout en bout** : un script (`.php`, `.phtml`, `.phar`) ou un faux
  PNG est refusé comme logo ou pièce jointe ; une image polyglotte (GIF valide suivi de PHP) est
  servie comme image, jamais exécutée ; rien ne peut être joint à un mouvement d'une autre entité.

### Added

- **PDF dans la langue du bénéficiaire** (issue #208) : tous les textes fixes des PDF (fiches
  d'attribution, restitution, don, vente, destruction, maintenance, attestation, départ, rapport de
  campagne) sont traduits dans les 5 langues du plugin. Chaque PDF est généré dans la langue du
  compte de la personne concernée (bénéficiaire, personne qui part ou qui atteste, technicien pour
  la maintenance ; langue par défaut de GLPI à défaut), quel que soit le compte qui déclenche la
  génération. Le rapport de campagne suit la langue de la personne qui le télécharge. Le contrat et
  la charte restent ceux saisis dans Configuration.

### Fixed

- **Matériel disponible proposé sur une feuille** (issue #206) : quand des statuts « en stock » sont
  configurés, ils font foi à eux seuls. Un matériel sans utilisateur mais réformé, détruit ou en
  réparation n'est plus proposé comme disponible. Sans statut configuré, le repli reste « sans
  utilisateur ».
- **« Ne pas faire signer »** (issue #207) : un brouillon jamais envoyé part désormais à la corbeille
  GLPI au lieu de rester affiché comme attribution « annulée » dans l'onglet Attributions
  (récupérable, historique et passeport de l'actif conservés). Une feuille déjà envoyée reste
  visible, annulée.
- **Liste des départs et onglet « Passeport utilisateur »** : erreur 500 pour tout profil qui
  n'est pas à la racine des entités (restriction d'entité sur une colonne `is_recursive`
  inexistante). Trouvé par le nouveau test d'accès.
- **Pièce jointe d'un type interdit** (justificatif de don, certificat de destruction, document
  d'un mouvement) : GLPI refusait le fichier, mais un document vide portant son nom restait joint,
  sans message d'erreur. Le type est désormais vérifié avant l'envoi et l'erreur affichée. Trouvé
  par le nouveau test des téléversements.
- Le pluriel « Départs » (titre de la liste des départs) n'était traduit dans aucune langue.

## [2.10.1] - 2026-10-20

### Security

- **Revue de sécurité marketplace, re-vérification sur 2.10.0.** Les
  18 constats du rapport 2.6.0 restaient corrigés, mais trois écrans ajoutés depuis reproduisaient
  la famille « droit global sans contrôle d'entité » :
  - attestations de détention, dossiers de départ et campagnes : consultation, PDF, export CSV,
    relance, clôture, annulation et signature sur place vérifient maintenant l'entité de
    l'enregistrement (`can()`), pas seulement le droit global ;
  - lancement d'une campagne et préparation d'un départ : l'entité visée (formulaire, ou entité
    de la personne) doit être dans le périmètre de la session.
- Export CSV des campagnes : neutralisation des cellules interprétables comme formule (commentaire
  libre saisi par la personne attestée).
- La vérification de la dernière version sur GitHub ne contacte plus api.github.com que si
  l'action automatique native « checkupdate » de GLPI est activée (désactivée par défaut), avec un
  délai total de 10 s.
- CI : règles Semgrep propres au projet (`.semgrep/`), bloquantes, qui détectent ces classes de
  défaut (droit global au lieu de droit + entité, `entities_id` venant de la requête, `|raw`).
- PDF.js réellement mis à jour en 6.4.299 : les PR Dependabot n'avaient modifié que
  `package.json`, les fichiers servis étaient restés en 6.2.108 (même écart que celui relevé sur
  `signature_pad` en 2.6.0). La CI vérifie désormais que chaque fichier vendorisé correspond à la
  version déclarée. Vérifié dans Chromium : PDF rendu, signature dessinée et enregistrée.
- **Le bénéficiaire est informé quand un tiers délègue sa signature** : nouvelle notification
  « Votre signature a été déléguée » (qui a délégué, à qui, pourquoi ; sans lien de signature),
  envoyée uniquement quand la délégation n'est pas faite par le bénéficiaire lui-même. Elle est
  installée automatiquement à la mise à jour et modifiable dans Configuration > Notifications.
  Nouveau tag de gabarit `##assetsign.delegation.by##`.
- CI : test de contrôle d'accès de bout en bout (technicien limité à une entité, puis
  super-admin), contrôle d'autorisation obligatoire sur chaque point d'entrée, et
  `dependency-review` sur les PR.

## [2.10.0] - 2026-10-18

### Added

- **« Mon matériel » dans le portail self-service** (issue #194). La page « Mes documents à
  signer » (menu Plugins de l'interface simplifiée, et bandeau de l'accueil) montre aussi :
  - le matériel affecté à l'utilisateur, avec modèle, n° de série et n° d'inventaire ;
  - les feuilles qu'il a signées pour ce matériel, y compris celle d'un ordinateur remis avec
    l'écran. Le PDF est servi par le plugin après avoir vérifié que l'utilisateur est bien le
    signataire : aucun droit n'est nécessaire sur le matériel ni sur les documents GLPI ;
  - un bouton « Signaler un problème » (panne, casse, perte, vol), qui crée un ticket à son nom,
    lié au matériel. Le matériel n'est jamais modifié : c'est l'équipe qui traite le ticket.
- **Départ : ticket « Récupération du matériel » pour l'équipe** (issue #195). Quand un départ est
  préparé (à la main, à la désactivation du compte ou X jours avant sa date de fin), un ticket est
  ouvert :
  - il liste et lie chaque matériel à récupérer ;
  - il est assigné au technicien qui a préparé le départ ;
  - le matériel ajouté plus tard au départ y est aussi lié.

  Un suivi est ajouté à la signature, à l'annulation, et le jour du départ, avec la liste du
  matériel encore affecté dans GLPI. Le plugin ne change jamais un statut ni une affectation, et
  n'ajoute pas de suivi à un ticket résolu ou clos (GLPI le rouvrirait). Un seul ticket par départ.
  L'écran du départ donne un lien vers le ticket. Option « Ouvrir un ticket “Récupération du
  matériel” » dans la configuration, onglet Départ (active par défaut).
- **Prêt temporaire** (issue #193). Une attribution avec une **date de retour prévue** devient un
  prêt :
  - la date se saisit dans la fenêtre de confirmation, ou sur la feuille (encart « Prêt
    temporaire »), y compris après signature pour prolonger un prêt ;
  - le PDF indique « Retour prévu au plus tard le … » ;
  - X jours avant l'échéance, le bénéficiaire et le technicien reçoivent un e-mail (nouvelle
    notification « Prêt arrivant à échéance », balise `##assetsign.loan_until##`) ;
  - une fois l'échéance passée sans retour, un ticket « Retour de prêt en retard » est ouvert, lié
    au matériel et assigné au technicien (un seul par prêt) ;
  - carte « Prêts en cours » sur la page d'accueil, avec les retards en rouge, et colonne
    « Retour prévu (prêt) » dans la liste des feuilles.

  Un prêt est considéré rendu dès que le matériel n'est plus affecté à l'emprunteur dans GLPI, ou
  qu'une restitution a été signée. Rien n'est désaffecté ni changé de statut automatiquement.
  Réglages dans la configuration : délai du rappel (3 jours par défaut) et ticket de retard (actif
  par défaut). Tâche planifiée quotidienne « assetsignLoans ».

## [2.9.0] - 2026-10-11

### Changed

- **Traduction anglaise** : « Attribution » devient *Handover* (32 libellés). En anglais,
  *attribution* désigne la mention d'un auteur, pas la remise de matériel à une personne.
- **PHP 8.2 minimum** (au lieu de 8.3), comme GLPI 11 et les plugins jumeaux : rien dans le code ni
  dans ses dépendances n'exigeait 8.3. Vérifié par un lint intégral sous PHP 8.2 et par la CI
  officielle GLPI (installation + tests sous PHP 8.2/MySQL 8.0 et PHP 8.5/MariaDB 10.6), ajoutée à
  la CI. `vendor/` régénéré : contrôle de plateforme Composer à 8.2 et carte des classes à jour.
- `masterminds/html5` et `symfony/polyfill-mbstring` ne sont plus embarqués dans `vendor/`
  (déclarés `replace` dans `composer.json`) : le cœur GLPI les fournit déjà et son autoloader passe
  avant celui du plugin, nos copies n'étaient jamais chargées. `sabberworm/php-css-parser` passe en
  9.5.0, qui ne dépend plus de `thecodingmachine/safe` (également fourni par le cœur).

### Fixed

- **Actifs personnalisés mélangés** : dans « Ajouter un élément du parc > Matériel disponible »,
  chaque type d'actif personnalisé (casque, hub…) listait les actifs de tous les autres types, car
  GLPI les range tous dans la même table. Même correction pour la liste du matériel détenu (départ
  d'un salarié, attestation annuelle) et pour les indicateurs RSE, qui comptaient ces actifs
  plusieurs fois.
- **Mise à jour depuis la 2.8.0** : une migration ajoutait des colonnes « après » une colonne créée
  plus loin dans la même mise à jour : l'installation neuve passait, mais la mise à jour d'une
  installation existante échouait (« Unknown column 'stock_states' »). Les nouvelles migrations ne
  dépendent plus de l'ordre des colonnes, et la CI GLPI 12 installe désormais la dernière version
  publiée avant d'appliquer le code par-dessus.
- La personne qui signe ne voit plus le message technique « Document copié avec succès ».
- Les messages techniques de GLPI (« Création du répertoire », « Document copié avec succès »)
  ne s'affichent plus à l'envoi immédiat d'une feuille (attribution ou restitution).
- **GLPI 12** : les pages qui affichent « élément introuvable » ou « accès refusé » (fiche,
  attestation, campagne, départ, maintenance, mouvement, aperçu, étiquette QR, configuration)
  provoquaient une erreur 500 sur GLPI 12, qui a supprimé `Html::displayNotFoundError()` et
  `Html::displayRightError()` ; remplacées par les exceptions HTTP de GLPI (présentes depuis 11.0.0).
  La CI analyse désormais aussi le plugin avec PHPStan contre les sources de GLPI 12.
- Le bouton « Ajouter » des menus Attributions, Fiches de maintenance, Mouvements et Départs menait
  à une page « L'élément demandé est introuvable » : ces fiches naissent d'un matériel ou d'une
  personne. Bouton retiré ; une page ouverte sans numéro de fiche renvoie à la liste en expliquant
  où la créer.
- Attribuer un poste dont GLPI recopie l'utilisateur vers les éléments connectés (option d'entité
  « mise à jour automatique de l'utilisateur ») créait une feuille séparée : et, en envoi immédiat, un
  e-mail : pour chaque écran ou périphérique connecté. Ces éléments sont couverts par la feuille du
  poste, où ils sont proposés comme éléments connectés.
- Les messages techniques de GLPI (« Document copié avec succès », « Fichier … supprimé ») ne
  s'affichent plus quand une modification de la fiche régénère le PDF non signé.
- La désinstallation supprime aussi la table `glpi_plugin_assetsign_residualvalues` (valeurs
  résiduelles saisies à la main), qui restait en base.
- Gabarits Twig : plus d'erreur « Variable … does not exist » quand GLPI est en mode
  développement/débogage (variables strictes) ; valeurs par défaut explicites sur les PDF de remise,
  de maintenance, la page de signature, la fiche et le passeport.
- Bootstrap PHPUnit : l'environnement GLPI est lu depuis `GLPI_ENVIRONMENT_TYPE` (comme
  `bin/console`) au lieu d'être forcé à `production`, pour tourner aussi dans la CI officielle GLPI.

### Added

- **Lien avec les tickets** (issue #183) : onglet « Remise de matériel » sur les tickets : on remet
  un matériel disponible à un demandeur : attribution dans GLPI, matériel lié au ticket, feuille
  préparée en brouillon et rattachée au ticket. Une feuille peut aussi être rattachée à un ticket
  ouvert du bénéficiaire. À la signature : suivi avec le document signé joint au ticket et, si
  réglé (par défaut), ticket résolu ; sinon une note privée explique pourquoi.
- **Kits avec des types d'éléments GLPI** (issue #181) : un kit peut attendre des éléments
  inventoriés par type (ex. « Pack télétravail » = 1 écran + 2 périphériques). Sur la fiche et
  dans la fenêtre d'attribution, chaque ligne indique « pourvu / attendu » et propose le matériel
  disponible de ce type ; le kit se choisit aussi depuis la fenêtre. À la restitution, les objets
  précis sont contrôlés un par un (#178).
- **Passeport de l'élément remis avec** (issue #182) : un écran, un casque… remis avec un poste a
  sa propre trace dans le passeport matériel : « Attribution : remis avec Ordinateur PC-123 » à
  l'envoi, « Restitution : rendu / rendu abîmé / manquant » au contrôle du retour (mis à jour si
  l'état change), lien vers la feuille ; rétro-remplissage depuis les feuilles existantes. Les
  contrôles qualité et le kit du poste ne sont pas affichés sur ces événements.
- **Restitution qui reprend la remise** (issue #178) : la feuille de restitution reprend les éléments
  du parc remis avec le poste (dernière attribution envoyée ou signée, repérée avant son éventuelle
  annulation). Contrôle du retour élément par élément : Rendu / Manquant / Abîmé, commentaire -
  repris sur le PDF ; à l'enregistrement, un élément rendu ou abîmé n'a plus d'utilisateur dans GLPI
  et prend le statut configuré, un élément manquant reste à la personne et peut ouvrir un ticket lié.
- **Matériel disponible proposé en premier** (issue #180) : pour ajouter un élément à une feuille
  (fiche et fenêtre d'attribution), liste « Matériel disponible » regroupée par type : sans
  utilisateur ou dans un statut « en stock » (nouveau réglage), pas déjà sur une autre feuille en
  attente ; la recherche dans tout le parc reste possible.
- **Feuilles restées en brouillon** (issue #179) : encadré « Feuilles à envoyer » sur la page
  d'accueil (ses brouillons et ceux préparés sans technicien, avec envoi en un clic et lien vers la
  liste complète) et rappel par e-mail au technicien après N jours (réglage, 3 par défaut, 0 =
  désactivé), puis chaque semaine tant que la feuille reste en brouillon (tâche planifiée
  `assetsignDraftReminder`, notification « Feuille restée en brouillon »).
- **Matériel remis avec attribué aussi dans GLPI** (issue #174) : un écran, casque, téléphone… ajouté
  à une feuille d'attribution est attribué au bénéficiaire dans GLPI (champ Utilisateur et statut :
  celui du matériel principal, un statut choisi, ou inchangé), à l'envoi de la feuille ou dès l'ajout
  si elle est déjà partie, sans créer de feuille séparée pour l'élément. Réglage par entité, activé par
  défaut.
- **Envoi manuel des feuilles et inventaire automatique** (issue #163) : nouveau mode d'envoi
  « Manuel » (aucune feuille ne part seule : brouillon et bouton « Envoyer pour signature », y compris
  pour les restitutions) à côté de « Confirmation » (défaut) et « Immédiat » ; option « Ignorer les
  changements faits par l'inventaire automatique » pour qu'un agent qui ne remonte plus l'utilisateur
  ne déclenche ni restitution ni nouvelle attribution.
- **Modifier la feuille avant l'envoi** : sur un brouillon, changement du bénéficiaire et du modèle
  de document, **aperçu du PDF** tel qu'il partira, et bouton « Modifier la feuille » dans la fenêtre
  d'attribution.
- **Fenêtre de confirmation à l'attribution** (issue #170) : attribuer un matériel depuis sa fiche
  ne déclenche plus l'envoi immédiat ; la feuille est préparée en brouillon et une fenêtre propose
  les éléments connectés au poste (pré-cochés), l'ajout d'écrans, périphériques, téléphones… ou
  d'accessoires du catalogue, puis « Envoyer pour signature », « Plus tard » (brouillon envoyable
  depuis l'onglet du matériel ou la fiche) ou « Ne pas faire signer ». Réglage par entité, activé
  par défaut ; inventaire automatique, actions massives et tâches planifiées envoient comme avant.
- **Matériel inventorié remis avec le poste** (issue #166) : sur une fiche, ajout d'éléments déjà
  inventoriés dans GLPI (écran, station d'accueil, téléphone, actif personnalisé…) ; le PDF reprend
  type, nom, marque/modèle, n° de série et n° d'inventaire, relus jusqu'à la signature puis figés.
  Les éléments connectés au poste (onglet Connexions de GLPI) sont proposés en un clic, ou ajoutés
  d'office aux fiches créées par une affectation (nouveau réglage « Ajouter d'office le matériel
  connecté au document »). Un élément ne peut figurer que sur une fiche en attente à la fois ; un
  badge signale un élément affecté à une autre personne que le bénéficiaire.

- **Tableau de bord RSE** (issue #142) : page Outils > Tableau de bord RSE et trois cartes pour le
  tableau de bord GLPI natif : empreinte de fabrication du parc et couverture, impact évité par le
  réemploi, âge moyen et durée de vie réelle, filières de fin de vie sur 12 mois et taux de seconde
  vie. Données réelles uniquement ; formule de l'impact évité mutualisée avec le passeport
  (`CsrLogic::avoidedImpact()`).
- **Attestation annuelle de détention du matériel (campagne de signature)** (issue #158) :
  - Outils > Campagnes d'attestation : périmètre (entité, sous-entités, groupe, profil), date limite ;
    une attestation par personne détenant du matériel géré, liste figée au lancement ;
  - réponse depuis GLPI (lien e-mail ou « Mes documents à signer ») : confirmer et signer (PDF signé,
    empreinte SHA-256), ou signaler un écart (manquant / en trop / inconnu + commentaire) qui ouvre un
    ticket au nom de la personne, rattaché au matériel, et prévient l'auteur de la campagne ;
  - relances automatiques jusqu'à la date limite (`assetsignCampaigns`), relance manuelle, clôture ;
  - suivi (taux de réponse, écarts, non-répondants), export CSV et PDF ;
  - notifications en 5 langues, traductions FR/EN/DE/ES/IT, tests.
- **Départ d'un salarié : restitution groupée de tout son matériel** (issue #157) : « dossier groupé » :
  - action « Préparer le départ » dans l'onglet Assetsign du compte utilisateur : une fiche de
    restitution ordinaire par matériel affecté (preuve, PDF, passeport, état du matériel inchangés),
    regroupées dans un départ (`glpi_plugin_assetsign_departures`) ; une seule invitation, une seule
    signature (page du départ, ou sur place sur l'écran du technicien), un PDF récapitulatif ;
  - les fiches d'un départ n'envoient ni lien ni e-mail ni relance individuels ; relances au niveau du
    départ (même calendrier, jamais deux relances rapprochées) ; une désaffectation pendant le départ ne
    crée pas de restitution individuelle en plus ;
  - pas de doublon : un seul départ ouvert par personne, restitution déjà en attente rattachée, matériel
    déjà rendu non redemandé ;
  - déclencheurs automatiques facultatifs, désactivés par défaut (onglet Restitution) : désactivation du
    compte, date de fin du compte à J-X (action automatique quotidienne `assetsignDepartures`) ;
  - « Mes documents à signer » : un départ = une ligne ; suivi dans Outils > Départs ;
  - notifications « Départ : restitution du matériel à signer / relance / restitution signée » en 5 langues.

---

## [2.8.0] - 2026-10-04

### Added

- **Signature sur place, en présence d'un technicien** (issue #152) : pour un bénéficiaire qui
  ne peut pas se connecter à GLPI (pas de mot de passe, pas de poste) : la page de signature
  exige une session GLPI, un simple lien ou QR code ne l'aurait donc pas aidé. Sur la fiche, le
  bouton « Faire signer sur place » ouvre la page de signature habituelle sur l'écran du
  technicien ; le bénéficiaire (ou son délégué) relit et signe :
  - le jeton émis est lié au technicien (`witness_users_id`) : lui seul peut l'ouvrir, valable
    24 h, sans invalider le lien envoyé par e-mail ; refusé dès que le réglage est désactivé ou
    que la fiche n'attend plus la signature du bénéficiaire ;
  - le PDF signé et la preuve (`glpi_plugin_assetsign_signatures.witness_name`) mentionnent
    « Signature recueillie sur place, en présence de » ce technicien, visible aussi dans la
    preuve affichée sur la fiche ;
  - pas d'auto-délégation depuis une page ouverte sur place ; contre-signature du responsable
    hors périmètre (il se connecte lui-même) ;
  - réglage par entité « Autoriser la signature sur place », **désactivé par défaut** (change le
    modèle de sécurité : identité attestée par le technicien plutôt que prouvée par la connexion
    du signataire).

- **Documents à signer sans adresse e-mail** (issue #150) : jusqu'ici, un utilisateur n'apprenait
  qu'un document attendait sa signature que par l'e-mail contenant le lien : un utilisateur sans
  adresse e-mail n'en était jamais informé. Désormais :
  - un bandeau « Vous avez N documents à signer » s'affiche sur la page d'accueil de GLPI,
    interface standard comme simplifiée (`Hooks::DISPLAY_CENTRAL`), uniquement quand un document
    attend l'utilisateur connecté ;
  - une page **Mes documents à signer** (`front/mysignatures.php`) les liste, avec un bouton
    « Signer » qui ouvre la page de signature habituelle ; aussi accessible depuis le menu
    Plugins de l'interface simplifiée ;
  - qui voit quoi : le bénéficiaire, ou son délégué si la signature a été déléguée, et le
    responsable à l'étape de contre-signature : mêmes règles que la page de signature, qui reste
    le contrôle final ;
  - le lien de l'e-mail ne pouvant pas être réaffiché (seul son hash est stocké), le bouton
    « Signer » émet un nouveau jeton, valable jusqu'à l'échéance de la fiche (pas un nouveau délai
    complet) ; le lien de l'e-mail, s'il existe, reste valable ;
  - réglage par entité « Signaler les documents à signer sur la page d'accueil de GLPI »
    (onglet Général), **actif par défaut** ;
  - traductions dans les 5 langues, y compris 3 chaînes de la contre-signature (#143) qui n'avaient
    jamais été traduites.

  Vérifié de bout en bout sur GLPI 11.0.9 et 12.0.0-rc2 avec un vrai compte Self-Service sans
  e-mail : bandeau à la connexion → page → « Signer » → signature soumise → fiche « Signée » →
  bandeau disparu ; bandeau aussi présent sur le tableau de bord de l'interface standard.

- **Compatibilité GLPI 12** (en plus de GLPI 11, depuis un seul et même paquet). Trois
  incompatibilités réelles corrigées, identifiées en faisant tourner la suite complète sur un vrai
  GLPI 12.0.0-rc2 :
  - GLPI 12 type `CommonGLPI::$rightname` (`string`), GLPI 11 non : et PHP impose à une
    sous-classe de reprendre exactement le type du parent, donc aucune déclaration unique ne
    fonctionne sur les deux. Les 17 classes concernées héritent désormais d'une classe
    intermédiaire (`Compat\Base\…Base`) déclarée selon la version installée (propriété typée en 12,
    non typée en 11) ; chaque classe fournit sa valeur via la constante `RIGHTNAME`.
    Une classe et non un trait : sur PHP 8.2 à 8.4, un trait ne peut pas
    redéclarer une propriété héritée avec une autre valeur (erreur fatale, ou en PHP 8.2 valeur
    partagée en silence avec la classe de GLPI). Nouveau job CI `php-compat` qui charge chaque
    classe concernée sur le vrai cœur GLPI, sous PHP 8.2 à 8.5 × GLPI 11 et PHP 8.3 à 8.5 × GLPI 12.
  - La classe globale `QueryExpression` n'existe plus en GLPI 12 → `Glpi\DBAL\QueryExpression`
    (déjà présente en GLPI 11).
  - `Toolbox::getURLContent()` n'existe plus en GLPI 12 → `Compat\Http`, qui utilise le nouveau
    client HTTP de GLPI 12 ou l'ancien en GLPI 11 (vérification de version GitHub).

  Résultat : 358/358 tests au vert sur GLPI 11.0.9 **et** sur GLPI 12.0.0-rc2, installation /
  activation / désinstallation réelles vérifiées sur les deux. Nouveau job CI `test-glpi12` pour
  que la compatibilité GLPI 12 ne puisse plus régresser silencieusement. Le garde-fou de version
  de `setup.php` reste en place (plafond relevé à 12.99.99) : il protège d'une future version
  majeure non encore vérifiée.

- **Signatures multiples (issue #143)** : une Attribution peut désormais exiger, en plus de la
  signature du bénéficiaire, la contre-signature de son responsable hiérarchique
  (`User::users_id_supervisor`, déjà renseigné par l'annuaire) : réglage par entité
  `Config::enable_co_signature`, désactivé par défaut. Le bénéficiaire signe d'abord (flux
  inchangé) ; le document, déjà signé une fois, est ensuite transmis au responsable pour
  contre-signature (nouveau statut `STATUS_AWAITING_COSIGNATURE`, nouveau lien/jeton dédié,
  nouvelle notification « Contre-signature requise ») avant d'être considéré comme définitivement
  signé (`document_id_cosigned`, PDF final à deux blocs de signature). Sans responsable renseigné
  pour le bénéficiaire, l'attribution reste mono-signataire, comme aujourd'hui : aucun changement
  de comportement pour les entités qui n'activent pas ce réglage. Limité aux Attributions (pas aux
  restitutions, dons, ventes, destructions, maintenances ou mouvements) pour cette première
  version.

- **Bénéfice du réemploi / « impact évité »** (issue #81) : nouvelle section du Passeport matériel
  valorisant la prolongation d'usage au-delà de la durée d'amortissement comptable du matériel
  (`Infocom::sink_time`, champ natif GLPI déjà saisi, en années). Calcul « évitement proportionnel »
  standard (économie circulaire) à partir de trois données réelles obligatoires : durée
  d'amortissement prévue, dates de mise en service/réforme, empreinte carbone de fabrication déjà
  saisie (issue #80) : jamais une moyenne sectorielle inventée : reste `null` (aucun affichage) tant
  que la durée réelle n'a pas dépassé la durée prévue, ou si l'un des trois prérequis manque, dans le
  droit fil du principe fondateur du plugin (`EnvironmentalData`, ne jamais estimer). Désactivé par
  défaut (case à cocher dédiée dans le paramétrage Environnement de l'entité), pour la même raison que
  le passeport environnemental : dépend entièrement de saisies manuelles préalables qu'aucune instance
  existante n'a encore faites pour ce nouvel indicateur.

### Fixed

- **Parenthèses vides « () » après le nom du signataire** sur le PDF signé et sur les fiches
  Assetsign/Maintenance/Mouvement quand le signataire n'a pas d'adresse e-mail : cas désormais
  courant avec #150/#152. L'e-mail n'est plus affiché que s'il existe.

- **La délégation d'auto-signature (page reçue par e-mail par le bénéficiaire lui-même) était
  totalement non fonctionnelle** : `sign_page.html.twig` est une page volontairement autonome, sans
  jQuery (JS moderne fetch/module uniquement) : le widget `User::dropdown()` y génère du JS qui
  suppose jQuery disponible et ne s'initialisait donc jamais, laissant un menu « Déléguer à » bloqué
  sur « ----- », quel que soit le profil ou la version. Bug distinct et plus ancien que celui déjà
  corrigé sur les deux menus techniciens/admin (`right='id'` vs `'all'`), découvert en retestant
  l'issue #115 en conditions réelles (instance neuve, Playwright). Remplacé par un `<select>` simple
  rempli côté serveur (`Assetsign::getDelegateCandidates()`, même périmètre `right='all'` + entité) :
  aucune dépendance JS, aucun changement du script de soumission existant (il lit déjà le `<select>`
  natif par son attribut `name`).

- **Le menu « Destinataire » du formulaire de création manuelle (Don/Vente/Destruction,
  `assetsign_tab.html.twig`) ne proposait que le compte actuellement connecté**, quel que soit son
  profil : exactement le même bug que celui déjà corrigé pour les deux menus de délégation de
  signature (`right => 'id'`, le défaut de `User::dropdown()`, jamais aligné sur `'all'` dans #122
  quand ce correctif avait été appliqué aux deux autres menus). Rapporté à nouveau sur l'issue #115
  après la sortie de ce correctif, ce qui a permis de découvrir ce troisième site jamais traité.

- **`plugin_init_assetsign()` plantait en erreur fatale PHP sur une version de GLPI incompatible**
  au lieu de laisser GLPI afficher son propre refus de version : confirmé en testant en direct
  contre un vrai conteneur GLPI 12.0.0-rc2 : `Type of GlpiPlugin\Assetsign\Assetsign::$rightname
  must be string, as in class CommonGLPI` (GLPI 12 type désormais cette propriété). Le correctif du
  même type sur `Hooks::CSRF_COMPLIANT` (plus haut dans ce fichier) n'avait traité qu'un symptôme :
  toute la fonction référence de vraies classes du plugin (`WorkflowTypeRegistry`,
  `Assetsign::class`...) sans aucun garde-fou de version. Ajout d'un `version_compare(GLPI_VERSION,
  PLUGIN_ASSETSIGN_MAX_GLPI, '>')` explicite en tête de fonction : pas un
  `Plugin::isPluginActive('assetsign')` : cette même fonction est aussi nécessaire *pendant*
  `plugin:install` lui-même, avant que le plugin soit actif (une première version de ce correctif,
  basée sur `isPluginActive()`, cassait l'installation sur GLPI 11 avec « type de workflow inconnu
  (id=0) », `WorkflowTypeRegistry` n'étant alors jamais peuplée pendant l'installation).

- **L'« état des lieux visuel » (repères de dommage) affichait toujours les 3 photos d'un
  ordinateur portable, même pour un Téléphone** - trouvé en vérifiant en conditions réelles la
  parité fonctionnelle PC/téléphone (attribution complète avec signature électronique réelle sur
  un vrai Téléphone). La fiche affichait bien « Type : Téléphone » et l'onglet fonctionnait
  entièrement (marqueurs, signature, PDF), mais `DamageMarker::getViewImageFilenames()` renvoyait
  systématiquement les 3 mêmes illustrations génériques (`public/images/damage-views/*.jpg`),
  quel que soit le type de matériel réel. Nouvelles illustrations dédiées
  (`*_telephone.jpg`) utilisées uniquement pour `Phone` ; tout le reste (Computer, Monitor,
  Peripheral, actifs personnalisés...) garde les 3 vues génériques existantes, inchangées.

### Added

- Tests de rendu confirmant que les 3 menus `User::dropdown()` du plugin (délégation
  technicien/admin, auto-délégation bénéficiaire, destinataire de création manuelle) proposent
  effectivement d'autres comptes que celui connecté (`"right":"all"` dans le JSON de configuration
  du widget, présent dans le HTML rendu) : aucun des trois n'était couvert jusqu'ici, ce qui a
  laissé ce troisième site du même bug passer inaperçu depuis #122.
- Tests de contenu pour `Pdf\MaintenancePdfBuilder::renderHtml()` - jusqu'ici seulement exercée
  indirectement via `Maintenance::createWithChecklist()` (qui vérifie qu'un `Document` est bien
  attaché, jamais ce que le HTML rendu contient réellement). Vérifie, à la même granularité que
  `AssetsignTest` pour `HandoverPdfBuilder::renderHtml()`, la présence conditionnelle des points de
  contrôle renseignés, du bloc QR code (`show_qr_code`), de la section état des lieux visuel
  (`enable_damage_annotation`) et de la zone de signature (`enable_maintenance_signature`).
- `Security\AssetAssignmentGuard`, extraite de `front/assign_user_asset.php` pour rendre testable en
  PHPUnit contre de vraies fixtures (entité/matériel/session) la logique de garde de ce front -
  itemtype restreint à la famille `CommonDBTM` (faux positif tainted-object-instantiation déjà revu,
  cf. ARCHITECTURE.md) puis `can($items_id, UPDATE)` (même garde-fou de ségrégation par entité que
  `Assetsign::createManual()`). Même motif que `Security\OpcacheResetGuard`, comportement du front
  inchangé, purement une extraction.
- Tests pour `Profile::install()`/`uninstall()` - aucun test dédié jusqu'ici. Couvre la nuance
  documentée directement dans la classe : un droit opérationnel (Admin/Technician) n'est écrit qu'à
  la création de la ligne et respecte une révocation manuelle sur une réinstallation ultérieure,
  alors que Super-Admin est toujours réinitialisé à tous les droits à chaque exécution.
- Tests pour `Pdf\SignatureStamper::apply()` - aucun test direct jusqu'ici (`SignControllerTest` ne
  couvre que la garde d'autorisation, jamais le flux de signature réel ; les assertions de contenu
  PDF existantes passent toutes par `HandoverPdfBuilder::renderHtml()` directement). Vérifie
  l'écriture réelle du fichier signé dans `GLPI_TMP_DIR`, la correspondance du hash SHA-256 avec le
  contenu réel sur disque, l'horodatage `signed_at`, et le chiffrement effectif du PDF quand
  `protect_pdf` est activé pour l'entité (entrée `/Encrypt` du PDF produit par CPDF).

## [2.7.1] - 2026-09-04

### Security

- **Rapport de sécurité 2.6.0, traité intégralement** : correctifs sur la délégation de signature
  (validation serveur du délégué : entité/statut actif : jusque-là vérifiée seulement côté Twig ;
  interdiction de re-délégation en chaîne B→C→D en auto-délégation) et 10 failles MEDIUM + 2 LOW
  héritées de la 2.5.0 jamais corrigées : contrôles de droit READ manquants sur les onglets
  Attributions/Maintenance/Passeport/Config/Mouvements, restriction d'entité manquante sur
  `front/config.php`/`front/preview.php` (`Session::haveAccessToEntity()`) et sur
  `Assetsign::showForUser()`/`PassportEvent::showForUser()`, XSS stocké potentiel via le contrat/la
  charte non purifiés avant rendu PDF (`RichText::getSafeHtml()`), schéma d'URL non validé sur
  `charter_url`, et une possibilité de déni de service sur le jeton de signature (un tiers
  authentifié pouvait épuiser la limite de tentatives d'un lien qui ne lui appartenait pas -
  `Token::recordAttempt()` séparé de `Token::validate()`, ne compte plus que les accès réellement
  autorisés).

### Fixed

- **Délégation de signature inutilisable en pratique** (rapporté sur la marketplace GLPI) : la liste
  déroulante de sélection du délégué (`User::dropdown`) n'affichait que le compte actuellement
  connecté (paramètre `right` par défaut `'id'`), rendant la fonctionnalité livrée en 2.6.0 non
  fonctionnelle pour désigner qui que ce soit d'autre.

## [2.7.0] - 2026-09-04

### Added

- **Passeport environnemental (empreinte de fabrication)** (issue #80, cf. ROADMAP.md V3) : amorce du
  volet RSE sur le Passeport matériel, activable par entité (`enable_environmental_passport`, défaut
  désactivé : nouvel onglet « Passeport environnemental » de la configuration). Nouvelle table dédiée
  `glpi_plugin_assetsign_environmentaldatas` (1-vers-1 `itemtype`/`items_id`, même patron que
  `ResidualValue`/`Movement`) : empreinte de fabrication en kg CO2-eq, source (constructeur / API
  externe dédiée / saisie manuelle) et niveau de confiance (élevé/moyen/faible, badge coloré : même
  convention que `Movement::getStatusColor()`), tous nullable, jamais de valeur par défaut. Formulaire
  de saisie manuelle sur l'onglet Passeport matériel (droit `UPDATE`), absence explicite tant que rien
  n'est saisi. **Recherche menée avant l'implémentation** (commentaire posté sur l'issue #80) : l'API
  publique Boavizta (piste notée dans ROADMAP.md, section « Envisagé ») n'expose, pour les
  ordinateurs/portables, que 2 « archétypes » génériques par catégorie (moyennes "pro"/"perso"),
  jamais une valeur propre à un modèle réel, et rien dans GLPI ne permet de choisir objectivement
  entre les deux : l'afficher comme la donnée de fabrication de CE matériel aurait été une donnée
  inventée, contraire au principe fondateur du plugin. **Scope réduit à la saisie manuelle uniquement
  dans cette version** en conséquence : le champ `source` garde ses 3 valeurs (pour ne pas fermer la
  porte à une vraie intégration future par modèle exact), mais aucun appel réseau ni bouton
  « Rechercher automatiquement » dans cette version : la source trace d'où le technicien tient le
  chiffre (fiche constructeur, outil externe consulté à la main, estimation propre), pas un mécanisme
  d'automatisation.

## [2.6.0] - 2026-09-03

### Added

- Tests pour `Api\MovementFormController` et `Api\PassportBackfillController` - c'étaient les
  deux seuls contrôleurs de la famille `Api\*Controller` (aux côtés d'`AssetsignFormController`,
  `MaintenanceFormController`, `ResidualValueFormController`, `QrLabelController`,
  `SignController`, tous déjà testés) sans test dédié couvrant leur propre logique de garde
  (itemtype valide, matériel/utilisateur trouvable et lisible par l'utilisateur courant).
- `Security\OpcacheResetGuard`, extraite de `front/opcache_reset.php` pour rendre testable en
  PHPUnit la logique d'autorisation (liste blanche d'IP + comparaison de jeton en temps constant)
  de ce point d'entrée : le seul déjà visé par une faille réelle (revue de sécurité marketplace
  GLPI, low, #98) et qui n'avait jusqu'ici aucun test de non-régression. Comportement du front
  inchangé, purement une extraction.

- **Délégation de la signature de restitution** (issue #115) : un document en attente de signature
  (Attribution/Restitution/Don/Vente/Destruction, bénéficiaire **interne** uniquement : un
  bénéficiaire externe n'a de toute façon aucun flux de signature à distance, cf.
  `Assetsign::launchWorkflow()`) peut désormais être délégué à un autre compte GLPI existant, pour
  ne plus bloquer le processus en cas d'absence prolongée (congés, arrêt maladie, départ...). Deux
  modes, chacun activable indépendamment par entité (`front/config.php`, onglet « Délégation de
  signature »), le second nécessitant le premier (dépendance vérifiée en JS **et** côté serveur
  dans `Config::upsertForEntity()`) : (1) un technicien/administrateur (droit `UPDATE` sur
  `Profile::RIGHT_ASSETSIGN`) désigne un délégué depuis la fiche Assetsign
  (`enable_signature_delegation`) ; (2) le bénéficiaire lui-même se délègue depuis sa page de
  signature (`enable_self_service_delegation`, motif obligatoire dans ce cas). Traçabilité complète
  via 4 nouvelles colonnes additives sur `glpi_plugin_assetsign_assetsigns`
  (`delegated_users_id`/`delegation_date`/`delegation_reason`/`delegated_by_users_id`) : le
  bénéficiaire d'origine (`users_id`) n'est jamais modifié, l'historique natif GLPI capture chaque
  délégation (`Assetsign::delegateSignatureTo()`, même mécanisme que `cancelRequest()`). La
  délégation régénère systématiquement le jeton de signature : l'ancien lien (déjà envoyé au
  bénéficiaire d'origine) devient invalide dans le même mouvement : c'est le seul mécanisme de
  « révocation » retenu (plus simple qu'un état actif/inactif vérifié à chaque accès), un
  administrateur pouvant rendre la main au bénéficiaire d'origine via `Assetsign::revokeDelegation()`
  (bouton « Révoquer » sur la fiche). `SignController::assertCurrentUserIsAuthorizedSigner()`
  (renommée depuis `assertCurrentUserIsBeneficiary()`) accepte désormais le bénéficiaire d'origine
  **ou** le délégué ; `Assetsign::getActualSigner()` résout l'identité du signataire réellement
  connecté (pas systématiquement le bénéficiaire d'origine) pour la preuve de signature ET la ligne
  « Signataire » du PDF final, qui porte en plus une mention explicite de délégation (délégué par
  qui, quand, pour quel motif) quand applicable. Nouvel événement de notification `delegated`
  (`NotificationTargetAssetsign`, cible dédiée `TARGET_DELEGATE`) : le délégué reçoit son propre
  lien de signature par e-mail, dans les 5 langues déjà supportées par le plugin.

- **Kits/accessoires avec contrôle automatique au retour** (issue #83, cf. ROADMAP.md tableau V3
  et `docs/design/ADR-passeport-v1.md`) : nouveau catalogue `Kit` - un GROUPE nommé et réutilisable
  d'accessoires censés voyager ensemble avec une remise (ex: « Kit ordinateur portable standard » =
  Chargeur + Sacoche + Souris). Même motif exact que `ChecklistItem` (issue #74) plutôt qu'un
  mécanisme parallèle : dropdown standard GLPI (CRUD/recherche/droits génériques gratuits), la
  composition du kit (`accessories_id`) stockée en JSON directement sur la ligne du catalogue -
  volontairement **pas** une nouvelle table pivot, un Kit n'ayant qu'une seule caractéristique
  propre (sa composition), contrairement à `AssetsignAccessory` qui porte en plus une quantité et
  un commentaire PROPRES À CHAQUE remise. Nouveau champ `plugin_assetsign_kits_id` sur `Assetsign`
  (pas de contrainte de clé étrangère, même choix déjà fait pour `plugin_assetsign_templates_id`) :
  un technicien peut tagguer une Attribution (ou une Restitution) « utilise le Kit X », éditable
  tant que la fiche reste modifiable (`Assetsign::updateKit()`, même garde `isStillEditable()` que
  `addAccessory()`/`updateVenteDetails()`). Le kit assigné à l'Attribution est reporté
  **automatiquement** sur la Restitution créée ensuite pour le même matériel
  (`Assetsign::resolveKitForAutomaticCreation()`, appelée depuis `createAssetsign()`) : un simple
  report d'une donnée déjà réellement saisie, jamais une invention, même principe que
  `writeDecommissionDateIfMissing()` (date de réforme automatique) : reste corrigeable ensuite par
  un technicien. Cœur de la détection automatique : `Kit::computeCompleteness()`, une comparaison
  PURE (aucun accès base, testée unitairement pour les cas complet/un manquant/tout manquant/aucun
  kit assigné) entre les accessoires ATTENDUS par le kit et ceux RÉELLEMENT enregistrés sur la
  Restitution (`AssetsignAccessory`, déjà existant : aucune nouvelle saisie requise), par simple
  PRÉSENCE d'accessoire, jamais par quantité. Affiché à deux endroits : sur la fiche Assetsign
  elle-même (section « Kit d'accessoires », à côté des accessoires) et, PUREMENT calculé à
  l'affichage comme le résumé de checklist qualité (`PassportEvent::attachChecklistSummaries()`),
  en badge coloré fusionné dans la frise du Passeport matériel/utilisateur sur l'événement de
  Restitution (`PassportEvent::attachKitSummaries()`, batché en 4 requêtes au total pour toute la
  frise, jamais une par événement affiché : même souci de performance documenté dans l'ADR) : vert
  si complet, orange si un ou plusieurs accessoires manquent, rouge si aucun accessoire du kit
  n'est revenu (perte totale, sévérité volontairement distincte du gris « pas encore rempli » de la
  checklist qualité). Absent (aucun badge) si aucun kit n'est assigné à la Restitution, ou si le
  kit assigné n'a plus aucun accessoire attendu configuré : l'absence de kit n'est pas un défaut à
  signaler.

- **Module d'aide à la décision** (issue #79, cf. ROADMAP.md tableau V2 et
  `docs/design/ADR-passeport-v1.md`) : troisième indicateur en tête du Passeport matériel,
  après le score de santé et la valeur résiduelle dont il dépend explicitement. Moteur de
  RÈGLES SIMPLE à seuils, explicitement PAS du machine learning (la roadmap le précise :
  "architecture prête pour de l'IA plus tard sans y aller maintenant") : deux règles
  indépendantes, chacune avec son libellé et sa raison explicite, calculées à l'affichage
  (`PassportEvent::getDecisionAidRecommendations()`), jamais persistées ni mises en cache,
  exactement comme le score de santé et la valeur résiduelle : « Prévoir un remplacement »
  (score de santé sous le seuil « Vigilance » déjà réglable,
  `Config::health_score_warning_threshold` - réutilisé tel quel, aucun second réglage
  redondant) et « Réévaluer l'usage » (valeur résiduelle sous un pourcentage réglable du prix
  d'achat d'origine, nouveau réglage `Config::residual_value_low_threshold_percent`, seul
  nouveau seuil introduit par cette PR). Chaque règle exige que sa propre donnée source soit
  réellement disponible (score de santé calculable, valeur résiduelle ET prix d'achat
  d'origine tous deux connus) : jamais une recommandation inventée à partir d'une donnée
  manquante ou d'une fonctionnalité désactivée. Plusieurs règles déclenchées simultanément :
  toutes affichées, jamais une seule masquant les autres : un vrai outil d'aide à la décision
  ne doit jamais cacher un facteur contributif. Nouvel onglet dédié « Aide à la décision » de
  la page de configuration (`Config::enable_decision_aid`, activé par défaut), nouveau bloc
  d'alertes colorées (Tabler `alert-danger`/`alert-warning`) sur l'onglet Passeport matériel,
  sibling visuel du score de santé et de la valeur résiduelle : silencieux (aucun bloc
  affiché) quand rien n'est à signaler ou que les deux indicateurs sources sont indisponibles,
  même convention que ces deux blocs. Aucune nouvelle table : `getDecisionAidRecommendations()`
  reste le seul point d'entrée consulté par `showForItem()`, de sorte qu'un futur moteur
  différent (modèle entraîné, appel à un service externe...) pourrait la remplacer sans
  toucher à l'affichage ni aux deux indicateurs sources - "architecture prête pour l'IA" au
  sens de la roadmap, sans construire d'abstraction supplémentaire par anticipation.

## [2.5.0] - 2026-08-30

### Added

- **Fin de vie structurée : destruction (prestataire/certificat) et don (organisme/justificatif)**
  (issue #78, dernière partie de "fin de vie structurée" - la date de réforme automatique était déjà
  livrée le 2026-08-19, cf. entrée correspondante ci-dessous dans l'historique) : nouveau type
  `Assetsign::TYPE_DESTRUCTION` (5), avec le même traitement complet que Don/Vente (déclenchement
  manuel via `createManual()`, déclenchement automatique par changement d'État configurable
  `Config::getDestructionStates()`, coordination bidirectionnelle État ↔ fiche via
  `syncItemStateAfterManualCreation()`, gabarit PDF dédié `Workflow\DestructionType`). Le Don
  (`Assetsign::TYPE_DON`, déjà existant) gagne un organisme bénéficiaire, jusqu'ici sans aucune donnée
  dédiée. Prestataire (Destruction) et organisme (Don) stockés dans deux nouvelles tables dédiées
  1-vers-1 avec `Assetsign` (`DestructionDetails`/`DonDetails`, même motif exact que `VenteDetails`
  déjà en place pour le prix de vente), éditables après coup via `Assetsign::updateDestructionDetails()`/
  `updateDonDetails()` - nécessaire pour une fiche déclenchée automatiquement par changement d'État,
  où ni le prestataire ni l'organisme ne sont connus au moment de la création (même logique déjà
  appliquée au prix de la Vente). Certificat de destruction et justificatif de don : upload de fichier
  simple (`<input type="file">`), attaché en tant que Document natif GLPI directement sur la fiche
  Assetsign elle-même (`Assetsign::attachUploadedDocument()`, nouvelle méthode reprenant exactement le motif
  déjà utilisé par `Movement::attachDocument()`) : visible depuis l'onglet Documents natif de la fiche,
  sans nouvelle table de stockage de fichiers. Le prix/acheteur/documents de la Vente n'étaient PAS
  dans le périmètre de cette PR : déjà couverts (prix via `VenteDetails`, acheteur via `users_id`),
  cf. ROADMAP.md qui avait explicitement restreint le périmètre restant de l'issue #78 à
  prestataire/certificat (destruction) et organisme/justificatif (don). `PassportEvent::TYPE_DESTRUCTION`
  (6) ajouté symétriquement à `TYPE_DON`/`TYPE_VENTE` pour la frise du Passeport matériel.

- **Valeur résiduelle (linéaire / durée personnalisable / saisie manuelle)** (issue #77,
  cf. ROADMAP.md tableau V2 et `docs/design/ADR-passeport-v1.md`) : nouvel indicateur en tête
  du Passeport matériel, estimation simple (pas un module comptable complet) pour aider à
  trancher réemploi vs sortie de parc. Calcul linéaire à partir du prix d'achat et de la date
  d'achat déjà lus depuis `Infocom` (même source que la fiche d'identité/le score de santé,
  jamais dupliquée) : `valeur = prix_achat × max(0, 1 − âge_jours / durée_jours)`, plafonné à
  0. Durée de vie utile "personnalisable" au sens de la roadmap = un nouveau réglage par
  entité (`Config::residual_value_duration_months`, mois, défaut 60), pas une deuxième méthode
  de calcul - onglet dédié « Valeur résiduelle » de la page de configuration
  (`Config::enable_residual_value`, activé par défaut). Aucune valeur inventée : rien n'est
  affiché tant que le prix d'achat Infocom est inconnu, exactement comme l'âge/le temps
  utilisé le font déjà. Saisie manuelle toujours prioritaire sur le calcul automatique
  (nouvelle classe `ResidualValue`, table dédiée `glpi_plugin_assetsign_residualvalues`
  1-vers-1 sur `itemtype`/`items_id` - un type d'item natif GLPI ne pouvant recevoir de
  colonne supplémentaire, même patron que `VenteDetails`/`Movement`), avec un petit
  formulaire inline sur l'onglet Passeport matériel (`front/residualvalue.form.php`,
  `Api\ResidualValueFormController`) permettant de saisir une valeur ou de revenir au calcul
  automatique - jamais un simple repli dégradé, un vrai choix toujours disponible. Le libellé
  distingue toujours explicitement une valeur « estimée » d'une valeur « saisie manuelle »,
  pour ne jamais laisser croire à l'un ou l'autre à tort.

## [2.4.0] - 2026-08-26

### Added

- **QR code imprimable sur le matériel** (issue #82, ROADMAP.md V3) : nouveau bouton
  « Imprimer une étiquette QR code » sur l'onglet Passeport matériel, ouvrant une page
  dédiée (`front/qrlabel.php`) minimaliste et pensée pour l'impression (bouton
  « Imprimer » via `window.print()`, CSS `@media print` masquant tout le reste). Le QR
  code encode une URL ABSOLUE (domaine inclus, `$CFG_GLPI['url_base']`, même convention
  que `Assetsign::getSignUrl()`) qui utilise le mécanisme standard `forcetab` du cœur
  GLPI (même convention que le lien « créez maintenant la fiche » de
  `Assetsign::handleStateBasedTrigger()`) pour ouvrir directement l'onglet Passeport
  matériel du matériel scanné. Aucun mécanisme d'accès anonyme introduit : scanner le QR
  code redirige vers un lien GLPI standard, qui exige la connexion habituelle si la
  personne n'est pas déjà authentifiée sur son téléphone - cohérent avec le reste du
  plugin (cf. README.md/SECURITY.md, aucune page n'est jamais accessible par un simple
  lien anonyme). Génération du QR code (`BaconQrCode`, déjà fourni par le cœur GLPI,
  jamais dupliqué dans le composer.json du plugin) extraite de `Pdf\PdfRenderingHelpers`
  (qui ne servait jusqu'ici que le QR code des fiches PDF, réglage `show_qr_code`) vers
  une nouvelle classe partagée `QrCode`, pour ne jamais dupliquer cette génération.
  Nouveau réglage d'entité dédié `enable_qr_label` (défaut ACTIF, distinct de
  `show_qr_code`) : Configuration > Assetsign & signature > Compléments.

- **Mouvements structurés (départ/destination/documents/signature)** (issue #75, cf.
  `docs/design/ADR-passeport-v1.md` section 3.2 pour le schéma initialement proposé, tranché
  pendant l'analyse #76) : nouvelle classe `Movement`, généralisant la notion de remise
  (toujours personne A → personne B) à n'importe quel déplacement physique de matériel
  (transfert inter-site, retour au stock, envoi vers un centre de réparation...) - lieu et date
  de départ, lieu et date de destination (`Location`, dropdown natif GLPI, jamais une nouvelle
  table de lieux), document(s) joint(s) (onglet Documents natif, `Document`/`Document_Item`,
  jamais un nouveau stockage), signature optionnelle (`Signature`, même mécanisme déjà utilisé
  par les fiches de maintenance, jamais un second système). Déviation assumée par rapport au
  schéma initialement proposé dans l'ADR (deux colonnes ajoutées à `glpi_plugin_assetsign_assetsigns`
  plutôt qu'une classe séparée) : un mouvement doit pouvoir exister sans aucune remise associée
  (ex: un simple retour au stock n'a pas de bénéficiaire à faire signer), documentée dans l'ADR
  lui-même. Nouvel onglet « Mouvements » sur chaque matériel géré, page dédiée (Outils >
  Mouvements, liste avec filtres de recherche réels + création autonome), statuts colorés
  (Prévu/En cours/Terminé/Annulé) avec actions de transition. Alimente la même frise que le
  Passeport matériel (`glpi_plugin_assetsign_events`, nouveau type d'événement `TYPE_MOVEMENT`) -
  un nouveau producteur d'événements, jamais une réécriture des producteurs existants. Fonctionnalité
  et signature optionnelle toutes deux opt-in par entité (`Config::enable_movements`/
  `enable_movement_signature`, défaut désactivé, comme les autres fonctionnalités du plugin).

- **Checklists de contrôle qualité configurables, réutilisables sur les mouvements de matériel**
  (issue #74, cf. `docs/design/ADR-passeport-v1.md` pour l'analyse complète et les 6 risques
  techniques tranchés en amont, issue #76) : nouveau catalogue `ChecklistItem` (Configuration >
  Intitulés, même motif que les points de contrôle de maintenance existants - case à cocher, texte
  libre ou menu déroulant), chaque point taggé sur les types de mouvement où il s'applique
  (Attribution/Restitution/Don/Vente). Un nouveau bloc « Contrôle qualité » apparaît sur la fiche
  d'une Attribution tant qu'elle reste modifiable (résultats déjà enregistrés toujours affichés,
  formulaire d'édition tant que `isStillEditable()`), quel que soit le mode de création
  (déclenchement automatique par affectation/État, ou création manuelle Don/Vente). Le nombre de
  contrôles remplis (badge coloré, X/Y) est fusionné dans la frise du Passeport matériel ET
  utilisateur sans jamais dupliquer la donnée dans `glpi_plugin_assetsign_events` (pure agrégation
  à l'affichage, batchée en 2 requêtes au total pour toute la frise - jamais une par événement).
  Nouvel index composite `(itemtype, items_id, date)` sur `glpi_plugin_assetsign_events` au
  passage (risque de volume identifié pendant l'analyse). « Mouvements structurés » (issue #75)
  reste analysé mais non implémenté (schéma SQL proposé dans l'ADR) plutôt que de livrer les deux
  items V1 à moitié.

## [2.3.1] - 2026-08-25

### Security

- **`front/opcache_reset.php` protégé uniquement par une restriction d'adresse IP contournable**
  (revue de sécurité marketplace GLPI, sévérité faible, issue #98) : la vérification
  `REMOTE_ADDR==127.0.0.1/::1` seule est contournable derrière un reverse-proxy en mode loopback
  (`REMOTE_ADDR` vaut alors `127.0.0.1` pour tout le trafic externe), permettant un appel répété
  non authentifié (petit déni de service CPU). Corrigé en ajoutant un jeton partagé généré une
  seule fois à l'installation (`plugin_assetsign_install()`, persisté dans
  `GLPI_PLUGIN_DOC_DIR`, hors racine web), vérifié via `hash_equals()` en plus de (pas à la place
  de) la restriction IP existante conservée en défense en profondeur. `update.sh` (seul appelant
  réel de ce endpoint) lit ce même jeton sur le système de fichiers et le transmet. Vérifié en
  conditions réelles : appel sans jeton ou avec un jeton incorrect → 403 ; avec le bon jeton → 200
  ; cycle complet `update.sh` (migration, activation, vidage de cache, réinitialisation d'OPcache)
  confirmé fonctionnel de bout en bout.

### Fixed

- **Listes « Gestion des fiches » et « Fiches de maintenance » : aucune colonne ne permettait
  d'ouvrir la fiche elle-même** : la colonne ID était un simple nombre non cliquable (datatype
  `number`), et la seule colonne déjà cliquable (le matériel concerné, `items_id`) pointe vers la
  fiche du matériel lui-même (Ordinateur, etc.), pas vers l'attribution/la fiche de maintenance en
  question (constat direct du porteur du plugin sur un écran comparable d'un autre plugin de la
  même famille : clic sur l'ID fonctionne, clic sur le libellé de la ligne ne fait rien). La colonne
  ID passe désormais en `datatype => 'itemlink'` (`itemtype => self::class`) sur
  `Assetsign::rawSearchOptions()` et `Maintenance::rawSearchOptions()`, vérifié en conditions
  réelles (HTML rendu : `<a href="…/assetsign.form.php?id=…">`/`<a href="…/maintenance.form.php?id=…">`).

## [2.3.0] - 2026-08-24

### Added

- **Traductions complétées dans les 5 langues** (#91) : régénéré `locales/assetsign.pot` via
  l'outil d'extraction officiel (`vendor/bin/extract-locales`, nouvelle dépendance dev
  `glpi-project/tools`, absente jusqu'ici) plutôt qu'une comparaison manuelle à la regex, ce qui a
  révélé 77 chaînes ajoutées au fil des dernières fonctionnalités (passeport matériel, score de
  santé, réforme automatique, gabarits...) jamais traduites en anglais/allemand/espagnol/italien.
  Traduites dans les 4 langues, `fr_FR.po` complété (langue source, chaîne identique). 8 chaînes
  devenues obsolètes par des renommages antérieurs (ex. « remise » → « Attribution », #89/#90)
  marquées comme telles (`#~`), pas supprimées.
- **Vérification CI de complétude des traductions** (#91, suggestion explicite de l'issue) :
  nouveau job "locales" qui régénère le `.pot` à chaque run et échoue si une chaîne du code n'a pas
  de traduction dans une des 5 langues, pour éviter que ce manque se reproduise à chaque nouvelle
  fonctionnalité.

### Changed

- README (FR/EN) : la section Installation (prérequis, récupération du code, installation/
  activation, droits, configuration) est désormais reprise directement dans le README au lieu
  d'être uniquement accessible via un lien vers [INSTALLATION.md](INSTALLATION.md), qui reste la
  référence pour le détail complet (script de mise à jour, pièges de cache Twig/OPcache).
- USER_GUIDE.md (FR/EN) : documente désormais la date de réforme automatique sur changement
  d'État (v2.2.0), absente du guide alors que la fonctionnalité était déjà publiée.

### Fixed

- **Incohérence de terminologie EN/DE/ES sur « Réforme »** : les traductions de #91 utilisaient un
  mot indépendant (« Disposal »/« Ausmusterung »/« Baja ») au lieu du libellé natif que GLPI
  lui-même utilise pour ce même champ (`Infocom::decommission_date`, confirmé dans
  `locales/en_GB.po`/`de_DE.po`/`es_ES.po` du cœur GLPI : « Decommission date » /
  « Außerbetriebnahme » / « Desmantelamiento »). Corrigé pour aligner ce plugin sur le vocabulaire
  déjà utilisé par l'onglet Finances/Infocom natif juste à côté, un utilisateur ne doit pas voir
  deux mots différents pour le même champ. `it_IT` n'était pas concerné (traduction déjà alignée).

- **Cartes de tableau de bord (`Hooks::DASHBOARD_CARDS`) disparaissant silencieusement en présence
  d'un autre plugin actif hookant le même point d'extension** (confirmé en conditions réelles avec
  `glpi-vulnerability-manager` sur une instance partagée : ses cartes étaient absentes du sélecteur
  « Ajouter une carte » à cause de ce bug côté `assetsign`) : `plugin_assetsign_dashboard_cards()`
  déclarait une signature sans paramètre et retournait uniquement ses propres cartes, alors que
  `Plugin::doHookFunction()` enchaîne tous les callbacks enregistrés via le même accumulateur
  (`$ret = call_user_func($function, $ret)` pour chacun, sans jamais faire de `array_merge()`
  lui-même) : un callback qui ignore cet accumulateur écrase donc systématiquement la contribution
  de tout plugin déjà passé dans la chaîne. Corrigé en acceptant `?array $cards = null` (nullable :
  GLPI appelle le tout premier callback de la chaîne avec un `null` explicite, pas un tableau vide)
  et en fusionnant dessus, même correctif que celui appliqué en premier sur
  `glpi-vulnerability-manager`.

## [2.2.2] - 2026-08-19

### Changed

- **Termine le nettoyage d'affichage « remise » → « Attribution »** amorcé par la v2.2.1 : cette dernière avait renommé le mot « Assetsign » en « Attribution », mais avait délibérément laissé de côté plusieurs chaînes utilisant encore le mot français « remise » pour ce même concept (dette d'une migration `remise` → `assetsign` incomplète depuis la v2.0.0), pour rester strictement dans le périmètre du mot « Assetsign » et ne pas risquer de collision avec le renommage de classe `Assetsign` → `Remise` en cours sur la branche `dev` (toujours non fusionné, toujours non impacté par ce correctif). « Attribution » étant désormais le mot établi pour ce concept côté utilisateur, ce correctif aligne les chaînes restantes sur la même convention. **Renommage d'affichage uniquement** - aucun identifiant de code touché (classes, namespace, méthodes, tables, clé de domaine gettext).
  - Libellés de type (`Accessory::getTypeName()`, `Template::getTypeName()`, recherche « Type d'attribution » sur `Assetsign`/`Template`/`NotificationTargetAssetsign`), texte semé à l'installation d'un gabarit par défaut.
  - Message d'erreur (matériel sans utilisateur assigné), description des 2 CronTask et des 2 commandes CLI équivalentes, message de relance impossible sur une fiche déjà signée/expirée.
  - Nom de l'événement de notification « Nouvelle attribution de matériel » (Administration > Notifications) et libellé du tag `##assetsign.type##`.
  - Libellé de type et en-têtes du PDF de la fiche d'Attribution (`Workflow\HandoverType`) - `getCanonicalLabel()` reste volontairement non traduit (utilisé comme nom de Document GLPI, indépendant de la langue de qui a déclenché l'action, cf. le commentaire de `Assetsign::getCanonicalTypeLabel()`), mais suit la même convention de mot.
  - Titre de la page de signature, textes d'aide de la page de Configuration (x4 : durée de validité, champ Observations, fiche de maintenance, rétention Passeport matériel), message de création automatique sur la fiche utilisateur, message « aucune attribution » sur l'onglet matériel.
  - `locales/*.po` (5 langues) + `assetsign.pot`, recompilés en `.mo` - plusieurs de ces chaînes n'avaient en réalité **jamais été traduites dans aucune langue** (msgid orphelins d'une étape de nommage encore plus ancienne, « assetsign » au lieu de « remise » ou « attribution » : dette antérieure à ce correctif, qui faisait retomber silencieusement l'affichage sur le texte français brut dans les 4 langues non françaises), corrigé au passage en réutilisant le mot « Attribution » déjà établi par langue (`Attribution`/`Attributions` en anglais et français, `Zuweisung`/`Zuweisungen` en allemand, `Atribución`/`Atribuciones` en espagnol, `Attribuzione`/`Attribuzioni` en italien). Une entrée orpheline déjà identifiée et volontairement laissée par la v2.2.1 (l'ancien message mentionnant l'onglet « Assetsigns ») n'a pas été retouchée : même raison, nettoyage séparé.
  - **Vérifié en conditions réelles** sur l'environnement Docker de test (GLPI 11.0.8), en français et en anglais : les 10 onglets de la page Configuration (Général/Attribution/Restitution/Don/Vente/Réforme/Compléments/Maintenance/Passeport matériel/Score de santé), un cycle complet attribution → signature → restitution → signature en tant que Technicien (profil non admin), création et signature d'une fiche de don et d'une fiche de vente, changement d'État déclenchant la réforme (`Infocom::decommission_date`) toujours fonctionnel après ce correctif, frise du Passeport matériel et onglet Passeport utilisateur affichant les bons libellés pour les 5 événements. Aucune erreur PHP/SQL dans les journaux GLPI pendant toute la session. Suite PHPUnit (175 tests), phpcs et phpstan au vert.

## [2.2.1] - 2026-08-19

### Changed

- **Renommage d'affichage « Assetsign » → « Attribution »** pour le type de fiche (remise/prêt de matériel) : le mot anglais « Assetsign » restait visible tel quel dans une interface par ailleurs en français (ex: l'onglet de la page Configuration, capture d'écran fournie par l'utilisateur : « Général | Assetsign | Restitution | Don | Vente | ... »), sans traduction française pour ce mot forgé. Choix retenu par l'utilisateur parmi trois options proposées (Assignation / Prêt / Attribution). **Renommage d'affichage uniquement** : aucun identifiant de code touché (classes, namespace `GlpiPlugin\Assetsign`, méthodes, tables, clé de domaine gettext `assetsign`) : indépendant du renommage de classe `Assetsign` → `Remise` en cours sur la branche `dev` (non fusionné, non impacté par ce changement).
  - Onglet de la page Configuration (`config_form.html.twig`), titre de fiche (`assetsign_form.html.twig`), libellé + compteur de l'onglet sur un matériel/utilisateur (`Assetsign::getTypeName()`/`getTabNameForItem()`), message d'erreur de la page de signature (« Attribution introuvable. »), les trois cartes de tableau de bord par statut (`hook.php` : en attente de signature / signées / expirées), texte d'aide de la Configuration (boutons Don/Vente, onglet Réforme, description du Passeport matériel), pied de page du PDF de remise (« Attribution #N »), confirmation de relance groupée, commentaires des deux tâches planifiées concernées (Setup > Actions automatiques).
  - Traductions mises à jour dans les 5 langues (`locales/*.po` + `.pot`, recompilées en `.mo` via `msgfmt`) : chaque langue traduit désormais proprement le concept d'« Attribution » (ex: `Attribution`/`Attributions` en anglais, `Atribución`/`Atribuciones` en espagnol, `Zuweisung`/`Zuweisungen` en allemand, `Attribuzione`/`Attribuzioni` en italien) plutôt que d'hériter du mot « Handover »/équivalent utilisé jusqu'ici pour ce même concept : les 5 langues convergent maintenant sur un seul mot cohérent.
  - **Le nom de marque du plugin lui-même, « Assetsign & signature » (et ses variantes, ex: `AssetSign : Signature électronique`, l'objet e-mail de test), est resté volontairement inchangé** : décision produit distincte, non demandée ici.
  - **Deux entrées de traduction déjà orphelines avant ce changement** (ancien message de création manuelle mentionnant `l'onglet "Assetsigns"`, remplacé depuis par un lien direct : cf. « Réalisé récemment (2026-08-05) » ci-dessous) laissées telles quelles : aucun code ne les produit plus, un nettoyage général des chaînes orphelines reste une tâche à part (déjà menée par le passé, cf. TROUBLESHOOTING.md).
  - Vérifié en conditions réelles sur l'environnement Docker de test (GLPI 11.0.8) : onglet de la page Configuration affichant bien « Attribution » à l'emplacement exact de la capture d'écran fournie, onglet d'un matériel affichant « Attributions » avec son compteur, aucune occurrence résiduelle du mot « Assetsign » dans le HTML rendu en dehors de « Assetsign & signature » (marque, volontairement conservée).

## [2.2.0] - 2026-08-19

### Added

- **Date de réforme automatique sur changement d'État** (cf. ROADMAP.md, issue #78) : nouveau groupe d'États configurable par entité (`Config::getReformeStates()`, onglet « Réforme » de la configuration), même mécanisme que les déclenchements Assetsign/Restitution/Don/Vente déjà existants. Quand le matériel passe dans l'un de ces États, le plugin écrit désormais automatiquement `Infocom::decommission_date` (champ natif GLPI, libellé « Réforme ») à la date du jour : la frise du Passeport matériel l'affichait déjà en lecture seule (`PassportEvent::getInfocomPseudoEvents()`), elle n'était simplement jamais renseignée sans saisie manuelle jusqu'ici. Effet de bord **pur** sur Infocom : aucune fiche Assetsign créée, aucun nouveau type d'événement Passeport (décision documentée dans le commentaire de l'utilisateur sur l'issue #78 : pas besoin de dupliquer une notion de « fiche » pour une simple date déjà native à GLPI). Une date de réforme déjà renseignée (saisie manuelle ou déclenchement précédent) n'est **jamais écrasée**. `Infocom::canApplyOn()` respecté (aucune écriture pour un itemtype retiré des types compatibles Infocom au niveau du cœur GLPI), Infocom créé s'il n'existait pas encore pour ce matériel. Un même État peut être configuré à la fois pour la réforme et un autre déclenchement (ex: Vente) : les deux mécanismes sont indépendants et se déclenchent tous les deux pour le même changement. Vérifié en conditions réelles sur l'environnement Docker de test : script contre le vrai noyau GLPI (vrai hook `item_update`, pas un appel direct à la logique de déclenchement) **et** flux HTTP complet (login réel, création d'un matériel et changement d'État via `front/computer.form.php` comme un vrai administrateur, confirmation en base et dans la frise du Passeport matériel via `ajax/common.tabs.php`) : les deux confirment l'écriture de la date du jour et la non-altération d'une date déjà saisie manuellement.

## [2.1.0] - 2026-08-17

### Added

- **Droits par défaut pour Admin et Technician** : une installation fraîche n'accordait de droits sur AssetSign qu'au profil Super-Admin : même Technician, qui traite les remises au quotidien, n'avait aucun accès tant qu'un Super-Admin n'allait pas les accorder manuellement. Admin et Technician reçoivent désormais automatiquement un droit d'usage courant (consulter/créer/modifier des remises et des fiches de maintenance, pas de suppression ni de configuration) à l'installation. Un profil déjà installé n'est jamais modifié rétroactivement : un admin qui personnalise ou révoque ce droit voit son choix conservé lors des futures mises à jour du plugin.
- **Habillage des notifications e-mail** : les 5 notifications du plugin (nouveau document, relance, signé, expiré, sur le point d'expirer) étaient en HTML brut sans mise en forme. Elles utilisent désormais un gabarit visuel sobre (bandeau, nom de l'entreprise si renseigné, pied de page), cohérent avec le soin déjà apporté aux fiches PDF. Sans logo (contrairement aux PDF) : les images encodées en data URI sont trop souvent bloquées par les clients de messagerie pour être fiables dans un e-mail.
- Documentation : nouvelle section « Accorder les droits aux profils qui en ont besoin » dans INSTALLATION.md.

### Fixed

- **Message trompeur après une signature réussie** : `Token::validate()` vérifiait l'invalidité générique du jeton avant de vérifier s'il avait déjà été utilisé avec succès : un bénéficiaire qui rechargeait la page de signature juste après avoir signé (ou dont la connexion coupait pendant que le traitement serveur se terminait) voyait « Ce lien de signature n'est plus valide » au lieu du message correct « Ce document a déjà été traité ». Ordre des vérifications corrigé.
- **Date de vente non formatée** sur la fiche PDF : affichée au format ISO brut (`2026-08-17`) au lieu du format français utilisé partout ailleurs sur le même document (`17/08/2026`).

## [2.0.2] - 2026-08-17

### Fixed

- **Nom du bénéficiaire/technicien vide sur les fiches PDF (remise, maintenance) et la page de
  signature** pour tout compte GLPI sans `firstname`/`realname` renseignés (cas des comptes de
  démonstration `glpi`/`normal`/`tech`/`post-only`, et de tout compte réel créé sans remplir ces
  champs optionnels) : 9 emplacements sur 12 utilisaient un simple
  `trim(firstname . ' ' . realname)` sans repli sur le login, produisant une chaîne vide au lieu du
  nom d'utilisateur. Corrigé en réutilisant partout `formatUserName()` (PHP) ou un repli explicite
  sur `user.name` (Twig) : le motif déjà utilisé correctement ailleurs dans la base de code
  (`Assetsign.php`, `Maintenance.php`, `NotificationTargetAssetsign.php`).
  - Découvert et confirmé sur un vrai document signé lors de la vérification exhaustive du plugin
    (fiche PDF affichait « Signataire : (normal@test.local) », nom manquant).
  - Fichiers concernés : `HandoverPdfBuilder.php`, `SignController.php`, `Maintenance.php`,
    `PassportEvent.php` (×2), `handover.html.twig`, `maintenance.html.twig`, `sign_page.html.twig`,
    `assetsign_form.html.twig`.

## [2.0.1] - 2026-08-16

### Fixed

- **Bug bloquant pour tout utilisateur sans droit `plugin_assetsign_assetsign`/`plugin_assetsign_maintenance`** :
  `Assetsign::getMenuContent()` et `Maintenance::getMenuContent()` déclarent un type de retour `: array`
  mais renvoyaient tel quel le résultat de `parent::getMenuContent()`, qui peut légitimement valoir
  `false` (aucun menu à afficher pour cet utilisateur). Conséquence : `TypeError` non rattrapée dès le
  rendu du menu (`Html::generateMenuSession()`), qui plantait **toute page GLPI** pour n'importe quel
  compte sans ces droits : y compris juste après la connexion. Corrigé en retournant `[]` au lieu de
  `$menu` dans ce cas (équivalent falsy côté appelant, mais conforme au type déclaré).
  - Découvert lors d'un test de bout en bout avec un compte non-admin (profil « normal ») dans le
    cadre de la vérification exhaustive post-renommage `assetsign` - non couvert par la suite
    PHPUnit existante (exécutée jusque-là uniquement avec un compte Super-Admin) ni par le premier
    cycle Playwright de la v2.0.0.
  - Suite complète re-vérifiée après correctif : 170 tests / 378 assertions vertes, aucune régression.

## [2.0.0] - 2026-08-16

### Changed

- **BREAKING** : renommage complet de la clé technique du plugin, `remise` → `assetsign`, pour une
  diffusion à un public international ("remise" n'a aucun sens hors français, et peut même se
  confondre avec "réduction"). Casse toute installation existante : aucune migration fournie
  (décision explicite : aucune installation connue en dehors de l'instance de test de ce dépôt).
  Réinstallation propre requise : désinstaller `remise`, installer `assetsign`.
  - Namespace PHP `GlpiPlugin\Remise` → `GlpiPlugin\Assetsign`, classe cœur `Remise` →
    `Assetsign`, et toutes les classes qui en dérivaient (`RemiseAccessory` →
    `AssetsignAccessory`, `NotificationTargetRemise` → `NotificationTargetAssetsign`,
    `RemiseFormController` → `AssetsignFormController`).
  - 15 tables `glpi_plugin_remise_*` → `glpi_plugin_assetsign_*`.
  - 4 droits de profil (`plugin_remise_*` → `plugin_assetsign_*`), tâches CronTask
    (`remiseReminders`/`remiseExpire`/`remiseExpiryWarning`/`remiseCleanupTokens` →
    équivalents `assetsign*`), commandes console (`plugins:remise:*` → `plugins:assetsign:*`).
  - Manifeste marketplace `remise.xml` → `assetsign.xml`, dépôt GitHub et paquet Composer
    `remise-glpi` → `assetsign-glpi`.
  - Vocabulaire métier français (remise/restitution/don/vente comme types de fiche, distincts les
    uns des autres) délibérément **non traduit** - seule la clé/marque du plugin change, pas les
    mots français ordinaires qui décrivent chaque workflow.
  - Vérifié en conditions réelles avant publication : installation et activation propres sur une
    instance GLPI 11 fraîche (zéro erreur PHP), suite complète (170 tests, 378 assertions) verte,
    cycle réel affectation → détection → génération PDF → onglets Assetsigns/Passeport matériel
    confirmé de bout en bout via Playwright.

## [1.23.0] - 2026-08-12

### Fixed

- CI : le job `semgrep` tolérait silencieusement tout échec (`continue-on-error: true`), alors
  qu'il fait partie des status checks requis sur `main` depuis la veille (v1.22.0) : dans les
  faits, ce statut "requis" ne bloquait rien de réel. Retiré, et les deux findings jusque-là
  masqués par cette tolérance corrigés pour de vrai : le script d'installation Trivy (`curl | sh`)
  remplacé par un téléchargement direct du binaire + vérification de checksum SHA256 officiel ; un
  faux positif d'instanciation dynamique dans `front/assign_user_asset.php` (même garde-fou déjà
  utilisé ailleurs dans le code) supprimé explicitement via un commentaire `// nosemgrep: ...`
  justifié, plutôt que masqué globalement.

### Added

- CI : couverture de code réelle sur la suite PHPUnit (`pcov`, résumé affiché dans les logs de la
  CI via `--coverage-text` - pas d'upload externe, aucun compte Codecov lié à ce dépôt). Nécessite
  `<source><include>` dans `phpunit.xml` (absent jusqu'ici, sans quoi PHPUnit échoue avec
  `failOnWarning="true"` plutôt que de simplement ignorer la couverture).

Suite du rapprochement CI/CD avec le plugin jumeau Configuration-glpi-auto (v1.22.0) : corrige
cette fois deux angles morts découverts en creusant plus loin : un check "requis" qui ne l'était
pas vraiment, et une couverture de tests jamais mesurée. Aucun changement de comportement du
plugin lui-même. Un test end-to-end du flux de signature (Playwright) a été évalué mais reporté :
le flux réel (authentification du bénéficiaire spécifique + jeton + rotation CSRF, cf.
`front/sign.php`) est plus complexe qu'un test de fumée ne peut couvrir correctement sans plus de
temps dédié.

## [1.22.0] - 2026-08-12

### Added

- CI : job `validation` (`.github/workflows/ci.yml`) qui vérifie que tous les fichiers JSON, YAML
  et XML du dépôt sont bien formés (`composer.json`, `.github/workflows/*.yml`,
  `docs/remise.xml`...), indépendamment du reste de la CI (ni PHP ni Docker/GLPI requis).
  Configuration yamllint dédiée (`.yamllint.yml`).
- CI : exécution nocturne planifiée (`schedule: cron`) de `ci.yml`, en plus des déclenchements sur
  push/PR : détecte une régression qui n'apparaîtrait qu'avec le temps (nouvelle image
  `glpi/glpi`, avisory de sécurité publié après coup sur une dépendance déjà mergée) sans attendre
  un prochain push.
- CI : annulation automatique des exécutions en cours de la même branche/PR dès qu'un nouveau push
  arrive (`concurrency`), pour ne pas empiler des runs Docker/GLPI concurrents.
- `.github/dependabot.yml` : labels automatiques (`dependencies`, `security`, `ci`) sur les PR
  Dependabot, pour un triage plus rapide.
- Ce fichier CHANGELOG.md.

Alignement de la CI/CD sur les pratiques déjà en place sur le plugin jumeau
[Configuration-glpi-auto](https://github.com/parime/Configuration-glpi-auto). Aucun changement de
comportement du plugin lui-même.

[Unreleased]: https://github.com/parime/remise-glpi/compare/v1.23.0...HEAD
[1.23.0]: https://github.com/parime/remise-glpi/releases/tag/v1.23.0
[1.22.0]: https://github.com/parime/remise-glpi/releases/tag/v1.22.0
