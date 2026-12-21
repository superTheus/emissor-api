<?php

namespace App\Controllers;

use App\Controllers\Fiscal\BaseFiscalController;
use App\Controllers\Fiscal\CRT1Controller;
use App\Controllers\Fiscal\CRT2Controller;
use App\Controllers\Fiscal\CRT3Controller;
use App\Controllers\Fiscal\CRT4Controller;
use App\Http\HttpException;
use App\Models\CompanyModel;

final class FiscalController
{
  private array $data;
  private int $crt;

  public function __construct($data = null)
  {
    if (!is_array($data) || $data === []) {
      throw new HttpException('Dados não fornecidos.', 400);
    }

    if (empty($data['cnpj'])) {
      throw new HttpException('CNPJ não informado.', 422);
    }

    $this->data = $data;
    $this->crt = $this->resolveCrtByCnpj($data['cnpj']);
    $this->handlerClass();
  }

  public function createNfe(bool $preview = false)
  {
    return $this->handlerFor($this->data)->createNfe($preview);
  }

  /**
   * Eventos (cancelamento e carta de correção) não carregam dados de emissão:
   * o handler é criado sem dados para não passar pela validação de emissão, e
   * o próprio evento valida seus campos e carrega a empresa pelo CNPJ.
   */
  public function cancelNfe(array $data)
  {
    return $this->handlerFor(null)->cancelNfe($data);
  }

  public function gerarCC(array $data)
  {
    return $this->handlerFor(null)->gerarCC($data);
  }

  private function handlerFor(?array $data): BaseFiscalController
  {
    $class = $this->handlerClass();
    return new $class($data);
  }

  /** @return class-string<BaseFiscalController> */
  private function handlerClass(): string
  {
    return match ($this->crt) {
      1 => CRT1Controller::class,
      2 => CRT2Controller::class,
      3 => CRT3Controller::class,
      4 => CRT4Controller::class,
      default => throw new HttpException('CRT inválido ou não suportado.', 422, ['crt' => $this->crt]),
    };
  }

  private function resolveCrtByCnpj(string $cnpj): int
  {
    $companies = (new CompanyModel())->find([
      'cnpj' => UtilsController::soNumero($cnpj),
    ], 1);

    if ($companies === []) {
      throw new HttpException('Empresa não encontrada.', 404);
    }

    return (int) (new CompanyModel($companies[0]['id']))->getCrt();
  }
}
