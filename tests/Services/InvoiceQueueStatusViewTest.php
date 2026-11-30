<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Services\InvoiceQueueStatusView;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class InvoiceQueueStatusViewTest extends TestCase
{
    protected function tearDown(): void
    {
        Capsule::reset();
    }

    public function testQueuedRetryReplacesPreviousFailure(): void
    {
        $this->assertSame('NA FILA', InvoiceQueueStatusView::forQueue('PENDING', 'REJEITADA')['label']);
        $this->assertSame('ENVIANDO', InvoiceQueueStatusView::forQueue('RUNNING', 'ERRO')['label']);
        $this->assertSame('AGUARDANDO A SEFIN', InvoiceQueueStatusView::forQueue('WAIT_STATUS', 'CANCELADA')['label']);
    }

    public function testFirstEmissionWithoutNotaShowsQueue(): void
    {
        $this->assertSame('NA FILA', InvoiceQueueStatusView::forQueue('PENDING', '')['label']);
    }

    public function testWithoutActiveItemKeepsNotaStatus(): void
    {
        $this->assertNull(InvoiceQueueStatusView::forQueue(null, 'REJEITADA'));
        $this->assertNull(InvoiceQueueStatusView::forQueue('ERROR', 'REJEITADA'));
        $this->assertNull(InvoiceQueueStatusView::forQueue('DONE', ''));
    }

    public function testCurrentAttemptStatusesAreNotReplaced(): void
    {
        $this->assertNull(InvoiceQueueStatusView::forQueue('WAIT_STATUS', 'PROCESSANDO'));
        $this->assertNull(InvoiceQueueStatusView::forQueue('RUNNING', 'EMITIDA'));
    }

    public function testRepositoryReturnsActiveStatusOrNull(): void
    {
        $this->assertNull((new QueueRepository())->activeStatus(7));

        Capsule::$rows['mod_opennfse_queue'] = [(object) ['id' => 3, 'invoiceid' => 7, 'status' => 'PENDING']];
        $this->assertSame('PENDING', (new QueueRepository())->activeStatus(7));

        Capsule::$rows['mod_opennfse_queue'] = [(object) ['id' => 3, 'invoiceid' => 7, 'status' => 'ERROR']];
        $this->assertNull((new QueueRepository())->activeStatus(7));
    }
}
