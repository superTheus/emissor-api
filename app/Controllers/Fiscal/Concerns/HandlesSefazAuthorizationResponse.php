<?php

namespace App\Controllers\Fiscal\Concerns;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Models\Db;
use App\Models\EmissoesModel;
use App\Services\EmissionTracker;
use App\Services\Fiscal\DocumentPdf;
use App\Services\Fiscal\EmissionRecorder;
use App\Services\Fiscal\FiscalSequence;
use App\Services\Fiscal\PendingEmissionResolver;
use App\Services\Fiscal\PendingEmissions;
use NFePHP\NFe\Common\Standardize;

/**
 * Fluxo de autorização da NF-e e da NFC-e.
 *
 * 1. trava a numeração da empresa (FiscalSequence::withLock);
 * 2. confere emissões anteriores que ficaram sem resposta;
 * 3. lê o próximo número, monta e assina o XML;
 * 4. grava a emissão como pendente ANTES de enviar;
 * 5. transmite; se a comunicação falhar, consulta a chave antes de desistir;
 * 6. registra o resultado (autorizada, denegada, rejeitada) e libera a trava.
 */
trait HandlesSefazAuthorizationResponse
{
  /** A emissão em andamento está gravada em emissoes_pendentes. */
  protected bool $pendingRegistered = false;

  /** 'NFE' ou 'NFCE'. */
  abstract protected function documentType(): string;

  /** Contingência em que a numeração pode seguir mesmo com pendências sem resposta. */
  protected function isContingency(): bool
  {
    return in_array((int) $this->modo_emissao, [6, 7, 9], true);
  }

  protected function isOfflineContingency(): bool
  {
    return (int) $this->modo_emissao === 9;
  }

  protected function emitirComNumeracao(callable $buildXml, string &$stage): void
  {
    $stage = 'reserva da numeração';
    FiscalSequence::withLock(
      (string) $this->company->getCnpj(),
      (int) $this->mod,
      (int) $this->ambiente,
      function () use ($buildXml, &$stage): void {
        $stage = 'conferência de emissões pendentes';
        $this->prepararNumeracao();

        $stage = 'montagem das tags';
        $buildXml();

        $stage = 'assinatura digital';
        $this->currentXML = $this->tools->signNFe($this->currentXML);
        $this->currentChave = EmissionRecorder::keyFromXml($this->currentXML);

        $stage = 'registro da emissão pendente';
        PendingEmissions::store([
          'chave' => $this->currentChave,
          'empresa' => (string) $this->company->getCnpj(),
          'tipo' => $this->documentType(),
          'modelo' => (int) $this->mod,
          'ambiente' => (int) $this->ambiente,
          'serie' => (int) $this->serie,
          'numero' => (int) $this->numero,
          'tp_emis' => (int) $this->modo_emissao,
          'status' => $this->isOfflineContingency() ? PendingEmissions::CONTINGENCY : PendingEmissions::TRANSMITTING,
          'xml' => $this->currentXML,
        ]);
        $this->pendingRegistered = true;

        if ($this->isOfflineContingency()) {
          $stage = 'contingência offline';
          $this->registrarContingenciaOffline();
          return;
        }

        $stage = 'comunicação com a SEFAZ';
        $this->transmitirComRecuperacao($stage);
      }
    );
  }

  /**
   * Resolve as emissões anteriores sem resposta e define série e número.
   * Fora de contingência, uma pendência sem resposta bloqueia a emissão:
   * reutilizar o número poderia duplicar uma nota já autorizada.
   */
  protected function prepararNumeracao(): void
  {
    $cnpj = (string) $this->company->getCnpj();
    $companyId = (int) $this->company->getId();
    $serie = FiscalSequence::current($companyId, (int) $this->mod, (int) $this->ambiente)['serie'];
    $label = $this->documentType() === 'NFCE' ? 'NFC-e' : 'NF-e';

    $unresolved = [];
    foreach (PendingEmissions::forSequence($cnpj, (int) $this->mod, (int) $this->ambiente, $serie, [PendingEmissions::TRANSMITTING]) as $row) {
      $outcome = PendingEmissionResolver::resolve($row, $this->tools, $this->company);
      $numero = (int) $row['numero'];

      if ($outcome === PendingEmissionResolver::UNKNOWN) {
        $unresolved[] = $numero;
      } elseif ($outcome === PendingEmissionResolver::AUTHORIZED) {
        $this->warnings[] = "A {$label} número {$numero}, enviada antes sem resposta, estava autorizada na SEFAZ e foi registrada.";
      } elseif ($outcome === PendingEmissionResolver::DENIED) {
        $this->warnings[] = "A {$label} número {$numero}, enviada antes sem resposta, foi denegada pela SEFAZ e foi registrada.";
      } elseif ($outcome === PendingEmissionResolver::TO_VOID) {
        $this->warnings[] = "O número {$numero} da {$label} não chegou à SEFAZ e precisa ser inutilizado.";
      }
    }

    if ($unresolved !== [] && !$this->isContingency()) {
      throw new HttpException(
        'Há uma emissão anterior sem situação confirmada na SEFAZ.',
        503,
        [
          'error_tags' => [sprintf(
            'A %s número %s foi enviada antes e a SEFAZ ainda não confirmou o resultado. Para não duplicar a numeração, novas emissões aguardam essa confirmação: tente de novo em instantes ou emita em contingência.',
            $label,
            implode(', ', $unresolved)
          )],
          'etapa' => 'conferência de emissões pendentes',
        ]
      );
    }

    $numero = FiscalSequence::current($companyId, (int) $this->mod, (int) $this->ambiente)['numero'];
    // Nunca reaproveita um número que ainda está em emissoes_pendentes.
    $numero = max($numero, PendingEmissions::highestNumber($cnpj, (int) $this->mod, (int) $this->ambiente, $serie) + 1);

    if ($unresolved !== []) {
      $this->warnings[] = sprintf(
        'A %s número %s segue sem resposta da SEFAZ e será conferida pelo worker de pendências.',
        $label,
        implode(', ', $unresolved)
      );
    }

    $this->serie = $serie;
    $this->numero = $numero;
  }

  protected function transmitirComRecuperacao(string &$stage): void
  {
    try {
      $this->response = $this->tools->sefazEnviaLote([$this->currentXML], PendingEmissionResolver::batchId(), 1);
    } catch (\Throwable $exception) {
      $this->logEmissionException($exception, $stage);
      $stage = 'consulta após falha de comunicação';
      $this->recuperarAposFalha($exception);
      return;
    }

    $stage = 'leitura da resposta da SEFAZ';
    $std = (new Standardize())->toStd($this->response);
    $this->setCurrentData($std);

    $stage = 'processamento da resposta da SEFAZ';
    $this->analisaRetorno($std);
  }

  /**
   * O envio falhou sem resposta: a nota pode ter sido autorizada mesmo assim.
   * Consulta a chave; só libera o número se a SEFAZ confirmar que não a recebeu.
   */
  protected function recuperarAposFalha(\Throwable $exception): void
  {
    $row = PendingEmissions::find((string) $this->currentChave);
    $outcome = $row === null
      ? PendingEmissionResolver::UNKNOWN
      : PendingEmissionResolver::resolve($row, $this->tools, $this->company);

    if (in_array($outcome, [PendingEmissionResolver::AUTHORIZED, PendingEmissionResolver::DENIED], true)) {
      $this->pendingRegistered = false;
      $this->responderEmissaoRegistrada((string) $this->currentChave);
      return;
    }

    $communication = $this->publicEmissionExceptionMessage($exception, 'comunicação com a SEFAZ');
    if (in_array($outcome, [PendingEmissionResolver::FREE, PendingEmissionResolver::TO_VOID], true)) {
      $this->pendingRegistered = false;
      throw new HttpException(
        'Não foi possível concluir a comunicação com a SEFAZ.',
        502,
        [
          'error_tags' => [$communication, 'A SEFAZ confirmou que a nota não foi recebida; nada foi emitido e o envio pode ser repetido.'],
          'etapa' => 'comunicação com a SEFAZ',
        ]
      );
    }

    throw new HttpException(
      'Não foi possível concluir a comunicação com a SEFAZ.',
      502,
      [
        'error_tags' => [
          $communication,
          'A situação da nota na SEFAZ ainda não foi confirmada. Ela será conferida pela chave antes da próxima emissão; não reenvie como uma nota nova.',
        ],
        'etapa' => 'comunicação com a SEFAZ',
        'chave' => $this->currentChave,
      ]
    );
  }

  protected function analisaRetorno($response): void
  {
    if (!is_object($response) || !isset($response->cStat)) {
      throw new \RuntimeException('A resposta da SEFAZ não contém o código de status (cStat).');
    }

    $this->setCurrentData($response);
    $this->setStatus($response->cStat);
    $status = (int) $response->cStat;

    switch ($status) {
      case 100:
      case 150:
        $this->processarEmissao($response);
        return;

      case 103:
      case 105:
        $this->processarLote($response);
        return;

      case 104:
        $this->loteProcessado($response);
        return;

      case 110:
      case 205:
      case 301:
      case 302:
      case 303:
        $this->processarDenegacao($response);
        return;

      case 204:
        // Duplicidade: esta mesma chave já foi recebida (ex.: reenvio após timeout).
        if ($this->recuperarDuplicidade()) {
          return;
        }
        break;

      case 539:
        $this->processarNumeroJaUsado($response);
        return;
    }

    $reason = isset($response->xMotivo)
      ? (string) $response->xMotivo
      : 'Motivo não informado pela SEFAZ.';

    // Rejeitada: o número não foi consumido e volta a ficar livre.
    $this->descartarPendencia();
    $this->registrarRejeicao($status, $reason);

    JsonResponse::send([
      'codigo' => $status,
      'cStat' => $status,
      'error' => $reason,
      // O xMotivo descreve a rejeição da SEFAZ; não é um erro de tag do XML.
      'error_tags' => [],
      'etapa' => 'autorização da SEFAZ',
    ], 422);
  }

  protected function processarEmissao($response)
  {
    $result = EmissionRecorder::record(
      $this->company,
      $this->documentType(),
      (string) $this->currentXML,
      (string) $this->response,
      (int) $this->ambiente
    );
    $this->pendingRegistered = false;
    $this->currentChave = $result['chave'];
    $this->numeroProtocolo = $result['protocolo'];
    $this->currentXML = $result['xml'];
    $this->currentPDF = $result['pdf'];

    JsonResponse::send([
      'chave' => $result['chave'],
      'avisos' => array_values(array_merge($this->warnings, $result['avisos'])),
      'protocolo' => $result['protocolo'],
      'link' => $result['link'],
      'xml' => $result['xml'],
      'pdf' => base64_encode($result['pdf']),
    ]);
  }

  /** Uso denegado: a nota existe na SEFAZ e consome o número, mas não tem validade. */
  protected function processarDenegacao($response): void
  {
    $result = EmissionRecorder::record(
      $this->company,
      $this->documentType(),
      (string) $this->currentXML,
      (string) $this->response,
      (int) $this->ambiente,
      EmissionRecorder::DENIED
    );
    $this->pendingRegistered = false;
    $status = (int) $response->cStat;
    $reason = (string) ($response->xMotivo ?? 'Uso denegado.');
    $this->registrarRejeicao($status, $reason);

    JsonResponse::send([
      'codigo' => $status,
      'cStat' => $status,
      'error' => $reason,
      'error_tags' => ['A SEFAZ denegou o uso: o número foi consumido e o XML denegado foi guardado.'],
      'etapa' => 'autorização da SEFAZ',
      'chave' => $result['chave'],
      'protocolo' => $result['protocolo'],
      'xml' => $result['xml'],
    ], 422);
  }

  /** cStat 204: consulta a chave e, se já autorizada, devolve a nota registrada. */
  protected function recuperarDuplicidade(): bool
  {
    if (!$this->pendingRegistered || !is_object($this->tools) || empty($this->currentChave)) {
      return false;
    }

    $row = PendingEmissions::find((string) $this->currentChave);
    if ($row === null) {
      return false;
    }

    $outcome = PendingEmissionResolver::resolve($row, $this->tools, $this->company);
    if (in_array($outcome, [PendingEmissionResolver::AUTHORIZED, PendingEmissionResolver::DENIED], true)) {
      $this->pendingRegistered = false;
      $this->responderEmissaoRegistrada((string) $this->currentChave);

      return true;
    }

    if ($outcome === PendingEmissionResolver::UNKNOWN) {
      throw new HttpException(
        'A SEFAZ informou duplicidade, mas a consulta da chave não respondeu.',
        502,
        [
          'error_tags' => ['A nota será conferida pela chave antes da próxima emissão; não reenvie como uma nota nova.'],
          'etapa' => 'autorização da SEFAZ',
          'chave' => $this->currentChave,
        ]
      );
    }

    return false;
  }

  /** cStat 539: o número já foi usado na SEFAZ com outra chave. */
  protected function processarNumeroJaUsado($response): void
  {
    $numero = (int) $this->numero;
    FiscalSequence::advancePast((int) $this->company->getId(), (int) $this->mod, (int) $this->ambiente, $numero);
    $this->descartarPendencia();
    $reason = (string) ($response->xMotivo ?? 'Duplicidade com diferença na chave de acesso.');
    $this->registrarRejeicao(539, $reason);

    JsonResponse::send([
      'codigo' => 539,
      'cStat' => 539,
      'error' => $reason,
      'error_tags' => [sprintf(
        'O número %d já existe na SEFAZ com outra chave de acesso. A numeração foi avançada para %d; reenvie a emissão.',
        $numero,
        $numero + 1
      )],
      'etapa' => 'autorização da SEFAZ',
    ], 409);
  }

  /** NFC-e emitida offline (tpEmis 9): já vale como documento e é transmitida pelo worker. */
  protected function registrarContingenciaOffline(): void
  {
    FiscalSequence::advancePast((int) $this->company->getId(), (int) $this->mod, (int) $this->ambiente, (int) $this->numero);
    $this->pendingRegistered = false;

    $warnings = $this->warnings;
    $warnings[] = 'NFC-e emitida em contingência offline. Ela será transmitida à SEFAZ pelo worker de pendências; acompanhe pelo webhook NFCE_AUTORIZADA.';
    $pdf = '';
    try {
      $pdf = DocumentPdf::render($this->documentType(), (string) $this->currentXML);
    } catch (\Throwable $exception) {
      $this->logEmissionException($exception, 'contingência offline');
      $warnings[] = 'O DANFCE de contingência não pôde ser gerado.';
    }

    JsonResponse::send([
      'status' => 'contingencia',
      'chave' => $this->currentChave,
      'avisos' => array_values($warnings),
      'protocolo' => null,
      'link' => '',
      'xml' => $this->currentXML,
      'pdf' => base64_encode($pdf),
    ], 201);
  }

  /** Responde com a nota já gravada em emissoes (autorizada ou denegada). */
  protected function responderEmissaoRegistrada(string $chave): void
  {
    $emission = (new EmissoesModel($chave))->getCurrent();
    $status = (string) (Db::one('SELECT status FROM emissoes WHERE chave = ?', [$chave])['status'] ?? '');

    if ($status === EmissionRecorder::DENIED) {
      JsonResponse::send([
        'error' => 'A SEFAZ denegou o uso desta nota.',
        'error_tags' => ['O número foi consumido e o XML denegado foi guardado.'],
        'etapa' => 'autorização da SEFAZ',
        'chave' => $emission->chave,
        'protocolo' => $emission->protocolo,
        'xml' => $emission->xml,
      ], 422);
      return;
    }

    JsonResponse::send([
      'chave' => $emission->chave,
      'avisos' => array_values($this->warnings),
      'protocolo' => $emission->protocolo,
      'link' => EmissionTracker::pdfLink((string) $emission->chave, $this->documentType()) ?? '',
      'xml' => $emission->xml,
      'pdf' => (string) $emission->pdf,
    ]);
  }

  protected function descartarPendencia(): void
  {
    if ($this->pendingRegistered && !empty($this->currentChave)) {
      PendingEmissions::delete((string) $this->currentChave);
    }
    $this->pendingRegistered = false;
  }

  protected function processarLote($response): void
  {
    if (isset($response->infRec->nRec)) {
      $this->receiptNumber = (string) $response->infRec->nRec;
    }

    if (empty($this->receiptNumber)) {
      throw new \RuntimeException(
        'A SEFAZ informou processamento assíncrono sem fornecer o número do recibo.'
      );
    }

    $this->receiptPollAttempts++;
    if ($this->receiptPollAttempts > self::MAX_RECEIPT_POLLS) {
      // A pendência continua gravada e será conferida pela chave.
      JsonResponse::send([
        'status' => 'processando',
        'codigo' => 105,
        'cStat' => 105,
        'recibo' => $this->receiptNumber,
        'chave' => $this->currentChave,
        'error' => 'O lote continua em processamento na SEFAZ.',
        'error_tags' => [],
        'etapa' => 'processamento da SEFAZ',
      ], 202);
      return;
    }

    // Evita consultas praticamente simultâneas enquanto o lote ainda está processando.
    usleep(500000);
    $this->response = $this->tools->sefazConsultaRecibo($this->receiptNumber);

    $standardize = new Standardize();
    $this->analisaRetorno($standardize->toStd($this->response));
  }

  protected function loteProcessado($response): void
  {
    if (!isset($response->protNFe)) {
      throw new \RuntimeException(
        'O lote foi processado, mas a SEFAZ não retornou o protocolo do documento fiscal.'
      );
    }

    // Para um único documento, Standardize devolve protNFe como objeto.
    // Iterar esse objeto diretamente percorre attributes/infProt, que não têm cStat.
    $protocols = is_array($response->protNFe)
      ? $response->protNFe
      : [$response->protNFe];

    foreach ($protocols as $protocol) {
      if (!is_object($protocol)) {
        throw new \RuntimeException('A SEFAZ retornou um protocolo em formato inválido.');
      }

      $result = $protocol->infProt ?? $protocol;
      $this->analisaRetorno($result);
    }
  }

  /** Grava a rejeição para o painel e dispara o webhook *_REJEITADA. */
  private function registrarRejeicao(int $status, string $reason): void
  {
    $company = $this->company ?? null;
    if (!is_object($company) || !method_exists($company, 'getCnpj')) {
      return;
    }

    EmissionTracker::rejected(
      $this->documentType(),
      (string) $company->getCnpj(),
      $this->numero ?? null,
      $this->serie ?? null,
      $status,
      $reason
    );
  }
}
