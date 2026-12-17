<?php

declare(strict_types=1);

namespace OpenNfse\Views;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Views\Dashboard\DashboardPeriod;

/**
 * Peças comuns das 6 páginas internas de Relatórios (direção "Abas internas"): cabeçalho com o seletor
 * de período à direita, abas internas grandes, card de filtros com "Mais filtros", bloco de indicadores,
 * card de tabela com as exportações no canto, rodapé com paginação, estado vazio e blocos recolhidos.
 * Funções puras que devolvem HTML com escape (parâmetros terminados em "Html" recebem HTML pronto).
 * Os links entre abas passam por ReportsController::subnavUrl(): nada de ação nem paginação.
 */
final class ReportsPage
{
    /** Título e frase curta de cada página (item do submenu, chave de ReportsNav::GROUPS), as mesmas dos cards do Resumo. */
    public const PAGES = [
        'falhas' => [
            'title' => 'Falhas de emissão',
            'summary' => 'Corrigir e reemitir',
        ],
        'fatura_nfse' => [
            'title' => 'Fatura × NFS-e',
            'summary' => 'Pagamento e nota que não batem',
        ],
        'notas' => [
            'title' => 'Notas do período',
            'summary' => 'Emitidas e canceladas',
        ],
        'historico' => [
            'title' => 'Histórico fiscal',
            'summary' => 'Linha do tempo de uma fatura',
        ],
        'integridade' => [
            'title' => 'Integridade',
            'summary' => 'DPS × API e pasta de XMLs',
        ],
        'logs' => [
            'title' => 'Logs da API',
            'summary' => 'Requisições trocadas com a API',
        ],
    ];

    /** Frase curta de cada aba original quando ela vira aba interna. */
    public const TAB_DESCRIPTIONS = [
        'emitidas' => 'Todas as notas do período, inclusive as canceladas depois',
        'cancelamentos' => 'Notas canceladas, com a data do cancelamento',
        'auditoria' => 'Fatura paga em gateway ativo que não gerou nota nem entrou na fila',
        'nfse_nao_pagas' => 'Nota emitida com a fatura em aberto, ou paga só depois',
        'auditoria_api_dps' => 'DPS do mês conferidas na API da Receita',
        'xml_auditoria' => 'Pasta de XMLs do mês comparada com as notas',
    ];

    /** Parâmetros que nunca vão num link de aba, período ou visão (ações e paginação). */
    public const NEVER_IN_LINKS = ['start_auditoria', 'sync_nsu', 'run_id', 'page', 'dps_page', 'gap_page', 'ajax', 'dps_audit_action', 'token', 'msg', 'per_page'];

    /** Opções do seletor de período por intervalo. */
    public const RANGE_OPTIONS = [
        'mes_atual' => 'Mês atual',
        'mes_anterior' => 'Mês anterior',
        'todas' => 'Todas as datas',
        'personalizado' => 'Personalizado',
    ];

    /**
     * Link de uma aba de Relatórios: ReportsController::subnavUrl() (aba e período) mais os filtros da
     * página em $extra (visão, grupo, cliente...). Ações e paginação (NEVER_IN_LINKS) nunca entram.
     *
     * @param array<string, mixed> $query período (normalmente $_GET)
     * @param array<string, mixed> $extra
     */
    public static function url(string $tab, array $query, array $extra = []): string
    {
        $periodQuery = $query;
        foreach (ReportsController::SUBNAV_KEPT_FILTERS as $key) {
            if (array_key_exists($key, $extra)) {
                $periodQuery[$key] = $extra[$key];
            }
        }
        $url = ReportsController::subnavUrl($tab, $periodQuery);
        $params = [];
        foreach ($extra as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::NEVER_IN_LINKS, true) || in_array($key, ['module', 'action', 'tab'], true) || in_array($key, ReportsController::SUBNAV_KEPT_FILTERS, true)) {
                continue;
            }
            if (!is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value !== '') {
                $params[$key] = $value;
            }
        }

        return $params === [] ? $url : $url . '&' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Período por intervalo de uma página. periodo=mes_atual|mes_anterior|hoje|7_dias|todas|personalizado, ou só
     * data_inicial/data_final (intervalo igual ao mês atual, ao anterior, a hoje ou aos 7 dias vira o atalho), ou mes (Y-m,
     * como o resumo manda para as abas mensais). Sem nada, $default ('mes_atual' ou 'todas').
     * O mês atual vai até hoje. "todas" devolve datas vazias.
     *
     * @param array<string, mixed> $query normalmente $_GET
     * @return array{key: string, start: string, end: string}
     */
    public static function rangePeriod(array $query, string $today, string $default = 'mes_atual', bool $acceptMonth = false): array
    {
        if (!DashboardPeriod::isDate($today)) {
            $today = date('Y-m-d');
        }
        $read = static function (string $key) use ($query): string {
            $value = $query[$key] ?? '';
            return is_scalar($value) ? trim((string) $value) : '';
        };
        $periodo = $read('periodo');
        $start = $read('data_inicial');
        $end = $read('data_final');
        $start = DashboardPeriod::isDate($start) ? $start : '';
        $end = DashboardPeriod::isDate($end) ? $end : '';

        $currentStart = substr($today, 0, 8) . '01';
        $previous = DashboardPeriod::resolve('mes_anterior', '', '', $today);

        if ($periodo === 'todas') {
            return ['key' => 'todas', 'start' => '', 'end' => ''];
        }
        if ($periodo === 'mes_atual') {
            return ['key' => 'mes_atual', 'start' => $currentStart, 'end' => $today];
        }
        if ($periodo === 'mes_anterior') {
            return ['key' => 'mes_anterior', 'start' => $previous['start'], 'end' => $previous['end']];
        }
        $seven = (new \DateTimeImmutable($today))->modify('-6 days')->format('Y-m-d');
        if ($periodo === 'hoje') {
            return ['key' => 'hoje', 'start' => $today, 'end' => $today];
        }
        if ($periodo === '7_dias') {
            return ['key' => '7_dias', 'start' => $seven, 'end' => $today];
        }
        if ($start === '' && $end === '' && $acceptMonth) {
            $mes = $read('mes');
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes) === 1) {
                $first = new \DateTimeImmutable($mes . '-01');
                $start = $first->format('Y-m-d');
                $end = $first->format('Y-m-t');
            }
        }
        if ($start === '' && $end === '') {
            return $default === 'todas'
                ? ['key' => 'todas', 'start' => '', 'end' => '']
                : ['key' => 'mes_atual', 'start' => $currentStart, 'end' => $today];
        }

        $currentEnd = (new \DateTimeImmutable($today))->format('Y-m-t');
        if ($start === $currentStart && ($end === $today || $end === $currentEnd)) {
            return ['key' => 'mes_atual', 'start' => $start, 'end' => $end];
        }
        if ($start === $previous['start'] && $end === $previous['end']) {
            return ['key' => 'mes_anterior', 'start' => $start, 'end' => $end];
        }
        if ($start === $today && $end === $today) {
            return ['key' => 'hoje', 'start' => $start, 'end' => $end];
        }
        if ($start === $seven && $end === $today) {
            return ['key' => '7_dias', 'start' => $start, 'end' => $end];
        }

        return ['key' => 'personalizado', 'start' => $start, 'end' => $end];
    }

    /**
     * Parâmetros de período para formulários e exportações: datas, ou periodo=todas.
     *
     * @param array{key: string, start: string, end: string} $period
     * @return array<string, string>
     */
    public static function periodParams(array $period): array
    {
        if ($period['key'] === 'todas') {
            return ['periodo' => 'todas'];
        }

        return array_filter(['data_inicial' => $period['start'], 'data_final' => $period['end']], static fn (string $v): bool => $v !== '');
    }

    /** "PERÍODO · 01/12 A 16/12/2026" (ou "todas as datas"). */
    public static function rangeEyebrow(array $period, string $allLabel = 'todas as datas'): string
    {
        if ($period['key'] === 'todas') {
            return 'Período · ' . $allLabel;
        }
        $start = (string) $period['start'];
        $end = (string) $period['end'];
        if ($start !== '' && $end !== '') {
            $label = $start === $end ? self::fmt($start, 'd/m/Y')
                : (substr($start, 0, 4) === substr($end, 0, 4) ? self::fmt($start, 'd/m') . ' a ' . self::fmt($end, 'd/m/Y') : self::fmt($start, 'd/m/Y') . ' a ' . self::fmt($end, 'd/m/Y'));
        } elseif ($start !== '') {
            $label = 'desde ' . self::fmt($start, 'd/m/Y');
        } else {
            $label = 'até ' . self::fmt($end, 'd/m/Y');
        }

        return 'Período · ' . $label;
    }

    /**
     * Seletor de período no padrão da Dashboard: "No período ‹ Dezembro 2026 ›", os atalhos Hoje e 7 dias,
     * "Todas as datas" (quando a página aceita) e "Personalizado" (form GET recolhível com as datas). As
     * setas trocam de mês. $keep são os filtros da página que seguem junto (cliente, fatura...); nunca
     * ações nem paginação.
     *
     * @param array{key: string, start: string, end: string} $period
     * @param array<int, string> $options chaves de RANGE_OPTIONS (todas e personalizado viram atalhos; os meses ficam nas setas)
     * @param array<string, mixed> $keep
     */
    public static function rangePicker(string $tab, array $period, array $options, array $keep, string $today, string $allLabel = 'todas as datas'): string
    {
        if (!DashboardPeriod::isDate($today)) {
            $today = date('Y-m-d');
        }
        $keep = self::cleanKeep($keep);
        $currentMonth = substr($today, 0, 7);
        // Mês das setas: o da data inicial; nos "7 dias" que atravessam a virada, o da data final (o de hoje).
        $base = $period['key'] === 'todas' || (string) $period['start'] === ''
            ? $currentMonth
            : substr((string) ($period['key'] === '7_dias' ? $period['end'] : $period['start']), 0, 7);
        $first = new \DateTimeImmutable($base . '-01');
        $monthLink = static function (\DateTimeImmutable $m) use ($tab, $keep, $currentMonth): string {
            $params = $m->format('Y-m') === $currentMonth
                ? ['periodo' => 'mes_atual']
                : ['data_inicial' => $m->format('Y-m-01'), 'data_final' => $m->format('Y-m-t')];

            return self::url($tab, [], $params + $keep);
        };
        $next = $first->modify('+1 month');

        $chips = [];
        if (!self::includesToday($period, $today)) {
            // Fora do mês de hoje: atalho de volta ao mês atual.
            $chips[] = ['Mês atual', self::url($tab, [], ['periodo' => 'mes_atual'] + $keep), false];
        }
        foreach (['hoje' => 'Hoje', '7_dias' => '7 dias'] as $key => $label) {
            $chips[] = [$label, self::url($tab, [], ['periodo' => $key] + $keep), $period['key'] === $key];
        }
        if (in_array('todas', $options, true)) {
            $chips[] = [self::RANGE_OPTIONS['todas'], self::url($tab, [], ['periodo' => 'todas'] + $keep), $period['key'] === 'todas'];
        }
        $custom = '';
        if (in_array('personalizado', $options, true)) {
            $custom = self::customForm(
                ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => $tab, 'periodo' => 'personalizado'] + $keep,
                (string) $period['start'],
                (string) $period['end'],
                $period['key'] === 'personalizado',
                $today
            );
        }

        return '<div class="nfse-relpage__period">' . self::periodNav(
            'No período',
            self::periodLabel($period, $allLabel),
            self::rangeEyebrow($period, $allLabel),
            $monthLink($first->modify('-1 month')),
            $next->format('Y-m') <= $currentMonth ? $monthLink($next) : '',
            $chips,
            $custom
        ) . '</div>';
    }

    /**
     * O período exibido inclui hoje? "Todas as datas" inclui.
     *
     * @param array{key: string, start: string, end: string} $period
     */
    public static function includesToday(array $period, string $today): bool
    {
        $start = (string) $period['start'];
        $end = (string) $period['end'];
        if ($period['key'] === 'todas' || ($start === '' && $end === '')) {
            return true;
        }

        return ($start === '' || $start <= $today) && ($end === '' || $end >= $today);
    }

    /**
     * Seletor de mês (abas mensais), no mesmo padrão: "Mês ‹ Novembro 2026 ›" e os atalhos Mês atual /
     * Mês anterior. Todos os links levam mes e os filtros de $keep.
     *
     * @param array<string, mixed> $keep
     */
    public static function monthPicker(string $tab, string $month, array $keep, string $today): string
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $month = substr($today, 0, 7);
        }
        $first = new \DateTimeImmutable($month . '-01');
        $prev = $first->modify('-1 month')->format('Y-m');
        $next = $first->modify('+1 month')->format('Y-m');
        $current = substr($today, 0, 7);
        $previous = (new \DateTimeImmutable(substr($today, 0, 8) . '01'))->modify('-1 month')->format('Y-m');
        $label = DashboardPeriod::monthName((int) $first->format('n')) . ' ' . $first->format('Y');
        $link = static fn (string $m): string => self::url($tab, ['mes' => $m], self::cleanKeep($keep));

        $chips = [];
        foreach ([$current => 'Mês atual', $previous => 'Mês anterior'] as $m => $text) {
            $chips[] = [$text, $link((string) $m), $month === (string) $m];
        }

        return '<div class="nfse-relpage__period">' . self::periodNav(
            'Mês',
            $label,
            'Mês de referência: ' . $label,
            $link($prev),
            $next <= $current ? $link($next) : '',
            $chips,
            ''
        ) . '</div>';
    }

    /**
     * Peça comum dos seletores (Resumo e páginas internas), com as classes da Dashboard: título, setas,
     * rótulo, atalhos (chips) e o "Personalizado" pronto em $customHtml. $nextHref vazio desativa a seta.
     *
     * @param array<int, array{0: string, 1: string, 2: bool}> $chips rótulo, link e se está ativo
     */
    public static function periodNav(string $title, string $label, string $labelTitle, string $prevHref, string $nextHref, array $chips, string $customHtml): string
    {
        $html = '<div class="nfse-relperiodnav">';
        $html .= '<span class="nfse-relperiodnav__title">' . Ui::h($title) . '</span>';
        $html .= '<div class="nfse-periodnav" role="group" aria-label="' . Ui::h($title) . '">';
        $html .= '<a class="nfse-btn nfse-btn--icon nfse-btn--xs" href="' . Ui::h($prevHref) . '" aria-label="Mês anterior">' . self::chevron('prev') . '</a>';
        $html .= '<span class="nfse-periodnav__label"' . ($labelTitle !== '' ? ' title="' . Ui::h($labelTitle) . '"' : '') . '>' . Ui::h($label) . '</span>';
        $html .= $nextHref !== ''
            ? '<a class="nfse-btn nfse-btn--icon nfse-btn--xs" href="' . Ui::h($nextHref) . '" aria-label="Próximo mês">' . self::chevron('next') . '</a>'
            : '<span class="nfse-btn nfse-btn--icon nfse-btn--xs" aria-disabled="true" aria-label="Próximo mês">' . self::chevron('next') . '</span>';
        $html .= '<nav class="nfse-chips nfse-chips--sm" aria-label="Atalhos de período">';
        foreach ($chips as [$text, $href, $current]) {
            $html .= '<a class="nfse-chip" href="' . Ui::h($href) . '"' . ($current ? ' aria-current="true"' : '') . '>' . Ui::h($text) . '</a>';
        }
        $html .= $customHtml . '</nav></div>';

        return $html . '</div>';
    }

    /**
     * "Personalizado": form GET recolhível com as duas datas (sem limite na data final).
     *
     * @param array<string, mixed> $hidden
     */
    public static function customForm(array $hidden, string $start, string $end, bool $current, string $max = ''): string
    {
        // Data final até hoje ($max), como na Dashboard: período no futuro não tem dado.
        $maxAttr = DashboardPeriod::isDate($max) ? ' max="' . Ui::h($max) . '"' : '';
        $html = '<details class="nfse-custom">';
        $html .= '<summary class="nfse-chip"' . ($current ? ' aria-current="true"' : '') . '>Personalizado</summary>';
        $html .= '<form class="nfse-custom__panel" method="get" action="addonmodules.php">';
        $html .= Ui::hidden($hidden);
        $html .= '<label class="nfse-field">Data inicial<input class="nfse-input" type="date" name="data_inicial" value="' . Ui::h($start) . '"' . $maxAttr . ' required></label>';
        $html .= '<label class="nfse-field">Data final<input class="nfse-input" type="date" name="data_final" value="' . Ui::h($end) . '"' . $maxAttr . ' required></label>';
        $html .= '<button class="nfse-btn nfse-btn--primary" type="submit">Aplicar</button>';

        return $html . '</form></details>';
    }

    /**
     * Rótulo do seletor: "Dezembro 2026" (mês), "Hoje", "Últimos 7 dias", "Todas as datas" ou o intervalo.
     *
     * @param array{key: string, start: string, end: string} $period
     */
    public static function periodLabel(array $period, string $allLabel = 'todas as datas'): string
    {
        $start = (string) $period['start'];
        $end = (string) $period['end'];
        switch ($period['key']) {
            case 'todas':
                return mb_strtoupper(mb_substr($allLabel, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($allLabel, 1, null, 'UTF-8');
            case 'hoje':
                return 'Hoje';
            case '7_dias':
                return 'Últimos 7 dias';
        }
        if (DashboardPeriod::isDate($start) && ($period['key'] === 'mes_atual' || DashboardPeriod::isFullMonth($start, $end))) {
            return DashboardPeriod::monthName((int) substr($start, 5, 2)) . ' ' . substr($start, 0, 4);
        }

        return substr(self::rangeEyebrow($period, $allLabel), strlen('Período · '));
    }

    private static function chevron(string $dir): string
    {
        return '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($dir === 'prev' ? '<path d="M15 6l-6 6 6 6"></path>' : '<path d="M9 6l6 6-6 6"></path>') . '</svg>';
    }

    /**
     * Cabeçalho da página: título e frase à esquerda, seletor de período à direita.
     */
    public static function header(string $page, string $periodHtml = ''): string
    {
        $meta = self::PAGES[$page] ?? ['title' => $page, 'summary' => ''];
        $html = '<div class="nfse-relpage__head">';
        $html .= '<div class="nfse-relpage__text"><h2 class="nfse-relpage__title" id="nfse-rel-secao">' . Ui::h($meta['title']) . '</h2>';
        if ($meta['summary'] !== '') {
            $html .= '<div class="nfse-relpage__summary">' . Ui::h($meta['summary']) . '</div>';
        }
        $html .= '</div>';

        return $html . $periodHtml . '</div>';
    }

    /**
     * Abas internas grandes. Cada item: label, href, current, desc (opcional), count e tone (selo opcional).
     *
     * @param array<int, array{label: string, href: string, current?: bool, desc?: string, count?: string, tone?: string}> $items
     */
    public static function tabs(array $items, string $ariaLabel): string
    {
        $html = '<nav class="nfse-card nfse-reltabs" aria-label="' . Ui::h($ariaLabel) . '">';
        foreach ($items as $item) {
            $current = !empty($item['current']);
            $html .= '<a class="nfse-reltabs__item" href="' . Ui::h($item['href']) . '"' . ($current ? ' aria-current="page"' : '') . '>';
            $html .= '<span class="nfse-reltabs__top"><span class="nfse-reltabs__label">' . Ui::h($item['label']) . '</span>';
            if ((string) ($item['count'] ?? '') !== '') {
                $html .= Ui::badge((string) $item['count'], (string) ($item['tone'] ?? 'neutro'));
            }
            $html .= '</span>';
            if ((string) ($item['desc'] ?? '') !== '') {
                $html .= '<span class="nfse-reltabs__desc">' . Ui::h((string) $item['desc']) . '</span>';
            }
            $html .= '</a>';
        }

        return $html . '</nav>';
    }

    /**
     * Abas internas de uma página que agrupa abas originais (ReportsNav::GROUPS): cada uma aponta para a
     * tab= original por subnavUrl(), com o período da URL atual.
     *
     * @param array<string, mixed> $query normalmente $_GET
     * @param array<string, array{count?: string, tone?: string, desc?: string}> $state por aba
     */
    public static function groupTabs(string $activeTab, array $query, array $state = []): string
    {
        $group = ReportsNav::groupOf($activeTab);
        if ($group === '') {
            return '';
        }
        $items = [];
        foreach (ReportsNav::GROUPS[$group]['tabs'] as $tab => $label) {
            $s = $state[$tab] ?? [];
            $items[] = [
                'label' => $label,
                'href' => ReportsController::subnavUrl($tab, $query),
                'current' => $tab === $activeTab,
                'desc' => (string) ($s['desc'] ?? (self::TAB_DESCRIPTIONS[$tab] ?? '')),
                'count' => (string) ($s['count'] ?? ''),
                'tone' => (string) ($s['tone'] ?? 'neutro'),
            ];
        }

        return self::tabs($items, ReportsNav::GROUPS[$group]['label']);
    }

    /**
     * Card de filtros: campos, "Mais filtros" recolhível (<details>, aberto quando algum deles tem valor),
     * uma nota opcional e as ações (Filtrar e Limpar, ou outras).
     *
     * @param array<string, string|int> $hidden
     */
    public static function filters(array $hidden, string $fieldsHtml, string $clearHref, string $ariaLabel, string $moreHtml = '', string $moreLabel = '', bool $moreOpen = false, string $note = '', string $submitLabel = 'Filtrar', string $extraActionsHtml = ''): string
    {
        $html = '<section class="nfse-card nfse-filterbar nfse-relfilter" aria-label="' . Ui::h($ariaLabel) . '">';
        $html .= '<form class="nfse-filterbar__form" method="get" action="addonmodules.php">';
        $html .= Ui::hidden($hidden);
        $html .= $fieldsHtml;
        if ($note !== '') {
            $html .= '<p class="nfse-relfilter__note">' . Ui::h($note) . '</p>';
        }
        if ($moreHtml !== '') {
            $html .= '<details class="nfse-relmore"' . ($moreOpen ? ' open' : '') . '>';
            $html .= '<summary class="nfse-relmore__toggle">Mais filtros' . ($moreLabel !== '' ? ': ' . Ui::h($moreLabel) : '') . '</summary>';
            $html .= '<div class="nfse-relmore__body">' . $moreHtml . '</div>';
            $html .= '</details>';
        }
        $html .= '<div class="nfse-filterbar__actions">' . $extraActionsHtml
            . Ui::button($submitLabel, ['primary'])
            . Ui::button('Limpar', ['ghost'], ['href' => $clearHref]) . '</div>';

        return $html . '</form></section>';
    }

    /**
     * Aviso neutro (sem cor), num card: para estado e orientação; os avisos coloridos (Ui::callout) ficam
     * só para problema real. $bodyHtml chega pronto.
     */
    public static function note(string $title, string $bodyHtml = ''): string
    {
        return '<section class="nfse-card nfse-relnote" role="status"><div class="nfse-relnote__title">' . Ui::h($title) . '</div>'
            . ($bodyHtml !== '' ? '<div class="nfse-relnote__body">' . $bodyHtml . '</div>' : '') . '</section>';
    }

    /** Campo de filtro que ocupa o espaço que sobrar na linha. */
    public static function wideField(string $label, string $controlHtml): string
    {
        return '<label class="nfse-field nfse-field--grow"><span class="nfse-field__label">' . Ui::h($label) . '</span>' . $controlHtml . '</label>';
    }

    /**
     * Bloco de indicadores: grupos (título opcional) de indicadores com rótulo, valor, linha de apoio e tom
     * (danger, warn, ok, canceled, zero). Valor inteiro 0 sem tom fica apagado.
     *
     * @param array<int, array{title?: string, items: array<int, array{label: string, value: string|int, sub?: string, tone?: string}>}> $groups
     */
    public static function kpis(array $groups): string
    {
        $html = '<section class="nfse-card nfse-relkpis" aria-label="Indicadores">';
        foreach ($groups as $group) {
            $html .= '<div class="nfse-relkpis__group">';
            if ((string) ($group['title'] ?? '') !== '') {
                $html .= '<div class="nfse-relpage__eyebrow">' . Ui::h((string) $group['title']) . '</div>';
            }
            $html .= '<div class="nfse-relkpis__items">';
            foreach ($group['items'] as $item) {
                $value = $item['value'];
                $tone = (string) ($item['tone'] ?? '');
                if ($tone === '' && is_int($value) && $value === 0) {
                    $tone = 'zero';
                }
                $display = is_int($value) ? number_format($value, 0, ',', '.') : (string) $value;
                $html .= '<div class="nfse-relkpi"><div class="nfse-relkpi__label">' . Ui::h($item['label']) . '</div>'
                    . '<div class="nfse-relkpi__value' . ($tone !== '' ? ' nfse-relkpi__value--' . Ui::h($tone) : '') . '">' . Ui::h($display) . '</div>';
                if ((string) ($item['sub'] ?? '') !== '') {
                    $html .= '<div class="nfse-relkpi__sub">' . Ui::h((string) $item['sub']) . '</div>';
                }
                $html .= '</div>';
            }
            $html .= '</div></div>';
        }

        return $html . '</section>';
    }

    /**
     * Card de tabela: título com a contagem, ferramentas (exportações) no canto, linha opcional de atalhos,
     * a tabela (ou o estado vazio) e o rodapé.
     *
     * @param array<int, string|array{0: string, 1?: string}> $columns
     * @param array{0: string, 1?: string} $empty título e texto do estado vazio
     */
    public static function tableCard(string $title, string $count, string $countTone, string $toolsHtml, array $columns, string $rowsHtml, array $empty, string $footerHtml = '', string $id = '', string $subToolsHtml = ''): string
    {
        $headingId = $id !== '' ? $id : 'nfse-rel-' . substr(md5($title), 0, 8);
        $html = '<section class="nfse-card nfse-card--table nfse-reltable" aria-labelledby="' . Ui::h($headingId) . '">';
        $html .= '<div class="nfse-reltable__head"><div class="nfse-reltable__titlewrap"><h3 class="nfse-card__title" id="' . Ui::h($headingId) . '">' . Ui::h($title) . '</h3>';
        if ($count !== '') {
            $html .= Ui::badge($count, $countTone !== '' ? $countTone : 'neutro');
        }
        $html .= '</div>';
        if ($toolsHtml !== '') {
            $html .= '<div class="nfse-reltable__tools">' . $toolsHtml . '</div>';
        }
        $html .= '</div>';
        if ($subToolsHtml !== '') {
            $html .= '<div class="nfse-reltable__sub">' . $subToolsHtml . '</div>';
        }
        $html .= '<div class="nfse-table-wrap"><table class="nfse-table">' . ReportView::thead($columns) . '<tbody>';
        $html .= $rowsHtml !== '' ? $rowsHtml : '<tr><td class="nfse-table__empty" colspan="' . max(1, count($columns)) . '">' . self::emptyState($empty[0], (string) ($empty[1] ?? '')) . '</td></tr>';
        $html .= '</tbody></table></div>';

        return $html . $footerHtml . '</section>';
    }

    /** Estado vazio: título e texto discretos, centralizados. */
    public static function emptyState(string $title, string $text = ''): string
    {
        return '<div class="nfse-relempty"><div class="nfse-relempty__title">' . Ui::h($title) . '</div>'
            . ($text !== '' ? '<div class="nfse-relempty__text">' . Ui::h($text) . '</div>' : '') . '</div>';
    }

    /**
     * Rodapé da tabela: "Exibindo…" à esquerda; "Por página" (form GET) e a paginação à direita.
     */
    public static function footer(string $summaryHtml, string $perPageHtml = '', string $pagerHtml = ''): string
    {
        return Ui::tableFooter($summaryHtml, $perPageHtml . $pagerHtml);
    }

    /**
     * Form GET "Por página": select de página e de registros por página (os mesmos campos page e per_page)
     * e Aplicar. $hidden repete os filtros.
     *
     * @param array<string, string|int> $hidden
     * @param array<int, int> $options
     */
    public static function perPage(array $hidden, int $page, int $totalPages, int $perPage, array $options): string
    {
        $pages = [];
        for ($p = 1; $p <= max(1, $totalPages); $p++) {
            $pages[$p] = (string) $p;
        }
        $per = [];
        foreach ($options as $option) {
            $per[$option] = (string) $option;
        }

        return '<form class="nfse-tfoot__form nfse-relperpage" method="get" action="addonmodules.php">'
            . Ui::hidden($hidden)
            . '<label class="nfse-relperpage__field">Página ' . Ui::select('page', $pages, (string) $page, [], 'nfse-input--sm') . '</label>'
            . '<label class="nfse-relperpage__field">Por página ' . Ui::select('per_page', $per, (string) $perPage, [], 'nfse-input--sm') . '</label>'
            . Ui::button('Aplicar', ['sm'])
            . '</form>';
    }

    /**
     * Bloco recolhido (<details>): título, resumo de uma linha e o conteúdo ao abrir.
     */
    public static function fold(string $title, string $summary, string $bodyHtml = ''): string
    {
        $html = '<details class="nfse-card nfse-relfold"><summary class="nfse-relfold__summary">'
            . '<span class="nfse-relfold__title">' . Ui::h($title) . '</span>'
            . ($summary !== '' ? '<span class="nfse-relfold__text">' . Ui::h($summary) . '</span>' : '')
            . '</summary>';
        if ($bodyHtml !== '') {
            $html .= '<div class="nfse-relfold__body">' . $bodyHtml . '</div>';
        }

        return $html . '</details>';
    }

    /** Linha de blocos recolhidos lado a lado. */
    public static function folds(string ...$foldsHtml): string
    {
        $foldsHtml = array_values(array_filter($foldsHtml, static fn (string $h): bool => $h !== ''));

        return $foldsHtml === [] ? '' : '<div class="nfse-relfolds">' . implode('', $foldsHtml) . '</div>';
    }

    /**
     * Botão GET (ex.: "Iniciar auditoria assíncrona"): form com module, action e os parâmetros ocultos.
     *
     * @param array<string, string|int> $params
     * @param array<int, string> $variants
     */
    public static function getButton(string $label, array $params, array $variants = []): string
    {
        return '<form class="nfse-inline-form" method="get" action="addonmodules.php">'
            . Ui::hidden(['module' => 'OpenNfse', 'action' => 'relatorios'] + $params)
            . Ui::button($label, $variants)
            . '</form>';
    }

    /** Fatura (link) e cliente empilhados numa célula. */
    public static function invoiceAndClient(int $invoiceId, string $client): string
    {
        return '<div class="nfse-cell-stack">' . ReportView::invoiceLink($invoiceId)
            . ($client !== '' ? '<span class="nfse-cell-meta">' . Ui::h($client) . '</span>' : '') . '</div>';
    }

    /** Contagem para selo: "1.234" ou "200+" quando a lista bateu no limite. */
    public static function count(int $n, bool $capped = false): string
    {
        return number_format($n, 0, ',', '.') . ($capped ? '+' : '');
    }

    /**
     * @param array<string, mixed> $keep
     * @return array<string, string>
     */
    private static function cleanKeep(array $keep): array
    {
        $out = [];
        foreach ($keep as $k => $v) {
            $k = (string) $k;
            if (in_array($k, self::NEVER_IN_LINKS, true) || in_array($k, ['module', 'action', 'tab', 'periodo', 'data_inicial', 'data_final', 'mes'], true) || !is_scalar($v)) {
                continue;
            }
            $v = trim((string) $v);
            if ($v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private static function fmt(string $date, string $format): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $d instanceof \DateTimeImmutable ? $d->format($format) : $date;
    }
}
