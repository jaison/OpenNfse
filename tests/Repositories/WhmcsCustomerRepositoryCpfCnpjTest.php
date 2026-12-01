<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Repositories;

use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Repositories\WhmcsCustomerRepository;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** CPF/CNPJ do tomador lido do custom field. Documentos fictícios. */
final class WhmcsCustomerRepositoryCpfCnpjTest extends TestCase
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

    private static function ler(string $valor): string
    {
        Capsule::$rows['tblcustomfieldsvalues'] = [(object) ['value' => $valor]];

        return (new WhmcsCustomerRepository())->getCpfCnpjFromCustomField(10, 5);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function valoresAceitos(): array
    {
        return [
            'CPF com máscara' => ['123.456.789-09', '12345678909'],
            'CPF com texto' => ['CPF: 123.456.789-09', '12345678909'],
            'CNPJ numérico com máscara' => ['11.222.333/0001-81', '11222333000181'],
            'CNPJ numérico sem máscara' => ['11222333000181', '11222333000181'],
            'CNPJ alfanumérico' => ['12.ABC.345/01DE-35', '12ABC34501DE35'],
            'CNPJ alfanumérico minúsculo' => [' 12abc34501de35 ', '12ABC34501DE35'],
        ];
    }

    /**
     * @dataProvider valoresAceitos
     */
    public function testNormaliza(string $valor, string $esperado): void
    {
        self::assertSame($esperado, self::ler($valor));
    }

    public function testVazio(): void
    {
        $this->expectException(NfseValidationException::class);
        $this->expectExceptionMessage('CPF/CNPJ do tomador não informado (custom field).');
        self::ler('  ');
    }

    public function testTamanhoErrado(): void
    {
        $this->expectException(NfseValidationException::class);
        $this->expectExceptionMessage('CPF/CNPJ do tomador inválido (tamanho).');
        self::ler('123.456.789');
    }

    public function testCnpjAlfanumericoComDvErrado(): void
    {
        $this->expectException(NfseValidationException::class);
        $this->expectExceptionMessage('CNPJ alfanumérico do tomador inválido (dígito verificador não confere).');
        self::ler('12.ABC.345/01DE-36');
    }
}
