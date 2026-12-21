<?php

namespace App\Services\Fiscal;

use App\Http\HttpException;
use App\Models\Db;

/**
 * Numeração da NF-e (55) e da NFC-e (65) por empresa e ambiente.
 *
 * A emissão roda dentro de withLock(): um GET_LOCK do MySQL por empresa,
 * modelo e ambiente, liberado no fim ou automaticamente se o processo cair.
 * O contador só anda para frente e é gravado com UPDATE direto na coluna,
 * sem regravar o restante do cadastro da empresa.
 */
final class FiscalSequence
{
  private const COLUMNS = [
    55 => [1 => ['serie_nfe', 'numero_nfe'], 2 => ['serie_nfe_homologacao', 'numero_nfe_homologacao']],
    65 => [1 => ['serie_nfce', 'numero_nfce'], 2 => ['serie_nfce_homologacao', 'numero_nfce_homologacao']],
  ];

  private const LOCK_TIMEOUT_SECONDS = 30;

  public static function lockName(string $cnpj, int $model, int $environment): string
  {
    return sprintf('emissor:seq:%s:%d:%d', preg_replace('/\D/', '', $cnpj), $model, $environment);
  }

  /**
   * @template T
   * @param callable(): T $callback
   * @return T
   */
  public static function withLock(string $cnpj, int $model, int $environment, callable $callback)
  {
    $name = self::lockName($cnpj, $model, $environment);
    $acquired = Db::one('SELECT GET_LOCK(?, ?) AS ok', [$name, self::LOCK_TIMEOUT_SECONDS]);

    if ((int) ($acquired['ok'] ?? 0) !== 1) {
      throw new HttpException(
        'Outra emissão desta empresa está em andamento. Tente novamente em instantes.',
        409,
        ['error_tags' => ['Numeração ocupada por outra emissão em andamento.'], 'etapa' => 'reserva da numeração']
      );
    }

    try {
      return $callback();
    } finally {
      Db::one('SELECT RELEASE_LOCK(?) AS ok', [$name]);
    }
  }

  /** @return array{serie: int, numero: int} */
  public static function current(int $companyId, int $model, int $environment): array
  {
    [$serieColumn, $numberColumn] = self::columns($model, $environment);
    $row = Db::one(
      "SELECT {$serieColumn} AS serie, {$numberColumn} AS numero FROM empresa WHERE id = ?",
      [$companyId]
    );

    if ($row === null) {
      throw new \RuntimeException('Empresa não encontrada ao ler a numeração.');
    }

    return ['serie' => (int) $row['serie'], 'numero' => (int) $row['numero']];
  }

  /** Garante que o próximo número seja maior que $usedNumber (nunca volta). */
  public static function advancePast(int $companyId, int $model, int $environment, int $usedNumber): void
  {
    [, $numberColumn] = self::columns($model, $environment);
    Db::run(
      "UPDATE empresa SET {$numberColumn} = GREATEST(COALESCE({$numberColumn}, 0), ?) WHERE id = ?",
      [$usedNumber + 1, $companyId]
    );
  }

  /** @return array{0: string, 1: string} */
  private static function columns(int $model, int $environment): array
  {
    $columns = self::COLUMNS[$model][$environment === 1 ? 1 : 2] ?? null;
    if ($columns === null) {
      throw new \InvalidArgumentException("Modelo fiscal sem numeração: {$model}.");
    }

    return $columns;
  }
}
