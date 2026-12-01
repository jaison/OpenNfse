<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Helpers;

use OpenNfse\Helpers\DocumentoFiscal;
use PHPUnit\Framework\TestCase;

/**
 * CPF e CNPJ (numérico e alfanumérico). Documentos fictícios: o exemplo oficial
 * da Receita (12.ABC.345/01DE-35) e outros com DV calculado.
 */
final class DocumentoFiscalTest extends TestCase
{
    private const EXEMPLO_RECEITA = '12ABC34501DE35';

    public function testExemploOficialDaReceita(): void
    {
        self::assertSame(self::EXEMPLO_RECEITA, DocumentoFiscal::normalizar('12.ABC.345/01DE-35'));
        self::assertSame(DocumentoFiscal::CNPJ, DocumentoFiscal::tipo('12.ABC.345/01DE-35'));
        self::assertTrue(DocumentoFiscal::cnpjValido('12.ABC.345/01DE-35'));
        self::assertTrue(DocumentoFiscal::valido(self::EXEMPLO_RECEITA));
        self::assertTrue(DocumentoFiscal::ehCnpjAlfanumerico(self::EXEMPLO_RECEITA));
        self::assertSame('12.ABC.345/01DE-35', DocumentoFiscal::formatar(self::EXEMPLO_RECEITA));
        self::assertSame('35', DocumentoFiscal::calcularDvCnpj('12ABC34501DE'));
    }

    public function testMinusculasEMascaraViramMaiusculasSemMascara(): void
    {
        self::assertSame(self::EXEMPLO_RECEITA, DocumentoFiscal::normalizar('12abc34501de35'));
        self::assertSame(self::EXEMPLO_RECEITA, DocumentoFiscal::normalizar(' 12.abc.345/01de-35 '));
        self::assertSame('AB1CD2EF000170', DocumentoFiscal::normalizar('ab.1cd.2ef/0001-70'));
        self::assertTrue(DocumentoFiscal::cnpjValido('12.abc.345/01de-35'));
        self::assertSame('12.ABC.345/01DE-35', DocumentoFiscal::formatar('12abc34501de35'));
    }

    /** @return array<string, array{0: string}> */
    public static function cnpjsAlfanumericosValidos(): array
    {
        return [
            'exemplo da Receita' => [self::EXEMPLO_RECEITA],
            'letras no início' => ['AB1CD2EF000170'],
            'só a raiz com letras' => ['Z9Y8X7W6000105'],
            'quase tudo letra' => ['OPENFS00000150'],
        ];
    }

    /**
     * @dataProvider cnpjsAlfanumericosValidos
     */
    public function testDvDoCnpjAlfanumerico(string $cnpj): void
    {
        self::assertTrue(DocumentoFiscal::cnpjValido($cnpj));
        self::assertSame(substr($cnpj, 12), DocumentoFiscal::calcularDvCnpj(substr($cnpj, 0, 12)));
    }

    public function testDvErradoNoCnpjAlfanumerico(): void
    {
        self::assertFalse(DocumentoFiscal::cnpjValido('12ABC34501DE36'));
        self::assertFalse(DocumentoFiscal::cnpjValido('12ABC34501DE53'));
        self::assertFalse(DocumentoFiscal::valido('12.ABC.345/01DE-36'));
        // Formato continua de CNPJ: o tipo não depende do DV.
        self::assertSame(DocumentoFiscal::CNPJ, DocumentoFiscal::tipo('12ABC34501DE36'));
        self::assertTrue(DocumentoFiscal::ehCnpjAlfanumerico('12ABC34501DE36'));
    }

    public function testDvTemQueSerNumerico(): void
    {
        self::assertNull(DocumentoFiscal::tipo('12ABC34501DEAB'));
        self::assertFalse(DocumentoFiscal::cnpjValido('12ABC34501DEAB'));
        self::assertNull(DocumentoFiscal::calcularDvCnpj('12ABC34501D'));
    }

    public function testCnpjNumericoContinuaIgual(): void
    {
        self::assertSame('11222333000181', DocumentoFiscal::normalizar('11.222.333/0001-81'));
        self::assertSame('12345678000195', DocumentoFiscal::normalizar('12345678000195'));
        self::assertSame(DocumentoFiscal::CNPJ, DocumentoFiscal::tipo('11.222.333/0001-81'));
        self::assertTrue(DocumentoFiscal::cnpjValido('11.222.333/0001-81'));
        self::assertFalse(DocumentoFiscal::cnpjValido('11.222.333/0001-82'));
        self::assertFalse(DocumentoFiscal::cnpjValido('00000000000000'));
        self::assertFalse(DocumentoFiscal::ehCnpjAlfanumerico('11222333000181'));
        self::assertSame('11.222.333/0001-81', DocumentoFiscal::formatar('11222333000181'));
        self::assertSame('81', DocumentoFiscal::calcularDvCnpj('112223330001'));
    }

    public function testCpfContinuaIgual(): void
    {
        self::assertSame('12345678909', DocumentoFiscal::normalizar('123.456.789-09'));
        self::assertSame(DocumentoFiscal::CPF, DocumentoFiscal::tipo('123.456.789-09'));
        self::assertTrue(DocumentoFiscal::ehCpf('12345678909'));
        self::assertFalse(DocumentoFiscal::ehCnpj('12345678909'));
        self::assertTrue(DocumentoFiscal::cpfValido('123.456.789-09'));
        self::assertFalse(DocumentoFiscal::cpfValido('123.456.789-00'));
        self::assertFalse(DocumentoFiscal::cpfValido('111.111.111-11'));
        self::assertSame('123.456.789-09', DocumentoFiscal::formatar('12345678909'));
    }

    /**
     * Antes o módulo tirava tudo que não era dígito. Texto em volta de um
     * documento numérico continua sendo descartado.
     */
    public function testTextoEmVoltaDoNumeroContinuaDescartado(): void
    {
        self::assertSame('12345678909', DocumentoFiscal::normalizar('CPF 123.456.789-09'));
        self::assertSame('11222333000181', DocumentoFiscal::normalizar('CNPJ: 11.222.333/0001-81'));
        // 11 números com DV errado: igual ao que era (só os números).
        self::assertSame('12345678900', DocumentoFiscal::normalizar('CPF 123.456.789-00'));
    }

    public function testValoresForaDoFormato(): void
    {
        self::assertSame('', DocumentoFiscal::normalizar(''));
        self::assertSame('', DocumentoFiscal::normalizar('---'));
        self::assertNull(DocumentoFiscal::tipo(''));
        self::assertNull(DocumentoFiscal::tipo('123'));
        self::assertNull(DocumentoFiscal::tipo('1234567890123'));
        self::assertNull(DocumentoFiscal::tipo('ABC4567890123'));
        self::assertFalse(DocumentoFiscal::valido('123'));
        self::assertSame('123', DocumentoFiscal::formatar('123'));
        self::assertSame('abc', DocumentoFiscal::formatar('abc'));
    }

    /**
     * @dataProvider idsDps
     */
    public function testCorpoDoIdDps(string $corpo, bool $aceito): void
    {
        self::assertSame($aceito ? 1 : 0, preg_match('/^' . DocumentoFiscal::ID_DPS_CORPO_REGEX . '$/', $corpo));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function idsDps(): array
    {
        return [
            'CNPJ numérico' => ['355030821234567800019500001000000000000007', true],
            'CPF' => ['355030810001234567890900001000000000000007', true],
            'CNPJ alfanumérico' => ['3550308212ABC34501DE3500001000000000000007', true],
            'letra com tipo 1 (CPF)' => ['3550308112ABC34501DE3500001000000000000007', false],
            'letra fora da inscrição' => ['3550308212ABC34501DE35000010000000000000A7', false],
            'curto' => ['35503082123456780001950000100000000000007', false],
        ];
    }
}
