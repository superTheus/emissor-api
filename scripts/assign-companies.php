<?php

/**
 * Vincula empresas legadas (sem conta) a uma conta do painel e completa o histórico das emissões delas.
 *
 * Uso:
 *   php scripts/assign-companies.php --list
 *       Lista as empresas sem conta.
 *   php scripts/assign-companies.php <email-da-conta> <cnpj> [<cnpj> ...]
 *   php scripts/assign-companies.php <email-da-conta> --all
 *       Vincula as empresas indicadas (ou todas as sem conta) à conta.
 *
 * Opções:
 *   --dry-run   Mostra o que seria feito, sem gravar.
 *
 * Para cada empresa vinculada, as emissões dela recebem conta_id e, quando estiverem vazios,
 * valor, destinatário e data de emissão lidos do XML (aparecem no painel e nos filtros).
 * Empresas que já têm dono nunca são transferidas por este script.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Manaus');

use App\Models\Connection;
use App\Models\Db;
use App\Services\EmissionTracker;

Connection::loadEnvironment();

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$args = array_values(array_filter($args, static fn(string $a): bool => $a !== '--dry-run'));

if ($args === [] || in_array($args[0], ['-h', '--help'], true)) {
  fwrite(STDOUT, "Uso: php scripts/assign-companies.php --list | <email> (--all | <cnpj> ...) [--dry-run]\n");
  exit($args === [] ? 1 : 0);
}

if ($args[0] === '--list') {
  $rows = Db::all(
    'SELECT c.cnpj, c.razao_social, c.tpamb, (SELECT COUNT(*) FROM emissoes e WHERE e.empresa = c.cnpj) AS emissoes
       FROM empresa c WHERE c.conta_id IS NULL ORDER BY c.razao_social'
  );
  foreach ($rows as $r) {
    printf("%-14s  %-50s  tpAmb=%s  %5d emissões\n", $r['cnpj'], mb_substr((string) $r['razao_social'], 0, 50), $r['tpamb'], $r['emissoes']);
  }
  printf("%d empresa(s) sem conta.\n", count($rows));
  exit(0);
}

$email = strtolower(trim($args[0]));
$account = Db::one('SELECT id, nome FROM contas WHERE email = ?', [$email]);
if (!$account) {
  fwrite(STDERR, "Conta não encontrada: {$email}\n");
  exit(1);
}

$targets = array_slice($args, 1);
if ($targets === []) {
  fwrite(STDERR, "Informe os CNPJs ou --all.\n");
  exit(1);
}

if ($targets === ['--all']) {
  $companies = Db::all('SELECT id, cnpj, razao_social FROM empresa WHERE conta_id IS NULL');
} else {
  $companies = [];
  foreach ($targets as $cnpj) {
    $cnpj = preg_replace('/\D/', '', $cnpj) ?? '';
    $row = Db::one('SELECT id, cnpj, razao_social, conta_id FROM empresa WHERE cnpj = ?', [$cnpj]);
    if (!$row) {
      fwrite(STDERR, "Empresa não encontrada: {$cnpj}\n");
      continue;
    }
    if ($row['conta_id'] !== null) {
      fwrite(STDERR, "Ignorada (já tem dono, conta #{$row['conta_id']}): {$cnpj}\n");
      continue;
    }
    $companies[] = $row;
  }
}

if ($companies === []) {
  fwrite(STDOUT, "Nada a fazer.\n");
  exit(0);
}

$accountId = (int) $account['id'];
printf("%sConta #%d (%s): %d empresa(s)\n", $dryRun ? '[simulação] ' : '', $accountId, $account['nome'], count($companies));

$pdo = Db::pdo();
foreach ($companies as $company) {
  $cnpj = $company['cnpj'];
  $emissions = Db::all('SELECT chave, xml, valor, destinatario, created_at FROM emissoes WHERE empresa = ?', [$cnpj]);
  printf("  %s  %s  (%d emissões)\n", $cnpj, $company['razao_social'], count($emissions));

  if ($dryRun) {
    continue;
  }

  $pdo->beginTransaction();
  try {
    Db::run('UPDATE empresa SET conta_id = ? WHERE id = ? AND conta_id IS NULL', [$accountId, $company['id']]);
    Db::run('UPDATE emissoes_rejeicoes SET conta_id = ? WHERE empresa = ? AND conta_id IS NULL', [$accountId, $cnpj]);

    foreach ($emissions as $e) {
      $summary = ($e['valor'] === null || $e['destinatario'] === null || $e['created_at'] === null)
        ? EmissionTracker::summaryFromXml($e['xml'])
        : null;

      Db::run(
        'UPDATE emissoes SET conta_id = ?, valor = COALESCE(valor, ?), destinatario = COALESCE(destinatario, ?),
                created_at = COALESCE(created_at, ?)
          WHERE chave = ? AND conta_id IS NULL',
        [$accountId, $summary['valor'] ?? null, $summary['destinatario'] ?? null, $summary['emitida_em'] ?? null, $e['chave']]
      );
    }
    $pdo->commit();
  } catch (\Throwable $exception) {
    $pdo->rollBack();
    fwrite(STDERR, "  Falhou em {$cnpj}: {$exception->getMessage()}\n");
    exit(1);
  }
}

fwrite(STDOUT, $dryRun ? "Nenhuma alteração gravada.\n" : "Concluído.\n");
