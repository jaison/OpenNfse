<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Repositories\ReportsSummaryRepository;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Views\ReportsSummaryView;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;
use WHMCS\Database\CapsuleConnectionStub;

/** Barras do card Notas do período: válidas e canceladas, somando o total do card. */
final class ReportsSummaryNotasBarrasTest extends TestCase
{
    private const TODAY = '2026-12-16';

    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    public function testSomaDasBarrasEhIgualAoTotalDoCard(): void
    {
        $pdo = self::fixtureDb();
        CapsuleConnectionStub::$pdo = $pdo;

        // Base do summaryNotas no mesmo intervalo: joins de fatura e cliente, EMITIDA/CANCELADA, data de referência.
        $ref = "COALESCE(n.emitida_em, CONCAT(n.competencia, ' 00:00:00'), n.created_at)";
        $stmt = $pdo->prepare('SELECT n.status, COUNT(*) FROM mod_opennfse_notas n JOIN tblinvoices i ON i.id = n.invoiceid JOIN tblclients c ON c.id = n.userid'
            . " WHERE n.status IN ('EMITIDA', 'CANCELADA') AND " . $ref . ' >= ? AND ' . $ref . ' <= ? GROUP BY n.status');
        $stmt->execute(['2026-12-01 00:00:00', '2026-12-16 23:59:59']);
        $summary = array_map('intval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
        $this->assertSame(['CANCELADA' => 8, 'EMITIDA' => 4], $summary);

        $porDia = (new ReportRepository())->notasPorDiaEStatus('2026-12-01', '2026-12-16');
        $this->assertSame([
            '2026-12-02' => ['validas' => 2, 'canceladas' => 3],
            '2026-12-09' => ['validas' => 1, 'canceladas' => 5],
            '2026-12-16' => ['validas' => 1, 'canceladas' => 0],
        ], $porDia);

        // O número do topo vem do summaryNotas (no stub, pela igualdade de status).
        Capsule::$rows['mod_opennfse_notas as n'] = [
            (object) ['n.status' => 'EMITIDA', 'total_notas' => $summary['EMITIDA'], 'total_valor' => 400.0],
            (object) ['n.status' => 'CANCELADA', 'total_notas' => $summary['CANCELADA'], 'total_valor' => 800.0],
        ];
        $source = new ReportsSummaryRepository(static fn (): array => []);
        $data = (new ReportsSummaryService($source))->build(ReportsSummaryService::resolvePeriod([], self::TODAY), self::TODAY);
        $notas = $data['notas'];

        $this->assertSame(12, $notas['total']);
        $this->assertSame($notas['total'], array_sum(array_column($notas['bars'], 'value')));
        $this->assertSame($notas['canceladas'], array_sum(array_column($notas['bars'], 'canceladas')));
        $this->assertSame($notas['emitidas'], array_sum(array_column($notas['bars'], 'validas')));

        $html = ReportsSummaryView::render($data, 'tok', self::TODAY);
        $this->assertStringContainsString('12 notas, 8 delas canceladas', $html);
        $this->assertStringContainsString('<span class="nfse-resumo__label">Notas por semana</span>', $html);
        $this->assertStringContainsString('<span class="nfse-resumo__key">Válidas</span><span class="nfse-resumo__key nfse-resumo__key--canceled">Canceladas</span>', $html);
        // 01 a 07/12: 2 válidas e 3 canceladas; a maior barra (08 a 14/12) tem 6.
        $this->assertStringContainsString('<span class="nfse-resumo__barlabel">01 a 07/12</span><span class="nfse-resumo__track" aria-hidden="true">'
            . '<span class="nfse-resumo__fill" style="width:33.3%"></span><span class="nfse-resumo__fill nfse-resumo__fill--canceled" style="width:50%"></span></span>'
            . '<span class="nfse-resumo__barvalue nfse-num">5 <span class="nfse-resumo__barsplit">(2 + 3)</span></span>', $html);
        $this->assertStringContainsString('<span class="nfse-resumo__barvalue nfse-num">1</span>', $html);
        $this->assertStringNotContainsString('sem as canceladas', $html);
    }

    public function testBancoVazio(): void
    {
        $this->assertSame([], (new ReportRepository())->notasPorDiaEStatus('2026-12-01', '2026-12-16'));

        CapsuleConnectionStub::$pdo = self::fixtureDb(false);
        $this->assertSame([], (new ReportRepository())->notasPorDiaEStatus('2026-12-01', '2026-12-16'));

        $source = new ReportsSummaryRepository(static fn (): array => []);
        $data = (new ReportsSummaryService($source))->build(ReportsSummaryService::resolvePeriod([], self::TODAY), self::TODAY);
        $this->assertSame(0, $data['notas']['total']);
        $this->assertSame([], $data['notas']['bars']);
        $html = ReportsSummaryView::render($data, 'tok', self::TODAY);
        $this->assertStringContainsString('Nenhuma nota emitida ou cancelada no período.', $html);
        $this->assertStringNotContainsString('Notas por semana', $html);
    }

    private static function fixtureDb(bool $withRows = true): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY, total REAL)');
        $pdo->exec('CREATE TABLE tblclients (id INTEGER PRIMARY KEY, country TEXT)');
        $pdo->exec('CREATE TABLE mod_opennfse_notas (id INTEGER PRIMARY KEY, invoiceid INT, userid INT, status TEXT, chave_acesso TEXT,'
            . ' xml_path TEXT, cancel_xml_path TEXT, competencia TEXT, emitida_em TEXT, cancelado_em TEXT, created_at TEXT)');
        // O resumo também monta o Fechamento contábil, que lê o histórico.
        $pdo->exec('CREATE TABLE mod_opennfse_notas_history (id INTEGER PRIMARY KEY, nota_id INT, invoiceid INT, userid INT, tipo_registro TEXT,'
            . ' chave_acesso TEXT, xml_path TEXT, cancel_xml_path TEXT, competencia TEXT, emitida_em TEXT, cancelado_em TEXT, created_at TEXT)');
        if (!$withRows) {
            return $pdo;
        }

        $pdo->exec("INSERT INTO tblclients VALUES (1, 'BR')");
        $pdo->exec('INSERT INTO tblinvoices VALUES (1, 100)');
        $nota = $pdo->prepare('INSERT INTO mod_opennfse_notas (invoiceid, userid, status, competencia, emitida_em, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $rows = [
            [1, 1, 'EMITIDA', null, '2026-12-02 08:00:00', '2026-12-02 08:00:00'],
            [1, 1, 'EMITIDA', null, '2026-12-02 23:59:59', '2026-12-02 23:59:59'],
            [1, 1, 'CANCELADA', null, '2026-12-02 09:00:00', '2026-12-02 09:00:00'],
            [1, 1, 'CANCELADA', null, '2026-12-02 10:00:00', '2026-12-02 10:00:00'],
            [1, 1, 'CANCELADA', null, '2026-12-02 11:00:00', '2026-12-02 11:00:00'],
            [1, 1, 'EMITIDA', null, '2026-12-09 08:00:00', '2026-12-09 08:00:00'],
            [1, 1, 'CANCELADA', null, '2026-12-09 08:00:00', '2026-12-09 08:00:00'],
            [1, 1, 'CANCELADA', null, '2026-12-09 08:00:00', '2026-12-09 08:00:00'],
            [1, 1, 'CANCELADA', null, '2026-12-09 08:00:00', '2026-12-09 08:00:00'],
            [1, 1, 'CANCELADA', null, '2026-12-09 08:00:00', '2026-12-09 08:00:00'],
            // Sem emitida_em: vale a competência, como no summaryNotas.
            [1, 1, 'CANCELADA', '2026-12-09', null, '2026-12-14 08:00:00'],
            [1, 1, 'EMITIDA', null, '2026-12-16 23:00:00', '2026-12-16 23:00:00'],
            // Fora da contagem: outra situação, fora do intervalo, fatura ou cliente inexistente.
            [1, 1, 'ERRO', null, '2026-12-03 08:00:00', '2026-12-03 08:00:00'],
            [1, 1, 'EMITIDA', null, '2026-11-30 23:59:59', '2026-11-30 23:59:59'],
            [1, 1, 'EMITIDA', null, '2026-12-17 00:00:00', '2026-12-17 00:00:00'],
            [9, 1, 'EMITIDA', null, '2026-12-05 08:00:00', '2026-12-05 08:00:00'],
            [1, 9, 'CANCELADA', null, '2026-12-05 08:00:00', '2026-12-05 08:00:00'],
        ];
        foreach ($rows as $row) {
            $nota->execute($row);
        }

        return $pdo;
    }
}
