<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Dto\EmitirResult;
use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Services\DpsLayoutAutoRetry;
use OpenNfse\Services\DpsLayoutService;
use OpenNfse\Services\PreviousDpsCheck;
use OpenNfse\Services\QueueErrorClassifierService;
use OpenNfse\Views\Dashboard\DashboardHealth;
use PHPUnit\Framework\TestCase;

/**
 * Modo Automático: E1235 de leiaute faz o addon aprender o leiaute da SEFIN e reenviar a
 * mesma DPS uma vez no outro leiaute. Dados fictícios.
 */
final class DpsLayoutAutoRetryTest extends TestCase
{
    private const CNPJ = '11222333000181';
    private const ID_DPS = 'DPS355030811222333000181000010000000000000042';

    /** A SEFIN de produção, ainda no leiaute anterior, recebendo a DPS da NT 009. */
    private const E1235_ESPERA_PRE_NT009 = 'Erro na emissão: [{"Codigo":"E1235","Descricao":"Falha Schema Xml",'
        . '"Complemento":"The element \'infDPS\' has invalid child element \'finNFSe\'."}]';

    /** A SEFIN já na NT 009 recebendo a DPS do leiaute anterior. */
    private const E1235_ESPERA_NT009 = 'Erro na emissão: [{"Codigo":"E1235","Descricao":"Falha Schema Xml",'
        . '"Complemento":"The element \'infDPS\' has invalid child element \'cLocEmi\'. '
        . 'List of possible elements expected: \'cMotivoEmisTI, finNFSe\'."}]';

    /** Produção restrita desde 08/12/2026: recusa a versao 1.00/1.01 da DPS. */
    private const E1235_TVERNFSE = 'Erro na emissão: [{"Codigo":"E1235","Descricao":"Falha Schema Xml",'
        . '"Complemento":"The \'versao\' attribute is invalid - The value \'1.01\' is invalid according to its '
        . 'datatype \'TVerNFSe\' - The Pattern constraint failed."}]';

    /** E1235 de valor: não é problema de leiaute. */
    private const E1235_VALOR = 'Erro na emissão: [{"Codigo":"E1235","Descricao":"Falha Schema Xml",'
        . '"Complemento":"The \'http://www.sped.fazenda.gov.br/nfse:cLocEmi\' element is invalid - '
        . 'The value \'355030\' is invalid according to its datatype \'TSCodMunIBGE\' - The Pattern constraint failed."}]';

    /** @var array<int, array{layout: string, retry: bool, id: string}> */
    private array $sends = [];

    /** @var array<int, string> */
    private array $saved = [];

    /** @var array<int, array{0: string, 1: array}> */
    private array $logs = [];

    private static function at(string $dateTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable(str_replace(' ', 'T', $dateTime) . '-03:00');
    }

    private static function config(array $extra = []): array
    {
        return $extra + [
            'environment' => 'producao',
            'dps_leiaute' => DpsLayoutService::MODE_AUTO,
            'cnpj_emissor' => self::CNPJ,
        ];
    }

    /** DPS fictícia no leiaute pedido, como o DpsBuilderService a montaria. */
    private static function dps(string $layout): object
    {
        $infDps = new \stdClass();
        $infDps->id = self::ID_DPS;
        $nt009 = DpsLayoutService::usaEstruturaNt009($layout);
        $infDps->finalidadeNfse = $nt009 ? '0' : null;
        $infDps->indicadorDestinatario = $nt009 ? 0 : null;
        $dps = new \stdClass();
        $dps->versao = (new DpsLayoutService())->versaoDps($layout);
        $dps->infDps = $infDps;

        return $dps;
    }

    private static function ok(): EmitirResult
    {
        return new EmitirResult(success: true, idDps: self::ID_DPS, chaveAcesso: 'CHAVE', nfseXml: '<NFSe/>');
    }

    private static function rejected(string $message): EmitirResult
    {
        return new EmitirResult(success: false, errorType: 'api', errorMessage: $message, httpStatus: 400);
    }

    /**
     * @param array<int, EmitirResult> $responses respostas da SEFIN, na ordem dos envios
     */
    private function emit(array $config, array $responses, ?\Throwable $retryError = null): array
    {
        $now = self::at('2026-12-07 00:05:00');

        return DpsLayoutAutoRetry::send(
            $config,
            function (array $sendConfig, bool $isRetry) use (&$responses, $now, $retryError): array {
                if ($isRetry && $retryError !== null) {
                    throw $retryError;
                }
                $layout = (new DpsLayoutService())->effectiveLayout($sendConfig, $now);
                $this->sends[] = ['layout' => $layout, 'retry' => $isRetry, 'id' => self::ID_DPS];
                $result = array_shift($responses);
                $this->assertNotNull($result, 'Envio a mais: o reenvio entrou em laço.');

                return ['dps' => self::dps($layout), 'result' => $result];
            },
            function (string $column): void {
                $this->saved[] = $column;
            },
            function (string $tipo, array $data): void {
                $this->logs[] = [$tipo, $data];
            },
            $now
        );
    }

    public function testAutoLearnsAndResendsSameDpsWithOtherLayout(): void
    {
        $out = $this->emit(self::config(), [self::rejected(self::E1235_ESPERA_PRE_NT009), self::ok()]);

        $this->assertTrue($out['result']->success);
        $this->assertTrue($out['retried']);
        $this->assertSame(DpsLayoutService::LAYOUT_NT009, $out['firstLayout']);
        $this->assertSame(
            [
                ['layout' => DpsLayoutService::LAYOUT_NT009, 'retry' => false, 'id' => self::ID_DPS],
                ['layout' => DpsLayoutService::LAYOUT_PRE_NT009, 'retry' => true, 'id' => self::ID_DPS],
            ],
            $this->sends
        );

        $this->assertCount(1, $this->saved);
        $learned = self::config([DpsLayoutService::CONFIG_DETECTED => $this->saved[0]]);
        $this->assertSame(
            DpsLayoutService::LAYOUT_PRE_NT009,
            (new DpsLayoutService())->effectiveLayout($learned, self::at('2026-12-08 10:00:00'))
        );
        $this->assertSame(DpsLayoutAutoRetry::LOG_DETECTED, $this->logs[0][0]);
        $this->assertSame(DpsLayoutService::LAYOUT_PRE_NT009, $this->logs[0][1]['leiaute_detectado']);
    }

    public function testSecondFailureKeepsRejectionWithoutLoop(): void
    {
        $out = $this->emit(self::config(), [
            self::rejected(self::E1235_ESPERA_PRE_NT009),
            self::rejected(self::E1235_ESPERA_NT009),
        ]);

        $this->assertFalse($out['result']->success);
        $this->assertTrue($out['retried']);
        $this->assertCount(2, $this->sends);
        $this->assertCount(1, $this->saved, 'Só o primeiro E1235 ensina o leiaute.');

        $prefix = DpsLayoutAutoRetry::retryFailedPrefix($out['firstLayout']);
        $this->assertStringContainsString('NT 009 (E1235)', $prefix);
        $this->assertStringContainsString('leiaute Pré-NT 009 também falhou', $prefix);
    }

    public function testForcedModeNeverFlips(): void
    {
        foreach ([DpsLayoutService::MODE_NT009, DpsLayoutService::MODE_PRE_NT009] as $mode) {
            $this->sends = [];
            $error = $mode === DpsLayoutService::MODE_NT009 ? self::E1235_ESPERA_PRE_NT009 : self::E1235_ESPERA_NT009;
            $out = $this->emit(self::config(['dps_leiaute' => $mode]), [self::rejected($error)]);

            $this->assertFalse($out['result']->success);
            $this->assertFalse($out['retried']);
            $this->assertCount(1, $this->sends);
        }
        $this->assertSame([], $this->saved);
        $this->assertSame([], $this->logs);
    }

    public function testValueE1235DoesNotFlip(): void
    {
        $out = $this->emit(self::config(), [self::rejected(self::E1235_VALOR)]);

        $this->assertFalse($out['retried']);
        $this->assertCount(1, $this->sends);
        $this->assertSame([], $this->saved);
    }

    public function testOtherRejectionsAndSuccessDoNotFlip(): void
    {
        $out = $this->emit(self::config(), [self::ok()]);
        $this->assertTrue($out['result']->success);
        $this->assertFalse($out['retried']);

        $out = $this->emit(self::config(), [self::rejected('Erro na emissão: [{"Codigo":"E0160","Descricao":"x"}]')]);
        $this->assertFalse($out['retried']);
        $this->assertCount(2, $this->sends);
        $this->assertSame([], $this->saved);
    }

    public function testFlipsBackWhenSefinRejectsTheLearnedLayout(): void
    {
        // Homologação aceita só a NT 009: um Pré-NT 009 "aprendido" é recusado e volta sozinho
        // para a NT 009 da homologação, que é a v1.02.
        $config = self::config(['environment' => 'homologacao']);
        $config[DpsLayoutService::CONFIG_DETECTED] = DpsLayoutService::detectedColumnWith(
            $config,
            DpsLayoutService::LAYOUT_PRE_NT009,
            DpsLayoutService::LAYOUT_NT009,
            self::at('2026-12-07 00:01:00')
        );

        $out = $this->emit($config, [self::rejected(self::E1235_ESPERA_NT009), self::ok()]);

        $this->assertTrue($out['result']->success);
        $this->assertSame(DpsLayoutService::LAYOUT_PRE_NT009, $this->sends[0]['layout']);
        $this->assertSame(DpsLayoutService::LAYOUT_NT009_V102, $this->sends[1]['layout']);

        $entry = DpsLayoutService::detectedEntry(self::config([
            'environment' => 'homologacao',
            DpsLayoutService::CONFIG_DETECTED => $this->saved[0],
        ]));
        $this->assertSame(DpsLayoutService::LAYOUT_NT009_V102, $entry['leiaute']);
        $this->assertSame(DpsLayoutService::LAYOUT_PRE_NT009, $entry['recusado']);
    }

    public function testHomologationLearnsV102FromTVerNFSeRejection(): void
    {
        // Um NT 009 (1.01) aprendido antes de 08/12 passa a ser recusado pela versao.
        $config = self::config(['environment' => 'homologacao']);
        $config[DpsLayoutService::CONFIG_DETECTED] = DpsLayoutService::detectedColumnWith(
            $config,
            DpsLayoutService::LAYOUT_NT009,
            DpsLayoutService::LAYOUT_PRE_NT009,
            self::at('2026-11-30 10:00:00')
        );

        $out = $this->emit($config, [self::rejected(self::E1235_TVERNFSE), self::ok()]);

        $this->assertTrue($out['result']->success);
        $this->assertTrue($out['retried']);
        $this->assertSame(
            [DpsLayoutService::LAYOUT_NT009, DpsLayoutService::LAYOUT_NT009_V102],
            array_column($this->sends, 'layout')
        );
        $entry = DpsLayoutService::detectedEntry(['environment' => 'homologacao', DpsLayoutService::CONFIG_DETECTED => $this->saved[0]] + $config);
        $this->assertSame(DpsLayoutService::LAYOUT_NT009_V102, $entry['leiaute']);
        $this->assertSame(DpsLayoutService::LAYOUT_NT009, $entry['recusado']);
        $this->assertStringContainsString(
            'leiaute NT 009 v1.02 também falhou',
            DpsLayoutAutoRetry::retryFailedPrefix($out['firstLayout'], DpsLayoutService::LAYOUT_NT009_V102)
        );
    }

    public function testProductionDoesNotLearnV102FromTVerNFSeRejection(): void
    {
        $out = $this->emit(self::config(), [self::rejected(self::E1235_TVERNFSE)]);

        $this->assertFalse($out['retried']);
        $this->assertCount(1, $this->sends);
        $this->assertSame([], $this->saved);
    }

    public function testV102RejectedByVersionFallsBackToNt009(): void
    {
        $config = self::config(['environment' => 'homologacao']);
        $out = $this->emit($config, [self::rejected(self::E1235_TVERNFSE), self::ok()]);

        $this->assertSame(
            [DpsLayoutService::LAYOUT_NT009_V102, DpsLayoutService::LAYOUT_NT009],
            array_column($this->sends, 'layout')
        );
        $this->assertTrue($out['result']->success);
    }

    public function testForcedV102NeverFlips(): void
    {
        $out = $this->emit(
            self::config(['environment' => 'homologacao', 'dps_leiaute' => DpsLayoutService::MODE_NT009_V102]),
            [self::rejected(self::E1235_TVERNFSE)]
        );

        $this->assertFalse($out['retried']);
        $this->assertSame([DpsLayoutService::LAYOUT_NT009_V102], array_column($this->sends, 'layout'));
        $this->assertSame([], $this->saved);
    }

    public function testRetryThatCannotBeBuiltKeepsFirstRejection(): void
    {
        $out = $this->emit(
            self::config(),
            [self::rejected(self::E1235_ESPERA_PRE_NT009)],
            new NfseValidationException('CNPJ alfanumérico só no leiaute NT 009.')
        );

        $this->assertFalse($out['result']->success);
        $this->assertFalse($out['retried']);
        $this->assertCount(1, $this->saved);
        $this->assertSame(DpsLayoutAutoRetry::LOG_RETRY_SKIPPED, $this->logs[1][0]);
    }

    public function testSaveFailureStillResends(): void
    {
        $responses = [self::rejected(self::E1235_ESPERA_PRE_NT009), self::ok()];
        $out = DpsLayoutAutoRetry::send(
            self::config(),
            function (array $sendConfig, bool $isRetry) use (&$responses): array {
                $layout = (new DpsLayoutService())->effectiveLayout($sendConfig, self::at('2026-12-07 00:05:00'));

                return ['dps' => self::dps($layout), 'result' => array_shift($responses)];
            },
            static function (string $column): void {
                throw new \RuntimeException('banco indisponível');
            },
            function (string $tipo, array $data): void {
                $this->logs[] = [$tipo, $data];
            }
        );

        $this->assertTrue($out['result']->success);
        $this->assertFalse($this->logs[0][1]['gravado']);
    }

    public function testEffectiveLayoutUsesLearnedLayoutOnlyInAutoForSameEnvironmentAndIssuer(): void
    {
        $service = new DpsLayoutService();
        $depoisDaVirada = self::at('2026-12-10 12:00:00');
        $config = self::config();
        $config[DpsLayoutService::CONFIG_DETECTED] = DpsLayoutService::detectedColumnWith(
            $config,
            DpsLayoutService::LAYOUT_PRE_NT009,
            DpsLayoutService::LAYOUT_NT009,
            self::at('2026-12-07 00:05:00')
        );

        $this->assertSame(DpsLayoutService::LAYOUT_PRE_NT009, $service->effectiveLayout($config, $depoisDaVirada));

        // Forçado: o aprendido não vale.
        $this->assertSame(
            DpsLayoutService::LAYOUT_NT009,
            $service->effectiveLayout(['dps_leiaute' => DpsLayoutService::MODE_NT009] + $config, $depoisDaVirada)
        );
        // Outro ambiente ou outro emissor: segue a regra por data/ambiente.
        $this->assertSame(
            DpsLayoutService::LAYOUT_NT009_V102,
            $service->effectiveLayout(['environment' => 'homologacao'] + $config, $depoisDaVirada)
        );
        $this->assertSame(
            DpsLayoutService::LAYOUT_NT009,
            $service->effectiveLayout(['cnpj_emissor' => '11.444.777/0001-61'] + $config, $depoisDaVirada)
        );
        // JSON inválido ou leiaute desconhecido são ignorados.
        $this->assertSame(
            DpsLayoutService::LAYOUT_NT009,
            $service->effectiveLayout([DpsLayoutService::CONFIG_DETECTED => '{x'] + $config, $depoisDaVirada)
        );
        $this->assertSame(
            DpsLayoutService::LAYOUT_NT009,
            $service->effectiveLayout(
                [DpsLayoutService::CONFIG_DETECTED => '{"producao|' . self::CNPJ . '":{"leiaute":"v9"}}'] + $config,
                $depoisDaVirada
            )
        );
    }

    public function testLearningKeepsOtherEnvironments(): void
    {
        $homolog = self::config(['environment' => 'homologacao']);
        $column = DpsLayoutService::detectedColumnWith($homolog, DpsLayoutService::LAYOUT_NT009, DpsLayoutService::LAYOUT_PRE_NT009, self::at('2026-12-01 10:00:00'));
        $prod = self::config([DpsLayoutService::CONFIG_DETECTED => $column]);
        $column = DpsLayoutService::detectedColumnWith($prod, DpsLayoutService::LAYOUT_PRE_NT009, DpsLayoutService::LAYOUT_NT009, self::at('2026-12-07 00:05:00'));

        $this->assertSame(DpsLayoutService::LAYOUT_NT009, DpsLayoutService::detectedEntry(['environment' => 'homologacao', DpsLayoutService::CONFIG_DETECTED => $column] + $prod)['leiaute']);
        $this->assertSame(DpsLayoutService::LAYOUT_PRE_NT009, DpsLayoutService::detectedEntry([DpsLayoutService::CONFIG_DETECTED => $column] + $prod)['leiaute']);
    }

    public function testNoticeAndScreenTextInBrasiliaTime(): void
    {
        $config = self::config();
        $config[DpsLayoutService::CONFIG_DETECTED] = DpsLayoutService::detectedColumnWith(
            $config,
            DpsLayoutService::LAYOUT_PRE_NT009,
            DpsLayoutService::LAYOUT_NT009,
            new \DateTimeImmutable('2026-12-07T03:05:00+00:00')
        );

        $this->assertSame(
            'Leiaute detectado automaticamente: Pré-NT 009 (SEFIN recusou o NT 009 em 07/12 00:05)',
            DpsLayoutService::detectedNotice($config)
        );
        $this->assertStringContainsString(
            'automático: detectado em 07/12/2026 00:05, a SEFIN recusou o NT 009',
            (new DpsLayoutService())->describe($config, self::at('2026-12-07 10:00:00'))
        );
        $this->assertNull(DpsLayoutService::detectedNotice(['dps_leiaute' => DpsLayoutService::MODE_PRE_NT009] + $config));
        $this->assertNull(DpsLayoutService::detectedNotice(self::config()));
    }

    public function testDashboardShowsDetectionForAWeek(): void
    {
        $config = self::config();
        $config[DpsLayoutService::CONFIG_DETECTED] = DpsLayoutService::detectedColumnWith(
            $config,
            DpsLayoutService::LAYOUT_PRE_NT009,
            DpsLayoutService::LAYOUT_NT009,
            self::at('2026-12-07 00:05:00')
        );

        $item = DashboardHealth::detectedLayoutItem($config, 'url', self::at('2026-12-08 09:00:00')->getTimestamp());
        $this->assertNotNull($item);
        $this->assertSame('ok', $item['tone']);
        $this->assertStringContainsString('Pré-NT 009', $item['title']);
        $this->assertStringContainsString('07/12 00:05', $item['text']);

        $this->assertNull(DashboardHealth::detectedLayoutItem($config, 'url', self::at('2026-12-20 09:00:00')->getTimestamp()));
        $this->assertNull(DashboardHealth::detectedLayoutItem(self::config(), 'url', self::at('2026-12-08 09:00:00')->getTimestamp()));
    }

    public function testLayoutRejectionIsDefinitiveAndDoesNotTriggerPreviousDpsCheck(): void
    {
        $hint = (string) DpsLayoutService::layoutRejectionHint(self::E1235_ESPERA_NT009, DpsLayoutService::LAYOUT_PRE_NT009);
        $erroApi = DpsLayoutAutoRetry::retryFailedPrefix(DpsLayoutService::LAYOUT_NT009) . ' ' . $hint
            . ' Detalhe: ' . self::E1235_ESPERA_NT009;

        // E1235 não está entre as rejeições temporárias da fila.
        $classifier = new QueueErrorClassifierService();
        $this->assertFalse($classifier->isTemporarySefinRejection($erroApi));
        $this->assertFalse($classifier->isTransientApiOutage($erroApi));

        // Rejeição de schema: a DPS não virou NFS-e, então o id pode ser reenviado e a próxima
        // emissão não precisa consultar a DPS anterior.
        $this->assertFalse(PreviousDpsCheck::needsCheck(['status' => 'REJEITADA', 'id_dps' => self::ID_DPS, 'erro_api' => $erroApi]));
    }

    public function testMigrationAddsDetectedColumn(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/058_alter_config_dps_leiaute_detectado.sql');
        $this->assertStringContainsString('ALTER TABLE mod_opennfse_config ADD COLUMN ' . DpsLayoutService::CONFIG_DETECTED, $sql);
    }
}
