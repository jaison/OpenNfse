<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Repositories\ReportsSummaryRepository;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Views\ReportsSummaryView;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class ReportsSummaryServiceTest extends TestCase
{
    private const TODAY = '2026-12-16';

    /** @var array<string, mixed> */
    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->getBackup = $_GET;
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        $_GET = $this->getBackup;
        Capsule::reset();
    }

    /** @return array{periodo: string, start: string, end: string, month: string} */
    private static function period(array $query): array
    {
        return ReportsSummaryService::resolvePeriod($query, self::TODAY);
    }

    // Período

    public function testPeriodoPadraoEhOMesAtualAteHoje(): void
    {
        $this->assertSame(['periodo' => 'mes_atual', 'start' => '2026-12-01', 'end' => '2026-12-16', 'month' => '2026-12'], self::period([]));
        $this->assertSame('mes_atual', self::period(['periodo' => 'mes_atual'])['periodo']);
        $this->assertSame('mes_atual', self::period(['periodo' => 'xpto'])['periodo']);
    }

    public function testMesAnterior(): void
    {
        $this->assertSame(['periodo' => 'mes_anterior', 'start' => '2026-11-01', 'end' => '2026-11-30', 'month' => '2026-11'], self::period(['periodo' => 'mes_anterior']));
    }

    public function testPersonalizado(): void
    {
        $p = self::period(['periodo' => 'personalizado', 'data_inicial' => '2026-11-05', 'data_final' => '2026-11-20']);
        $this->assertSame(['periodo' => 'personalizado', 'start' => '2026-11-05', 'end' => '2026-11-20', 'month' => '2026-11'], $p);

        // Datas invertidas são trocadas; inválidas caem no mês atual.
        $this->assertSame('2026-11-05', self::period(['periodo' => 'personalizado', 'data_inicial' => '2026-11-20', 'data_final' => '2026-11-05'])['start']);
    }

    public function testFiltrosQueVoltamDeUmaAbaPeloSubmenu(): void
    {
        // Datas da aba Emitidas no padrão (mês atual até hoje) voltam a ser "Mês atual".
        $this->assertSame('mes_atual', self::period(['data_inicial' => '2026-12-01', 'data_final' => '2026-12-16'])['periodo']);
        $this->assertSame('mes_atual', self::period(['data_inicial' => '2026-12-01', 'data_final' => '2026-12-31'])['periodo']);
        $this->assertSame('2026-12-16', self::period(['data_inicial' => '2026-12-01', 'data_final' => '2026-12-31'])['end']);
        $this->assertSame('mes_anterior', self::period(['data_inicial' => '2026-11-01', 'data_final' => '2026-11-30'])['periodo']);
        // Abas mensais levam só mes.
        $this->assertSame('mes_anterior', self::period(['mes' => '2026-11'])['periodo']);
        $this->assertSame(['periodo' => 'personalizado', 'start' => '2026-09-01', 'end' => '2026-09-30', 'month' => '2026-09'], self::period(['mes' => '2026-09']));
        $this->assertSame('mes_atual', self::period(['mes' => 'lixo'])['periodo']);
    }

    public function testTitulosERotulos(): void
    {
        $this->assertSame('Resumo de dezembro de 2026', ReportsSummaryService::title(self::period([])));
        $this->assertSame('Resumo de novembro de 2026', ReportsSummaryService::title(self::period(['periodo' => 'mes_anterior'])));
        $this->assertSame('Resumo de 05/11 a 20/11/2026', ReportsSummaryService::title(self::period(['periodo' => 'personalizado', 'data_inicial' => '2026-11-05', 'data_final' => '2026-11-20'])));
        $this->assertSame('01/12 a 16/12/2026', ReportsSummaryService::rangeLabel('2026-12-01', '2026-12-16'));
        $this->assertSame('20/12/2025 a 10/01/2026', ReportsSummaryService::rangeLabel('2025-12-20', '2026-01-10'));
        $this->assertSame('16/12/2026', ReportsSummaryService::rangeLabel('2026-12-16', '2026-12-16'));
    }

    public function testBarrasPorSemana(): void
    {
        $dia = static fn (int $validas, int $canceladas = 0): array => ['validas' => $validas, 'canceladas' => $canceladas];
        $bars = ReportsSummaryService::bars('2026-12-01', '2026-12-16', [
            '2026-12-01' => $dia(10),
            '2026-12-07' => $dia(40, 8),
            '2026-12-08' => $dia(52),
            '2026-12-16' => $dia(15, 3),
            '2026-11-30' => $dia(99, 9),
        ]);

        $this->assertSame([
            ['label' => '01 a 07/12', 'value' => 58, 'validas' => 50, 'canceladas' => 8],
            ['label' => '08 a 14/12', 'value' => 52, 'validas' => 52, 'canceladas' => 0],
            ['label' => '15 e 16/12', 'value' => 18, 'validas' => 15, 'canceladas' => 3],
        ], $bars);
        $this->assertSame([['label' => '29/11 a 05/12', 'value' => 0, 'validas' => 0, 'canceladas' => 0]], ReportsSummaryService::bars('2026-11-29', '2026-12-05', []));
        $this->assertSame([['label' => '05/12', 'value' => 0, 'validas' => 0, 'canceladas' => 0]], ReportsSummaryService::bars('2026-12-05', '2026-12-05', []));
    }

    public function testBarrasPorMesEmPeriodoLongo(): void
    {
        $bars = ReportsSummaryService::bars('2026-09-15', '2026-12-16', [
            '2026-10-01' => ['validas' => 3, 'canceladas' => 1],
            '2026-12-10' => ['validas' => 2, 'canceladas' => 0],
        ]);

        $this->assertSame(['set/2026', 'out/2026', 'nov/2026', 'dez/2026'], array_column($bars, 'label'));
        $this->assertSame([0, 4, 0, 2], array_column($bars, 'value'));
        $this->assertSame([0, 1, 0, 0], array_column($bars, 'canceladas'));
    }

    // Cards

    public function testCardsComBancoVazio(): void
    {
        // Banco vazio de verdade: a fonte do controlador sobre o stub do Capsule, sem linha nenhuma.
        $source = new ReportsSummaryRepository(static fn (): array => ['paypal']);
        $data = (new ReportsSummaryService($source))->build(self::period([]));

        $this->assertSame(['total' => 0, 'truncated' => false, 'oldest' => '', 'recent' => []], $data['falhas']);
        $this->assertSame(0, $data['fatura_nfse']['divergencias']);
        $this->assertTrue($data['fatura_nfse']['has_gateways']);
        $this->assertSame(0, $data['notas']['total']);
        $this->assertSame([], $data['notas']['bars']);
        $this->assertNull($data['integridade']['last']);
        $this->assertNull($data['integridade']['month_run']);
        $this->assertSame(['total' => 0, 'recent' => []], $data['logs']);

        $html = ReportsSummaryView::render($data, 'tok', self::TODAY);
        // Sem título "Resumo de ...": o período fica no card próprio, no padrão da Dashboard.
        $this->assertStringNotContainsString('Resumo de', $html);
        $this->assertStringContainsString('<span class="nfse-periodnav__label">Dezembro 2026</span>', $html);
        $this->assertStringContainsString('Nenhuma falha aberta.', $html);
        // Textos retirados do resumo.
        $this->assertStringNotContainsString('Nenhuma divergência entre pagamento e nota', $html);
        $this->assertStringNotContainsString('Comece pelos cards', $html);
        $this->assertStringNotContainsString('É o relatório usado no fechamento contábil', $html);
        $this->assertStringContainsString('Nenhuma nota emitida ou cancelada no período.', $html);
        $this->assertStringContainsString('<span class="nfse-resumo__numtext">nenhuma conferência</span>', $html);
        $this->assertStringContainsString('Nenhuma requisição registrada no período.', $html);
        // Sem selos nem bordas coloridas: cor só no ponto e no número.
        $this->assertStringNotContainsString('nfse-badge', $html);
        $this->assertStringNotContainsString('nfse-resumo__card--', $html);
        $this->assertStringContainsString('>manual</span>', $html);
        $this->assertSame(6, substr_count($html, '<section class="nfse-card nfse-resumo__card'));
    }

    public function testSemGatewayAtivo(): void
    {
        $source = new ReportsSummaryRepository(static fn (): array => []);
        $data = (new ReportsSummaryService($source))->build(self::period([]));

        $this->assertFalse($data['fatura_nfse']['has_gateways']);
        $this->assertStringContainsString('Nenhum gateway ativo para conferir.', ReportsSummaryView::render($data, '', self::TODAY));
    }

    public function testCardsComDados(): void
    {
        $spy = new SpyReportsSummarySource();
        $spy->falhas = [
            ['invoiceid' => 10490, 'companyname' => 'Mercado Vila Nova', 'data' => '2026-12-16 09:10:00', 'erro' => 'Sem resposta da API'],
            ['invoiceid' => 10481, 'firstname' => 'Ana', 'lastname' => 'Lima', 'data' => '2026-12-15 10:00:00', 'erro' => 'E0712 <b>rejeitada</b>'],
            ['invoiceid' => 10477, 'data' => '2026-12-14 08:00:00', 'erro' => ''],
            ['invoiceid' => 10470, 'data' => '2026-12-10 08:00:00', 'erro' => 'x'],
        ];
        $spy->countFalhas = 4;
        $spy->pagas = ['has_gateways' => true, 'total' => 2, 'sample' => [10468, 10473]];
        $spy->naoPagas = ['total_notas' => 2, 'total_nao_pagas' => 1, 'total_pagas_depois' => 1, 'sample' => [['numero_nf' => '1259', 'invoiceid' => 10455]]];
        $spy->notas = ['emitidas' => 123, 'canceladas' => 5, 'valor_emitidas' => 41230.0];
        $spy->porDia = ['2026-12-02' => 58, '2026-12-09' => 52, '2026-12-15' => 13];
        $spy->ultimaDps = ['audit_month' => '2026-11', 'status' => 'done', 'finished_at' => '2026-12-02 10:00:00', 'gap_count' => 0];
        $spy->logs = ['total' => 412, 'recent' => [['id' => 9, 'tipo' => 'EMITIR', 'created_at' => '2026-12-16 14:32:00', 'invoiceid' => 10495]]];

        $data = (new ReportsSummaryService($spy))->build(self::period([]));

        $this->assertSame(4, $data['falhas']['total']);
        $this->assertSame('2026-12-10 08:00:00', $data['falhas']['oldest']);
        $this->assertCount(3, $data['falhas']['recent']);
        $this->assertContains('countFalhas', $spy->calls, 'O total vem sempre da contagem do menu do WHMCS.');
        $this->assertSame(3, $data['fatura_nfse']['divergencias']);
        $this->assertSame(128, $data['notas']['total']);
        $this->assertSame([58, 52, 13], array_column($data['notas']['bars'], 'value'));
        $this->assertSame(['month' => '2026-11', 'date' => '2026-12-02 10:00:00', 'running' => false, 'issues' => 0, 'processed' => 0, 'total' => 0], $data['integridade']['last']);
        $this->assertContains('auditoriaDpsDoMes 2026-12', $spy->calls);

        $html = ReportsSummaryView::render($data, 'tok', self::TODAY);
        $this->assertStringNotContainsString('Ação necessária', $html);
        $this->assertStringNotContainsString('Atenção', $html);
        $this->assertStringContainsString('<span class="nfse-dot nfse-dot--danger" aria-hidden="true"></span><span class="nfse-resumo__value nfse-num nfse-resumo__value--danger">4</span><span class="nfse-resumo__numtext">abertas · mais antiga 10/12</span>', $html);
        $this->assertStringContainsString('title="Mercado Vila Nova · Sem resposta da API"', $html);
        $this->assertStringContainsString('#10490 · Sem resposta da API', $html);
        $this->assertStringContainsString('title="Ana Lima · E0712 &lt;b&gt;rejeitada&lt;/b&gt;"', $html);
        $this->assertStringContainsString('#10481 · E0712 &lt;b&gt;rejeitada&lt;/b&gt;', $html);
        $this->assertStringContainsString('Corrigir falhas', $html);
        $this->assertStringContainsString('<span class="nfse-dot nfse-dot--warn" aria-hidden="true"></span><span class="nfse-resumo__value nfse-num">3</span><span class="nfse-resumo__numtext">divergências</span>', $html);
        $this->assertStringContainsString('title="#10468 e #10473"', $html);
        $this->assertStringContainsString('title="NFS-e 1259 (#10455)"', $html);
        $this->assertStringContainsString('Fatura paga após a emissão', $html);
        $this->assertStringContainsString('R$ 41.230,00', $html);
        $this->assertStringContainsString('128 notas · 5 canceladas', $html);
        $this->assertStringContainsString('01 a 07/12', $html);
        $this->assertStringContainsString('>sem divergências</span>', $html);
        $this->assertStringContainsString('última conferência · dezembro não conferido', $html);
        $this->assertStringContainsString('Em 02/12 (novembro): tudo certo.', $html);
        $this->assertStringContainsString('Conferir dezembro', $html);
        $this->assertStringContainsString('<span class="nfse-resumo__numtext">no período</span>', $html);
        $this->assertStringContainsString('Fatura #10495 · Log #9', $html);
        $this->assertStringContainsString('16/12 14:32', $html);
    }

    public function testFalhasAcimaDoLimiteUsamAContagem(): void
    {
        $spy = new SpyReportsSummarySource();
        for ($i = 0; $i < ReportsSummaryService::FALHAS_LIMIT; $i++) {
            $spy->falhas[] = ['invoiceid' => 1000 + $i, 'data' => '2026-12-01 00:00:00', 'erro' => 'x'];
        }
        $spy->countFalhas = 250;

        $data = (new ReportsSummaryService($spy))->build(self::period([]));

        $this->assertSame(250, $data['falhas']['total']);
        $this->assertTrue($data['falhas']['truncated']);
        $this->assertStringContainsString('abertas · mais antiga listada 01/12', ReportsSummaryView::render($data, '', self::TODAY));
    }

    public function testTotalDeFalhasVemSempreDaContagemDoMenu(): void
    {
        $spy = new SpyReportsSummarySource();
        $spy->falhas = [
            ['invoiceid' => 1, 'data' => '2026-12-15 10:00:00', 'erro' => 'x'],
            ['invoiceid' => 2, 'data' => '2026-12-14 10:00:00', 'erro' => 'y'],
        ];
        $spy->countFalhas = 5;

        $data = (new ReportsSummaryService($spy))->build(self::period([]));

        $this->assertContains('countFalhas', $spy->calls);
        $this->assertSame(5, $data['falhas']['total']);
        $this->assertTrue($data['falhas']['truncated']);
        $this->assertCount(2, $data['falhas']['recent']);

        // Lista e contagem iguais: a mais antiga é a última da lista.
        $spy->countFalhas = 2;
        $data = (new ReportsSummaryService($spy))->build(self::period([]));
        $this->assertSame(2, $data['falhas']['total']);
        $this->assertFalse($data['falhas']['truncated']);
        $this->assertStringContainsString('abertas · mais antiga 14/12', ReportsSummaryView::render($data, '', self::TODAY));
    }

    public function testPersonalizadoUsaOMesDaDataInicialNasAbasMensais(): void
    {
        $spy = new SpyReportsSummarySource();
        $spy->pagas = ['has_gateways' => true, 'total' => 2, 'sample' => [7, 8]];
        $spy->naoPagas = ['total_notas' => 1, 'total_nao_pagas' => 1, 'total_pagas_depois' => 0, 'sample' => []];
        $period = self::period(['periodo' => 'personalizado', 'data_inicial' => '2026-11-10', 'data_final' => '2026-12-05']);

        $data = (new ReportsSummaryService($spy))->build($period);
        $html = ReportsSummaryView::render($data, '', self::TODAY);

        // Pagas sem NFS-e: conta o mês inteiro que o link abre; NFS-e de fatura não paga: as datas, como o link.
        $this->assertContains('pagasSemNota 2026-11-01 2026-11-30', $spy->calls);
        $this->assertContains('nfseFaturaNaoPaga 2026-11-10 2026-12-05', $spy->calls);
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=auditoria&amp;mes=2026-11"', $html);
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=nfse_nao_pagas&amp;data_inicial=2026-11-10&amp;data_final=2026-12-05"', $html);
        $this->assertStringContainsString('Pagas sem nota em novembro/2026', $html);
        $this->assertStringContainsString('<span class="nfse-resumo__value nfse-num">3</span><span class="nfse-resumo__numtext">divergências</span>', $html);

        // Integridade: mesmo mês nos números e no link.
        $this->assertStringContainsString('DPS de novembro/2026 × API da Receita', $html);
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=auditoria_api_dps&amp;mes=2026-11">Conferir novembro/2026</a>', $html);

        $spy->ultimaDps = ['audit_month' => '2026-10', 'status' => 'done', 'finished_at' => '2026-11-02 10:00:00'];
        $spy->dpsPorMes['2026-11'] = ['audit_month' => '2026-11', 'status' => 'done', 'finished_at' => '2026-12-03 10:00:00'];
        $spy->calls = [];
        $html = ReportsSummaryView::render((new ReportsSummaryService($spy))->build($period), '', self::TODAY);
        $this->assertContains('auditoriaDpsDoMes 2026-11', $spy->calls);
        $this->assertStringContainsString('novembro/2026 em 03/12', $html);
    }

    public function testMesAtualEMesAnteriorNaoDizemOMes(): void
    {
        $spy = new SpyReportsSummarySource();
        $spy->pagas = ['has_gateways' => true, 'total' => 1, 'sample' => [7]];
        foreach (['mes_atual' => '2026-12', 'mes_anterior' => '2026-11'] as $periodo => $month) {
            $spy->calls = [];
            $html = ReportsSummaryView::render((new ReportsSummaryService($spy))->build(self::period(['periodo' => $periodo])), '', self::TODAY);
            $this->assertContains('pagasSemNota ' . $month . '-01 ' . (new \DateTimeImmutable($month . '-01'))->format('Y-m-t'), $spy->calls);
            $this->assertStringContainsString('>Pagas sem nota</a>', $html);
            $this->assertStringContainsString('>DPS × API da Receita</a>', $html);
            $this->assertStringContainsString('<span class="nfse-resumo__numtext">divergência</span>', $html);
        }
    }

    public function testIntegridadeComDivergenciaOuEmAndamento(): void
    {
        $spy = new SpyReportsSummarySource();
        $spy->ultimaDps = ['audit_month' => '2026-12', 'status' => 'done', 'updated_at' => '2026-12-05 10:00:00', 'chave_divergente_count' => 1, 'gap_count' => 2];
        $data = (new ReportsSummaryService($spy))->build(self::period([]));
        $html = ReportsSummaryView::render($data, '', self::TODAY);

        $this->assertNotContains('auditoriaDpsDoMes 2026-12', $spy->calls, 'A última execução já é do mês.');
        $this->assertStringContainsString('<span class="nfse-resumo__value nfse-num">05/12</span><span class="nfse-resumo__numtext">última conferência</span>', $html);
        $this->assertStringContainsString('<span class="nfse-dot nfse-dot--warn" aria-hidden="true"></span>3 divergências</span>', $html);

        $spy->ultimaDps = ['audit_month' => '2026-12', 'status' => 'running', 'created_at' => '2026-12-16 09:00:00', 'processed_items' => 10, 'total_items' => 40];
        $html = ReportsSummaryView::render((new ReportsSummaryService($spy))->build(self::period([])), '', self::TODAY);
        $this->assertStringContainsString('>em andamento · 10 de 40</span>', $html);
    }

    // Links e ações

    public function testLinksDoResumoSoLevamTabEPeriodo(): void
    {
        $spy = new SpyReportsSummarySource();
        $spy->pagas = ['has_gateways' => true, 'total' => 1, 'sample' => [5]];
        $spy->naoPagas = ['total_notas' => 1, 'total_nao_pagas' => 1, 'total_pagas_depois' => 0, 'sample' => []];
        $period = self::period(['periodo' => 'mes_anterior']);
        $html = ReportsSummaryView::render((new ReportsSummaryService($spy))->build($period), 'tok', self::TODAY);

        preg_match_all('/href="([^"]*)"/', $html, $m);
        $hrefs = array_map(static fn (string $h): string => html_entity_decode($h, ENT_QUOTES, 'UTF-8'), $m[1]);
        $tabs = [];
        foreach ($hrefs as $href) {
            parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
            $this->assertSame('OpenNfse', $query['module'] ?? '', $href);
            $this->assertSame('relatorios', $query['action'] ?? '', $href);
            $this->assertSame([], array_diff(array_keys($query), ['module', 'action', 'tab', 'data_inicial', 'data_final', 'mes', 'periodo']), $href);
            $tabs[] = $query['tab'];
        }
        foreach (['falhas', 'auditoria', 'nfse_nao_pagas', 'emitidas', 'auditoria_api_dps', 'xml_auditoria', 'logs'] as $tab) {
            $this->assertContains($tab, $tabs);
        }
        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=emitidas&data_inicial=2026-11-01&data_final=2026-11-30', $hrefs);
        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=auditoria&mes=2026-11', $hrefs);
        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=auditoria_api_dps&mes=2026-11', $hrefs);
        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=falhas', $hrefs);

        foreach (['start_auditoria', 'sync_nsu', 'run_id', 'dps_audit_action', 'ajax', 'page', 'dps_page', 'gap_page', 'per_page'] as $param) {
            $this->assertStringNotContainsString($param . '=', $html, $param);
            $this->assertStringNotContainsString('name="' . $param . '"', $html, $param);
        }
    }

    public function testFormulariosDoResumo(): void
    {
        $period = self::period(['periodo' => 'mes_anterior']);
        $html = ReportsSummaryView::render((new ReportsSummaryService(new SpyReportsSummarySource()))->build($period), 'tok', self::TODAY);

        // Histórico fiscal: GET na aba com os parâmetros que ela aceita (mes e invoiceid).
        $this->assertMatchesRegularExpression('#<form class="nfse-resumo__search" id="nfse-resumo-historico-busca" method="get" action="addonmodules.php" role="search"><input type="hidden" name="module" value="OpenNfse" /><input type="hidden" name="action" value="relatorios" /><input type="hidden" name="tab" value="historico_fiscal" /><input type="hidden" name="mes" value="2026-11" />.*name="invoiceid"#s', $html);
        $this->assertStringContainsString('<button type="submit" class="nfse-btn" form="nfse-resumo-historico-busca">Buscar</button>', $html);
        $this->assertStringNotContainsString('Consultas recentes', $html);

        // Exportar: a mesma exportação CSV (POST com token) da aba Emitidas, no período.
        $this->assertStringContainsString('<input type="hidden" name="action" value="relatoriosExport" /><input type="hidden" name="token" value="tok" /><input type="hidden" name="tab" value="emitidas" /><input type="hidden" name="invoiceid" value="" /><input type="hidden" name="data_inicial" value="2026-11-01" /><input type="hidden" name="data_final" value="2026-11-30" /><input type="hidden" name="status" value="EMITIDA,CANCELADA" />', $html);
        $this->assertSame(1, substr_count($html, 'value="relatoriosExport"'));
        // Os ZIPs do Fechamento saíram dos cards: ficam no painel do submenu (ReportsFechamento).
        $this->assertSame(1, substr_count($html, 'method="post"'));

        // Período: "No período ‹ Novembro 2026 ›", setas para outubro e para o mês atual, Hoje, 7 dias e Personalizado.
        $this->assertStringContainsString('<span class="nfse-periodnav__label">Novembro 2026</span>', $html);
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;data_inicial=2026-10-01&amp;data_final=2026-10-31"', $html);
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;periodo=mes_atual"', $html);
        $this->assertStringContainsString('<a class="nfse-chip" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;periodo=hoje">Hoje</a>', $html);
        $this->assertStringContainsString('<a class="nfse-chip" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;periodo=7_dias">7 dias</a>', $html);
        $this->assertStringContainsString('<input type="hidden" name="periodo" value="personalizado" />', $html);
        $this->assertStringContainsString('<span class="nfse-relperiod__range">01/11 a 30/11/2026</span>', $html);
    }

    public function testFalhaAoMontarOResumoMostraMensagemGenericaEGravaLog(): void
    {
        $_GET = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo', 'periodo' => 'mes_anterior'];
        $spy = new SpyReportsSummarySource();
        $spy->error = new \RuntimeException('SQLSTATE[42S22]: coluna x desconhecida em /var/www/whmcs/secret');

        ob_start();
        (new ReportsController())->showResumo($spy, self::TODAY, 'tok');
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Não foi possível montar o resumo agora. As abas de relatório continuam disponíveis no menu acima.', $html);
        $this->assertStringNotContainsString('SQLSTATE', $html);
        $this->assertStringNotContainsString('/var/www', $html);
        $this->assertStringNotContainsString('RuntimeException', $html);
        // O submenu continua na tela.
        $this->assertStringContainsString('<nav class="nfse-card nfse-relnav"', $html);

        $logs = Capsule::$inserts['mod_opennfse_logs'] ?? [];
        $this->assertCount(1, $logs);
        $this->assertSame('RELATORIOS_RESUMO_ERROR', $logs[0]['tipo']);
        $this->assertNull($logs[0]['nota_id']);
        $this->assertSame(['periodo' => 'mes_anterior', 'start' => '2026-11-01', 'end' => '2026-11-30', 'erro' => 'RuntimeException'], json_decode((string) $logs[0]['request'], true));
        $this->assertSame('SQLSTATE[42S22]: coluna x desconhecida em /var/www/whmcs/secret', $logs[0]['response']);
    }

    /**
     * O resumo só lê pela fonte: nada de API (auditoria DPS, NSU, emissão) nem de leitura da pasta de XMLs.
     */
    public function testResumoNaoChamaApiNemLeDisco(): void
    {
        $_GET = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo', 'start_auditoria' => '1', 'sync_nsu' => '1'];
        $spy = new SpyReportsSummarySource();

        ob_start();
        (new ReportsController())->showResumo($spy, self::TODAY, 'tok');
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<span class="nfse-periodnav__label">Dezembro 2026</span>', $html);
        $methods = array_values(array_unique(array_map(static fn (string $c): string => explode(' ', $c)[0], $spy->calls)));
        sort($methods);
        // Só as leituras da fonte (banco); sem nota no período, nem a série por dia é lida.
        $this->assertSame(['competenciaZip', 'countFalhas', 'falhas', 'logsDoPeriodo', 'nfseFaturaNaoPaga', 'notasDoPeriodo', 'pagasSemNota', 'ultimaAuditoriaDps'], $methods);
        // start_auditoria/sync_nsu na URL do resumo não disparam nada nem passam adiante.
        $this->assertStringNotContainsString('start_auditoria', $html);
        $this->assertStringNotContainsString('sync_nsu', $html);
        $this->assertSame([], Capsule::$inserts);
        $this->assertSame([], Capsule::$updates);

        // Nenhuma classe do resumo usa API, emissão ou leitura de arquivos.
        $root = dirname(__DIR__, 2) . '/src/';
        $files = [
            'Services/ReportsSummaryService.php',
            'Services/ReportsSummarySource.php',
            'Repositories/ReportsSummaryRepository.php',
            'Views/ReportsSummaryView.php',
            'Views/ReportsNav.php',
            'Views/ReportsFechamento.php',
            'Repositories/FechamentoZipRepository.php',
        ];
        $code = '';
        foreach ($files as $file) {
            $code .= (string) file_get_contents($root . $file);
        }
        $ref = new \ReflectionMethod(ReportsController::class, 'showResumo');
        $lines = file($root . 'Controllers/ReportsController.php') ?: [];
        $code .= implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        $forbiddenList = [
            'DpsApiAuditService', 'ApiAuditService', 'NfseService', 'SdkAdapter', 'StorageService', 'buildXmlAuditData',
            'createRun', 'processRunBatch', 'syncByNsu', 'curl_', 'file_get_contents', 'scandir', 'glob(', 'opendir',
            'is_file', 'readfile', 'fopen', 'SplFileInfo', 'DirectoryIterator',
        ];
        foreach ($forbiddenList as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, $forbidden);
        }
    }
}
