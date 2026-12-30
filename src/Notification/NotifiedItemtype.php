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

namespace GlpiPlugin\Assetsign\Notification;

/**
 * Issue #591 : type d'objet du plugin qui porte des notifications. GLPI affiche getTypeName() dans
 * Configuration > Notifications, hors de tout contexte : le nom y commence par « AssetSign - ». Les
 * pages du plugin, où le contexte est connu, affichent shortTypeName().
 */
trait NotifiedItemtype
{
   abstract public static function shortTypeName(int $nb = 0): string;

   public static function getTypeName($nb = 0): string {
       return PluginNotifications::label(static::shortTypeName((int) $nb));
   }
}
