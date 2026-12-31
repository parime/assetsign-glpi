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

namespace GlpiPlugin\Assetsign\Seal;

/**
 * Issue #375 : échec de scellement, d'horodatage ou de contrôle. Le message est un code stable (voir
 * SealMessages), jamais un texte venu d'OpenSSL ni d'un serveur : il peut être enregistré et affiché.
 */
final class SealException extends \RuntimeException
{
   public function __construct(public readonly string $reason, ?\Throwable $previous = null) {
      parent::__construct($reason, 0, $previous);
   }
}
