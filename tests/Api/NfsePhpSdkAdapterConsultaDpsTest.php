<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Api;

use Nfse\Http\Exceptions\NfseApiException;
use OpenNfse\Api\NfsePhpSdkAdapter;
use PHPUnit\Framework\TestCase;

/** Consulta da DPS com o ID em 42 números e, se recusado, com o prefixo "DPS". Dados fictícios. */
final class NfsePhpSdkAdapterConsultaDpsTest extends TestCase
{
    private const NUMEROS = '355030821234567800019500001000000000000007';

    private static function e2400(): NfseApiException
    {
        $corpo = '{"erros":[{"Codigo":"E2400","Descricao":"Identificador mal formado. O ID da DPS deve conter 42 números."}]}';

        return NfseApiException::requestError('Client error: 400 Bad Request' . "\nResposta: " . $corpo, 400, $corpo);
    }

    private static function naoEncontrada(): NfseApiException
    {
        return NfseApiException::requestError('Client error: 404 Not Found', 404, '{"erros":[{"Codigo":"E2404"}]}');
    }

    public function testFormasDoId(): void
    {
        self::assertSame([self::NUMEROS, 'DPS' . self::NUMEROS], NfsePhpSdkAdapter::formasIdDps('DPS' . self::NUMEROS));
        self::assertSame([self::NUMEROS, 'DPS' . self::NUMEROS], NfsePhpSdkAdapter::formasIdDps(self::NUMEROS));
        self::assertSame(['0'], NfsePhpSdkAdapter::formasIdDps('0'));
        self::assertSame(['DPS123'], NfsePhpSdkAdapter::formasIdDps('DPS123'));
    }

    public function testPrefixedIdIsSentAsDigitsFirst(): void
    {
        $chamadas = [];
        $resultado = NfsePhpSdkAdapter::consultarDpsPorFormas(static function (string $id) use (&$chamadas): object {
            $chamadas[] = $id;

            return (object) ['chaveAcesso' => str_repeat('1', 50)];
        }, 'DPS' . self::NUMEROS);

        self::assertSame([self::NUMEROS], $chamadas);
        self::assertTrue($resultado->found);
        self::assertSame('DPS' . self::NUMEROS, $resultado->idDps);
        self::assertSame(self::NUMEROS, $resultado->idDpsConsultado);
        self::assertSame(str_repeat('1', 50), $resultado->chaveAcesso);
    }

    public function testFormatRejectionRetriesOnceWithPrefix(): void
    {
        $chamadas = [];
        $resultado = NfsePhpSdkAdapter::consultarDpsPorFormas(static function (string $id) use (&$chamadas): object {
            $chamadas[] = $id;
            if (!str_starts_with($id, 'DPS')) {
                throw self::e2400();
            }

            return (object) ['chaveAcesso' => str_repeat('2', 50)];
        }, 'DPS' . self::NUMEROS);

        self::assertSame([self::NUMEROS, 'DPS' . self::NUMEROS], $chamadas);
        self::assertTrue($resultado->found);
        self::assertSame('DPS' . self::NUMEROS, $resultado->idDpsConsultado);
    }

    public function testBothFormsRejectedReturnsLastError(): void
    {
        $chamadas = 0;
        $resultado = NfsePhpSdkAdapter::consultarDpsPorFormas(static function () use (&$chamadas): object {
            $chamadas++;
            throw self::e2400();
        }, 'DPS' . self::NUMEROS);

        self::assertSame(2, $chamadas);
        self::assertFalse($resultado->found);
        self::assertStringContainsString('E2400', (string) $resultado->rawResponse);
    }

    public function testNotFoundRetriesOnceWithOtherForm(): void
    {
        $chamadas = 0;
        $resultado = NfsePhpSdkAdapter::consultarDpsPorFormas(static function () use (&$chamadas): object {
            $chamadas++;
            throw self::naoEncontrada();
        }, 'DPS' . self::NUMEROS);

        self::assertSame(2, $chamadas);
        self::assertFalse($resultado->found);
    }

    public function testIdOutOfFormatIsSentAsIs(): void
    {
        $chamadas = [];
        NfsePhpSdkAdapter::consultarDpsPorFormas(static function (string $id) use (&$chamadas): object {
            $chamadas[] = $id;
            throw self::e2400();
        }, '0');

        self::assertSame(['0'], $chamadas);
    }

    public function testFormatErrorDetection(): void
    {
        self::assertTrue(NfsePhpSdkAdapter::isErroFormatoIdDps('E2400 Identificador mal formado', 400));
        self::assertTrue(NfsePhpSdkAdapter::isErroFormatoIdDps('O ID da DPS deve conter 42 números.', 400));
        self::assertTrue(NfsePhpSdkAdapter::isErroFormatoIdDps('Identificador não encontrado', 404));
        self::assertFalse(NfsePhpSdkAdapter::isErroFormatoIdDps('Service Unavailable', 503));
    }

    public function testFormasDoIdComCnpjAlfanumerico(): void
    {
        // Emissor 12.ABC.345/01DE-35 (exemplo oficial da Receita), série 1, DPS 7.
        $corpo = '3550308212ABC34501DE3500001000000000000007';

        self::assertSame([$corpo, 'DPS' . $corpo], NfsePhpSdkAdapter::formasIdDps('DPS' . $corpo));
        self::assertSame([$corpo, 'DPS' . $corpo], NfsePhpSdkAdapter::formasIdDps($corpo));
        self::assertSame([$corpo, 'DPS' . $corpo], NfsePhpSdkAdapter::formasIdDps(' dps' . strtolower($corpo) . ' '));
        // Letra fora da inscrição ou com tipo 1 (CPF) não é Id de DPS.
        $tipoCpf = '3550308112ABC34501DE3500001000000000000007';
        self::assertSame([$tipoCpf], NfsePhpSdkAdapter::formasIdDps($tipoCpf));
    }
}
