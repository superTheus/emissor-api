<?php

/**
 * Reenvia entregas de webhook pendentes (falhas com nova tentativa agendada).
 *
 * Agende no cron a cada minuto:
 *   * * * * * php /caminho/para/back/scripts/webhooks-worker.php >> /var/log/emissor-webhooks.log 2>&1
 *
 * Opções: --limit=N (padrão 200) entregas por execução.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Manaus');

use App\Models\Connection;
use App\Services\WebhookDispatcher;

$limit = 200;
foreach ($argv as $arg) {
  if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
    $limit = max(1, (int) $m[1]);
  }
}

// Evita duas execuções simultâneas (cron sobreposto).
$lock = fopen(sys_get_temp_dir() . '/emissor-webhooks-worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
  exit(0);
}

Connection::loadEnvironment();

try {
  $sent = WebhookDispatcher::processQueue($limit);
  if ($sent > 0) {
    echo date('c') . " {$sent} entrega(s) processada(s)\n";
  }
} catch (\Throwable $exception) {
  fwrite(STDERR, date('c') . ' [webhooks-worker] ' . $exception->getMessage() . "\n");
  exit(1);
} finally {
  flock($lock, LOCK_UN);
}
