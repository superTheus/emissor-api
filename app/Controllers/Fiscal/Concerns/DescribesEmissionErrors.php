<?php

namespace App\Controllers\Fiscal\Concerns;

/** Mensagens públicas e log das falhas de emissão (NF-e e NFC-e). */
trait DescribesEmissionErrors
{
  protected function nfeErrors(): array
  {
    if (!is_object($this->nfe) || !method_exists($this->nfe, 'getErrors')) {
      return [];
    }

    return array_values(array_unique(array_filter(
      array_map(static fn($error) => trim((string) $error), $this->nfe->getErrors()),
      static fn($error) => $error !== ''
    )));
  }

  protected function emissionErrorTags(\Throwable $exception, string $stage): array
  {
    $errors = $this->nfeErrors();
    $publicMessage = $this->publicEmissionExceptionMessage($exception, $stage);

    if ($publicMessage !== '') {
      $errors[] = $publicMessage;
    }

    if ($errors === []) {
      $errors[] = "Falha na etapa: {$stage}.";
    }

    return array_values(array_unique($errors));
  }

  protected function publicEmissionExceptionMessage(\Throwable $exception, string $stage): string
  {
    $message = trim(preg_replace('/\s+/', ' ', $exception->getMessage()) ?? '');

    if (preg_match('/certificate unknown|unknown ca|alert bad certificate/i', $message)) {
      return 'A SEFAZ recusou o certificado digital apresentado. Verifique a validade, a titularidade e a cadeia de certificação do PFX.';
    }

    if ($stage === 'assinatura digital') {
      return 'Não foi possível assinar o XML. Verifique a validade, o arquivo e a senha do certificado digital da empresa.';
    }

    if (preg_match('/could not load PEM client certificate|bad end line/i', $message)) {
      return 'O PFX foi lido, mas o certificado PEM temporário usado na conexão com a SEFAZ ficou malformado.';
    }

    if (preg_match('/certific|certificate|private key|openssl|pfx|pkcs/i', $message)) {
      return 'Não foi possível usar o certificado digital da empresa. Verifique o arquivo, a senha e a validade.';
    }

    if (preg_match('/timed? out|timeout|could not resolve|connection refused|failed to connect|curl|soap|webservice/i', $message)) {
      return 'Não foi possível conectar ao serviço da SEFAZ. Tente novamente e verifique a disponibilidade do autorizador.';
    }

    if (preg_match('/SQLSTATE|PDO|password|senha|secret|BEGIN [A-Z ]*PRIVATE KEY|Stack trace/i', $message)) {
      return "Falha interna na etapa: {$stage}.";
    }

    if ($message !== '' && !str_contains($message, '<NFe') && mb_strlen($message) <= 500) {
      return $message;
    }

    return "Falha na etapa: {$stage}.";
  }

  protected function logEmissionException(\Throwable $exception, string $stage): void
  {
    error_log(sprintf(
      '[%s][%s] %s: %s em %s:%d',
      $this->documentType() === 'NFCE' ? 'NFC-e' : 'NF-e',
      $stage,
      get_class($exception),
      $exception->getMessage(),
      $exception->getFile(),
      $exception->getLine()
    ));
  }
}
