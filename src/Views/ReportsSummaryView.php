<?php

declare(strict_types=1);

namespace OpenNfse\Views;

use OpenNfse\Controllers\NfseNaoPagasReportController;
use OpenNfse\Controllers\ReportsController;
use OpenNfse\Services\ReportsSummaryService;

/**
 * Página inicial de Relatórios (tab=resumo), no estilo da Dashboard: o submenu (com o chip e o painel do
 * Fechamento, prontos em $navHtml), o card do período e 6 cards, um por relatório. Cada card tem título,
 * uma linha curta, o número principal e 2 ou 3 linhas de prévia; cor só no ponto e no número.
 * Só monta HTML com os dados de ReportsSummaryService::build(); não acessa banco, API nem disco.
 * Os links das abas passam por ReportsController::subnavUrl() (só tab e filtros de período).
 */
final class ReportsSummaryView
{
    private const SEARCH_ICON = '<svg class="nfse-resumo__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-4-4"></path></svg>';

    /**
     * @param array<string, mixed> $data ReportsSummaryService::build()
     * @param string $navHtml submenu e Fechamento (ReportsNav::render), já montados pelo controlador
     */
    public static function render(array $data, string $token, string $today, string $navHtml = ''): string
    {
        $period = $data['period'];
        $html = '<div class="nfse-ui nfse-page nfse-resumo">';
        $html .= $navHtml;
        $html .= self::periodCard($period, $today);
        $html .= '<div class="nfse-resumo__grid">';
        $html .= self::falhasCard($data['falhas']);
        $html .= self::faturaNfseCard($data['fatura_nfse'], $period);
        $html .= self::notasCard($data['notas'], $period, $token);
        $html .= self::historicoCard($period);
        $html .= self::integridadeCard($data['integridade']);
        $html .= self::logsCard($data['logs'], $period);
        $html .= '</div></div>';

        return $html;
    }

    /**
     * Link de uma aba com o período do resumo: datas (abas por intervalo) ou mês (abas mensais).
     *
     * @param array{start: string, end: string, month: string} $period
     */
    public static function tabUrl(string $tab, array $period, bool $byMonth = false): string
    {
        $query = $byMonth
            ? ['mes' => $period['month']]
            : ['data_inicial' => $period['start'], 'data_final' => $period['end']];

        return ReportsController::subnavUrl($tab, $query);
    }

    /**
     * Card do período, igual ao da Dashboard: "No período ‹ Dezembro 2026 ›", Hoje, 7 dias e Personalizado,
     * com o intervalo à direita. As setas abrem o mês inteiro (o atual vai até hoje).
     *
     * @param array{periodo: string, start: string, end: string, month: string} $period
     */
    private static function periodCard(array $period, string $today): string
    {
        $currentMonth = substr($today, 0, 7);
        $first = new \DateTimeImmutable($period['month'] . '-01');
        $monthUrl = static function (\DateTimeImmutable $m) use ($currentMonth): string {
            return $m->format('Y-m') === $currentMonth
                ? self::resumoUrl(['periodo' => 'mes_atual'])
                : self::resumoUrl(['data_inicial' => $m->format('Y-m-01'), 'data_final' => $m->format('Y-m-t')]);
        };
        $next = $first->modify('+1 month');
        $chips = [];
        if (!ReportsPage::includesToday(['key' => $period['periodo'], 'start' => $period['start'], 'end' => $period['end']], $today)) {
            // Fora do mês de hoje: atalho de volta ao mês atual.
            $chips[] = ['Mês atual', self::resumoUrl(['periodo' => 'mes_atual']), false];
        }
        foreach (['hoje' => 'Hoje', '7_dias' => '7 dias'] as $key => $label) {
            $chips[] = [$label, self::resumoUrl(['periodo' => $key]), $period['periodo'] === $key];
        }
        $custom = ReportsPage::customForm(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo', 'periodo' => 'personalizado'],
            $period['start'],
            $period['end'],
            // Mês inteiro (aberto pelas setas) não marca Personalizado: o rótulo já diz o mês.
            $period['periodo'] === 'personalizado'
                && !($period['start'] === $first->format('Y-m-01') && $period['end'] === $first->format('Y-m-t')),
            $today
        );

        return '<section class="nfse-card nfse-relperiod" aria-label="Período do resumo">'
            . ReportsPage::periodNav(
                'No período',
                ReportsSummaryService::navLabel($period),
                '',
                $monthUrl($first->modify('-1 month')),
                $next->format('Y-m') <= $currentMonth ? $monthUrl($next) : '',
                $chips,
                $custom
            )
            . '<span class="nfse-relperiod__range">' . Ui::h(ReportsSummaryService::rangeLabel($period['start'], $period['end'])) . '</span>'
            . '</section>';
    }

    /** @param array<string, mixed> $card */
    private static function falhasCard(array $card): string
    {
        $total = (int) $card['total'];
        $number = '';
        $preview = '';
        if ($total > 0) {
            $oldest = self::shortDate((string) $card['oldest']);
            $text = $total === 1 ? 'aberta' : 'abertas';
            if ($oldest !== '') {
                $text .= ($card['truncated'] ? ' · mais antiga listada ' : ' · mais antiga ') . $oldest;
            }
            $number = self::number(self::int($total), $text, 'danger');
            foreach ($card['recent'] as $row) {
                $invoiceId = (int) ($row['invoiceid'] ?? 0);
                $erro = trim((string) ($row['erro'] ?? ''));
                $cliente = self::clientName($row);
                $preview .= self::row(
                    ($invoiceId > 0 ? '#' . $invoiceId : 'Sem fatura') . ' · ' . ($erro !== '' ? self::truncate($erro, 60) : '-'),
                    self::shortDate((string) ($row['data'] ?? '')),
                    ['title' => trim(($cliente !== '' ? $cliente . ' · ' : '') . $erro)]
                );
            }
        } else {
            $preview = self::emptyText('Nenhuma falha aberta.');
        }

        return self::card(
            'falhas',
            'Falhas de emissão',
            'Corrigir e reemitir',
            $number,
            $preview,
            Ui::button($total > 0 ? 'Corrigir falhas' : 'Ver falhas', [], ['href' => ReportsController::subnavUrl('falhas', [])])
        );
    }

    /**
     * @param array<string, mixed> $card
     * @param array{start: string, end: string, month: string} $period
     */
    private static function faturaNfseCard(array $card, array $period): string
    {
        $divergencias = (int) $card['divergencias'];
        $pagas = (int) $card['pagas_sem_nota'];
        $naoPagas = (int) $card['nao_pagas'];
        $hasGateways = (bool) $card['has_gateways'];
        // Período personalizado: "pagas sem nota" é do mês da aba auditoria (o mesmo do link), e a linha diz qual.
        $monthLabel = (string) ($card['month_label'] ?? '');

        $number = self::number(self::int($divergencias), $divergencias === 1 ? 'divergência' : 'divergências', $divergencias > 0 ? 'warn' : '');

        $naoPagasParts = [];
        foreach ((array) $card['nao_pagas_sample'] as $row) {
            $numero = trim((string) ($row['numero_nf'] ?? ''));
            $invoiceId = (int) ($row['invoiceid'] ?? 0);
            $naoPagasParts[] = ($numero !== '' ? 'NFS-e ' . $numero : 'NFS-e') . ($invoiceId > 0 ? ' (#' . $invoiceId . ')' : '');
        }
        $naoPagasSub = implode(', ', $naoPagasParts);
        if ($naoPagas > count($naoPagasParts) && $naoPagasParts !== []) {
            $naoPagasSub .= ' e mais ' . ($naoPagas - count($naoPagasParts));
        }

        $preview = self::row(
            'Pagas sem nota' . ($monthLabel !== '' ? ' em ' . $monthLabel : ''),
            $hasGateways ? self::int($pagas) : 'sem gateway',
            [
                'href' => self::tabUrl('auditoria', $period, true),
                'strong' => $hasGateways,
                'title' => $hasGateways ? self::invoiceList((array) $card['pagas_sample'], $pagas) : 'Nenhum gateway ativo para conferir.',
            ]
        );
        $preview .= self::row('Nota de fatura não paga', self::int($naoPagas), [
            'href' => self::tabUrl(NfseNaoPagasReportController::TAB, $period),
            'strong' => true,
            'title' => $naoPagasSub,
        ]);
        $pagasDepois = (int) $card['pagas_depois'];
        if ($pagasDepois > 0) {
            $preview .= self::row('Fatura paga após a emissão', self::int($pagasDepois), ['href' => self::tabUrl(NfseNaoPagasReportController::TAB, $period)]);
        }

        $target = $pagas === 0 && $naoPagas > 0 ? self::tabUrl(NfseNaoPagasReportController::TAB, $period) : self::tabUrl('auditoria', $period, true);

        return self::card(
            'fatura-nfse',
            'Fatura × NFS-e',
            'Pagamento e nota que não batem',
            $number,
            $preview,
            Ui::button('Ver divergências', [], ['href' => $target])
        );
    }

    /**
     * @param array<string, mixed> $card
     * @param array{start: string, end: string, month: string} $period
     */
    private static function notasCard(array $card, array $period, string $token): string
    {
        $total = (int) $card['total'];
        $canceladas = (int) $card['canceladas'];

        $number = '';
        $preview = '';
        if ($total > 0) {
            $text = $total === 1 ? '1 nota' : self::int($total) . ' notas';
            if ($canceladas > 0) {
                $text .= ' · ' . self::int($canceladas) . ($canceladas === 1 ? ' cancelada' : ' canceladas');
            }
            $number = self::number(self::money((float) $card['valor_emitidas']), $text);
            // Uma linha por semana (ou por mês, em período longo): total e, discreto, quantas foram canceladas.
            foreach ((array) $card['bars'] as $bar) {
                $validas = (int) $bar['validas'];
                $canceladasBar = (int) $bar['canceladas'];
                $preview .= self::row(
                    (string) $bar['label'],
                    self::int((int) $bar['value']) . ($canceladasBar > 0 ? ' · ' . self::int($canceladasBar) . ' canc.' : ''),
                    ['title' => self::int($validas) . ($validas === 1 ? ' válida' : ' válidas') . ' e ' . self::int($canceladasBar) . ($canceladasBar === 1 ? ' cancelada' : ' canceladas')]
                );
            }
        } else {
            $preview = self::emptyText('Nenhuma nota emitida ou cancelada no período.');
        }

        // Mesma exportação CSV da aba Emitidas, com os filtros padrão dela no período do resumo.
        $export = ReportView::postButton('relatoriosExport', 'Exportar', [
            'tab' => 'emitidas',
            'invoiceid' => '',
            'data_inicial' => $period['start'],
            'data_final' => $period['end'],
            'status' => 'EMITIDA,CANCELADA',
            'cliente' => '',
        ], $token, 'nfse-btn');

        return self::card(
            'notas',
            'Notas do período',
            'Emitidas e canceladas',
            $number,
            $preview,
            Ui::button('Ver notas', [], ['href' => self::tabUrl('emitidas', $period)]) . $export
        );
    }

    /** @param array{start: string, end: string, month: string} $period */
    private static function historicoCard(array $period): string
    {
        // Envia para a aba com os parâmetros que ela já aceita: mes e invoiceid.
        $formId = 'nfse-resumo-historico-busca';
        $preview = '<form class="nfse-resumo__search" id="' . $formId . '" method="get" action="addonmodules.php" role="search">'
            . Ui::hidden(['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'historico_fiscal', 'mes' => $period['month']])
            . '<label class="nfse-resumo__searchfield"><span class="nfse-sr-only">Nº da fatura</span>'
            . self::SEARCH_ICON
            . '<input class="nfse-input" type="text" name="invoiceid" inputmode="numeric" placeholder="Nº da fatura" autocomplete="off"'
            . ' title="' . Ui::h('Emissões e cancelamentos de ' . ReportsSummaryService::monthLabel($period['month']) . '. Em branco, lista o mês inteiro.') . '"></label>'
            . '</form>';

        return self::card(
            'historico',
            'Histórico fiscal',
            'Linha do tempo de uma fatura',
            '',
            $preview,
            '<button type="submit" class="nfse-btn" form="' . $formId . '">Buscar</button>'
        );
    }

    /** @param array<string, mixed> $card */
    private static function integridadeCard(array $card): string
    {
        $month = (string) $card['month'];
        // Período personalizado: a aba é mensal; os textos dizem o mês (com o ano) que o link abre.
        $monthLabel = (string) ($card['month_label'] ?? '');
        $monthName = $monthLabel !== '' ? $monthLabel : self::monthName($month);
        $last = $card['last'];
        $monthRun = $card['month_run'];
        $period = ['start' => '', 'end' => '', 'month' => $month];

        if ($last === null) {
            $number = self::number('—', 'nenhuma conferência');
            $dpsRight = 'nenhuma';
            $dpsOptions = ['title' => 'Procura lacunas de numeração. Nenhuma conferência registrada.'];
        } else {
            $lastDate = self::shortDate((string) $last['date']);
            $text = 'última conferência';
            if ($monthRun === null) {
                $text .= ' · ' . $monthName . ' não conferido';
            } elseif (self::shortDate((string) $monthRun['date']) !== $lastDate || (string) $last['month'] !== $month) {
                $text .= ' · ' . $monthName . ' em ' . self::shortDate((string) $monthRun['date']);
            }
            $number = self::number($lastDate ?: '—', $text);
            $when = 'Em ' . ($lastDate ?: '-') . ' (' . self::monthName((string) $last['month']) . ')';
            if ($last['running']) {
                $dpsRight = 'em andamento · ' . self::int((int) $last['processed']) . ' de ' . self::int((int) $last['total']);
                $dpsOptions = ['title' => $when . ': em andamento.'];
            } elseif ($last['issues'] > 0) {
                $dpsRight = self::int((int) $last['issues']) . ($last['issues'] === 1 ? ' divergência' : ' divergências');
                $dpsOptions = ['title' => $when . '.', 'dot' => 'warn'];
            } else {
                $dpsRight = 'sem divergências';
                $dpsOptions = ['title' => $when . ': tudo certo.'];
            }
        }

        $preview = self::row(
            $monthLabel !== '' ? 'DPS de ' . $monthLabel . ' × API da Receita' : 'DPS × API da Receita',
            $dpsRight,
            $dpsOptions + ['href' => self::tabUrl('auditoria_api_dps', $period, true)]
        );
        $preview .= self::row('Pasta de XMLs', 'manual', ['href' => self::tabUrl('xml_auditoria', $period, true), 'title' => 'Procura XMLs órfãos. Só roda ao clicar.']);

        // Só abre a aba; a auditoria começa quando a pessoa clicar em "Iniciar auditoria assíncrona" lá.
        return self::card(
            'integridade',
            'Integridade',
            'DPS × API e pasta de XMLs',
            $number,
            $preview,
            Ui::button('Conferir ' . $monthName, [], ['href' => self::tabUrl('auditoria_api_dps', $period, true)])
        );
    }

    /**
     * @param array<string, mixed> $card
     * @param array{start: string, end: string, month: string} $period
     */
    private static function logsCard(array $card, array $period): string
    {
        $total = (int) $card['total'];
        $number = '';
        $preview = '';
        if ($total > 0) {
            $number = self::number(self::int($total), 'no período');
            foreach ($card['recent'] as $row) {
                $invoiceId = (int) ($row['invoiceid'] ?? 0);
                $preview .= self::row(
                    (string) ($row['tipo'] ?? ''),
                    self::shortDate((string) ($row['created_at'] ?? ''), 'd/m H:i'),
                    ['title' => ($invoiceId > 0 ? 'Fatura #' . $invoiceId . ' · ' : '') . 'Log #' . (int) ($row['id'] ?? 0)]
                );
            }
        } else {
            $preview = self::emptyText('Nenhuma requisição registrada no período.');
        }

        return self::card(
            'logs',
            'Logs da API',
            'Requisições trocadas com a API',
            $number,
            $preview,
            Ui::button('Ver logs', [], ['href' => self::tabUrl('logs', $period)])
        );
    }

    private static function card(string $id, string $title, string $sub, string $number, string $preview, string $actions): string
    {
        $titleId = 'nfse-resumo-' . $id;

        return '<section class="nfse-card nfse-resumo__card" aria-labelledby="' . $titleId . '">'
            . '<div class="nfse-resumo__cardhead"><h3 class="nfse-resumo__cardtitle" id="' . $titleId . '">' . Ui::h($title) . '</h3>'
            . '<p class="nfse-resumo__text">' . Ui::h($sub) . '</p></div>'
            . $number
            . '<div class="nfse-resumo__preview">' . $preview . '</div>'
            . '<div class="nfse-resumo__actions">' . $actions . '</div>'
            . '</section>';
    }

    /** Número principal; tone danger pinta ponto e número, warn só o ponto. */
    private static function number(string $value, string $text, string $tone = ''): string
    {
        $dot = $tone !== '' ? '<span class="nfse-dot nfse-dot--' . $tone . '" aria-hidden="true"></span>' : '';

        return '<div class="nfse-resumo__number">' . $dot . '<span class="nfse-resumo__value nfse-num' . ($tone === 'danger' ? ' nfse-resumo__value--danger' : '') . '">' . Ui::h($value) . '</span>'
            . '<span class="nfse-resumo__numtext">' . Ui::h($text) . '</span></div>';
    }

    /**
     * Linha da prévia: texto à esquerda (link com href), valor à direita. Opções: href, title (dica com o
     * detalhe), strong (valor em destaque) e dot (warn).
     *
     * @param array{href?: string, title?: string, strong?: bool, dot?: string} $o
     */
    private static function row(string $left, string $right, array $o = []): string
    {
        $title = trim((string) ($o['title'] ?? ''));
        $leftHtml = ($o['href'] ?? '') !== '' ? '<a href="' . Ui::h((string) $o['href']) . '">' . Ui::h($left) . '</a>' : Ui::h($left);
        $dot = ($o['dot'] ?? '') !== '' ? '<span class="nfse-dot nfse-dot--' . Ui::h((string) $o['dot']) . '" aria-hidden="true"></span>' : '';

        return '<div class="nfse-resumo__row"' . ($title !== '' ? ' title="' . Ui::h($title) . '"' : '') . '>'
            . '<span class="nfse-resumo__rowtitle">' . $leftHtml . '</span>'
            . '<span class="nfse-resumo__rowside' . (!empty($o['strong']) ? ' nfse-resumo__rowside--strong' : '') . '">' . $dot . Ui::h($right) . '</span>'
            . '</div>';
    }

    private static function emptyText(string $text): string
    {
        return '<div class="nfse-resumo__empty">' . Ui::h($text) . '</div>';
    }

    /** "#10468 e #10473", "#1, #2, #3 e mais 4". @param array<int, int> $ids */
    private static function invoiceList(array $ids, int $total): string
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return '';
        }
        $parts = array_map(static fn (int $id): string => '#' . $id, $ids);
        if ($total > count($parts)) {
            return implode(', ', $parts) . ' e mais ' . ($total - count($parts));
        }
        if (count($parts) === 1) {
            return $parts[0];
        }
        $lastPart = array_pop($parts);

        return implode(', ', $parts) . ' e ' . $lastPart;
    }

    /** @param array<string, mixed> $query */
    private static function resumoUrl(array $query): string
    {
        return 'addonmodules.php?module=OpenNfse&action=relatorios&' . http_build_query(['tab' => 'resumo'] + $query, '', '&', PHP_QUERY_RFC3986);
    }

    private static function monthName(string $month): string
    {
        return preg_match('/^\d{4}-(\d{2})$/', $month, $m) === 1
            ? mb_strtolower(Dashboard\DashboardPeriod::monthName((int) $m[1]), 'UTF-8')
            : $month;
    }

    /** @param array<string, mixed> $row */
    private static function clientName(array $row): string
    {
        $company = trim((string) ($row['companyname'] ?? ''));
        if ($company !== '') {
            return $company;
        }

        return trim(trim((string) ($row['firstname'] ?? '')) . ' ' . trim((string) ($row['lastname'] ?? '')));
    }

    private static function shortDate(string $value, string $format = 'd/m'): string
    {
        $value = trim($value);
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return '';
        }
        $ts = strtotime($value);

        return $ts === false ? '' : date($format, $ts);
    }

    private static function truncate(string $text, int $max): string
    {
        return mb_strlen($text, 'UTF-8') > $max ? rtrim(mb_substr($text, 0, $max, 'UTF-8')) . '…' : $text;
    }

    private static function int(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private static function money(float $value): string
    {
        return 'R$ ' . number_format($value, 2, ',', '.');
    }
}
