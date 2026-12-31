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

// Signature sans compte GLPI (issue #553), page front/externalsign.php. Étape 1 : le code. Étape 2 : le
// document et le pavé de signature, confiés à sign.js comme sur la page des utilisateurs connectés.
// Le jeton du lien est lu après « # » dans l'adresse : il n'est envoyé que dans le corps des requêtes.
(function () {
    'use strict';

    var STORAGE_KEY = 'assetsign-external-access';
    var root = document.getElementById('external-sign');
    var config = JSON.parse(root.dataset.config);
    var i18n = config.i18n;
    var token = window.location.hash.slice(1);
    var formToken = config.form_token;
    var access = '';
    var codeStatus = document.getElementById('code-status');
    var codeInput = document.getElementById('code');
    var buttons = [document.getElementById('btn-verify'), document.getElementById('btn-request')];

    function send(fields) {
        var body = new URLSearchParams(fields);
        body.set('t', token);
        body.set('access', access);
        body.set('form_token', formToken);
        return fetch(window.location.pathname, {
            method: 'POST',
            credentials: 'same-origin',
            referrerPolicy: 'no-referrer',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (res) {
            formToken = res.headers.get('X-Assetsign-Form-Token') || formToken;
            return res;
        });
    }

    function sendJson(fields) {
        return send(fields).then(function (res) { return res.json(); });
    }

    // L'accès ouvert par le code survit au rechargement de cet onglet, pas à sa fermeture.
    function remember(value) {
        access = value;
        try {
            if (value) {
                window.sessionStorage.setItem(STORAGE_KEY, token + ' ' + value);
            } else {
                window.sessionStorage.removeItem(STORAGE_KEY);
            }
        } catch (e) { /* stockage refusé : un rechargement redemandera un code */ }
    }

    function recall() {
        try {
            var stored = (window.sessionStorage.getItem(STORAGE_KEY) || '').split(' ');
            return stored[0] === token ? stored[1] || '' : '';
        } catch (e) {
            return '';
        }
    }

    function setBusy(busy) {
        buttons.forEach(function (button) { button.disabled = busy; });
    }

    function loadScript(path, isModule) {
        return new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = config.root + '/plugins/assetsign/' + path + '?v=' + encodeURIComponent(config.version);
            if (isModule) {
                script.type = 'module';
            }
            script.onload = resolve;
            script.onerror = reject;
            document.body.appendChild(script);
        });
    }

    function showDocument(data) {
        return send({ action: 'pdf' }).then(function (res) {
            if (!res.ok) {
                throw new Error(String(res.status));
            }
            return res.blob();
        }).then(function (pdf) {
            document.getElementById('code-step').hidden = true;
            document.getElementById('document-step').hidden = false;
            document.getElementById('signer-name').textContent = data.signer;
            document.getElementById('sig-modes').hidden = !data.allow_typed;
            var pdfUrl = URL.createObjectURL(pdf);
            document.getElementById('pdf-container').dataset.pdfUrl = pdfUrl;
            document.getElementById('pdf-link').href = pdfUrl;
            document.getElementById('typed-help').hidden = !data.allow_typed;
            document.getElementById('document-title').focus();

            window.ASSETSIGN_ROOT_DOC = config.root;
            window.ASSETSIGN_PLUGIN_VERSION = config.version;
            window.ASSETSIGN_I18N = i18n;
            window.ASSETSIGN_NO_HOME = true;
            // sign.js envoie la signature par cette fonction : mêmes champs, plus l'accès et la case cochée.
            window.assetsignQueuedFetch = function (url, buildOptions) {
                var fields = Object.fromEntries(new URLSearchParams(buildOptions().body));
                fields.consent = document.getElementById('consent-checkbox').checked ? '1' : '0';
                return send(fields).then(function (res) {
                    if (res.ok) {
                        remember('');
                    }
                    return res;
                });
            };
            return loadScript('lib/sign/signature_pad.umd.min.js', false).then(function () {
                return loadScript('js/sign/sign.js', true);
            });
        });
    }

    function open() {
        return sendJson({ action: 'open' }).then(function (data) {
            if (!data.success) {
                remember('');
                throw new Error('refused');
            }
            return showDocument(data);
        });
    }

    document.getElementById('code-form').addEventListener('submit', function (event) {
        event.preventDefault();
        setBusy(true);
        codeStatus.textContent = i18n.sending;
        sendJson({ action: 'verify', code: codeInput.value }).then(function (data) {
            if (!data.success) {
                codeStatus.textContent = data.error;
                codeInput.setAttribute('aria-invalid', 'true');
                codeInput.setAttribute('aria-describedby', 'code-status code-hint');
                // Le bouton désactivé a perdu le focus : il revient sur le champ à corriger.
                codeInput.focus();
                codeInput.select();
                return null;
            }
            codeStatus.textContent = '';
            codeInput.removeAttribute('aria-invalid');
            codeInput.setAttribute('aria-describedby', 'code-hint');
            remember(data.access);
            return open();
        }).catch(function () {
            codeStatus.textContent = i18n.networkError;
        }).finally(function () { setBusy(false); });
    });

    document.getElementById('btn-request').addEventListener('click', function () {
        setBusy(true);
        codeStatus.textContent = i18n.sending;
        var requestButton = this;
        sendJson({ action: 'request_code' }).then(function (data) {
            codeStatus.textContent = data.success ? i18n.codeRequested : data.error;
        }).catch(function () {
            codeStatus.textContent = i18n.networkError;
        }).finally(function () {
            setBusy(false);
            requestButton.focus();
        });
    });

    window.addEventListener('hashchange', function () { window.location.reload(); });

    if (!token) {
        codeStatus.textContent = i18n.incomplete;
        setBusy(true);
        return;
    }
    access = recall();
    if (access) {
        open().catch(function () { access = ''; });
    }
})();
