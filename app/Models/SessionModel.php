<?php

namespace App\Models;

use App\Auth\Tokens;

final class SessionModel
{
  public const TTL_DAYS = 30;

  /** Cria uma sessão e devolve o token em texto puro (só existe nesta resposta). */
  public function create(int $accountId, ?string $ip, ?string $userAgent): string
  {
    $token = bin2hex(random_bytes(32));
    Db::insert(
      'INSERT INTO contas_sessoes (conta_id, token_hash, ip, user_agent, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
      [
        $accountId,
        Tokens::hash($token),
        $ip,
        $userAgent ? mb_substr($userAgent, 0, 255) : null,
        Db::now(),
        date('Y-m-d H:i:s', time() + self::TTL_DAYS * 86400),
      ]
    );

    return $token;
  }

  /** Conta dona de um token válido; renova o prazo da sessão (expiração deslizante). */
  public function accountForToken(string $token): ?array
  {
    $row = Db::one(
      'SELECT s.id AS sessao_id, s.last_used_at AS sessao_uso, c.*
         FROM contas_sessoes s
         JOIN contas c ON c.id = s.conta_id
        WHERE s.token_hash = ? AND s.expires_at > ?',
      [Tokens::hash($token), Db::now()]
    );

    if (!$row) {
      return null;
    }

    if (!$row['sessao_uso'] || strtotime($row['sessao_uso']) < time() - 300) {
      Db::run('UPDATE contas_sessoes SET last_used_at = ?, expires_at = ? WHERE id = ?', [
        Db::now(),
        date('Y-m-d H:i:s', time() + self::TTL_DAYS * 86400),
        $row['sessao_id'],
      ]);
    }

    unset($row['sessao_id'], $row['sessao_uso']);

    return $row;
  }

  public function delete(string $token): void
  {
    Db::run('DELETE FROM contas_sessoes WHERE token_hash = ?', [Tokens::hash($token)]);
  }

  public function deleteAllForAccount(int $accountId, ?string $exceptToken = null): void
  {
    if ($exceptToken === null) {
      Db::run('DELETE FROM contas_sessoes WHERE conta_id = ?', [$accountId]);
      return;
    }

    Db::run('DELETE FROM contas_sessoes WHERE conta_id = ? AND token_hash <> ?', [$accountId, Tokens::hash($exceptToken)]);
  }
}
