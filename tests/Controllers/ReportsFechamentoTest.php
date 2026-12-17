<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Controllers;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Repositories\FechamentoZipRepository;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Tests\Services\SpyReportsSummarySource;
use OpenNfse\Views\ReportsFechamento;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Fechamento no submenu de Relatórios: registro do download do ZIP por competência, chip
 * baixado/pendente lido desse registro, painel aberto ou fechado pelo servidor e o mesmo submenu em
 * todas as páginas.
 */
final class ReportsFechamentoTest extends TestCase
{
    private const TODAY = '2026-12-16';

    protected function setUp(): void
    {
        Capsule::reset();
        $_GET = $_REQUEST = $_POST = $_SESSION = [];
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        $_GET = $_REQUEST = $_POST = $_SESSION = [];
    }

    /** @return array<string, mixed> */
    private static function card(): array
    {
        return (new ReportsSummaryService(new SpyReportsSummarySource()))->fechamentoCard(self::TODAY);
    }

    public function testDownloadGravaTipoCompetenciaEAdmin(): void
    {
        $_SESSION['adminid'] = 7;
        ReportsController::recordCompetenciaZipDownload('2026-11-01', 132);

        $logs = Capsule::$inserts['mod_opennfse_logs'] ?? [];
        $this->assertCount(1, $logs);
        $this->assertSame('RELATORIOS_ZIP_BAIXADO', $logs[0]['tipo']);
        $this->assertSame('fechamento-zip:2026-11', $logs[0]['correlation_id']);
        $this->assertNull($logs[0]['nota_id']);
        $this->assertSame(['competencia' => '2026-11', 'admin_id' => 7, 'documentos' => 132], json_decode((string) $logs[0]['request'], true));

        // Data inválida não grava; sem sessão de admin, grava sem admin.
        ReportsController::recordCompetenciaZipDownload('', 1);
        unset($_SESSION['adminid']);
        ReportsController::recordCompetenciaZipDownload('2026-10-01', 0);
        $logs = Capsule::$inserts['mod_opennfse_logs'];
        $this->assertCount(2, $logs);
        $this->assertSame(['competencia' => '2026-10', 'admin_id' => null, 'documentos' => 0], json_decode((string) $logs[1]['request'], true));
    }

    /** Só o ZIP no layout por competência (o do Fechamento) é registrado, depois de montar os documentos. */
    public function testExportacaoSoRegistraNoLayoutPorCompetencia(): void
    {
        $ref = new \ReflectionMethod(ReportsController::class, 'exportRelatoriosZip');
        $lines = file((string) $ref->getFileName()) ?: [];
        $code = implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        $this->assertSame(1, substr_count($code, 'recordCompetenciaZipDownload('));
        $this->assertMatchesRegularExpression('/if \(\$useCompetenciaLayout\) \{\s*self::recordCompetenciaZipDownload\(\$dataInicial, count\(\$documents\)\);/', $code);
    }

    public function testChipBaixadoOuPendentePeloRegistro(): void
    {
        $repo = new FechamentoZipRepository();
        $this->assertNull($repo->latest('2026-11'));

        Capsule::$rows['mod_opennfse_logs'] = [
            (object) ['id' => 3, 'correlation_id' => 'fechamento-zip:2026-10', 'tipo' => 'RELATORIOS_ZIP_BAIXADO', 'request' => '{"competencia":"2026-10","admin_id":9,"documentos":5}', 'created_at' => '2026-11-02 08:00:00'],
        ];
        // Download de outro mês não conta.
        $this->assertNull($repo->latest('2026-11'));
        $pendente = ReportsFechamento::render(self::card(), $repo->latest('2026-11'), 'tok', 7, false);
        $this->assertStringContainsString('<details id="nfse-fech" class="nfse-fech2 is-pending"', $pendente);
        $this->assertStringContainsString('<span class="nfse-fechchip__state" data-fech-state>pendente</span>', $pendente);
        $this->assertStringContainsString('<span class="nfse-dot nfse-dot--warn" aria-hidden="true"></span>ZIP ainda não baixado', $pendente);

        Capsule::$rows['mod_opennfse_logs'][] = (object) ['id' => 8, 'correlation_id' => 'fechamento-zip:2026-11', 'tipo' => 'RELATORIOS_ZIP_BAIXADO', 'request' => '{"competencia":"2026-11","admin_id":7,"documentos":132}', 'created_at' => '2026-12-03 09:14:00'];
        Capsule::$rows['tbladmins'] = [(object) ['id' => 7, 'firstname' => 'Ana', 'lastname' => '<Souza>', 'username' => 'ana']];
        $download = $repo->latest('2026-11');
        $this->assertSame(['at' => '2026-12-03 09:14:00', 'admin_id' => 7, 'admin' => 'Ana <Souza>', 'documentos' => 132], $download);

        $baixado = ReportsFechamento::render(self::card(), $download, 'tok', 7, true);
        $this->assertStringContainsString('<details id="nfse-fech" class="nfse-fech2 is-done" data-key="opennfse.fechamento.7.2026-11">', $baixado);
        $this->assertStringContainsString('<span class="nfse-fechchip__label">Fechamento nov/26</span><span class="nfse-fechchip__state" data-fech-state>baixado</span>', $baixado);
        // Nome do admin escapado.
        $this->assertStringContainsString('<div class="nfse-fechpanel__sub">Baixado em 03/12 às 09:14 por Ana &lt;Souza&gt;</div>', $baixado);
        $this->assertStringNotContainsString('<Souza>', $baixado);

        // Sem nome e sobrenome, vale o usuário; admin apagado fica sem nome.
        Capsule::$rows['tbladmins'] = [(object) ['id' => 7, 'firstname' => '', 'lastname' => '', 'username' => 'ana']];
        $this->assertSame('ana', $repo->latest('2026-11')['admin']);
        Capsule::$rows['tbladmins'] = [];
        $this->assertSame('Baixado em 03/12', ReportsFechamento::downloadedText($repo->latest('2026-11') ?? [], false));
    }

    public function testPainelAbertoSoComZipPendenteNoResumo(): void
    {
        $download = ['at' => '2026-12-03 09:14:00', 'admin_id' => 7, 'admin' => 'Ana', 'documentos' => 1];
        $cases = [
            [null, true, true],
            [null, false, false],
            [$download, true, false],
            [$download, false, false],
        ];
        foreach ($cases as [$dl, $isResumo, $open]) {
            $html = ReportsFechamento::render(self::card(), $dl, 'tok', 7, $isResumo);
            preg_match('/<details id="nfse-fech"[^>]*>/', $html, $m);
            $this->assertSame($open, str_ends_with($m[0], ' open>'), json_encode([$dl !== null, $isResumo]));
            $this->assertSame($open, ReportsFechamento::openByDefault($dl !== null, $isResumo));
        }
        // O JS só lembra a escolha (por admin e competência) e recolhe ao baixar; sem JS vale o <details>.
        $this->assertStringContainsString('if(d.open===def){ls.removeItem(k);}else{ls.setItem(k,d.open?"1":"0");}', $html);
        $this->assertStringContainsString('d.className=d.className.replace("is-pending","is-done")', $html);
    }

    /** @return string HTML de uma página de Relatórios pelo caminho do admin (submenu + página). */
    private static function page(string $tab, array $query = []): string
    {
        $_GET = $_REQUEST = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => $tab] + $query;
        ob_start();
        try {
            (new ReportsController())->showRelatorios();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private static function nav(string $html): string
    {
        preg_match('#<nav class="nfse-card nfse-relnav".*?</nav>#s', $html, $m);

        return $m[0] ?? '';
    }

    public function testMesmoSubmenuEFechamentoEmTodasAsPaginas(): void
    {
        $_SESSION['adminid'] = 7;
        $tabs = array_merge(['resumo'], array_keys(ReportsController::TAB_METHODS));
        $items = null;
        foreach ($tabs as $tab) {
            $html = self::page($tab);
            $nav = self::nav($html);
            $this->assertNotSame('', $nav, $tab);
            preg_match_all('/<span class="nfse-relnav__label">([^<]+)<\/span>/', $nav, $m);
            $items ??= $m[1];
            $this->assertSame($items, $m[1], $tab);
            $this->assertSame('Resumo', $m[1][0]);
            // Resumo ativo só no Resumo.
            $this->assertSame($tab === 'resumo', str_contains($nav, 'nfse-relnav__item--resumo" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo" aria-current="page"'), $tab);
            // Chip e painel logo depois do submenu, fechados nas páginas internas (ZIP pendente).
            $this->assertSame(1, substr_count($html, '<details id="nfse-fech"'), $tab);
            $this->assertStringContainsString('</nav><form id="nfse-fech-dl"', $html, $tab);
            $this->assertSame($tab === 'resumo', str_contains($html, 'data-key="opennfse.fechamento.7.2026-11" open>') || (bool) preg_match('/data-key="opennfse\.fechamento\.7\.\d{4}-\d{2}" open>/', $html), $tab);
            $this->assertStringNotContainsString('nfse-relnav__back', $html, $tab);
        }
    }

    public function testResumoAceitaOsParametrosAntigosDePeriodo(): void
    {
        $cases = [
            [[], 'Dezembro 2026', '01/12 a 16/12/2026'],
            [['periodo' => 'mes_anterior'], 'Novembro 2026', '01/11 a 30/11/2026'],
            [['mes' => '2026-10'], 'Outubro 2026', '01/10 a 31/10/2026'],
            [['data_inicial' => '2026-09-01', 'data_final' => '2026-09-30'], 'Setembro 2026', '01/09 a 30/09/2026'],
            [['periodo' => 'personalizado', 'data_inicial' => '2026-11-05', 'data_final' => '2026-11-20'], '05/11 a 20/11/2026', '05/11 a 20/11/2026'],
            [['periodo' => 'hoje'], '16/12/2026', '16/12/2026'],
            [['periodo' => '7_dias'], '10/12 a 16/12/2026', '10/12 a 16/12/2026'],
        ];
        foreach ($cases as [$query, $label, $range]) {
            $_GET = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo'] + $query;
            ob_start();
            (new ReportsController())->showResumo(new SpyReportsSummarySource(), self::TODAY, 'tok');
            $html = (string) ob_get_clean();

            $this->assertStringContainsString('<span class="nfse-periodnav__label">' . $label . '</span>', $html, json_encode($query));
            $this->assertStringContainsString('<span class="nfse-relperiod__range">' . $range . '</span>', $html, json_encode($query));
        }
        // Os chips marcam o atalho escolhido.
        $this->assertStringContainsString('<a class="nfse-chip" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;periodo=7_dias" aria-current="true">7 dias</a>', $html);
    }
}
