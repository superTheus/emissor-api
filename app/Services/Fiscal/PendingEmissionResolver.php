<?php

namespace App\Services\Fiscal;

use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Tools;

/**
 * Descobre o que aconteceu com uma emissão pendente e registra o resultado.
 *
 * - transmitindo: consulta a chave na SEFAZ (o envio pode ter sido autorizado
 *   mesmo sem resposta);
 * - contingencia: transmite a NFC-e emitida offline.
 */
final class PendingEmissionResolver
{
  public const AUTHORIZED = 'autorizada';
  public const DENIED = 'denegada';
  /** A SEFAZ não conhece a chave e o número pode ser reutilizado. */
  public const FREE = 'livre';
  /** A SEFAZ não conhece a chave, mas a sequência já passou do número. */
  public const TO_VOID = 'inutilizar';
  public const REJECTED = 'rejeitada';
  public const UNKNOWN = 'desconhecida';

  /** cStat da consulta para nota que existe e foi protocolada. */
  private const AUTHORIZED_STATUSES = [100, 150];
  private const CANCELLED_STATUSES = [101, 151, 155];
  private const DENIED_STATUSES = [110, 205, 301, 302, 303];
  private const NOT_FOUND_STATUS = 217;

  public static function resolve(array $row, Tools $tools, object $company): string
  {
    $chave = (string) $row['chave'];

    try {
      $raw = $tools->sefazConsultaChave($chave);
      $std = (new Standardize())->toStd($raw);
    } catch (\Throwable $exception) {
      PendingEmissions::touch($chave, 'Consulta à SEFAZ falhou: ' . $exception->getMessage());

      return self::UNKNOWN;
    }

    $status = (int) ($std->cStat ?? 0);
    $hasProtocol = isset($std->protNFe);

    if ($hasProtocol && in_array($status, array_merge(self::AUTHORIZED_STATUSES, self::CANCELLED_STATUSES), true)) {
      $recordStatus = in_array($status, self::CANCELLED_STATUSES, true)
        ? EmissionRecorder::CANCELLED
        : EmissionRecorder::AUTHORIZED;
      EmissionRecorder::record($company, (string) $row['tipo'], (string) $row['xml'], $raw, (int) $row['ambiente'], $recordStatus);

      return self::AUTHORIZED;
    }

    if ($hasProtocol && in_array($status, self::DENIED_STATUSES, true)) {
      EmissionRecorder::record($company, (string) $row['tipo'], (string) $row['xml'], $raw, (int) $row['ambiente'], EmissionRecorder::DENIED);

      return self::DENIED;
    }

    if ($status === self::NOT_FOUND_STATUS) {
      // A NFC-e de contingência já vale como documento: só sai daqui transmitida.
      if (($row['status'] ?? '') === PendingEmissions::CONTINGENCY) {
        PendingEmissions::touch($chave, 'A SEFAZ ainda não recebeu a NFC-e de contingência.');

        return self::UNKNOWN;
      }

      return self::releaseNumber($row, $company);
    }

    PendingEmissions::touch($chave, sprintf('Consulta sem conclusão (cStat %d): %s', $status, (string) ($std->xMotivo ?? '')));

    return self::UNKNOWN;
  }

  /** Transmite uma NFC-e emitida em contingência offline (tpEmis 9). */
  public static function transmitContingency(array $row, Tools $tools, object $company): string
  {
    $chave = (string) $row['chave'];

    try {
      $raw = $tools->sefazEnviaLote([(string) $row['xml']], self::batchId(), 1);
      $std = (new Standardize())->toStd($raw);
    } catch (\Throwable $exception) {
      PendingEmissions::touch($chave, 'Transmissão falhou: ' . $exception->getMessage());

      return self::UNKNOWN;
    }

    $result = isset($std->protNFe) ? ($std->protNFe->infProt ?? $std->protNFe) : $std;
    $status = (int) ($result->cStat ?? 0);
    $reason = (string) ($result->xMotivo ?? $std->xMotivo ?? '');

    if (in_array($status, self::AUTHORIZED_STATUSES, true)) {
      EmissionRecorder::record($company, (string) $row['tipo'], (string) $row['xml'], $raw, (int) $row['ambiente']);

      return self::AUTHORIZED;
    }

    if (in_array($status, self::DENIED_STATUSES, true)) {
      EmissionRecorder::record($company, (string) $row['tipo'], (string) $row['xml'], $raw, (int) $row['ambiente'], EmissionRecorder::DENIED);

      return self::DENIED;
    }

    // Duplicidade: já foi recebida antes. Lote em processamento: confere depois.
    if (in_array($status, [204, 103, 105], true)) {
      return self::resolve($row, $tools, $company);
    }

    PendingEmissions::markStatus($chave, PendingEmissions::REJECTED, sprintf('cStat %d: %s', $status, $reason));

    return self::REJECTED;
  }

  /** Número de lote único (15 dígitos) para o envio. */
  public static function batchId(): string
  {
    return substr(str_pad((string) (int) (microtime(true) * 1000), 13, '0', STR_PAD_LEFT) . random_int(10, 99), -15);
  }

  private static function releaseNumber(array $row, object $company): string
  {
    $chave = (string) $row['chave'];
    $next = FiscalSequence::current((int) $company->getId(), (int) $row['modelo'], (int) $row['ambiente'])['numero'];

    if ($next > (int) $row['numero']) {
      PendingEmissions::markStatus(
        $chave,
        PendingEmissions::TO_VOID,
        'A SEFAZ não recebeu este número e a sequência já passou dele: inutilize a numeração.'
      );

      return self::TO_VOID;
    }

    PendingEmissions::delete($chave);

    return self::FREE;
  }
}
