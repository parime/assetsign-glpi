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
 * Image refusée par SafeImage. Le code dit pourquoi : chaque écran a son propre message.
 */
final class SafeImageException extends \RuntimeException
{
   public const READ    = 1;
   public const EMPTY   = 2;
   public const SIZE    = 3;
   public const TYPE    = 4;
   public const CONTENT = 5;
   public const PIXELS  = 6;
   public const WRITE   = 7;

   public static function because(int $reason): self {
      return new self('Image refused (' . $reason . ').', $reason);
   }
}
