<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Repositories;

use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Repositories\SequenceRepository;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** Chave do sequencial pelo CNPJ do emissor. Documentos fictícios. */
final class SequenceRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        parent::tearDown();
    }

    /** @return mixed valor do where() por coluna */
    private static function filtro(string $coluna): mixed
    {
        foreach (Capsule::$wheres['mod_opennfse_sequences'] ?? [] as $where) {
            if (array_key_exists($coluna, $where)) {
                return $where[$coluna];
            }
        }

        return null;
    }

    public function testCnpjNumericoComMascaraBateComALinhaQueJaExiste(): void
    {
        Capsule::$rows['mod_opennfse_sequences'] = [(object) ['id' => 3, 'last_number' => 41]];

        $next = (new SequenceRepository())->next('producao', '12.345.678/0001-95', '1');

        self::assertSame(42, $next);
        self::assertSame('12345678000195', self::filtro('cnpj_emissor'));
        self::assertSame([['last_number' => 42]], Capsule::$updates['mod_opennfse_sequences']);
    }

    public function testCnpjAlfanumericoFicaEmMaiusculasSemMascara(): void
    {
        $next = (new SequenceRepository())->next('homologacao', '12.abc.345/01de-35', '1');

        self::assertSame(1, $next);
        self::assertSame('12ABC34501DE35', self::filtro('cnpj_emissor'));
        self::assertSame('12ABC34501DE35', Capsule::$inserts['mod_opennfse_sequences'][0]['cnpj_emissor']);
    }

    public function testCnpjVazioContinuaRecusado(): void
    {
        $this->expectException(NfseModuleException::class);
        (new SequenceRepository())->next('producao', '../-', '1');
    }
}
