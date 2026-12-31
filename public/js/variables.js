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
 * Issue #622 : bouton « Insérer une variable » (templates/_variables.html.twig). Dans un champ riche, il
 * s'ajoute à la barre de TinyMCE ; ailleurs, c'est une liste déroulante de Bootstrap. Les deux
 * s'utilisent au clavier.
 */
(function () {
    'use strict';

    if (window.assetsignVariablesReady) {
        return;
    }
    window.assetsignVariablesReady = true;

    /** Champ riche concerné par une configuration de TinyMCE, et sa liste de variables. */
    function variablesFor(config) {
        var field = config && config.selector ? document.querySelector(config.selector) : null;
        var holders = field && field.form ? field.form.querySelectorAll('[data-assetsign-variables]') : [];
        return Array.prototype.find.call(holders, function (holder) {
            return holder.dataset.for === field.name;
        });
    }

    function addButton(editor, label, variables) {
        editor.ui.registry.addMenuButton('assetsignvariables', {
            text: label,
            tooltip: label,
            fetch: function (callback) {
                callback(variables.map(function (variable) {
                    return {
                        type: 'menuitem',
                        text: variable.label + '  ' + variable.value,
                        onAction: function () {
                            editor.insertContent(editor.dom.encode(variable.value));
                            editor.dispatch('change');
                        }
                    };
                }));
            }
        });
    }

    function extend(config) {
        var holder = variablesFor(config);
        if (!holder || config.readonly || config.assetsignExtended) {
            return;
        }
        var setup = config.setup;
        config.assetsignExtended = true;
        // Présentation « en ligne » de GLPI : pas de barre, celle-ci ne porte alors que ce bouton.
        config.toolbar = 'assetsignvariables' + (config.toolbar ? ' | ' + config.toolbar : '');
        config.setup = function (editor) {
            if (setup) {
                setup.call(this, editor);
            }
            addButton(editor, holder.dataset.label, JSON.parse(holder.dataset.assetsignVariables));
        };
    }

    // TinyMCE lit sa barre d'outils dans la configuration donnée par GLPI à tinymce.init(), quand le document
    // est prêt. TinyMCE est chargé en fin de page : init() est complétée juste avant (phase de capture), pour
    // les seuls champs de cette page qui ont une liste de variables.
    function listen() {
        if (!window.tinymce || typeof window.tinymce.init !== 'function') {
            return;
        }
        var init = window.tinymce.init;
        window.tinymce.init = function (config) {
            extend(config);
            return init.call(window.tinymce, config);
        };
    }
    if (document.readyState === 'loading') {
        window.addEventListener('DOMContentLoaded', listen, true);
    } else {
        listen();
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-assetsign-insert]') : null;
        var field = button && button.form ? button.form.elements[button.dataset.for] : null;
        if (!field) {
            return;
        }
        field.focus();
        field.setRangeText(button.dataset.assetsignInsert, field.selectionStart, field.selectionEnd, 'end');
        field.dispatchEvent(new Event('input', { bubbles: true }));
    });
})();
