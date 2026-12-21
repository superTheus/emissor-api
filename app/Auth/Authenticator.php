<?php

namespace App\Auth;

use App\Http\HttpException;
use App\Models\AccountModel;
use App\Models\ApiKeyModel;
use App\Models\SessionModel;

/**
 * Lê o cabeçalho Authorization e preenche o AuthContext.
 *
 * Variáveis de ambiente:
 * - API_AUTH_MODE=required (padrão) exige credencial nas rotas fiscais e de empresa;
 *   API_AUTH_MODE=optional mantém o acesso sem credencial (transição de clientes legados).
 * - ADMIN_API_TOKEN: token interno com acesso a todas as empresas, inclusive as sem conta.
 */
final class Authenticator
{
  /** Rotas do painel: exige sessão de usuário. */
  public static function requireSession(): void
  {
    $token = self::bearerToken();
    if ($token === null || Tokens::isApiKey($token)) {
      throw new HttpException('Faça login para continuar.', 401);
    }

    $account = (new SessionModel())->accountForToken($token);
    if (!$account) {
      throw new HttpException('Sessão expirada. Entre novamente.', 401);
    }

    AuthContext::set('session', $account, self::requestedEnvironment());
  }

  /** Rotas internas (/admin): só o ADMIN_API_TOKEN. */
  public static function requireAdmin(): void
  {
    $admin = self::env('ADMIN_API_TOKEN');
    $token = self::bearerToken();
    if ($admin === '' || $token === null || !hash_equals($admin, $token)) {
      throw new HttpException('Acesso restrito à administração.', 401);
    }

    AuthContext::set('admin', null, AuthContext::SANDBOX);
  }

  /** Rotas da API: aceita chave de API, sessão do painel ou token administrativo. */
  public static function requireApiAccess(): void
  {
    $token = self::bearerToken();

    if ($token === null) {
      if (self::mode() === 'optional') {
        AuthContext::set('public', null, AuthContext::SANDBOX);
        return;
      }

      throw new HttpException('Chave de API ausente. Envie o cabeçalho Authorization: Bearer <sua chave>.', 401);
    }

    $admin = self::env('ADMIN_API_TOKEN');
    if ($admin !== '' && hash_equals($admin, $token)) {
      AuthContext::set('admin', null, self::requestedEnvironment());
      return;
    }

    if (Tokens::isApiKey($token)) {
      $key = (new ApiKeyModel())->resolve($token);
      if (!$key) {
        throw new HttpException('Chave de API inválida, revogada ou expirada.', 401);
      }

      $account = (new AccountModel())->findById((int) $key['conta_id']);
      // A chave vale para a conta inteira; o ambiente da emissão vem da empresa.
      AuthContext::set('api_key', $account, null, $key);
      return;
    }

    $account = (new SessionModel())->accountForToken($token);
    if (!$account) {
      throw new HttpException('Credencial inválida ou expirada.', 401);
    }

    AuthContext::set('session', $account, self::requestedEnvironment());
  }

  public static function bearerToken(): ?string
  {
    $header = $_SERVER['HTTP_AUTHORIZATION']
      ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
      ?? (function_exists('getallheaders') ? (array_change_key_case(getallheaders() ?: [])['authorization'] ?? null) : null);

    if (!is_string($header) || !preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches)) {
      return null;
    }

    return $matches[1];
  }

  private static function requestedEnvironment(): string
  {
    $value = strtolower((string) ($_SERVER['HTTP_X_ENVIRONMENT'] ?? ''));

    return $value === AuthContext::PRODUCTION ? AuthContext::PRODUCTION : AuthContext::SANDBOX;
  }

  private static function mode(): string
  {
    return strtolower(self::env('API_AUTH_MODE')) === 'optional' ? 'optional' : 'required';
  }

  private static function env(string $name): string
  {
    \App\Models\Connection::loadEnvironment();
    $value = $_ENV[$name] ?? getenv($name);

    return is_string($value) ? trim($value) : '';
  }
}
