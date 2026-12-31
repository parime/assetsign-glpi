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

use GlpiPlugin\Assetsign\Compat\Http;

/**
 * Issue #347 : point de passage unique des appels HTTP sortants (Compat\Http). Schemas autres que
 * http(s) et adresses internes refuses avant tout appel reseau ; redirection jamais suivie et
 * en-tetes d'authentification GLPI jamais transmis, verifies contre un petit serveur local
 * (php -S) qui journalise chaque requete recue.
 */
final class HttpTest extends AssetsignTestCase
{
    /** @var resource|null */
   private $server = null;
   private string $workDir = '';

   protected function tearDown(): void {
      if (is_resource($this->server)) {
          proc_terminate($this->server);
          proc_close($this->server);
      }
      if ($this->workDir !== '' && is_dir($this->workDir)) {
         foreach (glob($this->workDir . '/*') ?: [] as $file) {
             unlink($file);
         }
          rmdir($this->workDir);
      }
       parent::tearDown();
   }

   public function testSchemeOtherThanHttpIsRefused(): void {
      foreach (['ftp://example.com/x', 'file:///etc/passwd', 'gopher://example.com/', 'javascript:alert(1)', 'dict://example.com:11211/', 'pas une adresse'] as $url) {
          $this->assertSame(Http::ERROR_SCHEME, Http::checkUrl($url, false, true), $url);
          $error = null;
          $this->assertNull(Http::request('GET', $url, [], $error), $url);
          $this->assertSame(Http::ERROR_SCHEME, $error, $url);
      }
       $this->assertNull(Http::checkUrl('https://93.184.215.14/', false, false));
       $this->assertNull(Http::checkUrl('http://8.8.8.8/', false, false)); // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
   }

   public function testInternalAddressIsRefused(): void {
       $internal = [
           'http://127.0.0.1/', 'http://127.1.2.3:8080/', 'https://10.0.0.5/hook', 'http://172.16.0.1/', // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
           'http://192.168.1.10/', 'http://169.254.169.254/latest/meta-data/', 'http://100.64.0.1/', // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
           'http://0.0.0.0/', 'http://224.0.0.1/', 'http://[::1]/', 'http://[fe80::1]/', 'http://[fd00::1]/', // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
           'http://[::ffff:127.0.0.1]/', 'http://[::ffff:169.254.169.254]/', 'http://localhost/', // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
           'http://LOCALHOST./', 'http://api.localhost/', 'http://nas.local/', // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
       ];
       foreach ($internal as $url) {
          $this->assertSame(Http::ERROR_INTERNAL, Http::checkUrl($url, false, false), $url);
       }
       // Ecritures numeriques de 127.0.0.1 : refusees comme adresse invalide.
       foreach (['http://2130706433/', 'http://0x7f.1/', 'http://017700000001/', 'http://127.1/'] as $url) { // NOSONAR : URL http volontaire, le test verifie que Http::checkUrl() la filtre (aucune requete)
          $this->assertNotNull(Http::checkUrl($url, false, false), $url);
       }
       // Autorisees explicitement par l'administrateur.
       $this->assertNull(Http::checkUrl('http://127.0.0.1/', false, true));
       $this->assertNull(Http::checkUrl('https://10.0.0.5/hook', false, true));

       // Par defaut (reglage absent), request() refuse sans rien envoyer.
       Http::setAllowPrivateNetworks(false);
       $this->assertFalse(Http::allowsPrivateNetworks());
       $error = null;
       $this->assertNull(Http::request('GET', 'http://169.254.169.254/latest/meta-data/', [], $error));
       $this->assertSame(Http::ERROR_INTERNAL, $error);
       $this->assertFalse(Http::postJson('http://127.0.0.1:9/hook', ['text' => 'x'], $error));
       $this->assertSame(Http::ERROR_INTERNAL, $error);

       Http::setAllowPrivateNetworks(true);
       $this->assertTrue(Http::allowsPrivateNetworks());
   }

   public function testIsInternalIp(): void {
      foreach (['127.0.0.1', '10.1.2.3', '192.168.0.1', '172.31.255.255', '169.254.169.254', '::1', 'fe80::1', 'fc00::1', '::ffff:10.0.0.1', 'ff02::1', 'nimportequoi'] as $ip) {
          $this->assertTrue(Http::isInternalIp($ip), $ip);
      }
      foreach (['8.8.8.8', '93.184.215.14', '2606:4700:4700::1111'] as $ip) {
          $this->assertFalse(Http::isInternalIp($ip), $ip);
      }
   }

   public function testGlpiServerSideAllowlistIsEnforced(): void {
      if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
          $this->markTestSkipped('GLPI 12 : liste GLPI_SERVERSIDE_URL_ALLOWLIST retiree du cœur.');
      }
       // Liste par defaut du cœur : protocole et hote controles, port et identifiants ignores
       // (adresse reconstruite sans eux), pour ne pas couper un webhook configure sur un port.
      foreach (['https://allowlist.example.test/x', 'https://allowlist.example.test:8443/x', 'https://compte@allowlist.example.test:8443/x?a=1'] as $url) {
          $this->assertTrue(Http::isAllowedByGlpi($url), $url);
          $this->assertNull(Http::checkUrl($url, false, false), $url);
      }
       $this->assertTrue(Http::isAllowedByGlpi('http://[2001:db8::1]:8080/hook'));
       $this->assertFalse(Http::isAllowedByGlpi('pas une adresse'));
       // Hote refuse par la liste par defaut (etiquette vide) : refus avant tout appel reseau, y compris
       // par request() et a l'enregistrement du webhook.
       $refused = 'https://exemple..test:8443/hook';
       $this->assertSame(Http::ERROR_ALLOWLIST, Http::checkUrl($refused, true, false));
       $error = null;
       $this->assertNull(Http::request('GET', $refused, [], $error));
       $this->assertSame(Http::ERROR_ALLOWLIST, $error);
       $this->assertSame(Http::ERROR_ALLOWLIST, \GlpiPlugin\Assetsign\Notification\ChatWebhook::validateUrl($refused));

       // Liste stricte fournie par l'administrateur : tout autre hote est refuse, avec ou sans port,
       // avant tout appel reseau (noms fictifs en .test, pas de DNS).
       $only = ['#^https://only\.example\.test/#'];
       $this->assertTrue(Http::isAllowedByGlpi('https://only.example.test/api', $only));
       $this->assertTrue(Http::isAllowedByGlpi('https://only.example.test:9443/api', $only));
      foreach (['https://other.example.test/api', 'https://other.example.test:9443/api', 'http://only.example.test/api'] as $url) {
          $this->assertFalse(Http::isAllowedByGlpi($url, $only), $url);
      }
   }

   public function testRedirectIsNotFollowedAndGlpiTokensAreNeverSent(): void {
       $port = $this->startServer();
       Http::setAllowPrivateNetworks(true);
       $glpi12 = class_exists(\Glpi\Toolbox\HttpClient::class);

       $error = null;
       $this->assertNull(Http::request('GET', "http://127.0.0.1:$port/redirect", [], $error));
      if ($glpi12 && !Http::glpiAllowsPrivateNetworks()) {
          // GLPI 12 : le cœur refuse aussi les reseaux prives tant que la constante ne cite pas le plugin.
          $this->assertSame(Http::ERROR_GLPI_CONTEXT, $error);
      } else {
          $this->assertStringStartsWith(Http::ERROR_REDIRECT, (string) $error);
          $this->assertSame(['/redirect'], array_column($this->requests(), 'uri'), 'La cible de la redirection n\'est jamais appelée.');

          $response = Http::request('GET', "http://127.0.0.1:$port/ok", ['headers' => [
              'Session-Token' => 'secret-session', 'App-Token' => 'secret-app', 'Cookie' => 'glpi=1', 'X-Test' => 'kept',
          ]], $error);
          $this->assertNotNull($response, (string) $error);
          $this->assertSame('ok', $response['body']);
          $requests = $this->requests();
          $last = end($requests);
          $headers = array_change_key_case((array) ($last['headers'] ?? []));
          $this->assertSame('kept', $headers['x-test'] ?? null);
          $this->assertArrayNotHasKey('session-token', $headers);
          $this->assertArrayNotHasKey('app-token', $headers);
          $this->assertArrayNotHasKey('cookie', $headers);
          $this->assertStringStartsWith('GLPI-assetsign/', (string) ($headers['user-agent'] ?? ''));
      }
       $this->assertNotContains('/target', array_column($this->requests(), 'uri'));
   }

   public function testMalformedOrUnresolvableHostIsRefusedBeforeAnyCall(): void {
      foreach (['http://exa!mple.com/', 'https://hôte.example/'] as $url) {
          $this->assertSame(Http::ERROR_HOST, Http::checkUrl($url, false, true), $url);
      }
       global $CFG_GLPI;
      if (empty($CFG_GLPI['proxy_name'])) {
          // Nom réservé (RFC 2606) : jamais résolu. Derrière un proxy, c'est lui qui résout.
          $this->assertSame(Http::ERROR_UNRESOLVED, Http::checkUrl('https://inexistant.invalid/hook', true, false));
      }
       $this->expectException(\RuntimeException::class);
       $this->expectExceptionMessage(Http::ERROR_SCHEME);
       Http::get('ftp://example.com/fichier');
   }

   public function testEachRefusalHasItsOwnMessageWhateverTheDetail(): void {
       $codes = [Http::ERROR_SCHEME, Http::ERROR_INTERNAL, Http::ERROR_GLPI_CONTEXT, Http::ERROR_REDIRECT, Http::ERROR_ALLOWLIST, Http::ERROR_HOST];
       $messages = array_map(static fn (string $code): string => Http::getErrorMessage($code), $codes);
       $this->assertSame($messages, array_values(array_unique($messages)), 'Un message distinct par refus.');
       $this->assertNotContains('', $messages);
       $this->assertSame(Http::getErrorMessage(Http::ERROR_REDIRECT), Http::getErrorMessage(Http::ERROR_REDIRECT . ': HTTP 302'));
       $this->assertStringContainsString(Http::CONTEXT, Http::getErrorMessage(Http::ERROR_GLPI_CONTEXT), 'Indique la valeur à ajouter à la constante.');
       $this->assertSame(Http::getErrorMessage(Http::ERROR_HOST), Http::getErrorMessage('code-inconnu'));
      if (!defined('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS')) {
          $this->assertFalse(Http::glpiAllowsPrivateNetworks());
      }
   }

   /**
    * Réponse d'erreur et serveur injoignable : request() ne renvoie rien et explique pourquoi ;
    * get() rend la réponse telle quelle, quel que soit son code ; postJson() envoie du JSON.
    */
   public function testErrorStatusUnreachableServerAndJsonPost(): void {
       $port = $this->startServer();
       Http::setAllowPrivateNetworks(true);

       $error = null;
      if (class_exists(\Glpi\Toolbox\HttpClient::class) && !Http::glpiAllowsPrivateNetworks()) {
          // GLPI 12 : le cœur refuse aussi les reseaux prives tant que la constante ne cite pas le plugin.
          $this->assertNull(Http::request('GET', "http://127.0.0.1:$port/erreur", [], $error));
          $this->assertSame(Http::ERROR_GLPI_CONTEXT, $error);
          $this->assertSame([], $this->requests(), 'Rien n\'est envoyé.');
          return;
      }

       $this->assertNull(Http::request('GET', "http://127.0.0.1:$port/erreur", [], $error));
       $this->assertSame(Http::ERROR_STATUS . ': HTTP 503', $error);

       $response = Http::get("http://127.0.0.1:$port/erreur");
       $this->assertSame(503, $response['status']);
       $this->assertSame('indisponible', $response['body']);

       $this->assertTrue(Http::postJson("http://127.0.0.1:$port/hook", ['text' => 'Avis fictif'], $error), (string) $error);
       $requests = $this->requests();
       $last = end($requests);
       $this->assertSame('/hook', $last['uri']);
       $this->assertStringContainsString('application/json', (string) (array_change_key_case((array) $last['headers'])['content-type'] ?? ''));

       // Port fermé : échec réseau rapporté, jamais d'exception.
       $socket = stream_socket_server('tcp://127.0.0.1:0');
       $closed = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
       fclose($socket);
       $this->assertNull(Http::request('GET', "http://127.0.0.1:$closed/", [], $error));
       $this->assertStringStartsWith(Http::ERROR_TRANSPORT . ': ', (string) $error);
       $key = 'cle-' . 'fictive';
       $this->assertFalse(Http::postJson("http://127.0.0.1:$closed/hook/$key", [], $error));
       $this->assertStringStartsWith(Http::ERROR_TRANSPORT . ': ', (string) $error);
       $this->assertStringNotContainsString($key, (string) $error);
   }

    /**
     * Petit serveur HTTP local : /redirect renvoie une redirection 302 vers /target, le reste
     * repond « ok ». Chaque requete est journalisee (chemin et en-tetes).
     */
   private function startServer(): int {
       global $CFG_GLPI;
      if (!function_exists('proc_open') || !empty($CFG_GLPI['proxy_name'])) {
          $this->markTestSkipped('proc_open indisponible ou proxy configuré.');
      }
       $this->workDir = sys_get_temp_dir() . '/assetsign-http-' . bin2hex(random_bytes(4));
       mkdir($this->workDir);
       $socket = stream_socket_server('tcp://127.0.0.1:0');
      if ($socket === false) {
          $this->markTestSkipped('Aucun port local libre.');
      }
       $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
       fclose($socket);

       file_put_contents($this->workDir . '/router.php', <<<'PHP'
<?php
$log = __DIR__ . '/requests.log';
file_put_contents($log, json_encode(['uri' => $_SERVER['REQUEST_URI'], 'headers' => getallheaders()]) . "\n", FILE_APPEND);
if ($_SERVER['REQUEST_URI'] === '/erreur') {
    http_response_code(503);
    echo 'indisponible';
    return true;
}
if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/target', true, 302);
    return true;
}
echo 'ok';
return true;
PHP);
       $this->server = proc_open(
           [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->workDir . '/router.php'],
           [0 => ['pipe', 'r'], 1 => ['file', $this->workDir . '/out.log', 'a'], 2 => ['file', $this->workDir . '/out.log', 'a']],
           $pipes
       );
      for ($i = 0; $i < 50; $i++) {
          $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
         if ($probe !== false) {
             fclose($probe);
             return $port;
         }
          usleep(100000);
      }
       $this->markTestSkipped('Le serveur PHP local n\'a pas démarré.');
   }

    /** @return list<array{uri: string, headers: array<string, string>}> */
   private function requests(): array {
       $file = $this->workDir . '/requests.log';
      if (!is_file($file)) {
          return [];
      }
       return array_values(array_map(
           static fn(string $line): array => json_decode($line, true),
           array_filter(explode("\n", (string) file_get_contents($file)))
       ));
   }
}
