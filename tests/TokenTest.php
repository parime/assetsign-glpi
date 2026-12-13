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

use GlpiPlugin\Assetsign\Token;
use RuntimeException;

/**
 * Couvre le jeton de signature a usage unique : c'est le mecanisme qui protege
 * l'acces a une signature, jamais teste automatiquement jusqu'ici (verifie
 * uniquement a la main via des scripts Docker).
 */
class TokenTest extends AssetsignTestCase
{
    use ForcesEnglishLanguage;

    public function testCreateForAssetsignReturnsAUsableRawToken(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Token Create');
        $assetsign = $this->createBareAssetsign($entityId);

        $raw = Token::createForAssetsign($assetsign, 30);

        $this->assertNotEmpty($raw);
        $token = Token::validate($raw);
        $this->assertSame($assetsign->getID(), (int) $token->fields['plugin_assetsign_assetsigns_id']);
    }

    public function testValidateRejectsUnknownToken(): void
    {
        $this->expectException(RuntimeException::class);
        Token::validate('un-jeton-qui-n-existe-pas');
    }

    public function testValidateRejectsExpiredToken(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit Token Expired');
        $assetsign = $this->createBareAssetsign($entityId);
        $raw = Token::createForAssetsign($assetsign, 30);

        // Force l'expiration dans le passe (contourne validityDays pour le test).
        $DB->update('glpi_plugin_assetsign_tokens', ['date_expiration' => date('Y-m-d H:i:s', time() - 3600)], [
            'plugin_assetsign_assetsigns_id' => $assetsign->getID(),
        ]);

        $this->expectException(RuntimeException::class);
        Token::validate($raw);
    }

    public function testValidateRejectsAlreadyUsedToken(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Token Used');
        $assetsign = $this->createBareAssetsign($entityId);
        $raw = Token::createForAssetsign($assetsign, 30);

        $token = Token::validate($raw);
        $token->markUsed();

        $this->expectException(RuntimeException::class);
        Token::validate($raw);
    }

    public function testRegenerateInvalidatesPreviousToken(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Token Regenerate');
        $assetsign = $this->createBareAssetsign($entityId);

        $firstRaw = Token::createForAssetsign($assetsign, 30);
        $secondRaw = Token::regenerateForAssetsign($assetsign, 30);

        $this->assertNotSame($firstRaw, $secondRaw);

        $this->expectException(RuntimeException::class);
        Token::validate($firstRaw);
    }

    public function testInvalidateForAssetsignInvalidatesAllTokens(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Token Invalidate');
        $assetsign = $this->createBareAssetsign($entityId);
        $raw = Token::createForAssetsign($assetsign, 30);

        Token::invalidateForAssetsign($assetsign->getID());

        $this->expectException(RuntimeException::class);
        Token::validate($raw);
    }

    public function testTokenIsDisabledAfterTooManyAttempts(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Token MaxAttempts');
        $assetsign = $this->createBareAssetsign($entityId);
        $raw = Token::createForAssetsign($assetsign, 30);

        // MAX_ATTEMPTS vaut 20 (constante privee de Token) : 20 validations
        // reussissent, la 21e doit echouer et desactiver definitivement le jeton.
        // recordAttempt() (pas seulement validate()) : depuis la correction du
        // finding DoS du rapport de securite 2.6.0, l'incrementation est
        // separee de la validation pure pour ne compter que les acces
        // reellement autorises (cf. Token::recordAttempt()) - ce test simule
        // donc directement la sequence complete qu'un appelant legitime
        // (SignController) effectue.
        for ($i = 0; $i < 20; $i++) {
            Token::validate($raw)->recordAttempt();
        }

        try {
            Token::validate($raw)->recordAttempt();
            $this->fail('La 21e tentative aurait du etre rejetee (MAX_ATTEMPTS depasse).');
        } catch (RuntimeException $e) {
            // __() avec la meme chaine source que Token::recordAttempt() plutot que le
            // texte francais en dur : ce test doit rester valable quelle que soit
            // la langue de l'environnement d'execution (meme piege que deja
            // rencontre et corrige sur AssetsignTest.php - cf. TROUBLESHOOTING.md).
            $this->assertSame('Too many attempts, link disabled for security.', $e->getMessage());
        }

        // Le jeton est desormais desactive : meme un appel "propre" (dans la
        // limite du nombre de tentatives) doit continuer a echouer, avec le
        // message "plus valide" (jeton invalide) plutot que "trop de tentatives"
        // cette fois - deux chaines source distinctes, verifiees separement.
        try {
            Token::validate($raw);
            $this->fail('Le jeton desactive ne doit plus jamais etre accepte.');
        } catch (RuntimeException $e) {
            $this->assertSame('This signature link is no longer valid.', $e->getMessage());
        }
    }

    public function testValidateAloneNeverCountsTowardsMaxAttempts(): void
    {
        // Finding LOW "Token::validate() increments attempts before the
        // identity check" (rapport de securite 2.6.0) : recordAttempt() est
        // desormais un appel EXPLICITE et separe, precisement pour qu'un
        // simple appel a validate() (ex: chemins qui echouent avant
        // l'autorisation) ne compte plus dans la limite anti-abus. Ce test
        // verifie la propriete au niveau le plus bas, directement sur Token -
        // cf. SignControllerTest::testUnauthorizedAccessDoesNotCountTowardsTokenLockout()
        // pour la meme propriete verifiee via le vrai chemin d'appel
        // (SignController).
        $entityId = $this->createTestEntity(0, 'PHPUnit Token NoAutoIncrement');
        $assetsign = $this->createBareAssetsign($entityId);
        $raw = Token::createForAssetsign($assetsign, 30);

        // Largement au-dela de MAX_ATTEMPTS (20, constante privee de Token) :
        // sans le correctif, cette boucle aurait desactive le jeton bien
        // avant sa fin.
        for ($i = 0; $i < 50; $i++) {
            Token::validate($raw);
        }

        $token = Token::validate($raw);
        $this->assertSame(0, (int) $token->fields['attempts'], 'validate() seul ne doit jamais incrementer le compteur de tentatives.');
    }

    public function testGetExpiryForAssetsignReturnsLatestValidTokenExpiry(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Token Expiry');
        $assetsign = $this->createBareAssetsign($entityId);

        $this->assertNull(Token::getExpiryForAssetsign($assetsign->getID()), 'Aucun jeton cree : aucune expiration a renvoyer.');

        Token::createForAssetsign($assetsign, 15);
        $expiry = Token::getExpiryForAssetsign($assetsign->getID());

        $this->assertNotNull($expiry);
        $expectedDay = date('Y-m-d', time() + 15 * DAY_TIMESTAMP);
        $this->assertStringStartsWith($expectedDay, $expiry);
    }

    /**
     * Tâche de purge : seuls les jetons invalides de plus de CLEANUP_RETENTION_DAYS jours sont
     * supprimés ; un jeton encore valide, même ancien, et un jeton invalidé récemment restent.
     */
    public function testCleanupCronPurgesOnlyOldInvalidTokens(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit Token Purge');
        $assetsign = $this->createBareAssetsign($entityId);
        $old = date('Y-m-d H:i:s', strtotime('-' . (Token::CLEANUP_RETENTION_DAYS + 1) . ' days'));
        $ids = [];
        foreach (['ancien-invalide' => [0, $old], 'ancien-valide' => [1, $old], 'recent-invalide' => [0, date('Y-m-d H:i:s')]] as $label => [$valid, $created]) {
            Token::createForAssetsign($assetsign, 30);
            $ids[$label] = (int) $DB->request(['SELECT' => 'id', 'FROM' => Token::getTable(), 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'];
            $DB->update(Token::getTable(), ['is_valid' => $valid, 'date_creation' => $created], ['id' => $ids[$label]]);
        }

        $task = new \CronTask();
        $this->assertSame(1, Token::cronAssetsignCleanupTokens($task));

        $this->assertSame(0, countElementsInTable(Token::getTable(), ['id' => $ids['ancien-invalide']]));
        $this->assertSame(1, countElementsInTable(Token::getTable(), ['id' => $ids['ancien-valide']]));
        $this->assertSame(1, countElementsInTable(Token::getTable(), ['id' => $ids['recent-invalide']]));
        $this->assertArrayHasKey('description', Token::cronInfo('AssetsignCleanupTokens'));
    }
}
