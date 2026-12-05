<?php

namespace App\Controllers;

use App\Auth\AuthContext;
use App\Http\JsonResponse;
use App\Models\Db;
use App\Services\EmissionTracker;

/** Consultas leves para o painel (sem XML/PDF no corpo). */
final class PanelController
{
  private const MAX_ROWS = 2000;

  public function emissions(array $query): void
  {
    $accountId = AuthContext::accountId();
    $environment = AuthContext::environment();
    $days = isset($query['days']) && is_numeric($query['days']) ? max(1, min(366, (int) $query['days'])) : 90;
    $since = date('Y-m-d H:i:s', time() - $days * 86400);

    $emissions = Db::all(
      "SELECT e.chave, e.numero, e.serie, e.tipo, e.empresa, e.protocolo, e.status, e.valor, e.destinatario,
              COALESCE(e.created_at, '1970-01-01 00:00:00') AS created_at, c.nome_fantasia, c.razao_social
         FROM emissoes e
         LEFT JOIN empresa c ON c.cnpj = e.empresa
        WHERE e.conta_id = ? AND e.ambiente = ? AND (e.created_at IS NULL OR e.created_at >= ?)
        ORDER BY e.created_at DESC
        LIMIT " . self::MAX_ROWS,
      [$accountId, $environment, $since]
    );

    $rejections = Db::all(
      "SELECT r.id, r.numero, r.serie, r.tipo, r.empresa, r.cstat, r.motivo, r.created_at, c.nome_fantasia, c.razao_social
         FROM emissoes_rejeicoes r
         LEFT JOIN empresa c ON c.cnpj = r.empresa
        WHERE r.conta_id = ? AND r.ambiente = ? AND r.created_at >= ?
        ORDER BY r.created_at DESC
        LIMIT " . self::MAX_ROWS,
      [$accountId, $environment, $since]
    );

    $rows = array_map(static fn(array $e): array => [
      'id' => $e['chave'],
      'chave' => $e['chave'],
      'tipo' => $e['tipo'],
      'numero' => (int) $e['numero'],
      'serie' => (int) $e['serie'],
      'empresa' => $e['empresa'],
      'empresa_nome' => $e['nome_fantasia'] ?: $e['razao_social'],
      'protocolo' => $e['protocolo'],
      'status' => $e['status'],
      'valor' => $e['valor'] !== null ? (float) $e['valor'] : null,
      'destinatario' => $e['destinatario'],
      'cstat' => 100,
      'motivo' => null,
      'link' => EmissionTracker::pdfLink($e['chave'], $e['tipo']),
      'created_at' => date(DATE_ATOM, strtotime($e['created_at'])),
    ], $emissions);

    foreach ($rejections as $r) {
      $rows[] = [
        'id' => 'rej_' . $r['id'],
        'chave' => null,
        'tipo' => $r['tipo'],
        'numero' => $r['numero'] !== null ? (int) $r['numero'] : null,
        'serie' => $r['serie'] !== null ? (int) $r['serie'] : null,
        'empresa' => $r['empresa'],
        'empresa_nome' => $r['nome_fantasia'] ?: $r['razao_social'],
        'protocolo' => null,
        'status' => 'rejeitada',
        'valor' => null,
        'destinatario' => null,
        'cstat' => $r['cstat'] !== null ? (int) $r['cstat'] : null,
        'motivo' => $r['motivo'],
        'link' => null,
        'created_at' => date(DATE_ATOM, strtotime($r['created_at'])),
      ];
    }

    usort($rows, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
    JsonResponse::send($rows);
  }
}
