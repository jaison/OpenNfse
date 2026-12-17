<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Views;

use OpenNfse\Views\ReportsNav;
use PHPUnit\Framework\TestCase;

final class ReportsNavTest extends TestCase
{
    private const DIRTY_QUERY = [
        'module' => 'OpenNfse',
        'action' => 'relatorios',
        'tab' => 'auditoria_api_dps',
        'mes' => '2026-11',
        'data_inicial' => '2026-11-01',
        'data_final' => '2026-11-30',
        'start_auditoria' => '1',
        'sync_nsu' => '1',
        'run_id' => '42',
        'page' => '3',
        'per_page' => '100',
        'dps_page' => '2',
        'gap_page' => '5',
        'dps_audit_action' => 'process_batch',
        'ajax' => '1',
        'msg' => 'cancel_done',
        'invoiceid' => '123',
        'status' => 'EMITIDA',
        'token' => 'abc',
    ];

    /** @return array<int, string> */
    private static function hrefs(string $html): array
    {
        preg_match_all('/href="([^"]*)"/', $html, $m);

        return array_map(static fn (string $h): string => html_entity_decode($h, ENT_QUOTES, 'UTF-8'), $m[1]);
    }

    /** @return array<int, string> */
    private static function currentLabels(string $html): array
    {
        preg_match_all('/<a class="nfse-relnav__item"[^>]*aria-current="[^"]+"[^>]*>(?:<span class="nfse-relnav__label">)?([^<]+)/', $html, $m);

        return $m[1];
    }

    public function testResumoEOs6ItensNaOrdemDosCards(): void
    {
        $html = ReportsNav::render('falhas', []);

        // "Resumo" é o primeiro item (sem a seta "←"), e não está ativo numa página interna.
        $this->assertStringContainsString('<a class="nfse-relnav__item nfse-relnav__item--resumo" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo"><svg', $html);
        $this->assertStringNotContainsString('←', $html);
        $this->assertStringStartsWith('<div class="nfse-relbar"><nav class="nfse-card nfse-relnav" aria-label="Relatórios">', $html);
        preg_match_all('/<span class="nfse-relnav__label">([^<]+)<\/span>/', $html, $m);
        $this->assertSame(['Resumo', 'Falhas de emissão', 'Fatura × NFS-e', 'Notas do período', 'Histórico fiscal', 'Integridade', 'Logs da API'], $m[1]);
        // Item de uma aba só não tem segunda linha.
        $this->assertStringNotContainsString('nfse-relnav__sub"', $html);
        $this->assertSame(['Falhas de emissão'], self::currentLabels($html));
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=falhas" aria-current="page"', $html);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<int, string>, 3: string}>
     */
    public static function groupedTabs(): array
    {
        return [
            'emitidas' => ['emitidas', 'Notas do período', ['Emitidas', 'Cancelamentos'], 'Emitidas'],
            'cancelamentos' => ['cancelamentos', 'Notas do período', ['Emitidas', 'Cancelamentos'], 'Cancelamentos'],
            'auditoria' => ['auditoria', 'Fatura × NFS-e', ['Pagas sem NFS-e', 'NFS-e de fatura não paga'], 'Pagas sem NFS-e'],
            'nfse_nao_pagas' => ['nfse_nao_pagas', 'Fatura × NFS-e', ['Pagas sem NFS-e', 'NFS-e de fatura não paga'], 'NFS-e de fatura não paga'],
            'auditoria_api_dps' => ['auditoria_api_dps', 'Integridade', ['DPS × API', 'Pasta de XMLs'], 'DPS × API'],
            'xml_auditoria' => ['xml_auditoria', 'Integridade', ['DPS × API', 'Pasta de XMLs'], 'Pasta de XMLs'],
        ];
    }

    /**
     * @dataProvider groupedTabs
     * @param array<int, string> $subLabels
     */
    public function testAbaAgrupadaMarcaOItemSemSegundaLinha(string $tab, string $group, array $subLabels, string $currentSub): void
    {
        $html = ReportsNav::render($tab, []);

        // As abas internas da página substituem a segunda linha do submenu.
        $this->assertSame([$group], self::currentLabels($html));
        $this->assertStringNotContainsString('nfse-relnav__sub', $html);
        $this->assertStringNotContainsString($currentSub . '</a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertSame(0, substr_count($html, 'aria-current="page"'));
        $this->assertSame($subLabels, array_values(ReportsNav::GROUPS[ReportsNav::groupOf($tab)]['tabs']));
    }

    public function testItemAgrupadoAbreAPrimeiraAba(): void
    {
        $hrefs = self::hrefs(ReportsNav::render('logs', []));

        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=auditoria', $hrefs);
        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=emitidas', $hrefs);
        $this->assertContains('addonmodules.php?module=OpenNfse&action=relatorios&tab=auditoria_api_dps', $hrefs);
    }

    public function testLinksSoLevamTabEFiltrosDePeriodo(): void
    {
        foreach (['auditoria_api_dps', 'emitidas', 'logs', 'xml_auditoria'] as $tab) {
            $hrefs = self::hrefs(ReportsNav::render($tab, self::DIRTY_QUERY));
            $this->assertNotEmpty($hrefs);
            foreach ($hrefs as $href) {
                parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
                $this->assertSame(
                    ['module', 'action', 'tab', 'data_inicial', 'data_final', 'mes'],
                    array_keys($query),
                    $href
                );
                $this->assertSame('2026-11', $query['mes']);
            }
        }
    }

    public function testContagensNoItem(): void
    {
        $html = ReportsNav::render('emitidas', [], [
            'falhas' => ['text' => '3', 'tone' => 'danger'],
            'fatura_nfse' => ['text' => '2', 'tone' => 'warn'],
            'integridade' => ['text' => '02/12', 'tone' => ''],
            'logs' => ['text' => ''],
        ]);

        // Cinza por padrão; cor só na exceção: ponto e número vermelhos (falhas) e ponto âmbar (divergências).
        $this->assertStringContainsString('<span class="nfse-relnav__label">Falhas de emissão</span><span class="nfse-relnav__count nfse-relnav__count--danger"><span class="nfse-dot nfse-dot--danger" aria-hidden="true"></span>3</span></a>', $html);
        $this->assertStringContainsString('<span class="nfse-relnav__label">Fatura × NFS-e</span><span class="nfse-relnav__count"><span class="nfse-dot nfse-dot--warn" aria-hidden="true"></span>2</span></a>', $html);
        $this->assertStringContainsString('<span class="nfse-relnav__label">Integridade</span><span class="nfse-relnav__count">02/12</span></a>', $html);
        $this->assertStringContainsString('<span class="nfse-relnav__label">Logs da API</span></a>', $html);
        $this->assertStringNotContainsString('nfse-badge', $html);
    }

    public function testResumoAtivoNoResumo(): void
    {
        $html = ReportsNav::render('resumo', [], [], '<details id="nfse-fech"></details>');

        $this->assertStringContainsString('<a class="nfse-relnav__item nfse-relnav__item--resumo" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo" aria-current="page">', $html);
        $this->assertSame(1, substr_count($html, 'aria-current='));
        // O chip do Fechamento entra no mesmo bloco do submenu, depois do card.
        $this->assertStringStartsWith('<div class="nfse-relbar nfse-relbar--fech"><nav class="nfse-card nfse-relnav"', $html);
        $this->assertStringEndsWith('</nav><details id="nfse-fech"></details></div>', $html);
    }

    /** O submenu é o mesmo em todas as páginas de Relatórios: mesmos itens e links, só muda o ativo. */
    public function testSubmenuIgualEmTodasAsPaginas(): void
    {
        $tabs = array_merge(['resumo'], array_keys(\OpenNfse\Controllers\ReportsController::TAB_METHODS));
        $base = null;
        foreach ($tabs as $tab) {
            $html = ReportsNav::render($tab, []);
            $this->assertSame(1, substr_count($html, 'aria-current='), $tab);
            $normalized = (string) preg_replace('/ aria-current="[^"]+"/', '', $html);
            $base ??= $normalized;
            $this->assertSame($base, $normalized, $tab);
        }
    }

    public function testGroupOf(): void
    {
        $this->assertSame('notas', ReportsNav::groupOf('cancelamentos'));
        $this->assertSame('integridade', ReportsNav::groupOf('xml_auditoria'));
        $this->assertSame('', ReportsNav::groupOf('resumo'));
        $this->assertSame('', ReportsNav::groupOf('auditoria_api'));
    }
}
