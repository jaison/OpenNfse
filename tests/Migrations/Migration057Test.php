<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Migrations;

use OpenNfse\Migrations\Migrator;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class Migration057Test extends TestCase
{
    private const FILE = '/migrations/057_dedup_notas_history_emissao.sql';

    protected function setUp(): void
    {
        parent::setUp();
        Capsule::reset();
        Migrator::resetForTests();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        Migrator::resetForTests();
        parent::tearDown();
    }

    /**
     * @return array<int, string>
     */
    private function statements(): array
    {
        $sql = trim((string) file_get_contents(dirname(__DIR__, 2) . self::FILE));

        return array_values(array_filter(array_map(static fn (string $s): string => rtrim(trim($s), ';'), preg_split('/;\s*[\r\n]+/', $sql) ?: [])));
    }

    public function testDeletesOnlyTheIncompleteEmissionRow(): void
    {
        $statements = $this->statements();
        $this->assertCount(1, $statements);
        $stmt = $statements[0];

        $this->assertStringStartsWith('DELETE h1 FROM mod_opennfse_notas_history h1 INNER JOIN mod_opennfse_notas_history h2 ON', $stmt);
        foreach (['DROP ', 'ALTER ', 'INSERT ', 'TRUNCATE ', 'UPDATE '] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, strtoupper($stmt));
        }

        // Só EMISSAO, dos dois lados: cancelamento e snapshot ficam.
        $this->assertStringContainsString("WHERE h1.tipo_registro = 'EMISSAO'", $stmt);
        $this->assertStringContainsString("h2.tipo_registro = 'EMISSAO'", $stmt);
        // Sai só a linha sem chave, com DPS preenchida.
        $this->assertStringContainsString("h1.id_dps IS NOT NULL AND h1.id_dps <> ''", $stmt);
        $this->assertStringContainsString("(h1.chave_acesso IS NULL OR h1.chave_acesso = '')", $stmt);
        // A que fica tem chave, mesma DPS e mesma fatura (os pares do backfill têm fatura diferente).
        $this->assertStringContainsString("h2.chave_acesso IS NOT NULL AND h2.chave_acesso <> ''", $stmt);
        $this->assertStringContainsString('h2.id_dps = h1.id_dps', $stmt);
        $this->assertStringContainsString('h2.invoiceid = h1.invoiceid', $stmt);
        $this->assertStringContainsString("(COALESCE(h1.numero_nf, '') = '' OR COALESCE(h2.numero_nf, '') = '' OR h1.numero_nf = h2.numero_nf)", $stmt);
        $this->assertStringContainsString('h2.id <> h1.id', $stmt);
    }

    public function testMigratorRunsTheStatement(): void
    {
        (new Migrator())->up();

        $ran = array_values(array_filter(
            Capsule::$statements,
            static fn (string $sql): bool => str_starts_with($sql, 'DELETE h1 FROM mod_opennfse_notas_history')
        ));
        $this->assertSame($this->statements(), array_map(static fn (string $s): string => rtrim($s, ';'), $ran));
    }
}
