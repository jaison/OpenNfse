<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Services\InvoiceQueueStatusView;
use OpenNfse\Services\PreviousDpsCheck;
use OpenNfse\Services\QueueErrorClassifierService;
use OpenNfse\Services\QueueService;
use OpenNfse\Services\QueueStatePolicy;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Rejeição temporária da SEFIN (E0160): a fila tenta de novo com espera crescente e só depois
 * deixa o item em ERROR.
 */
final class TemporarySefinRejectionRetryTest extends TestCase
{
    // Dados fictícios.
    private const ID_DPS = 'DPS355030810000000000019000010000000000000042';

    private const E0160_EMISSAO = 'Erro na emissão: [{"Codigo":"E0160","Descricao":"A situação no Simples Nacional'
        . ' informada não está de acordo com o cadastro"}]';

    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    /**
     * @dataProvider temporaryRejectionProvider
     */
    public function testE0160IsTemporary(string $erroApi): void
    {
        $classifier = new QueueErrorClassifierService();

        $this->assertTrue($classifier->isTemporarySefinRejection($erroApi));
        $this->assertSame('E0160', $classifier->temporarySefinRejectionCode($erroApi));
    }

    public static function temporaryRejectionProvider(): array
    {
        return [
            'mensagem da emissão' => [self::E0160_EMISSAO],
            'corpo da resposta HTTP' => [
                "Client error: 400 Bad Request\nResposta: {\"idDPS\":\"" . self::ID_DPS
                    . '","erros":[{"Codigo":"E0160","Descricao":"Simples Nacional"}]}',
            ],
            'chave em minúsculas' => ['Erro na emissão: [{"mensagem":null,"codigo":"E0160","descricao":"x"}]'],
            'código solto sem JSON' => ['Rejeitada pela SEFIN: E0160 - situação no Simples Nacional divergente'],
        ];
    }

    /**
     * @dataProvider finalRejectionProvider
     */
    public function testOtherRejectionsAreNotTemporary(?string $erroApi): void
    {
        $classifier = new QueueErrorClassifierService();

        $this->assertFalse($classifier->isTemporarySefinRejection($erroApi));
        $this->assertNull($classifier->temporarySefinRejectionCode($erroApi));
    }

    public static function finalRejectionProvider(): array
    {
        return [
            'E0008' => ['Erro na emissão: [{"Codigo":"E0008","Descricao":"Data de competência inválida"}]'],
            'E1235' => ['Erro na emissão: [{"Codigo":"E1235","Descricao":"Falha Schema Xml"}]'],
            'E0160 junto com outro código' => [
                'Erro na emissão: [{"Codigo":"E0160","Descricao":"x"},{"Codigo":"E1235","Descricao":"y"}]',
            ],
            'código parecido' => ['Erro na emissão: [{"Codigo":"E01600","Descricao":"x"}]'],
            'só o texto, sem código' => ['A situação no Simples Nacional informada não está de acordo com o cadastro'],
            'vazio' => [''],
            'nulo' => [null],
        ];
    }

    public function testCodesComeFromStructuredErrorsFirst(): void
    {
        $erroApi = 'Detalhe E9999 no texto. Resposta: {"erros":[{"Codigo":"E0160"},{"Codigo":"E0160"}]}';

        $this->assertSame(['E0160'], QueueErrorClassifierService::sefinErrorCodes($erroApi));
    }

    public function testRetryDelaysIncreaseAndCoverAtLeastOneHour(): void
    {
        $delays = [];
        for ($tentativas = 0; ($delay = QueueStatePolicy::temporaryRejectionRetryDelay($tentativas)) !== null; $tentativas++) {
            $delays[] = $delay;
        }

        $this->assertSame([300, 600, 1200, 1800], $delays);
        $this->assertGreaterThanOrEqual(3600, array_sum($delays));
        for ($i = 1; $i < count($delays); $i++) {
            $this->assertGreaterThan($delays[$i - 1], $delays[$i]);
        }
        $this->assertLessThanOrEqual(QueueStatePolicy::MAX_TENTATIVAS, count($delays));
    }

    public function testNoRetryAfterTheScheduleOrTheGeneralLimit(): void
    {
        $this->assertNull(QueueStatePolicy::temporaryRejectionRetryDelay(4));
        $this->assertNull(QueueStatePolicy::temporaryRejectionRetryDelay(QueueStatePolicy::MAX_TENTATIVAS));
        $this->assertNull(QueueStatePolicy::temporaryRejectionRetryDelay(99));
        $this->assertSame(300, QueueStatePolicy::temporaryRejectionRetryDelay(-1));
    }

    public function testPendingDueRespectsNextCheckAt(): void
    {
        $now = strtotime('2026-11-26 10:20:00');

        $this->assertTrue(QueueStatePolicy::isPendingDue(null, $now));
        $this->assertTrue(QueueStatePolicy::isPendingDue('', $now));
        $this->assertTrue(QueueStatePolicy::isPendingDue('2026-11-26 10:20:00', $now));
        $this->assertTrue(QueueStatePolicy::isPendingDue('2026-11-26 10:15:00', $now));
        $this->assertFalse(QueueStatePolicy::isPendingDue('2026-11-26 10:25:00', $now));
    }

    public function testMarkRetryWithDelaySchedulesNextCheck(): void
    {
        $before = time();
        (new QueueRepository())->markRetry(7, 'erro', 600);
        $after = time();

        $update = Capsule::$updates['mod_opennfse_queue'][0];
        $this->assertSame('PENDING', $update['status']);
        $this->assertSame('erro', $update['last_error']);
        $next = strtotime((string) $update['next_check_at']);
        $this->assertGreaterThanOrEqual($before + 600, $next);
        $this->assertLessThanOrEqual($after + 600, $next);
    }

    public function testMarkRetryWithoutDelayClearsNextCheck(): void
    {
        (new QueueRepository())->markRetry(7, 'erro');

        $update = Capsule::$updates['mod_opennfse_queue'][0];
        $this->assertSame('PENDING', $update['status']);
        $this->assertArrayHasKey('next_check_at', $update);
        $this->assertNull($update['next_check_at']);
    }

    public function testClaimNextSkipsPendingScheduledForLater(): void
    {
        Capsule::$rows['mod_opennfse_queue'] = [(object) ['id' => 5, 'invoiceid' => 9, 'status' => 'PENDING', 'tentativas' => 1]];
        Capsule::$updateResult = 1;

        $before = date('Y-m-d H:i:s');
        $claimed = (new QueueRepository())->claimNext(1);
        $after = date('Y-m-d H:i:s');

        $this->assertCount(1, $claimed);
        $this->assertCount(1, Capsule::$whereClosures['mod_opennfse_queue'] ?? []);

        $recorder = new class () {
            /** @var list<array{0: string, 1: array}> */
            public array $calls = [];

            public function whereNull(...$args): self
            {
                $this->calls[] = ['whereNull', $args];
                return $this;
            }

            public function orWhere(...$args): self
            {
                $this->calls[] = ['orWhere', $args];
                return $this;
            }
        };
        (Capsule::$whereClosures['mod_opennfse_queue'][0])($recorder);

        $this->assertSame(['whereNull', ['next_check_at']], $recorder->calls[0]);
        $this->assertSame('orWhere', $recorder->calls[1][0]);
        $this->assertSame('next_check_at', $recorder->calls[1][1][0]);
        $this->assertSame('<=', $recorder->calls[1][1][1]);
        $this->assertGreaterThanOrEqual($before, $recorder->calls[1][1][2]);
        $this->assertLessThanOrEqual($after, $recorder->calls[1][1][2]);

        $update = Capsule::$updates['mod_opennfse_queue'][0];
        $this->assertSame('RUNNING', $update['status']);
        $this->assertSame('tentativas + 1', $update['tentativas']);
        $this->assertArrayHasKey('next_check_at', $update);
        $this->assertNull($update['next_check_at']);
    }

    public function testE0160RejectionIsRescheduledWithGrowingDelayThenBecomesFinal(): void
    {
        $nota = ['id' => 31, 'status' => 'REJEITADA', 'id_dps' => self::ID_DPS, 'erro_api' => self::E0160_EMISSAO];
        $expected = [300, 600, 1200, 1800];

        foreach ($expected as $tentativas => $delay) {
            Capsule::reset();
            $before = time();
            $this->assertTrue($this->schedule($nota, $tentativas), 'tentativa ' . ($tentativas + 1));

            $update = Capsule::$updates['mod_opennfse_queue'][0];
            $this->assertSame('PENDING', $update['status']);
            $this->assertStringContainsString('Rejeição temporária da SEFIN (E0160)', (string) $update['last_error']);
            $this->assertStringContainsString('"Codigo":"E0160"', (string) $update['last_error']);
            $next = strtotime((string) $update['next_check_at']);
            $this->assertGreaterThanOrEqual($before + $delay, $next);
            $this->assertLessThanOrEqual(time() + $delay, $next);

            $log = Capsule::$inserts['mod_opennfse_logs'][0];
            $this->assertSame('QUEUE_RETRY_SEFIN_TEMPORARIA', $log['tipo']);
            $this->assertSame(31, $log['nota_id']);
            $this->assertSame('corr-teste', $log['correlation_id']);
            $payload = json_decode((string) $log['request'], true);
            $this->assertSame(12, $payload['queue_id']);
            $this->assertSame(44, $payload['invoiceid']);
            $this->assertSame('E0160', $payload['codigo']);
            $this->assertSame($tentativas + 1, $payload['tentativa']);
            $this->assertSame($delay, $payload['espera_segundos']);
            $this->assertSame($update['next_check_at'], $payload['proxima_tentativa']);
        }

        // Quinta rejeição seguida: fica como erro final (o chamador marca ERROR como hoje).
        Capsule::reset();
        $this->assertFalse($this->schedule($nota, count($expected)));
        $this->assertSame([], Capsule::$updates);
        $this->assertSame([], Capsule::$inserts);
    }

    public function testOtherRejectionsAreNotRescheduled(): void
    {
        $e1235 = ['id' => 31, 'status' => 'REJEITADA', 'erro_api' => 'Erro na emissão: [{"Codigo":"E1235","Descricao":"x"}]'];
        $this->assertFalse($this->schedule($e1235, 0));

        $erroTecnico = ['id' => 31, 'status' => 'ERRO', 'erro_api' => self::E0160_EMISSAO];
        $this->assertFalse($this->schedule($erroTecnico, 0));

        $this->assertFalse($this->schedule(null, 0));
        $this->assertSame([], Capsule::$updates);
        $this->assertSame([], Capsule::$inserts);
    }

    public function testRetryOfE0160GoesStraightToANewDps(): void
    {
        // E0160 é recusa definitiva daquela DPS: a nova tentativa não consulta a anterior na SEFIN.
        $nota = ['status' => 'REJEITADA', 'id_dps' => self::ID_DPS, 'erro_api' => self::E0160_EMISSAO];

        $this->assertFalse(PreviousDpsCheck::needsCheck($nota));
    }

    public function testInvoicePanelSaysTheRetryIsAutomatic(): void
    {
        $now = strtotime('2026-11-26 10:20:00');

        $scheduled = InvoiceQueueStatusView::forQueue('PENDING', 'REJEITADA', '2026-11-26 10:25:00', $now);
        $this->assertSame('NA FILA', $scheduled['label']);
        $this->assertStringContainsString('nova tentativa automática a partir de 26/11/2026 10:25', $scheduled['hint']);

        $due = InvoiceQueueStatusView::forQueue('PENDING', 'REJEITADA', '2026-11-26 10:15:00', $now);
        $this->assertSame('aguardando o próximo ciclo da fila', $due['hint']);
        $this->assertSame('aguardando o próximo ciclo da fila', InvoiceQueueStatusView::forQueue('PENDING', 'REJEITADA')['hint']);
    }

    public function testActiveItemReturnsNextCheckAt(): void
    {
        Capsule::$rows['mod_opennfse_queue'] = [
            (object) ['id' => 3, 'invoiceid' => 7, 'status' => 'PENDING', 'next_check_at' => '2026-11-26 10:25:00'],
        ];

        $item = (new QueueRepository())->activeItem(7);
        $this->assertSame('PENDING', $item['status']);
        $this->assertSame('2026-11-26 10:25:00', $item['next_check_at']);
        $this->assertSame('PENDING', (new QueueRepository())->activeStatus(7));
    }

    private function schedule(?array $nota, int $tentativas): bool
    {
        $service = new QueueService();
        $method = new \ReflectionMethod($service, 'scheduleTemporaryRejectionRetry');
        $method->setAccessible(true);

        return $method->invoke(
            $service,
            new QueueRepository(),
            new \OpenNfse\Repositories\LogRepository(),
            new QueueErrorClassifierService(),
            $nota,
            12,
            44,
            $tentativas,
            'corr-teste'
        );
    }
}
