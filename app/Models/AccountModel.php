<?php

namespace App\Models;

final class AccountModel
{
  public const MAX_LOGIN_FAILURES = 5;
  public const LOCK_MINUTES = 15;

  public function findById(int $id): ?array
  {
    return Db::one('SELECT * FROM contas WHERE id = ?', [$id]);
  }

  public function findByEmail(string $email): ?array
  {
    return Db::one('SELECT * FROM contas WHERE email = ?', [self::normalizeEmail($email)]);
  }

  public function create(array $data): array
  {
    $id = Db::insert(
      "INSERT INTO contas (nome, email, senha_hash, empresa, documento, telefone, tipo, plano_id)
       VALUES (?, ?, ?, ?, ?, ?, 'paga', (SELECT id FROM planos WHERE slug = 'inicial'))",
      [
        $data['name'],
        self::normalizeEmail($data['email']),
        password_hash($data['password'], PASSWORD_DEFAULT),
        $data['company'] ?? null,
        $data['document'] ?? null,
        $data['phone'] ?? null,
      ]
    );

    return $this->findById($id);
  }

  public function updateProfile(int $id, array $data): array
  {
    Db::run(
      'UPDATE contas SET nome = ?, empresa = ?, documento = ?, telefone = ? WHERE id = ?',
      [$data['name'], $data['company'] ?? null, $data['document'] ?? null, $data['phone'] ?? null, $id]
    );

    return $this->findById($id);
  }

  public function setPassword(int $id, string $password): void
  {
    Db::run('UPDATE contas SET senha_hash = ?, falhas_login = 0, bloqueado_ate = NULL WHERE id = ?', [
      password_hash($password, PASSWORD_DEFAULT),
      $id,
    ]);
  }

  public function registerLoginFailure(array $account): void
  {
    $failures = (int) $account['falhas_login'] + 1;
    $lockedUntil = $failures >= self::MAX_LOGIN_FAILURES
      ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60)
      : null;

    Db::run('UPDATE contas SET falhas_login = ?, bloqueado_ate = ? WHERE id = ?', [
      $lockedUntil ? 0 : $failures,
      $lockedUntil,
      $account['id'],
    ]);
  }

  public function clearLoginFailures(int $id): void
  {
    Db::run('UPDATE contas SET falhas_login = 0, bloqueado_ate = NULL WHERE id = ?', [$id]);
  }

  public static function normalizeEmail(string $email): string
  {
    return mb_strtolower(trim($email));
  }

  public static function present(array $account): array
  {
    return [
      'id' => (int) $account['id'],
      'name' => $account['nome'],
      'email' => $account['email'],
      'company' => $account['empresa'] ?? '',
      'document' => $account['documento'] ?? '',
      'phone' => $account['telefone'] ?? '',
      'account_type' => ($account['tipo'] ?? 'paga') === 'vitalicia' ? 'vitalicia' : 'paga',
      'billing_status' => \App\Services\Billing::effectiveStatus($account),
      'created_at' => self::iso($account['created_at']),
    ];
  }

  public static function iso(?string $datetime): ?string
  {
    return $datetime ? date(DATE_ATOM, strtotime($datetime)) : null;
  }
}
