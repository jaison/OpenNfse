<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Repositories\ReportsSummaryRepository;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Views\ReportsSummaryView;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** Faixa "Fechamento contábil" do resumo: último mês fechado e ZIP por competência. */
final class ReportsSummaryFechamentoTest extends TestCase
{
    private const TODAY = '2026-12-16';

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
            $this->assertContains('notasDoPeriodo 2026-11-01 2026-11-30', $spy->calls);
        }

        $html = ReportsSummaryView::render(self::build(new SpyReportsSummarySource(), '2027-01-05'), 'tok', '2027-01-05');
        $this->assertStringContainsString('<div class="nfse-fech__month">Dezembro/2026</div>', $html);
        $this->assertStringContainsString('01/12 a 31/12/2026', $html);
        $this->assertStringContainsString('nfse_xml_122026.zip', $html);
    }

    public function testNumerosBatemComOSummaryNotasDoMes(): void
    {
        // O stub do Capsule responde ao first() do summaryNotas pela igualdade de status.
        Capsule::$rows['mod_opennfse_notas as n'] = [
            (object) ['n.status' => 'EMITIDA', 'total_notas' => 126, 'total_valor' => 42630.0],
            (object) ['n.status' => 'CANCELADA', 'total_notas' => 6, 'total_valor' => 1240.0],
        ];
        $card = (new ReportsSummaryService(new ReportsSummaryRepository(static fn (): array => [])))->fechamentoCard(self::TODAY);

        $repo = new ReportRepository();
        $filters = ['invoiceid' => '', 'data_inicial' => '2026-11-01', 'data_final' => '2026-11-30', 'cliente' => ''];
        $emitidas = $repo->summaryNotas($filters + ['status' => 'EMITIDA']);
        $canceladas = $repo->summaryNotas($filters + ['status' => 'CANCELADA']);

        $this->assertSame($emitidas['total_notas'], $card['validas']);
        $this->assertSame($canceladas['total_notas'], $card['canceladas']);
        $this->assertSame($emitidas['total_notas'] + $canceladas['total_notas'], $card['total']);
        $this->assertSame($canceladas['total_valor'], $card['valor_canceladas']);
        // Valor emitido: tudo o que foi emitido no mês (as canceladas depois inclusive), como no ZIP.
        $this->assertSame($emitidas['total_valor'] + $canceladas['total_valor'], $card['valor_emitidas']);

        // Mesmo critério de data da aba Emitidas: data de emissão da nota.
        $this->assertStringContainsString("COALESCE(n.emitida_em, CONCAT(n.competencia, ' 00:00:00'), n.created_at) >= ?", implode("\n", \WHMCS\Database\CapsuleQueryStub::$whereRaws['mod_opennfse_notas as n'] ?? []));

        $html = ReportsSummaryView::render(['period' => ReportsSummaryService::resolvePeriod([], self::TODAY), 'fechamento' => $card] + self::emptyCards(), 'tok', self::TODAY);
        $this->assertStringContainsString('R$ 43.870,00', $html);
        $this->assertStringContainsString('132 notas emitidas em novembro', $html);
        $this->assertStringContainsString('R$ 1.240,00', $html);
        $this->assertStringContainsString('6 notas canceladas depois de emitidas', $html);
        $this->assertStringContainsString('132 notas', $html);
        $this->assertStringContainsString('126 válidas e 6 canceladas', $html);
        $this->assertStringContainsString('XMLs das 132 notas e dos 6 cancelamentos, em pastas', $html);
        $this->assertStringContainsString('<code class="nfse-fech__file">nfse_xml_112026.zip</code>', $html);
        $this->assertStringContainsString('Competência = mês da data de emissão da nota. Só XML, sem PDF.', $html);
    }

    public function testBotaoEnviaOsMesmosParametrosDosAtalhosDaAbaEmitidas(): void
    {
        $html = ReportsSummaryView::render(self::build(new SpyReportsSummarySource(), self::TODAY), 'tok', self::TODAY);

        $fields = static function (string $start, string $end): string {
            return '<input type="hidden" name="module" value="OpenNfse" /><input type="hidden" name="action" value="relatoriosExportZip" />'
                . '<input type="hidden" name="token" value="tok" /><input type="hidden" name="tab" value="emitidas" />'
                . '<input type="hidden" name="invoiceid" value="" /><input type="hidden" name="data_inicial" value="' . $start . '" />'
                . '<input type="hidden" name="data_final" value="' . $end . '" /><input type="hidden" name="status" value="EMITIDA,CANCELADA" />'
                . '<input type="hidden" name="cliente" value="" /><input type="hidden" name="zip_layout" value="competencia" />';
        };
        $this->assertStringContainsString('<form class="nfse-inline-form" method="post" action="addonmodules.php">' . $fields('2026-11-01', '2026-11-30') . '<button type="submit" class="nfse-btn nfse-btn--primary nfse-fech__btn">', $html);
        $this->assertStringContainsString('Baixar ZIP de novembro</button>', $html);
        // Rodapé: os outros 2 meses fechados, com o mesmo download.
        $this->assertStringContainsString($fields('2026-10-01', '2026-10-31') . '<button type="submit" class="nfse-fech__link">', $html);
        $this->assertStringContainsString($fields('2026-09-01', '2026-09-30') . '<button type="submit" class="nfse-fech__link">', $html);
        $this->assertStringContainsString('Outubro/2026</button>', $html);
        $this->assertStringContainsString('Setembro/2026</button>', $html);
        $this->assertSame(3, substr_count($html, 'value="relatoriosExportZip"'));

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

        // A faixa vem antes dos 6 cards.
        $this->assertLessThan(strpos($html, 'nfse-resumo__grid'), strpos($html, 'nfse-fech'));
    }

    public function testBancoVazioMostraEstadoVazioEMantemOBotao(): void
    {
        $source = new ReportsSummaryRepository(static fn (): array => []);
        $data = (new ReportsSummaryService($source))->build(ReportsSummaryService::resolvePeriod([], self::TODAY), self::TODAY);
        $this->assertSame(0, $data['fechamento']['total']);

        $html = ReportsSummaryView::render($data, 'tok', self::TODAY);
        $this->assertStringContainsString('Nenhuma nota emitida em novembro. O ZIP sai sem XMLs.', $html);
        $this->assertStringNotContainsString('Valor das notas emitidas', $html);
        $this->assertStringContainsString('Baixar ZIP de novembro</button>', $html);
        $this->assertStringContainsString('<code class="nfse-fech__file">nfse_xml_112026.zip</code>', $html);
        $this->assertStringContainsString('XMLs das 0 notas e dos 0 cancelamentos, em pastas', $html);
    }

    /** @return array<string, mixed> os 6 cards sem dados */
    private static function emptyCards(): array
    {
        $data = self::build(new SpyReportsSummarySource(), self::TODAY);
        unset($data['period'], $data['fechamento']);

        return $data;
    }
}
