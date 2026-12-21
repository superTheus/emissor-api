<?php

namespace App\Controllers\Fiscal;

use App\Controllers\UtilsController;
use stdClass;

/**
 * Controller para emissão de NFe para empresas do Simples Nacional (CRT 1)
 *
 * Para empresas optantes pelo regime do Simples Nacional, que unifica impostos em guia única.
 * Utiliza ICMSSN com CSOSN (Código de Situação da Operação no Simples Nacional)
 */
class CRT1Controller extends BaseFiscalController
{
  /**
   * Processa os impostos específicos do Simples Nacional
   */
  protected function processarImpostosProduto($produto, $index)
  {
    $item = $index + 1;

    // Verificar se é combustível
    if (isset($produto['codigo_anp']) && !empty($produto['codigo_anp'])) {
      $this->nfe->tagcomb($this->addCombustivelTag($produto, $index));
      $icmsCombustivel = $this->addICMSCombTag($produto, $index);
      $this->nfe->tagICMS($icmsCombustivel);
      $this->baseTotalIcms += floatval($icmsCombustivel->vBC ?? 0);
    } else {
      $icmssnData = $this->generateIcmssnData($produto, $item);
      $this->nfe->tagICMSSN($icmssnData);

      if (in_array($icmssnData->CSOSN, ['201', '202', '203', '900']) && isset($icmssnData->vBC)) {
        $this->baseTotalIcms += $icmssnData->vBC;
      }
    }

    $this->nfe->tagPIS($this->generatePisDataSimple($produto, $item));
    $this->nfe->tagCOFINS($this->generateConfinsDataSimple($produto, $item));

    $this->nfe->tagIBSCBS($this->generateIBSCBSData($produto, $item));
  }

  /**
   * Gera dados do ICMS para Simples Nacional a partir do CSOSN do produto
   * (cst_icms). CSOSN 101/201 exigem aliquota_credito: não há percentual padrão.
   */
  protected function generateIcmssnData($produto, $item)
  {
    $csosn = (string) ($produto['cst_icms'] ?? '102');
    $csosn = UtilsController::validaCSOSN($csosn) ? $csosn : '102';
    $std = $this->buildIcmssn($produto, (int) $item, $csosn, (float) $this->baseCalculo);

    if ($csosn === '900') {
      $valorIcms = (float) $std->vICMS;
      $this->totalIcms += $valorIcms;
      $this->totalImposto += $valorIcms;
      $this->totalImpostoProduto += $valorIcms;
    }

    if (isset($std->vCredICMSSN)) {
      $this->valorIcms = (float) $std->vCredICMSSN;
    }

    return $std;
  }

  /**
   * Gera dados de PIS simplificados para Simples Nacional
   */
  protected function generatePisDataSimple($produto, $item)
  {
    $aliquotaPIS = $produto['aliquota_pis'] ?? 0.00;
    $valorPis = $produto['total'] * ($aliquotaPIS / 100);
    // CST inválido é recusado na validação; aqui só completa os 2 dígitos.
    $cst = UtilsController::normalizaCST($produto['cst_pis'] ?? '06') ?? '06';

    $std = new stdClass();
    $std->item = $item;
    $std->CST = $cst; // Operação Tributável - Alíquota Zero
    $std->vBC = number_format($produto['total'], 2, ".", "");
    $std->pPIS = number_format($aliquotaPIS, 2, ".", "");
    $std->vPIS = number_format($valorPis, 2, ".", "");

    $this->totalPIS += floatval($std->vPIS);
    $this->totalImposto += floatval($std->vPIS);
    $this->totalImpostoProduto += floatval($std->vPIS);

    return $std;
  }

  protected function generateIBSCBSData(array $produto, int $item)
  {
    $std = new stdClass();

    // Obrigatórios
    $std->item       = $item;
    $std->CST        = $produto['cst_ibscbs'] ?? '000';
    $std->cClassTrib = $produto['cclasstrib_ibscbs'] ?? '000001';

    // Base de cálculo
    $std->vBC = number_format((float) $this->baseCalculo, 2, '.', '');
    $this->baseIBS += (float) $std->vBC;

    /**
     * ==============================
     * IBS - Competência da UF
     * ==============================
     */
    $std->gIBSUF_pIBSUF  = $this->aliquotaIbsEstadual ?? 0.10;
    $std->gIBSUF_vIBSUF  = number_format(
      $std->vBC * ($std->gIBSUF_pIBSUF / 100),
      2,
      '.',
      ''
    );

    /**
     * ==============================
     * IBS - Competência do Município
     * ==============================
     */
    $std->gIBSMun_pIBSMun = $this->aliquotaIbsMunicipal ?? 0.00;
    $std->gIBSMun_vIBSMun = number_format(
      $std->vBC * ($std->gIBSMun_pIBSMun / 100),
      2,
      '.',
      ''
    );

    /**
     * ==============================
     * CBS - Federal
     * ==============================
     */
    $std->gCBS_pCBS = $this->aliquotaCbs ?? 0.9000;
    $std->gCBS_vCBS = number_format(
      $std->vBC * ($std->gCBS_pCBS / 100),
      2,
      '.',
      ''
    );

    $this->totalIBSUF += floatval($std->gIBSUF_vIBSUF);
    $this->totalIBSMun += floatval($std->gIBSMun_vIBSMun);
    $this->totalCBS += floatval($std->gCBS_vCBS);

    $this->totalIBS += floatval($std->gIBSUF_vIBSUF) + floatval($std->gIBSMun_vIBSMun);

    return $std;
  }

  /**
   * Gera dados de COFINS simplificados para Simples Nacional
   */
  protected function generateConfinsDataSimple($produto, $item)
  {
    $aliquotaCOFINS = $produto['aliquota_cofins'] ?? 0.00;
    $valorCOFINS = $produto['total'] * ($aliquotaCOFINS / 100);
    // CST inválido é recusado na validação; aqui só completa os 2 dígitos.
    $cst = UtilsController::normalizaCST($produto['cst_cofins'] ?? '06') ?? '06';

    $std = new stdClass();
    $std->item = $item;
    $std->CST = $cst; // Operação Tributável - Alíquota Zero
    $std->vBC = number_format($produto['total'], 2, ".", "");
    $std->pCOFINS = number_format($aliquotaCOFINS, 2, ".", "");
    $std->vCOFINS = number_format($valorCOFINS, 2, ".", "");

    $this->totalCOFINS += floatval($std->vCOFINS);
    $this->totalImposto += floatval($std->vCOFINS);
    $this->totalImpostoProduto += floatval($std->vCOFINS);

    return $std;
  }
}
