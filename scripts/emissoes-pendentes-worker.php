<?php

/**
 * Resolve as emissões que ficaram sem resposta conclusiva da SEFAZ e transmite
 * as NFC-e emitidas em contingência offline (tpEmis 9).
 *
 * - status "transmitindo": consulta a chave na SEFAZ e grava a nota se ela foi
 *   autorizada/denegada; se a SEFAZ não a conhece, libera o número (ou marca
 *   para inutilização, quando a numeração já passou dele).
 * - status "contingencia": envia o XML offline; rejeições ficam como
 *   "rejeitada" para correção manual.
 *
 * Agende no cron a cada 5 minutos:
 *   0-59/5 * * * * php /caminho/para/back/scripts/emissoes-pendentes-worker.php >> /var/log/emissor-pendentes.log 2>&1
 *
 * Opções: --limit=N (padrão 100) pendências por execução.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Manaus');

use App\Models\CompanyModel;
use App\Models\Connection;
use App\Services\Fiscal\FiscalSequence;
use App\Services\Fiscal\PendingEmissionResolver;
use App\Services\Fiscal\PendingEmissions;
use App\Services\Fiscal\SefazTools;
use NFePHP\NFe\Factories\Contingency;

$limit = 100;
foreach ($argv as $arg) {
  if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
    $limit = max(1, (int) $m[1]);
  }
}

// Evita duas execuções simultâneas (cron sobreposto).
$lock = fopen(sys_get_temp_dir() . '/emissor-pendentes-worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
  exit(0);
}

Connection::loadEnvironment();

$log = static function (string $message): void {
  echo date('c') . ' ' . $message . "\n";
};

$exitCode = 0;

try {
  $rows = PendingEmissions::due([PendingEmissions::TRANSMITTING, PendingEmissions::CONTINGENCY], $limit);

  // Uma conexão (Tools) e uma trava de numeração por empresa/modelo/ambiente/tipo de emissão.
  $groups = [];
  foreach ($rows as $row) {
    $svc = in_array((int) $row['tp_emis'], [6, 7], true) ? 'svc' : 'normal';
    $groups[implode('|', [$row['empresa'], $row['modelo'], $row['ambiente'], $svc])][] = $row;
  }

  foreach ($groups as $key => $groupRows) {
    [$cnpj, $model, $environment, $svc] = explode('|', $key);

    try {
      $found = (new CompanyModel())->find(['cnpj' => $cnpj]);
      if (!$found) {
        foreach ($groupRows as $row) {
          PendingEmissions::touch((string) $row['chave'], 'Empresa não encontrada para o CNPJ da pendência.');
        }
        $log("[{$key}] empresa não encontrada; " . count($groupRows) . ' pendência(s) mantida(s).');
        continue;
      }

      $company = new CompanyModel($found[0]['id']);
      $contingency = null;
      if ($svc === 'svc') {
        $contingency = new Contingency();
        $contingency->activate(strtoupper((string) $company->getUf()), 'Consulta de nota emitida em contingencia SVC');
      }
      $tools = SefazTools::create($company, (int) $model, (int) $environment, $contingency);

      FiscalSequence::withLock($cnpj, (int) $model, (int) $environment, function () use ($groupRows, $tools, $company, $key, $log): void {
        foreach ($groupRows as $row) {
          $chave = (string) $row['chave'];
          try {
            $result = $row['status'] === PendingEmissions::CONTINGENCY
              ? PendingEmissionResolver::transmitContingency($row, $tools, $company)
              : PendingEmissionResolver::resolve($row, $tools, $company);
            $log("[{$key}] {$chave} ({$row['status']}) -> {$result}");
          } catch (\Throwable $exception) {
            PendingEmissions::touch($chave, 'Falha no worker: ' . $exception->getMessage());
            fwrite(STDERR, date('c') . " [emissoes-pendentes-worker] {$chave}: " . $exception->getMessage() . "\n");
          }
        }
      });
    } catch (\Throwable $exception) {
      $exitCode = 1;
      fwrite(STDERR, date('c') . " [emissoes-pendentes-worker] [{$key}] " . $exception->getMessage() . "\n");
    }
  }
} catch (\Throwable $exception) {
  fwrite(STDERR, date('c') . ' [emissoes-pendentes-worker] ' . $exception->getMessage() . "\n");
  $exitCode = 1;
} finally {
  flock($lock, LOCK_UN);
}

exit($exitCode);
