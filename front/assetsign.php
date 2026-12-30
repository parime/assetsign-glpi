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

use GlpiPlugin\Assetsign\Assetsign;

Session::checkRight(Assetsign::$rightname, READ);

// L'absence de colonne locations_id sur glpi_plugin_assetsign_assetsigns masque deja
// le bouton "Afficher sur une carte" (CommonDBTM::maybeLocated() verifie juste
// sa presence), mais SQLProvider::buildSelect() honore quand meme le parametre
// as_map sans verifier cette capacite : un lien construit a la main, ou un
// critere de recherche deja bloque en session (ce qui s'est reellement produit
// chez un utilisateur), plante toujours la page en 500 (jointure
// glpi_locations jamais ajoutee). Neutralise ici, avant que Search::show() ne
// lise quoi que ce soit.
unset($_GET['as_map'], $_POST['as_map'], $_REQUEST['as_map']);

Html::header(Assetsign::shortTypeName(2), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Assetsign::class);
\GlpiPlugin\Assetsign\MenuSection::show(\GlpiPlugin\Assetsign\Assetsign::class);

// Issue #571 : sans filtre demandé, la liste s'ouvre sur les attributions en attente de signature.
$_GET = Assetsign::withDefaultFilter($_GET);

// Issue #282 : compteurs cliquables et nouvelle attribution, au-dessus de la liste.
Assetsign::showHome($_GET);

// Issue #373 : prêts de matériel réservé (rien tant que la fonction n'est pas activée).
\GlpiPlugin\Assetsign\ReservedLoan::showPanel();

Search::show(Assetsign::class);

Html::footer();
