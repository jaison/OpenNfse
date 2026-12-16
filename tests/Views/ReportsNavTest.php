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
        preg_match_all('/<a class="nfse-relnav__(?:item|subitem)"[^>]*aria-current="[^"]+"[^>]*>(?:<span class="nfse-relnav__label">)?([^<]+)/', $html, $m);

        return $m[1];
    }

    public function testResumoEOs6ItensNaOrdemDosCards(): void
    {
        $html = ReportsNav::render('falhas', []);

        $this->assertStringContainsString('<a class="nfse-relnav__back" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo"><span aria-hidden="true">←</span> Resumo</a>', $html);
        preg_match_all('/<span class="nfse-relnav__label">([^<]+)<\/span>/', $html, $m);
        $this->assertSame(['Falhas de emissão', 'Fatura × NFS-e', 'Notas do período', 'Histórico fiscal', 'Integridade', 'Logs da API'], $m[1]);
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
    public function testAbaAgrupadaMarcaOItemEMostraASegundaLinha(string $tab, string $group, array $subLabels, string $currentSub): void
    {
        $html = ReportsNav::render($tab, []);

        $this->assertSame([$group, $currentSub], self::currentLabels($html));
        $this->assertStringContainsString('<div class="nfse-relnav__sub" role="group" aria-label="' . htmlspecialchars($group, ENT_QUOTES, 'UTF-8') . '">', $html);
        preg_match_all('/<a class="nfse-relnav__subitem"[^>]*>([^<]+)<\/a>/', $html, $m);
        $this->assertSame($subLabels, $m[1]);
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=' . $tab . '" aria-current="page">' . htmlspecialchars($currentSub, ENT_QUOTES, 'UTF-8') . '</a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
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
            'integridade' => ['text' => '02/12', 'tone' => 'ok'],
            'logs' => ['text' => ''],
        ]);

        $this->assertStringContainsString('<span class="nfse-relnav__label">Falhas de emissão</span><span class="nfse-badge nfse-badge--danger">3</span></a>', $html);
        $this->assertStringContainsString('<span class="nfse-relnav__label">Integridade</span><span class="nfse-badge nfse-badge--ok">02/12</span></a>', $html);
        $this->assertStringContainsString('<span class="nfse-relnav__label">Logs da API</span></a>', $html);
        $this->assertSame(2, substr_count($html, '<span class="nfse-badge'));
    }

    public function testGroupOf(): void
    {
        $this->assertSame('notas', ReportsNav::groupOf('cancelamentos'));
        $this->assertSame('integridade', ReportsNav::groupOf('xml_auditoria'));
        $this->assertSame('', ReportsNav::groupOf('resumo'));
        $this->assertSame('', ReportsNav::groupOf('auditoria_api'));
    }
}
