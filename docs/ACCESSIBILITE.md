# Accessibilité : constats de l'examen initial (issue #346)

[English version](ACCESSIBILITY.en.md)

Examen de décembre 2026, avec axe-core 4.10.3 dans Chromium (GLPI 11, thème par défaut et palette sombre
« midnight »), puis au clavier, à 640 et 320 px de large. Ce n'est pas un audit de conformité complet :
aucun lecteur d'écran réel ni appareil tactile n'a été essayé, et tous les formulaires n'ont pas été
parcourus au clavier.

## Plugin (critères WCAG 2.2)

| Écran | Critère | Constat | État |
|---|---|---|---|
| Page de signature (compte GLPI) | 3.1.1 | La page se déclarait en français quelle que soit la langue | Corrigé |
| Pages de signature | 1.3.1, 4.1.2 | Champ de remarque sans nom, champs du repère sans libellé, pas de zone principale | Corrigé |
| Pages de signature | 4.1.3, 3.3.1 | Messages, erreurs et écran final non annoncés ni reliés aux champs | Corrigé |
| Pages de signature | 1.1.1 | Document dessiné en image : un lien ouvre le fichier PDF | Atténué (PDF non balisé) |
| Pages de signature | 2.1.1 | Signature sans souris : « Taper mon nom », signalé sous la consigne | Corrigé si l'entité autorise le nom tapé |
| Pages de signature | 3.3.2 | Bouton de validation grisé sans explication | Corrigé |
| Pages de signature | 1.4.11, 2.5.8 | Bordures de champs peu visibles, case et listes trop petites | Corrigé |
| État des lieux visuel | 2.1.1, 2.4.3 | Repères posés, déplacés et décrits à la souris seulement | Corrigé |
| État des lieux visuel et PDF | 1.4.1 | Gravité donnée par la couleur seule | Corrigé (rond ou carré) |
| Fiches d'attribution et de maintenance, palette sombre | 1.4.3 | Légendes des vues illisibles | Corrigé |
| Listes et onglets | 1.3.1 | Colonnes d'actions sans en-tête, signature d'un mouvement donnée par une icône seule | Corrigé |
| Configuration, Pilotage du parc | 4.1.2 | Couleurs et seuils du score santé sans nom | Corrigé |
| Fiche, stock, échéances à 320 px | 1.4.10 | Débordement horizontal | Corrigé en grande partie |
| Conformité des dotations | 1.3.1 | Colonne sans en-tête | À corriger |
| Mes signatures à 320 px | 1.4.10 | Le bouton « Signer » demande de faire défiler le tableau | À améliorer |
| Aperçu et PDF | 1.1.1, 1.3.1 | PDF non balisé | Limite connue |

## GLPI lui-même (non contourné)

| Constat | Critère |
|---|---|
| Titre de niveau 1 absent des pages | 1.3.1 |
| Nom de l'élément et bandeau de statut peu contrastés en thème clair par défaut | 1.4.3 |
| Petits boutons de 22 px et cases des actions massives | 2.5.8 |
| Entité : liste déroulante qui déborde à 320 px | 1.4.10 |

## Contrôles automatiques

Le parcours des pages de la CI lance axe-core sur les écrans du plugin. Les pages de signature demandent un
lien : `tests/Unit/AccessibilityTemplatesTest.php` vérifie leurs repères principaux sans navigateur.
