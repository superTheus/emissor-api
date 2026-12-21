<?php

namespace App\Services\Fiscal;

use App\Controllers\UtilsController;
use NFePHP\DA\NFe\Danfce;
use NFePHP\DA\NFe\Danfe;

/** DANFE (NF-e) e DANFCE (NFC-e). O rodapé do integrador vem de DANFE_RODAPE, se configurado. */
final class DocumentPdf
{
  public static function render(string $type, string $xml): string
  {
    if ($type === 'NFCE') {
      $document = new Danfce($xml);
      $document->setPaperWidth(80);
      $document->setMargins(2);
      $document->setOffLineDoublePrint(false);
    } else {
      $document = new Danfe($xml);
    }
    $document->setDefaultFont('arial');

    $footer = trim((string) UtilsController::environment('DANFE_RODAPE', ''));
    if ($footer !== '') {
      $document->creditsIntegratorFooter($footer);
    }

    return $document->render();
  }
}
