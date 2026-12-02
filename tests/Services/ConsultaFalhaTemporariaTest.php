<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Api\SdkAdapterInterface;
use OpenNfse\Dto\CancelarResult;
use OpenNfse\Dto\ConsultarDpsResult;
use OpenNfse\Dto\ConsultarNfseResult;
use OpenNfse\Dto\EmitirResult;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\NotaRepository;
use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Services\NfseService;
use OpenNfse\Services\QueueErrorClassifierService;
use OpenNfse\Services\QueueService;
use OpenNfse\Services\QueueStatePolicy;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Consulta da DPS ou da NFS-e com falha temporária da SEFIN (HTTP 500/502/503/504, E999):
 * a nota fica como estava, o item segue em WAIT_STATUS e só vai para ERROR depois de 24 horas
 * de falhas seguidas. Dados fictícios.
 */
final class ConsultaFalhaTemporariaTest extends TestCase
{
    private const INVOICE_ID = 9001;
    private const ID_DPS = 'DPS355030821234567800019500001000000000000500';
    private const CHAVE = '35503082123456780001950000000000050212345678901502';

    private const GUZZLE_500 = 'Erro na requisição: Server error: `GET https://sefin.example/SefinNacional/dps/'
        . '355030821234567800019500001000000000000500` resulted in a `500 Internal Server Error` response';

    protected function setUp(): void
    {
        Capsule::reset();
        if (!function_exists('decrypt')) {
            // decrypt() do WHMCS, usada por buildSdkConfig(); o adaptador falso ignora a senha.
            eval('function decrypt($value) { return (string) $value; }');
        }
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    // ---- Classificação -------------------------------------------------------------------

    /**
     * @dataProvider temporaryProvider
     */
    public function testTemporaryLookupFailures(?string $message, ?string $raw, ?int $httpStatus, string $motivo): void
    {
        $this->assertSame(
            $motivo,
            (new QueueErrorClassifierService())->temporaryLookupFailure($message, $raw, $httpStatus)
        );
    }

    public static function temporaryProvider(): array
    {
        return [
            'código 500' => ['Erro na requisição: Server error', null, 500, 'HTTP 500'],
            'código 502' => ['Erro na requisição: Server error', null, 502, 'HTTP 502'],
            'código 503' => ['Erro na requisição: Server error', null, 503, 'HTTP 503'],
            'código 504' => ['Erro na requisição: Server error', null, 504, 'HTTP 504'],
            'texto do Guzzle com 500 (incidente)' => [self::GUZZLE_500, null, null, 'HTTP 500'],
            'texto 502 Bad Gateway' => ['Server error: resulted in a `502 Bad Gateway` response', null, null, 'HTTP 502'],
            'texto 504 Gateway Time-out' => ['504 Gateway Time-out', null, null, 'HTTP 504'],
            'E999 no corpo' => ['Erro na requisição', '{"erros":[{"Codigo":"E999","Descricao":"Erro não catalogado"}]}', null, 'E999'],
            'E999 com código 400' => ['Erro na requisição', '{"erros":[{"Codigo":"E999"}]}', 400, 'E999'],
            'timeout' => ['cURL error 28: Operation timed out', null, null, 'sem resposta da SEFIN'],
        ];
    }

    /**
     * @dataProvider conclusiveProvider
     */
    public function testConclusiveOrLocalErrorsAreNotTemporary(?string $message, ?string $raw, ?int $httpStatus): void
    {
        $this->assertNull((new QueueErrorClassifierService())->temporaryLookupFailure($message, $raw, $httpStatus));
    }

    public static function conclusiveProvider(): array
    {
        return [
            '404 pelo código' => ['Erro na requisição: Client error', null, 404],
            '404 no texto' => ['Client error: `GET .../dps/' . substr(self::ID_DPS, 3) . '` resulted in a `404 Not Found` response', null, null],
            'E2404' => ['Erro na requisição', '{"erros":[{"Codigo":"E2404","Descricao":"Não foi gerada uma NFS-e"}]}', 404],
            // IDs, chaves e CNPJs com "500"/"502" não são status HTTP.
            'ID da DPS com 500' => ['DPS ' . self::ID_DPS . ' não encontrada', null, null],
            'chave com 502' => ['Chave ' . self::CHAVE . ' inválida', null, null],
            'ID com 500 seguido de 404' => ['GET .../dps/' . self::ID_DPS . ' resulted in a `404 Not Found` response', null, null],
            'valor 500' => ['Valor do serviço 500.00 diferente do declarado', null, null],
            'número 500 solto' => ['Linha 500: campo obrigatório', null, null],
            'código fora da faixa HTTP' => ['Erro local', null, null],
            'vazio' => [null, null, null],
        ];
    }

    // ---- consultarStatus: consulta da DPS -------------------------------------------------

    /**
     * @dataProvider dpsFailureProvider
     */
    public function testDpsLookupTemporaryFailureKeepsNotaStatus(ConsultarDpsResult $resp, string $motivo): void
    {
        $this->givenNota(['status' => 'PROCESSANDO', 'erro_api' => 'SEFIN retornou erro não catalogado; a DPS será consultada novamente']);
        $service = new NfseService(null, $this->adapter($resp));

        $this->consultar($service);

        $this->assertSame($motivo, $service->consultaFalhaTemporaria());
        $this->assertNotaNeverSetTo('ERRO');
        foreach ($this->notaUpdates() as $update) {
            $this->assertArrayNotHasKey('status', $update);
            $this->assertArrayNotHasKey('erro_api', $update, 'o aviso anterior da nota não pode se perder');
        }
        $this->assertContains(NfseService::LOG_CONSULTA_FALHA_TEMPORARIA, $this->logTypes());
        $this->assertContains('CONSULTA_DPS', $this->logTypes());
    }

    public static function dpsFailureProvider(): array
    {
        $resp = static fn (string $msg, ?string $raw, ?int $code): ConsultarDpsResult => new ConsultarDpsResult(
            found: false,
            idDps: self::ID_DPS,
            errorMessage: $msg,
            rawResponse: $raw,
            httpStatus: $code
        );

        return [
            '500 (incidente)' => [$resp(self::GUZZLE_500, null, 500), 'HTTP 500'],
            '502' => [$resp('Erro na requisição: Server error', null, 502), 'HTTP 502'],
            '504' => [$resp('Erro na requisição: Server error', null, 504), 'HTTP 504'],
            'E999' => [$resp('Erro na requisição', '{"erros":[{"Codigo":"E999"}]}', null), 'E999'],
        ];
    }

    public function testDpsLookupTemporaryFailureTurnsOldErroBackToProcessando(): void
    {
        $this->givenNota(['status' => 'ERRO', 'erro_api' => self::GUZZLE_500]);
        $service = new NfseService(null, $this->adapter(new ConsultarDpsResult(
            found: false,
            idDps: self::ID_DPS,
            errorMessage: self::GUZZLE_500,
            httpStatus: 500
        )));

        $this->consultar($service);

        $this->assertSame('HTTP 500', $service->consultaFalhaTemporaria());
        $this->assertNotaNeverSetTo('ERRO');
        $updates = $this->notaUpdates();
        $this->assertSame('PROCESSANDO', $updates[0]['status'] ?? null);
        $this->assertNull($updates[0]['erro_api']);
    }

    public function testDpsLookupE2404WithoutReemissionsLeftStillMarksErro(): void
    {
        $this->givenNota(['status' => 'PROCESSANDO', 'e2404_reemit_attempts' => 2]);
        $erro = 'Erro na requisição: {"erros":[{"Codigo":"E2404","Descricao":"Não foi gerada uma NFS-e com o identificador de DPS informado."}]}';
        $service = new NfseService(null, $this->adapter(new ConsultarDpsResult(
            found: false,
            idDps: self::ID_DPS,
            errorMessage: $erro,
            httpStatus: 404
        )));

        $this->consultar($service);

        $this->assertNull($service->consultaFalhaTemporaria());
        $this->assertSame('ERRO', $this->notaUpdates()[0]['status'] ?? null);
        $this->assertNotContains(NfseService::LOG_CONSULTA_FALHA_TEMPORARIA, $this->logTypes());
    }

    // ---- consultarStatus: consulta da NFS-e pela chave ------------------------------------

    /**
     * @dataProvider nfseFailureProvider
     */
    public function testChaveLookupTemporaryFailureKeepsNotaStatus(ConsultarNfseResult $resp, string $motivo): void
    {
        $this->givenNota(['status' => 'PROCESSANDO', 'chave_acesso' => self::CHAVE]);
        $service = new NfseService(null, $this->adapter(null, $resp));

        $this->consultar($service);

        $this->assertSame($motivo, $service->consultaFalhaTemporaria());
        $this->assertNotaNeverSetTo('ERRO');
        foreach ($this->notaUpdates() as $update) {
            $this->assertArrayNotHasKey('status', $update);
        }
        $this->assertContains('CONSULTA_NFSE', $this->logTypes());
        $this->assertContains(NfseService::LOG_CONSULTA_FALHA_TEMPORARIA, $this->logTypes());
    }

    public static function nfseFailureProvider(): array
    {
        $resp = static fn (string $msg, ?string $raw, ?int $code): ConsultarNfseResult => new ConsultarNfseResult(
            found: false,
            chaveAcesso: self::CHAVE,
            errorMessage: $msg,
            rawResponse: $raw,
            httpStatus: $code,
            apiError: true
        );

        return [
            '500' => [$resp('Erro na requisição: Server error', null, 500), 'HTTP 500'],
            '502' => [$resp('Erro na requisição: Server error', null, 502), 'HTTP 502'],
            '504' => [$resp('Erro na requisição: Server error', null, 504), 'HTTP 504'],
            'E999' => [$resp('Erro na requisição', '{"erros":[{"Codigo":"E999"}]}', null), 'E999'],
        ];
    }

    public function testChaveLookupTemporaryFailureNeverDowngradesEmitida(): void
    {
        $this->givenNota(['status' => 'EMITIDA', 'chave_acesso' => self::CHAVE]);
        $service = new NfseService(null, $this->adapter(null, new ConsultarNfseResult(
            found: false,
            chaveAcesso: self::CHAVE,
            errorMessage: 'Erro na requisição: Server error',
            httpStatus: 500,
            apiError: true
        )));

        $this->consultar($service);

        $this->assertSame('HTTP 500', $service->consultaFalhaTemporaria());
        foreach ($this->notaUpdates() as $update) {
            $this->assertArrayNotHasKey('status', $update);
        }
    }

    public function testChaveLookup404FromSefinLeavesNotaAsBefore(): void
    {
        // Antes, a SDK escondia os erros da consulta por chave; um 404 continua sem mudar a nota.
        $this->givenNota(['status' => 'PROCESSANDO', 'chave_acesso' => self::CHAVE]);
        $service = new NfseService(null, $this->adapter(null, new ConsultarNfseResult(
            found: false,
            chaveAcesso: self::CHAVE,
            errorMessage: 'Erro na requisição: Client error: resulted in a `404 Not Found` response',
            httpStatus: 404,
            apiError: true
        )));

        $this->consultar($service);

        $this->assertNull($service->consultaFalhaTemporaria());
        $this->assertSame([], $this->notaUpdates());
        $this->assertNotContains(NfseService::LOG_CONSULTA_FALHA_TEMPORARIA, $this->logTypes());
    }

    // ---- Fila: WAIT_STATUS e limite de 24 horas -------------------------------------------

    public function testFirstTemporaryFailureKeepsItemWaitingAndStartsTheClock(): void
    {
        $now = mktime(10, 0, 0, 12, 2, 2026);

        $this->handleQueueFailure(['id' => 7, 'invoiceid' => self::INVOICE_ID, 'last_error' => null], 'HTTP 500', 480, $now);

        $update = $this->queueUpdates()[0];
        $this->assertSame('WAIT_STATUS', $update['status']);
        $this->assertSame('status_checks + 1', $update['status_checks'], 'a espera crescente continua');
        $this->assertStringContainsString('HTTP 500', (string) $update['last_error']);
        $this->assertSame($now, QueueStatePolicy::lookupFailureSince((string) $update['last_error']));
    }

    public function testConsecutiveFailuresKeepTheOriginalStart(): void
    {
        $start = mktime(10, 0, 0, 12, 1, 2026);
        $now = $start + 23 * 3600;

        $this->handleQueueFailure([
            'id' => 7,
            'invoiceid' => self::INVOICE_ID,
            'last_error' => QueueStatePolicy::lookupFailureMessage('HTTP 502', $start),
        ], 'HTTP 500', 3600, $now);

        $update = $this->queueUpdates()[0];
        $this->assertSame('WAIT_STATUS', $update['status']);
        $this->assertSame($start, QueueStatePolicy::lookupFailureSince((string) $update['last_error']));
    }

    public function testAfter24HoursOfFailuresTheItemGoesToError(): void
    {
        $start = mktime(10, 0, 0, 12, 1, 2026);
        $now = $start + 24 * 3600;

        $this->handleQueueFailure([
            'id' => 7,
            'invoiceid' => self::INVOICE_ID,
            'last_error' => QueueStatePolicy::lookupFailureMessage('HTTP 500', $start),
        ], 'HTTP 500', 3600, $now);

        $update = $this->queueUpdates()[0];
        $this->assertSame('ERROR', $update['status']);
        $this->assertStringStartsWith(
            'A SEFIN não respondeu à consulta da nota nas últimas 24 horas. Clique em Consultar status para tentar de novo.',
            (string) $update['last_error']
        );
        $this->assertStringContainsString('HTTP 500', (string) $update['last_error']);
        $this->assertArrayNotHasKey('mod_opennfse_notas', Capsule::$updates, 'a nota não é marcada como rejeitada');
        $this->assertContains('QUEUE_ERROR', $this->logTypes());
    }

    public function testOtherLastErrorDoesNotCountAsPreviousFailure(): void
    {
        $now = mktime(10, 0, 0, 12, 2, 2026);

        $this->handleQueueFailure([
            'id' => 7,
            'invoiceid' => self::INVOICE_ID,
            'last_error' => 'Item recuperado de RUNNING em 01/01/2026 10:00:00',
        ], 'E999', 120, $now);

        $update = $this->queueUpdates()[0];
        $this->assertSame('WAIT_STATUS', $update['status']);
        $this->assertSame($now, QueueStatePolicy::lookupFailureSince((string) $update['last_error']));
    }

    // ---- Apoio ----------------------------------------------------------------------------

    private function givenNota(array $fields): void
    {
        Capsule::$rows['mod_opennfse_notas'] = [(object) array_merge([
            'id' => 55,
            'invoiceid' => self::INVOICE_ID,
            'userid' => 3,
            'status' => 'PROCESSANDO',
            'id_dps' => self::ID_DPS,
            'chave_acesso' => null,
            'erro_api' => null,
            'e2404_reemit_attempts' => 0,
        ], $fields)];
    }

    private function consultar(NfseService $service): void
    {
        $nota = (array) Capsule::$rows['mod_opennfse_notas'][0];
        // consultarStatus() também zera o motivo e roda as migrações; aqui vai direto à consulta.
        $method = new \ReflectionMethod($service, 'consultarStatusSemEmail');
        $method->invoke(
            $service,
            self::INVOICE_ID,
            'corr-teste',
            [
                'certificate_password_enc' => 'senha-ficticia',
                'certificate_path' => '/caminho/ficticio.pfx',
                'environment' => 'homologacao',
                'codigo_ibge' => '3550308',
            ],
            new NotaRepository(),
            new LogRepository(),
            $nota
        );
    }

    private function handleQueueFailure(array $job, string $motivo, int $nextInterval, int $now): void
    {
        $service = new QueueService();
        $method = new \ReflectionMethod($service, 'handleTemporaryLookupFailure');
        $method->invoke($service, new QueueRepository(), new LogRepository(), $job, $motivo, $nextInterval, 'corr-teste', $now);
    }

    /** @return array<int, array> */
    private function notaUpdates(): array
    {
        return array_merge(
            Capsule::$updates['mod_opennfse_notas'] ?? [],
            Capsule::$inserts['mod_opennfse_notas'] ?? []
        );
    }

    /** @return array<int, array> */
    private function queueUpdates(): array
    {
        return Capsule::$updates['mod_opennfse_queue'] ?? [];
    }

    /** @return string[] */
    private function logTypes(): array
    {
        return array_map(static fn (array $row): string => (string) $row['tipo'], Capsule::$inserts['mod_opennfse_logs'] ?? []);
    }

    private function assertNotaNeverSetTo(string $status): void
    {
        foreach ($this->notaUpdates() as $update) {
            $this->assertNotSame($status, $update['status'] ?? null);
        }
    }

    private function adapter(?ConsultarDpsResult $dps, ?ConsultarNfseResult $nfse = null): SdkAdapterInterface
    {
        return new class ($dps, $nfse) implements SdkAdapterInterface {
            public function __construct(private ?ConsultarDpsResult $dps, private ?ConsultarNfseResult $nfse)
            {
            }

            public function emitir(array $sdkConfig, object $dpsData, ?string $schemaDps = null): EmitirResult
            {
                throw new \LogicException('a consulta não pode emitir');
            }

            public function consultarNfse(array $sdkConfig, string $chaveAcesso): ConsultarNfseResult
            {
                return $this->nfse ?? throw new \LogicException('consulta por chave inesperada');
            }

            public function consultarDps(array $sdkConfig, string $idDps): ConsultarDpsResult
            {
                return $this->dps ?? throw new \LogicException('consulta da DPS inesperada');
            }

            public function cancelarNfse(array $sdkConfig, object $eventoData): CancelarResult
            {
                return new CancelarResult(success: false);
            }

            public function baixarDfe(array $sdkConfig, int $nsu, ?string $cnpjConsulta = null, bool $lote = true): array
            {
                return [];
            }
        };
    }
}
