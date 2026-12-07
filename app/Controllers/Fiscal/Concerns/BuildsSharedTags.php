<?php

namespace App\Controllers\Fiscal\Concerns;

use App\Controllers\UtilsController;
use App\Models\FormaPagamentoModel;
use stdClass;

/** Tags montadas do mesmo jeito na NF-e e na NFC-e. */
trait BuildsSharedTags
{
  /** Código numérico (cNF) da chave de acesso desta emissão. */
  protected ?string $codigoNumerico = null;

  /** Formas de pagamento que levam o grupo card (cartões e PIX dinâmico). */
  protected static array $cardPaymentCodes = ['03', '04', '17'];

  /**
   * cNF aleatório de 8 dígitos, diferente do número da nota, para que a
   * chave de acesso não seja previsível.
   */
  protected function gerarCodigoNumerico(): string
  {
    do {
      $code = str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT);
    } while ((int) $code === (int) $this->numero);

    return $this->codigoNumerico = $code;
  }

  protected function codigoNumerico(): string
  {
    return $this->codigoNumerico ?? $this->gerarCodigoNumerico();
  }

  /** Converte os pagamentos do payload no formato usado pelas tags detPag. */
  protected function mapearPagamentos(array $pagamentos): array
  {
    return array_map(
      function ($pagamento) {
        if (!isset($pagamento['codigo'], $pagamento['valorpago'])) {
          throw new \InvalidArgumentException('Pagamento exige código e valor pago.');
        }
        try {
          $formaPagamento = (new FormaPagamentoModel($pagamento['codigo']))->getCurrent();
        } catch (\RuntimeException $exception) {
          if ($exception->getMessage() === 'Forma de pagamento não encontrada.') {
            throw new \InvalidArgumentException($exception->getMessage());
          }
          throw $exception;
        }

        return [
          'indPag' => $formaPagamento->cod_meio,
          'tPag' => $formaPagamento->codigo,
          'valorpago' => $pagamento['valorpago'],
          'cnpj_credenciadora' => $pagamento['cnpj_credenciadora'] ?? null,
          'bandeira' => $pagamento['bandeira'] ?? null,
          'autorizacao' => $pagamento['autorizacao'] ?? null,
        ];
      },
      $pagamentos
    );
  }

  /** Erros de formato dos dados opcionais de cartão de um pagamento do payload. */
  protected function cardDetailErrors(array $payment, string $path): array
  {
    $errors = [];
    if (isset($payment['cnpj_credenciadora']) && !preg_match('/^\d{14}$/', UtilsController::soNumero((string) $payment['cnpj_credenciadora']))) {
      $errors[] = "{$path}.cnpj_credenciadora: informe os 14 dígitos do CNPJ da credenciadora.";
    }
    if (isset($payment['bandeira']) && !preg_match('/^\d{2}$/', (string) $payment['bandeira'])) {
      $errors[] = "{$path}.bandeira: informe o código da bandeira com 2 dígitos (tBand).";
    }
    if (isset($payment['autorizacao']) && (trim((string) $payment['autorizacao']) === '' || mb_strlen((string) $payment['autorizacao']) > 128)) {
      $errors[] = "{$path}.autorizacao: informe o código de autorização com até 128 caracteres.";
    }

    return $errors;
  }

  protected function generatePagamentoData($pagamento)
  {
    $std = new stdClass();
    $paymentCode = str_pad((string) ($pagamento['tPag'] ?? ''), 2, '0', STR_PAD_LEFT);
    if ($paymentCode === '90' || (int) ($this->data['finalidade'] ?? 1) === 4) {
      $std->tPag = '90';
      $std->vPag = '0.00';

      return $std;
    }

    if (isset($pagamento['indPag']) && in_array((int) $pagamento['indPag'], [0, 1], true)) {
      $std->indPag = (int) $pagamento['indPag'];
    }
    $std->tPag = $paymentCode;
    $std->vPag = number_format((float) $pagamento['valorpago'], 2, '.', '');

    if (in_array($paymentCode, self::$cardPaymentCodes, true)) {
      // Pagamento não integrado à automação: credenciadora, bandeira e
      // autorização só vão ao XML quando o cliente informa.
      $std->tpIntegra = 2;
      if (!empty($pagamento['cnpj_credenciadora'])) {
        $std->CNPJ = UtilsController::soNumero((string) $pagamento['cnpj_credenciadora']);
      }
      if (!empty($pagamento['bandeira'])) {
        $std->tBand = (string) $pagamento['bandeira'];
      }
      if (!empty($pagamento['autorizacao'])) {
        $std->cAut = (string) $pagamento['autorizacao'];
      }
    }

    return $std;
  }

  protected function generateFaturaData()
  {
    $std = new stdClass();
    if (!$this->isNoPayment() && (float) ($this->data['troco'] ?? 0) > 0) {
      $std->vTroco = number_format((float) $this->data['troco'], 2, '.', '');
    }

    return $std;
  }

  protected function isNoPayment(): bool
  {
    return count($this->pagamentos) === 1
      && str_pad((string) ($this->pagamentos[0]['tPag'] ?? ''), 2, '0', STR_PAD_LEFT) === '90';
  }

  /**
   * Grupo ICMSSN (Simples Nacional) a partir dos campos do produto. O
   * percentual de crédito (pCredSN) é o da empresa no Simples e precisa vir
   * no payload: não há valor padrão.
   */
  protected function buildIcmssn(array $produto, int $item, string $csosn, float $baseCalculo): stdClass
  {
    $std = new stdClass();
    $std->item = $item;
    $std->orig = $produto['origem'] ?? 0;
    $std->CSOSN = $csosn;

    $credit = static function () use ($produto, $item, $csosn): float {
      $rate = $produto['aliquota_credito'] ?? null;
      if (!is_numeric($rate) || (float) $rate <= 0) {
        throw new \InvalidArgumentException(
          "Produto {$item}: CSOSN {$csosn} exige aliquota_credito (percentual de crédito do Simples Nacional da empresa)."
        );
      }

      return (float) $rate;
    };
    $applyCredit = static function (stdClass $std, float $rate) use ($baseCalculo): void {
      $std->pCredSN = $rate;
      $std->vCredICMSSN = number_format($baseCalculo * ($rate / 100), 2, '.', '');
    };
    $applySt = static function (stdClass $std) use ($produto): void {
      $std->modBCST = $produto['mod_bc_st'] ?? 4;
      $std->pMVAST = $produto['mva'] ?? 0.00;
      $std->pRedBCST = $produto['reducao_st'] ?? 0.00;
      $std->vBCST = $produto['base_st'] ?? 0.00;
      $std->pICMSST = $produto['aliquota_st'] ?? 0.00;
      $std->vICMSST = $produto['valor_st'] ?? 0.00;
    };

    switch ($csosn) {
      case '101':
        $applyCredit($std, $credit());
        break;

      case '102':
      case '103':
      case '300':
      case '400':
        break;

      case '201':
        $applySt($std);
        $applyCredit($std, $credit());
        break;

      case '202':
      case '203':
        $applySt($std);
        break;

      case '500':
        $std->vBCSTRet = $produto['base_retida'] ?? 0.00;
        $std->pST = $produto['aliquota_st_retida'] ?? 0.00;
        $std->vICMSSTRet = $produto['valor_st_retido'] ?? 0.00;
        break;

      case '900':
        $std->modBC = $produto['mod_bc_icms'] ?? 0;
        $std->vBC = number_format($baseCalculo, 2, '.', '');
        $std->pRedBC = $produto['reducao'] ?? 0.00;
        $std->pICMS = $produto['aliquota_icms'] ?? 0.00;
        $std->vICMS = number_format($baseCalculo * ((float) $std->pICMS / 100), 2, '.', '');
        if (($produto['st'] ?? false) === true) {
          $applySt($std);
        }
        if (is_numeric($produto['aliquota_credito'] ?? null) && (float) $produto['aliquota_credito'] > 0) {
          $applyCredit($std, (float) $produto['aliquota_credito']);
        }
        break;
    }

    return $std;
  }
}
