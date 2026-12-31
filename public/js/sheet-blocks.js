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

// Fiche : blocs repliés. Le bloc de la dernière action est rouvert par le serveur ; ici, la page
// se place dessus. Une adresse qui vise un bloc, ou un élément placé dedans, ouvre ce bloc.
(function () {
  'use strict';

  function reveal(element) {
    for (var block = element; block; block = block.parentElement) {
      if (block.tagName === 'DETAILS') {
        block.open = true;
      }
    }
    element.scrollIntoView({ block: 'start' });
  }

  function fromAddress() {
    var target = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
    if (target && target.closest('.assetsign-sheet-block')) {
      reveal(target);
      return true;
    }
    return false;
  }

  function start() {
    var reopened = document.querySelector('[data-assetsign-reopened]');
    if (!fromAddress() && reopened) {
      reveal(reopened);
    }
  }

  window.addEventListener('hashchange', fromAddress);
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
