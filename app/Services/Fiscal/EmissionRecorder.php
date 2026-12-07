<?php

namespace App\Services\Fiscal;

use App\Auth\AuthContext;
use App\Controllers\UtilsController;
use App\Models\EmissoesModel;
use NFePHP\NFe\Complements;

/**
 * Registra o resultado de uma NF-e/NFC-e que a SEFAZ protocolou (autorizada,
 * autorizada e depois cancelada, ou denegada): anexa o protocolo, avança a
 * numeração, grava em emissoes e só então apaga a pendência.
 */
final class EmissionRecorder
{
  public const AUTHORIZED = 'autorizada';
  public const CANCELLED = 'cancelada';
  public const DENIED = 'denegada';

  /**
   * @return array{chave: string, protocolo: string, numero: int, serie: int, xml: string, pdf: string, link: string, avisos: string[]}
   */
  public static function record(
    object $company,
    string $type,
    string $signedXml,
    string $sefazResponse,
    int $environment,
    string $status = self::AUTHORIZED
  ): array {
    $xml = Complements::toAuthorize($signedXml, $sefazResponse);
    $info = self::protocolInfo($xml);

    // A nota existe na SEFAZ: o número está consumido, aconteça o que acontecer depois.
    FiscalSequence::advancePast((int) $company->getId(), $info['modelo'], $environment, $info['numero']);

    $warnings = [];
    $pdf = '';
    if ($status !== self::DENIED) {
      try {
        $pdf = DocumentPdf::render($type, $xml);
      } catch (\Throwable $exception) {
        error_log('[emissão] DANFE não gerado para ' . $info['chave'] . ': ' . $exception->getMessage());
        $warnings[] = 'O documento foi autorizado, mas o PDF não pôde ser gerado.';
      }
    }

    $emission = new EmissoesModel();
    $emission->setChave($info['chave']);
    $emission->setNumero($info['numero']);
    $emission->setSerie($info['serie']);
    $emission->setEmpresa($company->getCnpj());
    $emission->setXml($xml);
    $emission->setPdf($pdf === '' ? '' : base64_encode($pdf));
    $emission->setTipo($type);
    $emission->setProtocolo($info['protocolo']);
    $emission->setStatus($status);
    $emission->setAmbiente(AuthContext::environmentFromTpamb($environment));
    $emission->create();

    PendingEmissions::delete($info['chave']);

    UtilsController::uploadXml($xml, $info['chave']);
    $link = $pdf === '' ? '' : UtilsController::publicUrl(UtilsController::uploadPdf($pdf, $info['chave']));

    return [
      'chave' => $info['chave'],
      'protocolo' => $info['protocolo'],
      'numero' => $info['numero'],
      'serie' => $info['serie'],
      'xml' => $xml,
      'pdf' => $pdf,
      'link' => $link,
      'avisos' => $warnings,
    ];
  }

  /** @return array{chave: string, protocolo: string, numero: int, serie: int, modelo: int} */
  public static function protocolInfo(string $xml): array
  {
    $dom = new \DOMDocument();
    $dom->loadXML($xml);
    $text = static function (string $tag) use ($dom): string {
      $node = $dom->getElementsByTagName($tag)->item(0);

      return $node === null ? '' : trim($node->nodeValue);
    };

    return [
      'chave' => $text('chNFe') !== '' ? $text('chNFe') : self::keyFromXml($xml),
      'protocolo' => $text('nProt'),
      'numero' => (int) $text('nNF'),
      'serie' => (int) $text('serie'),
      'modelo' => (int) $text('mod'),
    ];
  }

  /** Chave de 44 dígitos do atributo Id da infNFe. */
  public static function keyFromXml(string $xml): string
  {
    return preg_match('/<infNFe[^>]*\bId="NFe(\d{44})"/', $xml, $match) ? $match[1] : '';
  }
}
