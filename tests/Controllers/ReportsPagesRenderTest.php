<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Controllers;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Tests\Views\ReportsPageTest;
use OpenNfse\Views\ReportsNav;
use OpenNfse\Views\ReportsPage;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * As 6 páginas internas de Relatórios desenhadas com o stub do Capsule: cabeçalho, abas internas e card
 * de filtros padronizados, links sem ação nem paginação e os itens novos de cada página.
 */
final class ReportsPagesRenderTest extends TestCase
{
    protected function setUp(): void
    {
        Capsule::reset();
        $_GET = $_REQUEST = $_POST = [];
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        $_GET = $_REQUEST = $_POST = [];
    }

    /** @param array<string, string> $query */
    public static function render(string $tab, array $query = []): string
    {
        $_GET = $_REQUEST = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => $tab] + $query;
        $method = ReportsController::TAB_METHODS[$tab];
        ob_start();
        try {
            (new ReportsController())->{$method}(true);
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** "Dezembro 2026": rótulo do seletor no mês atual. */
    private static function currentMonthLabel(): string
    {
        return \OpenNfse\Views\Dashboard\DashboardPeriod::monthName((int) date('n')) . ' ' . date('Y');
    }

    /** @return array<string, array{0: string, 1: string}> aba => [aba, página] */
    public static function tabs(): array
    {
        $out = [];
        foreach (ReportsNav::GROUPS as $page => $group) {
            foreach (array_keys($group['tabs']) as $tab) {
                $out[$tab] = [$tab, $page];
            }
        }

        return $out;
    }

    /** @dataProvider tabs */
    public function testCabecalhoAbasEFiltrosPadronizados(string $tab, string $page): void
    {
        $html = self::render($tab);

        $this->assertSame(1, substr_count($html, '<div class="nfse-relpage__head">'), 'cabeçalho');
        $this->assertStringContainsString('<h2 class="nfse-relpage__title" id="nfse-rel-secao">' . htmlspecialchars(ReportsPage::PAGES[$page]['title'], ENT_QUOTES, 'UTF-8') . '</h2>', $html);
        $this->assertStringContainsString('<div class="nfse-relpage__period">', $html);
        $this->assertSame(1, substr_count($html, '<nav class="nfse-card nfse-reltabs"'), 'abas internas');
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'class="nfse-reltabs__item"'));
        $this->assertSame(1, substr_count($html, '<section class="nfse-card nfse-filterbar nfse-relfilter"'), 'card de filtros');
        $this->assertStringContainsString('>Limpar</a>', $html);
        // A ordem é sempre cabeçalho, abas, filtros.
        $this->assertLessThan(strpos($html, 'nfse-reltabs'), strpos($html, 'nfse-relpage__head'));
        $this->assertLessThan(strpos($html, 'nfse-relfilter'), strpos($html, 'nfse-reltabs'));
    }

    /** @dataProvider tabs */
    public function testAbasInternasDasAbasAgrupadasApontamParaAsOriginais(string $tab, string $page): void
    {
        $tabs = array_keys(ReportsNav::GROUPS[$page]['tabs']);
        if (count($tabs) < 2) {
            $this->assertCount(1, $tabs);
            return;
        }
        $html = self::render($tab, ['data_inicial' => '2026-11-01', 'data_final' => '2026-11-30', 'mes' => '2026-11']);
        preg_match('/<nav class="nfse-card nfse-reltabs".*?<\/nav>/s', $html, $m);
        $hrefs = ReportsPageTest::hrefs($m[0]);

        $this->assertSame($tabs, array_map(static fn (string $h): string => ReportsPageTest::queryOf($h)['tab'], $hrefs));
        $this->assertMatchesRegularExpression('/tab=' . $tab . '[^"]*" aria-current="page"/', $m[0]);
    }

    /** @dataProvider tabs */
    public function testNenhumLinkLevaAcaoNemPaginacao(string $tab): void
    {
        $html = self::render($tab, [
            'mes' => '2026-11', 'run_id' => '42', 'page' => '2', 'per_page' => '100', 'dps_page' => '2', 'gap_page' => '3',
            'sync_nsu' => '1', 'token' => 'abc',
        ]);

        foreach (ReportsPageTest::hrefs($html) as $href) {
            if (!str_contains($href, 'action=relatorios')) {
                continue;
            }
            $query = ReportsPageTest::queryOf($href);
            if (isset($query['page']) || isset($query['dps_page']) || isset($query['gap_page'])) {
                // Só a paginação da própria tabela leva a página.
                $this->assertSame($tab, $query['tab'], $href);
                continue;
            }
            foreach (['start_auditoria', 'sync_nsu', 'run_id', 'ajax', 'dps_audit_action', 'token'] as $key) {
                $this->assertArrayNotHasKey($key, $query, $tab . ': ' . $href);
            }
        }
    }

    public function testNotasPeriodoEExportacoes(): void
    {
        $html = self::render('emitidas', ['status' => 'EMITIDA']);

        $this->assertStringContainsString('>' . self::currentMonthLabel() . '</span>', $html);
        $this->assertStringNotContainsString('Todas as datas', $html);
        $this->assertStringContainsString('<details class="nfse-relmore" open><summary class="nfse-relmore__toggle">Mais filtros: Status</summary>', $html);
        $this->assertStringContainsString('<input type="hidden" name="action" value="relatoriosExport" />', $html);
        $this->assertStringContainsString('>Baixar XMLs do período (ZIP)</button>', $html);
        $this->assertSame(3, substr_count($html, '<input type="hidden" name="zip_layout" value="competencia" />'));
        $this->assertStringContainsString('<select name="per_page"', $html);

        $cancel = self::render('cancelamentos');
        $this->assertStringContainsString('aria-current="true">Todas as datas</a>', $cancel);
        $this->assertStringContainsString('>Baixar XMLs (ZIP)</button>', $cancel);
    }

    private static function falhasRows(): void
    {
        Capsule::$rows['mod_opennfse_notas as n'] = [
            (object) ['invoiceid' => 101, 'nota_status' => 'REJEITADA', 'data' => '2026-12-15 10:00:00', 'erro' => 'E0712 rejeitada', 'companyname' => 'Padaria'],
            (object) ['invoiceid' => 102, 'nota_status' => 'ERRO', 'data' => '2026-12-14 10:00:00', 'erro' => 'HTTP 500', 'companyname' => 'Studio'],
        ];
        Capsule::$rows['mod_opennfse_queue as q'] = [
            (object) ['invoiceid' => 103, 'data' => '2026-12-16 10:00:00', 'erro' => 'Tempo esgotado', 'companyname' => 'Mercado'],
            (object) ['invoiceid' => 101, 'data' => '2026-12-13 10:00:00', 'erro' => 'fila', 'companyname' => 'Padaria'],
        ];
    }

    public function testFalhasSeparaErroNaApiERejeitadas(): void
    {
        self::falhasRows();
        $html = self::render('falhas');

        $this->assertStringContainsString('<span class="nfse-reltabs__label">Todas</span><span class="nfse-badge nfse-badge--danger">3</span>', $html);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Erro na API</span><span class="nfse-badge nfse-badge--neutro">2</span>', $html);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Rejeitadas</span><span class="nfse-badge nfse-badge--neutro">1</span>', $html);
        $this->assertStringContainsString('aria-current="true">Todas as datas</a>', $html);
        $this->assertStringContainsString('<div class="nfse-relkpi__label">Mais antiga</div><div class="nfse-relkpi__value">14/12</div><div class="nfse-relkpi__sub">fatura #102</div>', $html);
        $this->assertSame(1, substr_count($html, '>Rejeitada</span>'));
        $this->assertSame(2, substr_count($html, '>Erro na API</span></td>'));
        $this->assertStringContainsString('<span class="nfse-reltabs__desc">Erro técnico, falha de envio ou validação antes do envio</span>', $html);
        $this->assertStringContainsString('falha de envio ou validação local antes do envio', $html);
        $this->assertStringContainsString('<details class="nfse-card nfse-relfold"><summary class="nfse-relfold__summary"><span class="nfse-relfold__title">Regra desta lista</span>', $html);

        self::falhasRows();
        $rejeitadas = self::render('falhas', ['visao' => 'rejeitadas', 'cliente' => 'Pad']);
        $this->assertStringContainsString('invoices.php?action=edit&amp;id=101', $rejeitadas);
        $this->assertStringNotContainsString('invoices.php?action=edit&amp;id=103', $rejeitadas);
        $this->assertStringContainsString('<input type="hidden" name="visao" value="rejeitadas" />', $rejeitadas);
        $this->assertMatchesRegularExpression('/tab=falhas&amp;visao=rejeitadas&amp;cliente=Pad" aria-current="page"/', $rejeitadas);
    }

    public function testPagasSemNfseTemClienteECsv(): void
    {
        $html = self::render('auditoria', ['cliente' => 'Ana', 'data_inicial' => '2026-10-05', 'data_final' => '2026-10-20']);

        $this->assertStringContainsString('<input type="text" name="cliente" value="Ana"', $html);
        preg_match('/<form class="nfse-inline-form" method="post"[^>]*>(?:(?!<\/form>).)*relatoriosExport(?:(?!<\/form>).)*<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'botão Exportar CSV');
        $this->assertStringContainsString('<input type="hidden" name="tab" value="auditoria" />', $m[0]);
        $this->assertStringContainsString('<input type="hidden" name="cliente" value="Ana" />', $m[0]);
        $this->assertStringContainsString('<input type="hidden" name="data_inicial" value="2026-10-05" />', $m[0]);
        $this->assertStringContainsString('<input type="hidden" name="data_final" value="2026-10-20" />', $m[0]);
        $this->assertStringContainsString('>Exportar CSV</button>', $m[0]);
        $this->assertStringContainsString('aria-current="true">Personalizado</summary>', $html);

        // Link antigo com mes: o mês inteiro.
        $mes = self::render('auditoria', ['mes' => '2026-10']);
        $this->assertStringContainsString('Período · 01/10 a 31/10/2026', $mes);
    }

    public function testPagasSemNfseFiltraPorCliente(): void
    {
        (new ReportRepository())->summaryAuditoriaInvoices(['cliente' => '42', 'gateways' => ['pix']]);

        $this->assertContains(['c.id' => 42], Capsule::$wheres['tblinvoices as i'] ?? []);
    }

    public function testNfseDeFaturaNaoPagaAbreNoMesAtualComTodasAsDatas(): void
    {
        $today = date('Y-m-d');
        $html = self::render('nfse_nao_pagas');

        $this->assertStringContainsString('>' . self::currentMonthLabel() . '</span>', $html);
        $this->assertStringContainsString('<input type="hidden" name="data_inicial" value="' . date('Y-m-01') . '" />', $html);
        $this->assertStringContainsString('<input type="hidden" name="data_final" value="' . $today . '" />', $html);
        $this->assertStringContainsString('tab=nfse_nao_pagas&amp;periodo=todas">Todas as datas</a>', $html);

        $todas = self::render('nfse_nao_pagas', ['periodo' => 'todas']);
        $this->assertStringContainsString('aria-current="true">Todas as datas</a>', $todas);
        $this->assertStringContainsString('<input type="hidden" name="data_inicial" value="" />', $todas);
        $this->assertStringContainsString('<input type="hidden" name="periodo" value="todas" />', $todas);
        // As duas abas levam o mesmo período.
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=auditoria&amp;periodo=todas"', $todas);
    }

    public function testHistoricoTemAbasPorTipoNoMesEscolhido(): void
    {
        // Primeira linha: a consulta sem tipo (abas); a segunda só casa com tipo_registro=CANCELAMENTO (KPIs).
        Capsule::$rows['mod_opennfse_notas_history as h'] = [
            (object) ['h.tipo_registro' => 'TODOS', 'total_docs' => 9, 'total_emissoes' => 7, 'total_cancelamentos' => 2, 'total_snapshots' => 0],
            (object) ['h.tipo_registro' => 'CANCELAMENTO', 'total_docs' => 2, 'total_emissoes' => 0, 'total_cancelamentos' => 2, 'total_snapshots' => 0],
        ];
        $html = self::render('historico_fiscal', ['mes' => '2026-10', 'tipo_registro' => 'CANCELAMENTO', 'invoiceid' => '55', 'page' => '2']);

        preg_match('/<nav class="nfse-card nfse-reltabs".*?<\/nav>/s', $html, $m);
        $queries = array_map([ReportsPageTest::class, 'queryOf'], ReportsPageTest::hrefs($m[0]));
        $this->assertSame(['', 'EMISSAO', 'CANCELAMENTO', 'SNAPSHOT'], array_map(static fn (array $q): string => $q['tipo_registro'] ?? '', $queries));
        foreach ($queries as $q) {
            $this->assertSame('2026-10', $q['mes']);
            $this->assertSame('55', $q['invoiceid']);
            $this->assertArrayNotHasKey('page', $q);
        }
        $this->assertMatchesRegularExpression('/tipo_registro=CANCELAMENTO[^"]*" aria-current="page"/', $m[0]);
        $this->assertStringContainsString('<span class="nfse-periodnav__label" title="Mês de referência: Outubro 2026">Outubro 2026</span>', $html);
        $this->assertStringContainsString('Consulta: este relatório não tem exportação', $html);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Cancelamentos</span><span class="nfse-badge nfse-badge--cancelada">2</span>', $html);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Todos</span><span class="nfse-badge nfse-badge--neutro">9</span>', $html);
        // KPIs seguem o tipo filtrado.
        $this->assertMatchesRegularExpression('/Documentos no período<\/div><div class="nfse-relkpi__value">2</', $html);
        $this->assertMatchesRegularExpression('/Emissões<\/div><div class="nfse-relkpi__value[^"]*">0</', $html);
    }

    public function testPastaDeXmlsNaoLeODiscoNaAbaDps(): void
    {
        ReportsController::$xmlAuditDiskReads = 0;
        $dps = self::render('auditoria_api_dps', ['mes' => '2026-11']);

        $this->assertSame(0, ReportsController::$xmlAuditDiskReads, 'a aba DPS não pode ler a pasta de XMLs');
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Pasta de XMLs</span><span class="nfse-badge nfse-badge--neutro">Manual</span>', $dps);

        $xml = self::render('xml_auditoria', ['mes' => '2026-11']);
        $this->assertSame(1, ReportsController::$xmlAuditDiskReads);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Pasta de XMLs</span><span class="nfse-badge nfse-badge--ok">OK</span>', $xml);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">DPS × API</span><span class="nfse-badge nfse-badge--neutro">Sem execução</span>', $xml);
    }

    public function testAuditoriaDpsSoComecaComAcaoExplicita(): void
    {
        Capsule::$rows['mod_opennfse_dps_audit_runs'] = [(object) [
            'id' => 14, 'audit_month' => '2026-11', 'status' => 'done', 'finished_at' => '2026-12-02 10:00:00',
            'total_items' => 132, 'processed_items' => 132, 'ok_count' => 132, 'gap_count' => 0,
        ]];
        $html = self::render('auditoria_api_dps', ['mes' => '2026-11']);

        $this->assertStringContainsString('<span class="nfse-reltabs__label">DPS × API</span><span class="nfse-badge nfse-badge--ok">OK</span>', $html);
        $this->assertStringContainsString('Execução #14 em 02/12 · 132 de 132 DPS conferidas', $html);
        $this->assertStringContainsString('<input type="hidden" name="run_id" value="14" />', $html);
        // Início só pelo botão (form GET com start_auditoria=1); nenhum link leva start_auditoria.
        $this->assertSame(1, substr_count($html, '<input type="hidden" name="start_auditoria" value="1" />'));
        $this->assertStringContainsString('>Iniciar auditoria assíncrona</button>', $html);
        foreach (ReportsPageTest::hrefs($html) as $href) {
            $this->assertStringNotContainsString('start_auditoria', $href);
        }
        // Sem execução pendente, a página não continua lotes sozinha.
        $this->assertStringNotContainsString('dps_audit_action', $html);
        $this->assertStringContainsString('id="dps-audit-progress-bar"', $html);
        $this->assertStringContainsString('<div class="nfse-relpage__eyebrow">DPS × API · execução #14 (02/12)</div>', $html);
        // Ordem antiga das tabelas e botão no bloco da execução, fora das tabelas.
        $dps = strpos($html, '>DPS conferidas na API</h3>');
        $gap = strpos($html, '>Lacunas na sequência DPS</h3>');
        $button = strpos($html, 'name="start_auditoria"');
        $this->assertNotFalse($dps);
        $this->assertNotFalse($gap);
        $this->assertLessThan($gap, $dps);
        $this->assertGreaterThan(strpos($html, 'id="dps-audit-progress-text"'), $button);
        $this->assertLessThan($dps, $button);
        $this->assertStringNotContainsString('name="start_auditoria"', substr($html, $dps));
    }

    public function testLogsAgrupaTiposEContaErros(): void
    {
        Capsule::$rows['mod_opennfse_logs'] = [
            (object) ['tipo' => 'ALERTA_RESUMO', 'total' => 3],
            (object) ['tipo' => 'CANCELAMENTO_OK', 'total' => 1],
            (object) ['tipo' => 'DANFSE_PDF_ERROR', 'total' => 1],
            (object) ['tipo' => 'EMISSAO_OK', 'total' => 5],
            (object) ['tipo' => 'QUEUE_ERROR', 'total' => 2],
        ];
        Capsule::$rows['mod_opennfse_logs as l'] = [
            (object) ['id' => 812, 'tipo' => 'QUEUE_ERROR', 'created_at' => '2026-12-15 14:03:00', 'invoiceid' => 1201],
        ];
        $html = self::render('logs', ['grupo' => 'fila', 'page' => '3']);

        preg_match('/<nav class="nfse-card nfse-reltabs".*?<\/nav>/s', $html, $m);
        $queries = array_map([ReportsPageTest::class, 'queryOf'], ReportsPageTest::hrefs($m[0]));
        $this->assertSame(['', 'emissao', 'cancelamento', 'email_pdf', 'fila'], array_map(static fn (array $q): string => $q['grupo'] ?? '', $queries));
        foreach ($queries as $q) {
            $this->assertSame('logs', $q['tab']);
            $this->assertArrayNotHasKey('page', $q);
        }
        $badges = [];
        preg_match_all('/<span class="nfse-reltabs__label">([^<]+)<\/span><span class="nfse-badge[^"]*">(\d+)<\/span>/', $m[0], $b, PREG_SET_ORDER);
        foreach ($b as $x) {
            $badges[$x[1]] = (int) $x[2];
        }
        $this->assertSame(['Todos' => 12, 'Emissão' => 5, 'Cancelamento' => 1, 'E-mail e PDF' => 1, 'Fila' => 2], $badges);
        $this->assertMatchesRegularExpression('/grupo=fila" aria-current="page"/', $m[0]);
        $this->assertStringContainsString('<input type="hidden" name="grupo" value="fila" />', $html);
        $this->assertStringContainsString('<summary', $html);
        $this->assertStringContainsString('name="tipo"', $html);
        // Registros de erro: QUEUE_ERROR + DANFSE_PDF_ERROR.
        $this->assertMatchesRegularExpression('/Registros de erro<\/div><div class="nfse-relkpi__value nfse-relkpi__value--danger">3</', $html);
        $this->assertStringContainsString('#812 · fatura #1201 · QUEUE_ERROR', $html);
        $this->assertStringContainsString('aria-current="true">Todas as datas</a>', $html);
        $this->assertStringContainsString('Exibindo <b>1–1</b> de <b>1</b> logs', $html);

        // Com tipo exato, as contagens dos grupos não batem com a lista e somem.
        $tipo = self::render('logs', ['tipo' => 'QUEUE_ERROR']);
        preg_match('/<nav class="nfse-card nfse-reltabs".*?<\/nav>/s', $tipo, $m);
        $this->assertStringNotContainsString('nfse-badge', $m[0]);
    }

    public function testLogsTipoExatoListaTodosOsTiposNoPeriodo(): void
    {
        // Linhas sem id: a faixa do período sai vazia (sem contagens), mas o filtro lista todos os tipos distintos.
        Capsule::$rows['mod_opennfse_logs'] = [
            (object) ['tipo' => 'CONSULTA_FALHA_TEMPORARIA'],
            (object) ['tipo' => 'EMISSAO_OK'],
            (object) ['tipo' => 'UPDATER_VERIFY_FAIL'],
        ];
        $html = self::render('logs', ['periodo' => 'mes_atual']);

        foreach (['CONSULTA_FALHA_TEMPORARIA', 'EMISSAO_OK', 'UPDATER_VERIFY_FAIL'] as $tipo) {
            $this->assertStringContainsString('<option value="' . $tipo . '">' . $tipo . '</option>', $html);
        }
        $this->assertStringContainsString('tipos com ERRO, ERROR, FALHA ou FAIL', $html);
    }

    public function testLogsSemDataInicialNaoProcuraOInicio(): void
    {
        Capsule::$rows['mod_opennfse_logs'] = [(object) ['id' => 50]];
        $repo = new LogRepository();

        // Sem data inicial, nenhum limite inferior: a consulta do "antes" (que devolveria 50) não roda.
        $this->assertSame([0, 50], $repo->periodIdRange('', '2026-12-31'));
        $this->assertSame([50, 50], $repo->periodIdRange('2026-12-01', '2026-12-31'));
    }

    public function testGruposDeLogsPorPrefixo(): void
    {
        $this->assertSame('emissao', LogRepository::groupOf('DPS_ID_RESERVADO'));
        $this->assertSame('emissao', LogRepository::groupOf('REEMISSAO_OK'));
        $this->assertSame('emissao', LogRepository::groupOf('CONSULTA_CHAVE'));
        $this->assertSame('cancelamento', LogRepository::groupOf('CANCELAMENTO_ERRO'));
        $this->assertSame('email_pdf', LogRepository::groupOf('EMAIL_ENVIADO'));
        $this->assertSame('email_pdf', LogRepository::groupOf('DANFSE_PDF_ERROR'));
        $this->assertSame('fila', LogRepository::groupOf('QUEUE_ERROR'));
        $this->assertSame('', LogRepository::groupOf('NFSE_ALERTA_ERRO'));
        $this->assertTrue(LogRepository::isErrorType('NFSE_ALERTA_ERRO'));
        $this->assertTrue(LogRepository::isErrorType('QUEUE_ERROR'));
        $this->assertTrue(LogRepository::isErrorType('CONSULTA_FALHA_TEMPORARIA'));
        $this->assertTrue(LogRepository::isErrorType('UPDATER_VERIFY_FAIL'));
        $this->assertFalse(LogRepository::isErrorType('NOTA_FALHA_RESOLVIDA'));
        $this->assertFalse(LogRepository::isErrorType('ERRORS_SEEN'));
        $this->assertFalse(LogRepository::isErrorType('EMISSAO_OK'));
        $this->assertSame('', ReportsController::logsGrupo('inexistente'));

        $q = new class {
            /** @var array<int, array{0: string, 1: string, 2: string}> */
            public array $likes = [];

            public function where(...$a): self
            {
                if ($a[0] instanceof \Closure) {
                    $a[0]($this);
                } else {
                    $this->likes[] = $a;
                }

                return $this;
            }

            public function orWhere(...$a): self
            {
                $this->likes[] = $a;

                return $this;
            }
        };
        LogRepository::applyGroupFilter($q, 'email_pdf');
        $this->assertSame([['l.tipo', 'like', 'EMAIL\\_%'], ['l.tipo', 'like', 'DANFSE\\_%']], $q->likes);
    }

    /** @return array<string, array{0: string}> */
    public static function abasComLimparPadrao(): array
    {
        return ['emitidas' => ['emitidas'], 'falhas' => ['falhas'], 'logs' => ['logs'], 'auditoria' => ['auditoria'], 'nfse_nao_pagas' => ['nfse_nao_pagas']];
    }

    /** @dataProvider abasComLimparPadrao */
    public function testLimparVoltaAoPadraoDaAbaSemPeriodo(string $tab): void
    {
        $html = self::render($tab, ['data_inicial' => '2026-10-05', 'data_final' => '2026-10-20', 'cliente' => 'Ana', 'visao' => 'rejeitadas', 'grupo' => 'fila']);

        $this->assertStringContainsString('<a class="nfse-btn nfse-btn--ghost" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=' . $tab . '">Limpar</a>', $html);
    }

    public function testFalhaTipo(): void
    {
        $this->assertSame('rejeitadas', ReportRepository::falhaTipo(['origem' => 'nota', 'nota_status' => 'REJEITADA']));
        $this->assertSame('erro_api', ReportRepository::falhaTipo(['origem' => 'nota', 'nota_status' => 'ERRO']));
        $this->assertSame('erro_api', ReportRepository::falhaTipo(['origem' => 'fila']));
        $this->assertSame('erro_api', ReportRepository::falhaTipo(['nota_status' => 'REJEITADA']));
        $this->assertSame('', ReportsController::falhasVisao('xpto'));
        $this->assertSame('rejeitadas', ReportsController::falhasVisao(' rejeitadas '));
    }
}
