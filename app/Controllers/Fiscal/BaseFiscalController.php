<?php

namespace App\Controllers\Fiscal;

use App\Controllers\UtilsController;
use App\Controllers\Fiscal\Concerns\BuildsSharedTags;
use App\Controllers\Fiscal\Concerns\DescribesEmissionErrors;
use App\Controllers\Fiscal\Concerns\HandlesSefazAuthorizationResponse;
use App\Controllers\Fiscal\Concerns\ReadsSefazEventResult;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Models\CompanyModel;
use App\Models\EmissoesEventosModel;
use App\Models\EmissoesModel;
use App\Services\Fiscal\DocumentPdf;
use App\Services\Fiscal\FiscalMath;
use App\Services\Fiscal\SefazTools;
use NFePHP\Common\Keys;
use NFePHP\DA\NFe\Daevento;
use NFePHP\DA\NFe\Danfe;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Factories\Contingency;
use NFePHP\NFe\Make;
use stdClass;

abstract class BaseFiscalController
{
  use HandlesSefazAuthorizationResponse;
  use ReadsSefazEventResult;
  use DescribesEmissionErrors;
  use BuildsSharedTags;

  protected $nfe;
  protected $tools;
  protected $currentXML;
  protected $currentPDF;
  protected $numero;
  protected $serie;
  protected $ambiente;
  protected $company;
  protected $modo_emissao = 1;
  /** dhCont da contingência SVC (modoEmissao 6/7). */
  protected $dataContingencia;
  protected $currentChave;
  protected $dataEmissao;
  protected $total_produtos = 0;
  protected $produtos = [];
  protected $pagamentos = [];
  protected $baseCalculo = 0;
  protected $baseTotalIcms = 0;
  protected $origem = 0;
  protected $totalIcms = 0;
  protected $valorIcms = 0;
  protected $data;
  protected $numeroProtocolo;
  protected $status;
  protected $currentData;
  protected $warnings = [];
  protected $response;
  protected $mod = 55;
  protected $tipoCliente = 'PJ';
  protected $indIEDest = 9;
  protected $aliquotaIbsEstadual = 0.00;
  protected $aliquotaIbsMunicipal = 0.00;
  protected $aliquotaCbs = 0.00;
  protected $totalIBS = 0.00;
  protected $totalIBSUF = 0.00;
  protected $totalIBSMun = 0.00;
  protected $totalCBS = 0.00;
  protected $baseIBS = 0.00;
  protected $totalPIS = 0.00;
  protected $totalCOFINS = 0.00;
  protected $totalIPI = 0.00;
  protected $totalImposto = 0.00;
  protected $totalImpostoProduto = 0.00;
  protected $totalFrete = 0.00;
  protected $modalidadeFrete = 9;
  protected $totalDesconto = 0;
  protected $receiptPollAttempts = 0;
  protected $receiptNumber;
  protected const MAX_RECEIPT_POLLS = 5;
  protected const VALID_NFE_PURPOSES = [1, 2, 3, 4];
  protected const VALID_PRESENCE_INDICATORS = [0, 1, 2, 3, 4, 5, 9];
  /** 1 normal, 6 SVC-AN, 7 SVC-RS. FS-IA, EPEC e FS-DA (2, 4, 5) exigem fluxos que a API não tem. */
  protected const VALID_EMISSION_MODES = [1, 6, 7];

  public function __construct($data = null)
  {
    if ($data) {
      $this->data = $data;

      try {
        $this->validateEmissionData($data);
        $this->initializeFromData($data);
      } catch (HttpException $exception) {
        throw $exception;
      } catch (\InvalidArgumentException $exception) {
        throw new HttpException(
          'Dados inválidos para emissão da NF-e.',
          422,
          ['error_tags' => [$exception->getMessage()], 'etapa' => 'validação']
        );
      } catch (\Throwable $exception) {
        $this->logEmissionException($exception, 'inicialização');
        throw new HttpException(
          'Não foi possível preparar a emissão da NF-e.',
          500,
          [
            'error_tags' => $this->emissionErrorTags($exception, 'inicialização'),
            'etapa' => 'inicialização',
          ]
        );
      }
    }
  }

  /**
   * Carrega a empresa, configura ambiente/serie/numero/CSC e inicializa Tools.
   * Retorna false caso a empresa não seja encontrada.
   */
  protected function bootstrapCompanyAndToolsByCnpj($cnpj)
  {
    $companyModel = new CompanyModel();
    $company = $companyModel->find([
      "cnpj" => UtilsController::soNumero($cnpj)
    ]);

    if (!$company) {
      return false;
    }

    $this->company = new CompanyModel($company[0]['id']);
    $this->ambiente = max(1, (int) $this->company->getTpamb());
    $isProduction = $this->ambiente === 1;
    // Valores de referência para validação e pré-visualização; a emissão relê
    // série e número com a numeração travada.
    $this->serie = $isProduction ? $this->company->getSerie_nfe() : $this->company->getSerie_nfe_homologacao();
    $this->numero = $isProduction ? $this->company->getNumero_nfe() : $this->company->getNumero_nfe_homologacao();
    if (isset($this->data['produtos'])) {
      $this->validateIssuerConfiguration();
    }

    // Para emissão, dataEmissao é relevante; para cancelamento/CCe, não atrapalha.
    if (empty($this->dataEmissao)) {
      $this->dataEmissao = (new \DateTime('now'))->format('Y-m-d\TH:i:sP');
    }

    $this->tools = SefazTools::create($this->company, (int) $this->mod, (int) $this->ambiente, $this->svcContingency());

    return true;
  }

  /** Contingência SVC (6 = SVC-AN, 7 = SVC-RS): a NFePHP envia ao autorizador virtual e ajusta tpEmis/dhCont/xJust. */
  protected function svcContingency(): ?Contingency
  {
    $mode = (int) $this->modo_emissao;
    if (!in_array($mode, [6, 7], true)) {
      return null;
    }

    $uf = strtoupper((string) $this->company->getUf());
    $contingency = new Contingency();
    $contingency->activate($uf, (string) ($this->data['justificativa_contingencia'] ?? ''));

    if ((int) $contingency->tpEmis !== $mode) {
      $expected = (int) $contingency->tpEmis === 6 ? 'SVC-AN (modoEmissao 6)' : 'SVC-RS (modoEmissao 7)';
      throw new HttpException(
        'Contingência incompatível com a UF do emitente.',
        422,
        ['error_tags' => ["modoEmissao: para emitentes de {$uf} a contingência é {$expected}."], 'etapa' => 'validação']
      );
    }
    $this->dataContingencia = date('Y-m-d\TH:i:sP', (int) $contingency->timestamp);

    return $contingency;
  }

  /**
   * Inicializa o controller com os dados recebidos
   */
  protected function initializeFromData($data)
  {
    $data['cliente']['tipo_documento'] = strtoupper(trim((string) $data['cliente']['tipo_documento']));
    $this->tipoCliente = $data['cliente']['tipo_documento'] === 'CPF' ? 'PF' : 'PJ';

    if ($this->tipoCliente === 'PF') {
      $this->indIEDest = 9;
    }

    if ($this->tipoCliente === 'PJ') {
      $this->indIEDest = isset($data['cliente']['inscricao_estadual']) && !empty($data['cliente']['inscricao_estadual']) ?
        $data['cliente']['tipo_icms'] ?? 1
        : 9;
    }

    $this->nfe = new Make(10);
    $this->data = $data;

    if (!isset($data['cnpj']) || empty($data['cnpj'])) {
      throw new \Exception('CNPJ da empresa não informado');
    }

    // Antes de criar o cliente da SEFAZ: a contingência SVC muda o autorizador.
    $this->modo_emissao = (int) ($data['modoEmissao'] ?? 1);

    if ($this->bootstrapCompanyAndToolsByCnpj($data['cnpj']) === false) {
      throw new HttpException('Empresa não encontrada.', 404);
    }

    $this->validateEmissionContext($data);

    $this->produtos = isset($data['produtos']) ? $data['produtos'] : [];

    $this->baseCalculo = floatval($this->data['total'] ?? 0) + floatval($this->data['total_acrescimo'] ?? 0) + floatval($this->data['total_frete'] ?? 0) - floatval($this->data['total_desconto'] ?? 0);

    if (isset($this->data['fiscal'])) {
      if (isset($this->data['fiscal']['aliquota_ibs_estadual'])) {
        $this->aliquotaIbsEstadual = floatval($this->data['fiscal']['aliquota_ibs_estadual']);
      }

      if (isset($this->data['fiscal']['aliquota_ibs_municipal'])) {
        $this->aliquotaIbsMunicipal = floatval($this->data['fiscal']['aliquota_ibs_municipal']);
      }

      if (isset($this->data['fiscal']['aliquota_cbs'])) {
        $this->aliquotaCbs = floatval($this->data['fiscal']['aliquota_cbs']);
      }
    }

    $this->pagamentos = isset($data['pagamentos']) ? $this->mapearPagamentos($data['pagamentos']) : [];
  }

  protected function validateIssuerConfiguration(): void
  {
    $errors = [];
    if (!is_numeric($this->serie) || (int) $this->serie < 0) {
      $errors[] = 'Série da NF-e não configurada para o ambiente do emitente.';
    }
    if (!is_numeric($this->numero) || (int) $this->numero <= 0) {
      $errors[] = 'Próximo número da NF-e não configurado para o ambiente do emitente.';
    }
    if (!preg_match('/^\d{7}$/', (string) $this->company->getCodigo_municipio())) {
      $errors[] = 'Código IBGE do município do emitente não configurado.';
    }
    if (!preg_match('/^\d{2}$/', (string) $this->company->getCodigo_uf())) {
      $errors[] = 'Código IBGE da UF do emitente não configurado.';
    }
    if (trim((string) $this->company->getCertificado()) === '') {
      $errors[] = 'Certificado do emitente não configurado.';
    }

    if ($errors !== []) {
      throw new HttpException(
        'Configuração fiscal do emitente incompleta.',
        422,
        ['error_tags' => $errors, 'etapa' => 'configuração do emitente']
      );
    }
  }

  protected function normalizeNfeKey(string $key): string
  {
    return UtilsController::soNumero($key);
  }

  protected function referencedNfeKeys(array $data): array
  {
    $references = [];
    if (isset($data['nota_referencia']) && is_scalar($data['nota_referencia'])) {
      $references[] = $data['nota_referencia'];
    }
    if (isset($data['notas_referenciadas']) && is_array($data['notas_referenciadas'])) {
      $references = array_merge($references, $data['notas_referenciadas']);
    }

    $normalized = [];
    foreach ($references as $reference) {
      if (!is_scalar($reference)) {
        continue;
      }
      $key = $this->normalizeNfeKey((string) $reference);
      if (preg_match('/^\d{44}$/', $key)) {
        $normalized[$key] = $key;
      }
    }

    return array_values($normalized);
  }

  /**
   * Decide se o grupo NFref é obrigatório a partir da finalidade (finNFe),
   * que é o critério usado pelas regras de validação da SEFAZ, e não do CFOP.
   * Retorno de conserto (5916/6916) com finalidade normal pode ser emitido
   * sem referência; se a chave vier, ela é validada e serializada em refNFe.
   */
  protected function referenceRequirementReason(array $data): ?string
  {
    $finalidade = $data['finalidade'] ?? 1;
    if (!is_numeric($finalidade)) {
      return null;
    }

    return match ((int) $finalidade) {
      2 => 'NF-e complementar (finalidade 2) exige a nota referenciada.',
      4 => 'NF-e de devolução (finalidade 4) exige o documento fiscal referenciado.',
      default => null,
    };
  }

  protected function validateEmissionData(array $data): void
  {
    $errors = [];

    foreach (['cnpj', 'cfop', 'cliente', 'produtos', 'total', 'pagamentos'] as $field) {
      if (!array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === []) {
        $errors[] = "{$field}: campo obrigatório.";
      }
    }

    $cnpj = UtilsController::soNumero((string) ($data['cnpj'] ?? ''));
    if ($cnpj !== '' && !preg_match('/^\d{14}$/', $cnpj)) {
      $errors[] = 'cnpj: informe os 14 dígitos do CNPJ do emitente.';
    }

    if (isset($data['cfop']) && !preg_match('/^[1-7]\d{3}$/', (string) $data['cfop'])) {
      $errors[] = 'cfop: informe um CFOP válido com 4 dígitos.';
    }

    $emissionMode = (int) ($data['modoEmissao'] ?? 1);
    if (isset($data['modoEmissao']) && !in_array($emissionMode, self::VALID_EMISSION_MODES, true)) {
      $errors[] = 'modoEmissao: use 1 (normal), 6 (contingência SVC-AN) ou 7 (contingência SVC-RS).';
    }
    if (in_array($emissionMode, [6, 7], true)) {
      $justification = trim((string) ($data['justificativa_contingencia'] ?? ''));
      if (mb_strlen($justification) < 15 || mb_strlen($justification) > 256) {
        $errors[] = 'justificativa_contingencia: obrigatória na contingência SVC, com 15 a 256 caracteres.';
      }
    }

    if (isset($data['finalidade']) && (!is_numeric($data['finalidade']) || !in_array((int) $data['finalidade'], self::VALID_NFE_PURPOSES, true))) {
      $errors[] = 'finalidade: use 1, 2, 3 ou 4.';
    }

    if (isset($data['indicador_presenca']) && (!is_numeric($data['indicador_presenca']) || !in_array((int) $data['indicador_presenca'], self::VALID_PRESENCE_INDICATORS, true))) {
      $errors[] = 'indicador_presenca: use 0, 1, 2, 3, 4, 5 ou 9.';
    }

    if (isset($data['modalidade_frete']) && !in_array((int) $data['modalidade_frete'], [0, 1, 2, 3, 4, 9], true)) {
      $errors[] = 'modalidade_frete: use 0, 1, 2, 3, 4 ou 9.';
    }

    $referencesToValidate = [];
    if (array_key_exists('nota_referencia', $data) && $data['nota_referencia'] !== null) {
      if (!is_scalar($data['nota_referencia'])) {
        $errors[] = 'nota_referencia: deve ser uma chave de NF-e.';
      } elseif (trim((string) $data['nota_referencia']) !== '') {
        $referencesToValidate['nota_referencia'] = $data['nota_referencia'];
      }
    }
    if (isset($data['notas_referenciadas'])) {
      if (!is_array($data['notas_referenciadas'])) {
        $errors[] = 'notas_referenciadas: deve ser uma lista de chaves de NF-e.';
      } else {
        foreach ($data['notas_referenciadas'] as $index => $chaveReferenciada) {
          $referencesToValidate["notas_referenciadas[{$index}]"] = $chaveReferenciada;
        }
      }
    }
    foreach ($referencesToValidate as $path => $reference) {
      if (!is_scalar($reference) || !preg_match('/^\d{44}$/', $this->normalizeNfeKey((string) $reference))) {
        $errors[] = "{$path}: informe uma chave de NF-e com 44 dígitos.";
      }
    }
    $referenceRequirement = $this->referenceRequirementReason($data);
    if ($referenceRequirement !== null && $referencesToValidate === []) {
      $errors[] = "nota_referencia: {$referenceRequirement} Informe ao menos uma chave de NF-e com 44 dígitos.";
    }

    $cliente = $data['cliente'] ?? null;
    if (!is_array($cliente)) {
      if (array_key_exists('cliente', $data)) {
        $errors[] = 'cliente: deve ser um objeto.';
      }
    } else {
      foreach (['nome', 'tipo_documento', 'documento', 'endereco'] as $field) {
        if (!array_key_exists($field, $cliente) || $cliente[$field] === '' || $cliente[$field] === []) {
          $errors[] = "cliente.{$field}: campo obrigatório.";
        }
      }

      $tipoDocumento = strtoupper(trim((string) ($cliente['tipo_documento'] ?? '')));
      if ($tipoDocumento !== '' && !in_array($tipoDocumento, ['CPF', 'CNPJ'], true)) {
        $errors[] = 'cliente.tipo_documento: use CPF ou CNPJ.';
      }

      $documento = UtilsController::soNumero((string) ($cliente['documento'] ?? ''));
      $documentLength = $tipoDocumento === 'CPF' ? 11 : ($tipoDocumento === 'CNPJ' ? 14 : null);
      if ($documentLength !== null && !preg_match('/^\d{' . $documentLength . '}$/', $documento)) {
        $errors[] = "cliente.documento: deve conter {$documentLength} dígitos para {$tipoDocumento}.";
      }

      $endereco = $cliente['endereco'] ?? null;
      if (!is_array($endereco)) {
        if (array_key_exists('endereco', $cliente)) {
          $errors[] = 'cliente.endereco: deve ser um objeto.';
        }
      } else {
        foreach (['logradouro', 'numero', 'bairro', 'codigo_municipio', 'municipio', 'uf', 'cep'] as $field) {
          if (!array_key_exists($field, $endereco) || trim((string) $endereco[$field]) === '') {
            $errors[] = "cliente.endereco.{$field}: campo obrigatório.";
          }
        }

        if (isset($endereco['uf']) && !preg_match('/^[A-Za-z]{2}$/', (string) $endereco['uf'])) {
          $errors[] = 'cliente.endereco.uf: informe a sigla da UF com 2 letras.';
        }
        if (isset($endereco['codigo_municipio']) && !preg_match('/^\d{7}$/', (string) $endereco['codigo_municipio'])) {
          $errors[] = 'cliente.endereco.codigo_municipio: informe o código IBGE com 7 dígitos.';
        }
        if (isset($endereco['cep']) && !preg_match('/^\d{8}$/', UtilsController::soNumero((string) $endereco['cep']))) {
          $errors[] = 'cliente.endereco.cep: informe um CEP com 8 dígitos.';
        }
      }
    }

    $productsTotal = 0.0;
    $productsFreight = 0.0;
    $hasItemFreight = false;
    $products = $data['produtos'] ?? null;
    if (!is_array($products)) {
      if (array_key_exists('produtos', $data)) {
        $errors[] = 'produtos: deve ser uma lista.';
      }
    } else {
      foreach ($products as $index => $product) {
        $path = "produtos[{$index}]";
        if (!is_array($product)) {
          $errors[] = "{$path}: deve ser um objeto.";
          continue;
        }

        foreach (['codigo', 'ean', 'descricao', 'ncm', 'cfop', 'unidade', 'quantidade', 'valor', 'total', 'origem'] as $field) {
          if (!array_key_exists($field, $product) || $product[$field] === '') {
            $errors[] = "{$path}.{$field}: campo obrigatório.";
          }
        }

        if (isset($product['ncm']) && !preg_match('/^\d{8}$/', UtilsController::soNumero((string) $product['ncm']))) {
          $errors[] = "{$path}.ncm: informe um NCM com 8 dígitos.";
        }
        if (isset($product['cfop']) && !preg_match('/^[1-7]\d{3}$/', (string) $product['cfop'])) {
          $errors[] = "{$path}.cfop: informe um CFOP válido com 4 dígitos.";
        }
        if (isset($product['quantidade']) && (!is_numeric($product['quantidade']) || (float) $product['quantidade'] <= 0)) {
          $errors[] = "{$path}.quantidade: deve ser maior que zero.";
        }
        foreach (['valor', 'total', 'desconto', 'frete', 'outras_despesas'] as $field) {
          if (isset($product[$field]) && (!is_numeric($product[$field]) || (float) $product[$field] < 0)) {
            $errors[] = "{$path}.{$field}: deve ser um número maior ou igual a zero.";
          }
        }
        array_push($errors, ...UtilsController::pisCofinsCstErrors($product, $path));

        if (is_numeric($product['quantidade'] ?? null) && is_numeric($product['valor'] ?? null) && is_numeric($product['total'] ?? null)) {
          $expected = round((float) $product['quantidade'] * (float) $product['valor'], 2);
          if (abs($expected - (float) $product['total']) > 0.01) {
            $errors[] = sprintf(
              '%s.total: esperado %.2f (quantidade × valor), recebido %.2f.',
              $path,
              $expected,
              (float) $product['total']
            );
          }
          $productsTotal += (float) $product['total'];
        }

        if (is_numeric($product['frete'] ?? null) && (float) $product['frete'] > 0) {
          $hasItemFreight = true;
          $productsFreight += (float) $product['frete'];
        }
      }
    }

    if (isset($data['total_frete']) && !is_numeric($data['total_frete'])) {
      $errors[] = 'total_frete: deve ser numérico.';
    } elseif ($hasItemFreight && (float) ($data['total_frete'] ?? 0) > 0 && abs($productsFreight - (float) $data['total_frete']) > 0.01) {
      $errors[] = sprintf(
        'total_frete: a soma do frete dos produtos é %.2f, mas foi informado %.2f. Informe o frete por produto ou só o total.',
        $productsFreight,
        (float) $data['total_frete']
      );
    }

    if (isset($data['total']) && !is_numeric($data['total'])) {
      $errors[] = 'total: deve ser numérico.';
    } elseif (is_numeric($data['total'] ?? null) && $productsTotal > 0 && abs($productsTotal - (float) $data['total']) > 0.01) {
      $errors[] = sprintf('total: a soma dos produtos é %.2f, mas foi informado %.2f.', $productsTotal, (float) $data['total']);
    }

    $paymentsTotal = 0.0;
    $payments = $data['pagamentos'] ?? null;
    $noPaymentIndexes = [];
    if (!is_array($payments)) {
      if (array_key_exists('pagamentos', $data)) {
        $errors[] = 'pagamentos: deve ser uma lista.';
      }
    } else {
      foreach ($payments as $index => $payment) {
        $path = "pagamentos[{$index}]";
        if (!is_array($payment)) {
          $errors[] = "{$path}: deve ser um objeto.";
          continue;
        }
        if (!isset($payment['codigo'])) {
          $errors[] = "{$path}.codigo: campo obrigatório.";
        } elseif (!is_scalar($payment['codigo'])) {
          $errors[] = "{$path}.codigo: informe um código SEFAZ com 2 dígitos.";
        } else {
          $paymentDigits = UtilsController::soNumero((string) $payment['codigo']);
          if (!preg_match('/^\d{1,2}$/', $paymentDigits)) {
            $errors[] = "{$path}.codigo: informe um código SEFAZ com 2 dígitos.";
          } else {
            $paymentCode = str_pad($paymentDigits, 2, '0', STR_PAD_LEFT);
            if ($paymentCode === '90') {
              $noPaymentIndexes[] = $index;
            }
          }
        }
        if (!isset($payment['valorpago'])) {
          $errors[] = "{$path}.valorpago: campo obrigatório.";
        } elseif (!is_numeric($payment['valorpago']) || (float) $payment['valorpago'] < 0) {
          $errors[] = "{$path}.valorpago: deve ser um número maior ou igual a zero.";
        } else {
          $paymentsTotal += (float) $payment['valorpago'];
        }
        $errors = array_merge($errors, $this->cardDetailErrors($payment, $path));
      }
    }

    if ($noPaymentIndexes !== []) {
      if (count($payments) !== 1 || count($noPaymentIndexes) !== 1) {
        $errors[] = 'pagamentos: a forma 90 - Sem pagamento deve ser informada sozinha.';
      }
      $noPayment = $payments[$noPaymentIndexes[0]] ?? [];
      if (abs((float) ($noPayment['valorpago'] ?? 0)) > 0.009) {
        $errors[] = 'pagamentos: a forma 90 - Sem pagamento exige valor pago igual a zero.';
      }
      if (abs((float) ($data['troco'] ?? 0)) > 0.009) {
        $errors[] = 'troco: não deve ser informado para a forma 90 - Sem pagamento.';
      }
    }

    if (isset($data['total_pago']) && is_numeric($data['total_pago']) && abs($paymentsTotal - (float) $data['total_pago']) > 0.01) {
      $errors[] = sprintf(
        'total_pago: a soma dos pagamentos é %.2f, mas foi informado %.2f.',
        $paymentsTotal,
        (float) $data['total_pago']
      );
    }

    if ($errors !== []) {
      throw new HttpException(
        'Dados inválidos para emissão da NF-e.',
        422,
        ['error_tags' => array_values(array_unique($errors)), 'etapa' => 'validação']
      );
    }
  }

  protected function validateEmissionContext(array $data): void
  {
    $errors = [];
    $issuerUf = strtoupper((string) $this->company->getUf());
    $recipientUf = strtoupper((string) ($data['cliente']['endereco']['uf'] ?? ''));
    $cfops = [['path' => 'cfop', 'value' => $data['cfop'] ?? null]];

    foreach ($data['produtos'] as $index => $product) {
      $cfops[] = [
        'path' => "produtos[{$index}].cfop",
        'value' => is_array($product) ? ($product['cfop'] ?? null) : null,
      ];
    }

    foreach ($cfops as $cfopData) {
      $cfop = (string) $cfopData['value'];
      $firstDigit = substr($cfop, 0, 1);
      if ($issuerUf !== '' && $recipientUf !== '' && $issuerUf !== $recipientUf && $firstDigit === '5') {
        $errors[] = sprintf(
          '%s: CFOP %s é de operação interna, mas o emitente é de %s e o destinatário é de %s. Use um CFOP iniciado por 6.',
          $cfopData['path'],
          $cfop,
          $issuerUf,
          $recipientUf
        );
      } elseif ($issuerUf === $recipientUf && $firstDigit === '6') {
        $errors[] = sprintf(
          '%s: CFOP %s é interestadual, mas emitente e destinatário são de %s. Use um CFOP iniciado por 5.',
          $cfopData['path'],
          $cfop,
          $issuerUf
        );
      }
    }

    $crt = (int) $this->company->getCrt();
    foreach ($data['produtos'] as $index => $product) {
      if (!is_array($product)) {
        continue;
      }

      if ($crt === 1 && array_key_exists('cst_icms', $product) && !UtilsController::validaCSOSN($product['cst_icms'])) {
        $errors[] = sprintf(
          'produtos[%d].cst_icms: CSOSN %s inválido para CRT 1. Use 101, 102, 103, 201, 202, 203, 300, 400, 500 ou 900.',
          $index,
          (string) $product['cst_icms']
        );
      }

      if (
        $crt === 1
        && in_array((string) ($product['cst_icms'] ?? ''), ['101', '201'], true)
        && (!is_numeric($product['aliquota_credito'] ?? null) || (float) $product['aliquota_credito'] <= 0)
      ) {
        $errors[] = sprintf(
          'produtos[%d].aliquota_credito: CSOSN %s exige o percentual de crédito do Simples Nacional da empresa (pCredSN).',
          $index,
          (string) $product['cst_icms']
        );
      }

      if ($crt === 4 && array_key_exists('csosn', $product) && !in_array((string) $product['csosn'], ['102', '103', '300', '400', '500'], true)) {
        $errors[] = sprintf(
          'produtos[%d].csosn: valor %s inválido para CRT 4. Use 102, 103, 300, 400 ou 500.',
          $index,
          (string) $product['csosn']
        );
      }
    }

    if ($errors !== []) {
      throw new HttpException(
        'Dados fiscais incompatíveis com a operação.',
        422,
        ['error_tags' => array_values(array_unique($errors)), 'etapa' => 'validação fiscal']
      );
    }
  }

  /**
   * Método abstrato para processamento dos impostos específicos de cada regime
   * Cada controller filho deve implementar sua própria lógica
   */
  abstract protected function processarImpostosProduto($produto, $index);

  /**
   * Cria a NFe chamando o método abstrato de impostos para cada produto
   */
  public function createNfe($onlyPreview = false)
  {
    if (empty($this->data) || !isset($this->data['cnpj']) || !isset($this->data['cliente'])) {
      JsonResponse::error('Payload inválido para emissão de NF-e.', 400);
      return;
    }

    $stage = 'montagem das tags';

    try {
      if ($onlyPreview) {
        // A pré-visualização não consome número nem fala com a SEFAZ.
        $this->montarXml();
        $stage = 'geração da pré-visualização';
        $this->processarPreview();
        return;
      }

      $this->emitirComNumeracao(fn() => $this->montarXml(), $stage);
    } catch (HttpException $e) {
      if ($e->status() >= 500) {
        $this->logEmissionException($e, $stage);
      }
      JsonResponse::error($e->getMessage(), $e->status(), $e->context());
    } catch (\Throwable $e) {
      $this->logEmissionException($e, $stage);
      $isPayloadError = $e instanceof \InvalidArgumentException
        && in_array($stage, ['montagem das tags', 'geração da pré-visualização'], true);
      $isSefazError = in_array($stage, [
        'conferência de emissões pendentes',
        'comunicação com a SEFAZ',
        'consulta após falha de comunicação',
        'leitura da resposta da SEFAZ',
        'processamento da resposta da SEFAZ',
      ], true);

      $status = $isPayloadError ? 422 : ($isSefazError ? 502 : 500);
      $message = $isPayloadError
        ? 'Não foi possível montar a NF-e com os dados informados.'
        : ($isSefazError ? 'Não foi possível concluir a comunicação com a SEFAZ.' : 'Não foi possível emitir a NF-e.');

      JsonResponse::error($message, $status, [
        'error_tags' => $this->emissionErrorTags($e, $stage),
        'etapa' => $stage,
      ]);
    }
  }

  protected function documentType(): string
  {
    return 'NFE';
  }

  /** Monta o XML (sem assinatura) com a série e o número atuais. */
  protected function montarXml(): void
  {
    $this->nfe = new Make(10);
    $this->gerarCodigoNumerico();
    $this->montaChave();

    $std = new stdClass();
    $std->versao = '4.00';
    $this->nfe->taginfNFe($std);
    $this->nfe->tagide($this->generateIdeData($this->data));
    $this->nfe->tagemit($this->generateDataCompany());
    $this->nfe->tagenderEmit($this->generateDataAddress());
    $this->nfe->tagdest($this->generateClientData($this->data));
    $this->nfe->tagenderDest($this->generateClientAddressData($this->data['cliente']['endereco']));

    $fretes = $this->freteDosItens();
    foreach ($this->produtos as $index => $produto) {
      $produto['frete'] = $fretes[$index] ?? 0.0;

      $this->baseCalculo = max(
        0,
        FiscalMath::itemTotal($produto['quantidade'], $produto['valor'])
        - FiscalMath::money($produto['desconto'] ?? 0)
        + $produto['frete']
        + FiscalMath::money($produto['outras_despesas'] ?? 0)
      );
      $this->origem = $produto['origem'];

      $this->nfe->tagprod($this->generateProductData($produto, $index + 1));

      if (isset($produto['informacoes_adicionais']) && !empty($produto['informacoes_adicionais'])) {
        $this->nfe->taginfAdProd($this->generateProdutoInfoAdicional($produto, $index + 1));
      }

      $this->processarImpostosProduto($produto, $index);

      $this->nfe->tagimposto($this->generateImpostoData($produto, $index + 1));
      $this->totalImpostoProduto = 0;
    }

    // Totais calculados pela NFePHP a partir dos itens já arredondados:
    // vProd, vFrete, vDesc, vOutro, ICMS/ST/FCP, IPI, PIS/COFINS e vNF.
    $this->nfe->tagICMSTot(new stdClass());

    if (isset($this->data['observacao']) && !empty(trim($this->data['observacao']))) {
      $this->nfe->taginfAdic($this->generateIcmsInfo($this->data));
    }

    foreach ($this->referencedNfeKeys($this->data) as $referencia) {
      $this->nfe->tagrefNFe($this->generateReferencia($referencia));
    }

    $this->nfe->taginfRespTec($this->generateResponsavelTecnico());
    $this->nfe->tagtransp($this->generateFreteData($this->data));

    if ($this->modalidadeFrete !== 9 && isset($this->data['transportadora'])) {
      $this->nfe->tagtransporta($this->generateTransportadoraData($this->data['transportadora']));

      if (isset($this->data['transportadora']['veiculo'])) {
        $this->nfe->tagveicTransp($this->generateVeiculoData($this->data['transportadora']['veiculo']));
      }
    }

    $this->nfe->tagvol($this->generateVolumeData($this->data));

    $this->nfe->tagpag($this->generateFaturaData());
    $autXml = $this->generateAutXMLData($this->data);
    if ($autXml !== null) {
      $this->nfe->tagautXML($autXml);
    }

    foreach ($this->pagamentos as $pagamento) {
      $this->nfe->tagdetPag($this->generatePagamentoData($pagamento));
    }

    $this->currentXML = $this->nfe->getXML();

    if ($this->currentXML === '' || $this->nfeErrors() !== []) {
      throw new \InvalidArgumentException('O XML da NF-e não pôde ser gerado com os dados informados.');
    }
    $this->currentChave = $this->nfe->getChave();
  }

  /**
   * Frete de cada item: o informado por produto ou o total_frete rateado pelo
   * valor dos itens, em centavos, sem sobra nem falta.
   *
   * @return array<int, float>
   */
  protected function freteDosItens(): array
  {
    $explicit = [];
    $weights = [];
    foreach ($this->produtos as $index => $produto) {
      $explicit[$index] = FiscalMath::money($produto['frete'] ?? 0);
      $weights[$index] = FiscalMath::itemTotal($produto['quantidade'], $produto['valor']);
    }

    if (array_sum($explicit) > 0) {
      return $explicit;
    }

    return FiscalMath::allocate($this->data['total_frete'] ?? 0, $weights);
  }

  /**
   * Cancela uma NFe
   */
  public function cancelNfe($data)
  {
    try {
      foreach (['cnpj', 'chave', 'justificativa'] as $field) {
        if (empty($data[$field])) {
          JsonResponse::error("Campo obrigatório: {$field}", 422);
          return;
        }
      }

      if (mb_strlen(trim($data['justificativa'])) < 15) {
        JsonResponse::error('Justificativa deve ter no mínimo 15 caracteres.', 422);
        return;
      }

      if ($this->bootstrapCompanyAndToolsByCnpj($data['cnpj']) === false) {
        JsonResponse::error('Empresa não encontrada.', 404);
        return;
      }

      $emissoesModel = new EmissoesModel($data['chave']);
      $emissao = $emissoesModel->getCurrent();
      if ($emissao->tipo !== 'NFE') {
        JsonResponse::error('A chave informada não pertence a uma NF-e.', 422);
        return;
      }

      $response = $this->tools->sefazCancela($emissao->chave, $data['justificativa'], $emissao->protocolo);
      $stdCl = new Standardize();
      $result = $this->sefazEventResult($stdCl->toStd($response));

      if (in_array($result->cStat, self::CANCEL_SUCCESS_STATUSES, true)) {
        $xmlProtocolado = Complements::toAuthorize($this->tools->lastRequest, $response);
        $protocoloCancelamento = $result->nProt;

        $danfe = new Danfe($emissao->xml);
        $danfe->setCancelFlag(true);
        $pdf = $danfe->render();
        $link = UtilsController::uploadPdf($pdf, $emissao->chave);

        $this->salvarEvento([
          "chave" => $emissao->chave,
          "tipo" => "CANCELAMENTO",
          "link" => $link,
          "xml" => $xmlProtocolado,
          "protocolo" => $protocoloCancelamento
        ]);

        JsonResponse::send([
          "chave" => $emissao->chave,
          "avisos" => [],
          "protocolo" => $protocoloCancelamento,
          "link" => UtilsController::publicUrl($link),
          "xml" => $emissao->xml,
          "pdf" => base64_encode($pdf)
        ]);
      } else {
        JsonResponse::send([
          "status" => "error",
          "codigo" => $result->cStat,
          "message" => "Erro ao cancelar: " . $result->xMotivo
        ], 422);
      }
    } catch (\RuntimeException $e) {
      if ($e->getMessage() === 'Emissão não encontrada.') {
        JsonResponse::error($e->getMessage(), 404);
        return;
      }
      error_log($e->getMessage());
      JsonResponse::error('Erro interno ao cancelar a NF-e.', 500);
    } catch (\Throwable $e) {
      error_log($e->getMessage());
      JsonResponse::error('Erro interno ao cancelar a NF-e.', 500);
    }
  }

  /**
   * Gera carta de correção
   */
  public function gerarCC($data)
  {
    foreach (['cnpj', 'chave', 'carta'] as $field) {
      if (empty($data[$field])) {
        JsonResponse::error("Campo obrigatório: {$field}", 422);
        return;
      }
    }
    if (mb_strlen(trim($data['carta'])) < 15) {
      JsonResponse::error('A correção deve ter no mínimo 15 caracteres.', 422);
      return;
    }

    if ($this->bootstrapCompanyAndToolsByCnpj($data['cnpj']) === false) {
      JsonResponse::error('Empresa não encontrada.', 404);
      return;
    }

    $chaveNFe = $data['chave'];
    $correcao = $data['carta'];

    // Busca a emissão original
    try {
      $emissoesModel = new EmissoesModel($data['chave']);
      $emissao = $emissoesModel->getCurrent();
    } catch (\RuntimeException $exception) {
      if ($exception->getMessage() === 'Emissão não encontrada.') {
        JsonResponse::error($exception->getMessage(), 404);
        return;
      }
      throw $exception;
    }

    if ($emissao->tipo !== 'NFE') {
      JsonResponse::error('A chave informada não pertence a uma NF-e.', 422);
      return;
    }

    $grupoCorrecao = ($emissao->sequencia_cc ?? 0) + 1;

    // Envia a CC-e para a SEFAZ
    $response = $this->tools->sefazCCe($chaveNFe, $correcao, $grupoCorrecao);

    $stdCl = new Standardize();
    $result = $this->sefazEventResult($stdCl->toStd($response));

    if (!in_array($result->cStat, self::CCE_SUCCESS_STATUSES, true)) {
      JsonResponse::send([
        'error' => 'Erro ao processar CC-e',
        'codigo' => $result->cStat,
        'motivo' => $result->xMotivo
      ], 422);
      return;
    }

    $xmlEnviado = $this->tools->lastRequest;
    $xmlProtocolado = Complements::toAuthorize($xmlEnviado, $response);

    $emissoesModel->setSequencia_cc($grupoCorrecao);
    $emissoesModel->update();

    $protocolo = $result->nProt;

    // Gera o PDF da Carta de Correção
    try {
      $dadosEmitente = [
        'CNPJ' => $this->company->getCnpj(),
        'razao' => $this->company->getRazao_social(),
        'logradouro' => $this->company->getLogradouro(),
        'numero' => $this->company->getNumero(),
        'bairro' => $this->company->getBairro(),
        'CEP' => $this->company->getCep(),
        'municipio' => $this->company->getCidade(),
        'UF' => $this->company->getUf(),
        'telefone' => $this->company->getTelefone(),
        'email' => $this->company->getEmail()
      ];

      $daccePdf = new Daevento($xmlProtocolado, $dadosEmitente);
      $pdfCCe = $daccePdf->render();

      $nomePdfCCe = "cce_{$chaveNFe}_seq{$grupoCorrecao}";
      $link = UtilsController::uploadPdf($pdfCCe, $nomePdfCCe);

      $this->salvarEvento([
        "chave" => $chaveNFe,
        "tipo" => "CC",
        "link" => $link,
        "xml" => $xmlProtocolado,
        "protocolo" => $protocolo
      ]);

      JsonResponse::send([
        'chave' => $chaveNFe,
        'avisos' => [],
        'protocolo' => $protocolo,
        'sequencia' => $grupoCorrecao,
        'link' => UtilsController::publicUrl($link),
        'xml' => $xmlProtocolado,
        'pdf' => base64_encode($pdfCCe)
      ]);
    } catch (\Exception $e) {
      // Se falhar ao gerar o PDF, retorna sem o PDF mas com sucesso no evento
      JsonResponse::send([
        'chave' => $chaveNFe,
        'avisos' => ['Erro ao gerar PDF: ' . $e->getMessage()],
        'protocolo' => $protocolo,
        'sequencia' => $grupoCorrecao,
        'link' => '',
        'xml' => $xmlProtocolado,
        'pdf' => ''
      ]);
    }
  }

  protected function generateIdeData($data)
  {
    $ufCliente = $data['cliente']['endereco']['uf'];

    $std = new stdClass();
    $std->cUF = $this->company->getCodigo_uf();
    $std->cNF = $this->codigoNumerico();
    $std->natOp = isset($data['operacao']) ? $data['operacao'] : 'VENDA DE MERCADORIA';
    $std->mod = $this->mod;
    $std->serie = $this->serie;
    $std->nNF = $this->numero;
    $std->dhEmi = $this->dataEmissao;
    $std->indPag = 0;
    $std->dhSaiEnt = null;
    $std->tpNF = UtilsController::verificarOperacaoPorCFOP($data['cfop']);
    $std->idDest = strtoupper($ufCliente) === strtoupper($this->company->getUf()) ? 1 : 2;
    $std->cMunFG = $this->company->getCodigo_municipio();
    $std->tpImp = 1;
    $std->tpEmis = $this->modo_emissao;
    $std->cDV = mb_substr($this->currentChave, -1);
    $std->tpAmb = $this->ambiente;
    $std->finNFe = (int) ($data['finalidade'] ?? 1);
    $std->indFinal = isset($data['consumidor_final']) && $data['consumidor_final'] === 'S' ? 1 : 0;

    if ($this->tipoCliente === 'PF') {
      $std->indFinal = 1;
    }

    $std->indPres = (int) ($data['indicador_presenca'] ?? 1);
    $std->procEmi = 0;
    $std->verProc = 1;
    $std->dhCont = null;
    $std->xJust = null;

    if (in_array((int) $this->modo_emissao, [6, 7], true)) {
      $std->dhCont = $this->dataContingencia ?? $this->dataEmissao;
      $std->xJust = trim((string) ($data['justificativa_contingencia'] ?? ''));
    }

    return $std;
  }

  protected function generateDataCompany()
  {
    $std = new stdClass();
    $std->xNome = $this->company->getRazao_social();
    $std->xFant = $this->company->getNome_fantasia();
    $std->IE = $this->company->getInscricao_estadual();
    $std->CNAE = $this->company->getCnae();
    $std->CRT = $this->company->getCrt();
    $std->CNPJ = $this->company->getCnpj();

    return $std;
  }

  protected function generateDataAddress()
  {
    $std = new stdClass();
    $std->xLgr = $this->company->getLogradouro();
    $std->nro = $this->company->getNumero();
    $std->xBairro = $this->company->getBairro();
    $std->cMun = $this->company->getCodigo_municipio();
    $std->xMun = $this->company->getCidade();
    $std->UF = $this->company->getUf();
    $std->CEP = $this->company->getCep();
    $std->cPais = '1058';
    $std->xPais = 'BRASIL';
    $std->fone = UtilsController::soNumero($this->company->getTelefone());

    return $std;
  }

  protected function generateClientData($data)
  {
    // A NF-e sempre identifica o destinatário com o documento real informado:
    // nunca um CPF zerado ou gerado.
    $cliente = $data['cliente'] ?? null;
    if (!is_array($cliente) || UtilsController::soNumero((string) ($cliente['documento'] ?? '')) === '') {
      throw new \InvalidArgumentException('cliente.documento: a NF-e exige o CPF ou CNPJ do destinatário.');
    }

    $std = new stdClass();
    $std->xNome = mb_substr((string) $cliente['nome'], 0, 60);

    if (strtoupper(trim((string) $cliente['tipo_documento'])) === 'CPF') {
      $std->CPF = UtilsController::soNumero($cliente['documento']);
      $std->indIEDest = $this->indIEDest;
      return $std;
    }

    $std->CNPJ = UtilsController::soNumero($cliente['documento']);

    $ieInfo = $this->resolveIndIEDest($cliente);
    $std->indIEDest = $ieInfo['indIEDest'];

    if (isset($cliente['inscricao_estadual'])) {
      $std->IE = $cliente['inscricao_estadual'];
    }

    return $std;
  }

  protected function generateReferencia($chave)
  {
    $std = new stdClass();
    $std->refNFe = $this->normalizeNfeKey((string) $chave);
    return $std;
  }

  /**
   * Resolve o indIEDest baseado nas informações do cliente
   */
  protected function resolveIndIEDest($cliente)
  {
    $result = [
      'indIEDest' => 9,
      'IE' => null
    ];

    if (!isset($cliente['inscricao_estadual']) || empty($cliente['inscricao_estadual'])) {
      return $result;
    }

    $ie = trim(strtoupper($cliente['inscricao_estadual']));
    $isIsentoTexto = in_array($ie, ['ISENTO', 'ISENTA', 'ISENT', 'IS', 'ISNT', '']);

    if (isset($cliente['tipo_icms'])) {
      $tipoIcms = strtoupper(trim($cliente['tipo_icms']));

      switch ($tipoIcms) {
        case '1':
        case 'CONTRIBUINTE':
          $ieNumerico = UtilsController::soNumero($ie);
          if (!empty($ieNumerico) && strlen($ieNumerico) >= 2) {
            $result['indIEDest'] = 1;
            $result['IE'] = $ieNumerico;
          } else {
            $result['indIEDest'] = 9;
          }
          break;

        case '2':
        case 'ISENTO':
        case 'ISENTA':
          $result['indIEDest'] = 9;
          break;

        case '9':
        case 'NAO_CONTRIBUINTE':
        case 'NAO CONTRIBUINTE':
        case 'NC':
        case 'RP':
        default:
          $result['indIEDest'] = 9;
          break;
      }
    } else {
      if ($isIsentoTexto) {
        $result['indIEDest'] = 9;
      } else {
        $ieNumerico = UtilsController::soNumero($ie);
        if (!empty($ieNumerico) && strlen($ieNumerico) >= 2) {
          $result['indIEDest'] = 1;
          $result['IE'] = $ieNumerico;
        } else {
          $result['indIEDest'] = 9;
        }
      }
    }

    return $result;
  }

  protected function generateClientAddressData($endereco)
  {
    $std = new stdClass();
    $std->xLgr = $endereco['logradouro'];
    $std->nro = $endereco['numero'];
    $std->xBairro = $endereco['bairro'];
    $std->cMun = $endereco['codigo_municipio'];
    $std->xMun = $endereco['municipio'];
    $std->UF = $endereco['uf'];
    $std->CEP = UtilsController::soNumero($endereco['cep']);
    $std->cPais = '1058';
    $std->xPais = 'BRASIL';

    return $std;
  }

  protected function generateProductData($produto, $item)
  {
    $std = new stdClass();
    $std->item = $item;
    $std->cProd = $produto['codigo'];
    $std->cEAN = $produto['ean'];
    $std->xProd = $produto['descricao'];
    $std->NCM = $produto['ncm'];
    $std->EXTIPI = '';
    $std->CFOP = $produto['cfop'];
    $std->uCom = $produto['unidade'];
    $std->qCom = $produto['quantidade'];
    // Valor unitário com até 10 casas (a NFePHP formata): arredondar para 2
    // faria vProd divergir de qCom × vUnCom.
    $std->vUnCom = (float) $produto['valor'];
    $std->vProd = number_format(FiscalMath::itemTotal($produto['quantidade'], $produto['valor']), 2, '.', '');
    $std->cEANTrib = $produto['ean'];
    $std->uTrib = $produto['unidade'];
    $std->qTrib = $produto['quantidade'];
    $std->vUnTrib = (float) $produto['valor'];
    $std->indTot = 1;

    if (isset($produto['frete']) && $produto['frete'] > 0) {
      $std->vFrete = number_format(FiscalMath::money($produto['frete']), 2, '.', '');
    }

    if (isset($produto['desconto']) && $produto['desconto'] > 0) {
      $std->vDesc = number_format(FiscalMath::money($produto['desconto']), 2, '.', '');
    }

    if (isset($produto['outras_despesas']) && $produto['outras_despesas'] > 0) {
      $std->vOutro = number_format(FiscalMath::money($produto['outras_despesas']), 2, '.', '');
    }

    return $std;
  }

  protected function generateProdutoInfoAdicional($produto, $item)
  {
    $std = new stdClass();
    $std->item = $item;
    $std->infAdProd = $produto['informacoes_adicionais'];

    return $std;
  }

  protected function generateImpostoData($produto, $item)
  {
    $std = new stdClass();
    $std->item = $item;
    $std->vTotTrib = $this->totalImpostoProduto;

    return $std;
  }

  protected function addCombustivelTag($produto, $item)
  {
    $std = new \stdClass();
    $std->item = $item + 1;
    $std->cProdANP = $produto['codigo_anp'];
    $std->descANP = $produto['descricao_anp'];
    $std->pGLP = $produto['gpl_percentual'] ?? 0;
    $std->pGNn = $produto['gas_percentual_nacional'] ?? 0;
    $std->vPart = $produto['valor_partida'] ?? 0;
    $std->UFCons = $this->company->getUf();

    return $std;
  }

  protected function addICMSCombTag($produto, $item)
  {
    $icms = $produto['icms_combustivel'] ?? null;
    if (!is_array($icms) || empty($icms['CST'])) {
      throw new \InvalidArgumentException(
        "Produto de combustível {$item} exige o bloco icms_combustivel com CST e valores fiscais."
      );
    }

    $std = new \stdClass();
    $std->item = $item + 1;
    $std->orig = (string) ($icms['orig'] ?? $produto['origem'] ?? 0);
    $std->CST = (string) $icms['CST'];

    $allowedFields = [
      'modBC', 'vBC', 'vBCICMS', 'pICMS', 'vICMS', 'vBCICMSST', 'pICMSST',
      'vICMSST', 'vBCFCP', 'pFCP', 'vFCP', 'vBCFCPST', 'pFCPST', 'vFCPST',
      'qBCMono', 'adRemICMS', 'vICMSMono', 'qBCMonoRet', 'adRemICMSRet',
      'vICMSMonoRet', 'qBCMonoDif', 'adRemICMSDif', 'vICMSMonoDif',
    ];
    foreach ($allowedFields as $field) {
      if (array_key_exists($field, $icms)) {
        $std->{$field} = $icms[$field];
      }
    }

    return $std;
  }

  // ==================== MÉTODOS DE TOTALIZAÇÃO ====================

  protected function generateIcmsInfo($data)
  {
    $std = new stdClass();
    $std->infAdFisco = '';
    $std->infCpl = isset($data['observacao']) ? $data['observacao'] : '';

    return $std;
  }

  // ==================== MÉTODOS DE TRANSPORTE E PAGAMENTO ====================

  protected function generateFreteData($data)
  {
    $std = new stdClass();
    $std->modFrete = (int) ($data['modalidade_frete'] ?? 9);
    $this->modalidadeFrete = $std->modFrete;

    return $std;
  }

  protected function generateTransportadoraData($data)
  {
    $std = new stdClass();
    $std->CNPJ = $data['cnpj'] ?? '';
    $std->xNome = $data['razao_social'] ?? '';
    $std->xMun = $data['cidade'] ?? '';
    $std->UF = $data['uf'] ?? '';

    return $std;
  }

  protected function generateVeiculoData($data)
  {
    $std = new stdClass();
    $std->placa = $data['placa'] ?? '';
    $std->UF = $data['uf'] ?? '';

    return $std;
  }

  protected function generateVolumeData($data)
  {
    $std = new stdClass();
    $std->qVol = $data['quantidade_volumes'] ?? 0;
    $std->esp = $data['especie_volume'] ?? '';
    $std->pesoL = $data['peso_liquido'] ?? 0;
    $std->pesoB = $data['peso_bruto'] ?? 0;

    return $std;
  }

  protected function generateResponsavelTecnico()
  {
    return UtilsController::technicalResponsible();
  }

  /**
   * Terceiro autorizado a baixar o XML (autXML): só quando o payload informa
   * cnpj_consulta ou a instalação define AUTXML_CNPJ_PADRAO. Sem isso, nenhum
   * CNPJ de terceiro recebe acesso às notas.
   */
  protected function generateAutXMLData($data): ?stdClass
  {
    $cnpj = UtilsController::soNumero((string) ($data['cnpj_consulta'] ?? UtilsController::environment('AUTXML_CNPJ_PADRAO', '')));
    if ($cnpj === '') {
      return null;
    }

    $std = new stdClass();
    $std->CNPJ = $cnpj;

    return $std;
  }

  // ==================== MÉTODOS AUXILIARES ====================

  protected function montaChave()
  {
    $this->currentChave = Keys::build(
      $this->company->getCodigo_uf(),
      date('y', strtotime($this->dataEmissao)),
      date('m', strtotime($this->dataEmissao)),
      $this->company->getCnpj(),
      $this->mod,
      $this->serie,
      $this->numero,
      $this->modo_emissao,
      $this->codigoNumerico()
    );
  }

  protected function processarPreview()
  {
    $this->currentPDF = DocumentPdf::render($this->documentType(), $this->currentXML);
    UtilsController::uploadXmlPreview($this->currentXML, $this->currentChave);
    $link = UtilsController::uploadPdfPreview($this->currentPDF, $this->currentChave . uniqid());
    JsonResponse::send([
      "chave" => $this->currentChave,
      "avisos" => $this->warnings,
      "protocolo" => $this->numeroProtocolo,
      "link" => UtilsController::publicUrl($link),
      "xml" => $this->currentXML,
      "pdf" => base64_encode($this->currentPDF)
    ]);
  }

  // ==================== GETTERS E SETTERS ====================

  public function getStatus()
  {
    return $this->status;
  }

  public function setStatus($status)
  {
    $this->status = $status;
    return $this;
  }

  public function getCurrentData()
  {
    return $this->currentData;
  }

  public function setCurrentData($currentData)
  {
    $this->currentData = $currentData;
    return $this;
  }

  public function getCompany()
  {
    return $this->company;
  }

  public function getTools()
  {
    return $this->tools;
  }

  private function salvarEvento($data)
  {
    $emissoesEventosModel = new EmissoesEventosModel();
    $emissoesEventosModel->setChave($data['chave']);
    $emissoesEventosModel->setTipo($data['tipo']);
    $emissoesEventosModel->setLink($data['link']);
    $emissoesEventosModel->setXml($data['xml']);
    $emissoesEventosModel->setProtocolo($data['protocolo']);
    $emissoesEventosModel->create();
  }
}
