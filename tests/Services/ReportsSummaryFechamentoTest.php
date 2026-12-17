<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Repositories\ReportsSummaryRepository;
use OpenNfse\Services\FiscalDocumentReportService;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Views\ReportsFechamento;
use OpenNfse\Views\ReportsSummaryView;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;
use WHMCS\Database\CapsuleConnectionStub;
use WHMCS\Database\CapsuleQueryStub;

/** Fechamento de Relatórios (chip e painel do submenu): último mês fechado e ZIP por competência. */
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

        $html = ReportsFechamento::render(self::build(self::spyComNotas(), '2027-01-05')['fechamento'], null, 'tok', 1, true);
        $this->assertStringContainsString('<span class="nfse-fechchip__label">Fechamento dez/26</span>', $html);
        $this->assertStringContainsString('Fechamento de dezembro/2026', $html);
        $this->assertStringContainsString('<input type="hidden" name="data_inicial" value="2026-12-01" /><input type="hidden" name="data_final" value="2026-12-31" />', $html);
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

        $html = ReportsFechamento::render($card, null, 'tok', 1, true);
        // 4 números em fundo branco: Emitidas, Valor emitido, Canceladas e Valor cancelado.
        $this->assertStringContainsString('<span class="nfse-fechpanel__kpilabel">Emitidas</span><span class="nfse-fechpanel__kpivalue nfse-num">7</span><span class="nfse-fechpanel__kpisub">4 válidas · 1 para estrangeiros</span>', $html);
        $this->assertStringContainsString('<span class="nfse-fechpanel__kpilabel">Valor emitido</span><span class="nfse-fechpanel__kpivalue nfse-num">R$ 1.090,00</span>', $html);
        $this->assertStringContainsString('<span class="nfse-fechpanel__kpilabel">Canceladas</span><span class="nfse-fechpanel__kpivalue nfse-num">3</span>', $html);
        $this->assertStringContainsString('<span class="nfse-fechpanel__kpilabel">Valor cancelado</span><span class="nfse-fechpanel__kpivalue nfse-num">R$ 680,00</span>', $html);
        $this->assertStringContainsString('title="XMLs das 7 notas e dos 3 cancelamentos, em pastas: nfse_xml_112026.zip"', $html);
        $this->assertStringContainsString('<span class="nfse-fechpanel__info" title="Competência = mês da data de emissão da nota. Só XML, sem PDF.">', $html);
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

    private static function spyComNotas(): SpyReportsSummarySource
    {
        $spy = new SpyReportsSummarySource();
        $spy->competencia = ['total' => 3, 'canceladas' => 1, 'estrangeiras' => 0, 'valor_emitidas' => 300.0, 'valor_canceladas' => 100.0];

        return $spy;
    }

    public function testBotaoEnviaOsMesmosParametrosDosAtalhosDaAbaEmitidas(): void
    {
        $html = ReportsFechamento::render(self::build(self::spyComNotas(), self::TODAY)['fechamento'], null, 'tok', 1, true);

        $fields = static function (string $start, string $end): string {
            return '<input type="hidden" name="module" value="OpenNfse" /><input type="hidden" name="action" value="relatoriosExportZip" />'
                . '<input type="hidden" name="token" value="tok" /><input type="hidden" name="tab" value="emitidas" />'
                . '<input type="hidden" name="invoiceid" value="" /><input type="hidden" name="data_inicial" value="' . $start . '" />'
                . '<input type="hidden" name="data_final" value="' . $end . '" /><input type="hidden" name="status" value="EMITIDA,CANCELADA" />'
                . '<input type="hidden" name="cliente" value="" /><input type="hidden" name="zip_layout" value="competencia" />';
        };
        // Pendente: botão primário. O atalho do chip (formulário escondido) manda exatamente os mesmos campos.
        $this->assertStringContainsString('<form class="nfse-inline-form" data-fech-download method="post" action="addonmodules.php">' . $fields('2026-11-01', '2026-11-30') . '<button type="submit" class="nfse-btn nfse-btn--primary" title="', $html);
        $this->assertStringContainsString('Baixar ZIP de novembro</button>', $html);
        $this->assertStringStartsWith('<form id="nfse-fech-dl" class="nfse-fechchip__form" method="post" action="addonmodules.php" data-fech-download hidden>' . $fields('2026-11-01', '2026-11-30') . '</form>', $html);
        $this->assertStringContainsString('<button type="submit" form="nfse-fech-dl" class="nfse-fechchip__dl"', $html);
        // Rodapé: "Meses anteriores", com o mesmo download.
        $this->assertStringContainsString('<span>Meses anteriores</span>', $html);
        $this->assertStringContainsString($fields('2026-10-01', '2026-10-31') . '<button type="submit" class="nfse-fechpanel__link">', $html);
        $this->assertStringContainsString($fields('2026-09-01', '2026-09-30') . '<button type="submit" class="nfse-fechpanel__link">', $html);
        $this->assertStringContainsString('Outubro/2026</button>', $html);
        $this->assertStringContainsString('Setembro/2026</button>', $html);
        $this->assertSame(4, substr_count($html, 'value="relatoriosExportZip"'));

        // Baixado: o botão do painel vira secundário.
        $done = ReportsFechamento::render(self::build(self::spyComNotas(), self::TODAY)['fechamento'], ['at' => '2026-12-03 09:14:00', 'admin_id' => 1, 'admin' => 'Ana', 'documentos' => 3], 'tok', 1, true);
        $this->assertStringContainsString($fields('2026-11-01', '2026-11-30') . '<button type="submit" class="nfse-btn" title="', $done);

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

        // Ordem no Resumo: submenu (com o Fechamento), card do período (Hoje, 7 dias, Personalizado), 6 cards.
        $resumo = ReportsSummaryView::render(self::build(new SpyReportsSummarySource(), self::TODAY), 'tok', self::TODAY, '<!--nav-->');
        $period = strpos($resumo, '<section class="nfse-card nfse-relperiod"');
        $grid = strpos($resumo, '<div class="nfse-resumo__grid">');
        $this->assertSame(strlen('<div class="nfse-ui nfse-page nfse-resumo">'), strpos($resumo, '<!--nav-->'));
        $this->assertSame(strlen('<div class="nfse-ui nfse-page nfse-resumo"><!--nav-->'), $period);
        $this->assertGreaterThan($period, strpos($resumo, '<summary class="nfse-chip">Personalizado</summary>'));
        $this->assertGreaterThan(strpos($resumo, 'Personalizado</summary>'), $grid);
        $this->assertStringNotContainsString('relatoriosExportZip', $resumo);
    }

    public function testBancoVazioDizQueNaoHaNotasEDesligaODownload(): void
    {
        $source = new ReportsSummaryRepository(static fn (): array => []);
        $data = (new ReportsSummaryService($source))->build(ReportsSummaryService::resolvePeriod([], self::TODAY), self::TODAY);
        $this->assertSame(0, $data['fechamento']['total']);

        $html = ReportsFechamento::render($data['fechamento'], null, 'tok', 1, true);
        // Sem nota no mês não há XML: o botão vira "Sem notas neste mês", desligado, e o atalho do chip também.
        $this->assertStringContainsString('Nenhuma nota emitida em novembro: não há XML para baixar.', $html);
        $this->assertStringNotContainsString('O ZIP sai sem XMLs', $html);
        $this->assertStringContainsString('<div class="nfse-fechpanel__sub">Sem notas neste mês</div>', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="nfse-btn" disabled title="Nenhuma nota emitida em novembro\.">.*?Sem notas neste mês</button>#', $html);
        $this->assertStringNotContainsString('Baixar ZIP de novembro</button>', $html);
        $this->assertStringContainsString('<button type="submit" form="nfse-fech-dl" class="nfse-fechchip__dl" disabled', $html);
    }
}
