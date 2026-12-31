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
 * Issue #668 : arrivée par « Localiser ». Amène le contour cherché à l'écran et l'annonce dans la zone d'état.
 */
(function () {
    'use strict';

    var label = document.querySelector('.assetsign-plan-label.is-target');
    var row = document.querySelector('[data-plan-target]');
    if (!label) {
        return;
    }
    var image = label.parentNode.querySelector('img');

    function reveal() {
        if (row) {
            row.scrollIntoView({ block: 'nearest' });
        }
        label.scrollIntoView({ block: 'center', inline: 'center' });
    }

    if (row) {
        document.querySelector('[data-plan-status]').textContent = row.dataset.planTarget;
    }
    reveal();
    // L'image a déjà sa place (width et height) ; un second passage corrige une mise en page tardive.
    if (!image.complete) {
        image.addEventListener('load', reveal, { once: true });
    }
})();
