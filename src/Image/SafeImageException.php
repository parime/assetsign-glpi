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

namespace GlpiPlugin\Assetsign\Image;

/**
 * Image refusée par SafeImage. Le code (constantes de SafeImage) dit pourquoi : chaque écran a son propre message.
 */
final class SafeImageException extends \RuntimeException
{
   public static function noWebpMessage(): string {
      return __('Ce serveur ne sait pas lire le format WebP : utilisez un fichier PNG ou JPEG.', 'assetsign');
   }
}
