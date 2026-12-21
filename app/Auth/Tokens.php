<?php

namespace App\Auth;

final class Tokens
{
  /** Prefixo das chaves de API. A chave é da conta: o ambiente vem do cadastro da empresa. */
  public const KEY_PREFIX = 'ms_key_';

  /** Prefixos das chaves geradas quando a chave escolhia o ambiente. Continuam válidas. */
  private const LEGACY_KEY_PREFIXES = ['ms_test_', 'ms_live_'];

  private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

  public static function random(int $length = 40): string
  {
    $max = strlen(self::ALPHABET) - 1;
    $token = '';
    for ($i = 0; $i < $length; $i++) {
      $token .= self::ALPHABET[random_int(0, $max)];
    }

    return $token;
  }

  public static function hash(string $token): string
  {
    return hash('sha256', $token);
  }

  public static function isApiKey(string $token): bool
  {
    foreach ([self::KEY_PREFIX, ...self::LEGACY_KEY_PREFIXES] as $prefix) {
      if (str_starts_with($token, $prefix)) {
        return true;
      }
    }

    return false;
  }

  public static function newApiKey(): string
  {
    return self::KEY_PREFIX . self::random(40);
  }
}
