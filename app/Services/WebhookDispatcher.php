<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Db;
use App\Models\WebhookModel;

/**
 * Fila de webhooks.
 *
 * emit() grava uma entrega "pending" para cada webhook inscrito no evento e tenta
 * enviá-las ao final da requisição (depois de responder ao cliente, quando o PHP-FPM
 * permite). Falhas são reenviadas por scripts/webhooks-worker.php (cron a cada minuto)
 * com intervalos crescentes.
 *
 * - SEQUENTIAL: uma entrega só sai depois que as anteriores do mesmo webhook saíram.
 * - Após INTERRUPT_AFTER falhas seguidas, a fila é interrompida e o cliente é avisado por e-mail.
 */
final class WebhookDispatcher
{
  public const MAX_ATTEMPTS = 10;
  public const INTERRUPT_AFTER = 15;
  public const TIMEOUT_SECONDS = 10;
  private const BACKOFF = [60, 300, 900, 1800, 3600, 7200, 14400, 28800, 43200];

  private static array $queued = [];
  private static bool $shutdownRegistered = false;

  public static function emit(?int $accountId, ?string $environment, string $event, array $data): void
  {
    if (!$accountId || !$environment) {
      return;
    }

    try {
      $subscribers = (new WebhookModel())->subscribers($accountId, $environment, $event);
      if ($subscribers === []) {
        return;
      }

      $eventId = 'evt_' . bin2hex(random_bytes(8));
      $payload = self::payload($eventId, $event, $environment, $data);

      foreach ($subscribers as $webhook) {
        self::$queued[] = Db::insert(
          'INSERT INTO webhook_entregas (webhook_id, evento_id, evento, payload, proxima_tentativa_em) VALUES (?, ?, ?, ?, ?)',
          [$webhook['id'], $eventId, $event, $payload, Db::now()]
        );
      }

      if (!self::$shutdownRegistered) {
        self::$shutdownRegistered = true;
        register_shutdown_function([self::class, 'flush']);
      }
    } catch (\Throwable $exception) {
      // Webhook nunca pode derrubar a emissão: o worker reenvia o que ficou na fila.
      error_log('[WebhookDispatcher::emit] ' . $exception->getMessage());
    }
  }

  /** Envia as entregas criadas nesta requisição. */
  public static function flush(): void
  {
    if (self::$queued === []) {
      return;
    }

    if (function_exists('fastcgi_finish_request')) {
      fastcgi_finish_request();
    }

    foreach (self::$queued as $id) {
      try {
        self::deliver($id);
      } catch (\Throwable $exception) {
        error_log('[WebhookDispatcher::flush] ' . $exception->getMessage());
      }
    }
    self::$queued = [];
  }

  /** Processa entregas pendentes vencidas. Usado pelo worker. */
  public static function processQueue(int $limit = 100): int
  {
    $rows = Db::all(
      "SELECT e.id FROM webhook_entregas e
         JOIN webhooks w ON w.id = e.webhook_id
        WHERE e.status = 'pending' AND w.ativo = 1 AND w.interrompido = 0
          AND (e.proxima_tentativa_em IS NULL OR e.proxima_tentativa_em <= ?)
        ORDER BY e.id
        LIMIT " . (int) $limit,
      [Db::now()]
    );

    $sent = 0;
    foreach ($rows as $row) {
      if (self::deliver((int) $row['id']) !== null) {
        $sent++;
      }
    }

    return $sent;
  }

  /** Tenta uma entrega. Devolve o resultado ou null quando não era a vez dela. */
  public static function deliver(int $deliveryId): ?array
  {
    $delivery = Db::one("SELECT * FROM webhook_entregas WHERE id = ? AND status = 'pending'", [$deliveryId]);
    if (!$delivery) {
      return null;
    }

    $webhook = Db::one('SELECT * FROM webhooks WHERE id = ?', [$delivery['webhook_id']]);
    if (!$webhook || !(int) $webhook['ativo'] || (int) $webhook['interrompido']) {
      return null;
    }

    if ($webhook['tipo_envio'] === 'SEQUENTIAL') {
      $older = Db::one(
        "SELECT id FROM webhook_entregas WHERE webhook_id = ? AND status = 'pending' AND id < ? LIMIT 1",
        [$webhook['id'], $deliveryId]
      );
      if ($older) {
        return null;
      }
    }

    // Reserva a entrega: impede que o worker e o envio no fim da requisição mandem a mesma entrega duas vezes.
    $claimed = Db::run(
      "UPDATE webhook_entregas SET proxima_tentativa_em = ?
        WHERE id = ? AND status = 'pending' AND (proxima_tentativa_em IS NULL OR proxima_tentativa_em <= ?)",
      [date('Y-m-d H:i:s', time() + 120), $deliveryId, Db::now()]
    );
    if ($claimed !== 1) {
      return null;
    }

    $result = self::send($webhook, $delivery['payload'], $delivery['evento_id'], $delivery['evento']);
    self::registerResult($delivery, $webhook, $result);

    return $result;
  }

  /** Envia um evento TESTE imediatamente, fora da fila. */
  public static function sendTest(array $webhook): array
  {
    $eventId = 'evt_' . bin2hex(random_bytes(8));
    $payload = self::payload($eventId, 'TESTE', $webhook['ambiente'], [
      'message' => 'Evento de teste enviado pelo painel MuiraSoft.',
    ]);
    $result = self::send($webhook, $payload, $eventId, 'TESTE');

    $id = Db::insert(
      'INSERT INTO webhook_entregas (webhook_id, evento_id, evento, payload, status, http_status, duracao_ms, tentativas, resposta)
       VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)',
      [
        $webhook['id'], $eventId, 'TESTE', $payload, $result['ok'] ? 'success' : 'failed',
        $result['http_status'], $result['duration_ms'], $result['response'],
      ]
    );

    return Db::one('SELECT * FROM webhook_entregas WHERE id = ?', [$id]);
  }

  public static function payload(string $eventId, string $event, string $environment, array $data): string
  {
    return json_encode([
      'id' => $eventId,
      'event' => $event,
      'dateCreated' => date(DATE_ATOM),
      'environment' => $environment,
      'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }

  /** @return array{ok: bool, http_status: ?int, duration_ms: int, response: ?string} */
  private static function send(array $webhook, string $payload, string $eventId, string $event): array
  {
    $error = WebhookUrl::validate($webhook['url']);
    if ($error !== null) {
      return ['ok' => false, 'http_status' => null, 'duration_ms' => 0, 'response' => $error];
    }

    $headers = [
      'Content-Type: application/json',
      'User-Agent: MuiraSoft-Webhooks/1.0',
      'X-MuiraSoft-Event: ' . $event,
      'X-MuiraSoft-Event-Id: ' . $eventId,
    ];
    if (!empty($webhook['auth_token'])) {
      $headers[] = 'muirasoft-access-token: ' . $webhook['auth_token'];
    }

    $start = microtime(true);
    $curl = curl_init($webhook['url']);
    curl_setopt_array($curl, [
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => $payload,
      CURLOPT_HTTPHEADER => $headers,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
      CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    return [
      'ok' => $status >= 200 && $status < 300,
      'http_status' => $status ?: null,
      'duration_ms' => (int) round((microtime(true) - $start) * 1000),
      'response' => mb_substr($body === false ? $curlError : (string) $body, 0, 2000),
    ];
  }

  private static function registerResult(array $delivery, array $webhook, array $result): void
  {
    $attempts = (int) $delivery['tentativas'] + 1;

    if ($result['ok']) {
      Db::run(
        "UPDATE webhook_entregas SET status = 'success', http_status = ?, duracao_ms = ?, tentativas = ?, resposta = ?, proxima_tentativa_em = NULL WHERE id = ?",
        [$result['http_status'], $result['duration_ms'], $attempts, $result['response'], $delivery['id']]
      );
      Db::run('UPDATE webhooks SET falhas_consecutivas = 0 WHERE id = ?', [$webhook['id']]);
      return;
    }

    $giveUp = $attempts >= self::MAX_ATTEMPTS;
    $delay = self::BACKOFF[min($attempts - 1, count(self::BACKOFF) - 1)];
    Db::run(
      'UPDATE webhook_entregas SET status = ?, http_status = ?, duracao_ms = ?, tentativas = ?, resposta = ?, proxima_tentativa_em = ? WHERE id = ?',
      [
        $giveUp ? 'failed' : 'pending', $result['http_status'], $result['duration_ms'], $attempts, $result['response'],
        $giveUp ? null : date('Y-m-d H:i:s', time() + $delay), $delivery['id'],
      ]
    );

    $failures = (int) $webhook['falhas_consecutivas'] + 1;
    $interrupt = $failures >= self::INTERRUPT_AFTER && !(int) $webhook['interrompido'];
    Db::run('UPDATE webhooks SET falhas_consecutivas = ?, interrompido = IF(?, 1, interrompido) WHERE id = ?', [
      $failures,
      $interrupt ? 1 : 0,
      $webhook['id'],
    ]);

    if ($interrupt && !empty($webhook['email'])) {
      Connection::loadEnvironment();
      Mailer::send(
        $webhook['email'],
        'Fila de webhook interrompida — MuiraSoft Emissor',
        "A fila do webhook \"{$webhook['nome']}\" ({$webhook['url']}) foi interrompida após "
          . self::INTERRUPT_AFTER . " falhas seguidas.\n\nCorrija o endpoint e reative o webhook no painel para retomar os envios."
      );
    }
  }
}
