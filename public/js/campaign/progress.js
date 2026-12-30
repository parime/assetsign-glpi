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

// Issue #633 : la page de la campagne fait avancer les envois par petits lots et montre l'avancement.
// Fermée, elle laisse la suite à l'action automatique ; les deux peuvent tourner ensemble sans doublon.
(function () {
    'use strict';

    var card = document.getElementById('assetsign-campaign-progress');
    if (!card || !card.dataset.url) {
        return;
    }
    var token = card.dataset.token;
    var failures = 0;

    function show(progress) {
        progress.forEach(function (kind) {
            var row = card.querySelector('[data-kind="' + kind.kind + '"]');
            if (!row) {
                return;
            }
            row.querySelector('[data-done]').textContent = kind.done;
            row.querySelector('[role="progressbar"]').setAttribute('aria-valuenow', kind.percent);
            row.querySelector('.progress-bar').style.width = kind.percent + '%';
        });
    }

    function step() {
        var body = new URLSearchParams({ id: card.dataset.campaign, queue_step: '1', _glpi_csrf_token: token });
        fetch(card.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Glpi-Csrf-Token': token
            },
            body: body.toString()
        }).then(function (res) {
            if (!res.ok) {
                throw new Error(String(res.status));
            }
            return res.json();
        }).then(function (data) {
            failures = 0;
            show(data.progress);
            if (data.progress.some(function (kind) { return kind.remaining > 0; })) {
                window.setTimeout(step, 1000);
            } else {
                window.location.reload();
            }
        }).catch(function () {
            // Coupure passagère : quelques essais espacés, puis l'action automatique prend le relais.
            failures += 1;
            if (failures < 5) {
                window.setTimeout(step, 5000 * failures);
            }
        });
    }

    window.setTimeout(step, 500);
})();
