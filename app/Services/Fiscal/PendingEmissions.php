<?php

namespace App\Services\Fiscal;

use App\Models\Db;

/** Tabela emissoes_pendentes: documentos assinados cujo resultado na SEFAZ ainda não foi registrado. */
final class PendingEmissions
{
  /** Enviada (ou prestes a ser) sem resultado conhecido. */
  public const TRANSMITTING = 'transmitindo';
  /** NFC-e emitida em contingência offline, aguardando transmissão. */
  public const CONTINGENCY = 'contingencia';
  /** NFC-e de contingência rejeitada na transmissão. */
  public const REJECTED = 'rejeitada';
  /** Número que não chegou à SEFAZ e ficou para trás na sequência. */
  public const TO_VOID = 'inutilizar';

  public static function store(array $row): void
  {
    Db::run(
      'INSERT INTO emissoes_pendentes (chave, empresa, tipo, modelo, ambiente, serie, numero, tp_emis, status, xml)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE xml = VALUES(xml), status = VALUES(status), tp_emis = VALUES(tp_emis), motivo = NULL',
      [
        $row['chave'],
        $row['empresa'],
        $row['tipo'],
        (int) $row['modelo'],
        (int) $row['ambiente'],
        (int) $row['serie'],
        (int) $row['numero'],
        (int) ($row['tp_emis'] ?? 1),
        $row['status'] ?? self::TRANSMITTING,
        $row['xml'],
      ]
    );
  }

  /** Pendências de uma sequência (empresa/modelo/ambiente/série), em ordem de número. */
  public static function forSequence(string $cnpj, int $model, int $environment, int $serie, array $statuses): array
  {
    if ($statuses === []) {
      return [];
    }
    $placeholders = implode(', ', array_fill(0, count($statuses), '?'));

    return Db::all(
      "SELECT * FROM emissoes_pendentes
        WHERE empresa = ? AND modelo = ? AND ambiente = ? AND serie = ? AND status IN ({$placeholders})
        ORDER BY numero",
      array_merge([$cnpj, $model, $environment, $serie], $statuses)
    );
  }

  /** Maior número já usado por pendências da sequência (0 se não houver). */
  public static function highestNumber(string $cnpj, int $model, int $environment, int $serie): int
  {
    $row = Db::one(
      'SELECT MAX(numero) AS numero FROM emissoes_pendentes
        WHERE empresa = ? AND modelo = ? AND ambiente = ? AND serie = ?',
      [$cnpj, $model, $environment, $serie]
    );

    return (int) ($row['numero'] ?? 0);
  }

  /** Pendências a trabalhar pelo worker, das mais antigas para as mais novas. */
  public static function due(array $statuses, int $limit): array
  {
    if ($statuses === []) {
      return [];
    }
    $placeholders = implode(', ', array_fill(0, count($statuses), '?'));

    return Db::all(
      "SELECT * FROM emissoes_pendentes WHERE status IN ({$placeholders}) ORDER BY updated_at, numero LIMIT " . max(1, $limit),
      $statuses
    );
  }

  public static function find(string $chave): ?array
  {
    return Db::one('SELECT * FROM emissoes_pendentes WHERE chave = ?', [$chave]);
  }

  /** Registra uma tentativa sem mudar o status. */
  public static function touch(string $chave, string $reason): void
  {
    Db::run(
      'UPDATE emissoes_pendentes SET tentativas = tentativas + 1, motivo = ? WHERE chave = ?',
      [mb_substr($reason, 0, 500), $chave]
    );
  }

  public static function markStatus(string $chave, string $status, ?string $reason = null): void
  {
    Db::run(
      'UPDATE emissoes_pendentes SET status = ?, motivo = ?, tentativas = tentativas + 1 WHERE chave = ?',
      [$status, $reason === null ? null : mb_substr($reason, 0, 500), $chave]
    );
  }

  public static function delete(string $chave): void
  {
    Db::run('DELETE FROM emissoes_pendentes WHERE chave = ?', [$chave]);
  }
}
