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

namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\PassportEvent;

/**
 * Onglets « Passeport matériel » et « Passeport utilisateur » : proposés seulement avec le droit
 * de lecture, sur un type géré ou un utilisateur, et si le passeport est activé pour l'entité ;
 * leur pastille compte les événements du matériel ou de la personne.
 */
class PassportEventTabTest extends AssetsignTestCase
{
    private function addEvent(string $itemtype, int $itemsId, int $entity, int $usersId = 0): void
    {
        global $DB;

        $DB->insert(PassportEvent::getTable(), [
            'itemtype'    => $itemtype,
            'items_id'    => $itemsId,
            'entities_id' => $entity,
            'event_type'  => PassportEvent::TYPE_ATTRIBUTION,
            'date'        => '2026-03-02 09:30:00',
            'users_id'    => $usersId,
        ]);
    }

    public function testItemAndUserTabsCountTheirOwnEvents(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit Passeport onglet');
        $computer = $this->createTestComputer($entity, 'PHPUnit PC Passeport onglet');
        $other = $this->createTestComputer($entity, 'PHPUnit PC Passeport autre');
        $userId = $this->createTestUser('Camille', 'Fictive', ['entities_id' => $entity]);
        $user = new \User();
        $user->getFromDB($userId);

        $this->addEvent('Computer', $computer->getID(), $entity, $userId);
        $this->addEvent('Computer', $other->getID(), $entity, $userId);
        $this->addEvent('Computer', $other->getID(), $entity);

        $tab = new PassportEvent();
        $this->assertSame(1, self::badgeCount($tab->getTabNameForItem($computer)));
        $this->assertSame(2, self::badgeCount($tab->getTabNameForItem($other)));
        $this->assertSame(2, self::badgeCount($tab->getTabNameForItem($user)), 'Événements où la personne est bénéficiaire.');
        $this->assertSame('', $tab->getTabNameForItem(new \Entity()), 'Pas d\'onglet sur un type non géré.');
    }

    public function testTabIsHiddenWhenThePassportIsDisabledForTheEntity(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit Passeport désactivé');
        Config::upsertForEntity($entity, ['enable_passport' => 0]);
        $computer = $this->createTestComputer($entity, 'PHPUnit PC Passeport désactivé');

        $this->assertSame('', (new PassportEvent())->getTabNameForItem($computer));
        $this->assertFalse(PassportEvent::displayTabContentForItem($computer));
    }

    public function testTabNeedsTheReadRight(): void
    {
        $entity = $this->createTestEntity(0, 'PHPUnit Passeport sans droit');
        $computer = $this->createTestComputer($entity, 'PHPUnit PC Passeport sans droit');

        $saved = $_SESSION['glpiactiveprofile'][PassportEvent::$rightname] ?? 0;
        $_SESSION['glpiactiveprofile'][PassportEvent::$rightname] = 0;
        try {
            $this->assertSame('', (new PassportEvent())->getTabNameForItem($computer));
            $this->assertFalse(PassportEvent::displayTabContentForItem($computer));
        } finally {
            $_SESSION['glpiactiveprofile'][PassportEvent::$rightname] = $saved;
        }
    }

    private static function badgeCount(string $tabName): int
    {
        preg_match('/data-testid="tab-count-badge">(\d+)</', $tabName, $matches);
        return isset($matches[1]) ? (int) $matches[1] : 0;
    }
}
