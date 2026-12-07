<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Repositories\LogRepository;
use OpenNfse\Services\NfseService;
use OpenNfse\Services\PreviousDpsCheck;
use OpenNfse\Services\SameDpsReemission;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Reemissão de nota com recusa certa reaproveita o número da DPS. Dados fictícios.
 */
final class SameDpsReemissionTest extends TestCase
{
    private const CNPJ = '11222333000181';
    private const IBGE = '3550308';

    private const E1235 = 'Erro na emissão: [{"Codigo":"E1235","Descricao":"Falha Schema Xml",'
        . '"Complemento":"The element \'infDPS\' has invalid child element \'finNFSe\'."}]';

    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    private static function config(array $extra = []): array
    {
        return $extra + [
            'environment' => 'producao',
            'cnpj_emissor' => '11.222.333/0001-81',
            'codigo_ibge' => self::IBGE,
            'serie_dps' => '1',
        ];
    }

    private static function idDps(int $numero = 42, string $serie = '1', string $ibge = self::IBGE): string
    {
        return \Nfse\Support\IdGenerator::generateDpsId(self::CNPJ, $ibge, $serie, $numero);
    }

    private static function nota(array $extra = []): array
    {
        return $extra + [
            'id' => 7,
            'invoiceid' => 5001,
            'userid' => 3,
            'status' => 'REJEITADA',
            'id_dps' => self::idDps(),
            'chave_acesso' => null,
            'erro_api' => self::E1235,
        ];
    }

    private static function requestLog(string $idDps, string $tpAmb = '1'): string
    {
        return (string) json_encode([
            'infDps' => ['id' => $idDps, 'tipoAmbiente' => (int) $tpAmb],
            '_dpsXml' => '<?xml version="1.0"?><DPS xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.00">'
                . '<infDPS Id="' . $idDps . '"><tpAmb>' . $tpAmb . '</tpAmb><dhEmi>2026-12-07T10:00:00-03:00</dhEmi>'
                . '</infDPS></DPS>',
        ]);
    }

    /** Chama NfseService::resolveDpsNumber como a emissão faz, sem reuse_id_dps explícito. */
    private function resolveNumber(array $config, ?array $nota, string $reuse = ''): array
    {
        $service = new NfseService();
        $method = new \ReflectionMethod($service, 'resolveDpsNumber');
        $method->setAccessible(true);

        return $method->invoke($service, $config, $nota, $reuse, new LogRepository(), 'corr-1');
    }

    private function givenRequestLog(string $request): void
    {
        Capsule::$rows['mod_opennfse_logs'] = [(object) ['id' => 90, 'nota_id' => 7, 'tipo' => 'EMISSAO_REQUEST', 'request' => $request]];
    }

    private function sequenceTouched(): bool
    {
        return isset(Capsule::$inserts['mod_opennfse_sequences']) || isset(Capsule::$updates['mod_opennfse_sequences']);
    }

    public function testCertainRejectionReusesSameNumberWithoutAdvancingSequence(): void
    {
        $this->givenRequestLog(self::requestLog(self::idDps()));
        Capsule::$rows['mod_opennfse_sequences'] = [(object) ['id' => 1, 'last_number' => 42]];

        [$numero, $reuse] = $this->resolveNumber(self::config(), self::nota());

        $this->assertSame(42, $numero);
        $this->assertSame(self::idDps(), $reuse);
        $this->assertFalse($this->sequenceTouched(), 'A sequência não pode avançar ao reaproveitar.');

        $logs = Capsule::$inserts['mod_opennfse_logs'] ?? [];
        $this->assertCount(1, $logs);
        $this->assertSame(SameDpsReemission::LOG_REUSED, $logs[0]['tipo']);
        $this->assertStringContainsString(self::idDps(), (string) $logs[0]['request']);
    }

    public function testErroWithCertainRejectionAlsoReuses(): void
    {
        $nota = self::nota(['status' => 'ERRO', 'erro_api' => 'Erro na emissão: [{"Codigo":"E0312","Descricao":"x"}]']);
        $this->assertSame(self::idDps(), SameDpsReemission::idToReuse($nota, self::config(), self::requestLog(self::idDps())));
    }

    public function testCancelledNoteGetsNewNumber(): void
    {
        $this->givenRequestLog(self::requestLog(self::idDps()));
        Capsule::$rows['mod_opennfse_sequences'] = [(object) ['id' => 1, 'last_number' => 42]];

        [$numero, $reuse] = $this->resolveNumber(self::config(), self::nota(['status' => 'CANCELADA', 'chave_acesso' => 'CHAVE']));

        $this->assertSame(43, $numero);
        $this->assertSame('', $reuse);
        $this->assertSame([['last_number' => 43]], Capsule::$updates['mod_opennfse_sequences']);
        $this->assertArrayNotHasKey('mod_opennfse_logs', Capsule::$inserts);
    }

    public function testNoteWithChaveGetsNewNumber(): void
    {
        $this->assertNull(SameDpsReemission::idToReuse(
            self::nota(['chave_acesso' => 'CHAVE']),
            self::config(),
            self::requestLog(self::idDps())
        ));
    }

    public function testChangedConfigGetsNewNumber(): void
    {
        $log = self::requestLog(self::idDps());
        $nota = self::nota();

        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(['serie_dps' => '2']), $log), 'série mudou');
        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(['codigo_ibge' => '3304557']), $log), 'município mudou');
        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(['cnpj_emissor' => '11444777000161']), $log), 'emissor mudou');
        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(['environment' => 'homologacao']), $log), 'ambiente mudou');

        $this->givenRequestLog($log);
        Capsule::$rows['mod_opennfse_sequences'] = [(object) ['id' => 1, 'last_number' => 42]];
        [$numero, $reuse] = $this->resolveNumber(self::config(['serie_dps' => '2']), $nota);
        $this->assertSame(43, $numero);
        $this->assertSame('', $reuse);
    }

    public function testUnknownEnvironmentDoesNotReuse(): void
    {
        $nota = self::nota();
        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(), null), 'sem log');
        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(), self::requestLog(self::idDps(41))), 'log de outra DPS');
        $this->assertNull(SameDpsReemission::idToReuse($nota, self::config(), '{"x":1}'), 'log sem DPS');

        // Sem XML, vale o tipoAmbiente da DPS serializada.
        $semXml = (string) json_encode(['infDps' => ['id' => self::idDps(), 'tipoAmbiente' => 1]]);
        $this->assertSame(self::idDps(), SameDpsReemission::idToReuse($nota, self::config(), $semXml));
    }

    public function testIdOutsidePatternGetsNewNumber(): void
    {
        foreach (['DPS123', 'DPS_ANTIGA', '', self::idDps(0)] as $idDps) {
            $this->assertNull(
                SameDpsReemission::idToReuse(self::nota(['id_dps' => $idDps]), self::config(), self::requestLog($idDps)),
                $idDps
            );
        }
    }

    public function testUncertainRejectionKeepsCurrentFlow(): void
    {
        foreach (['', 'Erro na emissão: E999 erro não catalogado', 'Client error: 500 Internal Server Error'] as $erro) {
            $nota = self::nota(['erro_api' => $erro]);
            $this->assertNull(SameDpsReemission::candidate($nota, self::config()), $erro);
            // Recusa incerta segue para a consulta da DPS anterior, como hoje.
            $this->assertTrue(PreviousDpsCheck::needsCheck($nota));
        }

        foreach (['PROCESSANDO', 'EMITIDA', ''] as $status) {
            $this->assertNull(SameDpsReemission::candidate(self::nota(['status' => $status]), self::config()), $status);
        }
    }

    public function testExplicitReuseIsKept(): void
    {
        // Reenvio após E2404: o id vem de fora e a sequência também não avança.
        [$numero, $reuse] = $this->resolveNumber(self::config(), null, self::idDps(77));

        $this->assertSame(77, $numero);
        $this->assertSame(self::idDps(77), $reuse);
        $this->assertFalse($this->sequenceTouched());
    }
}
