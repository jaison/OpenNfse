<?php

declare(strict_types=1);

namespace OpenNfse\Views;

use OpenNfse\Controllers\NfseNaoPagasReportController;
use OpenNfse\Controllers\ReportsController;
use OpenNfse\Services\ReportsSummaryService;

/**
 * Página inicial de Relatórios (tab=resumo): cabeçalho com o período e 6 cards, um por relatório.
 * Só monta HTML com os dados de ReportsSummaryService::build(); não acessa banco, API nem disco.
 * Os links das abas passam por ReportsController::subnavUrl() (só tab e filtros de período).
 */
final class ReportsSummaryView
{
    private const ICONS = [
        'falhas' => '<circle cx="12" cy="12" r="9"></circle><path d="M12 7.5v5.5M12 16.5v.5"></path>',
        'fatura' => '<path d="M16 3h5v5M4 20L21 3M21 16v5h-5M15 15l6 6M4 4l5 5"></path>',
        'notas' => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><path d="M14 3v6h6M8 13h8M8 17h8"></path>',
        'busca' => '<circle cx="11" cy="11" r="7"></circle><path d="M20 20l-4-4"></path>',
        'integridade' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"></path>',
        'logs' => '<path d="M4 17l6-5-6-5M12 19h8"></path>',
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"></path>',
        'fechamento' => '<rect x="3" y="7" width="18" height="13" rx="2"></rect><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M3 13h18"></path>',
        'info' => '<circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8v.5"></path>',
    ];

    /**
     * @param array<string, mixed> $data ReportsSummaryService::build()
     */
    public static function render(array $data, string $token, string $today): string
    {
        $period = $data['period'];
        $html = '<div class="nfse-ui nfse-page nfse-resumo">';
        // O fechamento vem antes do título: o período escolhido vale só para os 6 cards.
        if (isset($data['fechamento'])) {
            $html .= self::fechamentoCard($data['fechamento'], $token);
        }
        $html .= self::header($period, $today);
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

    /** @param array{periodo: string, start: string, end: string, month: string} $period */
    private static function header(array $period, string $today): string
    {
        $html = '<div class="nfse-resumo__head">';
        $html .= '<div class="nfse-resumo__headtext">';
        $html .= '<h2 class="nfse-resumo__title">' . Ui::h(ReportsSummaryService::title($period)) . '</h2>';
        $html .= '</div>';

        $html .= '<div class="nfse-resumo__period">';
        $html .= '<span class="nfse-resumo__range">' . Ui::h(ReportsSummaryService::rangeLabel($period['start'], $period['end'])) . '</span>';
        $html .= '<nav class="nfse-chips nfse-chips--sm" aria-label="Período do resumo">';
        foreach (['mes_atual' => 'Mês atual', 'mes_anterior' => 'Mês anterior'] as $key => $label) {
            $html .= '<a class="nfse-chip" href="' . Ui::h(self::resumoUrl(['periodo' => $key])) . '"'
                . ($period['periodo'] === $key ? ' aria-current="true"' : '') . '>' . Ui::h($label) . '</a>';
        }
        $custom = $period['periodo'] === 'personalizado';
        $html .= '<details class="nfse-custom">';
        $html .= '<summary class="nfse-chip"' . ($custom ? ' aria-current="true"' : '') . '>Personalizado</summary>';
        $html .= '<form class="nfse-custom__panel" method="get" action="addonmodules.php">';
        $html .= Ui::hidden(['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'resumo', 'periodo' => 'personalizado']);
        $html .= '<label class="nfse-field">Data inicial<input class="nfse-input" type="date" name="data_inicial" value="' . Ui::h($period['start']) . '" required></label>';
        $html .= '<label class="nfse-field">Data final<input class="nfse-input" type="date" name="data_final" value="' . Ui::h($period['end']) . '" max="' . Ui::h($today) . '" required></label>';
        $html .= '<button class="nfse-btn nfse-btn--primary" type="submit">Aplicar</button>';
        $html .= '</form></details>';
        $html .= '</nav></div>';

        return $html . '</div>';
    }

    /** @param array<string, mixed> $card */
    private static function falhasCard(array $card): string
    {
        $total = (int) $card['total'];
        $hasFalhas = $total > 0;

        $number = '';
        $preview = '';
        if ($hasFalhas) {
            $oldest = self::shortDate((string) $card['oldest']);
            $text = $total === 1 ? 'falha aberta' : 'falhas abertas';
            if ($oldest !== '') {
                $text .= $total === 1
                    ? ', de ' . $oldest
                    : ($card['truncated'] ? '; a mais antiga listada é de ' : '; a mais antiga é de ') . $oldest;
            }
            $number = self::number(self::int($total), $text, 'danger');
            foreach ($card['recent'] as $row) {
                $invoiceId = (int) ($row['invoiceid'] ?? 0);
                $cliente = self::clientName($row);
                $title = ($invoiceId > 0 ? 'Fatura #' . $invoiceId : 'Sem fatura') . ($cliente !== '' ? ' · ' . $cliente : '');
                $erro = trim((string) ($row['erro'] ?? ''));
                $preview .= self::row($title, $erro !== '' ? self::truncate($erro, 90) : '-', self::shortDate((string) ($row['data'] ?? '')));
            }
        } else {
            $preview = self::emptyText('Nenhuma falha aberta. As notas com erro ou rejeitadas aparecem aqui.');
        }

        return self::card([
            'id' => 'falhas',
            'icon' => 'falhas',
            'title' => 'Falhas de emissão',
            'badge' => $hasFalhas ? ['Ação necessária', 'danger'] : ['Sem falhas', 'ok'],
            'tone' => $hasFalhas ? 'danger' : '',
            'text' => 'Notas que deram erro ou foram rejeitadas e só saem com correção manual.',
            'number' => $number,
            'preview' => $preview,
            'actions' => Ui::button($hasFalhas ? 'Corrigir falhas' : 'Ver falhas', $hasFalhas ? ['primary'] : [], ['href' => ReportsController::subnavUrl('falhas', [])]),
        ]);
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
        // Período personalizado: "pagas sem nota" é do mês da aba auditoria (o mesmo do link), e o card diz qual.
        $monthLabel = (string) ($card['month_label'] ?? '');
        $scope = $monthLabel === '' ? ' no período' : '';

        $number = $divergencias > 0
            ? self::number(self::int($divergencias), ($divergencias === 1 ? 'divergência' : 'divergências') . ' entre pagamento e nota' . $scope, 'warn')
            : '';

        $pagasSub = !$hasGateways
            ? 'Nenhum gateway ativo para conferir.'
            : self::invoiceList((array) $card['pagas_sample'], $pagas);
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
        $pagasDepois = (int) $card['pagas_depois'];
        if ($pagasDepois > 0) {
            $naoPagasSub .= ($naoPagasSub !== '' ? '. ' : '') . ($pagasDepois === 1 ? '1 nota de fatura paga após a emissão' : $pagasDepois . ' notas de fatura paga após a emissão');
        }

        $preview = '<div class="nfse-resumo__boxes">';
        $preview .= self::box(
            self::tabUrl('auditoria', $period, true),
            $hasGateways ? self::int($pagas) : '—',
            ($pagas === 1 ? 'fatura paga sem nota' : 'faturas pagas sem nota') . ($monthLabel !== '' ? ' em ' . $monthLabel : ''),
            $pagasSub,
            $pagas > 0
        );
        $preview .= self::box(
            self::tabUrl(NfseNaoPagasReportController::TAB, $period),
            self::int($naoPagas),
            $naoPagas === 1 ? 'nota de fatura não paga' : 'notas de fatura não paga',
            $naoPagasSub,
            $naoPagas > 0
        );
        $preview .= '</div>';

        $target = $pagas === 0 && $naoPagas > 0 ? self::tabUrl(NfseNaoPagasReportController::TAB, $period) : self::tabUrl('auditoria', $period, true);

        return self::card([
            'id' => 'fatura-nfse',
            'icon' => 'fatura',
            'title' => 'Fatura × NFS-e',
            'badge' => $divergencias > 0 ? ['Atenção', 'warn'] : ['Sem divergências', 'ok'],
            'text' => 'Pagamento e nota que não batem: fatura paga sem nota, ou nota de fatura não paga.',
            'number' => $number,
            'preview' => $preview,
            'actions' => Ui::button('Ver divergências', [], ['href' => $target]),
        ]);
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
                $text .= $canceladas === 1 ? ', uma delas cancelada' : ', ' . self::int($canceladas) . ' delas canceladas';
            }
            $number = self::number(self::money((float) $card['valor_emitidas']), $text);
            $bars = (array) $card['bars'];
            $max = 0;
            foreach ($bars as $bar) {
                $max = max($max, (int) $bar['value']);
            }
            $preview .= '<div class="nfse-resumo__barshead"><span class="nfse-resumo__label">' . ($card['bars_by_month'] ? 'Notas por mês' : 'Notas por semana') . '</span>'
                . '<span class="nfse-resumo__legend"><span class="nfse-resumo__key">Válidas</span><span class="nfse-resumo__key nfse-resumo__key--canceled">Canceladas</span></span></div>';
            $preview .= '<ul class="nfse-resumo__bars">';
            foreach ($bars as $bar) {
                $validas = (int) $bar['validas'];
                $canceladasBar = (int) $bar['canceladas'];
                $fill = '';
                if ($max > 0 && $validas > 0) {
                    $fill .= '<span class="nfse-resumo__fill" style="width:' . round($validas / $max * 100, 1) . '%"></span>';
                }
                if ($max > 0 && $canceladasBar > 0) {
                    $fill .= '<span class="nfse-resumo__fill nfse-resumo__fill--canceled" style="width:' . round($canceladasBar / $max * 100, 1) . '%"></span>';
                }
                $title = self::int($validas) . ($validas === 1 ? ' válida' : ' válidas') . ' e ' . self::int($canceladasBar) . ($canceladasBar === 1 ? ' cancelada' : ' canceladas');
                $preview .= '<li class="nfse-resumo__bar" title="' . Ui::h($title) . '"><span class="nfse-resumo__barlabel">' . Ui::h((string) $bar['label']) . '</span>'
                    . '<span class="nfse-resumo__track" aria-hidden="true">' . $fill . '</span>'
                    . '<span class="nfse-resumo__barvalue nfse-num">' . self::int((int) $bar['value'])
                    . ($canceladasBar > 0 ? ' <span class="nfse-resumo__barsplit">(' . self::int($validas) . ' + ' . self::int($canceladasBar) . ')</span>' : '')
                    . '</span></li>';
            }
            $preview .= '</ul>';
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

        return self::card([
            'id' => 'notas',
            'icon' => 'notas',
            'title' => 'Notas do período',
            'text' => 'Notas emitidas e canceladas no período, com o valor total.',
            'number' => $number,
            'preview' => $preview,
            'actions' => Ui::button('Ver notas', [], ['href' => self::tabUrl('emitidas', $period)]) . $export,
        ]);
    }

    /** @param array{start: string, end: string, month: string} $period */
    private static function historicoCard(array $period): string
    {
        // Envia para a aba com os parâmetros que ela já aceita: mes e invoiceid.
        $formId = 'nfse-resumo-historico-busca';
        $preview = '<form class="nfse-resumo__search" id="' . $formId . '" method="get" action="addonmodules.php" role="search">'
            . Ui::hidden(['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'historico_fiscal', 'mes' => $period['month']])
            . '<label class="nfse-resumo__searchfield"><span class="nfse-sr-only">Nº da fatura</span>'
            . self::icon('busca')
            . '<input class="nfse-input" type="text" name="invoiceid" inputmode="numeric" placeholder="Nº da fatura" autocomplete="off"></label>'
            . '</form>';
        $preview .= '<div class="nfse-resumo__hint">Mostra emissões e cancelamentos de ' . Ui::h(ReportsSummaryService::monthLabel($period['month'])) . '. Em branco, lista o mês inteiro.</div>';

        return self::card([
            'id' => 'historico',
            'icon' => 'busca',
            'title' => 'Histórico fiscal',
            'badge' => ['Consulta', 'emitida'],
            'text' => 'Ferramenta de consulta: busque uma fatura e veja a linha do tempo de documentos e eventos.',
            'number' => '',
            'preview' => $preview,
            'actions' => '<button type="submit" class="nfse-btn" form="' . $formId . '">Buscar</button>',
        ]);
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
            $badge = ['Manual', 'neutro'];
            $number = self::number('—', 'nenhuma conferência das DPS registrada');
        } else {
            if ($last['running']) {
                $badge = ['Em andamento', 'neutro'];
            } elseif ($last['issues'] > 0) {
                $badge = ['Atenção', 'warn'];
            } else {
                $badge = ['Sem divergências', 'ok'];
            }
            $text = 'última conferência das DPS; ' . $monthName . ($monthRun !== null
                ? ' conferido em ' . self::shortDate((string) $monthRun['date'])
                : ' ainda não conferido');
            $number = self::number(self::shortDate((string) $last['date']) ?: '—', $text, $badge[1] === 'ok' ? 'ok' : ($badge[1] === 'warn' ? 'warn' : ''));
        }

        if ($last === null) {
            $dpsText = 'Procura lacunas de numeração. Nenhuma conferência registrada.';
            $dpsBadge = '';
        } else {
            $when = 'Em ' . (self::shortDate((string) $last['date']) ?: '-') . ' (' . self::monthName((string) $last['month']) . ')';
            if ($last['running']) {
                $dpsText = 'Procura lacunas de numeração. ' . $when . ': em andamento, ' . self::int((int) $last['processed']) . ' de ' . self::int((int) $last['total']) . ' DPS.';
                $dpsBadge = Ui::badge('Em andamento', 'neutro');
            } elseif ($last['issues'] > 0) {
                $dpsText = 'Procura lacunas de numeração. ' . $when . ': ' . self::int((int) $last['issues']) . ($last['issues'] === 1 ? ' divergência.' : ' divergências.');
                $dpsBadge = Ui::badge('Atenção', 'warn');
            } else {
                $dpsText = 'Procura lacunas de numeração. ' . $when . ': tudo certo.';
                $dpsBadge = Ui::badge('OK', 'ok');
            }
        }

        $preview = self::row($monthLabel !== '' ? 'DPS de ' . $monthLabel . ' × API da Receita' : 'DPS do mês × API da Receita', $dpsText, $dpsBadge, self::tabUrl('auditoria_api_dps', $period, true));
        $preview .= self::row('Pasta de XMLs × notas', 'Procura XMLs órfãos. Só roda ao clicar.', Ui::badge('Manual', 'neutro'), self::tabUrl('xml_auditoria', $period, true));

        return self::card([
            'id' => 'integridade',
            'icon' => 'integridade',
            'title' => 'Integridade',
            'badge' => $badge,
            'text' => 'Conferências técnicas que rodam sob demanda: DPS na API da Receita e pasta de XMLs.',
            'number' => $number,
            'preview' => $preview,
            // Só abre a aba; a auditoria começa quando a pessoa clicar em "Iniciar auditoria assíncrona" lá.
            'actions' => Ui::button('Conferir ' . $monthName, [], ['href' => self::tabUrl('auditoria_api_dps', $period, true)]),
        ]);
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
            $number = self::number(self::int($total), $total === 1 ? 'requisição no período' : 'requisições no período');
            foreach ($card['recent'] as $row) {
                $invoiceId = (int) ($row['invoiceid'] ?? 0);
                $created = (string) ($row['created_at'] ?? '');
                $preview .= self::row(
                    (string) ($row['tipo'] ?? ''),
                    ($invoiceId > 0 ? 'Fatura #' . $invoiceId . ' · ' : '') . 'Log #' . (int) ($row['id'] ?? 0),
                    self::shortDate($created, 'd/m H:i')
                );
            }
        } else {
            $preview = self::emptyText('Nenhuma requisição registrada no período.');
        }

        return self::card([
            'id' => 'logs',
            'icon' => 'logs',
            'title' => 'Logs da API',
            'text' => 'Requisições e respostas trocadas com a API, para investigar um erro ou enviar ao suporte.',
            'number' => $number,
            'preview' => $preview,
            'actions' => Ui::button('Ver logs', [], ['href' => self::tabUrl('logs', $period)]),
        ]);
    }

    /**
     * Faixa Fechamento contábil: último mês fechado (fixo, não segue o período do resumo), os números da
     * competência e o mesmo download de ZIP por competência da aba Emitidas.
     *
     * @param array<string, mixed> $card ReportsSummaryService::fechamentoCard()
     */
    private static function fechamentoCard(array $card, string $token): string
    {
        $month = (string) $card['month'];
        $monthName = self::monthName($month);
        $total = (int) $card['total'];
        $canceladas = (int) $card['canceladas'];
        $validas = (int) $card['validas'];
        $estrangeiras = (int) ($card['estrangeiras'] ?? 0);

        $html = '<section class="nfse-card nfse-fech" aria-labelledby="nfse-resumo-fechamento">';
        $html .= '<div class="nfse-fech__top">';

        $html .= '<div class="nfse-fech__comp">';
        $html .= '<div class="nfse-fech__head">' . self::icon('fechamento') . '<h3 class="nfse-fech__title" id="nfse-resumo-fechamento">Fechamento contábil</h3></div>';
        $html .= '<div class="nfse-fech__eyebrow">Competência do mês anterior</div>';
        $html .= '<div class="nfse-fech__month">' . Ui::h(self::competenciaLabel($month)) . '</div>';
        $html .= '<div class="nfse-fech__status">' . Ui::badge('Mês fechado', 'ok')
            . '<span class="nfse-fech__range">' . Ui::h(self::shortDate((string) $card['start']) . ' a ' . self::shortDate((string) $card['end'], 'd/m/Y')) . '</span></div>';
        $html .= '</div>';

        $html .= '<div class="nfse-fech__kpis">';
        if ($total > 0) {
            $html .= self::kpi(
                'Valor das notas emitidas',
                self::money((float) $card['valor_emitidas']),
                ($total === 1 ? '1 nota emitida' : self::int($total) . ' notas emitidas') . ' em ' . $monthName
            );
            $html .= self::kpi(
                'Valor das notas canceladas',
                self::money((float) $card['valor_canceladas']),
                $canceladas === 1 ? '1 nota cancelada depois de emitida' : self::int($canceladas) . ' notas canceladas depois de emitidas',
                $canceladas > 0
            );
            $html .= self::kpi(
                'Quantidade de notas no ZIP',
                $total === 1 ? '1 nota' : self::int($total) . ' notas',
                ($validas === 1 ? '1 válida' : self::int($validas) . ' válidas')
                    . ($estrangeiras > 0 ? ' (' . self::int($estrangeiras) . ' para estrangeiros)' : '') . ' e '
                    . ($canceladas === 1 ? '1 cancelada' : self::int($canceladas) . ' canceladas')
            );
        } else {
            $html .= '<div class="nfse-fech__empty">Nenhuma nota emitida em ' . Ui::h($monthName) . '. O ZIP sai sem XMLs.</div>';
        }
        $html .= '</div>';

        $html .= '<div class="nfse-fech__download">';
        $html .= self::zipForm((string) $card['start'], (string) $card['end'], 'Baixar ZIP de ' . $monthName, $token, 'nfse-btn nfse-btn--primary nfse-fech__btn');
        $html .= '<div class="nfse-fech__hint">' . Ui::h(
            'XMLs ' . ($total === 1 ? 'da nota' : 'das ' . self::int($total) . ' notas')
            . ' e ' . ($canceladas === 1 ? 'do cancelamento' : 'dos ' . self::int($canceladas) . ' cancelamentos') . ', em pastas'
        ) . '</div>';
        $html .= '<code class="nfse-fech__file">' . Ui::h(ReportsController::competenciaZipFilename((string) $card['start'])) . '</code>';
        $html .= '</div>';
        $html .= '</div>';

        $html .= '<div class="nfse-fech__foot">';
        $outros = (array) $card['outros'];
        if ($outros !== []) {
            $html .= '<div class="nfse-fech__others"><span>Outros meses fechados:</span>';
            foreach ($outros as $outro) {
                $html .= self::zipForm((string) $outro['start'], (string) $outro['end'], self::competenciaLabel((string) $outro['month']), $token, 'nfse-fech__link');
            }
            $html .= '</div>';
        }
        $html .= '<div class="nfse-fech__note">' . self::icon('info') . '<span>Competência = mês da data de emissão da nota. Só XML, sem PDF.</span></div>';
        $html .= '</div>';

        return $html . '</section>';
    }

    private static function kpi(string $label, string $value, string $sub, bool $canceled = false): string
    {
        return '<div class="nfse-fech__kpi' . ($canceled ? ' nfse-fech__kpi--canceled' : '') . '">'
            . '<span class="nfse-fech__kpilabel">' . Ui::h($label) . '</span>'
            . '<span class="nfse-fech__kpivalue nfse-num">' . Ui::h($value) . '</span>'
            . '<span class="nfse-fech__kpisub">' . Ui::h($sub) . '</span></div>';
    }

    /** Mesmo POST relatoriosExportZip dos atalhos por competência da aba Emitidas, com ícone de download. */
    private static function zipForm(string $start, string $end, string $label, string $token, string $class): string
    {
        $form = ReportView::postButton('relatoriosExportZip', $label, ReportsController::competenciaZipParams($start, $end), $token, $class);
        $open = '<button type="submit" class="' . Ui::h($class) . '">';

        return str_replace($open, $open . self::icon('download'), $form);
    }

    /** "Novembro/2026" */
    private static function competenciaLabel(string $month): string
    {
        return preg_match('/^(\d{4})-(\d{2})$/', $month, $m) === 1
            ? Dashboard\DashboardPeriod::monthName((int) $m[2]) . '/' . $m[1]
            : $month;
    }

    /**
     * @param array{id: string, icon: string, title: string, text: string, number: string, preview: string, actions: string, badge?: array{0: string, 1: string}, tone?: string} $c
     */
    private static function card(array $c): string
    {
        $titleId = 'nfse-resumo-' . $c['id'];
        $html = '<section class="nfse-card nfse-resumo__card' . (($c['tone'] ?? '') === 'danger' ? ' nfse-resumo__card--danger' : '') . '" aria-labelledby="' . $titleId . '">';
        $html .= '<div class="nfse-resumo__cardhead">' . self::icon($c['icon'])
            . '<h3 class="nfse-resumo__cardtitle" id="' . $titleId . '">' . Ui::h($c['title']) . '</h3>';
        if (isset($c['badge'])) {
            $html .= Ui::badge($c['badge'][0], $c['badge'][1]);
        }
        $html .= '</div>';
        $html .= '<p class="nfse-resumo__text">' . Ui::h($c['text']) . '</p>';
        $html .= $c['number'];
        $html .= '<div class="nfse-resumo__preview">' . $c['preview'] . '</div>';
        $html .= '<div class="nfse-resumo__actions">' . $c['actions'] . '</div>';

        return $html . '</section>';
    }

    private static function number(string $value, string $text, string $tone = ''): string
    {
        return '<div class="nfse-resumo__number"><span class="nfse-resumo__value nfse-num' . ($tone !== '' ? ' nfse-resumo__value--' . $tone : '') . '">' . Ui::h($value) . '</span>'
            . '<span class="nfse-resumo__numtext">' . Ui::h($text) . '</span></div>';
    }

    /** Linha da prévia: título, detalhe e, à direita, data ou selo (HTML). Com $href, o título é link. */
    private static function row(string $title, string $meta, string $right = '', string $href = ''): string
    {
        $isHtml = str_starts_with($right, '<');
        $titleHtml = $href !== '' ? '<a href="' . Ui::h($href) . '">' . Ui::h($title) . '</a>' : Ui::h($title);

        return '<div class="nfse-resumo__row"><div class="nfse-resumo__rowtext"><div class="nfse-resumo__rowtitle">' . $titleHtml . '</div>'
            . ($meta !== '' ? '<div class="nfse-resumo__rowmeta">' . Ui::h($meta) . '</div>' : '') . '</div>'
            . ($right !== '' ? '<div class="nfse-resumo__rowside">' . ($isHtml ? $right : Ui::h($right)) . '</div>' : '')
            . '</div>';
    }

    private static function box(string $href, string $value, string $label, string $sub, bool $warn): string
    {
        return '<a class="nfse-resumo__box' . ($warn ? ' nfse-resumo__box--warn' : '') . '" href="' . Ui::h($href) . '">'
            . '<span class="nfse-resumo__boxvalue nfse-num">' . Ui::h($value) . '</span>'
            . '<span class="nfse-resumo__boxlabel">' . Ui::h($label) . '</span>'
            . ($sub !== '' ? '<span class="nfse-resumo__boxsub">' . Ui::h($sub) . '</span>' : '')
            . '</a>';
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

    private static function icon(string $name): string
    {
        return '<svg class="nfse-resumo__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . (self::ICONS[$name] ?? '') . '</svg>';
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
