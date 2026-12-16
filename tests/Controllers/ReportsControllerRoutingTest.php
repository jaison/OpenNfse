<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Controllers;

use OpenNfse\Controllers\NfseNaoPagasReportController;
use OpenNfse\Controllers\ReportsController;
use OpenNfse\Views\AdminNav;
use OpenNfse\Views\ReportsNav;
use PHPUnit\Framework\TestCase;

/**
 * Rotas de Relatórios: sem tab ou com tab inválida abre o resumo; as abas antigas seguem nos mesmos métodos.
 */
final class ReportsControllerRoutingTest extends TestCase
{
    /** Abas que existiam antes do resumo e o método que desenhava cada uma. */
    private const OLD_TABS = [
        'emitidas' => 'showRelatorioEmitidas',
        'cancelamentos' => 'showRelatorioCancelamentos',
        'historico_fiscal' => 'showRelatorioHistoricoFiscal',
        'auditoria' => 'showRelatorioAuditoria',
        'nfse_nao_pagas' => 'showRelatorioNfseNaoPagas',
        'auditoria_api_dps' => 'showRelatorioAuditoriaApiDps',
        'xml_auditoria' => 'showRelatorioXmlAuditoria',
        'falhas' => 'showRelatorioFalhas',
        'logs' => 'showRelatorioLogs',
    ];

    public function testSemTabAbreOResumo(): void
    {
        $this->assertSame('resumo', ReportsController::resolveTab(''));
        $this->assertSame('resumo', ReportsController::resolveTab(null));
        $this->assertSame('resumo', ReportsController::resolveTab('resumo'));
    }

    public function testTabInvalidaAbreOResumo(): void
    {
        foreach (['xpto', 'EMITIDAS', '../logs', 'auditoria_api', ['emitidas'], 123] as $tab) {
            $this->assertSame('resumo', ReportsController::resolveTab($tab), var_export($tab, true));
        }
    }

    public function testAbasAntigasSeguemNosMesmosMetodos(): void
    {
        $this->assertSame(self::OLD_TABS, ReportsController::TAB_METHODS);
        foreach (self::OLD_TABS as $tab => $method) {
            $this->assertSame($tab, ReportsController::resolveTab($tab));
            $this->assertSame($tab, ReportsController::resolveTab('  ' . $tab . ' '));
            $ref = new \ReflectionMethod(ReportsController::class, $method);
            $this->assertTrue($ref->isPublic(), $method);
            $this->assertSame('embedded', $ref->getParameters()[0]->getName(), $method);
        }
        $this->assertSame(NfseNaoPagasReportController::TAB, 'nfse_nao_pagas');
    }

    public function testCabecalhoDeCadaAbaContinuaOMesmo(): void
    {
        $this->assertSame(array_keys(self::OLD_TABS), array_keys(ReportsController::TAB_META));
        $this->assertSame('NFS-e Emitidas', ReportsController::TAB_META['emitidas']['label']);
        $this->assertSame('Auditoria DPS > API', ReportsController::TAB_META['auditoria_api_dps']['label']);
        $this->assertSame('Erros de emissão e rejeições que pedem correção manual.', ReportsController::TAB_META['falhas']['summary']);
    }

    public function testCadaAbaAntigaFicaEmUmItemDoSubmenu(): void
    {
        $seen = [];
        foreach (ReportsNav::GROUPS as $group) {
            foreach (array_keys($group['tabs']) as $tab) {
                $this->assertArrayHasKey($tab, self::OLD_TABS);
                $this->assertArrayNotHasKey($tab, $seen, $tab . ' em dois itens');
                $seen[$tab] = true;
            }
        }
        $this->assertCount(count(self::OLD_TABS), $seen);
    }

    public function testMenuDoTopoAbreOResumo(): void
    {
        $this->assertSame('addonmodules.php?module=OpenNfse&action=relatorios&tab=resumo', AdminNav::TABS['relatorios']['url']);
    }
}
