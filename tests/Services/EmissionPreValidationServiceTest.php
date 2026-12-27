<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Services\EmissionPreValidationService;
use PHPUnit\Framework\TestCase;

final class EmissionPreValidationServiceTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function regimesRemovidos(): array
    {
        return ['7' => ['7'], '8' => ['8'], '10' => ['10'], '10 com espaços' => [' 10 ']];
    }

    /**
     * @dataProvider regimesRemovidos
     */
    public function testBlocksRemovedSpecialRegimeWithOwnMessage(string $regime): void
    {
        $this->expectException(NfseValidationException::class);
        $this->expectExceptionMessage(
            'Regime especial de tributação ' . trim($regime) . ' não é mais aceito pela SEFIN; ajuste em Configurações'
        );

        (new EmissionPreValidationService())->validate(['prestador_reg_esp_trib' => $regime], [], [], []);
    }

    public function testAcceptedSpecialRegimeFallsThroughToOtherChecks(): void
    {
        foreach (['0', '6', '9', ''] as $regime) {
            try {
                (new EmissionPreValidationService())->validate(['prestador_reg_esp_trib' => $regime], [], [], []);
                $this->fail('Esperava a validação preventiva geral (config vazia).');
            } catch (NfseValidationException $e) {
                $this->assertStringStartsWith('Validação preventiva falhou:', $e->getMessage(), "regime '$regime'");
                $this->assertStringNotContainsString('Regime especial', $e->getMessage());
            }
        }
    }

    private static function mensagemPreventiva(array $config): string
    {
        try {
            (new EmissionPreValidationService())->validate($config, [], [], []);
        } catch (NfseValidationException $e) {
            return $e->getMessage();
        }
        self::fail('Esperava a validação preventiva geral.');
    }

    public function testCnpjDoEmissor(): void
    {
        $numerico = self::mensagemPreventiva(['cnpj_emissor' => '12.345.678/0001-95']);
        self::assertStringNotContainsString('CNPJ do emissor inválido', $numerico);
        self::assertStringNotContainsString('alfanumérico', $numerico);

        self::assertStringContainsString('CNPJ do emissor inválido', self::mensagemPreventiva(['cnpj_emissor' => '1234567800019']));
        self::assertStringContainsString('CNPJ do emissor inválido', self::mensagemPreventiva(['cnpj_emissor' => '12345678909']));

        $alfa = self::mensagemPreventiva(['cnpj_emissor' => '12.abc.345/01de-35', 'dps_leiaute' => 'nt009']);
        self::assertStringNotContainsString('CNPJ do emissor inválido', $alfa);
        self::assertStringNotContainsString('alfanumérico', $alfa);

        self::assertStringContainsString(
            'CNPJ alfanumérico do emissor inválido (dígito verificador não confere)',
            self::mensagemPreventiva(['cnpj_emissor' => '12ABC34501DE36', 'dps_leiaute' => 'nt009'])
        );
    }

    public function testCnpjAlfanumericoDoEmissorNoLeiauteAnterior(): void
    {
        $msg = self::mensagemPreventiva(['cnpj_emissor' => '12ABC34501DE35', 'dps_leiaute' => 'pre_nt009']);
        self::assertStringContainsString('O CNPJ alfanumérico do emissor só é aceito no leiaute da NT 009', $msg);
    }

    public function testTomadorSemCaracteresAceitos(): void
    {
        $client = [
            'companyname' => '★★', 'country' => 'US',
            'address1' => '★', 'city' => '★', 'state' => '★', 'postcode' => '★',
        ];
        try {
            (new EmissionPreValidationService())->validate([], [], [], $client);
            $this->fail('Esperava a validação preventiva geral.');
        } catch (NfseValidationException $e) {
            foreach (['nome', 'logradouro', 'cidade', 'estado ou província', 'código postal'] as $campo) {
                $this->assertStringContainsString($campo . ' do tomador sem caracteres aceitos pela NFS-e', $e->getMessage());
            }
        }

        $cirilico = [
            'firstname' => 'Иван', 'lastname' => 'Петренко', 'country' => 'UA',
            'address1' => 'Крещатик 22', 'city' => 'Київ', 'state' => 'Київ', 'postcode' => '01001',
        ];
        try {
            (new EmissionPreValidationService())->validate([], [], [], $cirilico);
            $this->fail('Esperava a validação preventiva geral.');
        } catch (NfseValidationException $e) {
            $this->assertStringNotContainsString('sem caracteres aceitos', $e->getMessage());
        }
    }
}
