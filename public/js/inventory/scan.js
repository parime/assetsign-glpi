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

// Issue #368 : scan des etiquettes QR par la camera du navigateur, pour une campagne
// d'inventaire physique. Decodage local : BarcodeDetector du navigateur quand il existe, sinon
// jsQR (lib/scan/jsQR.js, servi par le plugin, aucun CDN). Rien n'est envoye ailleurs qu'a
// front/physicalinventoryscan.php ; les textes viennent des attributs data-* (deja traduits).
(function () {
    'use strict';

    var root = document.getElementById('assetsign-inventory-scanner');
    if (!root) {
        return;
    }

    var startBtn = root.querySelector('[data-scan-start]');
    var stopBtn = root.querySelector('[data-scan-stop]');
    var video = root.querySelector('[data-scan-video]');
    var canvas = root.querySelector('[data-scan-canvas]');
    var status = root.querySelector('[data-scan-status]');
    var log = root.querySelector('[data-scan-log]');
    var manualForm = root.querySelector('[data-manual-form]');
    var manualInput = root.querySelector('[data-manual-code]');
    var locationSelect = root.querySelector('[data-scan-location]');
    var feedback = root.querySelector('[data-manual-feedback]');
    var token = root.dataset.token || '';
    var stream = null;
    var timer = null;
    var detector = null;
    var recent = {};
    // Issue #519 : file d'attente des codes. Une douchette tape le code puis Entree, parfois plus
    // vite que la reponse du serveur : chaque code est mis en file et envoye a son tour (le jeton
    // CSRF est renouvele a chaque reponse), sans rechargement de la page ni scan perdu.
    var queue = [];
    var sending = false;
    var reportTimer = null;
    var reportLoading = false;
    var reportAgain = false;

    // found... : statuts du rapport ; warning : deja scanne ou refuse ; error : envoi en echec.
    var colors = { found: 'success', moved: 'warning', missing: 'danger', extra: 'secondary', extra_duplicate: 'info', warning: 'warning', error: 'danger' };

    function say(text) {
        status.textContent = text;
    }

    function badgeFor(statusCode, text) {
        var badge = document.createElement('span');
        var color = colors[statusCode] || 'info';
        badge.className = 'badge me-2 bg-' + color + '-subtle text-' + color + '-emphasis';
        badge.textContent = text;
        return badge;
    }

    function addLog(message, statusCode) {
        var li = document.createElement('li');
        li.appendChild(badgeFor(statusCode, new Date().toLocaleTimeString()));
        li.appendChild(document.createTextNode(message));
        log.insertBefore(li, log.firstChild);
    }

    // Retour discret sous le champ de saisie : le dernier resultat, sans fenetre a fermer.
    function showFeedback(message, statusCode) {
        if (!feedback) {
            return;
        }
        feedback.textContent = '';
        feedback.appendChild(badgeFor(statusCode, new Date().toLocaleTimeString()));
        feedback.appendChild(document.createTextNode(message));
    }

    function focusManual() {
        if (manualInput && document.activeElement !== manualInput) {
            manualInput.focus();
        }
    }

    function refreshReport() {
        // Cherche a chaque fois : le rapport est plus bas dans la page que ce script.
        var report = document.getElementById('assetsign-inventory-report');
        if (!report) {
            return;
        }
        if (reportLoading) {
            reportAgain = true;
            return;
        }
        reportLoading = true;
        fetch(report.dataset.reportUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (res) {
                if (!res.ok) {
                    throw new Error(String(res.status));
                }
                return res.text();
            }).then(function (html) {
                var target = report.querySelector('[data-report-content]');
                if (target) {
                    target.innerHTML = html;
                    // js/inventory/report.js remet les filtres de colonnes en place.
                    report.dispatchEvent(new CustomEvent('assetsign:report-loaded'));
                }
            }).catch(function () {
                // Le rapport reste celui affiche : le bouton Actualiser le recharge.
            }).then(function () {
                reportLoading = false;
                if (reportAgain) {
                    reportAgain = false;
                    scheduleReport();
                }
            });
    }

    function scheduleReport() {
        if (reportTimer) {
            clearTimeout(reportTimer);
        }
        reportTimer = setTimeout(function () {
            reportTimer = null;
            if (sending || queue.length) {
                scheduleReport();
                return;
            }
            refreshReport();
        }, 600);
    }

    function pump() {
        if (sending || !queue.length) {
            return;
        }
        var entry = queue.shift();
        sending = true;
        var body = new URLSearchParams();
        body.set('id', root.dataset.campaign);
        body.set('code', entry.code);
        body.set('locations_id', entry.location);
        body.set('_glpi_csrf_token', token);
        fetch(root.dataset.scanUrl, {
            method: 'POST',
            credentials: 'same-origin',
            // GLPI 11/12 : une requete AJAX (X-Requested-With) est controlee par l'en-tete
            // X-Glpi-Csrf-Token, pas par le champ du formulaire (sinon 403, issue #519).
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Glpi-Csrf-Token': token
            },
            body: body.toString()
        }).then(function (res) {
            var fresh = res.headers.get('X-Assetsign-Csrf-Token');
            if (fresh) {
                token = fresh;
            }
            return res.json();
        }).then(function (data) {
            var message = String(data.message || '');
            var statusCode = data.success ? (data.status || '') : 'warning';
            addLog(message, statusCode);
            if (entry.manual) {
                showFeedback(message, statusCode);
            }
            if (navigator.vibrate && data.success) {
                navigator.vibrate(80);
            }
        }).catch(function () {
            var message = root.dataset.msgError + ' (' + entry.code + ')';
            addLog(message, 'error');
            showFeedback(message, 'error');
        }).then(function () {
            sending = false;
            scheduleReport();
            pump();
        });
    }

    function enqueue(code, manual) {
        // Lieu lu a la mise en file : le technicien peut changer de salle avant la reponse (issue #570).
        queue.push({ code: code, manual: manual, location: locationSelect ? locationSelect.value : '0' });
        pump();
    }

    function send(code) {
        var now = Date.now();
        // Camera : meme etiquette vue a chaque image, un seul envoi toutes les 4 secondes.
        if (recent[code] && now - recent[code] < 4000) {
            return;
        }
        recent[code] = now;
        enqueue(code, false);
    }

    if (manualForm && manualInput) {
        manualForm.addEventListener('submit', function (event) {
            // Sans JavaScript, le formulaire part normalement (rechargement, puis autofocus).
            event.preventDefault();
            var code = manualInput.value.trim();
            manualInput.value = '';
            focusManual();
            if (code !== '') {
                enqueue(code, true);
            }
        });
        // Champ vide : Entree ne doit pas afficher la bulle de validation du navigateur.
        manualInput.removeAttribute('required');
        focusManual();
    }

    function decode() {
        if (!video.videoWidth) {
            return;
        }
        if (detector) {
            detector.detect(video).then(function (codes) {
                codes.forEach(function (c) { send(c.rawValue); });
            }).catch(function () {});
            return;
        }
        if (typeof window.jsQR !== 'function') {
            return;
        }
        var scale = Math.min(1, 640 / video.videoWidth);
        canvas.width = Math.round(video.videoWidth * scale);
        canvas.height = Math.round(video.videoHeight * scale);
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        var image = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var result = window.jsQR(image.data, image.width, image.height, { inversionAttempts: 'dontInvert' });
        if (result && result.data) {
            send(result.data);
        }
    }

    function stop() {
        if (timer) {
            clearInterval(timer);
            timer = null;
        }
        if (stream) {
            stream.getTracks().forEach(function (t) { t.stop(); });
            stream = null;
        }
        video.classList.add('d-none');
        stopBtn.classList.add('d-none');
        startBtn.classList.remove('d-none');
        say('');
    }

    startBtn.addEventListener('click', function () {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            say(root.dataset.msgNoCamera);
            return;
        }
        if ('BarcodeDetector' in window) {
            try {
                detector = new window.BarcodeDetector({ formats: ['qr_code'] });
            } catch (e) {
                detector = null;
            }
        }
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then(function (s) {
            stream = s;
            video.srcObject = s;
            video.classList.remove('d-none');
            startBtn.classList.add('d-none');
            stopBtn.classList.remove('d-none');
            return video.play();
        }).then(function () {
            say(root.dataset.msgReady);
            timer = setInterval(decode, 300);
        }).catch(function () {
            stop();
            say(root.dataset.msgDenied);
        });
    });
    stopBtn.addEventListener('click', function () {
        stop();
        focusManual();
    });
    window.addEventListener('pagehide', stop);
})();
