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

namespace GlpiPlugin\Assetsign\Compat;

use GlpiPlugin\Assetsign\Config;

/**
 * Point de passage unique de TOUS les appels HTTP sortants du plugin (issues #335 et #347) :
 * webhooks de messagerie, verification de la derniere version publiee (get(), composant commun
 * PluginVersion, issue #396) et horodatage des PDF scelles (issue #375).
 *
 * - Client HTTP du cœur GLPI, donc son proxy : Glpi\Toolbox\HttpClient en GLPI 12,
 *   Toolbox::getGuzzleClient() en GLPI 11 (le premier n'existe pas en GLPI 11).
 * - Delai d'expiration total, en plus du delai de connexion du cœur.
 * - Redirections jamais suivies : une reponse 3xx est un echec (une redirection pourrait mener
 *   vers une adresse interne apres le controle, ou emmener le corps de la requete ailleurs).
 * - Schemas http et https seulement.
 * - Liste des adresses autorisees cote serveur de GLPI 11 (GLPI_SERVERSIDE_URL_ALLOWLIST,
 *   Toolbox::isUrlSafe()) respectee, comme pour les webhooks du cœur (protocole
 *   et hote ; le port n'est pas controle, pour ne pas couper les webhooks existants).
 * - Adresses internes refusees (boucle locale, reseaux prives, lien local dont les metadonnees
 *   cloud 169.254.169.254, adresses reservees) : le nom est resolu, chaque adresse obtenue est
 *   controlee, et la connexion est epinglee sur l'adresse controlee (pas de second DNS qui
 *   pourrait repondre autre chose). Un administrateur peut les autoriser dans la page de
 *   configuration du plugin (messagerie interne : Mattermost, Rocket.Chat...) ; en GLPI 12, le
 *   cœur exige EN PLUS que la classe Config::class figure dans la constante
 *   GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS (config/local_define.php).
 * - Aucun en-tete d'authentification GLPI (jeton de session, jeton d'application, cookie) n'est
 *   jamais transmis : ils sont retires s'ils sont fournis par erreur.
 */
final class Http
{
    /** Contexte passe au client du cœur GLPI 12 (proxy et reseaux prives par contexte). */
   public const CONTEXT = Config::class;

    /** Reglage global (table de configuration du cœur) : adresses internes autorisees. */
   public const CONFIG_CONTEXT = 'plugin:assetsign';
   public const CONFIG_ALLOW_PRIVATE = 'http_allow_private_networks';

   public const DEFAULT_TIMEOUT = 10;

   public const ERROR_SCHEME = 'scheme_not_allowed';
   public const ERROR_HOST = 'invalid_host';
   public const ERROR_INTERNAL = 'internal_address';
   public const ERROR_UNRESOLVED = 'unresolved_host';
   public const ERROR_GLPI_CONTEXT = 'glpi_private_network_context_required';
   public const ERROR_ALLOWLIST = 'glpi_url_allowlist';
   public const ERROR_REDIRECT = 'redirect_refused';
   public const ERROR_STATUS = 'http_status';
   public const ERROR_TRANSPORT = 'transport_error';

    /** En-tetes jamais envoyes hors de GLPI. */
   private const FORBIDDEN_HEADER_PATTERN = '/^(session-token|app-token|x-glpi-.*|cookie)$/i';

    /**
     * Les administrateurs ont-ils autorise les adresses internes (page de configuration) ?
     */
   public static function allowsPrivateNetworks(): bool {
       $values = \Config::getConfigurationValues(self::CONFIG_CONTEXT, [self::CONFIG_ALLOW_PRIVATE]);
       return !empty($values[self::CONFIG_ALLOW_PRIVATE]);
   }

   public static function setAllowPrivateNetworks(bool $allow): void {
       \Config::setConfigurationValues(self::CONFIG_CONTEXT, [self::CONFIG_ALLOW_PRIVATE => $allow ? 1 : 0]);
   }

    /**
     * Adresse IP interne (non routable sur Internet) : boucle locale, privee, lien local,
     * partagee (CGNAT), reservee, multicast, non specifiee ; IPv4 encapsulee dans IPv6 comprise.
     * Une chaine qui n'est pas une adresse IP est consideree comme interne (refus par defaut).
     */
   public static function isInternalIp(string $ip): bool {
       $ip = trim($ip, '[]');
      if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
          return true;
      }
       // ::ffff:127.0.0.1, ::127.0.0.1 : l'adresse IPv4 portee est celle qui compte.
      if (preg_match('/^::(ffff(:0{1,4})?:)?(\d{1,3}(\.\d{1,3}){3})$/i', $ip, $m) === 1) {
          return self::isInternalIp($m[3]);
      }
       $public = filter_var(
           $ip,
           FILTER_VALIDATE_IP,
           FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE
       );
      if ($public === false) {
          return true;
      }
       // Multicast (224.0.0.0/4, ff00::/8) : jamais une cible HTTP legitime.
      if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
          return ((int) explode('.', $ip)[0]) >= 224;
      }
       return stripos($ip, 'ff') === 0;
   }

    /**
     * Controle d'une adresse avant tout appel. Renvoie null si elle est acceptable, sinon le code
     * d'erreur (constantes ERROR_*). Avec $resolve, le nom d'hote est resolu et chaque adresse
     * obtenue controlee ; $resolvedIp recoit alors l'adresse sur laquelle epingler la connexion
     * (null pour une adresse IP litterale). Sans $resolve (enregistrement d'un reglage), seules
     * les adresses IP litterales et les noms locaux sont controles.
     *
     * @param bool|null $allowPrivate null : reglage de la page de configuration.
     */
   public static function checkUrl(string $url, bool $resolve = true, ?bool $allowPrivate = null, ?string &$resolvedIp = null): ?string {
       $resolvedIp = null;
       $parts = parse_url(trim($url));
      if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
          return self::ERROR_SCHEME;
      }
       $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
      if ($host === '' || preg_match('/[^a-z0-9.:_-]/', $host) === 1) {
          return self::ERROR_HOST;
      }
       $allowPrivate ??= self::allowsPrivateNetworks();

      if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
         if (!$allowPrivate && self::isInternalIp($host)) {
             return self::ERROR_INTERNAL;
         }
          return self::isAllowedByGlpi($url) ? null : self::ERROR_ALLOWLIST;
      }
       // Ecritures numeriques d'une adresse (2130706433, 0x7f.1, 017700000001) que la resolution
       // transformerait en adresse IP : refusees, une vraie adresse s'ecrit en notation pointee.
      if (preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+)){0,3}\.?$/i', $host) === 1) {
          return self::ERROR_HOST;
      }
      if (!$allowPrivate && preg_match('/(^|\.)(localhost|localdomain|local|internal|home\.arpa)\.?$/', $host) === 1) {
          return self::ERROR_INTERNAL;
      }
      if (!self::isAllowedByGlpi($url)) {
          return self::ERROR_ALLOWLIST;
      }
      if (!$resolve) {
          return null;
      }

       $ips = self::resolve($host);
      if ($ips === []) {
          // Derriere un proxy, c'est lui qui resout : le serveur GLPI peut ne pas connaitre le nom.
          return self::usesProxy() ? null : self::ERROR_UNRESOLVED;
      }
      if (!$allowPrivate) {
         foreach ($ips as $ip) {
            if (self::isInternalIp($ip)) {
                return self::ERROR_INTERNAL;
            }
         }
      }
       $resolvedIp = $ips[0];
       return null;
   }

    /**
     * Requete HTTP sortante. Renvoie le code et le corps de la reponse (code 2xx seulement), ou
     * null en cas d'echec, $error recevant alors « code : detail » (code = constante ERROR_*).
     *
     * @param array{headers?: array<string, string>, json?: array<mixed>, body?: string, timeout?: int} $options
     * @return array{status: int, body: string}|null
     */
   public static function request(string $method, string $url, array $options = [], ?string &$error = null): ?array {
       $response = self::perform($method, $url, $options, $error);
      if ($response === null) {
          return null;
      }
       $status = $response['status'];
      if ($status >= 300 && $status < 400) {
          $error = self::ERROR_REDIRECT . ': HTTP ' . $status;
          return null;
      }
      if ($status < 200 || $status >= 300) {
          $error = self::ERROR_STATUS . ': HTTP ' . $status;
          return null;
      }
       return ['status' => $status, 'body' => $response['body']];
   }

    /**
     * Issue #396 : requete GET dont la reponse est rendue telle quelle, quel que soit son code
     * (304, 403, 404... sont des reponses, pas des erreurs), avec ses en-tetes en minuscules
     * (ETag). Memes garanties que request() : adresse controlee, client du cœur (proxy),
     * redirection jamais suivie, delai total borne. Signature attendue par PluginVersion.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     * @throws \RuntimeException adresse refusee ou echec reseau (le message garde celui du client,
     *         « timed out » compris, pour distinguer un delai depasse)
     */
   public static function get(string $url, array $headers = [], int $timeout = self::DEFAULT_TIMEOUT): array {
       $error = null;
       $response = self::perform('GET', $url, ['headers' => $headers, 'timeout' => $timeout], $error);
      if ($response === null) {
          throw new \RuntimeException((string) $error);
      }
       return $response;
   }

    /**
     * Controle de l'adresse puis envoi, sans filtrage sur le code HTTP. Null en cas de refus ou
     * d'echec reseau, $error recevant alors « code : detail ».
     *
     * @param array{headers?: array<string, string>, json?: array<mixed>, body?: string, timeout?: int} $options
     * @return array{status: int, body: string, headers: array<string, string>}|null
     */
   private static function perform(string $method, string $url, array $options, ?string &$error): ?array {
       $error = null;
       $allowPrivate = self::allowsPrivateNetworks();
       $pinnedIp = null;
       $refusal = self::checkUrl($url, true, $allowPrivate, $pinnedIp);
      if ($refusal !== null) {
          $error = $refusal;
          return null;
      }

       $glpi12 = class_exists(\Glpi\Toolbox\HttpClient::class);
       $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
      if ($glpi12 && $allowPrivate && self::isInternalIp($pinnedIp ?? $host) && !self::glpiAllowsPrivateNetworks()) {
          $error = self::ERROR_GLPI_CONTEXT;
          return null;
      }

       $timeout = max(1, (int) ($options['timeout'] ?? self::DEFAULT_TIMEOUT));
       $headers = ['User-Agent' => 'GLPI-assetsign/' . (defined('PLUGIN_ASSETSIGN_VERSION') ? PLUGIN_ASSETSIGN_VERSION : 'dev')];
      foreach ($options['headers'] ?? [] as $name => $value) {
         if (preg_match(self::FORBIDDEN_HEADER_PATTERN, (string) $name) !== 1) {
             $headers[(string) $name] = (string) $value;
         }
      }
       // Epinglage sur l'adresse controlee (sans proxy : avec un proxy, c'est lui qui se connecte).
       $pin = $pinnedIp !== null && !self::usesProxy() ? $pinnedIp : null;

      try {
         if ($glpi12) {
             [$status, $body, $responseHeaders] = self::sendWithGlpi12($method, $url, $host, $pin, $headers, $timeout, $options);
         } else {
             [$status, $body, $responseHeaders] = self::sendWithGlpi11($method, $url, $host, $pin, $headers, $timeout, $options);
         }
      } catch (\Throwable $e) {
          $error = self::ERROR_TRANSPORT . ': ' . self::hostsOnly($e->getMessage());
          return null;
      }
       return ['status' => $status, 'body' => $body, 'headers' => $responseHeaders];
   }

    /**
     * Message d'une erreur reseau, chaque adresse ramenee a son protocole et a son hote.
     */
   public static function hostsOnly(string $message): string {
       return (string) preg_replace('~(https?://[^/?#\s"\'<>]+)[/?#][^\s"\'<>]*~i', '$1/...', $message);
   }

    /**
     * En-tetes d'une reponse : noms en minuscules, premiere valeur seulement.
     *
     * @param array<array-key, mixed> $headers
     * @return array<string, string>
     */
   private static function flattenHeaders(array $headers): array {
       $flat = [];
      foreach ($headers as $name => $values) {
          $flat[strtolower((string) $name)] = (string) (is_array($values) ? ($values[0] ?? '') : $values);
      }
       return $flat;
   }

    /**
     * Envoie un corps JSON en POST (issue #231, webhooks de messagerie). Vrai si le serveur a
     * repondu par un code 2xx ; sinon faux, $error decrivant la cause.
     *
     * @param array<string, mixed> $payload
     */
   public static function postJson(string $url, array $payload, ?string &$error = null): bool {
       return self::request('POST', $url, ['json' => $payload, 'timeout' => 5], $error) !== null;
   }

    /**
     * Texte lisible pour un code d'erreur (message a l'administrateur).
     */
   public static function getErrorMessage(string $code): string {
       $code = explode(':', $code, 2)[0];
       return match ($code) {
           self::ERROR_SCHEME       => __('Seules les adresses web (protocole http ou https) sont acceptées.', 'assetsign'),
           self::ERROR_INTERNAL     => __('Cette adresse vise le serveur lui-même ou un réseau interne. Un administrateur peut autoriser les adresses internes dans la configuration du plugin.', 'assetsign'),
           self::ERROR_GLPI_CONTEXT => sprintf(
               __('GLPI refuse les adresses internes pour ce plugin : ajoutez %s à la constante GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS (config/local_define.php).', 'assetsign'),
               self::CONTEXT
           ),
           self::ERROR_REDIRECT     => __('Le serveur a répondu par une redirection, qui n\'est jamais suivie : indiquez l\'adresse finale.', 'assetsign'),
           self::ERROR_ALLOWLIST    => __('GLPI refuse cette adresse : son protocole ou son hôte ne figure pas dans la liste des adresses autorisées côté serveur (constante GLPI_SERVERSIDE_URL_ALLOWLIST, config/local_define.php).', 'assetsign'),
           default                  => __('Adresse invalide.', 'assetsign'),
       };
   }

    /**
     * GLPI 12 : la classe du plugin figure-t-elle dans les contextes autorises a joindre un
     * reseau prive (constante du cœur) ?
     */
   public static function glpiAllowsPrivateNetworks(): bool {
       $contexts = defined('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS')
           ? constant('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS') : [];
       return is_array($contexts) && in_array(self::CONTEXT, $contexts, true);
   }

    /**
     * Liste des adresses autorisees cote serveur de GLPI 11 (constante GLPI_SERVERSIDE_URL_ALLOWLIST,
     * appliquee par le cœur aux webhooks, flux RSS et calendriers externes) : une adresse qu'elle
     * refuse n'est jamais appelee, EN PLUS du controle des adresses internes. Le controle porte sur
     * le protocole, l'hote, le chemin et la requete : l'adresse est reconstruite sans port ni
     * identifiants (la liste par defaut du cœur refuse tout port explicite, ce qui couperait les
     * webhooks deja configures sur un port) ; l'appel utilise toujours l'adresse complete. GLPI 12
     * a retire Toolbox::isUrlSafe() et la constante (remplacees par les contextes autorises a
     * joindre un reseau prive, appliques par Glpi\Toolbox\HttpClient) : rien a controler ici.
     *
     * @param list<string>|null $allowlist null : liste de GLPI (constante)
     */
   public static function isAllowedByGlpi(string $url, ?array $allowlist = null): bool {
       // @phpstan-ignore function.alreadyNarrowedType (toujours vrai en GLPI 11, faux en GLPI 12)
      if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
          return true;
      }
       $parts = parse_url(trim($url));
      if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
          return false;
      }
       $normalized = strtolower($parts['scheme']) . '://' . $parts['host']
           . ($parts['path'] ?? '')
           . (isset($parts['query']) ? '?' . $parts['query'] : '');
      if ($allowlist !== null) {
          return \Toolbox::isUrlSafe($normalized, $allowlist);
      }
       return \Toolbox::isUrlSafe($normalized);
   }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
   private static function sendWithGlpi12(string $method, string $url, string $host, ?string $pin, array $headers, int $timeout, array $options): array {
       $request = ['headers' => $headers, 'timeout' => $timeout, 'max_duration' => $timeout, 'max_redirects' => 0];
      if (isset($options['json'])) {
          $request['json'] = $options['json'];
      }
      if (isset($options['body'])) {
          $request['body'] = (string) $options['body'];
      }
      if ($pin !== null) {
          $request['resolve'] = [$host => $pin];
      }
      if (!class_exists(\Glpi\Toolbox\HttpClient::class)) {
          throw new \LogicException('Glpi\Toolbox\HttpClient is not available.');
      }
      try {
          $response = (new \Glpi\Toolbox\HttpClient(self::CONTEXT))->request(strtoupper($method), $url, $request);
      } catch (\Throwable $e) {
          // Le client du cœur leve une exception pour toute reponse 3xx, 4xx ou 5xx, qui porte la
          // reponse : on en garde le code, le corps et les en-tetes, traites ensuite comme pour
          // GLPI 11 (redirection refusee par request(), 304 et 403 lus par get()).
          $failed = method_exists($e, 'getResponse') ? $e->getResponse() : null;
         if (!is_object($failed) || !method_exists($failed, 'getStatusCode')) {
             throw $e;
         }
          $response = $failed;
      }
       return [
           (int) $response->getStatusCode(),
           (string) $response->getContent(false),
           self::flattenHeaders($response->getHeaders(false)),
       ];
   }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
   private static function sendWithGlpi11(string $method, string $url, string $host, ?string $pin, array $headers, int $timeout, array $options): array {
       $request = [
           'headers'         => $headers,
           'timeout'         => $timeout,
           'allow_redirects' => false,
           'http_errors'     => false,
       ];
       if (isset($options['json'])) {
          $request['json'] = $options['json'];
       }
       if (isset($options['body'])) {
          $request['body'] = (string) $options['body'];
       }
       if (defined('CURLOPT_PROTOCOLS')) {
          $request['curl'] = [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
          if ($pin !== null) {
             $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
             $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
             $request['curl'][CURLOPT_RESOLVE] = [sprintf('%s:%d:%s', $host, $port, str_contains($pin, ':') ? '[' . $pin . ']' : $pin)];
          }
       }
       $response = \Toolbox::getGuzzleClient(['timeout' => $timeout])->request(strtoupper($method), $url, $request);
       return [$response->getStatusCode(), (string) $response->getBody(), self::flattenHeaders($response->getHeaders())];
   }

    /** @return list<string> */
   private static function resolve(string $host): array {
       $ips = gethostbynamel($host) ?: [];
      if (function_exists('dns_get_record')) {
          $records = @dns_get_record($host, DNS_AAAA);
         if (is_array($records)) {
             $ips = array_merge($ips, array_column($records, 'ipv6'));
         }
      }
       return array_values(array_unique(array_map('strval', $ips)));
   }

   private static function usesProxy(): bool {
       global $CFG_GLPI;
       return !empty($CFG_GLPI['proxy_name']);
   }
}
