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
 * Aide derrière un bouton « ? » (templates/components/help.html.twig) : un clic, un toucher, Entrée ou Espace
 * ouvre ou ferme le texte ; Échap le ferme et rend le focus au bouton. Un seul écouteur pour la page, valable
 * aussi pour les onglets que GLPI charge ensuite.
 */
(function () {
    'use strict';

    if (window.assetsignHelpReady) {
        return;
    }
    window.assetsignHelpReady = true;

    const SELECTOR = '[data-assetsign-help]';

    function toggle(button, open) {
        const text = document.getElementById(button.getAttribute('aria-controls'));
        if (text) {
            text.hidden = !open;
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    document.addEventListener('click', function (event) {
        const button = event.target instanceof Element ? event.target.closest(SELECTOR) : null;
        if (button) {
            toggle(button, button.getAttribute('aria-expanded') !== 'true');
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' || !(event.target instanceof Element)) {
            return;
        }
        const text = event.target.closest('.assetsign-help-text');
        const button = text ? document.querySelector(SELECTOR + '[aria-controls="' + CSS.escape(text.id) + '"]') : event.target.closest(SELECTOR);
        if (button && button.getAttribute('aria-expanded') === 'true') {
            toggle(button, false);
            button.focus();
            // Dans une fenêtre de GLPI, Échap ne ferme que l'aide.
            event.stopPropagation();
        }
    }, true);
})();
