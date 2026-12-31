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


namespace GlpiPlugin\Assetsign;

/**
 * Blocs repliés de la fiche : après une action, le bloc concerné est rouvert au retour sur la
 * fiche. La personne voit ainsi le résultat, ou l'erreur, là où elle travaillait.
 */
class SheetBlocks
{
    private const SESSION_KEY = 'assetsign_opened_block';

    /** Action envoyée (nom du bouton) => bloc de la fiche. */
    private const ACTIONS = [
        'update_kit'             => 'kit',
        'add_condition_photos'   => 'photos',
        'delete_condition_photo' => 'photos',
        'submit_checklist'       => 'checklist',
        'add_supply'             => 'supplies',
        'remove_supply'          => 'supplies',
        'assign_supplies'        => 'supplies',
        'save_supply_return'     => 'supplies',
        'update_observations'    => 'observations',
        'update_loan'            => 'loan',
        'link_ticket'            => 'ticket',
        'update_handed_over'     => 'parties',
        'external_send'          => 'external',
        'external_code'          => 'external',
        'external_revoke'        => 'external',
        'attach_paper_scan'      => 'paper',
        'delegate_signature'     => 'delegation',
        'revoke_delegation'      => 'delegation',
    ];

    /**
     * Bloc où l'action a été faite, vide si elle vient d'une partie toujours visible.
     *
     * @param array<string, mixed> $input
     */
    public static function forAction(array $input): string {
        // Un même ajout de matériel se fait en haut de la fiche ou depuis le kit : le kit le précise.
        if (($input['sheet_block'] ?? '') === 'kit') {
            return 'kit';
        }

        return (string) (current(array_intersect_key(self::ACTIONS, $input)) ?: '');
    }

    /** @param array<string, mixed> $input */
    public static function remember(int $sheetId, array $input): void {
        $block = self::forAction($input);
        if ($block !== '') {
            $_SESSION[self::SESSION_KEY] = [$sheetId => $block];
        }
    }

    /** Bloc à rouvrir, une seule fois. */
    public static function pull(int $sheetId): string {
        $block = (string) ($_SESSION[self::SESSION_KEY][$sheetId] ?? '');
        unset($_SESSION[self::SESSION_KEY]);

        return $block;
    }
}
