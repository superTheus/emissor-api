<?php

namespace App\Models;

final class WebhookModel
{
  public const MAX_PER_ENVIRONMENT = 10;

  private const SELECT_WITH_STATS = "SELECT w.*,
              (SELECT COUNT(*) FROM webhook_entregas e WHERE e.webhook_id = w.id) AS total_entregas,
              (SELECT COUNT(*) FROM webhook_entregas e WHERE e.webhook_id = w.id
                  AND (e.status = 'failed' OR (e.status = 'pending' AND e.tentativas > 0))) AS total_falhas,
              (SELECT MAX(e.updated_at) FROM webhook_entregas e WHERE e.webhook_id = w.id AND e.tentativas > 0) AS ultima_entrega
         FROM webhooks w";

  public function list(int $accountId, string $environment): array
  {
    return Db::all(self::SELECT_WITH_STATS . ' WHERE w.conta_id = ? AND w.ambiente = ? ORDER BY w.id', [$accountId, $environment]);
  }

  public function findWithStats(int $accountId, int $id): ?array
  {
    return Db::one(self::SELECT_WITH_STATS . ' WHERE w.id = ? AND w.conta_id = ?', [$id, $accountId]);
  }

  public function find(int $accountId, int $id): ?array
  {
    return Db::one('SELECT * FROM webhooks WHERE id = ? AND conta_id = ?', [$id, $accountId]);
  }

  public function count(int $accountId, string $environment): int
  {
    return (int) Db::one('SELECT COUNT(*) AS total FROM webhooks WHERE conta_id = ? AND ambiente = ?', [$accountId, $environment])['total'];
  }

  public function create(int $accountId, string $environment, array $data): array
  {
    $id = Db::insert(
      'INSERT INTO webhooks (conta_id, ambiente, nome, url, email, eventos, ativo, tipo_envio, auth_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [
        $accountId, $environment, $data['nome'], $data['url'], $data['email'], json_encode($data['eventos']),
        $data['ativo'] ? 1 : 0, $data['tipo_envio'], $data['auth_token'],
      ]
    );

    return $this->find($accountId, $id);
  }

  public function update(int $accountId, int $id, array $data): array
  {
    // Reativar o webhook retoma a fila interrompida e zera o contador de falhas.
    Db::run(
      'UPDATE webhooks
          SET nome = ?, url = ?, email = ?, eventos = ?, ativo = ?, tipo_envio = ?, auth_token = ?,
              interrompido = IF(? = 1, 0, interrompido),
              falhas_consecutivas = IF(? = 1 AND interrompido = 1, 0, falhas_consecutivas)
        WHERE id = ? AND conta_id = ?',
      [
        $data['nome'], $data['url'], $data['email'], json_encode($data['eventos']), $data['ativo'] ? 1 : 0,
        $data['tipo_envio'], $data['auth_token'], $data['ativo'] ? 1 : 0, $data['ativo'] ? 1 : 0, $id, $accountId,
      ]
    );

    return $this->find($accountId, $id);
  }

  public function delete(int $accountId, int $id): bool
  {
    return Db::run('DELETE FROM webhooks WHERE id = ? AND conta_id = ?', [$id, $accountId]) > 0;
  }

  public function deliveries(int $webhookId, int $limit = 50): array
  {
    return Db::all(
      'SELECT id, evento_id, evento, status, http_status, duracao_ms, tentativas, proxima_tentativa_em, created_at, updated_at
         FROM webhook_entregas WHERE webhook_id = ? ORDER BY id DESC LIMIT ' . (int) $limit,
      [$webhookId]
    );
  }

  /** Webhooks ativos da conta/ambiente que assinam o evento. */
  public function subscribers(int $accountId, string $environment, string $event): array
  {
    $rows = Db::all('SELECT * FROM webhooks WHERE conta_id = ? AND ambiente = ? AND ativo = 1', [$accountId, $environment]);

    return array_values(array_filter($rows, static fn(array $w): bool => in_array($event, self::events($w), true)));
  }

  public static function events(array $webhook): array
  {
    $events = json_decode((string) $webhook['eventos'], true);

    return is_array($events) ? $events : [];
  }

  public static function present(array $w): array
  {
    return [
      'id' => (int) $w['id'],
      'name' => $w['nome'],
      'url' => $w['url'],
      'email' => $w['email'] ?? '',
      'events' => self::events($w),
      'enabled' => (bool) $w['ativo'],
      'interrupted' => (bool) $w['interrompido'],
      'sendType' => $w['tipo_envio'],
      'authToken' => $w['auth_token'] ?? '',
      'apiVersion' => 'v1',
      'created_at' => AccountModel::iso($w['created_at']),
      'stats' => [
        'total' => (int) ($w['total_entregas'] ?? 0),
        'failed' => (int) ($w['total_falhas'] ?? 0),
        'last_delivery_at' => AccountModel::iso($w['ultima_entrega'] ?? null),
      ],
    ];
  }

  public static function presentDelivery(array $d): array
  {
    return [
      'id' => (int) $d['id'],
      'event_id' => $d['evento_id'],
      'event' => $d['evento'],
      'status' => $d['status'],
      'http_status' => $d['http_status'] !== null ? (int) $d['http_status'] : null,
      'duration_ms' => $d['duracao_ms'] !== null ? (int) $d['duracao_ms'] : null,
      'attempts' => (int) $d['tentativas'],
      'next_attempt_at' => AccountModel::iso($d['proxima_tentativa_em']),
      'created_at' => AccountModel::iso($d['created_at']),
    ];
  }
}
