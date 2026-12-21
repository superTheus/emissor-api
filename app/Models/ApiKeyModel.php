<?php

namespace App\Models;

use App\Auth\Tokens;

final class ApiKeyModel
{
  public const MAX_ACTIVE_PER_ENVIRONMENT = 10;

  public function list(int $accountId, string $environment): array
  {
    return Db::all(
      'SELECT * FROM api_chaves WHERE conta_id = ? AND ambiente = ? ORDER BY created_at DESC, id DESC',
      [$accountId, $environment]
    );
  }

  public function countActive(int $accountId, string $environment): int
  {
    return (int) Db::one(
      'SELECT COUNT(*) AS total FROM api_chaves
        WHERE conta_id = ? AND ambiente = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)',
      [$accountId, $environment, Db::now()]
    )['total'];
  }

  /** @return array{0: array, 1: string} registro e chave completa */
  public function create(int $accountId, string $environment, string $name, ?string $expiresAt): array
  {
    $secret = Tokens::newApiKey($environment);
    $id = Db::insert(
      'INSERT INTO api_chaves (conta_id, ambiente, nome, prefixo, ultimos4, hash, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
      [
        $accountId,
        $environment,
        $name,
        Tokens::KEY_PREFIXES[$environment],
        substr($secret, -4),
        Tokens::hash($secret),
        $expiresAt,
      ]
    );

    return [Db::one('SELECT * FROM api_chaves WHERE id = ?', [$id]), $secret];
  }

  public function revoke(int $accountId, int $id): ?array
  {
    Db::run('UPDATE api_chaves SET revoked_at = COALESCE(revoked_at, ?) WHERE id = ? AND conta_id = ?', [
      Db::now(),
      $id,
      $accountId,
    ]);

    return Db::one('SELECT * FROM api_chaves WHERE id = ? AND conta_id = ?', [$id, $accountId]);
  }

  /** Chave ativa e a conta dona, ou null. */
  public function resolve(string $secret): ?array
  {
    $key = Db::one(
      'SELECT * FROM api_chaves WHERE hash = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)',
      [Tokens::hash($secret), Db::now()]
    );

    if (!$key) {
      return null;
    }

    if (!$key['last_used_at'] || strtotime($key['last_used_at']) < time() - 60) {
      Db::run('UPDATE api_chaves SET last_used_at = ? WHERE id = ?', [Db::now(), $key['id']]);
    }

    return $key;
  }

  public static function present(array $key): array
  {
    return [
      'id' => (int) $key['id'],
      'name' => $key['nome'],
      'env' => $key['ambiente'],
      'prefix' => $key['prefixo'],
      'last4' => $key['ultimos4'],
      'created_at' => AccountModel::iso($key['created_at']),
      'last_used_at' => AccountModel::iso($key['last_used_at']),
      'expires_at' => AccountModel::iso($key['expires_at']),
      'revoked_at' => AccountModel::iso($key['revoked_at']),
    ];
  }
}
