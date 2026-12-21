<?php

namespace App\Models;

use App\Auth\AuthContext;
use App\Controllers\UtilsController;
use App\Models\Concerns\FindsByFilters;
use App\Services\Billing;
use App\Services\EmissionTracker;
use stdClass;

class EmissoesModel extends Connection
{
  use FindsByFilters;

  private $conn;
  private $chave;
  private $numero;
  private $serie;
  private $empresa;
  private $xml;
  private $pdf;
  private $tipo;
  private $protocolo;
  private $sequencia_cc;
  private string $status = 'autorizada';
  /** Ambiente já conhecido (sandbox/production); sem ele, vem do dono da empresa. */
  private ?string $ambiente = null;
  private $table = 'emissoes';

  public function __construct($chave = null)
  {
    $this->conn = $this->openConnection();

    if ($chave) {
      $this->setChave($chave);
      $this->getById();
    }
  }

  private function getById()
  {
    $sql = "SELECT * FROM {$this->table} WHERE chave = :chave";
    if (AuthContext::isScoped()) {
      $sql .= ' AND conta_id = :conta_id';
    }

    try {
      $stmt = $this->conn->prepare($sql);
      $stmt->bindParam(':chave', $this->chave);
      if (AuthContext::isScoped()) {
        $stmt->bindValue(':conta_id', AuthContext::accountId(), \PDO::PARAM_INT);
      }
      $stmt->execute();

      $emissao = $stmt->fetch(\PDO::FETCH_ASSOC);
      if (!$emissao) {
        throw new \RuntimeException('Emissão não encontrada.');
      }
      $this->setNumero($emissao['numero']);
      $this->setProtocolo($emissao['protocolo']);
      $this->setChave($emissao['chave']);
      $this->setSerie($emissao['serie']);
      $this->setEmpresa($emissao['empresa']);
      $this->setXml($emissao['xml']);
      $this->setPdf($emissao['pdf']);
      $this->setTipo($emissao['tipo']);
      $this->setSequencia_cc($emissao['sequencia_cc']);
    } catch (\PDOException $e) {
      throw new \RuntimeException('Erro ao carregar a emissão.', 0, $e);
    }
  }

  public function getCurrent()
  {
    $data = new stdClass();
    $data->chave = $this->getChave();
    $data->protocolo = $this->getProtocolo();
    $data->numero = $this->getNumero();
    $data->serie = $this->getSerie();
    $data->empresa = $this->getEmpresa();
    $data->xml = $this->getXml();
    $data->pdf = $this->getPdf();
    $data->tipo = $this->getTipo();
    $data->sequencia_cc = $this->getSequencia_cc();
    return $data;
  }

  public function find($filter = [], $limit = null)
  {
    $filter = $filter ?? [];
    if (is_array($filter) && isset($filter['empresa'])) {
      $filter['empresa'] = UtilsController::soNumero($filter['empresa']);
    }

    return $this->findByFilters($filter, $limit);
  }

  protected function filterableColumns(): array
  {
    return ['chave', 'numero', 'serie', 'empresa', 'tipo', 'protocolo', 'status'];
  }

  protected function scopeConditions(): array
  {
    if (!AuthContext::isScoped()) {
      return [];
    }

    $conditions = [
      ['sql' => 'conta_id = :__conta_id', 'params' => [':__conta_id' => AuthContext::accountId()]],
    ];

    // O painel filtra pelo ambiente do seletor; a chave de API enxerga os dois.
    $environment = AuthContext::environmentFilter();
    if ($environment !== null) {
      $conditions[] = ['sql' => 'ambiente = :__ambiente', 'params' => [':__ambiente' => $environment]];
    }

    return $conditions;
  }

  public function create()
  {
    $sql = "INSERT INTO {$this->table} (chave, numero, serie, empresa, xml, pdf, tipo, protocolo, conta_id, ambiente, status, valor, destinatario, created_at)
            VALUES (:chave, :numero, :serie, :empresa, :xml, :pdf, :tipo, :protocolo, :conta_id, :ambiente, :status, :valor, :destinatario, :created_at)";

    $owner = EmissionTracker::ownership((string) $this->empresa);
    if ($this->ambiente !== null) {
      $owner['ambiente'] = $this->ambiente;
    }
    $summary = EmissionTracker::summaryFromXml($this->xml);

    try {
      $stmt = $this->conn->prepare($sql);
      $stmt->bindParam(':chave', $this->chave);
      $stmt->bindParam(':numero', $this->numero);
      $stmt->bindParam(':serie', $this->serie);
      $stmt->bindParam(':empresa', $this->empresa);
      $stmt->bindParam(':xml', $this->xml);
      $stmt->bindParam(':pdf', $this->pdf);
      $stmt->bindParam(':tipo', $this->tipo);
      $stmt->bindParam(':protocolo', $this->protocolo);
      $stmt->bindValue(':conta_id', $owner['conta_id'], $owner['conta_id'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
      $stmt->bindValue(':ambiente', $owner['ambiente']);
      $stmt->bindValue(':status', $this->status);
      $stmt->bindValue(':valor', $summary['valor']);
      $stmt->bindValue(':destinatario', $summary['destinatario']);
      $stmt->bindValue(':created_at', date('Y-m-d H:i:s'));
      $stmt->execute();
    } catch (\PDOException $e) {
      throw new \RuntimeException('Erro ao salvar a emissão.', 0, $e);
    }

    // Denegada ou recuperada já cancelada: fica registrada, mas não é uma autorização nova.
    if ($this->status !== 'autorizada') {
      return;
    }

    EmissionTracker::authorized([
      'conta_id' => $owner['conta_id'],
      'ambiente' => $owner['ambiente'],
      'tipo' => $this->tipo,
      'empresa' => $this->empresa,
      'chave' => $this->chave,
      'numero' => $this->numero,
      'serie' => $this->serie,
      'protocolo' => $this->protocolo,
      'valor' => $summary['valor'],
      'destinatario' => $summary['destinatario'],
    ]);

    Billing::afterAuthorized($owner['conta_id'], $owner['ambiente']);
  }

  public function update($data = null)
  {
    $sql = "UPDATE {$this->table} SET numero = :numero, serie = :serie, empresa = :empresa, xml = :xml, pdf = :pdf, tipo = :tipo, protocolo = :protocolo, sequencia_cc = :sequencia_cc WHERE chave = :chave";

    if ($data) {
      foreach ($data as $column => $value) {
        $this->$column = $value;
      }
    }

    try {
      $stmt = $this->conn->prepare($sql);
      $stmt->bindParam(':chave', $this->chave);
      $stmt->bindParam(':numero', $this->numero);
      $stmt->bindParam(':serie', $this->serie);
      $stmt->bindParam(':empresa', $this->empresa);
      $stmt->bindParam(':xml', $this->xml);
      $stmt->bindParam(':pdf', $this->pdf);
      $stmt->bindParam(':tipo', $this->tipo);
      $stmt->bindParam(':protocolo', $this->protocolo);
      $stmt->bindParam(':sequencia_cc', $this->sequencia_cc);
      $stmt->execute();
    } catch (\PDOException $e) {
      throw new \RuntimeException('Erro ao atualizar a emissão.', 0, $e);
    }
  }

  /**
   * Get the value of chave
   */
  public function getChave()
  {
    return $this->chave;
  }

  /**
   * Set the value of chave
   *
   * @return  self
   */
  public function setChave($chave)
  {
    $this->chave = $chave;

    return $this;
  }

  /**
   * Get the value of numero
   */
  public function getNumero()
  {
    return $this->numero;
  }

  /**
   * Set the value of numero
   *
   * @return  self
   */
  public function setNumero($numero)
  {
    $this->numero = $numero;

    return $this;
  }

  /**
   * Get the value of serie
   */
  public function getSerie()
  {
    return $this->serie;
  }

  /**
   * Set the value of serie
   *
   * @return  self
   */
  public function setSerie($serie)
  {
    $this->serie = $serie;

    return $this;
  }

  /**
   * Get the value of empresa
   */
  public function getEmpresa()
  {
    return $this->empresa;
  }

  /**
   * Set the value of empresa
   *
   * @return  self
   */
  public function setEmpresa($empresa)
  {
    $this->empresa = $empresa;

    return $this;
  }

  /**
   * Get the value of xml
   */
  public function getXml()
  {
    return $this->xml;
  }

  /**
   * Set the value of xml
   *
   * @return  self
   */
  public function setXml($xml)
  {
    $this->xml = $xml;

    return $this;
  }

  /**
   * Get the value of pdf
   */
  public function getPdf()
  {
    return $this->pdf;
  }

  /**
   * Set the value of pdf
   *
   * @return  self
   */
  public function setPdf($pdf)
  {
    $this->pdf = $pdf;

    return $this;
  }

  /**
   * Get the value of tipo
   */
  public function getTipo()
  {
    return $this->tipo;
  }

  /**
   * Set the value of tipo
   *
   * @return  self
   */
  public function setTipo($tipo)
  {
    $this->tipo = $tipo;

    return $this;
  }

  /**
   * Get the value of protocolo
   */
  public function getProtocolo()
  {
    return $this->protocolo;
  }

  /**
   * Set the value of protocolo
   *
   * @return  self
   */
  public function setProtocolo($protocolo)
  {
    $this->protocolo = $protocolo;

    return $this;
  }

  /**
   * Get the value of sequencia_cc
   */
  public function getSequencia_cc()
  {
    return $this->sequencia_cc;
  }

  /**
   * Set the value of sequencia_cc
   *
   * @return  self
   */
  public function setStatus(string $status): self
  {
    $this->status = $status;

    return $this;
  }

  public function setAmbiente(?string $ambiente): self
  {
    $this->ambiente = $ambiente;

    return $this;
  }

  public function setSequencia_cc($sequencia_cc)
  {
    $this->sequencia_cc = $sequencia_cc;

    return $this;
  }
}
