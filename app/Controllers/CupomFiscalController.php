<?php

namespace App\Controllers;

use App\Controllers\Fiscal\Concerns\BuildsSharedTags;
use App\Controllers\Fiscal\Concerns\DescribesEmissionErrors;
use App\Controllers\Fiscal\Concerns\HandlesSefazAuthorizationResponse;
use App\Controllers\Fiscal\Concerns\ReadsSefazEventResult;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Models\CompanyModel;
use App\Models\EmissoesModel;
use App\Models\EmissoesEventosModel;
use App\Services\Fiscal\FiscalMath;
use App\Services\Fiscal\SefazTools;
use NFePHP\Common\Keys;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Make;
use stdClass;

/**
 * NFC-e (modelo 65). Usa o mesmo fluxo de autorização, numeração, pendências,
 * pagamentos e ICMSSN da NF-e; o que muda é o contrato do payload (produto com
 * "acrescimo", cliente opcional) e as regras do modelo 65.
 */
class CupomFiscalController
{
  use HandlesSefazAuthorizationResponse;
  use ReadsSefazEventResult;
  use DescribesEmissionErrors;
  use BuildsSharedTags;

  private $nfe;
  private $tools;
  private $currentXML;
  private $currentPDF;
  private $numero;
  private $serie;
  private $ambiente;
  private $company;
  private $modo_emissao = 1;
  private $currentChave;
  private $dataEmissao;
  private $produtos = [];
  private $pagamentos = [];
  private $baseCalculo = 0;
  private $data;
  private $numeroProtocolo;
  private $status;
  private $currentData;
  private $response;
  private $warnings = [];
  private $mod = 65;
  private $receiptPollAttempts = 0;
  private $receiptNumber;
  private const MAX_RECEIPT_POLLS = 5;
  /** 1 normal, 9 contingência offline da NFC-e. */
  private const VALID_EMISSION_MODES = [1, 9];
  private const VALID_CSOSN = ['101', '102', '103', '201', '202', '203', '300', '400', '500', '900'];

  public function __construct($data = null)
  {
    if (!$data) {
      return;
    }

    if (empty($data['cnpj'])) {
      throw new HttpException('CNPJ da empresa não informado.', 422);
    }

    $this->data = $data;
    $company = (new CompanyModel())->find([
      'cnpj' => UtilsController::soNumero($data['cnpj']),
    ]);

    if (!$company) {
      throw new HttpException('Empresa não encontrada.', 404);
    }

    $this->company = new CompanyModel($company[0]['id']);
    $this->ambiente = max(1, (int) $this->company->getTpamb());
    $isProduction = $this->ambiente === 1;
    // Referência para validação; a emissão relê série e número com a numeração travada.
    $this->serie = $isProduction ? $this->company->getSerie_nfce() : $this->company->getSerie_nfce_homologacao();
    $this->numero = $isProduction ? $this->company->getNumero_nfce() : $this->company->getNumero_nfce_homologacao();
    $this->modo_emissao = (int) ($data['modoEmissao'] ?? 1);
    $this->dataEmissao = date('Y-m-d\TH:i:sP');
    $this->tools = SefazTools::create($this->company, $this->mod, (int) $this->ambiente);
    $this->nfe = new Make();
  }

  public function createNfe()
  {
    $stage = 'validação';

    try {
      $this->validateEmissionData();
      $this->validateIssuerConfiguration();
      $this->produtos = array_values($this->data['produtos']);
      $this->pagamentos = $this->mapearPagamentos($this->data['pagamentos']);

      $this->emitirComNumeracao(fn() => $this->montarXml(), $stage);
    } catch (HttpException $e) {
      if ($e->status() >= 500) {
        $this->logEmissionException($e, $stage);
      }
      JsonResponse::error($e->getMessage(), $e->status(), $e->context());
    } catch (\Throwable $e) {
      $this->logEmissionException($e, $stage);
      $isPayloadError = $e instanceof \InvalidArgumentException
        && in_array($stage, ['validação', 'montagem das tags'], true);
      $isSefazError = in_array($stage, [
        'conferência de emissões pendentes',
        'comunicação com a SEFAZ',
        'consulta após falha de comunicação',
        'leitura da resposta da SEFAZ',
        'processamento da resposta da SEFAZ',
      ], true);

      $status = $isPayloadError ? 422 : ($isSefazError ? 502 : 500);
      $message = $isPayloadError
        ? 'Não foi possível montar a NFC-e com os dados informados.'
        : ($isSefazError
          ? 'Não foi possível concluir a comunicação com a SEFAZ.'
          : 'Não foi possível emitir a NFC-e.');

      JsonResponse::error($message, $status, [
        'error_tags' => $this->emissionErrorTags($e, $stage),
        'etapa' => $stage,
      ]);
    }
  }

  protected function documentType(): string
  {
    return 'NFCE';
  }

  /** Valida o payload inteiro e devolve todos os erros de uma vez. */
  private function validateEmissionData(): void
  {
    $data = $this->data ?? [];
    $errors = [];

    foreach (['cnpj', 'cfop', 'produtos', 'pagamentos'] as $field) {
      if (empty($data[$field])) {
        $errors[] = "{$field}: campo obrigatório para NFC-e.";
      }
    }

    if (isset($data['cfop']) && !preg_match('/^[1-7]\d{3}$/', (string) $data['cfop'])) {
      $errors[] = 'cfop: informe um CFOP válido com 4 dígitos.';
    }

    $mode = (int) ($data['modoEmissao'] ?? 1);
    if (!in_array($mode, self::VALID_EMISSION_MODES, true)) {
      $errors[] = 'modoEmissao: use 1 (normal) ou 9 (contingência offline da NFC-e).';
    }
    if ($mode === 9) {
      $justification = trim((string) ($data['justificativa_contingencia'] ?? ''));
      if (mb_strlen($justification) < 15 || mb_strlen($justification) > 256) {
        $errors[] = 'justificativa_contingencia: obrigatória na contingência offline, com 15 a 256 caracteres.';
      }
    }

    $cliente = $data['cliente'] ?? null;
    if (is_array($cliente) && UtilsController::soNumero((string) ($cliente['documento'] ?? '')) !== '') {
      $type = strtoupper(trim((string) ($cliente['tipo_documento'] ?? '')));
      $length = $type === 'CPF' ? 11 : ($type === 'CNPJ' ? 14 : null);
      if ($length === null) {
        $errors[] = 'cliente.tipo_documento: use CPF ou CNPJ.';
      } elseif (!preg_match('/^\d{' . $length . '}$/', UtilsController::soNumero((string) $cliente['documento']))) {
        $errors[] = "cliente.documento: deve conter {$length} dígitos para {$type}.";
      }
    }

    $documentTotal = 0.0;
    foreach ((is_array($data['produtos'] ?? null) ? $data['produtos'] : []) as $index => $product) {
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
      if (isset($product['quantidade']) && (!is_numeric($product['quantidade']) || (float) $product['quantidade'] <= 0)) {
        $errors[] = "{$path}.quantidade: deve ser maior que zero.";
      }
      foreach (['valor', 'total', 'desconto', 'frete', 'acrescimo'] as $field) {
        if (isset($product[$field]) && (!is_numeric($product[$field]) || (float) $product[$field] < 0)) {
          $errors[] = "{$path}.{$field}: deve ser um número maior ou igual a zero.";
        }
      }
      foreach (['csosn', 'cst_icms'] as $field) {
        if (isset($product[$field]) && in_array((int) $this->company?->getCrt(), [1, 4], true) && !in_array((string) $product[$field], self::VALID_CSOSN, true)) {
          $errors[] = "{$path}.{$field}: CSOSN inválido. Use 101, 102, 103, 201, 202, 203, 300, 400, 500 ou 900.";
        }
      }
      array_push($errors, ...UtilsController::pisCofinsCstErrors($product, $path));
      if (is_numeric($product['quantidade'] ?? null) && is_numeric($product['valor'] ?? null) && is_numeric($product['total'] ?? null)) {
        $expected = FiscalMath::itemTotal($product['quantidade'], $product['valor']);
        if (abs($expected - (float) $product['total']) > 0.01) {
          $errors[] = sprintf('%s.total: esperado %.2f (quantidade × valor), recebido %.2f.', $path, $expected, (float) $product['total']);
        }
        $documentTotal += $this->totalDocumento([$product]);
      }
    }

    $paymentsTotal = 0.0;
    foreach ((is_array($data['pagamentos'] ?? null) ? $data['pagamentos'] : []) as $index => $payment) {
      $path = "pagamentos[{$index}]";
      if (!is_array($payment) || !isset($payment['codigo'], $payment['valorpago'])) {
        $errors[] = "{$path}: exige código e valor pago.";
        continue;
      }
      if (!is_numeric($payment['valorpago']) || (float) $payment['valorpago'] < 0) {
        $errors[] = "{$path}.valorpago: deve ser um número maior ou igual a zero.";
        continue;
      }
      $paymentsTotal += (float) $payment['valorpago'];
      $errors = array_merge($errors, $this->cardDetailErrors($payment, $path));
    }

    if ($documentTotal > 0 && $paymentsTotal + 0.009 < FiscalMath::money($documentTotal)) {
      $errors[] = sprintf(
        'pagamentos: a soma dos pagamentos (%.2f) é menor que o total da NFC-e (%.2f).',
        $paymentsTotal,
        FiscalMath::money($documentTotal)
      );
    }

    if ($errors !== []) {
      throw new HttpException(
        'Dados inválidos para emissão da NFC-e.',
        422,
        ['error_tags' => array_values(array_unique($errors)), 'etapa' => 'validação']
      );
    }
  }

  /** vNF dos itens: produtos - descontos + frete + acréscimos, item a item em centavos. */
  private function totalDocumento(array $produtos): float
  {
    $total = 0.0;
    foreach ($produtos as $produto) {
      $total += FiscalMath::itemTotal($produto['quantidade'], $produto['valor'])
        - FiscalMath::money($produto['desconto'] ?? 0)
        + FiscalMath::money($produto['frete'] ?? 0)
        + FiscalMath::money($produto['acrescimo'] ?? 0);
    }

    return FiscalMath::money($total);
  }

  private function totalPago(): float
  {
    return FiscalMath::money(array_sum(array_map(
      static fn($pagamento) => (float) ($pagamento['valorpago'] ?? 0),
      $this->pagamentos
    )));
  }

  /** Cadastro mínimo para a NFC-e: sem CSC não há QR Code. */
  private function validateIssuerConfiguration(): void
  {
    $isProduction = (int) $this->ambiente === 1;
    $csc = $isProduction ? $this->company->getCsc() : $this->company->getCsc_homologacao();
    $cscId = $isProduction ? $this->company->getCsc_id() : $this->company->getCsc_id_homologacao();
    $errors = [];

    if (trim((string) $csc) === '' || trim((string) $cscId) === '') {
      $errors[] = 'CSC e CSCId da NFC-e não configurados para o ambiente do emitente.';
    }
    if (!is_numeric($this->serie) || (int) $this->serie < 0) {
      $errors[] = 'Série da NFC-e não configurada para o ambiente do emitente.';
    }
    if (!preg_match('/^\d{7}$/', (string) $this->company->getCodigo_municipio())) {
      $errors[] = 'Código IBGE do município do emitente não configurado.';
    }
    if (!preg_match('/^\d{2}$/', (string) $this->company->getCodigo_uf())) {
      $errors[] = 'Código IBGE da UF do emitente não configurado.';
    }

    if ($errors !== []) {
      throw new HttpException(
        'Configuração fiscal do emitente incompleta.',
        422,
        ['error_tags' => $errors, 'etapa' => 'configuração do emitente']
      );
    }
  }

  /** Monta o XML (sem assinatura) com a série e o número atuais. */
  private function montarXml(): void
  {
    $this->nfe = new Make();
    $this->gerarCodigoNumerico();
    $this->montaChave();

    $std = new stdClass();
    $std->versao = '4.00';
    $this->nfe->taginfNFe($std);
    $this->nfe->tagide($this->generateIdeData($this->data));
    $this->nfe->tagemit($this->generateDataCompany());
    $this->nfe->tagenderEmit($this->generateDataAddress());

    $cliente = is_array($this->data['cliente'] ?? null) ? $this->data['cliente'] : [];
    if (UtilsController::soNumero((string) ($cliente['documento'] ?? '')) !== '') {
      $this->nfe->tagdest($this->generateClientData($cliente));

      $identified = strtoupper(trim((string) ($cliente['nome'] ?? ''))) !== 'CONSUMIDOR FINAL';
      if ($identified && !empty($cliente['endereco']) && is_array($cliente['endereco'])) {
        $this->nfe->tagenderDest($this->generateClientAddressData($cliente['endereco']));
      }
    }

    $crt = (int) $this->company->getCrt();
    foreach ($this->produtos as $index => $produto) {
      $item = $index + 1;
      $this->baseCalculo = max(
        0,
        FiscalMath::itemTotal($produto['quantidade'], $produto['valor'])
        - FiscalMath::money($produto['desconto'] ?? 0)
        + FiscalMath::money($produto['frete'] ?? 0)
        + FiscalMath::money($produto['acrescimo'] ?? 0)
      );

      $this->nfe->tagprod($this->generateProductData($produto, $item));
      if (!empty($produto['informacoes_adicionais'])) {
        $this->nfe->taginfAdProd($this->generateProdutoInfoAdicional($produto, $item));
      }

      if (!empty($produto['codigo_anp'])) {
        $this->nfe->tagcomb($this->addCombustivelTag($produto, $index));
        $this->nfe->tagICMS($this->addICMSCombTag($produto, $index));
      } elseif (in_array($crt, [1, 4], true)) {
        $this->nfe->tagICMSSN($this->buildIcmssn($produto, $item, $this->resolveCSOSN($produto), (float) $this->baseCalculo));
      } else {
        $this->nfe->tagICMS($this->generateICMSData($produto, $item));
      }

      $this->nfe->tagPIS($this->generatePisData($produto, $item));
      $this->nfe->tagCOFINS($this->generateCofinsData($produto, $item));
      $this->nfe->tagimposto($this->generateImpostoData($produto, $item));
    }

    // Totais calculados pela NFePHP a partir dos itens.
    $this->nfe->tagICMSTot(new stdClass());

    if (!empty(trim((string) ($this->data['observacao'] ?? '')))) {
      $info = new stdClass();
      $info->infAdFisco = '';
      $info->infCpl = (string) $this->data['observacao'];
      $this->nfe->taginfAdic($info);
    }

    $this->nfe->taginfRespTec(UtilsController::technicalResponsible());
    $transport = new stdClass();
    $transport->modFrete = 9;
    $this->nfe->tagtransp($transport);
    if (!isset($this->data['troco']) || $this->data['troco'] === '') {
      $this->data['troco'] = max(0, FiscalMath::money($this->totalPago() - $this->totalDocumento($this->produtos)));
    }
    $this->nfe->tagpag($this->generateFaturaData());

    foreach ($this->pagamentos as $pagamento) {
      $this->nfe->tagdetPag($this->generatePagamentoData($pagamento));
    }

    $this->currentXML = $this->nfe->getXML();

    if ($this->currentXML === '' || $this->nfeErrors() !== []) {
      throw new \InvalidArgumentException('O XML da NFC-e não pôde ser gerado com os dados informados.');
    }
    $this->currentChave = $this->nfe->getChave();
  }

  public function cancelNfce($data)
  {
    try {
      foreach (['cnpj', 'chave', 'justificativa'] as $field) {
        if (empty($data[$field])) {
          throw new \InvalidArgumentException("Campo obrigatório: {$field}");
        }
      }
      if (mb_strlen(trim($data['justificativa'])) < 15) {
        throw new \InvalidArgumentException('Justificativa deve ter no mínimo 15 caracteres.');
      }

      $emissao = (new EmissoesModel($data['chave']))->getCurrent();
      if ($emissao->tipo !== 'NFCE') {
        throw new \InvalidArgumentException('A chave informada não pertence a uma NFC-e.');
      }

      $response = $this->tools->sefazCancela($emissao->chave, $data['justificativa'], $emissao->protocolo);
      $result = $this->sefazEventResult((new Standardize())->toStd($response));

      if (in_array($result->cStat, self::CANCEL_SUCCESS_STATUSES, true)) {
        $xmlProtocolado = Complements::toAuthorize($this->tools->lastRequest, $response);
        $eventProtocol = $result->nProt;

        $event = new EmissoesEventosModel();
        $event->setChave($emissao->chave);
        $event->setTipo('CANCELAMENTO');
        $event->setProtocolo($eventProtocol);
        $event->setXml($xmlProtocolado);
        $event->setLink('');
        $event->create();

        JsonResponse::send([
          "status" => "success",
          "message" => "Cancelamento homologado com sucesso!",
          "protocolo" => $eventProtocol,
          "xml" => $xmlProtocolado,
        ]);
      } else {
        JsonResponse::send([
          "status" => "error",
          "codigo" => $result->cStat,
          "message" => "Erro ao cancelar: " . $result->xMotivo
        ], 422);
      }
    } catch (\InvalidArgumentException $e) {
      JsonResponse::error($e->getMessage(), 422);
    } catch (\RuntimeException $e) {
      if ($e->getMessage() === 'Emissão não encontrada.') {
        JsonResponse::error($e->getMessage(), 404);
        return;
      }
      error_log($e->getMessage());
      JsonResponse::error('Erro interno ao cancelar a NFC-e.', 500);
    } catch (\Throwable $e) {
      error_log($e->getMessage());
      JsonResponse::error('Erro interno ao cancelar a NFC-e.', 500);
    }
  }

  private function generateIdeData($data)
  {
    $std = new stdClass();
    $std->cUF = $this->company->getCodigo_uf();
    $std->cNF = $this->codigoNumerico();
    $std->natOp = isset($data['operacao']) ? $data['operacao'] : 'VENDA DE MERCADORIA';
    $std->mod = $this->mod;
    $std->serie = $this->serie;
    $std->nNF = $this->numero;
    $std->dhEmi = $this->dataEmissao;
    $std->dhSaiEnt = null;
    $std->tpNF = UtilsController::verificarOperacaoPorCFOP($data['cfop']);
    $std->idDest = 1;
    $std->cMunFG = $this->company->getCodigo_municipio();
    $std->tpImp = 4;
    $std->tpEmis = (int) $this->modo_emissao;
    $std->cDV = mb_substr((string) $this->currentChave, -1);
    $std->tpAmb = $this->ambiente;
    $std->finNFe = 1;
    $std->indFinal = 1;
    $std->indPres = 1;
    $std->procEmi = 0;
    $std->verProc = 1;
    $std->dhCont = null;
    $std->xJust = null;

    if ($this->isOfflineContingency()) {
      $std->dhCont = $this->dataEmissao;
      $std->xJust = trim((string) ($data['justificativa_contingencia'] ?? ''));
    }

    return $std;
  }

  private function generateDataCompany()
  {
    $std = new stdClass();
    $std->xNome = $this->company->getRazao_social();
    $std->xFant = $this->company->getNome_fantasia();
    $std->IE = $this->company->getInscricao_estadual();
    if (!empty($this->company->getCnae())) {
      $std->CNAE = $this->company->getCnae();
    }
    $std->CRT = $this->company->getCrt() ?? 1;
    $std->CNPJ = $this->company->getCnpj();

    return $std;
  }

  private function generateDataAddress()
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

  /** Destinatário só com o documento informado pelo cliente; sem documento, não há tag dest. */
  private function generateClientData(array $cliente)
  {
    $std = new stdClass();
    $std->indIEDest = 9;
    $name = trim((string) ($cliente['nome'] ?? ''));
    $std->xNome = ($name === '' || strtoupper($name) === 'CONSUMIDOR FINAL') ? 'Consumidor Final' : mb_substr($name, 0, 60);

    $document = UtilsController::soNumero((string) $cliente['documento']);
    if (strtoupper(trim((string) ($cliente['tipo_documento'] ?? ''))) === 'CNPJ') {
      $std->CNPJ = $document;
    } else {
      $std->CPF = $document;
    }

    return $std;
  }

  private function generateClientAddressData($endereco)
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

  private function generateProductData($produto, $item)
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

    if (isset($produto['acrescimo']) && $produto['acrescimo'] > 0) {
      $std->vOutro = number_format(FiscalMath::money($produto['acrescimo']), 2, '.', '');
    }

    return $std;
  }

  private function addCombustivelTag($produto, $item)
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

  private function addICMSCombTag($produto, $item)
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

    foreach ([
      'modBC', 'vBC', 'vBCICMS', 'pICMS', 'vICMS', 'vBCICMSST', 'pICMSST',
      'vICMSST', 'vBCFCP', 'pFCP', 'vFCP', 'vBCFCPST', 'pFCPST', 'vFCPST',
      'qBCMono', 'adRemICMS', 'vICMSMono', 'qBCMonoRet', 'adRemICMSRet',
      'vICMSMonoRet', 'qBCMonoDif', 'adRemICMSDif', 'vICMSMonoDif',
    ] as $field) {
      if (array_key_exists($field, $icms)) {
        $std->{$field} = $icms[$field];
      }
    }

    return $std;
  }

  private function generateProdutoInfoAdicional($produto, $item)
  {
    $std = new stdClass();
    $std->item = $item;
    $std->infAdProd = $produto['informacoes_adicionais'];

    return $std;
  }

  private function generateImpostoData($produto, $item)
  {
    $std = new \stdClass();
    $std->item = $item;
    $std->vTotTrib = number_format(0.00, 2, ".", "");

    return $std;
  }

  /** ICMS do regime normal (CRT 2 e 3) a partir do bloco "icms" do produto. */
  private function generateICMSData($produto, $item)
  {
    $icms = $produto['icms'] ?? [];
    $std = new stdClass();
    $std->item = $item;
    $std->orig = $produto['origem'] ?? 0;
    $std->CST = (string) ($icms['cst'] ?? $produto['cst_icms'] ?? '40');

    if (isset($icms['aliquota_icms'])) {
      $rate = floatval($icms['aliquota_icms']);
      $std->modBC = $icms['mod_bc'] ?? 0;
      $std->vBC = number_format($this->baseCalculo, 2, '.', '');
      $std->pICMS = number_format($rate, 4, '.', '');
      $std->vICMS = number_format($this->baseCalculo * ($rate / 100), 2, '.', '');
    }

    return $std;
  }

  private function generatePisData($produto, $item)
  {
    $rate = floatval($produto['aliquota_pis'] ?? 0);
    $std = new stdClass();
    $std->item = $item;
    $std->CST = UtilsController::normalizaCST($produto['pis_cst'] ?? $produto['cst_pis'] ?? '07') ?? '07';
    $std->vBC = number_format($this->baseCalculo, 2, '.', '');
    $std->pPIS = number_format($rate, 4, '.', '');
    $std->vPIS = number_format($this->baseCalculo * ($rate / 100), 2, '.', '');

    return $std;
  }

  private function generateCofinsData($produto, $item)
  {
    $rate = floatval($produto['aliquota_cofins'] ?? 0);
    $std = new stdClass();
    $std->item = $item;
    $std->CST = UtilsController::normalizaCST($produto['cofins_cst'] ?? $produto['cst_cofins'] ?? '07') ?? '07';
    $std->vBC = number_format($this->baseCalculo, 2, '.', '');
    $std->pCOFINS = number_format($rate, 4, '.', '');
    $std->vCOFINS = number_format($this->baseCalculo * ($rate / 100), 2, '.', '');

    return $std;
  }

  /**
   * CSOSN do item: o informado no produto (csosn ou cst_icms); sem ele, a
   * situação tributária cadastrada na empresa; por fim 102.
   */
  private function resolveCSOSN(array $produto): string
  {
    foreach ([$produto['csosn'] ?? null, $produto['cst_icms'] ?? null, $this->company->getSituacao_tributaria()] as $candidate) {
      if ($candidate !== null && in_array((string) $candidate, self::VALID_CSOSN, true)) {
        return (string) $candidate;
      }
    }

    return '102';
  }

  private function montaChave()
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
}
