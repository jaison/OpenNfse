<?php

declare(strict_types=1);

namespace OpenNfse\Repositories;

use OpenNfse\Services\ReportsSummarySource;

/**
 * Leituras do resumo de Relatórios. Reaproveita as consultas das abas e da Dashboard, sempre com limite.
 * Não chama a API e não lê a pasta de XMLs.
 */
final class ReportsSummaryRepository implements ReportsSummarySource
{
    /** @var \Closure(): array<int, string> */
    private \Closure $gatewayKeys;

    /**
     * @param \Closure(): array<int, string> $gatewayKeys gateways ativos e habilitados (os mesmos da aba auditoria)
     */
    public function __construct(\Closure $gatewayKeys)
    {
        $this->gatewayKeys = $gatewayKeys;
    }

    public function falhas(int $limit): array
    {
        return (new ReportRepository())->listFalhas([], $limit);
    }

    public function countFalhas(): int
    {
        return (new ReportRepository())->countFalhas();
    }

    public function pagasSemNota(string $start, string $end, int $sampleLimit): array
    {
        $gateways = ($this->gatewayKeys)();
        if (empty($gateways)) {
            return ['has_gateways' => false, 'total' => 0, 'sample' => []];
        }

        $filters = ['data_inicial' => $start, 'data_final' => $end, 'gateways' => $gateways];
        $repo = new ReportRepository();
        $summary = $repo->summaryAuditoriaInvoices($filters);
        $total = (int) ($summary['total_invoices'] ?? 0);
        $sample = [];
        if ($total > 0 && $sampleLimit > 0) {
            foreach ($repo->listAuditoriaInvoices($filters, $sampleLimit) as $row) {
                $sample[] = (int) ($row['invoice_id'] ?? 0);
            }
        }

        return ['has_gateways' => true, 'total' => $total, 'sample' => array_values(array_filter($sample))];
    }

    public function nfseFaturaNaoPaga(string $start, string $end, int $sampleLimit): array
    {
        $filters = ['data_inicial' => $start, 'data_final' => $end, 'situacao' => UnpaidNfseReportRepository::SITUACAO_NAO_PAGA, 'cliente' => ''];
        $repo = new UnpaidNfseReportRepository();
        $summary = $repo->summary(['data_inicial' => $start, 'data_final' => $end, 'situacao' => '', 'cliente' => '']);
        $sample = [];
        if ((int) $summary['total_nao_pagas'] > 0 && $sampleLimit > 0) {
            $sample = $repo->list($filters, $sampleLimit);
        }

        return [
            'total_notas' => (int) $summary['total_notas'],
            'total_nao_pagas' => (int) $summary['total_nao_pagas'],
            'total_pagas_depois' => (int) $summary['total_pagas_depois'],
            'sample' => $sample,
        ];
    }

    public function notasDoPeriodo(string $start, string $end): array
    {
        $repo = new ReportRepository();
        $base = ['invoiceid' => '', 'data_inicial' => $start, 'data_final' => $end, 'cliente' => ''];
        $emitidas = $repo->summaryNotas($base + ['status' => 'EMITIDA']);
        $canceladas = $repo->summaryNotas($base + ['status' => 'CANCELADA']);

        return [
            'emitidas' => (int) ($emitidas['total_notas'] ?? 0),
            'canceladas' => (int) ($canceladas['total_notas'] ?? 0),
            'valor_emitidas' => (float) ($emitidas['total_valor'] ?? 0),
        ];
    }

    public function competenciaZip(string $start, string $end): array
    {
        return (new ReportRepository())->competenciaZipSummary($start, $end);
    }

    public function notasPorDia(string $start, string $end): array
    {
        return (new ReportRepository())->notasPorDiaEStatus($start, $end);
    }

    public function ultimaAuditoriaDps(): ?array
    {
        return (new DpsApiAuditRepository())->findLatestRun();
    }

    public function auditoriaDpsDoMes(string $month): ?array
    {
        return (new DpsApiAuditRepository())->findLatestRunByMonth($month);
    }

    public function logsDoPeriodo(string $start, string $end, int $limit): array
    {
        return (new LogRepository())->periodSummary($start, $end, $limit);
    }
}
