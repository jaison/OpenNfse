<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Repositories\ReportsSummaryRepository;
use OpenNfse\Services\FiscalDocumentReportService;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Views\ReportsSummaryView;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;
use WHMCS\Database\CapsuleConnectionStub;
use WHMCS\Database\CapsuleQueryStub;

/** Faixa "Fechamento contábil" do resumo: último mês fechado e ZIP por competência. */
final class ReportsSummaryFechamentoTest extends TestCase
{
    private const TODAY = '2026-12-16';

    /** Data de referência do histórico em listHistoryDocuments (conferida em testSqlDoTesteEspelhaAsConsultasDoZip). */
    private const HISTORY_REF = "COALESCE(h.emitida_em, CONCAT(h.competencia, ' 00:00:00'), nk.emitida_em, CONCAT(nk.competencia, ' 00:00:00'), nk.created_at, "
        . "nid.emitida_em, CONCAT(nid.competencia, ' 00:00:00'), nid.created_at, h.created_at)";

    /** Data de referência da nota em listNotas. */
    private const NOTA_REF = "COALESCE(n.emitida_em, CONCAT(n.competencia, ' 00:00:00'), n.created_at)";

    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    /** @return array<string, mixed> */
    private static function build(SpyReportsSummarySource $spy, string $today, array $query = []): array
    {
        return (new ReportsSummaryService($spy))->build(ReportsSummaryService::resolvePeriod($query, $today), $today);
    }

    public function testCompetenciaEhSempreOMesFechadoAnterior(): void
    {
        $cases = [
            '2026-12-16' => ['2026-11', '2026-11-01', '2026-11-30', ['2026-10', '2026-09']],
            '2026-12-01' => ['2026-11', '2026-11-01', '2026-11-30', ['2026-10', '2026-09']],
            '2027-01-05' => ['2026-12', '2026-12-01', '2026-12-31', ['2026-11', '2026-10']],
            '2027-02-10' => ['2027-01', '2027-01-01', '2027-01-31', ['2026-12', '2026-11']],
            '2026-03-31' => ['2026-02', '2026-02-01', '2026-02-28', ['2026-01', '2025-12']],
        ];
        foreach ($cases as $today => [$month, $start, $end, $outros]) {
            $card = (new ReportsSummaryService(new SpyReportsSummarySource()))->fechamentoCard($today);
            $this->assertSame($month, $card['month'], $today);
            $this->assertSame($start, $card['start'], $today);
            $this->assertSame($end, $card['end'], $today);
            $this->assertSame($outros, array_column($card['outros'], 'month'), $today);

            // A mesma regra dos atalhos de ZIP por competência da aba Emitidas.
            $presets = ReportsController::recentCompetenciaPresets($today);
            $this->assertSame([$start, $end], [$presets[2]['data_inicial'], $presets[2]['data_final']], $today);
        }
    }

    public function testCompetenciaNaoSegueOPeriodoDoResumo(): void
    {
        foreach ([[], ['periodo' => 'mes_anterior'], ['periodo' => 'personalizado', 'data_inicial' => '2026-03-01', 'data_final' => '2026-05-31']] as $query) {
            $spy = new SpyReportsSummarySource();
            $data = self::build($spy, self::TODAY, $query);
            $this->assertSame('2026-11', $data['fechamento']['month']);
            $this->assertContains('competenciaZip 2026-11-01 2026-11-30', $spy->calls);
        }

        $html = ReportsSummaryView::render(self::build(new SpyReportsSummarySource(), '2027-01-05'), 'tok', '2027-01-05');
        $this->assertStringContainsString('<div class="nfse-fech__month">Dezembro/2026</div>', $html);
        $this->assertStringContainsString('01/12 a 31/12/2026', $html);
        $this->assertStringContainsString('nfse_xml_122026.zip', $html);
    }

    /**
     * Banco SQLite com uma fatura reemitida (cancelada e emitida de novo 2 vezes), uma nota para o exterior,
     * uma emitida em novembro e cancelada em dezembro, uma linha sem histórico e notas de outros meses.
     * Os números do card têm de bater com os documentos que buildCompetenciaZipDocuments monta para o ZIP.
     */
    public function testNumerosBatemComOsDocumentosDoZipComFaturaReemitida(): void
    {
        $pdo = self::fixtureDb();
        CapsuleConnectionStub::$pdo = $pdo;

        $card = (new ReportsSummaryService(new ReportsSummaryRepository(static fn (): array => [])))->fechamentoCard(self::TODAY);

        // O que o ZIP de novembro leva: as mesmas leituras do exportRelatoriosZip, em SQL direto.
        $documents = self::zipDocuments($pdo, '2026-11-01 00:00:00', '2026-11-30 23:59:59');
        $totals = $pdo->query('SELECT id, total FROM tblinvoices')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $zip = ['total' => 0, 'canceladas' => 0, 'estrangeiras' => 0, 'valor' => 0.0, 'valor_canceladas' => 0.0];
        foreach ($documents as $doc) {
            $valor = (float) $totals[(int) $doc['row']['invoiceid']];
            $zip['total']++;
            $zip['valor'] += $valor;
            if ($doc['directory'] === FiscalDocumentReportService::DIR_CANCELADAS) {
                $zip['canceladas']++;
                $zip['valor_canceladas'] += $valor;
            } elseif ($doc['directory'] === FiscalDocumentReportService::DIR_EXTERIOR) {
                $zip['estrangeiras']++;
            }
        }

        // A, B e C (reemissões da fatura 100), D (exterior), E (cancelada em dezembro), F (sem histórico) e
        // I (cancelamento com cancelado_em vazio, que não conta).
        $this->assertSame(['total' => 7, 'canceladas' => 3, 'estrangeiras' => 1, 'valor' => 1090.0, 'valor_canceladas' => 680.0], $zip);
        $this->assertSame($zip['total'], $card['total']);
        $this->assertSame($zip['canceladas'], $card['canceladas']);
        $this->assertSame($zip['total'] - $zip['canceladas'], $card['validas']);
        $this->assertSame($zip['estrangeiras'], $card['estrangeiras']);
        $this->assertSame($zip['valor'], $card['valor_emitidas']);
        $this->assertSame($zip['valor_canceladas'], $card['valor_canceladas']);

        $html = ReportsSummaryView::render(['period' => ReportsSummaryService::resolvePeriod([], self::TODAY), 'fechamento' => $card] + self::emptyCards(), 'tok', self::TODAY);
        $this->assertStringContainsString('R$ 1.090,00', $html);
        $this->assertStringContainsString('7 notas emitidas em novembro', $html);
        $this->assertStringContainsString('R$ 680,00', $html);
        $this->assertStringContainsString('3 notas canceladas depois de emitidas', $html);
        $this->assertStringContainsString('4 válidas (1 para estrangeiros) e 3 canceladas', $html);
        $this->assertStringContainsString('XMLs das 7 notas e dos 3 cancelamentos, em pastas', $html);
        $this->assertStringContainsString('<code class="nfse-fech__file">nfse_xml_112026.zip</code>', $html);
        $this->assertStringContainsString('Competência = mês da data de emissão da nota. Só XML, sem PDF.', $html);
    }

    /**
     * O stub do Capsule não executa o query builder (só grava as chamadas), então listHistoryDocuments,
     * listNotas e listHistoryChaves não rodam no SQLite; zipDocuments() repete o SQL delas. Este teste quebra
     * se o critério de data dessas consultas mudar sem o espelho do teste mudar junto.
     */
    public function testSqlDoTesteEspelhaAsConsultasDoZip(): void
    {
        $repo = new ReportRepository();
        $filters = ['invoiceid' => '', 'data_inicial' => '2026-11-01', 'data_final' => '2026-11-30', 'status' => 'EMITIDA,CANCELADA', 'cliente' => ''];
        $repo->listHistoryDocuments($filters, 20000);
        $repo->listNotas($filters, 5000);

        $this->assertSame([self::HISTORY_REF . ' >= ?', self::HISTORY_REF . ' <= ?'], CapsuleQueryStub::$whereRaws['mod_opennfse_notas_history as h'] ?? []);
        $this->assertSame([self::NOTA_REF . ' >= ?', self::NOTA_REF . ' <= ?'], CapsuleQueryStub::$whereRaws['mod_opennfse_notas as n'] ?? []);
    }

    private static function fixtureDb(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY, total REAL)');
        $pdo->exec('CREATE TABLE tblclients (id INTEGER PRIMARY KEY, country TEXT)');
        $pdo->exec('CREATE TABLE mod_opennfse_notas (id INTEGER PRIMARY KEY, invoiceid INT, userid INT, status TEXT, chave_acesso TEXT,'
            . ' xml_path TEXT, cancel_xml_path TEXT, competencia TEXT, emitida_em TEXT, cancelado_em TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE mod_opennfse_notas_history (id INTEGER PRIMARY KEY, nota_id INT, invoiceid INT, userid INT, tipo_registro TEXT,'
            . ' chave_acesso TEXT, xml_path TEXT, cancel_xml_path TEXT, competencia TEXT, emitida_em TEXT, cancelado_em TEXT, created_at TEXT)');

        $pdo->exec("INSERT INTO tblclients VALUES (1, 'BR'), (2, 'US')");
        $pdo->exec('INSERT INTO tblinvoices VALUES (100, 300), (101, 50), (102, 80), (103, 20), (104, 999), (105, 777), (106, 40)');

        $nota = $pdo->prepare('INSERT INTO mod_opennfse_notas (id, invoiceid, userid, status, chave_acesso, xml_path, cancel_xml_path, emitida_em, cancelado_em, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $notas = [
            [1, 100, 1, 'EMITIDA', 'C', 'c.xml', null, '2026-11-07 10:00:00', null, '2026-11-07 10:00:00'],
            [2, 101, 2, 'EMITIDA', 'D', 'd.xml', null, '2026-11-10 10:00:00', null, '2026-11-10 10:00:00'],
            [3, 102, 1, 'CANCELADA', 'E', 'e.xml', 'e-canc.xml', '2026-11-28 10:00:00', '2026-12-02 09:00:00', '2026-11-28 10:00:00'],
            [4, 103, 1, 'EMITIDA', 'F', 'f.xml', null, '2026-11-15 10:00:00', null, '2026-11-15 10:00:00'],
            [5, 104, 1, 'CANCELADA', 'G', 'g.xml', 'g-canc.xml', '2026-10-20 10:00:00', '2026-11-02 09:00:00', '2026-10-20 10:00:00'],
            [6, 105, 1, 'EMITIDA', 'H', 'h.xml', null, '2026-12-01 10:00:00', null, '2026-12-01 10:00:00'],
            [7, 106, 1, 'EMITIDA', 'I', 'i.xml', null, '2026-11-20 10:00:00', null, '2026-11-20 10:00:00'],
        ];
        foreach ($notas as $row) {
            $nota->execute($row);
        }

        $history = $pdo->prepare('INSERT INTO mod_opennfse_notas_history (invoiceid, userid, tipo_registro, chave_acesso, xml_path, cancel_xml_path, emitida_em, cancelado_em, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $registros = [
            // Fatura 100: A emitida e cancelada, B emitida e cancelada, C emitida (a linha atual).
            [100, 1, 'EMISSAO', 'A', 'a.xml', null, '2026-11-03 10:00:00', null, '2026-11-03 10:00:00'],
            [100, 1, 'CANCELAMENTO', 'A', 'a.xml', 'a-canc.xml', '2026-11-03 10:00:00', '2026-11-04 10:00:00', '2026-11-04 10:00:00'],
            [100, 1, 'EMISSAO', 'B', 'b.xml', null, '2026-11-05 10:00:00', null, '2026-11-05 10:00:00'],
            [100, 1, 'CANCELAMENTO', 'B', 'b.xml', 'b-canc.xml', '2026-11-05 10:00:00', '2026-11-06 10:00:00', '2026-11-06 10:00:00'],
            [100, 1, 'EMISSAO', 'C', 'c.xml', null, '2026-11-07 10:00:00', null, '2026-11-07 10:00:00'],
            [101, 2, 'EMISSAO', 'D', 'd.xml', null, '2026-11-10 10:00:00', null, '2026-11-10 10:00:00'],
            // E: emitida em novembro, cancelada em dezembro; o registro de cancelamento não tem emitida_em.
            [102, 1, 'EMISSAO', 'E', 'e.xml', null, '2026-11-28 10:00:00', null, '2026-11-28 10:00:00'],
            [102, 1, 'CANCELAMENTO', 'E', null, 'e-canc.xml', null, '2026-12-02 09:00:00', '2026-12-02 09:00:00'],
            // G: emitida em outubro e cancelada em novembro, fica no ZIP de outubro.
            [104, 1, 'EMISSAO', 'G', 'g.xml', null, '2026-10-20 10:00:00', null, '2026-10-20 10:00:00'],
            [104, 1, 'CANCELAMENTO', 'G', 'g.xml', 'g-canc.xml', '2026-10-20 10:00:00', '2026-11-02 09:00:00', '2026-11-02 09:00:00'],
            [105, 1, 'EMISSAO', 'H', 'h.xml', null, '2026-12-01 10:00:00', null, '2026-12-01 10:00:00'],
            // I: registro de cancelamento com cancelado_em vazio, que o ZIP ignora; a nota continua válida.
            [106, 1, 'EMISSAO', 'I', 'i.xml', null, '2026-11-20 10:00:00', null, '2026-11-20 10:00:00'],
            [106, 1, 'CANCELAMENTO', 'I', 'i.xml', 'i-canc.xml', '2026-11-20 10:00:00', '', '2026-11-21 10:00:00'],
        ];
        foreach ($registros as $row) {
            $history->execute($row);
        }

        return $pdo;
    }

    /**
     * Documentos do ZIP por competência: as leituras de listHistoryDocuments, listNotas e listHistoryChaves
     * (sem filtro de fatura e cliente, status EMITIDA,CANCELADA) passadas a buildCompetenciaZipDocuments.
     *
     * @return array<int, array{directory: string, paths: array<int, string>, row: array<string, mixed>}>
     */
    private static function zipDocuments(\PDO $pdo, string $from, string $to): array
    {
        $documento = "(h.tipo_registro = 'EMISSAO' OR (h.tipo_registro = 'CANCELAMENTO' AND h.cancelado_em IS NOT NULL))";
        $cols = 'h.id, h.invoiceid, h.userid, h.tipo_registro, h.chave_acesso, h.xml_path, h.cancel_xml_path, h.emitida_em, h.cancelado_em, c.country';
        $ref = self::HISTORY_REF;
        $stmt = $pdo->prepare('SELECT ' . $cols . ' FROM mod_opennfse_notas_history h JOIN tblinvoices i ON i.id = h.invoiceid JOIN tblclients c ON c.id = h.userid'
            . ' LEFT JOIN mod_opennfse_notas nk ON nk.chave_acesso = h.chave_acesso'
            . ' LEFT JOIN mod_opennfse_notas nid ON nid.id = h.nota_id AND h.chave_acesso IS NULL'
            . ' WHERE ' . $documento . ' AND ' . $ref . ' >= ? AND ' . $ref . ' <= ? ORDER BY h.id DESC');
        $stmt->execute([$from, $to]);
        $history = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Cancelamento em qualquer data das chaves que só têm emissão no mês.
        $semCancelamento = [];
        foreach ($history as $row) {
            $chave = (string) $row['chave_acesso'];
            if ($row['tipo_registro'] === 'CANCELAMENTO') {
                $semCancelamento[$chave] = false;
            } elseif (!isset($semCancelamento[$chave])) {
                $semCancelamento[$chave] = true;
            }
        }
        $ids = array_column($history, 'id');
        foreach (array_keys(array_filter($semCancelamento)) as $chave) {
            $extra = $pdo->prepare('SELECT ' . $cols . ' FROM mod_opennfse_notas_history h JOIN tblinvoices i ON i.id = h.invoiceid JOIN tblclients c ON c.id = h.userid'
                . " WHERE h.tipo_registro = 'CANCELAMENTO' AND h.cancelado_em IS NOT NULL AND h.chave_acesso = ? ORDER BY h.id DESC");
            $extra->execute([$chave]);
            foreach ($extra->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (!in_array($row['id'], $ids, true)) {
                    $history[] = $row;
                }
            }
        }

        $notaRef = self::NOTA_REF;
        $stmt = $pdo->prepare('SELECT n.invoiceid, n.userid, n.status, n.emitida_em, n.cancelado_em, n.chave_acesso, n.xml_path, n.cancel_xml_path, i.total AS invoice_total, c.country'
            . ' FROM mod_opennfse_notas n JOIN tblinvoices i ON i.id = n.invoiceid JOIN tblclients c ON c.id = n.userid'
            . " WHERE n.status IN ('EMITIDA', 'CANCELADA') AND " . $notaRef . ' >= ? AND ' . $notaRef . ' <= ? ORDER BY ' . $notaRef . ' DESC');
        $stmt->execute([$from, $to]);
        $notas = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $chaves = [];
        foreach ($notas as $nota) {
            $stmt = $pdo->prepare('SELECT DISTINCT h.chave_acesso FROM mod_opennfse_notas_history h WHERE h.chave_acesso = ? AND ' . $documento);
            $stmt->execute([(string) $nota['chave_acesso']]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $chave) {
                $chaves[] = (string) $chave;
            }
        }

        return (new FiscalDocumentReportService())->buildCompetenciaZipDocuments($history, $notas, ['EMITIDA', 'CANCELADA'], $chaves);
    }

    public function testBotaoEnviaOsMesmosParametrosDosAtalhosDaAbaEmitidas(): void
    {
        $html = ReportsSummaryView::render(self::build(new SpyReportsSummarySource(), self::TODAY), 'tok', self::TODAY);

        $fields = static function (string $start, string $end): string {
            return '<input type="hidden" name="module" value="OpenNfse" /><input type="hidden" name="action" value="relatoriosExportZip" />'
                . '<input type="hidden" name="token" value="tok" /><input type="hidden" name="tab" value="emitidas" />'
                . '<input type="hidden" name="invoiceid" value="" /><input type="hidden" name="data_inicial" value="' . $start . '" />'
                . '<input type="hidden" name="data_final" value="' . $end . '" /><input type="hidden" name="status" value="EMITIDA,CANCELADA" />'
                . '<input type="hidden" name="cliente" value="" /><input type="hidden" name="zip_layout" value="competencia" />';
        };
        $this->assertStringContainsString('<form class="nfse-inline-form" method="post" action="addonmodules.php">' . $fields('2026-11-01', '2026-11-30') . '<button type="submit" class="nfse-btn nfse-btn--primary nfse-fech__btn">', $html);
        $this->assertStringContainsString('Baixar ZIP de novembro</button>', $html);
        // Rodapé: os outros 2 meses fechados, com o mesmo download.
        $this->assertStringContainsString($fields('2026-10-01', '2026-10-31') . '<button type="submit" class="nfse-fech__link">', $html);
        $this->assertStringContainsString($fields('2026-09-01', '2026-09-30') . '<button type="submit" class="nfse-fech__link">', $html);
        $this->assertStringContainsString('Outubro/2026</button>', $html);
        $this->assertStringContainsString('Setembro/2026</button>', $html);
        $this->assertSame(3, substr_count($html, 'value="relatoriosExportZip"'));

        // Os atalhos da aba Emitidas montam os parâmetros pelo mesmo método (sem filtro de fatura).
        $this->assertSame([
            'tab' => 'emitidas',
            'invoiceid' => '',
            'data_inicial' => '2026-11-01',
            'data_final' => '2026-11-30',
            'status' => 'EMITIDA,CANCELADA',
            'cliente' => '',
            'zip_layout' => 'competencia',
        ], ReportsController::competenciaZipParams('2026-11-01', '2026-11-30'));
        $this->assertSame('nfse_xml_112026.zip', ReportsController::competenciaZipFilename('2026-11-01'));

        // Ordem: a faixa é o primeiro bloco; depois o título com o período (chips e Personalizado); depois os 6 cards.
        $fech = strpos($html, '<section class="nfse-card nfse-fech"');
        $head = strpos($html, '<div class="nfse-resumo__head">');
        $grid = strpos($html, '<div class="nfse-resumo__grid">');
        $this->assertSame(strlen('<div class="nfse-ui nfse-page nfse-resumo">'), $fech);
        $this->assertGreaterThan($fech, $head);
        $this->assertGreaterThan($head, strpos($html, 'Resumo de dezembro de 2026'));
        $this->assertGreaterThan($head, strpos($html, '<summary class="nfse-chip">Personalizado</summary>'));
        $this->assertGreaterThan(strpos($html, 'Personalizado</summary>'), $grid);
    }

    public function testBancoVazioMostraEstadoVazioEMantemOBotao(): void
    {
        $source = new ReportsSummaryRepository(static fn (): array => []);
        $data = (new ReportsSummaryService($source))->build(ReportsSummaryService::resolvePeriod([], self::TODAY), self::TODAY);
        $this->assertSame(0, $data['fechamento']['total']);

        $html = ReportsSummaryView::render($data, 'tok', self::TODAY);
        $this->assertStringContainsString('Nenhuma nota emitida em novembro. O ZIP sai sem XMLs.', $html);
        $this->assertStringNotContainsString('Valor das notas emitidas', $html);
        $this->assertStringContainsString('Baixar ZIP de novembro</button>', $html);
        $this->assertStringContainsString('<code class="nfse-fech__file">nfse_xml_112026.zip</code>', $html);
        $this->assertStringContainsString('XMLs das 0 notas e dos 0 cancelamentos, em pastas', $html);
    }

    /** @return array<string, mixed> os 6 cards sem dados */
    private static function emptyCards(): array
    {
        $data = self::build(new SpyReportsSummarySource(), self::TODAY);
        unset($data['period'], $data['fechamento']);

        return $data;
    }
}
