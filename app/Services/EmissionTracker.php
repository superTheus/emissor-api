<?php

namespace App\Services;

use App\Auth\AuthContext;
use App\Controllers\UtilsController;
use App\Models\Db;

/**
 * Liga as emissões às contas: descobre dono e ambiente, extrai valor e
 * destinatário do XML e dispara os webhooks correspondentes.
 */
final class EmissionTracker
{
  /** Dono e ambiente de uma emissão feita agora para a empresa (CNPJ). */
  public static function ownership(string $cnpj): array
  {
    $company = Db::one('SELECT conta_id, tpamb FROM empresa WHERE cnpj = ?', [UtilsController::soNumero($cnpj)]);
    $tpamb = AuthContext::tpambOverride() ?? ($company['tpamb'] ?? 2);

    return [
      'conta_id' => isset($company['conta_id']) ? (int) $company['conta_id'] : null,
      'ambiente' => AuthContext::environmentFromTpamb($tpamb),
    ];
  }

  /** Valor total e nome do destinatário/tomador lidos do XML autorizado. */
  public static function summaryFromXml(?string $xml): array
  {
    $xml = (string) $xml;
    $valor = null;
    foreach (['vNF', 'vLiq', 'vServ'] as $tag) {
      if (preg_match('/<' . $tag . '>([\d.]+)<\/' . $tag . '>/', $xml, $m)) {
        $valor = (float) $m[1];
        break;
      }
    }

    $destinatario = null;
    foreach (['dest', 'toma'] as $tag) {
      if (preg_match('/<' . $tag . '\b[^>]*>.*?<xNome>(.*?)<\/xNome>/s', $xml, $m)) {
        $destinatario = mb_substr(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'), 0, 200);
        break;
      }
    }

    $emitidaEm = null;
    if (preg_match('/<(?:dhEmi|dhProc)>([^<]+)<\//', $xml, $m) && strtotime($m[1]) !== false) {
      $emitidaEm = date('Y-m-d H:i:s', strtotime($m[1]));
    }

    return ['valor' => $valor, 'destinatario' => $destinatario ?? 'CONSUMIDOR FINAL', 'emitida_em' => $emitidaEm];
  }

  public static function pdfLink(string $chave, string $tipo): ?string
  {
    $relative = 'app/storage/fiscal/pdf/pdf_' . basename($chave) . '.pdf';

    return is_file(dirname(__DIR__, 2) . '/' . $relative) ? UtilsController::publicUrl($relative) : null;
  }

  public static function authorized(array $emission): void
  {
    WebhookDispatcher::emit($emission['conta_id'], $emission['ambiente'], $emission['tipo'] . '_AUTORIZADA', [
      'tipo' => $emission['tipo'],
      'empresa' => $emission['empresa'],
      'chave' => $emission['chave'],
      'numero' => (int) $emission['numero'],
      'serie' => (int) $emission['serie'],
      'protocolo' => $emission['protocolo'],
      'valor' => $emission['valor'] !== null ? (float) $emission['valor'] : null,
      'destinatario' => $emission['destinatario'],
      'link' => self::pdfLink($emission['chave'], $emission['tipo']),
    ]);
  }

  /** Chamado quando um evento (cancelamento ou CC-e) é gravado. */
  public static function eventRegistered(string $chave, string $tipoEvento, ?string $protocolo, ?string $link): void
  {
    $emission = Db::one('SELECT chave, numero, serie, tipo, empresa, conta_id, ambiente FROM emissoes WHERE chave = ?', [$chave]);
    if (!$emission) {
      return;
    }

    if ($tipoEvento === 'CANCELAMENTO') {
      Db::run("UPDATE emissoes SET status = 'cancelada' WHERE chave = ?", [$chave]);
      $event = $emission['tipo'] . '_CANCELADA';
    } elseif ($tipoEvento === 'CC') {
      $event = 'NFE_CARTA_CORRECAO';
    } else {
      return;
    }

    WebhookDispatcher::emit(
      $emission['conta_id'] !== null ? (int) $emission['conta_id'] : null,
      $emission['ambiente'],
      $event,
      [
        'tipo' => $emission['tipo'],
        'empresa' => $emission['empresa'],
        'chave' => $chave,
        'numero' => (int) $emission['numero'],
        'serie' => (int) $emission['serie'],
        'evento' => $tipoEvento,
        'protocolo' => $protocolo,
        'link' => $link ?: null,
      ]
    );
  }

  /** Rejeição da SEFAZ: grava para o painel e avisa os webhooks. Nunca lança exceção. */
  public static function rejected(string $tipo, string $cnpj, $numero, $serie, int $cStat, string $motivo): void
  {
    try {
      $owner = self::ownership($cnpj);
      Db::insert(
        'INSERT INTO emissoes_rejeicoes (conta_id, ambiente, tipo, empresa, numero, serie, cstat, motivo) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$owner['conta_id'], $owner['ambiente'], $tipo, UtilsController::soNumero($cnpj), $numero ?: null, $serie ?: null, $cStat, $motivo]
      );

      WebhookDispatcher::emit($owner['conta_id'], $owner['ambiente'], $tipo . '_REJEITADA', [
        'tipo' => $tipo,
        'empresa' => UtilsController::soNumero($cnpj),
        'numero' => $numero !== null ? (int) $numero : null,
        'serie' => $serie !== null ? (int) $serie : null,
        'cStat' => $cStat,
        'motivo' => $motivo,
      ]);
    } catch (\Throwable $exception) {
      error_log('[EmissionTracker::rejected] ' . $exception->getMessage());
    }
  }
}
