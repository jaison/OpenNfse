<?php

declare(strict_types=1);

namespace WHMCS\Database;

/**
 * Stub mínimo do Capsule do WHMCS para uso em testes.
 * Permite controlar as linhas retornadas por Capsule::table($name)->get().
 */
final class Capsule
{
    /** @var array<string, array<int, object>> */
    public static array $rows = [];

    /** @var array<string, array<int, array{0: string, 1: array<int, mixed>}>> chamadas a whereNotIn, por tabela */
    public static array $whereNotIns = [];

    public static function table(string $name): CapsuleQueryStub
    {
        return new CapsuleQueryStub($name);
    }

    /** @var array<int, string> statements recebidos por Capsule::statement() */
    public static array $statements = [];

    /** @var array<string, array<string, bool>> colunas que Capsule::schema()->hasColumn enxerga */
    public static array $columns = [];

    public static ?\Throwable $schemaError = null;

    public static ?\Throwable $getError = null;

    public static int $schemaCalls = 0;

    public static function statement(string $sql): bool
    {
        self::$statements[] = $sql;
        return true;
    }

    public static function schema(): CapsuleSchemaStub
    {
        self::$schemaCalls++;
        if (self::$schemaError !== null) {
            throw self::$schemaError;
        }

        return new CapsuleSchemaStub();
    }

    /** @var array<string, array<int, array>> linhas recebidas por insert(), por tabela */
    public static array $inserts = [];

    /** @var array<int, string> tabelas que receberam delete() */
    public static array $deletes = [];

    /** @var array<string, array<int, array>> dados recebidos por update(), por tabela */
    public static array $updates = [];

    /** Retorno de update(). 0 mantém o padrão dos testes que não simulam linha alterada. */
    public static int $updateResult = 0;

    /** @var array<string, array<int, \Closure>> closures recebidas por where(), por tabela (não são executadas) */
    public static array $whereClosures = [];

    /** Expressão SQL crua: o stub devolve o próprio texto, para os testes conferirem. */
    public static function raw(string $value): string
    {
        return $value;
    }

    /** @var array<string, array<int, array<string, mixed>>> igualdades simples recebidas por where(), por tabela */
    public static array $wheres = [];

    /**
     * Tabelas em que get(), first() e update() aplicam de verdade filtros, ordem e limite, e update() altera $rows.
     * @var array<int, string>
     */
    public static array $liveTables = [];

    /** @var array<string, \Throwable> erro lançado por first(), por tabela */
    public static array $firstErrors = [];

    public static function connection(): CapsuleConnectionStub
    {
        return new CapsuleConnectionStub();
    }

    public static function reset(): void
    {
        self::$liveTables = [];
        self::$firstErrors = [];
        self::$inserts = [];
        self::$deletes = [];
        self::$updates = [];
        self::$updateResult = 0;
        self::$whereClosures = [];
        self::$wheres = [];
        self::$whereNotIns = [];
        self::$rows = [];
        self::$statements = [];
        self::$columns = [];
        self::$schemaError = null;
        self::$getError = null;
        self::$schemaCalls = 0;
        CapsuleQueryStub::$selectRaws = [];
        CapsuleQueryStub::$whereRaws = [];
        CapsuleConnectionStub::$pdo = null;
        CapsuleConnectionStub::$selectRows = [];
        CapsuleConnectionStub::$selects = [];
        if (class_exists(\OpenNfse\Repositories\LedgerCreditRepository::class)) {
            \OpenNfse\Repositories\LedgerCreditRepository::forgetColumnCache();
        }
    }
}

final class CapsuleQueryStub
{
    /** @var array<string, mixed> igualdades simples recebidas por where(), usadas só por exists() */
    private array $equals = [];

    /** @var array<int, array{0: string, 1: \Closure}> condições (and/or) usadas só em Capsule::$liveTables */
    private array $conditions = [];

    private ?string $liveOrder = null;

    private ?int $liveLimit = null;

    public function __construct(private string $table)
    {
    }

    private function isLive(): bool
    {
        return in_array($this->table, Capsule::$liveTables, true);
    }

    private function addCondition(string $boolean, array $args): void
    {
        if ($args[0] instanceof \Closure) {
            $nested = new self($this->table);
            $args[0]($nested);
            $this->conditions[] = [$boolean, static fn (array $row): bool => $nested->matchesLive($row)];
            return;
        }
        $column = $args[0];
        $operator = count($args) === 3 ? $args[1] : '=';
        $value = $args[count($args) - 1];
        $this->conditions[] = [$boolean, static function (array $row) use ($column, $operator, $value): bool {
            $current = $row[$column] ?? null;
            return $current !== null && match ($operator) {
                '=' => (string) $current === (string) $value,
                '<>' => (string) $current !== (string) $value,
                '<=' => (string) $current <= (string) $value,
            };
        }];
    }

    private function matchesLive(array $row): bool
    {
        $result = true;
        foreach ($this->conditions as $i => [$boolean, $test]) {
            $result = $boolean === 'or' && $i > 0 ? ($result || $test($row)) : ($result && $test($row));
        }
        return $result;
    }

    /** @return array<int, object> */
    private function liveRows(): array
    {
        $rows = array_values(array_filter(
            Capsule::$rows[$this->table] ?? [],
            fn (object $row): bool => $this->matchesLive((array) $row)
        ));
        if ($this->liveOrder !== null) {
            $column = $this->liveOrder;
            usort($rows, static fn (object $a, object $b): int => $a->$column <=> $b->$column);
        }
        return array_slice($rows, 0, $this->liveLimit);
    }

    public function whereColumn(string $first, string $second): self
    {
        $this->conditions[] = ['and', static fn (array $row): bool => isset($row[$first], $row[$second])
            && $row[$first] === $row[$second]];
        return $this;
    }

    public function where(...$args): self
    {
        if ($this->isLive()) {
            $this->addCondition('and', $args);
        }
        if (count($args) === 1 && $args[0] instanceof \Closure) {
            Capsule::$whereClosures[$this->table][] = $args[0];
        } elseif (count($args) === 2 && is_string($args[0]) && is_scalar($args[1])) {
            $this->equals[$args[0]] = $args[1];
            Capsule::$wheres[$this->table][] = [$args[0] => $args[1]];
        } elseif (count($args) === 3 && is_string($args[0]) && $args[1] === '=' && is_scalar($args[2])) {
            $this->equals[$args[0]] = $args[2];
        }

        return $this;
    }

    public function orderBy(...$args): self
    {
        $this->liveOrder = (string) $args[0];
        return $this;
    }

    public function limit(...$args): self
    {
        $this->liveLimit = (int) $args[0];
        return $this;
    }

    public function lockForUpdate(): self
    {
        return $this;
    }

    public function whereIn(...$args): self
    {
        return $this;
    }

    /** Só grava a chamada (coluna e valores) em Capsule::$whereNotIns. */
    public function whereNotIn(string $column, array $values): self
    {
        Capsule::$whereNotIns[$this->table][] = [$column, $values];
        $this->conditions[] = ['and', static fn (array $row): bool => !in_array($row[$column] ?? null, $values)];

        return $this;
    }

    public function whereNull(...$args): self
    {
        $this->conditions[] = ['and', static fn (array $row): bool => ($row[$args[0]] ?? null) === null];
        return $this;
    }

    public function select(...$args): self
    {
        return $this;
    }

    /** @var array<string, array<int, array{0: string, 1: array}>> SQL e bindings recebidos por selectRaw(), por tabela */
    public static array $selectRaws = [];

    public function selectRaw(string $sql, array $bindings = []): self
    {
        self::$selectRaws[$this->table][] = [$sql, $bindings];
        return $this;
    }

    public function join(...$args): self
    {
        return $this;
    }

    /** @var array<string, array<int, string>> SQL recebido por whereRaw(), por tabela */
    public static array $whereRaws = [];

    public function whereRaw(string $sql, array $bindings = []): self
    {
        self::$whereRaws[$this->table][] = $sql;
        return $this;
    }

    public function distinct(): self
    {
        return $this;
    }

    public function groupBy(...$args): self
    {
        return $this;
    }

    public function orderByRaw(...$args): self
    {
        return $this;
    }

    public function leftJoin(...$args): self
    {
        return $this;
    }

    public function whereNotNull(...$args): self
    {
        $this->conditions[] = ['and', static fn (array $row): bool => ($row[$args[0]] ?? null) !== null];
        return $this;
    }

    public function whereNotExists(...$args): self
    {
        return $this;
    }

    public function whereBetween(...$args): self
    {
        return $this;
    }

    public function orWhere(...$args): self
    {
        if ($this->isLive()) {
            $this->addCondition('or', $args);
        }
        return $this;
    }

    public function offset(...$args): self
    {
        return $this;
    }

    /** Quantidade de linhas da tabela (ignora os filtros). */
    public function count(...$args): int
    {
        return count(Capsule::$rows[$this->table] ?? []);
    }

    /** Primeira linha compatível com as igualdades simples do where(). */
    public function first(): ?object
    {
        if (isset(Capsule::$firstErrors[$this->table])) {
            throw Capsule::$firstErrors[$this->table];
        }
        if ($this->isLive()) {
            return $this->liveRows()[0] ?? null;
        }
        foreach (Capsule::$rows[$this->table] ?? [] as $row) {
            if ($this->matchesEquals((array) $row)) {
                return $row;
            }
        }
        return null;
    }

    public function get(): array
    {
        if (Capsule::$getError !== null) {
            throw Capsule::$getError;
        }
        if ($this->isLive()) {
            return $this->liveRows();
        }

        return Capsule::$rows[$this->table] ?? [];
    }

    /** Considera só as igualdades simples do where(); a linha precisa ter a coluna com o mesmo valor. */
    public function exists(): bool
    {
        foreach (Capsule::$rows[$this->table] ?? [] as $row) {
            $row = (array) $row;
            $matches = true;
            foreach ($this->equals as $column => $value) {
                if (!array_key_exists($column, $row) || (string) $row[$column] !== (string) $value) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /** Linha sem a coluna conta como compatível, para não quebrar testes com linhas parciais. */
    private function matchesEquals(array $row): bool
    {
        foreach ($this->equals as $column => $value) {
            if (array_key_exists($column, $row) && (string) $row[$column] !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    public function update(array $data): int
    {
        Capsule::$updates[$this->table][] = $data;
        if ($this->isLive()) {
            $rows = $this->liveRows();
            foreach ($rows as $row) {
                foreach ($data as $column => $value) {
                    $row->$column = $value === $column . ' + 1' ? (int) $row->$column + 1 : $value;
                }
            }
            return count($rows);
        }
        return Capsule::$updateResult;
    }

    public function delete(): int
    {
        Capsule::$deletes[] = $this->table;
        return 1;
    }

    public function insert(array $data): bool
    {
        Capsule::$inserts[$this->table][] = $data;
        return true;
    }
}

final class CapsuleConnectionStub
{
    /** Banco real opcional (SQLite em memória) para testes de consultas cruas com select(). */
    public static ?\PDO $pdo = null;

    /** @var array<int, object> resposta de select() sem $pdo */
    public static array $selectRows = [];

    /** @var array<int, string> SQL recebido por select() */
    public static array $selects = [];

    /** @return array<int, object> */
    public function select(string $sql, array $bindings = []): array
    {
        self::$selects[] = $sql;
        if (self::$pdo === null) {
            return self::$selectRows;
        }
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    public function transaction(callable $callback): mixed
    {
        return $callback();
    }
}

final class CapsuleSchemaStub
{
    public function hasColumn(string $table, string $column): bool
    {
        return (bool) (Capsule::$columns[$table][$column] ?? false);
    }
}
