<?php

namespace App\Services\Fiscal;

use App\Controllers\UtilsController;
use App\Http\HttpException;
use NFePHP\NFe\Factories\Contingency;
use NFePHP\NFe\Tools;

/** Cria o cliente da SEFAZ (NFePHP Tools) de uma empresa, com certificado conferido. */
final class SefazTools
{
  public const SCHEMES = 'PL_010_V1.30';

  public static function create(object $company, int $model, int $environment, ?Contingency $contingency = null): Tools
  {
    try {
      $certificate = UtilsController::getCertificado($company->getCertificado());
      $certificateData = $company->getCertificate();
      $validFrom = (int) ($certificateData['validFrom_time_t'] ?? 0);
      $validTo = (int) ($certificateData['validTo_time_t'] ?? 0);
      $now = time();
      if ($validFrom === 0 || $validTo === 0 || $now < $validFrom || $now > $validTo) {
        throw new \RuntimeException('Certificado expirado ou ainda não válido.');
      }
    } catch (\Throwable $exception) {
      throw new HttpException(
        'Certificado do emitente não está utilizável.',
        422,
        ['error_tags' => [$exception->getMessage()], 'etapa' => 'configuração do emitente']
      );
    }

    $config = self::config($company, $environment);

    try {
      $tools = new Tools(
        json_encode($config),
        UtilsController::readPfxForNFePHP($certificate, $company->getSenha()),
        $contingency
      );
    } catch (\Throwable $exception) {
      throw new HttpException(
        'Certificado do emitente não está utilizável.',
        422,
        ['error_tags' => ['Verifique o arquivo e a senha do certificado.'], 'etapa' => 'configuração do emitente']
      );
    }
    $tools->model($model);

    return $tools;
  }

  public static function config(object $company, int $environment): array
  {
    $production = $environment === 1;

    return [
      'atualizacao' => date('Y-m-d H:i:s'),
      'tpAmb' => $production ? 1 : 2,
      'razaosocial' => $company->getRazao_social(),
      'siglaUF' => $company->getUf(),
      'cnpj' => $company->getCnpj(),
      'schemes' => self::SCHEMES,
      'versao' => '4.00',
      'CSC' => $production ? $company->getCsc() : $company->getCsc_homologacao(),
      'CSCid' => $production ? $company->getCsc_id() : $company->getCsc_id_homologacao(),
      'proxyConf' => ['proxyIp' => '', 'proxyPort' => '', 'proxyUser' => '', 'proxyPass' => ''],
    ];
  }
}
