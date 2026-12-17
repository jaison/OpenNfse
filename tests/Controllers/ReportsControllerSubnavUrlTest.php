<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Controllers;

use OpenNfse\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;

/**
 * Links do submenu de Relatórios: só a aba e os filtros de período.
 */
final class ReportsControllerSubnavUrlTest extends TestCase
{
    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        $this->assertStringStartsWith('addonmodules.php?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function testNaoLevaParametrosDeAcaoNemDePaginacao(): void
    {
        $get = [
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
            'msg' => 'ok',
            'invoiceid' => '123',
            'status' => 'EMITIDA',
            'cliente' => 'Fulano',
        ];

        $query = $this->queryOf(ReportsController::subnavUrl('auditoria_api_dps', $get));

        $this->assertSame(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'auditoria_api_dps', 'mes' => '2026-11'],
            $query
        );
        foreach (['start_auditoria', 'sync_nsu', 'run_id', 'page', 'per_page', 'dps_page', 'gap_page', 'dps_audit_action', 'ajax'] as $key) {
            $this->assertArrayNotHasKey($key, $query, $key . ' não pode passar para outra aba.');
        }
    }

    public function testMantemOsFiltrosDePeriodo(): void
    {
        $get = [
            'module' => 'OpenNfse',
            'action' => 'relatorios',
            'tab' => 'emitidas',
            'data_inicial' => '2026-11-01',
            'data_final' => '2026-11-30',
            'mes' => '2026-11',
            'page' => '2',
        ];

        $query = $this->queryOf(ReportsController::subnavUrl('logs', $get));

        $this->assertSame('OpenNfse', $query['module']);
        $this->assertSame('relatorios', $query['action']);
        $this->assertSame('logs', $query['tab']);
        $this->assertSame('2026-11-01', $query['data_inicial']);
        $this->assertSame('2026-11-30', $query['data_final']);
        $this->assertSame('2026-11', $query['mes']);
        $this->assertArrayNotHasKey('page', $query);
    }

    public function testATabDoLinkVenceATabDaUrlAtual(): void
    {
        $query = $this->queryOf(ReportsController::subnavUrl('falhas', ['tab' => 'emitidas', 'module' => 'Outro', 'action' => 'outra']));

        $this->assertSame(['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'falhas'], $query);
    }

    public function testIgnoraFiltroVazioOuEmArray(): void
    {
        $url = ReportsController::subnavUrl('emitidas', ['data_inicial' => '  ', 'mes' => ['2026-11'], 'data_final' => '2026-11-30']);

        $this->assertSame('addonmodules.php?module=OpenNfse&action=relatorios&tab=emitidas&data_final=2026-11-30', $url);
    }

    public function testListaPermitidaEhSoDePeriodo(): void
    {
        $this->assertSame(['data_inicial', 'data_final', 'mes', 'periodo'], ReportsController::SUBNAV_KEPT_FILTERS);
    }
}
