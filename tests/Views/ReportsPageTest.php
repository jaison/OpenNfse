<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Views;

use OpenNfse\Views\ReportsNav;
use OpenNfse\Views\ReportsPage;
use PHPUnit\Framework\TestCase;

/**
 * Componentes das páginas internas de Relatórios (Views\ReportsPage).
 */
final class ReportsPageTest extends TestCase
{
    public const ACTION_KEYS = ['start_auditoria', 'sync_nsu', 'run_id', 'page', 'dps_page', 'gap_page', 'ajax', 'dps_audit_action', 'token', 'per_page'];

    private const DIRTY = [
        'module' => 'OpenNfse',
        'action' => 'relatorios',
        'tab' => 'auditoria_api_dps',
        'mes' => '2026-11',
        'start_auditoria' => '1',
        'sync_nsu' => '1',
        'run_id' => '42',
        'page' => '3',
        'per_page' => '100',
        'dps_page' => '2',
        'gap_page' => '5',
        'dps_audit_action' => 'process_batch',
        'ajax' => '1',
        'token' => 'abc',
    ];

    /** @return array<int, string> */
    public static function hrefs(string $html): array
    {
        preg_match_all('/href="([^"]*)"/', $html, $m);

        return array_map(static fn (string $h): string => html_entity_decode($h, ENT_QUOTES, 'UTF-8'), $m[1]);
    }

    /** @return array<string, string> */
    public static function queryOf(string $href): array
    {
        parse_str((string) parse_url($href, PHP_URL_QUERY), $q);

        return $q;
    }

    public function testUrlNuncaLevaAcaoNemPaginacao(): void
    {
        $url = ReportsPage::url('logs', self::DIRTY, self::DIRTY + ['grupo' => 'emissao', 'cliente' => ' Ana ']);
        $query = self::queryOf($url);

        foreach (self::ACTION_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $query, $key);
        }
        $this->assertSame('logs', $query['tab']);
        $this->assertSame('2026-11', $query['mes']);
        $this->assertSame('emissao', $query['grupo']);
        $this->assertSame('Ana', $query['cliente']);
    }

    public function testPeriodoPorIntervalo(): void
    {
        $today = '2026-12-16';
        $this->assertSame(['key' => 'mes_atual', 'start' => '2026-12-01', 'end' => '2026-12-16'], ReportsPage::rangePeriod([], $today));
        $this->assertSame(['key' => 'todas', 'start' => '', 'end' => ''], ReportsPage::rangePeriod([], $today, 'todas'));
        $this->assertSame(['key' => 'todas', 'start' => '', 'end' => ''], ReportsPage::rangePeriod(['periodo' => 'todas', 'data_inicial' => '2026-12-01'], $today));
        $this->assertSame(['key' => 'mes_anterior', 'start' => '2026-11-01', 'end' => '2026-11-30'], ReportsPage::rangePeriod(['periodo' => 'mes_anterior'], $today, 'todas'));
        $this->assertSame(['key' => 'mes_anterior', 'start' => '2026-11-01', 'end' => '2026-11-30'], ReportsPage::rangePeriod(['data_inicial' => '2026-11-01', 'data_final' => '2026-11-30'], $today));
        $this->assertSame(['key' => 'personalizado', 'start' => '2026-10-05', 'end' => '2026-10-20'], ReportsPage::rangePeriod(['data_inicial' => '2026-10-05', 'data_final' => '2026-10-20'], $today));
        // mes (como o resumo manda) só onde a página aceita.
        $this->assertSame(['key' => 'personalizado', 'start' => '2026-10-01', 'end' => '2026-10-31'], ReportsPage::rangePeriod(['mes' => '2026-10'], $today, 'mes_atual', true));
        $this->assertSame('mes_atual', ReportsPage::rangePeriod(['mes' => '2026-10'], $today)['key']);
        $this->assertSame(['periodo' => 'todas'], ReportsPage::periodParams(['key' => 'todas', 'start' => '', 'end' => '']));
        $this->assertSame(['data_inicial' => '2026-12-01', 'data_final' => '2026-12-16'], ReportsPage::periodParams(['key' => 'mes_atual', 'start' => '2026-12-01', 'end' => '2026-12-16']));
    }

    public function testSeletorDePeriodoMarcaOAtalhoELevaOsFiltros(): void
    {
        $html = ReportsPage::rangePicker('falhas', ['key' => 'todas', 'start' => '', 'end' => ''], ['mes_atual', 'mes_anterior', 'todas', 'personalizado'], ['cliente' => 'Ana', 'page' => '2', 'visao' => 'rejeitadas'], '2026-12-16');

        $this->assertStringContainsString('Período · todas as datas', $html);
        $this->assertStringContainsString('aria-current="true">Todas as datas</a>', $html);
        foreach (self::hrefs($html) as $href) {
            $q = self::queryOf($href);
            $this->assertSame('falhas', $q['tab']);
            $this->assertSame('Ana', $q['cliente']);
            $this->assertSame('rejeitadas', $q['visao']);
            $this->assertArrayNotHasKey('page', $q);
        }
        $this->assertStringContainsString('<input type="hidden" name="periodo" value="personalizado" />', $html);
        $this->assertStringContainsString('<input type="hidden" name="cliente" value="Ana" />', $html);
    }

    public function testSeletorDeMes(): void
    {
        $html = ReportsPage::monthPicker('historico_fiscal', '2026-11', ['invoiceid' => '7', 'run_id' => '9'], '2026-12-16');

        $this->assertStringContainsString('<span class="nfse-periodnav__label" title="Mês de referência: Novembro 2026">Novembro 2026</span>', $html);
        $hrefs = self::hrefs($html);
        $this->assertSame(['2026-10', '2026-12', '2026-12', '2026-11'], array_map(static fn (string $h): string => self::queryOf($h)['mes'], $hrefs));
        foreach ($hrefs as $href) {
            $this->assertArrayNotHasKey('run_id', self::queryOf($href));
            $this->assertSame('7', self::queryOf($href)['invoiceid']);
        }
        $this->assertStringContainsString('aria-current="true">Mês anterior</a>', $html);
        // Mês atual: a seta do mês seguinte fica desligada.
        $this->assertStringContainsString('<span class="nfse-btn nfse-btn--icon nfse-btn--xs" aria-disabled="true" aria-label="Próximo mês">', ReportsPage::monthPicker('xml_auditoria', '2026-12', [], '2026-12-16'));
    }

    /** @return array<string, array{0: string}> */
    public static function groupedTabs(): array
    {
        $out = [];
        foreach (ReportsNav::GROUPS as $group) {
            if (count($group['tabs']) > 1) {
                foreach (array_keys($group['tabs']) as $tab) {
                    $out[$tab] = [$tab];
                }
            }
        }

        return $out;
    }

    /** @dataProvider groupedTabs */
    public function testAbasInternasApontamParaAsAbasOriginais(string $tab): void
    {
        $group = ReportsNav::GROUPS[ReportsNav::groupOf($tab)];
        $html = ReportsPage::groupTabs($tab, self::DIRTY + ['data_inicial' => '2026-11-01']);

        $tabs = array_map(static fn (string $h): string => self::queryOf($h)['tab'], self::hrefs($html));
        $this->assertSame(array_keys($group['tabs']), $tabs);
        foreach (self::hrefs($html) as $href) {
            foreach (self::ACTION_KEYS as $key) {
                $this->assertArrayNotHasKey($key, self::queryOf($href), $key);
            }
            $this->assertSame('2026-11-01', self::queryOf($href)['data_inicial']);
        }
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertMatchesRegularExpression('/href="[^"]*tab=' . $tab . '[^"]*" aria-current="page"/', $html);
        $this->assertStringContainsString('<nav class="nfse-card nfse-reltabs" aria-label="' . htmlspecialchars($group['label'], ENT_QUOTES, 'UTF-8') . '">', $html);
    }

    public function testAbaComSeloEContagem(): void
    {
        $html = ReportsPage::tabs([
            ['label' => 'Todas', 'href' => 'x', 'current' => true, 'desc' => 'Falhas abertas', 'count' => '3', 'tone' => 'danger'],
            ['label' => 'Rejeitadas', 'href' => 'y', 'desc' => 'Recusadas pela Receita'],
        ], 'Falhas');

        $this->assertStringContainsString('<span class="nfse-reltabs__label">Todas</span><span class="nfse-badge nfse-badge--danger">3</span>', $html);
        $this->assertStringContainsString('<span class="nfse-reltabs__label">Rejeitadas</span></span><span class="nfse-reltabs__desc">Recusadas pela Receita</span>', $html);
    }

    public function testCardDeFiltrosComMaisFiltros(): void
    {
        $html = ReportsPage::filters(['tab' => 'emitidas'], '<label>f</label>', 'addonmodules.php?x=1', 'Filtros', '<label>s</label>', 'Status', true);

        $this->assertStringContainsString('<section class="nfse-card nfse-filterbar nfse-relfilter" aria-label="Filtros">', $html);
        $this->assertStringContainsString('<details class="nfse-relmore" open><summary class="nfse-relmore__toggle">Mais filtros: Status</summary>', $html);
        $this->assertStringContainsString('<button type="submit" class="nfse-btn nfse-btn--primary">Filtrar</button><a class="nfse-btn nfse-btn--ghost" href="addonmodules.php?x=1">Limpar</a>', $html);
        $this->assertStringNotContainsString('nfse-relmore', ReportsPage::filters([], '', '#', 'F'));
    }

    public function testIndicadoresTabelaVaziaERecolhido(): void
    {
        $kpis = ReportsPage::kpis([['title' => 'Pagas sem NFS-e', 'items' => [
            ['label' => 'Faturas', 'value' => 0],
            ['label' => 'Valor', 'value' => 'R$ 1,00', 'sub' => 'no período', 'tone' => 'warn'],
        ]]]);
        $this->assertStringContainsString('<div class="nfse-relpage__eyebrow">Pagas sem NFS-e</div>', $kpis);
        $this->assertStringContainsString('nfse-relkpi__value nfse-relkpi__value--zero">0<', $kpis);
        $this->assertStringContainsString('nfse-relkpi__value nfse-relkpi__value--warn">R$ 1,00</div><div class="nfse-relkpi__sub">no período</div>', $kpis);

        $table = ReportsPage::tableCard('Registros', '12', '', '<b>tools</b>', ['A', ['B', 'nfse-num']], '', ['Nada aqui', 'Mude os filtros.'], '<div>foot</div>', 'nfse-x');
        $this->assertStringContainsString('<h3 class="nfse-card__title" id="nfse-x">Registros</h3><span class="nfse-badge nfse-badge--neutro">12</span>', $table);
        $this->assertStringContainsString('<div class="nfse-reltable__tools"><b>tools</b></div>', $table);
        $this->assertStringContainsString('colspan="2"><div class="nfse-relempty"><div class="nfse-relempty__title">Nada aqui</div><div class="nfse-relempty__text">Mude os filtros.</div>', $table);

        $fold = ReportsPage::fold('Regra', 'Uma linha por fatura.');
        $this->assertStringStartsWith('<details class="nfse-card nfse-relfold"><summary', $fold);
        $this->assertStringNotContainsString(' open', $fold);
    }

    public function testPersonalizadoTemMaxHoje(): void
    {
        // Como na Dashboard: as datas do Personalizado vão até hoje.
        $period = ['key' => 'personalizado', 'start' => '2026-12-01', 'end' => '2026-12-10'];
        $html = ReportsPage::rangePicker('emitidas', $period, ['mes_atual', 'personalizado'], [], '2026-12-16');

        $this->assertStringContainsString('name="data_inicial" value="2026-12-01" max="2026-12-16" required>', $html);
        $this->assertStringContainsString('name="data_final" value="2026-12-10" max="2026-12-16" required>', $html);
    }

    public function testMesAtualApareceQuandoOPeriodoNaoIncluiHoje(): void
    {
        $chip = '>Mês atual</a>';
        $outubro = ReportsPage::rangePicker('emitidas', ['key' => 'personalizado', 'start' => '2026-10-01', 'end' => '2026-10-31'], ['personalizado'], [], '2026-12-16');
        $this->assertStringContainsString('<a class="nfse-chip" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=emitidas&amp;periodo=mes_atual">Mês atual</a>', $outubro);
        foreach ([['mes_atual', '2026-12-01', '2026-12-16'], ['hoje', '2026-12-16', '2026-12-16'], ['7_dias', '2026-12-10', '2026-12-16'], ['todas', '', '']] as [$key, $start, $end]) {
            $html = ReportsPage::rangePicker('emitidas', ['key' => $key, 'start' => $start, 'end' => $end], ['todas', 'personalizado'], [], '2026-12-16');
            $this->assertStringNotContainsString($chip, $html, $key);
        }
    }

    public function testSeteDiasNaViradaDoMesUsaOMesDaDataFinal(): void
    {
        // 7 dias em 03/01/2027: 28/12/2026 a 03/01/2027. A seta "mês anterior" vai para dezembro, não novembro.
        $html = ReportsPage::rangePicker('emitidas', ['key' => '7_dias', 'start' => '2026-12-28', 'end' => '2027-01-03'], ['personalizado'], [], '2027-01-03');
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=emitidas&amp;data_inicial=2026-12-01&amp;data_final=2026-12-31" aria-label="Mês anterior"', $html);
    }
}
