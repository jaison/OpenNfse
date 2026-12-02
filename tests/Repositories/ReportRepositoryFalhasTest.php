<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Repositories;

use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Services\ClosedInvoiceQueuePolicy;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;
use WHMCS\Database\CapsuleQueryStub;

/**
 * Relatório de falhas (e feed de erros do painel): nota em ERRO/REJEITADA e item da fila em ERROR
 * da mesma fatura são uma falha só. Dados fictícios.
 */
final class ReportRepositoryFalhasTest extends TestCase
{
    public function testInvoiceWithNotaAndQueueErrorAppearsOnce(): void
    {
        $rows = ReportRepository::falhasPorFatura(
            [['invoiceid' => 101, 'data' => '2026-12-01 10:00:00', 'erro' => 'E0160 rejeitada']],
            [['invoiceid' => 101, 'data' => '2026-12-01 10:00:05', 'erro' => 'E0160 rejeitada']],
            200
        );

        $this->assertCount(1, $rows);
        $this->assertSame(101, $rows[0]['invoiceid']);
        $this->assertSame('E0160 rejeitada', $rows[0]['erro']);
        $this->assertSame('2026-12-01 10:00:05', $rows[0]['data'], 'fica a data mais recente');
    }

    public function testNotaErrorWinsOverQueueError(): void
    {
        $rows = ReportRepository::falhasPorFatura(
            [['invoiceid' => 101, 'data' => '2026-12-01 09:00:00', 'erro' => 'Erro da nota', 'status' => 'REJEITADA']],
            [['invoiceid' => 101, 'data' => '2026-12-01 08:00:00', 'erro' => 'Status final: REJEITADA', 'status' => 'ERROR']],
            200
        );

        $this->assertCount(1, $rows);
        $this->assertSame('Erro da nota', $rows[0]['erro']);
        $this->assertSame('REJEITADA', $rows[0]['status']);
        $this->assertSame('2026-12-01 09:00:00', $rows[0]['data']);
    }

    public function testEmptyNotaErrorFallsBackToQueueError(): void
    {
        $rows = ReportRepository::falhasPorFatura(
            [['invoiceid' => 101, 'data' => '2026-12-01 09:00:00', 'erro' => null]],
            [['invoiceid' => 101, 'data' => '2026-12-01 08:00:00', 'erro' => 'Erro da fila']],
            200
        );

        $this->assertSame('Erro da fila', $rows[0]['erro']);
    }

    public function testSeveralQueueItemsOfSameInvoiceKeepTheMostRecent(): void
    {
        $rows = ReportRepository::falhasPorFatura(
            [],
            [
                ['invoiceid' => 202, 'data' => '2026-12-01 08:00:00', 'erro' => 'antigo'],
                ['invoiceid' => 202, 'data' => '2026-12-02 08:00:00', 'erro' => 'recente'],
            ],
            200
        );

        $this->assertCount(1, $rows);
        $this->assertSame('recente', $rows[0]['erro']);
    }

    public function testOrderedByDateAndLimitAppliedAfterDedup(): void
    {
        $notas = [
            ['invoiceid' => 1, 'data' => '2026-12-05 10:00:00', 'erro' => 'a'],
            ['invoiceid' => 2, 'data' => '2026-12-04 10:00:00', 'erro' => 'b'],
            ['invoiceid' => 3, 'data' => '2026-12-01 10:00:00', 'erro' => 'c'],
        ];
        $queues = [
            ['invoiceid' => 1, 'data' => '2026-12-05 10:00:01', 'erro' => 'a'],
            ['invoiceid' => 2, 'data' => '2026-12-04 10:00:01', 'erro' => 'b'],
            ['invoiceid' => 4, 'data' => '2026-12-03 10:00:00', 'erro' => 'd'],
        ];

        $rows = ReportRepository::falhasPorFatura($notas, $queues, 3);

        $this->assertSame([1, 2, 4], array_column($rows, 'invoiceid'));

        $all = ReportRepository::falhasPorFatura($notas, $queues, 200);
        $this->assertSame([1, 2, 4, 3], array_column($all, 'invoiceid'));
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    public function testCountMatchesOneRowPerInvoiceOfTheReport(): void
    {
        $notas = [
            ['invoiceid' => 1, 'data' => '2026-12-05 10:00:00'],
            ['invoiceid' => 2, 'data' => '2026-12-04 10:00:00'],
            ['invoiceid' => 2, 'data' => '2026-12-03 10:00:00'],
        ];
        $queues = [
            ['invoiceid' => 1, 'data' => '2026-12-05 10:00:01'],
            ['invoiceid' => 4, 'data' => '2026-12-03 10:00:00'],
            ['invoiceid' => 4, 'data' => '2026-12-02 10:00:00'],
        ];

        $count = ReportRepository::countFalhasPorFatura(array_column($notas, 'invoiceid'), array_column($queues, 'invoiceid'));

        $this->assertSame(3, $count);
        $this->assertSame(count(ReportRepository::falhasPorFatura($notas, $queues, 500)), $count);
    }

    public function testCountWithoutInvoiceCountsEachRow(): void
    {
        $this->assertSame(2, ReportRepository::countFalhasPorFatura([0], [0]));
        $this->assertSame(0, ReportRepository::countFalhasPorFatura([], []));
    }

    public function testCountFalhasUsesTheReportQueries(): void
    {
        Capsule::$rows['mod_opennfse_notas as n'] = [(object) ['invoiceid' => 10], (object) ['invoiceid' => 11]];
        Capsule::$rows['mod_opennfse_queue as q'] = [(object) ['invoiceid' => 11], (object) ['invoiceid' => 12]];

        $this->assertSame(3, (new ReportRepository())->countFalhas());
        $this->assertSame(
            [ClosedInvoiceQueuePolicy::pendingFailureSql('n.invoiceid', 'n')],
            CapsuleQueryStub::$whereRaws['mod_opennfse_notas as n']
        );
        $this->assertSame(
            [ClosedInvoiceQueuePolicy::pendingFailureSql('q.invoiceid')],
            CapsuleQueryStub::$whereRaws['mod_opennfse_queue as q']
        );
    }
}
