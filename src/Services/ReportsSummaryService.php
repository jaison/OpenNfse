<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Views\Dashboard\DashboardPeriod;

/**
 * Resumo de Relatórios (tab=resumo): período e dados dos 6 cards. Só lê o que a fonte entrega
 * (ReportsSummarySource); não chama a API nem lê a pasta de XMLs.
 */
final class ReportsSummaryService
{
    /** Falhas lidas para o card, o mesmo limite da aba Falhas. */
    public const FALHAS_LIMIT = 200;

    /** Linhas de prévia por card. */
    public const PREVIEW_ROWS = 3;

    /** Acima disso, as barras do card Notas do período passam a ser por mês. */
    private const WEEKLY_MAX_DAYS = 62;

    public function __construct(private ReportsSummarySource $source)
    {
    }

    /**
     * Período do resumo. Aceita periodo=mes_atual|mes_anterior|hoje|7_dias|personalizado (com data_inicial e data_final)
     * e também só data_inicial/data_final ou mes, que são os filtros que o submenu leva de uma aba para o
     * resumo: um intervalo igual ao mês atual ou ao anterior volta a ser esse atalho. O mês atual vai até hoje.
     *
     * @param array<string, mixed> $query normalmente $_GET
     * @return array{periodo: string, start: string, end: string, month: string}
     */
    public static function resolvePeriod(array $query, string $today): array
    {
        if (!DashboardPeriod::isDate($today)) {
            $today = date('Y-m-d');
        }
        $read = static function (string $key) use ($query): string {
            $value = $query[$key] ?? '';
            return is_scalar($value) ? trim((string) $value) : '';
        };

        $periodo = $read('periodo');
        $dataInicial = $read('data_inicial');
        $dataFinal = $read('data_final');
        $mes = $read('mes');

        if ($periodo === 'mes_atual') {
            return self::period('mes_atual', substr($today, 0, 8) . '01', $today);
        }
        if ($periodo === 'hoje' || $periodo === '7_dias') {
            $p = DashboardPeriod::resolve($periodo, '', '', $today);
            return self::period($periodo, $p['start'], $p['end']);
        }
        if ($periodo === 'mes_anterior') {
            $p = DashboardPeriod::resolve('mes_anterior', '', '', $today);
            return self::period('mes_anterior', $p['start'], $p['end']);
        }
        if ($periodo !== 'personalizado') {
            if ($dataInicial === '' && $dataFinal === '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes) === 1) {
                $first = new \DateTimeImmutable($mes . '-01');
                $dataInicial = $first->format('Y-m-d');
                $dataFinal = $first->format('Y-m-t');
            }
            if ($dataInicial === '' && $dataFinal === '') {
                return self::period('mes_atual', substr($today, 0, 8) . '01', $today);
            }
        }

        $p = DashboardPeriod::resolve('personalizado', $dataInicial, $dataFinal, $today);
        $currentStart = substr($today, 0, 8) . '01';
        $currentEnd = (new \DateTimeImmutable($today))->format('Y-m-t');
        if ($p['start'] === $currentStart && ($p['end'] === $today || $p['end'] === $currentEnd)) {
            return self::period('mes_atual', $currentStart, $today);
        }
        $previous = DashboardPeriod::resolve('mes_anterior', '', '', $today);
        if ($p['start'] === $previous['start'] && $p['end'] === $previous['end']) {
            return self::period('mes_anterior', $previous['start'], $previous['end']);
        }

        return self::period('personalizado', $p['start'], $p['end']);
    }

    /**
     * "Resumo de dezembro de 2026" para um mês (o atual vai até hoje) e "Resumo de 05/11 a 20/11/2026" nos demais.
     *
     * @param array{periodo: string, start: string, end: string} $period
     */
    public static function title(array $period): string
    {
        $start = $period['start'];
        $end = $period['end'];
        $isMonth = $period['periodo'] === 'mes_atual' || DashboardPeriod::isFullMonth($start, $end);
        if ($isMonth && DashboardPeriod::isDate($start)) {
            return 'Resumo de ' . self::monthLabel(substr($start, 0, 7));
        }

        return 'Resumo de ' . self::rangeLabel($start, $end);
    }

    /**
     * Rótulo do seletor de período, no padrão da Dashboard: "Dezembro 2026" para um mês (o atual vai até
     * hoje), "16/12/2026" para um dia e o intervalo nos demais casos.
     *
     * @param array{periodo: string, start: string, end: string} $period
     */
    public static function navLabel(array $period): string
    {
        $start = $period['start'];
        $end = $period['end'];
        if (($period['periodo'] === 'mes_atual' || DashboardPeriod::isFullMonth($start, $end)) && DashboardPeriod::isDate($start)) {
            return DashboardPeriod::monthName((int) substr($start, 5, 2)) . ' ' . substr($start, 0, 4);
        }

        return self::rangeLabel($start, $end);
    }

    /** "01/12 a 16/12/2026", "16/12/2026" ou "20/11/2025 a 10/01/2026". */
    public static function rangeLabel(string $start, string $end): string
    {
        if (!DashboardPeriod::isDate($start) || !DashboardPeriod::isDate($end)) {
            return '';
        }
        if ($start === $end) {
            return self::fmt($start, 'd/m/Y');
        }
        if (substr($start, 0, 4) === substr($end, 0, 4)) {
            return self::fmt($start, 'd/m') . ' a ' . self::fmt($end, 'd/m/Y');
        }

        return self::fmt($start, 'd/m/Y') . ' a ' . self::fmt($end, 'd/m/Y');
    }

    /** "dezembro de 2026" para Y-m. */
    public static function monthLabel(string $month): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1) {
            return $month;
        }

        return mb_strtolower(DashboardPeriod::monthName((int) $m[2]), 'UTF-8') . ' de ' . $m[1];
    }

    /**
     * Dados dos 6 cards.
     *
     * @param array{periodo: string, start: string, end: string, month: string} $period
     * @return array<string, mixed>
     */
    public function build(array $period, ?string $today = null): array
    {
        $start = $period['start'];
        $end = $period['end'];

        return [
            'period' => $period,
            'fechamento' => $this->fechamentoCard($today ?? date('Y-m-d')),
            'falhas' => $this->falhasCard(),
            'fatura_nfse' => $this->faturaNfseCard($period),
            'notas' => $this->notasCard($start, $end),
            'integridade' => $this->integridadeCard($period['month']) + [
                'month_label' => self::isMonthPreset($period) ? '' : self::shortMonthLabel($period['month']),
            ],
            'logs' => $this->logsCard($start, $end),
        ];
    }

    /** @return array{total: int, truncated: bool, oldest: string, recent: array<int, array<string, mixed>>} */
    private function falhasCard(): array
    {
        $rows = $this->source->falhas(self::FALHAS_LIMIT);
        $shown = count($rows);
        // Total sempre pela contagem do menu do WHMCS (mesma regra da aba); a lista só dá a prévia.
        $total = $this->source->countFalhas();
        $oldest = $shown > 0 ? (string) ($rows[$shown - 1]['data'] ?? '') : '';

        return [
            'total' => $total,
            'truncated' => $total > $shown,
            'oldest' => $oldest,
            'recent' => array_slice($rows, 0, self::PREVIEW_ROWS),
        ];
    }

    /**
     * "Pagas sem NFS-e" segue a aba auditoria, que é mensal: conta o mês da data inicial do período, o
     * mesmo que o link abre (no Mês atual e no Mês anterior é o próprio período). "NFS-e de fatura não
     * paga" usa as datas do período, como a aba nfse_nao_pagas e o link dela.
     *
     * @param array{periodo: string, start: string, end: string, month: string} $period
     * @return array<string, mixed>
     */
    private function faturaNfseCard(array $period): array
    {
        [$monthStart, $monthEnd] = self::monthRange($period['month']);
        $pagas = $this->source->pagasSemNota($monthStart, $monthEnd, self::PREVIEW_ROWS);
        $naoPagas = $this->source->nfseFaturaNaoPaga($period['start'], $period['end'], 2);

        return [
            'has_gateways' => (bool) $pagas['has_gateways'],
            'pagas_sem_nota' => (int) $pagas['total'],
            'pagas_sample' => array_values(array_map('intval', $pagas['sample'])),
            'nao_pagas' => (int) $naoPagas['total_nao_pagas'],
            'pagas_depois' => (int) $naoPagas['total_pagas_depois'],
            'nao_pagas_sample' => $naoPagas['sample'],
            'divergencias' => (int) $pagas['total'] + (int) $naoPagas['total_nao_pagas'],
            'month_label' => self::isMonthPreset($period) ? '' : self::shortMonthLabel($period['month']),
        ];
    }

    /** Mês atual ou anterior: o período já é o mês das abas mensais e o card não precisa dizer qual é. */
    public static function isMonthPreset(array $period): bool
    {
        return in_array((string) ($period['periodo'] ?? ''), ['mes_atual', 'mes_anterior'], true);
    }

    /** "novembro/2026" para Y-m. */
    public static function shortMonthLabel(string $month): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1) {
            return $month;
        }

        return mb_strtolower(DashboardPeriod::monthName((int) $m[2]), 'UTF-8') . '/' . $m[1];
    }

    /** @return array{0: string, 1: string} primeiro e último dia do mês Y-m */
    private static function monthRange(string $month): array
    {
        $first = new \DateTimeImmutable($month . '-01');

        return [$first->format('Y-m-d'), $first->format('Y-m-t')];
    }

    /**
     * Fechamento contábil: sempre o último mês fechado antes do mês de $today (a mesma regra dos atalhos
     * de ZIP por competência da aba Emitidas), sem olhar o período do resumo. Números pela mesma base do
     * ZIP: um documento por chave de acesso (reemissões contam cada nota), canceladas no mês de emissão.
     * Os outros 2 meses fechados só viram links de download.
     *
     * @return array<string, mixed>
     */
    public function fechamentoCard(string $today): array
    {
        $months = self::fechamentoMonths($today);
        $zip = $this->source->competenciaZip($months['start'], $months['end']);
        $total = (int) $zip['total'];
        $canceladas = (int) $zip['canceladas'];

        return $months + [
            'total' => $total,
            'validas' => $total - $canceladas,
            'canceladas' => $canceladas,
            'estrangeiras' => (int) $zip['estrangeiras'],
            'valor_emitidas' => (float) $zip['valor_emitidas'],
            'valor_canceladas' => (float) $zip['valor_canceladas'],
        ];
    }

    /**
     * Competência do Fechamento (último mês fechado) e os 2 meses anteriores, só com datas: sem consulta.
     * As páginas internas usam só isto (o chip mostra o estado, sem os números).
     *
     * @return array{month: string, start: string, end: string, outros: array<int, array{month: string, start: string, end: string}>}
     */
    public static function fechamentoMonths(string $today): array
    {
        $presets = ReportsController::recentCompetenciaPresets($today);
        $atual = array_pop($presets) ?? ['data_inicial' => '', 'data_final' => ''];
        $start = (string) $atual['data_inicial'];
        $outros = [];
        foreach (array_reverse($presets) as $preset) {
            $outros[] = [
                'month' => substr((string) $preset['data_inicial'], 0, 7),
                'start' => (string) $preset['data_inicial'],
                'end' => (string) $preset['data_final'],
            ];
        }

        return ['month' => substr($start, 0, 7), 'start' => $start, 'end' => (string) $atual['data_final'], 'outros' => $outros];
    }

    /** @return array<string, mixed> */
    private function notasCard(string $start, string $end): array
    {
        $notas = $this->source->notasDoPeriodo($start, $end);
        $total = (int) $notas['emitidas'] + (int) $notas['canceladas'];

        return [
            'total' => $total,
            'emitidas' => (int) $notas['emitidas'],
            'canceladas' => (int) $notas['canceladas'],
            'valor_emitidas' => (float) $notas['valor_emitidas'],
            'bars' => $total > 0 ? self::bars($start, $end, $this->source->notasPorDia($start, $end)) : [],
            'bars_by_month' => self::days($start, $end) > self::WEEKLY_MAX_DAYS,
        ];
    }

    /** @return array<string, mixed> */
    private function integridadeCard(string $month): array
    {
        $last = $this->source->ultimaAuditoriaDps();
        $monthRun = null;
        if ($last !== null) {
            $monthRun = (string) ($last['audit_month'] ?? '') === $month ? $last : $this->source->auditoriaDpsDoMes($month);
        }

        return [
            'month' => $month,
            'last' => $last !== null ? self::runInfo($last) : null,
            'month_run' => $monthRun !== null ? self::runInfo($monthRun) : null,
        ];
    }

    /** @return array{total: int, recent: array<int, array<string, mixed>>} */
    private function logsCard(string $start, string $end): array
    {
        $logs = $this->source->logsDoPeriodo($start, $end, self::PREVIEW_ROWS);

        return [
            'total' => (int) $logs['total'],
            'recent' => array_slice($logs['recent'], 0, self::PREVIEW_ROWS),
        ];
    }

    /**
     * Estado de uma execução da auditoria DPS × API: data, mês, andamento e divergências (as contagens
     * que a aba destaca em amarelo ou vermelho, mais as lacunas).
     *
     * @param array<string, mixed> $run
     * @return array{month: string, date: string, running: bool, issues: int, processed: int, total: int}
     */
    public static function runInfo(array $run): array
    {
        $status = (string) ($run['status'] ?? '');
        $date = '';
        foreach (['finished_at', 'updated_at', 'created_at'] as $field) {
            $value = trim((string) ($run[$field] ?? ''));
            if ($value !== '' && !str_starts_with($value, '0000-00-00')) {
                $date = $value;
                break;
            }
        }

        return [
            'month' => (string) ($run['audit_month'] ?? ''),
            'date' => $date,
            'running' => $status === 'running' || $status === 'pending',
            'issues' => (int) ($run['sem_chave_api_count'] ?? 0)
                + (int) ($run['nao_encontrada_count'] ?? 0)
                + (int) ($run['chave_divergente_count'] ?? 0)
                + (int) ($run['erro_api_count'] ?? 0)
                + (int) ($run['gap_count'] ?? 0),
            'processed' => (int) ($run['processed_items'] ?? 0),
            'total' => (int) ($run['total_items'] ?? 0),
        ];
    }

    /**
     * Barras do card Notas do período: semanas de 7 dias a partir do início ("01 a 07/12", "15 e 16/12")
     * ou, em período longo, meses ("nov/2026").
     *
     * @param array<string, array{validas: int, canceladas: int}> $perDay
     * @return array<int, array{label: string, value: int, validas: int, canceladas: int}>
     */
    public static function bars(string $start, string $end, array $perDay): array
    {
        if (!DashboardPeriod::isDate($start) || !DashboardPeriod::isDate($end) || $start > $end) {
            return [];
        }

        $byMonth = self::days($start, $end) > self::WEEKLY_MAX_DAYS;
        $bars = [];
        $cursor = new \DateTimeImmutable($start);
        $last = new \DateTimeImmutable($end);
        while ($cursor <= $last) {
            $bucketEnd = $byMonth ? new \DateTimeImmutable($cursor->format('Y-m-t')) : $cursor->modify('+6 days');
            if ($bucketEnd > $last) {
                $bucketEnd = $last;
            }
            $validas = 0;
            $canceladas = 0;
            for ($d = $cursor; $d <= $bucketEnd; $d = $d->modify('+1 day')) {
                $validas += (int) ($perDay[$d->format('Y-m-d')]['validas'] ?? 0);
                $canceladas += (int) ($perDay[$d->format('Y-m-d')]['canceladas'] ?? 0);
            }
            $bars[] = [
                'label' => $byMonth
                    ? mb_strtolower(mb_substr(DashboardPeriod::monthName((int) $cursor->format('n')), 0, 3, 'UTF-8'), 'UTF-8') . '/' . $cursor->format('Y')
                    : self::weekLabel($cursor, $bucketEnd),
                'value' => $validas + $canceladas,
                'validas' => $validas,
                'canceladas' => $canceladas,
            ];
            $cursor = $bucketEnd->modify('+1 day');
        }

        return $bars;
    }

    private static function weekLabel(\DateTimeImmutable $from, \DateTimeImmutable $to): string
    {
        if ($from == $to) {
            return $from->format('d/m');
        }
        $joiner = $from->modify('+1 day') == $to ? ' e ' : ' a ';
        if ($from->format('Y-m') === $to->format('Y-m')) {
            return $from->format('d') . $joiner . $to->format('d/m');
        }

        return $from->format('d/m') . $joiner . $to->format('d/m');
    }

    private static function days(string $start, string $end): int
    {
        if (!DashboardPeriod::isDate($start) || !DashboardPeriod::isDate($end)) {
            return 0;
        }

        return (int) (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
    }

    /** @return array{periodo: string, start: string, end: string, month: string} */
    private static function period(string $periodo, string $start, string $end): array
    {
        // Abas mensais: o mês da data inicial; nos "7 dias" que atravessam a virada, o mês da data final (o de hoje).
        return ['periodo' => $periodo, 'start' => $start, 'end' => $end, 'month' => substr($periodo === '7_dias' ? $end : $start, 0, 7)];
    }

    private static function fmt(string $date, string $format): string
    {
        return (new \DateTimeImmutable($date))->format($format);
    }
}
