<?php

namespace App\Auth;

/**
 * Quem está fazendo a requisição atual.
 *
 * - session: usuário logado no painel (token de sessão);
 * - api_key: integração do cliente (ms_test_ / ms_live_);
 * - admin:   ADMIN_API_TOKEN do .env, sem escopo de conta (uso interno);
 * - public:  sem credencial, permitido apenas com API_AUTH_MODE=optional.
 *
 * Quando há conta, Models de empresa e emissão filtram automaticamente pelos
 * registros dela. admin e public enxergam tudo, como antes das contas existirem.
 */
final class AuthContext
{
  public const SANDBOX = 'sandbox';
  public const PRODUCTION = 'production';

  private static ?array $account = null;
  private static ?array $apiKey = null;
  private static string $via = 'public';
  private static string $environment = self::SANDBOX;

  public static function set(string $via, ?array $account, string $environment, ?array $apiKey = null): void
  {
    self::$via = $via;
    self::$account = $account;
    self::$environment = $environment === self::PRODUCTION ? self::PRODUCTION : self::SANDBOX;
    self::$apiKey = $apiKey;
  }

  public static function reset(): void
  {
    self::set('public', null, self::SANDBOX);
  }

  public static function via(): string
  {
    return self::$via;
  }

  public static function account(): ?array
  {
    return self::$account;
  }

  public static function accountId(): ?int
  {
    return isset(self::$account['id']) ? (int) self::$account['id'] : null;
  }

  public static function apiKey(): ?array
  {
    return self::$apiKey;
  }

  public static function environment(): string
  {
    return self::$environment;
  }

  /** Restringe consultas à conta autenticada? */
  public static function isScoped(): bool
  {
    return self::accountId() !== null;
  }

  /**
   * Com chave de API, o prefixo define o ambiente da SEFAZ (tpAmb),
   * independentemente do ambiente padrão cadastrado na empresa.
   */
  public static function tpambOverride(): ?int
  {
    if (self::$via !== 'api_key') {
      return null;
    }

    return self::$environment === self::PRODUCTION ? 1 : 2;
  }

  public static function environmentFromTpamb($tpamb): string
  {
    return (int) $tpamb === 1 ? self::PRODUCTION : self::SANDBOX;
  }
}
