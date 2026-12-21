<?php

namespace App\Controllers\Fiscal\Concerns;

trait ReadsSefazEventResult
{
  /** Cancelamento homologado (135) ou homologado fora do prazo (155). */
  protected const CANCEL_SUCCESS_STATUSES = [135, 155];

  /** Evento registrado e vinculado (135) ou registrado sem vínculo à NF-e (136). */
  protected const CCE_SUCCESS_STATUSES = [135, 136];

  /**
   * Lê o resultado de um evento (cancelamento, CC-e) no retorno da SEFAZ.
   *
   * O cStat 128 do retEnvEvento só indica que o lote foi processado; o
   * resultado do evento está em retEvento/infEvento, que pode ser uma
   * rejeição. Sem infEvento, vale o cStat do próprio lote.
   */
  protected function sefazEventResult($response): object
  {
    $event = $response->retEvento ?? null;
    if (is_array($event)) {
      $event = $event[0] ?? null;
    }

    $info = is_object($event) ? ($event->infEvento ?? null) : null;
    $source = is_object($info) ? $info : $response;

    return (object) [
      'cStat' => (int) ($source->cStat ?? 0),
      'xMotivo' => (string) ($source->xMotivo ?? $response->xMotivo ?? 'Motivo não informado pela SEFAZ.'),
      'nProt' => (string) ($source->nProt ?? ''),
    ];
  }
}
