<?php

namespace App\Models\Concerns;

trait FindsByFilters
{
  abstract protected function filterableColumns(): array;

  protected function defaultOrderBy(): ?array
  {
    return null;
  }

  /**
   * Condições fixas aplicadas a toda consulta (ex.: escopo da conta autenticada).
   * Formato: [['sql' => 'conta_id = :__conta', 'params' => [':__conta' => 1]], ...]
   */
  protected function scopeConditions(): array
  {
    return [];
  }

  protected function findByFilters($filters = [], $limit = null): array
  {
    if ($filters === null) {
      $filters = [];
    }

    if (!is_array($filters)) {
      throw new \InvalidArgumentException('Os filtros precisam ser um objeto JSON.');
    }

    $allowedColumns = $this->filterableColumns();
    foreach (array_keys($filters) as $column) {
      if (!in_array($column, $allowedColumns, true)) {
        throw new \InvalidArgumentException("Filtro não permitido: {$column}");
      }
    }

    if ($limit !== null && (!is_numeric($limit) || (int) $limit < 1)) {
      throw new \InvalidArgumentException('O limite precisa ser um inteiro maior que zero.');
    }

    $sql = "SELECT * FROM {$this->table}";
    $conditions = array_map(
      static fn(string $column): string => "{$column} = :{$column}",
      array_keys($filters)
    );
    $scopeParams = [];
    foreach ($this->scopeConditions() as $scope) {
      $conditions[] = $scope['sql'];
      $scopeParams += $scope['params'];
    }
    if ($conditions !== []) {
      $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $orderBy = $this->defaultOrderBy();
    if ($orderBy !== null) {
      [$column, $direction] = $orderBy;
      $direction = strtoupper((string) $direction);

      if (!in_array($column, $allowedColumns, true) || !in_array($direction, ['ASC', 'DESC'], true)) {
        throw new \LogicException('Ordenação padrão inválida no Model.');
      }

      $sql .= " ORDER BY {$column} {$direction}";
    }

    if ($limit !== null) {
      $sql .= ' LIMIT :limit';
    }

    $statement = $this->conn->prepare($sql);
    foreach ($filters as $column => $value) {
      $statement->bindValue(":{$column}", $value);
    }
    foreach ($scopeParams as $name => $value) {
      $statement->bindValue($name, $value);
    }

    if ($limit !== null) {
      $statement->bindValue(':limit', (int) $limit, \PDO::PARAM_INT);
    }

    $statement->execute();

    return $statement->fetchAll(\PDO::FETCH_ASSOC);
  }
}
