<?php

namespace App\Auth;

final class Tokens
{
  public const KEY_PREFIXES = [
    AuthContext::SANDBOX => 'ms_test_',
    AuthContext::PRODUCTION => 'ms_live_',
  ];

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
    return self::environmentOfKey($token) !== null;
  }

  public static function environmentOfKey(string $token): ?string
  {
    foreach (self::KEY_PREFIXES as $environment => $prefix) {
      if (str_starts_with($token, $prefix)) {
        return $environment;
      }
    }

    return null;
  }

  public static function newApiKey(string $environment): string
  {
    return self::KEY_PREFIXES[$environment] . self::random(40);
  }
}
