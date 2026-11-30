<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Services\InvoiceLockService;
use OpenNfse\Services\QueueRetryFeedback;
use PHPUnit\Framework\TestCase;

final class QueueRetryFeedbackTest extends TestCase
{
    public function testDoneNamesTheInvoiceAndPointsToProcessNow(): void
    {
        $c = QueueRetryFeedback::callout(QueueRetryFeedback::DONE, 139730);

        $this->assertSame('ok', $c['tone']);
        $this->assertSame('Fatura 139730 voltou para a fila', $c['title']);
        $this->assertStringContainsString('Processar a fila agora', $c['body']);
    }

    public function testBlockedShowsCurrentReasonOrFallback(): void
    {
        $this->assertSame('motivo', QueueRetryFeedback::callout(QueueRetryFeedback::BLOCKED, 5, 'motivo')['body']);
        $this->assertStringContainsString('status do item mudou', QueueRetryFeedback::callout(QueueRetryFeedback::BLOCKED, 5)['body']);
    }

    public function testEveryCodeHasACalloutAndIsHandled(): void
    {
        $codes = [
            QueueRetryFeedback::DONE,
            QueueRetryFeedback::NOT_FOUND,
            QueueRetryFeedback::BLOCKED,
            QueueRetryFeedback::QUEUE_BUSY,
            QueueRetryFeedback::INVOICE_BUSY,
            QueueRetryFeedback::DUPLICATE,
            QueueRetryFeedback::CONFLICT,
        ];
        foreach ($codes as $code) {
            $this->assertTrue(QueueRetryFeedback::handles($code), $code);
            $c = QueueRetryFeedback::callout($code, 1);
            $this->assertNotNull($c, $code);
            $this->assertNotSame('', $c['title'], $code);
        }
        $this->assertSame(InvoiceLockService::BUSY_MESSAGE, QueueRetryFeedback::callout(QueueRetryFeedback::INVOICE_BUSY, 1)['body']);
    }

    public function testUnknownCodesAreIgnored(): void
    {
        $this->assertFalse(QueueRetryFeedback::handles('resolved'));
        $this->assertFalse(QueueRetryFeedback::handles('<script>'));
        $this->assertNull(QueueRetryFeedback::callout('resolved', 1));
    }

    public function testWithoutInvoiceFallsBackToItem(): void
    {
        $this->assertSame('Item voltou para a fila', QueueRetryFeedback::callout(QueueRetryFeedback::DONE, 0)['title']);
    }
}
