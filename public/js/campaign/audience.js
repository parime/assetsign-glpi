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

// Nouvelle campagne : combien de personnes seront invitées, recompté par GLPI à chaque choix du formulaire.
(function () {
    'use strict';

    var form = document.getElementById('assetsign-campaign-new');
    var place = form ? form.querySelector('[data-campaign-audience]') : null;
    if (!place) {
        return;
    }
    var timer = 0;
    var last = 0;

    function show(message, isEmpty) {
        place.textContent = message;
        place.classList.toggle('text-danger', isEmpty);
    }

    function count() {
        // Une réponse lente ne remplace jamais celle d'un choix plus récent.
        var turn = ++last;
        var body = new URLSearchParams(new FormData(form));
        body.delete('launch');
        body.set('count_people', '1');
        show(place.dataset.loading, false);
        fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Glpi-Csrf-Token': form.querySelector('[name="_glpi_csrf_token"]').value
            },
            body: body.toString()
        }).then(function (res) {
            if (!res.ok) {
                throw new Error(String(res.status));
            }
            return res.json();
        }).then(function (data) {
            if (turn === last) {
                show(data.message, data.is_empty);
            }
        }).catch(function () {
            if (turn === last) {
                show(place.dataset.failed, true);
            }
        });
    }

    // Les listes de GLPI (Select2) ne préviennent que jQuery.
    window.jQuery(form).on('change', function (event) {
        if (['name', 'date_deadline'].indexOf(event.target.name) === -1) {
            window.clearTimeout(timer);
            timer = window.setTimeout(count, 250);
        }
    });
    window.jQuery(count);
})();
