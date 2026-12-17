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

    /** @return array<string, mixed> números do Resumo (com notas no mês) */
    private static function card(): array
    {
        $spy = new SpyReportsSummarySource();
        $spy->competencia = ['total' => 132, 'canceladas' => 4, 'estrangeiras' => 0, 'valor_emitidas' => 1000.0, 'valor_canceladas' => 50.0];

        return (new ReportsSummaryService($spy))->fechamentoCard(self::TODAY);
    }

    /** @return array<string, string> filtros do pedido de ZIP (sem tab e zip_layout) */
    private static function filters(string $start, string $end, array $over = []): array
    {
        $params = ReportsController::competenciaZipParams($start, $end);
        unset($params['tab'], $params['zip_layout']);

        return $over + $params;
    }

    public function testDownloadGravaTipoCompetenciaAdminEXmls(): void
    {
        $_SESSION['adminid'] = 7;
        ReportsController::recordCompetenciaZipDownload(self::filters('2026-11-01', '2026-11-30'), 135, 132);

        $logs = Capsule::$inserts['mod_opennfse_logs'] ?? [];
        $this->assertCount(1, $logs);
        $this->assertSame('RELATORIOS_ZIP_BAIXADO', $logs[0]['tipo']);
        $this->assertSame('fechamento-zip:2026-11', $logs[0]['correlation_id']);
        $this->assertNull($logs[0]['nota_id']);
        // xmls: os arquivos que entraram no ZIP; documentos: as notas e cancelamentos montados.
        $this->assertSame(['competencia' => '2026-11', 'admin_id' => 7, 'xmls' => 135, 'documentos' => 132], json_decode((string) $logs[0]['request'], true));

        // Sem sessão de admin, grava sem admin.
        unset($_SESSION['adminid']);
        ReportsController::recordCompetenciaZipDownload(self::filters('2026-02-01', '2026-02-28'), 1, 1);
        $logs = Capsule::$inserts['mod_opennfse_logs'];
        $this->assertCount(2, $logs);
        $this->assertSame(['competencia' => '2026-02', 'admin_id' => null, 'xmls' => 1, 'documentos' => 1], json_decode((string) $logs[1]['request'], true));
    }

    /** Só o fechamento completo marca o mês: ZIP filtrado (fatura, cliente, status) ou parcial não conta. */
    public function testZipFiltradoOuParcialNaoMarcaOMesComoBaixado(): void
    {
        $_SESSION['adminid'] = 7;
        $cases = [
            'fatura (chips da aba Notas)' => self::filters('2026-11-01', '2026-11-30', ['invoiceid' => '10490']),
            'cliente' => self::filters('2026-11-01', '2026-11-30', ['cliente' => 'Ana']),
            'só emitidas' => self::filters('2026-11-01', '2026-11-30', ['status' => 'EMITIDA']),
            'meio do mês' => self::filters('2026-11-01', '2026-11-15'),
            'não começa no dia 01' => self::filters('2026-11-02', '2026-11-30'),
            'dois meses' => self::filters('2026-10-01', '2026-11-30'),
            'sem datas' => self::filters('', ''),
        ];
        foreach ($cases as $case => $filters) {
            ReportsController::recordCompetenciaZipDownload($filters, 10, 10);
            $this->assertSame([], Capsule::$inserts['mod_opennfse_logs'] ?? [], $case);
        }
    }

    /** Só o ZIP no layout por competência (o do Fechamento) é registrado, depois de montar os documentos. */
    public function testExportacaoSoRegistraNoLayoutPorCompetencia(): void
    {
        $ref = new \ReflectionMethod(ReportsController::class, 'exportRelatoriosZip');
        $lines = file((string) $ref->getFileName()) ?: [];
        $code = implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));

        $this->assertSame(1, substr_count($code, 'recordCompetenciaZipDownload('));
        $this->assertMatchesRegularExpression('/if \(\$useCompetenciaLayout\) \{\s*self::recordCompetenciaZipDownload\(\$filters, \$added, count\(\$documents\)\);/', $code);
    }

    public function testChipBaixadoOuPendentePeloRegistro(): void
    {
        $repo = new FechamentoZipRepository();
        $this->assertNull($repo->latest('2026-11'));

        Capsule::$rows['mod_opennfse_logs'] = [
            (object) ['id' => 3, 'correlation_id' => 'fechamento-zip:2026-10', 'tipo' => 'RELATORIOS_ZIP_BAIXADO', 'request' => '{"competencia":"2026-10","admin_id":9,"xmls":5,"documentos":5}', 'created_at' => '2026-11-02 08:00:00'],
        ];
        // Download de outro mês não conta.
        $this->assertNull($repo->latest('2026-11'));
        $pendente = ReportsFechamento::render(self::card(), $repo->latest('2026-11'), 'tok', 7, true);
        $this->assertStringContainsString('<details id="nfse-fech" class="nfse-fech2 is-pending"', $pendente);
        $this->assertStringContainsString('<span class="nfse-fechchip__state" data-fech-state>pendente</span>', $pendente);
        $this->assertStringContainsString('<span class="nfse-dot nfse-dot--warn" aria-hidden="true"></span>ZIP ainda não baixado', $pendente);
        // Página interna: o mesmo estado, pelas datas só (sem números).
        $interna = ReportsFechamento::render(ReportsSummaryService::fechamentoMonths(self::TODAY), $repo->latest('2026-11'), 'tok', 7, false);
        $this->assertStringContainsString('<div id="nfse-fech" class="nfse-fechwrap nfse-fech2 nfse-fech2--link is-pending">', $interna);
        $this->assertStringContainsString('data-fech-state>pendente</span>', $interna);

        Capsule::$rows['mod_opennfse_logs'][] = (object) ['id' => 8, 'correlation_id' => 'fechamento-zip:2026-11', 'tipo' => 'RELATORIOS_ZIP_BAIXADO', 'request' => '{"competencia":"2026-11","admin_id":7,"xmls":135,"documentos":132}', 'created_at' => '2026-12-03 09:14:00'];
        Capsule::$rows['tbladmins'] = [(object) ['id' => 7, 'firstname' => 'Ana', 'lastname' => '<Souza>', 'username' => 'ana']];
        $download = $repo->latest('2026-11');
        $this->assertSame(['at' => '2026-12-03 09:14:00', 'admin_id' => 7, 'admin' => 'Ana <Souza>', 'xmls' => 135, 'documentos' => 132], $download);

        $baixado = ReportsFechamento::render(self::card(), $download, 'tok', 7, true);
        $this->assertStringContainsString('<details id="nfse-fech" class="nfse-fech2 is-done" data-key="opennfse.fechamento.7.2026-11">', $baixado);
        $this->assertStringContainsString('<span class="nfse-fechchip__label">Fechamento nov/26</span><span class="nfse-fechchip__state" data-fech-state>baixado</span>', $baixado);
        // Nome do admin escapado.
        $this->assertStringContainsString('<div class="nfse-fechpanel__sub">Baixado em 03/12 às 09:14 por Ana &lt;Souza&gt;</div>', $baixado);
        $this->assertStringNotContainsString('<Souza>', $baixado);
        $this->assertStringContainsString('class="nfse-fechwrap nfse-fech2 nfse-fech2--link is-done"', ReportsFechamento::render(ReportsSummaryService::fechamentoMonths(self::TODAY), $download, 'tok', 7, false));

        // Sem nome e sobrenome, vale o usuário; admin apagado fica sem nome.
        Capsule::$rows['tbladmins'] = [(object) ['id' => 7, 'firstname' => '', 'lastname' => '', 'username' => 'ana']];
        $this->assertSame('ana', $repo->latest('2026-11')['admin']);
        Capsule::$rows['tbladmins'] = [];
        $this->assertSame('Baixado em 03/12', ReportsFechamento::downloadedText($repo->latest('2026-11') ?? [], false));
    }

    public function testPainelSoNoResumoAbertoComZipPendenteOuPedidoPeloChip(): void
    {
        $download = ['at' => '2026-12-03 09:14:00', 'admin_id' => 7, 'admin' => 'Ana', 'xmls' => 1, 'documentos' => 1];
        foreach ([[null, false, true], [$download, false, false], [$download, true, true], [null, true, true]] as [$dl, $force, $open]) {
            $html = ReportsFechamento::render(self::card(), $dl, 'tok', 7, true, $force);
            preg_match('/<details id="nfse-fech"[^>]*>/', $html, $m);
            $this->assertSame($open, str_ends_with($m[0], ' open>'), json_encode([$dl !== null, $force]));
            $this->assertSame($open, ReportsFechamento::openByDefault($dl !== null, true, $force));
        }
        // fechamento=1 vale mais que a escolha guardada no navegador.
        $this->assertStringContainsString(' data-force-open open>', ReportsFechamento::render(self::card(), $download, 'tok', 7, true, true));
        // O JS só lembra a escolha que difere do padrão (por admin e competência) e recolhe ao baixar.
        $this->assertStringContainsString('if(d.open===def){ls.removeItem(k);}else{ls.setItem(k,d.open?"1":"0");}', $html);
        $this->assertStringContainsString('d.className=d.className.replace("is-pending","is-done")', $html);

        // Página interna: sem painel e sem números; o chip leva ao Resumo com o painel aberto.
        $interna = ReportsFechamento::render(ReportsSummaryService::fechamentoMonths(self::TODAY), null, 'tok', 7, false);
        $this->assertStringNotContainsString('<details', $interna);
        $this->assertStringNotContainsString('nfse-fechpanel', $interna);
        $this->assertStringContainsString('<a class="nfse-fechchip" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;fechamento=1"', $interna);
        $this->assertFalse(ReportsFechamento::openByDefault(false, false));
    }

    /** O botão de download não fica dentro do <summary> nem do link do chip: vem depois, como irmão. */
    public function testAtalhoDeDownloadForaDoChip(): void
    {
        foreach ([ReportsFechamento::render(self::card(), null, 'tok', 7, true), ReportsFechamento::render(ReportsSummaryService::fechamentoMonths(self::TODAY), null, 'tok', 7, false)] as $html) {
            preg_match('#<summary class="nfse-fechchip".*?</summary>|<a class="nfse-fechchip".*?</a>#s', $html, $m);
            $this->assertNotEmpty($m);
            $this->assertStringNotContainsString('<button', $m[0]);
            $this->assertSame(1, substr_count($html, '<button type="submit" form="nfse-fech-dl" class="nfse-fechchip__dl"'));
        }
        $this->assertStringContainsString('</section></details><button type="submit" form="nfse-fech-dl"', ReportsFechamento::render(self::card(), null, 'tok', 7, true));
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

    private static function ranCompetenciaZipSummary(): bool
    {
        foreach (\WHMCS\Database\CapsuleConnectionStub::$selects as $sql) {
            if (str_contains($sql, 'AS valor_canceladas')) {
                return true;
            }
        }

        return false;
    }

    public function testMesmoSubmenuEChipEmTodasAsPaginas(): void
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
            // Chip logo depois do submenu, com o atalho de download; painel (aberto, ZIP pendente) só no Resumo.
            $this->assertStringContainsString('</nav><form id="nfse-fech-dl"', $html, $tab);
            $this->assertSame(1, substr_count($html, 'id="nfse-fech"'), $tab);
            $this->assertSame($tab === 'resumo', str_contains($html, '<details id="nfse-fech"'), $tab);
            $this->assertSame($tab === 'resumo', (bool) preg_match('/data-key="opennfse\.fechamento\.7\.\d{4}-\d{2}" open>/', $html), $tab);
            $this->assertStringNotContainsString('nfse-relnav__back', $html, $tab);
        }
    }

    /** Fora do Resumo, nenhuma agregação nova: competenciaZipSummary (UNION com EXISTS) não roda. */
    public function testPaginaInternaNaoRodaCompetenciaZipSummary(): void
    {
        foreach (array_keys(ReportsController::TAB_METHODS) as $tab) {
            Capsule::reset();
            self::page($tab);
            $this->assertFalse(self::ranCompetenciaZipSummary(), $tab);
        }
        // A sonda acha a consulta quando ela roda (Resumo).
        Capsule::reset();
        self::page('resumo');
        $this->assertTrue(self::ranCompetenciaZipSummary());
    }

    public function testChipDaPaginaInternaAbreOPainelNoResumo(): void
    {
        $html = self::page('resumo', ['fechamento' => '1']);
        $this->assertMatchesRegularExpression('/<details id="nfse-fech"[^>]* data-force-open open>/', $html);
    }

    /** O download do ZIP fica na tabela de logs, mas fora de Logs da API: contagem, lista, tipos, card e submenu. */
    public function testDownloadDoZipNaoApareceEmLogsDaApi(): void
    {
        $notApi = ['tipo', ['RELATORIOS_ZIP_BAIXADO']];
        $notApiL = ['l.tipo', ['RELATORIOS_ZIP_BAIXADO']];
        $this->assertContains('RELATORIOS_ZIP_BAIXADO', \OpenNfse\Repositories\LogRepository::NOT_API_TYPES);
        $this->assertSame(FechamentoZipRepository::TIPO, \OpenNfse\Repositories\LogRepository::NOT_API_TYPES[0]);

        // Card do Resumo e contagem do submenu (periodSummary): total e últimas linhas.
        Capsule::$rows['mod_opennfse_logs'] = [(object) ['id' => 10]];
        (new \OpenNfse\Repositories\LogRepository())->periodSummary('', '2026-12-16');
        $this->assertContains($notApi, Capsule::$whereNotIns['mod_opennfse_logs'] ?? []);
        $this->assertContains($notApiL, Capsule::$whereNotIns['mod_opennfse_logs as l'] ?? []);

        // Página Logs da API: contagem por tipo, tipos do filtro, último log e a lista (logsQuery).
        foreach (['countByType', 'distinctTypes', 'latest'] as $method) {
            Capsule::reset();
            (new \OpenNfse\Repositories\LogRepository())->{$method}();
            $calls = array_merge(Capsule::$whereNotIns['mod_opennfse_logs'] ?? [], Capsule::$whereNotIns['mod_opennfse_logs as l'] ?? []);
            $this->assertTrue(in_array($notApi, $calls, true) || in_array($notApiL, $calls, true), $method);
        }
        Capsule::reset();
        self::page('logs');
        $this->assertContains($notApiL, Capsule::$whereNotIns['mod_opennfse_logs as l'] ?? []);
    }

    /** 7 dias que atravessam a virada do mês: Integridade, "Pagas sem nota" e as setas usam o mês da data final. */
    public function testSeteDiasNaViradaDoMesUsaOMesDaDataFinal(): void
    {
        $today = '2027-01-03';
        $period = ReportsSummaryService::resolvePeriod(['periodo' => '7_dias'], $today);
        $this->assertSame(['periodo' => '7_dias', 'start' => '2026-12-28', 'end' => '2027-01-03', 'month' => '2027-01'], $period);

        $spy = new SpyReportsSummarySource();
        $spy->pagas = ['has_gateways' => true, 'total' => 1, 'sample' => [5]];
        $html = \OpenNfse\Views\ReportsSummaryView::render((new ReportsSummaryService($spy))->build($period, $today), 'tok', $today);
        $this->assertContains('pagasSemNota 2027-01-01 2027-01-31', $spy->calls);
        $this->assertStringContainsString('Conferir janeiro/2027', $html);
        $this->assertStringContainsString('tab=auditoria&amp;mes=2027-01"', $html);
        $this->assertStringContainsString('tab=auditoria_api_dps&amp;mes=2027-01"', $html);
        // Seta "mês anterior": dezembro inteiro.
        $this->assertStringContainsString('href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;data_inicial=2026-12-01&amp;data_final=2026-12-31" aria-label="Mês anterior"', $html);
        $this->assertStringNotContainsString('>Mês atual</a>', $html);
    }

    public function testResumoForaDoMesAtualMostraChipMesAtualEMaxHoje(): void
    {
        $_GET = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo', 'periodo' => 'mes_anterior'];
        ob_start();
        (new ReportsController())->showResumo(new SpyReportsSummarySource(), self::TODAY, 'tok');
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('<a class="nfse-chip" href="addonmodules.php?module=OpenNfse&amp;action=relatorios&amp;tab=resumo&amp;periodo=mes_atual">Mês atual</a>', $html);
        $this->assertStringContainsString('name="data_final" value="2026-11-30" max="2026-12-16" required>', $html);

        $_GET = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo'];
        ob_start();
        (new ReportsController())->showResumo(new SpyReportsSummarySource(), self::TODAY, 'tok');
        $this->assertStringNotContainsString('>Mês atual</a>', (string) ob_get_clean());
    }

    /** "Ver alertas de NFS-e" fica visível, fora do bloco recolhido, nas duas abas de Fatura × NFS-e. */
    public function testLinkDosAlertasForaDoBlocoRecolhido(): void
    {
        $guide = ReportsController::faturaNfseCallout();
        $this->assertMatchesRegularExpression('#</details><a class="nfse-relguide__link" href="addonmodules.php\?module=OpenNfse&amp;action=alertas">Ver alertas de NFS-e</a></div>$#', $guide);
        preg_match('#<details.*?</details>#s', $guide, $m);
        $this->assertStringNotContainsString('alertas', $m[0]);
        foreach (['auditoria', 'nfse_nao_pagas'] as $tab) {
            $this->assertStringContainsString('<a class="nfse-relguide__link"', self::page($tab), $tab);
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
