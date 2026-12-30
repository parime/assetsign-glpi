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

namespace GlpiPlugin\Assetsign\Api;

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ExternalSignature;
use GlpiPlugin\Assetsign\ExternalSignatureLogic;
use GlpiPlugin\Assetsign\Pdf\SignatureImageValidator;
use GlpiPlugin\Assetsign\Signature;

/**
 * Issue #553 : actions de la page publique front/externalsign.php, appelée SANS session GLPI.
 *
 * Rien ici ne lit ni n'ouvre de session : l'autorisation est, dans l'ordre, le jeton du lien, le code,
 * puis l'accès de 30 minutes ouvert par ce code dans ce navigateur. Tant que le code n'est pas
 * accepté, tous les refus sont identiques (REFUSED) et aucune donnée de la fiche n'est renvoyée.
 */
final class ExternalSignController
{
   /** Une image de signature d'écran pèse quelques dizaines de ko. */
   private const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
   private const MAX_IMAGE_SIDE = 6000;

   public function __construct(
      private readonly string $nonce,
      private readonly string $ip,
      private readonly string $userAgent = '',
   ) {
   }

   /**
    * @param array<string, mixed> $post
    * @return array{status: int, json: array<string, mixed>, file?: string}
    */
   public function handle(array $post): array {
      $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
      if (ExternalSignature::isIpBlocked($this->ip)) {
         return $text('action') === 'request_code' ? self::codeRequested() : self::refused();
      }

      return match ($text('action')) {
         'request_code' => $this->requestCode($text('t')),
         'verify'       => $this->verify($text('t'), $text('code')),
         'open'         => $this->open($text('t'), $text('access')),
         'pdf'          => $this->pdf($text('t'), $text('access')),
         'sign'         => $this->sign($text('t'), $text('access'), $text('signature'), $text('signature_method'), $text('consent') === '1'),
         default        => self::refused(),
      };
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private static function refused(): array {
      return ['status' => 403, 'json' => [
         'success' => false,
         'refused' => true,
         'error'   => __('Lien ou code non valable. Vérifiez le code, ou demandez un nouveau lien à votre interlocuteur.', 'assetsign'),
      ]];
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private static function codeRequested(): array {
      return ['status' => 200, 'json' => ['success' => true]];
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private static function invalid(string $message): array {
      return ['status' => 400, 'json' => ['success' => false, 'error' => $message]];
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private function requestCode(string $token): array {
      $link = ExternalSignature::findUsable($token);
      if ($link === null) {
         ExternalSignature::logUnknown($this->ip);
      } else {
         $link->sendCode($this->ip);
      }

      return self::codeRequested();
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private function verify(string $token, string $code): array {
      $link = ExternalSignature::findUsable($token);
      if ($link === null) {
         ExternalSignature::logUnknown($this->ip);

         return self::refused();
      }
      $access = $link->tryCode(ExternalSignatureLogic::normalizeCode($code), $this->nonce, $this->ip);

      return $access === '' ? self::refused() : ['status' => 200, 'json' => ['success' => true, 'access' => $access]];
   }

   private function opened(string $token, string $access): ?ExternalSignature {
      $link = ExternalSignature::findOpened($token, $access, $this->nonce);
      if ($link === null) {
         ExternalSignature::logUnknown($this->ip);
      }

      return $link;
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private function open(string $token, string $access): array {
      $link = $this->opened($token, $access);
      $sheet = $link?->getSheet();
      if ($link === null || $sheet === null) {
         return self::refused();
      }
      $sheet->markViewed();

      return ['status' => 200, 'json' => [
         'success'     => true,
         'signer'      => (string) $link->fields['signer_name'],
         'allow_typed' => $this->allowsTyped((int) $sheet->fields['entities_id']),
      ]];
   }

   private function allowsTyped(int $entitiesId): bool {
      return !empty(Config::getForEntity($entitiesId)->fields['allow_typed_signature']);
   }

   /** @return array{status: int, json: array<string, mixed>, file?: string} */
   private function pdf(string $token, string $access): array {
      $link = $this->opened($token, $access);
      $sheet = $link?->getSheet();
      $document = new \Document();
      if ($link === null || $sheet === null || !$document->getFromDB((int) $sheet->fields['document_id_unsigned'])) {
         return self::refused();
      }
      $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
      if (!is_file($path)) {
         return self::refused();
      }
      $link->rememberDocument($document->getID(), $this->ip);

      return ['status' => 200, 'json' => [], 'file' => $path];
   }

   /** @return array{status: int, json: array<string, mixed>} */
   private function sign(string $token, string $access, string $image, string $method, bool $consent): array {
      $link = $this->opened($token, $access);
      $sheet = $link?->getSheet();
      if ($link === null || $sheet === null) {
         return self::refused();
      }
      if ((int) $link->fields['documents_id'] !== (int) $sheet->fields['document_id_unsigned']) {
         return self::invalid(__('Le document a changé depuis son affichage : rechargez la page et relisez-le avant de signer.', 'assetsign'));
      }
      if (!$consent) {
         return self::invalid(__('Cochez la case d\'acceptation avant de signer.', 'assetsign'));
      }
      $method = $method === Signature::METHOD_TYPED ? Signature::METHOD_TYPED : Signature::METHOD_DRAWN;
      if ($method === Signature::METHOD_TYPED && !$this->allowsTyped((int) $sheet->fields['entities_id'])) {
         return self::invalid(__('La signature en tapant son nom n\'est pas autorisée pour cette fiche.', 'assetsign'));
      }
      try {
         self::assertReasonableImage($image);
         SignatureImageValidator::assertValid($image);
      } catch (\RuntimeException $e) {
         return self::invalid($e->getMessage());
      }

      if (!$link->claim()) {
         return self::refused();
      }
      try {
         $signer = ['email' => (string) $link->fields['signer_email']] + ExternalSignature::signerOf($sheet)['identity'];
         (new SignController())->submitExternal($sheet, $image, [
            'ip'               => $this->ip,
            'user_agent'       => mb_substr($this->userAgent, 0, 512),
            'signature_method' => $method,
            'identity_check'   => $link->fields['code_channel'] === ExternalSignature::CHANNEL_EMAIL
               ? Signature::IDENTITY_CODE_EMAIL
               : Signature::IDENTITY_CODE_TEAM,
         ], $signer);
      } catch (\Throwable $e) {
         // Détail technique pour l'équipe seulement : cette page est publique.
         \Toolbox::logInFile('assetsign', sprintf("Signature sans compte de la fiche #%d : %s\n", $sheet->getID(), $e->getMessage()), true);
         $link->release();

         return self::invalid(__('La signature n\'a pas pu être enregistrée. Réessayez, ou prévenez votre interlocuteur.', 'assetsign'));
      }
      $link->close(ExternalSignature::STATUS_SIGNED, ExternalSignature::EVENT_SIGNED, $this->ip);
      $sheet->logMessage(sprintf(__('Signé à distance sans compte GLPI par %s', 'assetsign'), $link->fields['signer_name']));

      return ['status' => 200, 'json' => ['success' => true]];
   }

   /** Taille du fichier et de l'image lues avant tout décodage complet. */
   private static function assertReasonableImage(string $image): void {
      $prefix = 'data:image/png;base64,';
      $binary = str_starts_with($image, $prefix) && strlen($image) <= self::MAX_IMAGE_BYTES
         ? base64_decode(substr($image, strlen($prefix)), true)
         : false;
      $size = is_string($binary) && $binary !== '' ? @getimagesizefromstring($binary) : false;
      if ($size === false || $size[2] !== IMAGETYPE_PNG || max($size[0], $size[1]) > self::MAX_IMAGE_SIDE) {
         throw new \RuntimeException(__('Format de signature invalide.', 'assetsign'));
      }
   }
}
