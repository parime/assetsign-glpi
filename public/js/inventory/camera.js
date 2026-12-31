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


// Lecture des étiquettes QR par la caméra, commune à l'inventaire physique en ligne (scan.js) et à la
// saisie hors ligne (offline/offline.js). Décodage local : BarcodeDetector du navigateur quand il existe,
// sinon jsQR (lib/scan/jsQR.js, servi par le plugin, aucun CDN).
(function () {
    'use strict';

    // options : start, stop, video, canvas (éléments), say(texte), onCode(code), onStop(),
    // messages { none, denied, ready }.
    window.assetsignQrCamera = function (options) {
        var video = options.video;
        var canvas = options.canvas;
        var stream = null;
        var timer = null;
        var detector = null;
        var recent = {};

        function found(code) {
            var now = Date.now();
            // Même étiquette vue à chaque image, un seul envoi toutes les 4 secondes.
            if (recent[code] && now - recent[code] < 4000) {
                return;
            }
            recent[code] = now;
            options.onCode(code);
        }

        function decode() {
            if (!video.videoWidth) {
                return;
            }
            if (detector) {
                detector.detect(video).then(function (codes) {
                    codes.forEach(function (c) { found(c.rawValue); });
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
                found(result.data);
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
            options.stop.classList.add('d-none');
            options.start.classList.remove('d-none');
            options.say('');
        }

        options.start.addEventListener('click', function () {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                options.say(options.messages.none);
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
                options.start.classList.add('d-none');
                options.stop.classList.remove('d-none');
                return video.play();
            }).then(function () {
                options.say(options.messages.ready);
                timer = setInterval(decode, 300);
            }).catch(function () {
                stop();
                options.say(options.messages.denied);
            });
        });
        options.stop.addEventListener('click', function () {
            stop();
            if (options.onStop) {
                options.onStop();
            }
        });
        window.addEventListener('pagehide', stop);

        return { stop: stop };
    };
})();
