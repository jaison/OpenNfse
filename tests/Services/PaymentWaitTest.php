<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Exceptions\PaymentWaitException;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Services\InvoiceQueueStatusView;
use OpenNfse\Services\NfseService;
use OpenNfse\Services\QueueErrorClassifierService;
use OpenNfse\Services\QueueService;
use OpenNfse\Services\QueueStatePolicy;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Fatura paga: a emissão espera QueueStatePolicy::ESPERA_APOS_PAGAMENTO_SECONDS depois do datepaid,
 * para o dhEmi (agora menos a folga) não ficar antes do pagamento.
 */
final class PaymentWaitTest extends TestCase
{
    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    public function testRecentlyPaidInvoiceWaitsTwoMinutesAfterDatePaid(): void
    {
        $now = (int) strtotime('2026-12-03 10:00:30');
        $invoice = ['status' => 'Paid', 'datepaid' => '2026-12-03 10:00:00'];

        $this->assertSame(120, QueueStatePolicy::ESPERA_APOS_PAGAMENTO_SECONDS);
        $this->assertSame((int) strtotime('2026-12-03 10:02:00'), QueueStatePolicy::paymentWaitUntil($invoice, $now));
    }

    public function testOldPaymentEmitsImmediately(): void
    {
        $invoice = ['status' => 'Paid', 'datepaid' => '2026-12-03 10:00:00'];

        $this->assertNull(QueueStatePolicy::paymentWaitUntil($invoice, (int) strtotime('2026-12-03 10:02:00')));
        $this->assertNull(QueueStatePolicy::paymentWaitUntil($invoice, (int) strtotime('2026-12-03 11:00:00')));
    }

    public function testNoWaitWithoutDatePaidOrForUnpaidInvoice(): void
    {
        $now = (int) strtotime('2026-12-03 10:00:30');

        $this->assertNull(QueueStatePolicy::paymentWaitUntil(['status' => 'Paid', 'datepaid' => ''], $now));
        $this->assertNull(QueueStatePolicy::paymentWaitUntil(['status' => 'Paid', 'datepaid' => '0000-00-00 00:00:00'], $now));
        $this->assertNull(QueueStatePolicy::paymentWaitUntil(['status' => 'Paid'], $now));
        // Emissão na geração (allow_unpaid) não muda.
        $this->assertNull(QueueStatePolicy::paymentWaitUntil(['status' => 'Unpaid', 'datepaid' => '2026-12-03 10:00:00'], $now));
    }

    public function testWaitMessageIsRecognizedByPanelAndMenu(): void
    {
        $message = QueueStatePolicy::paymentWaitMessage((int) strtotime('2026-12-03 10:02:00'));

        $this->assertSame('Aguardando 2 minutos após o pagamento (libera às 10:02:00).', $message);
        $this->assertTrue(QueueStatePolicy::isPaymentWaitMessage($message));
        $this->assertFalse(QueueStatePolicy::isPaymentWaitMessage(null));
        $this->assertFalse(QueueStatePolicy::isPaymentWaitMessage(
            QueueService::temporaryRejectionRetryMessage('E0160', time(), 'x')
        ));
        $regex = '/^' . str_replace('%', '.*', preg_quote(QueueStatePolicy::paymentWaitLikePattern(), '/')) . '$/su';
        $this->assertSame(1, preg_match($regex, $message));
    }

    public function testEnqueueOfRecentlyPaidInvoiceSchedulesRelease(): void
    {
        $datePaid = date('Y-m-d H:i:s', time() - 30);
        Capsule::$rows['tblinvoices'] = [(object) ['id' => 44, 'status' => 'Paid', 'datepaid' => $datePaid]];

        $releaseAt = $this->invokePrivate(new QueueService(), 'paymentReleaseAt', [44]);
        $this->assertSame(strtotime($datePaid) + 120, $releaseAt);

        $nextCheckAt = date('Y-m-d H:i:s', $releaseAt);
        $this->assertTrue((new QueueRepository())->enqueue(
            44,
            'corr-teste',
            false,
            'paga',
            $nextCheckAt,
            QueueStatePolicy::paymentWaitMessage($releaseAt)
        ));

        $row = Capsule::$inserts['mod_opennfse_queue'][0];
        $this->assertSame('PENDING', $row['status']);
        $this->assertSame(0, $row['tentativas']);
        $this->assertSame($nextCheckAt, $row['next_check_at']);
        $this->assertTrue(QueueStatePolicy::isPaymentWaitMessage($row['last_error']));
    }

    public function testEnqueueWithoutWaitKeepsItemReadyForNextCycle(): void
    {
        Capsule::$rows['tblinvoices'] = [(object) ['id' => 44, 'status' => 'Paid', 'datepaid' => '2026-01-01 08:00:00']];
        $this->assertNull($this->invokePrivate(new QueueService(), 'paymentReleaseAt', [44]));

        Capsule::reset();
        $this->assertNull($this->invokePrivate(new QueueService(), 'paymentReleaseAt', [44]), 'fatura não encontrada');

        (new QueueRepository())->enqueue(44, 'corr-teste', true, 'gerada');
        $row = Capsule::$inserts['mod_opennfse_queue'][0];
        $this->assertNull($row['next_check_at']);
        $this->assertNull($row['last_error']);
    }

    public function testBatchDefersItemWithoutConsumingAttempt(): void
    {
        Capsule::$updateResult = 1;
        $releaseAt = time() + 90;
        $job = ['id' => 12, 'invoiceid' => 44, 'tentativas' => 0, 'ultima_tentativa' => null];

        $this->invokePrivate(new QueueService(), 'deferUntilAfterPayment', [
            new QueueRepository(),
            new LogRepository(),
            $job,
            $releaseAt,
            '2026-12-03 10:00:00',
            'corr-teste',
        ]);

        $update = Capsule::$updates['mod_opennfse_queue'][0];
        $this->assertSame('PENDING', $update['status']);
        $this->assertSame('CASE WHEN tentativas > 0 THEN tentativas - 1 ELSE 0 END', $update['tentativas']);
        $this->assertNull($update['ultima_tentativa']);
        $this->assertSame(date('Y-m-d H:i:s', $releaseAt), $update['next_check_at']);
        $this->assertTrue(QueueStatePolicy::isPaymentWaitMessage($update['last_error']));
        $this->assertContains(['status' => 'RUNNING'], Capsule::$wheres['mod_opennfse_queue']);

        $log = Capsule::$inserts['mod_opennfse_logs'][0];
        $this->assertSame('QUEUE_AGUARDA_POS_PAGAMENTO', $log['tipo']);
        $this->assertSame('corr-teste', $log['correlation_id']);
        $payload = json_decode((string) $log['request'], true);
        $this->assertSame(12, $payload['queue_id']);
        $this->assertSame(44, $payload['invoiceid']);
        $this->assertSame('2026-12-03 10:00:00', $payload['datepaid']);
        $this->assertSame(date('Y-m-d H:i:s', $releaseAt), $payload['liberada_em']);
    }

    public function testDeferKeepsPreviousLastAttemptAndSkipsLogWhenItemChanged(): void
    {
        Capsule::$updateResult = 0;
        $job = ['id' => 12, 'invoiceid' => 44, 'tentativas' => 2, 'ultima_tentativa' => '2026-12-03 09:00:00'];

        $this->invokePrivate(new QueueService(), 'deferUntilAfterPayment', [
            new QueueRepository(),
            new LogRepository(),
            $job,
            time() + 60,
            '2026-12-03 10:00:00',
            'corr-teste',
        ]);

        $this->assertSame('2026-12-03 09:00:00', Capsule::$updates['mod_opennfse_queue'][0]['ultima_tentativa']);
        $this->assertArrayNotHasKey('mod_opennfse_logs', Capsule::$inserts);
    }

    public function testDirectEmissionIsRefusedRightAfterPayment(): void
    {
        $now = time();
        $invoice = ['status' => 'Paid', 'datepaid' => date('Y-m-d H:i:s', $now - 30)];

        try {
            $this->invokePrivate(new NfseService(), 'assertPaymentWaitOver', [$invoice, 44, new LogRepository(), 'corr-teste', $now]);
            $this->fail('A emissão deveria ser recusada.');
        } catch (PaymentWaitException $e) {
            $releaseAt = $now - 30 + 120;
            $this->assertSame($releaseAt, $e->releaseAt());
            $this->assertSame($invoice['datepaid'], $e->datePaid());
            $this->assertSame(
                'Fatura paga há 30 s. A emissão fica liberada às ' . date('H:i:s', $releaseAt)
                    . ' (2 minutos após o pagamento), para a NFS-e não sair com horário anterior ao pagamento.',
                $e->getMessage()
            );
            $this->assertInstanceOf(NfseValidationException::class, $e);
            $this->assertFalse((new QueueErrorClassifierService())->isRetryable($e));
        }

        $log = Capsule::$inserts['mod_opennfse_logs'][0];
        $this->assertSame('EMISSAO_AGUARDA_POS_PAGAMENTO', $log['tipo']);
    }

    public function testDirectEmissionProceedsForOldPaymentOrUnpaid(): void
    {
        $now = time();
        $service = new NfseService();
        $args = static fn (array $invoice): array => [$invoice, 44, new LogRepository(), 'corr-teste', $now];

        $this->invokePrivate($service, 'assertPaymentWaitOver', $args(['status' => 'Paid', 'datepaid' => date('Y-m-d H:i:s', $now - 120)]));
        $this->invokePrivate($service, 'assertPaymentWaitOver', $args(['status' => 'Paid', 'datepaid' => '0000-00-00 00:00:00']));
        $this->invokePrivate($service, 'assertPaymentWaitOver', $args(['status' => 'Unpaid', 'datepaid' => '0000-00-00 00:00:00']));

        $this->assertSame([], Capsule::$inserts);
    }

    public function testInvoicePanelDescribesTheWaitInsteadOfSefinRetry(): void
    {
        $now = (int) strtotime('2026-12-03 10:00:30');
        $message = QueueStatePolicy::paymentWaitMessage((int) strtotime('2026-12-03 10:02:00'));

        $view = InvoiceQueueStatusView::forQueue('PENDING', '', '2026-12-03 10:02:00', $now, $message);
        $this->assertSame('NA FILA', $view['label']);
        $this->assertSame('aguardando 2 minutos após o pagamento (libera às 10:02)', $view['hint']);

        $due = InvoiceQueueStatusView::forQueue('PENDING', '', '2026-12-03 10:02:00', (int) strtotime('2026-12-03 10:02:00'), $message);
        $this->assertSame('aguardando o próximo ciclo da fila', $due['hint']);

        $retry = InvoiceQueueStatusView::forQueue('PENDING', 'REJEITADA', '2026-12-03 10:05:00', $now, 'Rejeição temporária da SEFIN (E0160).');
        $this->assertStringContainsString('rejeição temporária da SEFIN', $retry['hint']);
    }

    /**
     * @param list<mixed> $args
     */
    private function invokePrivate(object $object, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod($object, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($object, $args);
    }
}
