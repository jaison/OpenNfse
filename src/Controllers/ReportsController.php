<?php

declare(strict_types=1);

namespace OpenNfse\Controllers;

use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Helpers\Utf8;
use OpenNfse\Module;
use OpenNfse\Repositories\ApiAuditRepository;
use OpenNfse\Repositories\ConfigRepository;
use OpenNfse\Repositories\DpsApiAuditRepository;
use OpenNfse\Repositories\FechamentoZipRepository;
use OpenNfse\Repositories\FiscalHistoryRepository;
use OpenNfse\Repositories\GroupServiceCodeRepository;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\NotaRepository;
use OpenNfse\Repositories\PaymentGatewaySettingsRepository;
use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Repositories\ReportRepository;
use OpenNfse\Repositories\ReportsSummaryRepository;
use OpenNfse\Repositories\ServiceNbsCatalogRepository;
use OpenNfse\Repositories\UnpaidNfseReportRepository;
use OpenNfse\Repositories\WhmcsInvoiceRepository;
use OpenNfse\Repositories\WhmcsPaymentGatewayRepository;
use OpenNfse\Services\CryptoService;
use OpenNfse\Services\ApiAuditService;
use OpenNfse\Services\DpsApiAuditService;
use OpenNfse\Services\FiscalDocumentReportService;
use OpenNfse\Services\InvoiceEmailService;
use OpenNfse\Services\NfseService;
use OpenNfse\Services\QueueErrorClassifierService;
use OpenNfse\Services\QueueService;
use OpenNfse\Services\QueueStatePolicy;
use OpenNfse\Services\ReportsSummaryService;
use OpenNfse\Services\ReportsSummarySource;
use OpenNfse\Services\StorageService;
use OpenNfse\Services\TokenService;
use WHMCS\Database\Capsule;
use OpenNfse\Controllers\Support\AdminHelpersTrait;
use OpenNfse\Views\ReportView;
use OpenNfse\Views\ReportsNav;
use OpenNfse\Views\Dashboard\DashboardPeriod;
use OpenNfse\Views\ReportsFechamento;
use OpenNfse\Views\ReportsPage;
use OpenNfse\Views\ReportsSummaryView;
use OpenNfse\Views\Ui;

final class ReportsController
{
    use AdminHelpersTrait;

    private string $postToken = '';

    /**
     * Botão de POST (exportações, abrir log) com o token da sessão, sem estilo inline.
     *
     * @param array<string, string|int> $params
     */
    private function postButton(string $action, string $label, array $params, string $class = 'nfse-btn nfse-btn--sm'): string
    {
        if ($this->postToken === '') {
            $this->postToken = (new TokenService())->token();
        }

        return ReportView::postButton($action, $label, $params, $this->postToken, $class);
    }

    /**
     * Rodapé com a contagem, a paginação (links com $params + page) e ferramentas extras.
     *
     * @param array<string, string|int> $params
     */
    private function pagedFooter(int $first, int $last, int $total, string $noun, array $params, int $page, int $totalPages, string $extraHtml = '', string $pageParam = 'page'): string
    {
        $pager = '';
        if ($pageParam === 'page') {
            $pager = Ui::pager($params, $page, $totalPages);
        } else {
            $link = static fn (int $p): string => 'addonmodules.php?' . http_build_query($params + [$pageParam => $p], '', '&', PHP_QUERY_RFC3986);
            $pager = '<span class="nfse-pager">'
                . ($page > 1 ? Ui::button('Anterior', ['sm'], ['href' => $link($page - 1)]) : '<span class="nfse-btn nfse-btn--sm" aria-disabled="true">Anterior</span>')
                . '<span class="nfse-pager__current">Página ' . $page . ' de ' . max(1, $totalPages) . '</span>'
                . ($page < $totalPages ? Ui::button('Próxima', ['sm'], ['href' => $link($page + 1)]) : '<span class="nfse-btn nfse-btn--sm" aria-disabled="true">Próxima</span>')
                . '</span>';
        }

        return Ui::tableFooter(Ui::rangeText($first, $last, $total, $noun), $pager . $extraHtml);
    }

    /**
     * Filtros de período que as abas de Relatórios compartilham e que o submenu
     * leva de uma aba para outra: datas (data_inicial/data_final) e mês (mes).
     */
    public const SUBNAV_KEPT_FILTERS = ['data_inicial', 'data_final', 'mes', 'periodo'];

    /**
     * Link de uma aba do submenu de Relatórios. Leva só module, action, tab e os
     * filtros de período de SUBNAV_KEPT_FILTERS; nada de ações nem paginação.
     *
     * @param array<string, mixed> $query normalmente $_GET
     */
    public static function subnavUrl(string $tab, array $query): string
    {
        $params = ['tab' => $tab];
        foreach (self::SUBNAV_KEPT_FILTERS as $key) {
            $value = $query[$key] ?? null;
            if (!is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value !== '') {
                $params[$key] = $value;
            }
        }

        return 'addonmodules.php?module=OpenNfse&action=relatorios&' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function getAuditoriaDashboardSummary(?string $month = null, ?string $fromDate = null, ?string $toDate = null): array
    {
        $requestedMonth = trim((string) ($month ?? ''));
        $gatewayMap = $this->getAuditoriaActiveGatewayMap();
        $gatewayKeys = array_keys($gatewayMap);
        $dataInicial = trim((string) ($fromDate ?? ''));
        $dataFinal = trim((string) ($toDate ?? ''));
        $selectedMonth = '';

        if ($dataInicial === '' || $dataFinal === '') {
            [$selectedMonth, $dataInicial, $dataFinal] = $this->resolveAuditoriaMonthRange($requestedMonth !== '' ? $requestedMonth : date('Y-m'));
        }

        $filters = [
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'gateways' => $gatewayKeys,
        ];

        $summary = (new ReportRepository())->summaryAuditoriaInvoices($filters);

        return [
            'selected_month' => $selectedMonth,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'has_gateways' => !empty($gatewayKeys),
            'total_invoices' => (int) ($summary['total_invoices'] ?? 0),
            'total_valor' => (float) ($summary['total_valor'] ?? 0),
        ];
    }

    /** Página inicial de Relatórios e destino de tab ausente ou inválida. */
    public const RESUMO_TAB = 'resumo';

    /**
     * Abas de Relatórios: título e resumo do cabeçalho de cada uma (os mesmos de antes).
     * auditoria_api segue fora da lista (aba sem acesso pela rota).
     */
    public const TAB_META = [
        'emitidas' => [
            'label' => 'NFS-e Emitidas',
            'summary' => 'Notas emitidas e canceladas no período, com totais e exportações.',
        ],
        'cancelamentos' => [
            'label' => 'Cancelamentos',
            'summary' => 'Cancelamentos do período, para conferência fiscal e contábil.',
        ],
        'historico_fiscal' => [
            'label' => 'Histórico Fiscal',
            'summary' => 'Documentos e eventos fiscais de cada fatura ao longo do tempo.',
        ],
        'auditoria' => [
            'label' => 'Auditoria Emissão',
            'summary' => 'Faturas pagas em gateways ativos que não geraram NFS-e nem entraram na fila.',
        ],
        NfseNaoPagasReportController::TAB => [
            'label' => 'NFS-e de faturas não pagas',
            'summary' => 'Notas cuja fatura não está paga e notas emitidas antes do pagamento.',
        ],
        'auditoria_api_dps' => [
            'label' => 'Auditoria DPS > API',
            'summary' => 'Confere as DPS do período na API e procura lacunas na numeração.',
        ],
        'xml_auditoria' => [
            'label' => 'Auditoria XML',
            'summary' => 'Compara a pasta de XMLs com as notas para achar órfãos e referências quebradas.',
        ],
        'falhas' => [
            'label' => 'Falhas',
            'summary' => 'Erros de emissão e rejeições que pedem correção manual.',
        ],
        'logs' => [
            'label' => 'Logs',
            'summary' => 'Requisições e respostas da API, para suporte e diagnóstico.',
        ],
    ];

    /** Método que desenha cada aba (embedded), o mesmo de antes. */
    public const TAB_METHODS = [
        'emitidas' => 'showRelatorioEmitidas',
        'cancelamentos' => 'showRelatorioCancelamentos',
        'historico_fiscal' => 'showRelatorioHistoricoFiscal',
        'auditoria' => 'showRelatorioAuditoria',
        NfseNaoPagasReportController::TAB => 'showRelatorioNfseNaoPagas',
        'auditoria_api_dps' => 'showRelatorioAuditoriaApiDps',
        'xml_auditoria' => 'showRelatorioXmlAuditoria',
        'falhas' => 'showRelatorioFalhas',
        'logs' => 'showRelatorioLogs',
    ];

    /** Aba pedida na URL; ausente ou desconhecida abre o resumo. */
    public static function resolveTab(mixed $tab): string
    {
        $tab = is_scalar($tab) ? trim((string) $tab) : '';

        return isset(self::TAB_METHODS[$tab]) ? $tab : self::RESUMO_TAB;
    }

    public function showRelatorios(): void
    {
        $active = self::resolveTab($_GET['tab'] ?? '');
        $isAjaxRequest = (string) ($_REQUEST['ajax'] ?? '') === '1';

        // Requests AJAX da auditoria DPS precisam sair antes do layout completo
        // para evitar contaminar a resposta JSON com o HTML do módulo.
        if ($isAjaxRequest && $active === 'auditoria_api_dps') {
            $this->showRelatorioAuditoriaApiDps(true);
            return;
        }

        Module::ui()->renderHeader('Relatórios - OpenNfse');
        $this->renderTabs('relatorios');

        if ($active === self::RESUMO_TAB) {
            $this->showResumo();
            Module::ui()->renderFooter();
            return;
        }

        echo '<div class="nfse-ui nfse-page">';
        echo ReportsNav::render($active, $_GET, $this->subnavPills(), self::fechamentoHtml(ReportsSummaryService::fechamentoMonths(date('Y-m-d')), false, (new TokenService())->token()));
        echo '<div class="nfse-rel-content">';

        $method = self::TAB_METHODS[$active];
        $this->{$method}(true);

        echo '</div></div>';

        Module::ui()->renderFooter();
    }

    /** Aba "NFS-e de faturas não pagas" (controlador próprio). */
    public function showRelatorioNfseNaoPagas(bool $embedded = false): void
    {
        $tabState = [];
        try {
            // A aba Pagas sem NFS-e abre com o mesmo período: um COUNT só (summaryAuditoriaInvoices).
            $period = self::faturaNfsePeriod($_REQUEST, date('Y-m-d'));
            $pagas = (int) ((new ReportRepository())->summaryAuditoriaInvoices([
                'data_inicial' => $period['start'],
                'data_final' => $period['end'],
                'gateways' => array_keys($this->getAuditoriaActiveGatewayMap()),
            ])['total_invoices'] ?? 0);
            $tabState['auditoria'] = ['count' => ReportsPage::count($pagas), 'tone' => $pagas > 0 ? 'warn' : 'neutro'];
        } catch (\Throwable $e) {
            // Sem contagem.
        }
        (new NfseNaoPagasReportController())->render($tabState);
    }

    /**
     * Resumo (tab=resumo): período e os 6 cards. Só leituras do banco, curtas e com limite
     * (ReportsSummaryRepository); não chama a API nem lê a pasta de XMLs.
     */
    public function showResumo(?ReportsSummarySource $source = null, ?string $today = null, ?string $token = null): void
    {
        $today ??= date('Y-m-d');
        $source ??= new ReportsSummaryRepository(fn (): array => array_keys($this->getAuditoriaActiveGatewayMap()));
        $period = ReportsSummaryService::resolvePeriod($_GET, $today);

        try {
            $data = (new ReportsSummaryService($source))->build($period, $today);
        } catch (\Throwable $e) {
            // O detalhe vai só para o log do addon (período e tipo do erro); a tela mostra a mensagem genérica.
            try {
                (new LogRepository())->insert(
                    null,
                    'RELATORIOS_RESUMO_ERROR',
                    json_encode(['periodo' => $period['periodo'], 'start' => $period['start'], 'end' => $period['end'], 'erro' => get_class($e)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null,
                    mb_substr($e->getMessage(), 0, 1000, 'UTF-8')
                );
            } catch (\Throwable $logError) {
            }
            echo '<div class="nfse-ui nfse-page">'
                . ReportsNav::render(self::RESUMO_TAB, [])
                . Ui::callout('danger', '', 'Não foi possível montar o resumo agora. As abas de relatório continuam disponíveis no menu acima.')
                . '</div>';
            return;
        }

        $token ??= (new TokenService())->token();
        // fechamento=1: veio do chip de uma página interna; o painel abre.
        $nav = ReportsNav::render(self::RESUMO_TAB, $_GET, self::resumoPills($data), self::fechamentoHtml($data['fechamento'], true, $token, (string) ($_GET['fechamento'] ?? '') === '1'));
        echo ReportsSummaryView::render($data, $token, $today, $nav);
    }

    /**
     * Contagens do submenu no Resumo: as mesmas leituras dos cards, sem consulta a mais. Falhas em
     * vermelho, Fatura × NFS-e com ponto âmbar quando há divergência, as demais em cinza.
     *
     * @param array<string, mixed> $data ReportsSummaryService::build()
     * @return array<string, array{text: string, tone: string}>
     */
    public static function resumoPills(array $data): array
    {
        $int = static fn (int $n): string => number_format($n, 0, ',', '.');
        $pills = [];
        $falhas = (int) ($data['falhas']['total'] ?? 0);
        if ($falhas > 0) {
            $pills['falhas'] = ['text' => $int($falhas), 'tone' => 'danger'];
        }
        $divergencias = (int) ($data['fatura_nfse']['divergencias'] ?? 0);
        if ($divergencias > 0) {
            $pills['fatura_nfse'] = ['text' => $int($divergencias), 'tone' => 'warn'];
        }
        $notas = (int) ($data['notas']['total'] ?? 0);
        if ($notas > 0) {
            $pills['notas'] = ['text' => $int($notas), 'tone' => ''];
        }
        $last = $data['integridade']['last'] ?? null;
        $ts = is_array($last) && (string) ($last['date'] ?? '') !== '' ? strtotime((string) $last['date']) : false;
        if ($ts !== false) {
            $pills['integridade'] = ['text' => date('d/m', $ts), 'tone' => ''];
        }
        $logs = (int) ($data['logs']['total'] ?? 0);
        if ($logs > 0) {
            $pills['logs'] = ['text' => $int($logs), 'tone' => ''];
        }

        return $pills;
    }

    /**
     * Chip (e, no Resumo, o painel) do Fechamento para o submenu, com o último download registrado
     * (FechamentoZipRepository, busca indexada por correlation_id). No Resumo, $card traz os números já
     * lidos pelo build(); nas páginas internas, só as datas (ReportsSummaryService::fechamentoMonths), sem
     * a agregação competenciaZipSummary.
     *
     * @param array<string, mixed> $card ReportsSummaryService::fechamentoCard() ou fechamentoMonths()
     */
    private static function fechamentoHtml(array $card, bool $isResumo, string $token, bool $forceOpen = false): string
    {
        try {
            $download = (new FechamentoZipRepository())->latest((string) ($card['month'] ?? ''));
        } catch (\Throwable $e) {
            $download = null;
        }

        return ReportsFechamento::render($card, $download, $token, (int) ($_SESSION['adminid'] ?? 0), $isResumo, $forceOpen);
    }

    /**
     * Contagens baratas do submenu: falhas abertas (a mesma contagem do menu do WHMCS) e a data da
     * última conferência DPS × API. Sem contagem quando a leitura falhar.
     *
     * @return array<string, array{text: string, tone: string}>
     */
    private function subnavPills(): array
    {
        $pills = [];
        try {
            $falhas = (new ReportRepository())->countFalhas();
            if ($falhas > 0) {
                $pills['falhas'] = ['text' => number_format($falhas, 0, ',', '.'), 'tone' => 'danger'];
            }
        } catch (\Throwable $e) {
            // Sem contagem.
        }
        try {
            $run = (new DpsApiAuditRepository())->findLatestRun();
            if ($run !== null) {
                $info = ReportsSummaryService::runInfo($run);
                $ts = $info['date'] !== '' ? strtotime($info['date']) : false;
                if ($ts !== false) {
                    // Cinza, como no Resumo: a cor do submenu fica para falhas e divergências de Fatura × NFS-e.
                    $pills['integridade'] = ['text' => date('d/m', $ts), 'tone' => ''];
                }
            }
        } catch (\Throwable $e) {
            // Sem contagem.
        }

        return $pills;
    }


    public function showRelatorioEmitidas(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('emitidas');
        }

        $today = date('Y-m-d');
        $msg = trim((string) ($_REQUEST['msg'] ?? ''));
        $invoiceFilter = trim((string) ($_REQUEST['invoiceid'] ?? ''));
        // Emitidas sempre tem período: sem datas, o mês atual até hoje (como antes); data faltando também.
        $period = ReportsPage::rangePeriod($_REQUEST, $today, 'mes_atual');
        if ($period['key'] === 'todas') {
            $period = ReportsPage::rangePeriod([], $today, 'mes_atual');
        }
        $dataInicial = $period['start'] !== '' ? $period['start'] : date('Y-m-01');
        $dataFinal = $period['end'] !== '' ? $period['end'] : $today;
        $period = ['key' => $period['key'], 'start' => $dataInicial, 'end' => $dataFinal];
        $status = trim((string) ($_REQUEST['status'] ?? 'EMITIDA,CANCELADA'));
        $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));
        $perPage = (int) ($_REQUEST['per_page'] ?? 50);
        if (!in_array($perPage, [50, 100, 500], true)) {
            $perPage = 50;
        }
        $page = (int) ($_REQUEST['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }

        $filters = [
            'invoiceid' => $invoiceFilter,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => $status,
            'cliente' => $cliente,
        ];

        $repo = new ReportRepository();
        $summary = $repo->summaryNotas($filters);
        $totalNotas = (int) ($summary['total_notas'] ?? 0);
        $totalPages = max(1, (int) ceil($totalNotas / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $rows = $repo->listNotas($filters, $perPage, $offset);

        $keep = ['invoiceid' => $invoiceFilter, 'cliente' => $cliente, 'status' => $status !== 'EMITIDA,CANCELADA' ? $status : ''];
        echo ReportsPage::header('notas', ReportsPage::rangePicker('emitidas', $period, ['mes_atual', 'mes_anterior', 'personalizado'], $keep, $today));

        $messages = [
            'status_done' => ['ok', 'Consulta de status executada.'],
            'status_error' => ['danger', 'Erro ao consultar status. Verifique os logs do módulo.'],
            'status_temporary' => ['warn', QueueStatePolicy::MANUAL_LOOKUP_TEMPORARY_MESSAGE],
            'reemitir_gateway_disabled' => ['danger', 'Reemissão manual desativada para o gateway de pagamento desta fatura.'],
            'reemitir_enqueued' => ['ok', 'Reemissão manual enfileirada. O cron processará em breve.'],
            'reemitir_requested' => ['ok', 'Reemissão manual solicitada. Verifique o status e o XML na fatura.'],
            'reemitir_error' => ['danger', 'Erro ao solicitar reemissão manual. Verifique os logs do módulo.'],
            'cancel_done' => ['ok', 'Cancelamento solicitado com sucesso.'],
            'cancel_error' => ['danger', 'Erro ao cancelar NFS-e. Verifique os logs do módulo.'],
        ];
        if (isset($messages[$msg])) {
            echo Ui::callout($messages[$msg][0], $messages[$msg][1]);
        }

        // Contagem só da aba aberta: a de Cancelamentos exigiria montar o histórico fiscal aqui.
        echo ReportsPage::groupTabs('emitidas', $_GET, ['emitidas' => ['count' => ReportsPage::count($totalNotas)]]);

        $statusOptions = [
            '' => 'Todos os status',
            'EMITIDA,CANCELADA' => 'Emitidas e Canceladas',
            'EMITIDA' => 'Emitida',
            'CANCELADA' => 'Cancelada',
            'PROCESSANDO' => 'Processando',
            'REJEITADA' => 'Rejeitada',
            'ERRO' => 'Erro',
        ];
        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'emitidas', 'per_page' => $perPage] + ReportsPage::periodParams($period),
            Ui::field('Fatura', Ui::input('invoiceid', $invoiceFilter, 'text', ['placeholder' => 'Nº da fatura'], 'nfse-input--w-sm'))
            . ReportsPage::wideField('Cliente', Ui::input('cliente', $cliente, 'text', ['placeholder' => 'Nome ou ID do cliente'])),
            ReportsPage::url('emitidas', []),
            'Filtros das notas emitidas',
            Ui::field('Status', Ui::select('status', $statusOptions, $status, [], 'nfse-input--w-md')),
            'Status',
            $status !== 'EMITIDA,CANCELADA'
        );

        $statusParts = array_values(array_filter(array_map('trim', explode(',', $status)), static fn (string $v): bool => $v !== ''));
        $showSplitTotals = count($statusParts) === 2 && in_array('EMITIDA', $statusParts, true) && in_array('CANCELADA', $statusParts, true);
        $kpis = [];
        if ($showSplitTotals) {
            $filtersEmitidas = $filters;
            $filtersEmitidas['status'] = 'EMITIDA';
            $filtersCanceladas = $filters;
            $filtersCanceladas['status'] = 'CANCELADA';
            $sumEmitidas = $repo->summaryNotas($filtersEmitidas);
            $sumCanceladas = $repo->summaryNotas($filtersCanceladas);
            $nEmitidas = (int) ($sumEmitidas['total_notas'] ?? 0);
            $nCanceladas = (int) ($sumCanceladas['total_notas'] ?? 0);
            $kpis[] = ['label' => 'Total de notas', 'value' => $totalNotas, 'sub' => number_format($nEmitidas, 0, ',', '.') . ($nEmitidas === 1 ? ' emitida e ' : ' emitidas e ') . number_format($nCanceladas, 0, ',', '.') . ($nCanceladas === 1 ? ' cancelada' : ' canceladas')];
            $kpis[] = ['label' => 'Valor das emitidas', 'value' => $this->formatMoney((float) ($sumEmitidas['total_valor'] ?? 0), 'R$ ', ''), 'sub' => 'Notas válidas no período'];
            $kpis[] = ['label' => 'Valor das canceladas', 'value' => $this->formatMoney((float) ($sumCanceladas['total_valor'] ?? 0), 'R$ ', ''), 'sub' => $nCanceladas === 1 ? '1 nota cancelada' : number_format($nCanceladas, 0, ',', '.') . ' notas canceladas', 'tone' => $nCanceladas > 0 ? 'canceled' : ''];
        } else {
            $kpis[] = ['label' => 'Total de notas', 'value' => $totalNotas];
            $kpis[] = ['label' => 'Valor total', 'value' => $this->formatMoney((float) ($summary['total_valor'] ?? 0), 'R$ ', '')];
        }
        echo ReportsPage::kpis([['items' => $kpis]]);

        $rowsHtml = '';
        foreach ($rows as $row) {
            $invoiceId = (int) ($row['invoiceid'] ?? 0);
            $clienteNome = $this->resolveClientName($row);
            $numeroNfse = (string) ($row['numero_nf'] ?? '');
            $statusRow = (string) ($row['status'] ?? '');
            $dataRef = (string) ($row['reference_date'] ?? $row['emitida_em'] ?? $row['nfse_updated_at'] ?? '');
            $dataFmt = $this->formatDate($dataRef, 'd/m/Y');
            $cancelFmt = $this->formatDate((string) ($row['cancelado_em'] ?? ''), 'd/m/Y');
            $valor = (float) ($row['invoice_total'] ?? 0);
            $prefix = (string) ($row['currency_prefix'] ?? 'R$ ');
            $suffix = (string) ($row['currency_suffix'] ?? '');

            $rowsHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($dataFmt) . '</td>'
                . '<td>' . ($statusRow !== '' ? Ui::statusBadge($statusRow) : ReportView::orDash('')) . '</td>'
                . '<td class="nfse-num">' . ReportView::orDash($numeroNfse) . '</td>'
                . '<td>' . ReportView::invoiceLink($invoiceId) . '</td>'
                . '<td class="nfse-break">' . Ui::h($clienteNome) . '</td>'
                . '<td class="nfse-nowrap">' . ReportView::orDash($cancelFmt) . '</td>'
                . '<td class="nfse-num nfse-nowrap">' . Ui::h($this->formatMoney($valor, $prefix, $suffix)) . '</td>'
                . '</tr>';
        }

        $baseParams = [
            'module' => 'OpenNfse',
            'action' => 'relatorios',
            'tab' => 'emitidas',
            'invoiceid' => $invoiceFilter,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => $status,
            'cliente' => $cliente,
            'per_page' => $perPage,
        ];
        $exportParams = [
            'tab' => 'emitidas',
            'invoiceid' => $invoiceFilter,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => $status,
            'cliente' => $cliente,
        ];
        $firstItem = $totalNotas > 0 ? ($offset + 1) : 0;
        $lastItem = min($offset + count($rows), $totalNotas);
        $footer = ReportsPage::footer(
            Ui::rangeText($firstItem, $lastItem, $totalNotas, 'notas'),
            ReportsPage::perPage(
                ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'emitidas', 'invoiceid' => $invoiceFilter, 'data_inicial' => $dataInicial, 'data_final' => $dataFinal, 'status' => $status, 'cliente' => $cliente],
                $page,
                $totalPages,
                $perPage,
                [50, 100, 500]
            ),
            Ui::pager($baseParams, $page, $totalPages)
        );

        $competencias = '';
        foreach ($this->buildRecentCompetenciaZipPresets() as $preset) {
            $competencias .= $this->postButton(
                'relatoriosExportZip',
                (string) ($preset['label'] ?? '') . '/' . substr((string) ($preset['data_inicial'] ?? ''), 0, 4),
                self::competenciaZipParams((string) ($preset['data_inicial'] ?? ''), (string) ($preset['data_final'] ?? ''), $invoiceFilter),
                'nfse-linkbtn'
            );
        }

        echo ReportsPage::tableCard(
            'Notas do período',
            ReportsPage::count($totalNotas),
            '',
            $this->postButton('relatoriosExport', 'Exportar CSV', $exportParams, 'nfse-btn')
            . $this->postButton('relatoriosExportZip', 'Baixar XMLs do período (ZIP)', $exportParams, 'nfse-btn'),
            ['Data', 'Status', ['NFS-e', 'nfse-num'], 'Fatura', 'Cliente', 'Cancelada em', ['Valor', 'nfse-num']],
            $rowsHtml,
            ['Nenhuma nota encontrada para os critérios selecionados.'],
            $footer,
            'nfse-rel-notas',
            $competencias !== '' ? '<span>ZIP por competência (meses fechados, notas emitidas e canceladas de cada mês):</span>' . $competencias : ''
        );
    }


    /** Visões da página Falhas: visao= na URL => [rótulo, frase da aba]. */
    public const FALHAS_VISOES = [
        '' => ['Todas', 'Falhas abertas'],
        ReportRepository::FALHA_ERRO_API => ['Erro na API', 'Erro técnico, falha de envio ou validação antes do envio'],
        ReportRepository::FALHA_REJEITADA => ['Rejeitadas', 'Recusadas pela Receita'],
    ];

    /** Linhas que a tela de Falhas mostra (as mais recentes) e que ela lê para separar as visões. */
    private const FALHAS_SHOWN = 200;
    private const FALHAS_READ = 500;

    public function showRelatorioFalhas(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('falhas');
        }

        $today = date('Y-m-d');
        $period = ReportsPage::rangePeriod($_REQUEST, $today, 'todas');
        $dataInicial = $period['start'];
        $dataFinal = $period['end'];
        $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));
        $visao = self::falhasVisao($_REQUEST['visao'] ?? '');

        $filters = [
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'cliente' => $cliente,
        ];

        // Mesma fonte de antes (listFalhas): lê até 500 para separar as visões e mostra as 200 mais recentes.
        $all = (new ReportRepository())->listFalhas($filters, self::FALHAS_READ);
        $capped = count($all) >= self::FALHAS_READ;
        $byType = [ReportRepository::FALHA_ERRO_API => [], ReportRepository::FALHA_REJEITADA => []];
        foreach ($all as $row) {
            $byType[ReportRepository::falhaTipo($row)][] = $row;
        }
        $visible = $visao === '' ? $all : $byType[$visao];
        $rows = array_slice($visible, 0, self::FALHAS_SHOWN);

        echo ReportsPage::header('falhas', ReportsPage::rangePicker('falhas', $period, ['mes_atual', 'mes_anterior', 'todas', 'personalizado'], ['cliente' => $cliente, 'visao' => $visao], $today, 'todas as falhas abertas'));

        $counts = ['' => count($all), ReportRepository::FALHA_ERRO_API => count($byType[ReportRepository::FALHA_ERRO_API]), ReportRepository::FALHA_REJEITADA => count($byType[ReportRepository::FALHA_REJEITADA])];
        $items = [];
        foreach (self::FALHAS_VISOES as $key => [$label, $desc]) {
            $items[] = [
                'label' => $label,
                'desc' => $desc,
                'href' => ReportsPage::url('falhas', $_GET, ['visao' => $key, 'cliente' => $cliente]),
                'current' => $key === $visao,
                'count' => ReportsPage::count($counts[$key], $capped),
                'tone' => $key === '' && $counts[$key] > 0 ? 'danger' : 'neutro',
            ];
        }
        echo ReportsPage::tabs($items, 'Tipos de falha');

        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'falhas', 'visao' => $visao] + ReportsPage::periodParams($period),
            ReportsPage::wideField('Cliente', Ui::input('cliente', $cliente, 'text', ['placeholder' => 'Nome ou ID do cliente'])),
            ReportsPage::url('falhas', []),
            'Filtros das falhas'
        );

        $oldest = null;
        foreach ($visible as $row) {
            if ($oldest === null || (string) ($row['data'] ?? '') < (string) ($oldest['data'] ?? '')) {
                $oldest = $row;
            }
        }
        echo ReportsPage::kpis([['items' => [
            ['label' => 'Falhas abertas', 'value' => ReportsPage::count($counts[''], $capped), 'sub' => 'uma linha por fatura', 'tone' => $counts[''] > 0 ? 'danger' : 'zero'],
            ['label' => 'Erro na API', 'value' => ReportsPage::count($counts[ReportRepository::FALHA_ERRO_API], $capped), 'sub' => 'erro técnico, falha de envio ou validação antes do envio', 'tone' => $counts[ReportRepository::FALHA_ERRO_API] > 0 ? '' : 'zero'],
            ['label' => 'Rejeitadas', 'value' => ReportsPage::count($counts[ReportRepository::FALHA_REJEITADA], $capped), 'sub' => 'recusadas pela Receita', 'tone' => $counts[ReportRepository::FALHA_REJEITADA] > 0 ? '' : 'zero'],
            [
                'label' => 'Mais antiga',
                'value' => $oldest !== null ? $this->formatDate((string) ($oldest['data'] ?? ''), 'd/m') : '—',
                'sub' => $oldest !== null && (int) ($oldest['invoiceid'] ?? 0) > 0 ? 'fatura #' . (int) $oldest['invoiceid'] : '',
                'tone' => $oldest === null ? 'zero' : '',
            ],
        ]]]);

        echo ReportsPage::fold(
            'Regra desta lista',
            'Notas com erro ou rejeitadas ainda pendentes e itens da fila com erro; uma linha por fatura, até 200 mais recentes.',
            '<p class="nfse-rel-note">Rejeitada: nota com status REJEITADA (a Receita recusou a DPS). Erro na API: nota com status ERRO (erro técnico ou sem resposta) ou só o item da fila com erro, sem nota (falha de envio ou validação local antes do envio, por exemplo cadastro incompleto). As contagens vêm das ' . self::FALHAS_READ . ' falhas mais recentes.</p>'
        );

        $rowsHtml = '';
        foreach ($rows as $row) {
            $invoiceId = (int) ($row['invoiceid'] ?? 0);
            $clienteNome = $this->resolveClientName($row);
            $dataFmt = $this->formatDate((string) ($row['data'] ?? ''), 'd/m/Y');
            $erro = trim((string) ($row['erro'] ?? ''));
            if ($erro === '') {
                $erro = '-';
            }
            if (mb_strlen($erro) > 220) {
                $erro = mb_substr($erro, 0, 220) . '...';
            }
            $tipo = ReportRepository::falhaTipo($row);

            $rowsHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($dataFmt) . '</td>'
                . '<td>' . ReportsPage::invoiceAndClient($invoiceId, $clienteNome) . '</td>'
                . '<td class="nfse-nowrap">' . Ui::badge($tipo === ReportRepository::FALHA_REJEITADA ? 'Rejeitada' : 'Erro na API', 'danger') . '</td>'
                . '<td class="nfse-break">' . Ui::h($erro) . '</td>'
                . '</tr>';
        }

        $count = count($rows);
        $title = $visao === '' ? 'Falhas abertas' : self::FALHAS_VISOES[$visao][0];
        echo ReportsPage::tableCard(
            $title,
            ReportsPage::count(count($visible), $capped),
            count($visible) > 0 ? 'danger' : '',
            $this->postButton('relatoriosExport', 'Exportar CSV', [
                'tab' => 'falhas',
                'data_inicial' => $dataInicial,
                'data_final' => $dataFinal,
                'cliente' => $cliente,
                'visao' => $visao,
            ], 'nfse-btn'),
            ['Data', 'Fatura e cliente', 'Tipo', 'Erro'],
            $rowsHtml,
            ['Nenhuma falha encontrada para os critérios selecionados.'],
            ReportsPage::footer($count > 0 ? 'Exibindo <b>' . $count . '</b> ' . ($count === 1 ? 'falha' : 'falhas') . ' (até 200 mais recentes). Clique na fatura para corrigir e reemitir.' : 'Nenhum resultado'),
            'nfse-rel-falhas'
        );
    }

    /** Visão pedida na URL (visao=erro_api|rejeitadas); desconhecida vira "Todas". */
    public static function falhasVisao(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return isset(self::FALHAS_VISOES[$value]) ? $value : '';
    }


    public function showRelatorioCancelamentos(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('cancelamentos');
        }

        $today = date('Y-m-d');
        // Sem datas: todos os cancelamentos (os 200 mais recentes), como antes.
        $period = ReportsPage::rangePeriod($_REQUEST, $today, 'todas');
        $dataInicial = $period['start'];
        $dataFinal = $period['end'];
        $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));

        $filters = [
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => '',
            'cliente' => $cliente,
            'date_field' => 'cancelado',
        ];

        $this->ensureFiscalHistoryReady();
        $repo = new ReportRepository();
        $rows = $repo->listCancelamentos($filters, 200);
        $count = count($rows);

        echo ReportsPage::header('notas', ReportsPage::rangePicker('cancelamentos', $period, ['mes_atual', 'mes_anterior', 'todas', 'personalizado'], ['cliente' => $cliente], $today));

        // Emitidas abre com o mesmo período (sem datas, o mês atual): um COUNT só, a mesma consulta da aba.
        $tabState = ['cancelamentos' => ['count' => ReportsPage::count($count, $count >= 200), 'tone' => $count > 0 ? 'cancelada' : 'neutro']];
        try {
            $emitidasStart = $dataInicial !== '' ? $dataInicial : date('Y-m-01');
            $emitidasEnd = $dataFinal !== '' ? $dataFinal : $today;
            if ($period['key'] === 'todas') {
                [$emitidasStart, $emitidasEnd] = [date('Y-m-01'), $today];
            }
            $emitidas = $repo->summaryNotas(['data_inicial' => $emitidasStart, 'data_final' => $emitidasEnd, 'status' => 'EMITIDA,CANCELADA']);
            $tabState['emitidas'] = ['count' => ReportsPage::count((int) ($emitidas['total_notas'] ?? 0))];
        } catch (\Throwable $e) {
            // Sem contagem.
        }
        echo ReportsPage::groupTabs('cancelamentos', $_GET, $tabState);

        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'cancelamentos'] + ReportsPage::periodParams($period),
            ReportsPage::wideField('Cliente', Ui::input('cliente', $cliente, 'text', ['placeholder' => 'Nome ou ID do cliente'])),
            ReportsPage::url('cancelamentos', [], ReportsPage::periodParams($period)),
            'Filtros dos cancelamentos'
        );

        $rowsHtml = '';
        foreach ($rows as $row) {
            $invoiceId = (int) ($row['invoiceid'] ?? 0);
            $clienteNome = $this->resolveClientName($row);
            $numeroNfse = (string) ($row['numero_nf'] ?? '');
            $emissaoFmt = $this->formatDate((string) ($row['emitida_em'] ?? ''), 'd/m/Y');
            $cancelFmt = $this->formatDate((string) ($row['cancelado_em'] ?? ''), 'd/m/Y');
            $valor = (float) ($row['invoice_total'] ?? 0);
            $prefix = (string) ($row['currency_prefix'] ?? 'R$ ');
            $suffix = (string) ($row['currency_suffix'] ?? '');

            $rowsHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($emissaoFmt) . '</td>'
                . '<td class="nfse-nowrap">' . Ui::h($cancelFmt) . '</td>'
                . '<td class="nfse-num">' . ReportView::orDash($numeroNfse) . '</td>'
                . '<td>' . ReportView::invoiceLink($invoiceId) . '</td>'
                . '<td class="nfse-break">' . Ui::h($clienteNome) . '</td>'
                . '<td class="nfse-num nfse-nowrap">' . Ui::h($this->formatMoney($valor, $prefix, $suffix)) . '</td>'
                . '</tr>';
        }

        $exportParams = [
            'tab' => 'cancelamentos',
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'cliente' => $cliente,
        ];
        echo ReportsPage::tableCard(
            'Cancelamentos',
            ReportsPage::count($count, $count >= 200),
            $count > 0 ? 'cancelada' : '',
            $this->postButton('relatoriosExport', 'Exportar CSV', $exportParams, 'nfse-btn')
            . $this->postButton('relatoriosExportZip', 'Baixar XMLs (ZIP)', $exportParams, 'nfse-btn'),
            ['Emissão', 'Cancelamento', ['NFS-e', 'nfse-num'], 'Fatura', 'Cliente', ['Valor', 'nfse-num']],
            $rowsHtml,
            ['Nenhum cancelamento encontrado para os critérios selecionados.'],
            ReportsPage::footer($count > 0 ? 'Exibindo <b>' . $count . '</b> cancelamentos (até 200 mais recentes)' : 'Nenhum resultado'),
            'nfse-rel-cancelamentos'
        );
    }


    public function showRelatorioAuditoria(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('auditoria');
        }

        $today = date('Y-m-d');
        // Período único de Fatura × NFS-e; mes (do resumo e dos links antigos) ainda vale como o mês inteiro.
        $period = self::faturaNfsePeriod($_REQUEST, $today);
        $cliente = mb_substr(trim((string) ($_REQUEST['cliente'] ?? '')), 0, 120, 'UTF-8');
        $gatewayMap = $this->getAuditoriaActiveGatewayMap();
        $gatewayKeys = array_keys($gatewayMap);

        $repo = new ReportRepository();
        $filters = [
            'data_inicial' => $period['start'],
            'data_final' => $period['end'],
            'gateways' => $gatewayKeys,
            'cliente' => $cliente,
        ];
        $rows = $repo->listAuditoriaInvoices($filters, 200);
        $summary = $repo->summaryAuditoriaInvoices($filters);
        $total = (int) ($summary['total_invoices'] ?? 0);

        echo ReportsPage::header('fatura_nfse', ReportsPage::rangePicker('auditoria', $period, array_keys(ReportsPage::RANGE_OPTIONS), ['cliente' => $cliente], $today));

        $tabState = ['auditoria' => ['count' => ReportsPage::count($total), 'tone' => $total > 0 ? 'warn' : 'neutro']];
        try {
            // A outra aba abre com o mesmo período: um COUNT só (UnpaidNfseReportRepository::summary).
            $naoPagas = (int) ((new UnpaidNfseReportRepository())->summary(['data_inicial' => $period['start'], 'data_final' => $period['end']])['total_notas'] ?? 0);
            $tabState[NfseNaoPagasReportController::TAB] = ['count' => ReportsPage::count($naoPagas), 'tone' => $naoPagas > 0 ? 'warn' : 'neutro'];
        } catch (\Throwable $e) {
            // Sem contagem.
        }
        echo ReportsPage::groupTabs('auditoria', $_GET, $tabState);

        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'auditoria'] + ReportsPage::periodParams($period),
            ReportsPage::wideField('Cliente', Ui::input('cliente', $cliente, 'text', ['placeholder' => 'Nome ou ID do cliente'])),
            ReportsPage::url('auditoria', []),
            'Filtros das faturas pagas sem NFS-e'
        );

        echo ReportsPage::kpis([['title' => 'Pagas sem NFS-e', 'items' => [
            ['label' => 'Faturas', 'value' => $total, 'sub' => 'pagas sem nota', 'tone' => $total > 0 ? 'warn' : ''],
            ['label' => 'Valor total', 'value' => $this->formatMoney((float) ($summary['total_valor'] ?? 0), 'R$ ', '')],
        ]]]);

        if (empty($gatewayKeys)) {
            echo Ui::callout('warn', 'Nenhum gateway ativo', 'Nenhum gateway ativo e habilitado no addon foi encontrado para a auditoria.');
        }
        echo ReportsPage::folds(
            self::faturaNfseCallout(),
            !empty($gatewayKeys) ? ReportsPage::fold(
                'Gateways conferidos',
                implode(', ', array_values($gatewayMap)) . ' (ativos e habilitados no addon). Sem gateway ativo, aparece o aviso “Nenhum gateway ativo”.'
            ) : ''
        );

        $rowsHtml = '';
        foreach ($rows as $row) {
            $invoiceId = (int) ($row['invoice_id'] ?? 0);
            $clienteNome = $this->resolveClientName($row);
            $paidAt = $this->formatDate((string) ($row['paid_at'] ?? ''), 'd/m/Y H:i');
            $gatewayKey = strtolower(trim((string) ($row['paymentmethod'] ?? '')));
            $gatewayLabel = $gatewayMap[$gatewayKey] ?? ($gatewayKey !== '' ? $gatewayKey : '-');
            $valor = (float) ($row['invoice_total'] ?? 0);
            $prefix = (string) ($row['currency_prefix'] ?? 'R$ ');
            $suffix = (string) ($row['currency_suffix'] ?? '');

            $rowsHtml .= '<tr>'
                . '<td>' . ReportView::invoiceLink($invoiceId) . '</td>'
                . '<td class="nfse-break">' . Ui::h($clienteNome) . '</td>'
                . '<td class="nfse-nowrap">' . Ui::h($paidAt) . '</td>'
                . '<td class="nfse-break">' . Ui::h($gatewayLabel) . '</td>'
                . '<td class="nfse-num nfse-nowrap">' . Ui::h($this->formatMoney($valor, $prefix, $suffix)) . '</td>'
                . '</tr>';
        }

        $shown = count($rows);
        echo ReportsPage::tableCard(
            'Pagas sem NFS-e',
            ReportsPage::count($total),
            $total > 0 ? 'warn' : '',
            $this->postButton('relatoriosExport', 'Exportar CSV', ['tab' => 'auditoria', 'cliente' => $cliente] + ReportsPage::periodParams($period), 'nfse-btn'),
            ['Fatura', 'Cliente', 'Pagamento', 'Gateway', ['Valor', 'nfse-num']],
            $rowsHtml,
            ['Nenhuma fatura encontrada para os critérios selecionados.'],
            ReportsPage::footer($shown > 0
                ? ($total > $shown ? 'Exibindo as <b>' . $shown . '</b> faturas mais recentes de <b>' . $total . '</b> (até 200).' : '<b>' . $shown . '</b> ' . ($shown === 1 ? 'fatura' : 'faturas') . ' (até 200).') . ' Abra a fatura para emitir a nota manualmente.'
                : 'Nenhum resultado'),
            'nfse-rel-auditoria'
        );
    }

    /**
     * Período das duas abas de Fatura × NFS-e (auditoria e nfse_nao_pagas): mês atual por padrão, mês
     * anterior, todas as datas ou personalizado; mes=Y-m (resumo e links antigos da aba auditoria) é o
     * mês inteiro. A aba auditoria filtra pela data de pagamento; nfse_nao_pagas, pela data de emissão.
     *
     * @param array<string, mixed> $query
     * @return array{key: string, start: string, end: string}
     */
    public static function faturaNfsePeriod(array $query, string $today): array
    {
        return ReportsPage::rangePeriod($query, $today, 'mes_atual', true);
    }

    /** Aviso comum das duas abas de Fatura × NFS-e. */
    public static function faturaNfseCallout(): string
    {
        // Orientação, não problema: bloco recolhido neutro, sem cor. O link dos alertas fica sempre visível.
        return '<div class="nfse-relguide">' . ReportsPage::fold(
            'O que fazer com cada divergência',
            'Paga sem NFS-e: emita na fatura. Não paga: cancele à mão, se cabível.',
            '<p class="nfse-rel-note">Paga sem NFS-e: revise e emita manualmente na fatura, se for o caso. NFS-e de fatura não paga: quando cabível, cancele a nota à mão.</p>'
        ) . '<a class="nfse-relguide__link" href="addonmodules.php?module=OpenNfse&amp;action=alertas">Ver alertas de NFS-e</a></div>';
    }


    public function showRelatorioXmlAuditoria(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('xml_auditoria');
        }

        $today = date('Y-m-d');
        $requestedMonth = trim((string) ($_REQUEST['mes'] ?? ''));
        $defaultMonth = $this->getXmlAuditDefaultMonth();
        [$selectedMonth] = $this->resolveAuditoriaMonthRange($requestedMonth !== '' ? $requestedMonth : $defaultMonth);

        // Esta aba lê a pasta do mês no disco ao abrir (como antes).
        $audit = $this->buildXmlAuditData($selectedMonth);
        $periodLabel = $this->formatAuditoriaMonthLabel($selectedMonth);
        $orphanCount = (int) ($audit['orphan_count'] ?? 0);
        $missingCount = (int) ($audit['missing_reference_count'] ?? 0);
        $unexpectedCount = (int) ($audit['unexpected_status_count'] ?? 0);
        $duplicateCount = (int) ($audit['duplicate_reference_count'] ?? 0);
        $issueCount = $orphanCount + $missingCount + $unexpectedCount + $duplicateCount;
        $flashMessage = trim((string) ($_GET['msg'] ?? ''));

        echo ReportsPage::header('integridade', ReportsPage::monthPicker('xml_auditoria', $selectedMonth, [], $today));

        if ($flashMessage === 'orphan_cancel_done') {
            echo Ui::callout('ok', 'NFS-e órfã cancelada', 'O evento foi registrado no histórico fiscal.');
        }

        $run = null;
        try {
            // Selo da aba DPS × API: a última execução gravada do mês (um SELECT), sem chamar a API.
            $run = (new DpsApiAuditRepository())->findLatestRunByMonth($selectedMonth);
        } catch (\Throwable $e) {
            $run = null;
        }
        echo $this->integridadeTabs('xml_auditoria', $run, ['issues' => $issueCount, 'files' => (int) ($audit['physical_count'] ?? 0), 'orphans' => $orphanCount]);

        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'xml_auditoria', 'mes' => $selectedMonth],
            '',
            ReportsPage::url('xml_auditoria', ['mes' => $selectedMonth]),
            'Filtro da auditoria XML',
            '',
            '',
            false,
            'A pasta de XMLs do mês é lida de novo a cada abertura desta aba.',
            'Auditar'
        );

        $warnCount = static fn (int $n): string => $n > 0 ? 'warn' : '';
        echo ReportsPage::kpis([['title' => 'Pasta de XMLs · lida agora', 'items' => [
            ['label' => 'Arquivos no disco', 'value' => (int) ($audit['physical_count'] ?? 0)],
            ['label' => 'Cancelamentos no disco', 'value' => (int) ($audit['cancelamento_file_count'] ?? 0)],
            ['label' => 'XMLs referenciados', 'value' => (int) ($audit['db_reference_count'] ?? 0)],
            ['label' => 'Órfãos no disco', 'value' => $orphanCount, 'tone' => $warnCount($orphanCount)],
            ['label' => 'Referências quebradas', 'value' => $missingCount, 'tone' => $missingCount > 0 ? 'danger' : ''],
            ['label' => 'Status inconsistente', 'value' => $unexpectedCount, 'tone' => $warnCount($unexpectedCount)],
            ['label' => 'Referências duplicadas', 'value' => $duplicateCount, 'tone' => $warnCount($duplicateCount)],
        ]]]);

        $statusSummary = $this->buildXmlAuditStatusSummary((array) ($audit['status_counts'] ?? []));
        $statusText = $statusSummary !== '' ? 'Status atuais das notas que apontam para esta pasta: ' . $statusSummary . '.' : '';
        if ($issueCount > 0) {
            echo Ui::callout('warn', 'Foram encontradas ' . $issueCount . ' divergências técnicas entre filesystem e base para este mês', $statusText);
        } else {
            echo ReportsPage::note('Nenhuma divergência técnica entre a pasta mensal e o xml_path atual das notas', $statusText !== '' ? Ui::h($statusText) : '');
        }

        echo ReportsPage::folds(
            ReportsPage::fold(
                'Escopo da auditoria',
                'Pasta ' . (string) ($audit['relative_dir'] ?? '-') . ' · ' . $periodLabel,
                ReportView::keyValues([
                    ['Pasta', (string) ($audit['relative_dir'] ?? '-')],
                    ['Mês', $periodLabel],
                    ['Ambiente', (string) ($audit['environment_label'] ?? '-')],
                    ['Série', (string) ($audit['serie_label'] ?? '-')],
                ])
            ),
            ReportsPage::fold(
                'Como a pasta é comparada',
                'Pasta × xml_path atual de cada nota; arquivos cancelamento_nfse_* contam à parte e não viram órfãos.',
                '<p class="nfse-rel-note">Compara a pasta com o campo <code>xml_path</code> atual da base. Arquivos <code>cancelamento_nfse_*</code> são contabilizados separadamente e não entram como órfãos técnicos.</p>'
            )
        );

        $noteColumns = ['Data', 'Fatura e cliente', 'Status', ['NFS-e', 'nfse-num'], 'xml_path'];
        $noteRows = function (array $rows): string {
            $html = '';
            foreach ($rows as $row) {
                $dataRef = (string) ($row['reference_date'] ?? $row['emitida_em'] ?? $row['nfse_updated_at'] ?? '');
                $status = (string) ($row['status'] ?? '');
                $html .= '<tr>'
                    . '<td class="nfse-nowrap">' . Ui::h($this->formatDate($dataRef, 'd/m/Y')) . '</td>'
                    . '<td>' . ReportsPage::invoiceAndClient((int) ($row['invoiceid'] ?? 0), $this->resolveClientName($row)) . '</td>'
                    . '<td>' . ($status !== '' ? Ui::statusBadge($status) : ReportView::orDash('')) . '</td>'
                    . '<td class="nfse-num">' . ReportView::orDash((string) ($row['numero_nf'] ?? '')) . '</td>'
                    . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['xml_path_normalized'] ?? $row['xml_path'] ?? '')) . '</td>'
                    . '</tr>';
            }

            return $html;
        };
        $tone = static fn (int $n, string $t = 'warn'): string => $n > 0 ? $t : 'ok';

        $orphanFiles = (array) ($audit['orphan_files'] ?? []);
        $orphanHtml = '';
        foreach ($orphanFiles as $file) {
            $xmlPath = (string) ($file['relative_path'] ?? '');
            $action = '<span class="nfse-muted">-</span>';
            if ($xmlPath !== '') {
                $action = '<form class="nfse-inline-form" method="get" action="addonmodules.php">'
                    . Ui::hidden(['module' => 'OpenNfse', 'action' => 'cancelOrphanXmlForm', 'xml_path' => $xmlPath, 'mes' => $selectedMonth])
                    . Ui::button('Cancelar', ['sm', 'danger'])
                    . '</form>';
            }
            $orphanHtml .= '<tr>'
                . '<td class="nfse-break">' . ReportView::orDash((string) ($file['filename'] ?? '')) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash($xmlPath) . '</td>'
                . '<td class="nfse-nowrap">' . ReportView::orDash((string) ($file['modified_at'] ?? '')) . '</td>'
                . '<td class="nfse-num nfse-nowrap">' . Ui::h($this->formatAuditBytes((int) ($file['size'] ?? 0))) . '</td>'
                . '<td>' . $action . '</td>'
                . '</tr>';
        }
        echo ReportsPage::tableCard('Arquivos órfãos no disco', ReportsPage::count(count($orphanFiles)), $tone(count($orphanFiles)), '', ['Arquivo', 'Caminho', 'Modificado em', ['Tamanho', 'nfse-num'], 'Ação'], $orphanHtml, ['Nenhum arquivo órfão encontrado.', 'Cada arquivo órfão aparece aqui com o botão “Cancelar”.'], '', 'nfse-xml-orfaos');

        $missingRows = (array) ($audit['missing_reference_rows'] ?? []);
        echo ReportsPage::tableCard('Referências quebradas na base', ReportsPage::count(count($missingRows)), $tone(count($missingRows), 'danger'), '', $noteColumns, $noteRows($missingRows), ['Nenhuma referência quebrada encontrada.'], '', 'nfse-xml-quebradas');

        $unexpectedRows = (array) ($audit['unexpected_status_rows'] ?? []);
        echo ReportsPage::tableCard('Notas com XML salvo e status diferente de Emitida/Cancelada', ReportsPage::count(count($unexpectedRows)), $tone(count($unexpectedRows)), '', $noteColumns, $noteRows($unexpectedRows), ['Nenhuma nota inconsistente encontrada.'], '', 'nfse-xml-inconsistentes');

        $duplicateReferences = (array) ($audit['duplicate_references'] ?? []);
        $duplicateHtml = '';
        foreach ($duplicateReferences as $duplicate) {
            $invoiceLinks = [];
            foreach ((array) ($duplicate['rows'] ?? []) as $row) {
                $invoiceId = (int) ($row['invoiceid'] ?? 0);
                if ($invoiceId <= 0) {
                    continue;
                }
                $invoiceLinks[] = ReportView::invoiceLink($invoiceId);
            }

            $duplicateHtml .= '<tr>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($duplicate['xml_path'] ?? '')) . '</td>'
                . '<td class="nfse-num">' . (int) ($duplicate['count'] ?? 0) . '</td>'
                . '<td class="nfse-break">' . (!empty($invoiceLinks) ? implode(', ', $invoiceLinks) : '<span class="nfse-muted">-</span>') . '</td>'
                . '</tr>';
        }
        echo ReportsPage::tableCard('Referências duplicadas ao mesmo xml_path', ReportsPage::count(count($duplicateReferences)), $tone(count($duplicateReferences)), '', ['xml_path', ['Ocorrências', 'nfse-num'], 'Faturas'], $duplicateHtml, ['Nenhuma referência duplicada encontrada.'], '', 'nfse-xml-duplicadas');
    }

    public function showCancelOrphanXmlForm(): void
    {
        $xmlPath = trim((string) ($_REQUEST['xml_path'] ?? ''));
        if ($xmlPath === '') {
            Module::ui()->renderError('XML órfão inválido.');
            return;
        }

        try {
            $context = $this->buildOrphanXmlCancelContext($xmlPath);
        } catch (\Throwable $e) {
            Module::ui()->renderError('Erro ao preparar cancelamento do XML órfão: ' . $e->getMessage());
            return;
        }

        Module::ui()->renderHeader('Cancelar NFS-e órfã');
        $this->renderTabs('relatorios', 'Cancelar NFS-e órfã', 'Cancelamento de um XML que não é a nota atual da fatura');

        $selectedMonth = trim((string) ($_REQUEST['mes'] ?? ''));
        $backUrl = 'addonmodules.php?module=OpenNfse&action=relatorios&tab=xml_auditoria';
        if ($selectedMonth !== '') {
            $backUrl .= '&mes=' . rawurlencode($selectedMonth);
        }

        $token = (new TokenService())->token();

        echo '<div class="nfse-ui nfse-page">';
        echo Ui::sectionHeader(
            'Dados do XML órfão',
            'Confira a nota antes de cancelar.',
            Ui::button('Voltar para Auditoria XML', ['ghost'], ['href' => $backUrl]),
            'nfse-orfa-dados'
        );
        echo Ui::callout('warn', 'Operação fiscal', 'Esta ação cancela a NFS-e representada pelo XML órfão, sem alterar automaticamente a nota operacional atual da invoice.');

        echo ReportView::infoCard('', [
            ['Arquivo', (string) ($context['filename'] ?? '-')],
            ['Fatura', (string) (($context['invoiceid'] ?? 0) > 0 ? (string) $context['invoiceid'] : '-')],
            ['NFS-e', (string) (($context['numero_nf'] ?? '') !== '' ? $context['numero_nf'] : '-')],
            ['Emitida em', $this->formatDate((string) ($context['emitida_em'] ?? ''), 'd/m/Y H:i:s')],
            ['Caminho', (string) ($context['xml_path'] ?? '-')],
            ['ID DPS', (string) (($context['id_dps'] ?? '') !== '' ? $context['id_dps'] : '-')],
            ['Chave de acesso', (string) ($context['chave_acesso'] ?? '-')],
        ]);

        echo '<form method="post" action="addonmodules.php?module=OpenNfse&amp;action=cancelOrphanXml">';
        if ($token !== '') {
            echo Ui::hidden(['token' => $token]);
        }
        echo Ui::hidden(['xml_path' => (string) ($context['xml_path'] ?? '')]);
        if ($selectedMonth !== '') {
            echo Ui::hidden(['mes' => $selectedMonth]);
        }
        echo '<section class="nfse-card" aria-labelledby="nfse-orfa-motivo">';
        echo '<div class="nfse-card__head"><h3 class="nfse-card__title" id="nfse-orfa-motivo">Motivo do cancelamento</h3></div>';
        echo '<div class="nfse-form">';
        echo Ui::formRow(
            'Código do motivo',
            Ui::select('codigo_motivo', [
                '1' => '1 - Erro na emissão da NFS-e (será emitida outra nota correta)',
                '2' => '2 - Serviço não prestado / cancelamento da prestação',
                '9' => '9 - NFS-e emitida indevidamente',
            ], '9', ['id' => 'codigo_motivo'], 'nfse-input--full'),
            '',
            ['id' => 'codigo_motivo']
        );
        echo Ui::formRow('Motivo', Ui::input('motivo', 'Emissão indevida', 'text', ['id' => 'motivo'], 'nfse-input--full'), '', ['id' => 'motivo']);
        echo Ui::formRow('Descrição', Ui::input('descricao', 'NFS-e cancelada por ter sido emitida indevidamente, pois outra nota fiscal já foi emitida corretamente para a mesma operação.', 'text', ['id' => 'descricao'], 'nfse-input--full'), '', ['id' => 'descricao']);
        echo '</div>';
        echo Ui::saveBar(
            Ui::button('Voltar', ['ghost'], ['href' => $backUrl])
            . '<button type="submit" class="nfse-btn nfse-btn--danger" onclick="return confirm(\'Cancelar esta NFS-e órfã é uma operação fiscal. Continuar?\');">Cancelar NFS-e órfã</button>'
        );
        echo '</section>';
        echo '<script>';
        echo '(function(){';
        echo 'var map={';
        echo '"1":{m:"Erro na emissão",d:"NFS-e cancelada em razão de erro identificado na emissão. Será emitida nova nota fiscal com os dados corretos."},';
        echo '"2":{m:"Serviço não prestado",d:"NFS-e cancelada porque o serviço não foi prestado ao tomador, não gerando efeitos fiscais para a operação."},';
        echo '"9":{m:"Emissão indevida",d:"NFS-e cancelada por ter sido emitida indevidamente, pois outra nota fiscal já foi emitida corretamente para a mesma operação."}';
        echo '};';
        echo 'var sel=document.getElementById("codigo_motivo");';
        echo 'var motivo=document.getElementById("motivo");';
        echo 'var desc=document.getElementById("descricao");';
        echo 'if(!sel||!motivo||!desc){return;}';
        echo 'function apply(){var v=sel.value; if(!map[v]){return;} motivo.value=map[v].m; desc.value=map[v].d;}';
        echo 'sel.addEventListener("change", apply);';
        echo '})();';
        echo '</script>';
        echo '</form>';
        echo '</div>';

        Module::ui()->renderFooter();
    }

    public function cancelOrphanXml(): void
    {
        $xmlPath = trim((string) ($_REQUEST['xml_path'] ?? ''));
        $codigo = trim((string) ($_REQUEST['codigo_motivo'] ?? ''));
        $motivo = trim((string) ($_REQUEST['motivo'] ?? ''));
        $descricao = trim((string) ($_REQUEST['descricao'] ?? ''));
        if ($xmlPath === '' || $codigo === '' || $motivo === '' || $descricao === '') {
            Module::ui()->renderError('Preencha os dados do cancelamento da NFS-e órfã.');
            return;
        }

        try {
            (new NfseService())->cancelarNfseOrfaPorXmlPath($xmlPath, $codigo, $motivo, $descricao);
        } catch (\Throwable $e) {
            Module::ui()->renderError('Erro ao cancelar NFS-e órfã: ' . $e->getMessage());
            return;
        }

        $url = 'addonmodules.php?module=OpenNfse&action=relatorios&tab=xml_auditoria&msg=orphan_cancel_done';
        $selectedMonth = trim((string) ($_REQUEST['mes'] ?? ''));
        if ($selectedMonth !== '') {
            $url .= '&mes=' . rawurlencode($selectedMonth);
        }
        header('Location: ' . $url);
        exit;
    }


    public function showRelatorioHistoricoFiscal(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('historico_fiscal');
        }

        $this->ensureFiscalHistoryReady();

        $today = date('Y-m-d');
        $requestedMonth = trim((string) ($_REQUEST['mes'] ?? ''));
        $tipoRegistro = strtoupper(trim((string) ($_REQUEST['tipo_registro'] ?? '')));
        $invoiceFilter = trim((string) ($_REQUEST['invoiceid'] ?? ''));
        $page = (int) ($_REQUEST['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }

        $defaultMonth = $this->getXmlAuditDefaultMonth();
        [$selectedMonth] = $this->resolveAuditoriaMonthRange($requestedMonth !== '' ? $requestedMonth : $defaultMonth);

        $filters = [
            'month' => $selectedMonth,
            'tipo_registro' => $tipoRegistro,
            'invoiceid' => $invoiceFilter,
        ];

        $repo = new FiscalHistoryRepository();
        $summary = $repo->summaryHistory($filters);
        // As abas por tipo contam o mês todo (com a fatura filtrada): a mesma consulta, sem o tipo.
        $allTypes = $tipoRegistro === '' ? $summary : $repo->summaryHistory(['tipo_registro' => ''] + $filters);
        $perPage = 1000;
        $totalDocs = (int) ($summary['total_docs'] ?? 0);
        $totalPages = max(1, (int) ceil($totalDocs / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $offset = ($page - 1) * $perPage;
        $rows = $repo->listHistory($filters, $perPage, $offset);

        echo ReportsPage::header('historico', ReportsPage::monthPicker('historico_fiscal', $selectedMonth, ['tipo_registro' => $tipoRegistro, 'invoiceid' => $invoiceFilter], $today));

        $types = [
            '' => ['Todos', 'Todos os tipos', 'total_docs', 'neutro'],
            'EMISSAO' => ['Emissões', 'Tipo EMISSAO', 'total_emissoes', 'ok'],
            'CANCELAMENTO' => ['Cancelamentos', 'Tipo CANCELAMENTO', 'total_cancelamentos', 'cancelada'],
            'SNAPSHOT' => ['Snapshots legado', 'Tipo SNAPSHOT', 'total_snapshots', 'neutro'],
        ];
        $items = [];
        foreach ($types as $key => [$label, $desc, $field, $tone]) {
            $n = (int) ($allTypes[$field] ?? 0);
            $items[] = [
                'label' => $label,
                'desc' => $desc,
                'href' => ReportsPage::url('historico_fiscal', ['mes' => $selectedMonth], ['tipo_registro' => $key, 'invoiceid' => $invoiceFilter]),
                'current' => $key === $tipoRegistro || ($key === '' && !isset($types[$tipoRegistro])),
                'count' => ReportsPage::count($n),
                'tone' => $n > 0 ? $tone : 'neutro',
            ];
        }
        echo ReportsPage::tabs($items, 'Tipos de registro');

        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'historico_fiscal', 'mes' => $selectedMonth, 'tipo_registro' => $tipoRegistro],
            Ui::field('Fatura', Ui::input('invoiceid', $invoiceFilter, 'text', ['placeholder' => 'Nº da fatura'], 'nfse-input--w-md')),
            ReportsPage::url('historico_fiscal', ['mes' => $selectedMonth], ['tipo_registro' => $tipoRegistro]),
            'Filtros do histórico fiscal'
        );

        // Os KPIs seguem o tipo filtrado (como antes); só as abas mostram todos os tipos.
        $nCancel = (int) ($summary['total_cancelamentos'] ?? 0);
        echo ReportsPage::kpis([['items' => [
            ['label' => 'Documentos no período', 'value' => (int) ($summary['total_docs'] ?? 0)],
            ['label' => 'Emissões', 'value' => (int) ($summary['total_emissoes'] ?? 0)],
            ['label' => 'Cancelamentos', 'value' => $nCancel, 'tone' => $nCancel > 0 ? 'canceled' : ''],
            ['label' => 'Snapshots legado', 'value' => (int) ($summary['total_snapshots'] ?? 0), 'sub' => 'registros de antes do histórico'],
        ]]]);

        echo ReportsPage::fold(
            'Como o histórico é montado',
            'Ao abrir, o histórico é atualizado e completado com registros antigos (origem backfill). Até 1000 registros por página.'
        );

        $tipoTones = ['EMISSAO' => 'emitida', 'CANCELAMENTO' => 'cancelada'];
        $rowsHtml = '';
        foreach ($rows as $row) {
            $invoiceId = (int) ($row['invoiceid'] ?? 0);
            $eventDate = $this->resolveFiscalHistoryEventDate($row);
            $xmlBadges = [];
            if (trim((string) ($row['xml_path'] ?? '')) !== '') {
                $xmlBadges[] = 'NF';
            }
            if (trim((string) ($row['cancel_xml_path'] ?? '')) !== '') {
                $xmlBadges[] = 'CAN';
            }
            $statusFiscal = (string) ($row['status_fiscal'] ?? '');
            $tipo = (string) ($row['tipo_registro'] ?? '');
            $origem = trim((string) ($row['origem'] ?? ''));

            $rowsHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($this->formatDate($eventDate, 'd/m/Y H:i')) . '</td>'
                . '<td><div class="nfse-cell-stack">' . ($tipo !== '' ? Ui::badge($tipo, $tipoTones[strtoupper($tipo)] ?? 'neutro') : ReportView::orDash(''))
                . ($statusFiscal !== '' ? '<span class="nfse-cell-meta">' . Ui::h(Ui::statusLabel($statusFiscal)) . '</span>' : '') . '</div></td>'
                . '<td class="nfse-num">' . ReportView::orDash((string) ($row['numero_nf'] ?? '')) . '</td>'
                . '<td>' . ReportsPage::invoiceAndClient($invoiceId, $this->resolveClientName($row)) . '</td>'
                . '<td class="nfse-num nfse-nowrap">' . Ui::h($this->formatMoney((float) ($row['invoice_total'] ?? 0), (string) ($row['currency_prefix'] ?? 'R$ '), (string) ($row['currency_suffix'] ?? ''))) . '</td>'
                . '<td>' . ($origem !== '' ? '<span class="nfse-mono">' . Ui::h($origem) . '</span>' : ReportView::orDash('')) . '</td>'
                . '<td class="nfse-nowrap">' . ReportView::orDash(implode(' / ', $xmlBadges)) . '</td>'
                . '</tr>';
        }

        $baseParams = [
            'module' => 'OpenNfse',
            'action' => 'relatorios',
            'tab' => 'historico_fiscal',
            'mes' => $selectedMonth,
            'tipo_registro' => $tipoRegistro,
            'invoiceid' => $invoiceFilter,
        ];
        $firstItem = $totalDocs > 0 ? ($offset + 1) : 0;
        $lastItem = min($offset + count($rows), $totalDocs);
        echo ReportsPage::tableCard(
            'Documentos e eventos',
            ReportsPage::count($totalDocs),
            '',
            '<span class="nfse-reltable__note">Consulta: este relatório não tem exportação</span>',
            ['Data', 'Documento', ['NFS-e', 'nfse-num'], 'Fatura e cliente', ['Valor', 'nfse-num'], 'Origem', 'XMLs'],
            $rowsHtml,
            ['Nenhum registro fiscal encontrado para os critérios selecionados.'],
            ReportsPage::footer(
                Ui::rangeText($firstItem, $lastItem, $totalDocs, 'registros') . ' (1000 por página)',
                '',
                Ui::pager($baseParams, $page, $totalPages)
            ),
            'nfse-rel-historico'
        );
    }

    /**
     * Paginação de uma tabela com parâmetro próprio (page, dps_page ou gap_page): links com $params.
     *
     * @param array<string, string|int> $params
     */
    private function pagedPager(array $params, int $page, int $totalPages, string $pageParam = 'page'): string
    {
        if ($pageParam === 'page') {
            return Ui::pager($params, $page, $totalPages);
        }
        $link = static fn (int $p): string => 'addonmodules.php?' . http_build_query($params + [$pageParam => $p], '', '&', PHP_QUERY_RFC3986);

        return '<span class="nfse-pager">'
            . ($page > 1 ? Ui::button('Anterior', ['sm'], ['href' => $link($page - 1)]) : '<span class="nfse-btn nfse-btn--sm" aria-disabled="true">Anterior</span>')
            . '<span class="nfse-pager__current">Página ' . $page . ' de ' . max(1, $totalPages) . '</span>'
            . ($page < $totalPages ? Ui::button('Próxima', ['sm'], ['href' => $link($page + 1)]) : '<span class="nfse-btn nfse-btn--sm" aria-disabled="true">Próxima</span>')
            . '</span>';
    }

    /**
     * Abas internas de Integridade. DPS × API: a execução do mês (já lida pela página ou um SELECT pelo
     * mês). Pasta de XMLs: o resultado da leitura só quando a própria aba leu a pasta ($xml); na aba DPS
     * fica "Manual", sem ler o disco (não há resultado gravado da pasta).
     *
     * @param array<string, mixed>|null $run
     * @param array{issues: int, files: int, orphans: int}|null $xml
     */
    private function integridadeTabs(string $activeTab, ?array $run, ?array $xml): string
    {
        $state = [];
        if ($run === null) {
            $state['auditoria_api_dps'] = ['count' => 'Sem execução', 'tone' => 'neutro', 'desc' => 'Nenhuma execução neste mês'];
        } else {
            $info = ReportsSummaryService::runInfo($run);
            $date = $info['date'] !== '' ? $this->formatDate($info['date'], 'd/m') : '';
            $badge = $info['running'] ? ['Em andamento', 'neutro'] : ($info['issues'] > 0 ? ['Atenção', 'warn'] : ['OK', 'ok']);
            $state['auditoria_api_dps'] = [
                'count' => $badge[0],
                'tone' => $badge[1],
                'desc' => 'Execução #' . (int) ($run['id'] ?? 0) . ($date !== '' ? ' em ' . $date : '') . ' · '
                    . number_format($info['processed'], 0, ',', '.') . ' de ' . number_format($info['total'], 0, ',', '.') . ' DPS conferidas',
            ];
        }
        if ($xml === null) {
            $state['xml_auditoria'] = ['count' => 'Manual', 'tone' => 'neutro', 'desc' => 'Lida só ao abrir esta aba'];
        } else {
            $state['xml_auditoria'] = [
                'count' => $xml['issues'] > 0 ? number_format($xml['issues'], 0, ',', '.') . ($xml['issues'] === 1 ? ' divergência' : ' divergências') : 'OK',
                'tone' => $xml['issues'] > 0 ? 'warn' : 'ok',
                'desc' => number_format($xml['files'], 0, ',', '.') . ($xml['files'] === 1 ? ' arquivo lido agora' : ' arquivos lidos agora') . ' · '
                    . ($xml['orphans'] > 0 ? number_format($xml['orphans'], 0, ',', '.') . ($xml['orphans'] === 1 ? ' órfão' : ' órfãos') : 'nenhum órfão'),
            ];
        }

        return ReportsPage::groupTabs($activeTab, $_GET, $state);
    }

    public function showRelatorioAuditoriaApiDps(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('auditoria_api_dps');
        }

        $this->ensureFiscalHistoryReady();

        $requestedMonth = trim((string) ($_REQUEST['mes'] ?? ''));
        $defaultMonth = $this->getXmlAuditDefaultMonth();
        [$selectedMonth] = $this->resolveAuditoriaMonthRange($requestedMonth !== '' ? $requestedMonth : $defaultMonth);
        $dpsPage = max(1, (int) ($_REQUEST['dps_page'] ?? 1));
        $gapPage = max(1, (int) ($_REQUEST['gap_page'] ?? 1));
        $runId = (int) ($_REQUEST['run_id'] ?? 0);
        $startAudit = (string) ($_REQUEST['start_auditoria'] ?? '') === '1';
        $action = trim((string) ($_REQUEST['dps_audit_action'] ?? ''));
        $isAjax = (string) ($_REQUEST['ajax'] ?? '') === '1';
        $service = new DpsApiAuditService();
        $repo = new DpsApiAuditRepository();

        if ($isAjax && $action === 'process_batch') {
            header('Content-Type: application/json; charset=UTF-8');
            try {
                $payload = $service->processRunBatch($runId, 25);
                // last_error vem da tabela do addon: numa conexão latin1 chegaria com bytes inválidos e o json_encode falharia.
                echo json_encode(Utf8::normalizarValor(['success' => true, 'payload' => $payload]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (\Throwable $e) {
                http_response_code(500);
                echo json_encode(Utf8::normalizarValor([
                    'success' => false,
                    'error' => $e->getMessage(),
                    'payload' => $service->getRunPayload($runId),
                ]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            exit;
        }

        $auditError = null;
        if ($startAudit) {
            try {
                $run = $service->createRun($selectedMonth);
                $runId = (int) ($run['id'] ?? 0);
            } catch (\Throwable $e) {
                $auditError = $e->getMessage();
            }
        }

        $run = $runId > 0 ? $repo->findRun($runId) : null;
        if ($run !== null && (string) ($run['audit_month'] ?? '') !== $selectedMonth) {
            $run = null;
            $runId = 0;
        }
        if ($run === null) {
            $run = $repo->findLatestRunByMonth($selectedMonth);
        }
        if ($run !== null) {
            $runId = (int) ($run['id'] ?? 0);
        }

        $today = date('Y-m-d');
        $hasRun = is_array($run) && (string) ($run['audit_month'] ?? '') === $selectedMonth;
        echo ReportsPage::header('integridade', ReportsPage::monthPicker('auditoria_api_dps', $selectedMonth, [], $today));
        // A aba Pasta de XMLs não é lida daqui (ela lê o disco): só "Manual".
        echo $this->integridadeTabs('auditoria_api_dps', $hasRun ? $run : null, null);

        $filterHidden = ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'auditoria_api_dps', 'mes' => $selectedMonth];
        if ($runId > 0 && $hasRun) {
            $filterHidden['run_id'] = $runId;
        }
        echo ReportsPage::filters(
            $filterHidden,
            '',
            ReportsPage::url('auditoria_api_dps', ['mes' => $selectedMonth]),
            'Filtro da auditoria DPS',
            '',
            '',
            false,
            'A conferência DPS × API mostra a última execução do mês; uma nova execução só começa em “Iniciar auditoria assíncrona”.',
            'Atualizar'
        );

        // Começar a auditoria é sempre uma ação explícita (GET com start_auditoria=1), nunca um link de aba.
        $startButton = ReportsPage::getButton('Iniciar auditoria assíncrona', ['tab' => 'auditoria_api_dps', 'mes' => $selectedMonth, 'start_auditoria' => '1'], ['primary']);
        $whyFold = ReportsPage::fold(
            'Por que esta função existe',
            'Confere se as DPS locais foram reconhecidas pela API, se as chaves batem e se há saltos na numeração.',
            '<p class="nfse-rel-note">Esta auditoria existe para conferir se as DPS geradas localmente foram reconhecidas pela API, identificar divergências entre a chave local e a chave retornada pela consulta oficial, e apontar possíveis lacunas na sequência da DPS que indiquem tentativas perdidas, falhas de persistência ou saltos sem evidência técnica.</p>'
        );

        if ($auditError !== null) {
            echo Ui::callout('danger', 'Falha ao executar a auditoria API por DPS', $auditError, '<div class="nfse-actions nfse-relcallout__actions">' . $startButton . '</div>');
            echo ReportsPage::folds($whyFold);
            return;
        }

        if (!is_array($run)) {
            echo ReportsPage::note('Nenhuma execução neste mês', Ui::h('Clique em "Iniciar auditoria assíncrona" para criar uma execução em lotes da conferência por DPS.') . '<div class="nfse-actions nfse-relcallout__actions">' . $startButton . '</div>');
            echo ReportsPage::folds($whyFold);
            return;
        }

        $statusCounts = [
            'OK' => (int) ($run['ok_count'] ?? 0),
            'LOCAL_SEM_CHAVE' => (int) ($run['local_sem_chave_count'] ?? 0),
            'SEM_CHAVE_API' => (int) ($run['sem_chave_api_count'] ?? 0),
            'NAO_ENCONTRADA' => (int) ($run['nao_encontrada_count'] ?? 0),
            'CHAVE_DIVERGENTE' => (int) ($run['chave_divergente_count'] ?? 0),
            'ERRO_API' => (int) ($run['erro_api_count'] ?? 0),
            'SEM_ID_DPS' => (int) ($run['sem_id_dps_count'] ?? 0),
        ];
        $totalItems = (int) ($run['total_items'] ?? 0);
        $processed = (int) ($run['processed_items'] ?? 0);
        $runInfo = ReportsSummaryService::runInfo($run);
        $runDate = $runInfo['date'] !== '' ? $this->formatDate($runInfo['date'], 'd/m') : '';
        $others = $statusCounts['LOCAL_SEM_CHAVE'] + $statusCounts['SEM_CHAVE_API'] + $statusCounts['NAO_ENCONTRADA'] + $statusCounts['ERRO_API'] + $statusCounts['SEM_ID_DPS'];
        $othersTone = $statusCounts['ERRO_API'] > 0 ? 'danger' : (($statusCounts['SEM_CHAVE_API'] + $statusCounts['NAO_ENCONTRADA']) > 0 ? 'warn' : '');
        $gapCount = (int) ($run['gap_count'] ?? 0);
        $first = ($run['first_number'] ?? null) !== null ? (string) $run['first_number'] : '';
        $last = ($run['last_number'] ?? null) !== null ? (string) $run['last_number'] : '';
        $currentSeq = ($run['current_sequence_last_number'] ?? null) !== null ? (string) $run['current_sequence_last_number'] : '-';
        echo ReportsPage::kpis([
            ['title' => 'DPS × API · execução #' . $runId . ($runDate !== '' ? ' (' . $runDate . ')' : ''), 'items' => [
                ['label' => 'Processadas', 'value' => number_format($processed, 0, ',', '.') . ' de ' . number_format($totalItems, 0, ',', '.'), 'sub' => 'DPS locais do mês', 'tone' => $totalItems > 0 && $processed >= $totalItems ? 'ok' : ''],
                ['label' => 'OK', 'value' => $statusCounts['OK'], 'sub' => 'chave local = chave na API', 'tone' => $statusCounts['OK'] > 0 ? 'ok' : ''],
                ['label' => 'Divergentes', 'value' => $statusCounts['CHAVE_DIVERGENTE'], 'sub' => 'chave local diferente da API', 'tone' => $statusCounts['CHAVE_DIVERGENTE'] > 0 ? 'danger' : ''],
                [
                    'label' => 'Outros resultados',
                    'value' => $others,
                    'sub' => 'sem chave local ' . $statusCounts['LOCAL_SEM_CHAVE'] . ' · sem chave na API ' . $statusCounts['SEM_CHAVE_API'] . ' · não encontradas ' . $statusCounts['NAO_ENCONTRADA'] . ' · erros API ' . $statusCounts['ERRO_API'] . ' · sem ID DPS ' . $statusCounts['SEM_ID_DPS'],
                    'tone' => $othersTone,
                ],
            ]],
            ['title' => 'Sequência DPS', 'items' => [
                ['label' => 'Faixa do mês', 'value' => $first !== '' || $last !== '' ? ($first !== '' ? $first : '-') . '–' . ($last !== '' ? $last : '-') : '-', 'sub' => 'último sequencial atual: ' . $currentSeq],
                ['label' => 'Lacunas', 'value' => $gapCount, 'tone' => $gapCount > 0 ? 'warn' : 'ok'],
            ]],
        ]);

        $status = (string) ($run['status'] ?? 'pending');
        $progressPercent = $totalItems > 0 ? (int) round(($processed / max(1, $totalItems)) * 100) : 100;
        $isRunning = $status === 'running' || $status === 'pending';
        $lastRunError = trim((string) ($run['last_error'] ?? ''));
        $runBody = '<div class="nfse-relrun">'
            . '<div>Status <b id="dps-audit-status-label">' . Ui::h($status) . '</b>' . ($runDate !== '' ? ' · ' . Ui::h($runDate) : '') . '</div>'
            . ReportView::progress($progressPercent, 'dps-audit-progress-bar')
            . '<div id="dps-audit-progress-text">' . $processed . ' de ' . $totalItems . ' DPS processadas (' . $progressPercent . '%).</div>';
        if ($isRunning) {
            $runBody .= '<div id="dps-audit-runtime-hint" class="nfse-rel-hint">Processamento em andamento por lotes curtos. Mantenha esta página aberta até a conclusão, pois os próximos lotes e as retentativas automáticas dependem desta aba ativa no navegador.</div>';
        }
        $runBody .= '<div id="dps-audit-retry-state" class="nfse-rel-hint"' . ($isRunning ? '' : ' hidden') . '></div>';
        $runBody .= '<div id="dps-audit-last-error" class="nfse-rel-error"' . ($lastRunError !== '' ? '' : ' hidden') . '>' . Ui::h($lastRunError) . '</div>';
        // Nova execução: o mesmo form GET (start_auditoria=1), junto da execução atual.
        $runBody .= '<div class="nfse-actions nfse-relcallout__actions">' . $startButton . '</div>';
        $runBody .= '</div>';
        // Cor só quando a execução terminou com erro; em andamento ou concluída, bloco neutro.
        echo $lastRunError !== '' && !$isRunning
            ? Ui::callout('warn', 'Execução assíncrona #' . $runId, '', $runBody)
            : ReportsPage::note('Execução assíncrona #' . $runId, $runBody);

        echo ReportsPage::folds(
            $whyFold,
            ReportsPage::fold('Avisos possíveis', '“Nenhuma execução neste mês”, “Falha ao executar a auditoria API por DPS” e, na pasta de XMLs, “NFS-e órfã cancelada”.')
        );

        $statusLabelMap = [
            'OK' => ['OK', 'ok'],
            'DIVERGENCIA_CANCELADA' => ['Diverg. cancelada', 'emitida'],
            'DIVERGENCIA_REEMITIDA' => ['Diverg. reemitida', 'emitida'],
            'LOCAL_SEM_CHAVE' => ['Local sem chave', 'neutro'],
            'SEM_CHAVE_API' => ['API sem chave', 'warn'],
            'NAO_ENCONTRADA' => ['Não encontrada', 'warn'],
            'CHAVE_DIVERGENTE' => ['Chave divergente', 'danger'],
            'ERRO_API' => ['Erro API', 'erro'],
            'SEM_ID_DPS' => ['Sem ID DPS', 'neutro'],
        ];

        $dpsPerPage = 100;
        $dpsTotal = $repo->countResults($runId, 'DPS');
        $dpsPages = max(1, (int) ceil($dpsTotal / $dpsPerPage));
        if ($dpsPage > $dpsPages) {
            $dpsPage = $dpsPages;
        }
        $dpsRows = $repo->listResults($runId, 'DPS', $dpsPerPage, ($dpsPage - 1) * $dpsPerPage);

        $gapPerPage = 100;
        $gapTotal = $repo->countResults($runId, 'GAP');
        $gapPages = max(1, (int) ceil($gapTotal / $gapPerPage));
        if ($gapPage > $gapPages) {
            $gapPage = $gapPages;
        }
        $gapRows = $repo->listResults($runId, 'GAP', $gapPerPage, ($gapPage - 1) * $gapPerPage);
        $gapHtml = '';
        foreach ($gapRows as $row) {
            $gapHtml .= '<tr>'
                . '<td class="nfse-num">' . ReportView::orDash((string) ($row['numero_dps'] ?? '')) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['id_dps'] ?? '')) . '</td>'
                . '<td>' . ReportView::orDash((string) ($row['evidence_classification'] ?? '')) . '</td>'
                . '<td class="nfse-num">' . (int) ($row['evidence_count'] ?? 0) . '</td>'
                . '<td class="nfse-break">' . Ui::h((string) ($row['audit_message'] ?? '')) . '</td>'
                . '</tr>';
        }
        $baseGapParams = [
            'module' => 'OpenNfse',
            'action' => 'relatorios',
            'tab' => 'auditoria_api_dps',
            'mes' => $selectedMonth,
            'run_id' => $runId,
            'dps_page' => $dpsPage,
        ];
        $gapFirst = $gapTotal > 0 ? (($gapPage - 1) * $gapPerPage + 1) : 0;
        $gapLast = min(($gapPage - 1) * $gapPerPage + count($gapRows), $gapTotal);
        // Ordem de antes: DPS conferidas primeiro, lacunas depois.
        $gapCard = ReportsPage::tableCard(
            'Lacunas na sequência DPS',
            ReportsPage::count($gapTotal),
            $gapTotal > 0 ? 'warn' : 'ok',
            '',
            [['Seq.', 'nfse-num'], 'ID DPS esperado', 'Classificação', ['Evidências', 'nfse-num'], 'Leitura'],
            $gapHtml,
            ['Nenhuma lacuna na sequência das DPS do período', 'A numeração das DPS do mês não tem saltos.'],
            ReportsPage::footer(Ui::rangeText($gapFirst, $gapLast, $gapTotal, 'lacunas') . ($gapTotal > 0 ? ' (100 por página)' : ''), '', $this->pagedPager($baseGapParams, $gapPage, $gapPages, 'gap_page')),
            'nfse-dps-lacunas'
        );

        $dpsHtml = '';
        foreach ($dpsRows as $row) {
            $statusKey = (string) ($row['audit_status'] ?? 'SEM_ID_DPS');
            $statusMeta = $statusLabelMap[$statusKey] ?? [$statusKey, ''];
            $eventDate = (string) (($row['event_date'] ?? '') !== '' ? $row['event_date'] : (($row['created_at'] ?? '') !== '' ? $row['created_at'] : ''));
            $localChave = trim((string) ($row['local_chave_acesso'] ?? ''));
            $apiChave = trim((string) ($row['api_chave_acesso'] ?? ''));
            $message = trim((string) ($row['audit_message'] ?? ''));

            $dpsHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($this->formatDate($eventDate, 'd/m/Y H:i')) . '</td>'
                . '<td>' . ReportsPage::invoiceAndClient((int) ($row['invoiceid'] ?? 0), $this->resolveClientName($row)) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['id_dps'] ?? '')) . '</td>'
                . '<td class="nfse-num">' . ReportView::orDash((string) (($row['numero_dps'] ?? null) !== null ? $row['numero_dps'] : '')) . '</td>'
                . '<td class="nfse-num">' . ReportView::orDash((string) ($row['numero_nf'] ?? '')) . '</td>'
                . '<td><div class="nfse-cell-stack">' . Ui::badge((string) $statusMeta[0], (string) $statusMeta[1])
                . ($message !== '' ? '<span class="nfse-cell-meta">' . Ui::h($message) . '</span>' : '') . '</div></td>'
                . '<td class="nfse-break nfse-mono"><div>Local: ' . Ui::h($localChave !== '' ? $localChave : '-') . '</div><div>API: ' . Ui::h($apiChave !== '' ? $apiChave : '-') . '</div></td>'
                . '</tr>';
        }
        $baseDpsParams = [
            'module' => 'OpenNfse',
            'action' => 'relatorios',
            'tab' => 'auditoria_api_dps',
            'mes' => $selectedMonth,
            'run_id' => $runId,
            'gap_page' => $gapPage,
        ];
        $dpsFirst = $dpsTotal > 0 ? (($dpsPage - 1) * $dpsPerPage + 1) : 0;
        $dpsLast = min(($dpsPage - 1) * $dpsPerPage + count($dpsRows), $dpsTotal);
        echo ReportsPage::tableCard(
            'DPS conferidas na API',
            ReportsPage::count($dpsTotal),
            '',
            '',
            ['Data', 'Fatura e cliente', 'ID DPS', ['Seq.', 'nfse-num'], ['NFS-e', 'nfse-num'], 'Resultado', 'Chave local / API'],
            $dpsHtml,
            ['Nenhuma emissão com DPS foi encontrada no período selecionado.'],
            ReportsPage::footer(Ui::rangeText($dpsFirst, $dpsLast, $dpsTotal, 'DPS') . ($dpsTotal > 0 ? ' (100 por página)' : ''), '', $this->pagedPager($baseDpsParams, $dpsPage, $dpsPages, 'dps_page')),
            'nfse-dps-conferencia'
        );
        echo $gapCard;

        if ($status === 'running' || $status === 'pending') {
            $ajaxBaseUrl = 'addonmodules.php?' . http_build_query([
                'module' => 'OpenNfse',
                'action' => 'relatorios',
                'tab' => 'auditoria_api_dps',
                'mes' => $selectedMonth,
                'run_id' => $runId,
                'ajax' => 1,
                'dps_audit_action' => 'process_batch',
            ], '', '&', PHP_QUERY_RFC3986);
            $reloadUrl = 'addonmodules.php?' . http_build_query([
                'module' => 'OpenNfse',
                'action' => 'relatorios',
                'tab' => 'auditoria_api_dps',
                'mes' => $selectedMonth,
                'run_id' => $runId,
            ], '', '&', PHP_QUERY_RFC3986);
            echo "<script>
(() => {
  const progressBar = document.getElementById('dps-audit-progress-bar');
  const progressText = document.getElementById('dps-audit-progress-text');
  const statusLabel = document.getElementById('dps-audit-status-label');
  const runtimeHint = document.getElementById('dps-audit-runtime-hint');
  const retryState = document.getElementById('dps-audit-retry-state');
  const lastErrorBox = document.getElementById('dps-audit-last-error');
  const ajaxBaseUrl = " . json_encode($ajaxBaseUrl) . ";
  const reloadUrl = " . json_encode($reloadUrl) . ";
  let retryCount = 0;
  let inFlight = false;
  let retryTimer = null;

  function setLastError(detail) {
    if (!lastErrorBox) {
      return;
    }
    if (!detail) {
      lastErrorBox.hidden = true;
      lastErrorBox.textContent = '';
      return;
    }
    lastErrorBox.hidden = false;
    lastErrorBox.textContent = detail;
  }

  function scheduleRetry(kind, detail, delayMs) {
    retryCount += 1;
    if (runtimeHint) {
      runtimeHint.textContent = kind === 'backend'
        ? 'O lote retornou erro de aplicação. A retentativa automática permanece ativa.'
        : 'Falha de comunicação detectada. A retentativa automática permanece ativa.';
    }
    if (retryState) {
      retryState.hidden = false;
      retryState.textContent = 'Tentativa automática #' + retryCount + ' agendada para ' + (delayMs / 1000) + 's. A execução continuará do ponto já persistido.';
    }
    setLastError(detail || 'Erro sem detalhe retornado.');
    window.clearTimeout(retryTimer);
    retryTimer = window.setTimeout(tick, delayMs);
  }

  function buildHttpDetail(response, bodyText) {
    const statusText = response && response.status ? 'HTTP ' + response.status + (response.statusText ? ' ' + response.statusText : '') : 'Resposta HTTP inválida';
    const snippet = String(bodyText || '').trim();
    if (!snippet) {
      return statusText;
    }
    return statusText + ': ' + snippet.slice(0, 800);
  }

  function applyPayload(payload) {
    if (!payload || typeof payload !== 'object') {
      return;
    }
    if (statusLabel) {
      statusLabel.textContent = payload.status || 'running';
    }
    if (progressBar) {
      progressBar.style.width = String(payload.progress_percent || 0) + '%';
    }
    if (progressText) {
      progressText.textContent = String(payload.processed_items || 0) + ' de ' + String(payload.total_items || 0) + ' DPS processadas (' + String(payload.progress_percent || 0) + '%).';
    }
    if (payload.last_error) {
      setLastError(payload.last_error);
    } else if (retryCount === 0) {
      setLastError('');
    }
  }

  async function tick() {
    if (inFlight) {
      return;
    }
    inFlight = true;
    try {
      const response = await fetch(ajaxBaseUrl + '&_ts=' + Date.now(), { credentials: 'same-origin' });
      const rawText = await response.text();
      let data = null;
      try {
        data = rawText !== '' ? JSON.parse(rawText) : null;
      } catch (parseError) {
        throw new Error('Resposta inválida ao processar o lote. ' + buildHttpDetail(response, rawText));
      }
      if (!response.ok) {
        applyPayload(data && data.payload ? data.payload : null);
        scheduleRetry('backend', (data && data.error) ? String(data.error) : buildHttpDetail(response, rawText), 2500);
        return;
      }
      if (!data || typeof data !== 'object') {
        throw new Error('Resposta vazia ao processar o lote da auditoria.');
      }
      if (!data.success) {
        applyPayload(data.payload || null);
        scheduleRetry('backend', data.error || 'Falha ao processar um lote da auditoria.', 2500);
        return;
      }
      const payload = data.payload || {};
      retryCount = 0;
      if (retryState) {
        retryState.textContent = '';
        retryState.hidden = true;
      }
      if (runtimeHint) {
        runtimeHint.textContent = 'Processamento em andamento por lotes curtos. Mantenha esta página aberta até a conclusão, pois os próximos lotes e as retentativas automáticas dependem desta aba ativa no navegador.';
      }
      setLastError(payload.last_error || '');
      applyPayload(payload);
      if (payload.finished) {
        window.location.href = reloadUrl;
        return;
      }
      retryTimer = window.setTimeout(tick, 600);
    } catch (error) {
      scheduleRetry('communication', error && error.message ? error.message : String(error), 2500);
    } finally {
      inFlight = false;
    }
  }
  retryTimer = window.setTimeout(tick, 300);
})();
</script>";
        }
    }

    public function showRelatorioAuditoriaApi(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('auditoria_api');
        }

        $this->ensureFiscalHistoryReady();

        $requestedMonth = trim((string) ($_REQUEST['mes'] ?? ''));
        $defaultMonth = $this->getXmlAuditDefaultMonth();
        [$selectedMonth] = $this->resolveAuditoriaMonthRange($requestedMonth !== '' ? $requestedMonth : $defaultMonth);

        $syncRequested = (string) ($_REQUEST['sync_nsu'] ?? '') === '1';
        $syncResult = null;
        $syncError = null;
        if ($syncRequested) {
            try {
                $syncResult = (new ApiAuditService())->syncByNsu(10);
            } catch (\Throwable $e) {
                $syncError = $e->getMessage();
            }
        }

        $config = (new ConfigRepository())->get();
        $environment = trim((string) ($config['environment'] ?? 'producao'));
        $apiRepo = new ApiAuditRepository();
        $state = $apiRepo->getSyncState($environment);
        $diagnostics = json_decode((string) ($state['last_diagnostics_json'] ?? ''), true);
        if (!is_array($diagnostics)) {
            $diagnostics = [];
        }
        $apiSummary = $apiRepo->summaryDistributedDocumentsByMonth($environment, $selectedMonth);
        $apiRows = $apiRepo->listDistributedDocumentsByMonth($environment, $selectedMonth);

        $historyRepo = new FiscalHistoryRepository();
        $localSummary = $historyRepo->summaryComparableHistoryByMonth($selectedMonth);
        $localRows = $historyRepo->listComparableHistoryByMonth($selectedMonth);
        $comparison = $this->buildApiAuditComparison($apiRows, $localRows);

        echo Ui::filterBar(
            ['hidden' => ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'auditoria_api']],
            Ui::field('Mês de referência', Ui::input('mes', $selectedMonth, 'month')),
            Ui::button('Filtrar')
            . Ui::button('Sincronizar NSU agora', ['primary'], ['name' => 'sync_nsu', 'value' => '1'])
            . Ui::button('Limpar', ['ghost'], ['href' => 'addonmodules.php?module=OpenNfse&action=relatorios&tab=auditoria_api']),
            'Filtro da auditoria API'
        );

        if ($syncError !== null) {
            echo Ui::callout('danger', 'Falha ao sincronizar a distribuição da API', $syncError);
        } elseif (is_array($syncResult)) {
            $processedCount = (int) ($syncResult['processed_count'] ?? 0);
            echo Ui::callout(
                $processedCount > 0 ? 'ok' : 'warn',
                $processedCount > 0 ? 'Sincronização concluída' : 'Sincronização concluída sem retorno de documentos',
                'Foram processados ' . $processedCount . ' documentos em ' . (int) ($syncResult['batch_count'] ?? 0) . ' lote(s), usando o modo ' . (string) ($syncResult['mode'] ?? 'com_cnpj') . '.'
            );
        }

        echo ReportView::infoCard('Estado da sincronização', [
            ['Ambiente', $environment !== '' ? $environment : 'producao'],
            ['CNPJ consulta', (string) (($state['cnpj_consulta'] ?? '') !== '' ? $state['cnpj_consulta'] : '-')],
            ['Último NSU', (int) ($state['ultimo_nsu'] ?? 0)],
            ['Maior NSU conhecido', (int) ($state['maior_nsu'] ?? 0)],
            ['Último sync', (string) (($state['ultimo_sync_em'] ?? '') !== '' ? $this->formatDate((string) $state['ultimo_sync_em'], 'd/m/Y H:i') : '-')],
            ['Modo usado', (string) (($state['last_sync_mode'] ?? '') !== '' ? $state['last_sync_mode'] : '-')],
        ]);

        if (!empty($diagnostics)) {
            $note = '';
            if (!empty($diagnostics['tested_at'])) {
                $note = 'Último teste em <b>' . Ui::h($this->formatDate((string) $diagnostics['tested_at'], 'd/m/Y H:i:s')) . '</b>, partindo do NSU <b>' . (int) ($diagnostics['initial_nsu'] ?? 0) . '</b>.';
            }
            $joinMessages = static function (array $messages): string {
                $parts = [];
                foreach ($messages as $message) {
                    if (!is_array($message)) {
                        continue;
                    }
                    $text = trim((string) (($message['mensagem'] ?? '') !== '' ? $message['mensagem'] : ($message['descricao'] ?? '')));
                    if ($text !== '') {
                        $parts[] = $text;
                    }
                }

                return !empty($parts) ? implode(' | ', $parts) : '-';
            };

            echo '<section class="nfse-card nfse-card--pad nfse-rel-info" aria-labelledby="nfse-api-diagnostico">';
            echo '<h3 class="nfse-card__title" id="nfse-api-diagnostico">Diagnóstico da distribuição</h3>';
            if ($note !== '') {
                echo '<div class="nfse-rel-note">' . $note . '</div>';
            }
            $diagModes = [
                'with_cnpj' => 'Consulta com CNPJ',
                'without_cnpj' => 'Consulta sem CNPJ',
            ];
            foreach ($diagModes as $diagKey => $diagLabel) {
                $diag = $diagnostics[$diagKey] ?? null;
                if (!is_array($diag)) {
                    continue;
                }

                echo '<div class="nfse-rel-sub">';
                echo '<div class="nfse-rel-sub__title">' . Ui::h($diagLabel) . '</div>';
                echo ReportView::keyValues([
                    ['Modo', (string) ($diag['mode'] ?? '-')],
                    ['CNPJ', (string) (($diag['cnpj_consulta'] ?? '') !== '' ? $diag['cnpj_consulta'] : '-')],
                    ['Processados', (int) ($diag['processed_count'] ?? 0)],
                    ['Lotes', (int) ($diag['batch_count'] ?? 0)],
                    ['Respostas vazias', (int) ($diag['empty_response_count'] ?? 0)],
                    ['Último NSU', (int) ($diag['ultimo_nsu'] ?? 0)],
                    ['Maior NSU', (int) ($diag['maior_nsu'] ?? 0)],
                ]);
                if (!empty($diag['error_message'])) {
                    echo Ui::callout('danger', 'Erro', (string) $diag['error_message']);
                }
                $alerts = is_array($diag['alertas'] ?? null) ? $diag['alertas'] : [];
                if (!empty($alerts)) {
                    echo '<div class="nfse-rel-note"><b>Alertas:</b> ' . Ui::h($joinMessages($alerts)) . '</div>';
                }
                $errors = is_array($diag['errors'] ?? null) ? $diag['errors'] : [];
                if (!empty($errors)) {
                    echo '<div class="nfse-rel-note nfse-text-danger"><b>Erros:</b> ' . Ui::h($joinMessages($errors)) . '</div>';
                }
                if (!empty($diag['raw_response_summary'])) {
                    echo '<div class="nfse-rel-note nfse-break"><b>Resumo bruto:</b> ' . Ui::h((string) $diag['raw_response_summary']) . '</div>';
                }
                echo '</div>';
            }
            echo '</section>';
        }

        $missingLocal = (array) ($comparison['missing_local'] ?? []);
        $missingApi = (array) ($comparison['missing_api'] ?? []);
        echo Ui::kpis([
            ['label' => 'API no período', 'value' => (int) ($apiSummary['total_docs'] ?? 0)],
            ['label' => 'Local no período', 'value' => (int) ($localSummary['total_docs'] ?? 0)],
            ['label' => 'API sem local', 'value' => count($missingLocal), 'tone' => count($missingLocal) > 0 ? 'warn' : ''],
            ['label' => 'Local sem API', 'value' => count($missingApi), 'tone' => count($missingApi) > 0 ? 'danger' : ''],
            ['label' => 'Correspondências', 'value' => (int) ($comparison['matched_count'] ?? 0)],
        ]);

        $localHtml = '';
        foreach ($missingLocal as $row) {
            $localHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($this->formatDate((string) ($row['referencia_em'] ?? ''), 'd/m/Y H:i')) . '</td>'
                . '<td>' . ReportView::orDash((string) ($row['tipo_documento'] ?? '')) . '</td>'
                . '<td class="nfse-num">' . (int) ($row['nsu'] ?? 0) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['chave_acesso'] ?? '')) . '</td>'
                . '<td class="nfse-num">' . ReportView::orDash((string) ($row['numero_nf'] ?? '')) . '</td>'
                . '<td>' . ReportView::orDash((string) ($row['tipo_evento'] ?? '')) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['_compare_key'] ?? '')) . '</td>'
                . '</tr>';
        }
        echo ReportView::tableCard(
            ['Data', 'Tipo', ['NSU', 'nfse-num'], 'Chave', ['NFS-e', 'nfse-num'], 'Evento', 'Chave de comparação'],
            $localHtml,
            'Nenhum documento da API ficou sem correspondente local no período.',
            'Documentos recebidos da API sem correspondente local',
            count($missingLocal) . ' documentos',
            '',
            'nfse-api-sem-local'
        );

        $apiHtml = '';
        foreach ($missingApi as $row) {
            $apiHtml .= '<tr>'
                . '<td class="nfse-nowrap">' . Ui::h($this->formatDate((string) ($row['_event_date'] ?? ''), 'd/m/Y H:i')) . '</td>'
                . '<td>' . ReportView::orDash((string) ($row['tipo_registro'] ?? '')) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['chave_acesso'] ?? '')) . '</td>'
                . '<td class="nfse-num">' . ReportView::orDash((string) ($row['numero_nf'] ?? '')) . '</td>'
                . '<td>' . ReportView::invoiceLink((int) ($row['invoiceid'] ?? 0)) . '</td>'
                . '<td class="nfse-break">' . Ui::h($this->resolveClientName($row)) . '</td>'
                . '<td class="nfse-break nfse-mono">' . ReportView::orDash((string) ($row['_compare_key'] ?? '')) . '</td>'
                . '</tr>';
        }
        echo ReportView::tableCard(
            ['Data', 'Tipo', 'Chave', ['NFS-e', 'nfse-num'], 'Fatura', 'Cliente', 'Chave de comparação'],
            $apiHtml,
            'Nenhum registro local ficou sem correspondente na API distribuida para o período.',
            'Histórico local sem correspondente na API distribuída',
            count($missingApi) . ' registros',
            '',
            'nfse-api-sem-api'
        );
    }


    public function showRelatorioLogs(bool $embedded = false): void
    {
        if (!$embedded) {
            $this->redirectRelatorios('logs');
        }

        $today = date('Y-m-d');
        // Logs abrem em "Todas as datas", como antes; o período só filtra quando escolhido.
        $period = ReportsPage::rangePeriod($_REQUEST, $today, 'todas');
        $dataInicial = $period['start'];
        $dataFinal = $period['end'];
        $invoiceFilter = trim((string) ($_REQUEST['invoiceid'] ?? ''));
        $tipoFilter = trim((string) ($_REQUEST['tipo'] ?? ''));
        $grupo = self::logsGrupo($_REQUEST['grupo'] ?? '');
        $qFilter = trim((string) ($_REQUEST['q'] ?? ''));
        $page = (int) ($_REQUEST['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }
        $perPage = 50;

        $buildQuery = static function () use ($invoiceFilter, $tipoFilter, $grupo, $dataInicial, $dataFinal, $qFilter) {
            return self::logsQuery($invoiceFilter, $tipoFilter, $grupo, $dataInicial, $dataFinal, $qFilter);
        };

        // Contagem por tipo: no período, pela faixa de ids (chave primária, como periodSummary); em
        // "Todas as datas", um GROUP BY tipo na tabela, que também dá a lista de tipos do filtro.
        $logRepo = new LogRepository();
        $idRange = null;
        $typeCounts = [];
        $tipoOptions = [];
        $latest = null;
        try {
            if ($period['key'] !== 'todas') {
                $idRange = $logRepo->periodIdRange($dataInicial, $dataFinal !== '' ? $dataFinal : $today);
            }
            $typeCounts = $logRepo->countByType($idRange);
            if ($idRange === null) {
                $latest = $logRepo->latest();
            } elseif ($idRange[1] > 0 && $idRange[0] < $idRange[1]) {
                $latest = $logRepo->latest($idRange[1]);
            }
        } catch (\Throwable $e) {
            $typeCounts = [];
        }
        try {
            // O filtro "Tipo exato" lista todos os tipos distintos da tabela, como antes.
            $tipoOptions = $idRange === null && $typeCounts !== [] ? array_keys($typeCounts) : $logRepo->distinctTypes();
        } catch (\Throwable $e) {
            $tipoOptions = [];
        }
        if ($tipoFilter !== '' && !in_array($tipoFilter, $tipoOptions, true)) {
            $tipoOptions[] = $tipoFilter;
        }

        $total = (int) $buildQuery()->count('l.id');
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $rows = $buildQuery()
            ->select([
                'l.id',
                'l.nota_id',
                'l.tipo',
                'l.request',
                'l.response',
                'l.created_at',
                'n.invoiceid as nota_invoiceid',
            ])
            ->orderBy('l.id', 'desc')
            ->offset($offset)
            ->limit($perPage)
            ->get();

        $keep = ['grupo' => $grupo, 'invoiceid' => $invoiceFilter, 'tipo' => $tipoFilter, 'q' => $qFilter];
        echo ReportsPage::header('logs', ReportsPage::rangePicker('logs', $period, array_keys(ReportsPage::RANGE_OPTIONS), $keep, $today));

        // Contagens por grupo saem da contagem por tipo; com fatura, tipo ou busca, elas não batem com a lista e somem.
        $showCounts = $invoiceFilter === '' && $tipoFilter === '' && $qFilter === '';
        $groupCounts = ['' => array_sum($typeCounts)];
        $errorCount = 0;
        foreach ($typeCounts as $tipo => $n) {
            $key = LogRepository::groupOf($tipo);
            if ($key !== '') {
                $groupCounts[$key] = ($groupCounts[$key] ?? 0) + $n;
            }
            if (LogRepository::isErrorType($tipo)) {
                $errorCount += $n;
            }
        }
        $groups = ['' => ['label' => 'Todos', 'desc' => 'Todos os tipos']] + LogRepository::GROUPS;
        $items = [];
        foreach ($groups as $key => $group) {
            $n = (int) ($groupCounts[$key] ?? 0);
            $items[] = [
                'label' => $group['label'],
                'desc' => $group['desc'],
                'href' => ReportsPage::url('logs', $_GET, ['grupo' => $key, 'invoiceid' => $invoiceFilter, 'q' => $qFilter]),
                'current' => $key === $grupo,
                'count' => $showCounts ? ReportsPage::count($n) : '',
                'tone' => 'neutro',
            ];
        }
        echo ReportsPage::tabs($items, 'Grupos de tipo');

        $tipoSelect = ['' => 'Todos os tipos'];
        foreach ($tipoOptions as $t) {
            $tipoSelect[$t] = $t;
        }
        echo ReportsPage::filters(
            ['module' => 'OpenNfse', 'action' => 'relatorios', 'tab' => 'logs', 'grupo' => $grupo] + ReportsPage::periodParams($period),
            Ui::field('Fatura', Ui::input('invoiceid', $invoiceFilter, 'text', ['placeholder' => 'ID da fatura'], 'nfse-input--w-sm'))
            . ReportsPage::wideField('Buscar em request/response', Ui::input('q', $qFilter, 'text', ['placeholder' => 'Texto no request ou response'])),
            ReportsPage::url('logs', []),
            'Filtros dos logs',
            Ui::field('Tipo exato', Ui::select('tipo', $tipoSelect, $tipoFilter, [], 'nfse-input--w-md')),
            'Tipo exato',
            $tipoFilter !== ''
        );

        $latestValue = '-';
        $latestSub = '';
        if (is_array($latest) && $latest['id'] > 0) {
            $latestValue = $this->formatDate($latest['created_at'], 'd/m H:i');
            $latestSub = '#' . $latest['id'] . ($latest['invoiceid'] > 0 ? ' · fatura #' . $latest['invoiceid'] : '') . ' · ' . $latest['tipo'];
        }
        $totalPeriod = (int) $groupCounts[''];
        echo ReportsPage::kpis([['items' => [
            ['label' => $period['key'] === 'todas' ? 'Registros' : 'Registros no período', 'value' => $totalPeriod, 'sub' => 'todos os tipos'],
            ['label' => 'Registros de erro', 'value' => $errorCount, 'sub' => 'tipos com ERRO, ERROR, FALHA ou FAIL', 'tone' => $errorCount > 0 ? 'danger' : ''],
            ['label' => 'Último registro', 'value' => $latestValue, 'sub' => $latestSub],
        ]]]);

        $extractInvoiceId = static function (?string $json): ?int {
            $json = (string) $json;
            if ($json === '') {
                return null;
            }
            $data = json_decode($json, true);
            if (is_array($data) && isset($data['invoiceid']) && is_numeric($data['invoiceid'])) {
                return (int) $data['invoiceid'];
            }
            if (preg_match('/"invoiceid"\s*:\s*(\d+)/', $json, $m)) {
                return (int) $m[1];
            }
            return null;
        };
        $preview = static function (string $value, string $label): string {
            if ($value === '') {
                return '<span class="nfse-muted">-</span>';
            }

            return '<textarea class="nfse-code-preview" readonly rows="1" aria-label="' . Ui::h($label) . '">' . Ui::h($value) . '</textarea>';
        };

        $rowsHtml = '';
        foreach ($rows as $r) {
            $id = (int) ($r->id ?? 0);
            $tipo = (string) ($r->tipo ?? '');
            $created = (string) ($r->created_at ?? '');
            $req = (string) ($r->request ?? '');
            $resp = (string) ($r->response ?? '');
            $notaInvoiceId = (int) ($r->nota_invoiceid ?? 0);

            $invoiceId = $notaInvoiceId > 0 ? $notaInvoiceId : ($extractInvoiceId($req) ?? $extractInvoiceId($resp) ?? 0);

            $rowsHtml .= '<tr>'
                . '<td class="nfse-num">' . $id . '</td>'
                . '<td class="nfse-nowrap">' . Ui::h($created) . '</td>'
                . '<td class="nfse-break">' . (LogRepository::isErrorType($tipo) ? Ui::badge($tipo, 'erro') : '<span class="nfse-mono">' . Ui::h($tipo) . '</span>') . '</td>'
                . '<td>' . ReportView::invoiceLink($invoiceId) . '</td>'
                . '<td>' . $preview($req, 'Request do log ' . $id) . '</td>'
                . '<td>' . $preview($resp, 'Response do log ' . $id) . '</td>'
                . '<td>' . $this->postButton('logView', 'Abrir', ['id' => $id]) . '</td>'
                . '</tr>';
        }

        $baseParams = [
            'module' => 'OpenNfse',
            'action' => 'relatorios',
            'tab' => 'logs',
            'grupo' => $grupo,
            'invoiceid' => $invoiceFilter,
            'tipo' => $tipoFilter,
            'q' => $qFilter,
        ] + ReportsPage::periodParams($period);
        $firstItem = $total > 0 ? ($offset + 1) : 0;
        $lastItem = min($offset + count($rows), $total);
        echo ReportsPage::tableCard(
            $grupo !== '' ? 'Registros · ' . LogRepository::GROUPS[$grupo]['label'] : 'Registros',
            ReportsPage::count($total),
            '',
            $this->postButton('relatoriosExport', 'Exportar CSV', [
                'tab' => 'logs',
                'data_inicial' => $dataInicial,
                'data_final' => $dataFinal,
                'grupo' => $grupo,
                'invoiceid' => $invoiceFilter,
                'tipo' => $tipoFilter,
                'q' => $qFilter,
            ], 'nfse-btn'),
            [['ID', 'nfse-num'], 'Data', 'Tipo', 'Fatura', 'Request', 'Response', ''],
            $rowsHtml,
            ['Nenhum log encontrado para os critérios selecionados.'],
            ReportsPage::footer(Ui::rangeText($firstItem, $lastItem, $total, 'logs') . ' (50 por página)', '', Ui::pager($baseParams, $page, $totalPages)),
            'nfse-rel-logs'
        );
    }

    /** Grupo de tipo pedido na tela de Logs (chave de LogRepository::GROUPS) ou '' (todos). */
    public static function logsGrupo(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return isset(LogRepository::GROUPS[$value]) ? $value : '';
    }

    /**
     * Consulta da lista e do CSV de Logs, com os mesmos filtros.
     *
     * @return mixed query builder
     */
    private static function logsQuery(string $invoiceFilter, string $tipoFilter, string $grupo, string $dataInicial, string $dataFinal, string $qFilter)
    {
        // O download do ZIP do Fechamento fica na tabela, mas não é requisição à API.
        $q = Capsule::table('mod_opennfse_logs as l')
            ->leftJoin('mod_opennfse_notas as n', 'n.id', '=', 'l.nota_id')
            ->whereNotIn('l.tipo', LogRepository::NOT_API_TYPES);

        if ($invoiceFilter !== '' && ctype_digit($invoiceFilter)) {
            $invoiceId = (int) $invoiceFilter;
            $q->where(static function ($w) use ($invoiceId) {
                $w->where('n.invoiceid', $invoiceId)
                    ->orWhere('l.request', 'like', '%"invoiceid":' . $invoiceId . '%')
                    ->orWhere('l.request', 'like', '%"invoiceid": ' . $invoiceId . '%')
                    ->orWhere('l.response', 'like', '%"invoiceid":' . $invoiceId . '%')
                    ->orWhere('l.response', 'like', '%"invoiceid": ' . $invoiceId . '%');
            });
        }
        if ($tipoFilter !== '') {
            $q->where('l.tipo', $tipoFilter);
        }
        LogRepository::applyGroupFilter($q, $grupo);
        if ($dataInicial !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataInicial)) {
            $q->where('l.created_at', '>=', $dataInicial . ' 00:00:00');
        }
        if ($dataFinal !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataFinal)) {
            $q->where('l.created_at', '<=', $dataFinal . ' 23:59:59');
        }
        if ($qFilter !== '') {
            $q->where(static function ($w) use ($qFilter) {
                $w->where('l.request', 'like', '%' . $qFilter . '%')
                    ->orWhere('l.response', 'like', '%' . $qFilter . '%');
            });
        }

        return $q;
    }


    public function exportRelatoriosCsv(): void
    {
        $tab = trim((string) ($_REQUEST['tab'] ?? 'emitidas'));
        $allowed = ['emitidas' => true, 'falhas' => true, 'cancelamentos' => true, 'auditoria' => true, 'logs' => true, NfseNaoPagasReportController::TAB => true];
        if (!isset($allowed[$tab])) {
            $tab = 'emitidas';
        }

        $filename = 'nfse_' . $tab . '_' . date('Ymd_His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        fwrite($out, "\xEF\xBB\xBF");

        if ($tab === NfseNaoPagasReportController::TAB) {
            (new NfseNaoPagasReportController())->writeCsv($out);
            fclose($out);
            exit;
        }

        if ($tab === 'auditoria') {
            // Período da tela (datas ou periodo=todas); só mes, ou nada, continua sendo o mês (o atual sem mes).
            $dataInicial = trim((string) ($_REQUEST['data_inicial'] ?? ''));
            $dataFinal = trim((string) ($_REQUEST['data_final'] ?? ''));
            if ((string) ($_REQUEST['periodo'] ?? '') === 'todas') {
                $dataInicial = $dataFinal = '';
            } elseif ($dataInicial === '' && $dataFinal === '') {
                [, $dataInicial, $dataFinal] = $this->resolveAuditoriaMonthRange(trim((string) ($_REQUEST['mes'] ?? '')));
            }
            $rows = (new ReportRepository())->listAuditoriaInvoices([
                'data_inicial' => $dataInicial,
                'data_final' => $dataFinal,
                'gateways' => array_keys($this->getAuditoriaActiveGatewayMap()),
                'cliente' => mb_substr(trim((string) ($_REQUEST['cliente'] ?? '')), 0, 120, 'UTF-8'),
            ], 5000);
            $gatewayMap = $this->getAuditoriaActiveGatewayMap();

            fputcsv($out, ['invoice_id', 'cliente', 'data_pagamento', 'gateway', 'valor'], ';');
            foreach ($rows as $r) {
                $gatewayKey = strtolower(trim((string) ($r['paymentmethod'] ?? '')));
                fputcsv($out, [
                    (string) ($r['invoice_id'] ?? ''),
                    $this->resolveClientName($r),
                    (string) ($r['paid_at'] ?? ''),
                    (string) ($gatewayMap[$gatewayKey] ?? ($gatewayKey !== '' ? $gatewayKey : '')),
                    (string) ($r['invoice_total'] ?? ''),
                ], ';');
            }
            fclose($out);
            exit;
        }

        if ($tab === 'falhas') {
            $dataInicial = trim((string) ($_REQUEST['data_inicial'] ?? ''));
            $dataFinal = trim((string) ($_REQUEST['data_final'] ?? ''));
            $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));
            $rows = (new ReportRepository())->listFalhas([
                'data_inicial' => $dataInicial,
                'data_final' => $dataFinal,
                'cliente' => $cliente,
            ], 5000);
            // Visão da tela (Erro na API ou Rejeitadas): a mesma regra de ReportRepository::falhaTipo().
            $visao = self::falhasVisao($_REQUEST['visao'] ?? '');
            if ($visao !== '') {
                $rows = array_values(array_filter($rows, static fn (array $r): bool => ReportRepository::falhaTipo($r) === $visao));
            }

            fputcsv($out, ['data', 'cliente', 'invoiceid', 'erro'], ';');
            foreach ($rows as $r) {
                fputcsv($out, [
                    (string) ($r['data'] ?? ''),
                    $this->resolveClientName($r),
                    (string) ($r['invoiceid'] ?? ''),
                    (string) ($r['erro'] ?? ''),
                ], ';');
            }
            fclose($out);
            exit;
        }

        if ($tab === 'cancelamentos') {
            $dataInicial = trim((string) ($_REQUEST['data_inicial'] ?? ''));
            $dataFinal = trim((string) ($_REQUEST['data_final'] ?? ''));
            $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));
            $this->ensureFiscalHistoryReady();
            $rows = (new ReportRepository())->listCancelamentos([
                'data_inicial' => $dataInicial,
                'data_final' => $dataFinal,
                'cliente' => $cliente,
            ], 5000);

            fputcsv($out, ['emitida_em', 'cancelado_em', 'numero_nf', 'cliente', 'invoiceid', 'valor', 'status'], ';');
            foreach ($rows as $r) {
                fputcsv($out, [
                    (string) ($r['emitida_em'] ?? ''),
                    (string) ($r['cancelado_em'] ?? ''),
                    (string) ($r['numero_nf'] ?? ''),
                    $this->resolveClientName($r),
                    (string) ($r['invoiceid'] ?? ''),
                    (string) ($r['invoice_total'] ?? ''),
                    (string) ($r['status'] ?? ''),
                ], ';');
            }
            fclose($out);
            exit;
        }

        if ($tab === 'logs') {
            $q = self::logsQuery(
                trim((string) ($_REQUEST['invoiceid'] ?? '')),
                trim((string) ($_REQUEST['tipo'] ?? '')),
                self::logsGrupo($_REQUEST['grupo'] ?? ''),
                trim((string) ($_REQUEST['data_inicial'] ?? '')),
                trim((string) ($_REQUEST['data_final'] ?? '')),
                trim((string) ($_REQUEST['q'] ?? ''))
            );

            $rows = $q->select(['l.id', 'l.tipo', 'l.created_at', 'n.invoiceid as invoiceid', 'l.request', 'l.response'])
                ->orderBy('l.id', 'desc')
                ->limit(5000)
                ->get();

            fputcsv($out, ['id', 'created_at', 'tipo', 'invoiceid', 'request', 'response'], ';');
            foreach ($rows as $r) {
                fputcsv($out, [
                    (string) ($r->id ?? ''),
                    (string) ($r->created_at ?? ''),
                    (string) ($r->tipo ?? ''),
                    (string) ($r->invoiceid ?? ''),
                    (string) ($r->request ?? ''),
                    (string) ($r->response ?? ''),
                ], ';');
            }
            fclose($out);
            exit;
        }

        $dataInicial = trim((string) ($_REQUEST['data_inicial'] ?? ''));
        $dataFinal = trim((string) ($_REQUEST['data_final'] ?? ''));
        $status = trim((string) ($_REQUEST['status'] ?? 'EMITIDA'));
        $invoiceFilter = trim((string) ($_REQUEST['invoiceid'] ?? ''));
        $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));
        $rows = (new ReportRepository())->listNotas([
            'invoiceid' => $invoiceFilter,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => $status,
            'cliente' => $cliente,
        ], 5000);

        fputcsv($out, ['data', 'numero_nf', 'cliente', 'invoiceid', 'valor', 'status', 'chave_acesso'], ';');
        foreach ($rows as $r) {
            $dataRef = (string) ($r['reference_date'] ?? $r['emitida_em'] ?? $r['nfse_updated_at'] ?? '');
            fputcsv($out, [
                $dataRef,
                (string) ($r['numero_nf'] ?? ''),
                $this->resolveClientName($r),
                (string) ($r['invoiceid'] ?? ''),
                (string) ($r['invoice_total'] ?? ''),
                (string) ($r['status'] ?? ''),
                (string) ($r['chave_acesso'] ?? ''),
            ], ';');
        }
        fclose($out);
        exit;
    }


    public function exportRelatoriosZip(): void
    {
        $tab = trim((string) ($_REQUEST['tab'] ?? 'emitidas'));
        if (!in_array($tab, ['emitidas', 'cancelamentos'], true)) {
            $tab = 'emitidas';
        }

        if (!class_exists(\ZipArchive::class)) {
            throw new NfseModuleException('Extensão ZipArchive não disponível no PHP.');
        }

        $dataInicial = trim((string) ($_REQUEST['data_inicial'] ?? ''));
        $dataFinal = trim((string) ($_REQUEST['data_final'] ?? ''));
        $cliente = trim((string) ($_REQUEST['cliente'] ?? ''));
        $status = $tab === 'emitidas' ? trim((string) ($_REQUEST['status'] ?? 'EMITIDA')) : '';
        $invoiceFilter = trim((string) ($_REQUEST['invoiceid'] ?? ''));
        $zipLayout = trim((string) ($_REQUEST['zip_layout'] ?? ''));

        $filters = [
            'invoiceid' => $invoiceFilter,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => $status,
            'cliente' => $cliente,
        ];
        $useCompetenciaLayout = $zipLayout === 'competencia' && $tab === 'emitidas';
        $this->ensureFiscalHistoryReady();
        $repo = new ReportRepository();
        $documentService = new FiscalDocumentReportService();
        if ($useCompetenciaLayout) {
            // Por competência, um documento por chave de acesso, a partir do histórico fiscal.
            $notaRows = $repo->listNotas($filters, 5000);
            $documents = $documentService->buildCompetenciaZipDocuments(
                $repo->listHistoryDocuments($filters, 20000),
                $notaRows,
                explode(',', $status),
                $repo->listHistoryChaves(array_column($notaRows, 'chave_acesso'))
            );
        } else {
            $rows = $tab === 'cancelamentos'
                ? $repo->listCancelamentos($filters, 5000)
                : $repo->listNotas($filters, 5000);
            $documents = [];
            foreach ($rows as $row) {
                $documents[] = ['directory' => '', 'paths' => $this->extractZipXmlPathsFromRow($row), 'row' => $row];
            }
        }
        $storage = new StorageService();

        $tmpBase = tempnam(sys_get_temp_dir(), 'nfse_zip_');
        if ($tmpBase === false) {
            throw new NfseModuleException('Não foi possível preparar o arquivo ZIP.');
        }
        @unlink($tmpBase);
        $zipPath = $tmpBase . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new NfseModuleException('Não foi possível criar o arquivo ZIP.');
        }

        if ($useCompetenciaLayout) {
            foreach (FiscalDocumentReportService::competenciaZipDirectories() as $directory) {
                $zip->addEmptyDir($directory);
            }
        }

        $added = 0;
        foreach ($documents as $document) {
            $row = $document['row'];
            $directory = $document['directory'];
            foreach ($document['paths'] as $xmlPath) {
                try {
                    $absPath = $storage->resolveAbsolutePath($xmlPath);
                } catch (\Throwable $e) {
                    continue;
                }

                if (!is_file($absPath)) {
                    continue;
                }

                $entryName = $this->buildZipEntryName($zip, $row, $absPath, $directory);
                if ($zip->addFile($absPath, $entryName)) {
                    $added++;
                }
            }
        }

        $zip->close();

        if ($added <= 0 || !is_file($zipPath)) {
            @unlink($zipPath);
            throw new NfseModuleException('Nenhum XML foi encontrado para exportação em lote.');
        }

        if ($useCompetenciaLayout) {
            self::recordCompetenciaZipDownload($filters, $added, count($documents));
        }

        $filename = $useCompetenciaLayout
            ? $this->buildCompetenciaZipFilename($dataInicial)
            : 'nfse_xml_' . $tab . '_' . date('Ymd_His') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (string) filesize($zipPath));
        readfile($zipPath);
        @unlink($zipPath);
        exit;
    }

    /**
     * Registra o download do ZIP por competência que deu certo (Fechamento), só quando é o fechamento
     * completo: os parâmetros exatos de competenciaZipParams() de um mês inteiro, sem filtro de fatura ou
     * cliente. Grava a competência, o admin da sessão, os XMLs que entraram no ZIP e os documentos.
     * Uma falha no registro não impede o download.
     *
     * @param array<string, string> $filters invoiceid, data_inicial, data_final, status e cliente do pedido
     */
    public static function recordCompetenciaZipDownload(array $filters, int $xmls, int $documents, ?FechamentoZipRepository $repo = null): void
    {
        $start = (string) ($filters['data_inicial'] ?? '');
        if (preg_match('/^(\d{4}-\d{2})-01$/', $start, $m) !== 1 || !DashboardPeriod::isFullMonth($start, (string) ($filters['data_final'] ?? ''))) {
            return;
        }
        $expected = array_intersect_key(self::competenciaZipParams($start, (string) $filters['data_final']), array_flip(['invoiceid', 'data_inicial', 'data_final', 'status', 'cliente']));
        $given = [];
        foreach (array_keys($expected) as $key) {
            $given[$key] = (string) ($filters[$key] ?? '');
        }
        if ($given !== $expected) {
            return;
        }
        try {
            ($repo ?? new FechamentoZipRepository())->record($m[1], (int) ($_SESSION['adminid'] ?? 0), $xmls, $documents);
        } catch (\Throwable $e) {
            // O ZIP sai mesmo sem o registro.
        }
    }

    private function ensureFiscalHistoryReady(): void
    {
        Module::migrator()->up();
        (new FiscalHistoryRepository())->backfillCurrentStateIfNeeded();
    }

    private function resolveFiscalHistoryEventDate(array $row): string
    {
        $canceladoEm = trim((string) ($row['cancelado_em'] ?? ''));
        if ($canceladoEm !== '') {
            return $canceladoEm;
        }

        $emitidaEm = trim((string) ($row['emitida_em'] ?? ''));
        if ($emitidaEm !== '') {
            return $emitidaEm;
        }

        return (string) ($row['created_at'] ?? '');
    }

    private function buildApiAuditComparison(array $apiRows, array $localRows): array
    {
        $apiComparable = [];
        foreach ($apiRows as $row) {
            $type = strtoupper(trim((string) ($row['tipo_documento'] ?? '')));
            if (!in_array($type, ['EMISSAO', 'CANCELAMENTO'], true)) {
                continue;
            }

            $key = $this->buildApiAuditCompareKey(
                $type,
                (string) ($row['chave_acesso'] ?? ''),
                (string) ($row['numero_nf'] ?? ''),
                (string) ($row['referencia_em'] ?? '')
            );
            if ($key === '') {
                continue;
            }

            $row['_compare_key'] = $key;
            $apiComparable[$key] = $row;
        }

        $localComparable = [];
        foreach ($localRows as $row) {
            $type = strtoupper(trim((string) ($row['tipo_registro'] ?? '')));
            if (!in_array($type, ['EMISSAO', 'CANCELAMENTO'], true)) {
                continue;
            }

            $eventDate = $this->resolveFiscalHistoryEventDate($row);
            $key = $this->buildApiAuditCompareKey(
                $type,
                (string) ($row['chave_acesso'] ?? ''),
                (string) ($row['numero_nf'] ?? ''),
                $eventDate
            );
            if ($key === '') {
                continue;
            }

            $row['_compare_key'] = $key;
            $row['_event_date'] = $eventDate;
            $localComparable[$key] = $row;
        }

        $missingLocal = [];
        foreach ($apiComparable as $key => $row) {
            if (!isset($localComparable[$key])) {
                $missingLocal[] = $row;
            }
        }

        $missingApi = [];
        foreach ($localComparable as $key => $row) {
            if (!isset($apiComparable[$key])) {
                $missingApi[] = $row;
            }
        }

        usort($missingLocal, static function (array $a, array $b): int {
            return strcmp((string) ($b['referencia_em'] ?? ''), (string) ($a['referencia_em'] ?? ''));
        });
        usort($missingApi, static function (array $a, array $b): int {
            return strcmp((string) ($b['_event_date'] ?? ''), (string) ($a['_event_date'] ?? ''));
        });

        return [
            'matched_count' => count(array_intersect(array_keys($apiComparable), array_keys($localComparable))),
            'missing_local' => $missingLocal,
            'missing_api' => $missingApi,
        ];
    }

    private function buildApiAuditCompareKey(string $type, string $chaveAcesso, string $numeroNf, string $referenceDate): string
    {
        $type = strtoupper(trim($type));
        $chaveAcesso = trim($chaveAcesso);
        $numeroNf = trim($numeroNf);
        $date = trim($referenceDate) !== '' ? substr(trim($referenceDate), 0, 10) : '';

        if ($chaveAcesso !== '') {
            return $type . '|CH|' . $chaveAcesso;
        }
        if ($numeroNf !== '') {
            return $type . '|NF|' . $numeroNf . '|' . $date;
        }
        if ($date !== '') {
            return $type . '|DT|' . $date;
        }

        return '';
    }

    /** Leituras da pasta de XMLs feitas nesta requisição (buildXmlAuditData); os testes conferem que a aba DPS não lê. */
    public static int $xmlAuditDiskReads = 0;

    private function buildXmlAuditData(string $selectedMonth): array
    {
        self::$xmlAuditDiskReads++;
        $config = (new ConfigRepository())->get();
        $environment = trim((string) ($config['environment'] ?? ''));
        $serie = trim((string) ($config['serie_dps'] ?? ''));

        $storage = new StorageService();
        $filesystem = $storage->listXmlFilesByMonth($selectedMonth, $environment, $serie);
        $relativeDir = (string) ($filesystem['relative_dir'] ?? '');

        $physicalFiles = [];
        $cancelamentoFiles = [];
        foreach ((array) ($filesystem['files'] ?? []) as $file) {
            $relativePath = $this->normalizeAuditStoragePath((string) ($file['relative_path'] ?? ''));
            if ($relativePath === '') {
                continue;
            }

            $file['relative_path'] = $relativePath;
            if ($this->isCancelamentoXmlFilename((string) ($file['filename'] ?? ''))) {
                $cancelamentoFiles[$relativePath] = $file;
            } else {
                $physicalFiles[$relativePath] = $file;
            }
        }

        $dbRows = $this->listXmlAuditDatabaseRows($relativeDir);
        $historyRows = $this->listXmlAuditHistoryRows($relativeDir);
        $dbRowsByPath = [];
        $historyRowsByPath = [];
        $unexpectedStatusRows = [];
        $missingReferenceRows = [];
        $duplicateReferences = [];
        $statusCounts = [];

        foreach ($dbRows as $row) {
            $normalizedPath = $this->normalizeAuditStoragePath((string) ($row['xml_path'] ?? ''));
            if ($normalizedPath === '') {
                continue;
            }

            $row['xml_path_normalized'] = $normalizedPath;
            $status = strtoupper(trim((string) ($row['status'] ?? '')));
            $statusKey = $status !== '' ? $status : 'SEM_STATUS';
            $statusCounts[$statusKey] = (int) ($statusCounts[$statusKey] ?? 0) + 1;
            $dbRowsByPath[$normalizedPath][] = $row;

            if (!in_array($status, ['EMITIDA', 'CANCELADA'], true)) {
                $unexpectedStatusRows[] = $row;
            }
        }

        foreach ($historyRows as $row) {
            $normalizedPath = $this->normalizeAuditStoragePath((string) ($row['xml_path'] ?? ''));
            if ($normalizedPath === '') {
                continue;
            }

            $row['xml_path_normalized'] = $normalizedPath;
            $historyRowsByPath[$normalizedPath][] = $row;
        }

        $orphanFiles = [];
        foreach ($physicalFiles as $relativePath => $file) {
            if (!isset($dbRowsByPath[$relativePath]) && !isset($historyRowsByPath[$relativePath])) {
                $orphanFiles[] = $file;
            }
        }

        foreach ($dbRowsByPath as $relativePath => $rows) {
            if (!isset($physicalFiles[$relativePath])) {
                foreach ($rows as $row) {
                    $missingReferenceRows[] = $row;
                }
            }

            if (count($rows) > 1) {
                $duplicateReferences[] = [
                    'xml_path' => $relativePath,
                    'count' => count($rows),
                    'rows' => $rows,
                ];
            }
        }

        ksort($statusCounts, SORT_NATURAL | SORT_FLAG_CASE);

        usort($unexpectedStatusRows, static function (array $a, array $b): int {
            return strcmp((string) ($b['nfse_updated_at'] ?? $b['emitida_em'] ?? ''), (string) ($a['nfse_updated_at'] ?? $a['emitida_em'] ?? ''));
        });
        usort($missingReferenceRows, static function (array $a, array $b): int {
            return strcmp((string) ($b['nfse_updated_at'] ?? $b['emitida_em'] ?? ''), (string) ($a['nfse_updated_at'] ?? $a['emitida_em'] ?? ''));
        });
        usort($orphanFiles, static function (array $a, array $b): int {
            return strcmp((string) ($b['modified_at'] ?? ''), (string) ($a['modified_at'] ?? ''));
        });
        usort($duplicateReferences, static function (array $a, array $b): int {
            return strcmp((string) ($a['xml_path'] ?? ''), (string) ($b['xml_path'] ?? ''));
        });

        return [
            'relative_dir' => $relativeDir,
            'environment_label' => $environment !== '' ? $environment : 'padrao',
            'serie_label' => $serie !== '' ? $serie : 'sem-serie',
            'physical_count' => count($physicalFiles) + count($cancelamentoFiles),
            'emissao_file_count' => count($physicalFiles),
            'cancelamento_file_count' => count($cancelamentoFiles),
            'db_reference_count' => count($dbRowsByPath),
            'orphan_count' => count($orphanFiles),
            'missing_reference_count' => count($missingReferenceRows),
            'unexpected_status_count' => count($unexpectedStatusRows),
            'duplicate_reference_count' => count($duplicateReferences),
            'status_counts' => $statusCounts,
            'orphan_files' => $orphanFiles,
            'cancelamento_files' => array_values($cancelamentoFiles),
            'missing_reference_rows' => $missingReferenceRows,
            'unexpected_status_rows' => $unexpectedStatusRows,
            'duplicate_references' => $duplicateReferences,
        ];
    }

    private function listXmlAuditDatabaseRows(string $relativeDir): array
    {
        if ($relativeDir === '') {
            return [];
        }

        $rows = [];
        $query = Capsule::table('mod_opennfse_notas as n')
            ->join('tblclients as c', 'c.id', '=', 'n.userid')
            ->select([
                'n.invoiceid',
                'n.userid',
                'n.numero_nf',
                'n.status',
                'n.emitida_em',
                'n.cancelado_em',
                'n.xml_path',
                'n.updated_at as nfse_updated_at',
                'c.companyname',
                'c.firstname',
                'c.lastname',
            ])
            ->whereNotNull('n.xml_path')
            ->where('n.xml_path', '<>', '')
            ->where(static function ($where) use ($relativeDir) {
                $where->where('n.xml_path', 'like', $relativeDir . '/%')
                    ->orWhere('n.xml_path', 'like', 'attachments/' . $relativeDir . '/%');
            })
            ->orderByRaw('COALESCE(n.emitida_em, n.updated_at) DESC');

        foreach ($query->get() as $row) {
            $rows[] = (array) $row;
        }

        return $rows;
    }

    private function listXmlAuditHistoryRows(string $relativeDir): array
    {
        if ($relativeDir === '') {
            return [];
        }

        $rows = [];
        $query = Capsule::table('mod_opennfse_notas_history as h')
            ->select([
                'h.invoiceid',
                'h.userid',
                'h.numero_nf',
                'h.status_fiscal as status',
                'h.emitida_em',
                'h.cancelado_em',
                'h.xml_path',
                'h.updated_at as nfse_updated_at',
            ])
            ->where('h.tipo_registro', 'EMISSAO')
            ->whereNotNull('h.xml_path')
            ->where('h.xml_path', '<>', '')
            ->where(static function ($where) use ($relativeDir) {
                $where->where('h.xml_path', 'like', $relativeDir . '/%')
                    ->orWhere('h.xml_path', 'like', 'attachments/' . $relativeDir . '/%');
            })
            ->orderByRaw('COALESCE(h.emitida_em, h.updated_at) DESC');

        foreach ($query->get() as $row) {
            $rows[] = (array) $row;
        }

        return $rows;
    }

    private function buildOrphanXmlCancelContext(string $xmlPath): array
    {
        $normalizedPath = $this->normalizeAuditStoragePath($xmlPath);
        if ($normalizedPath === '') {
            throw new NfseModuleException('Caminho do XML órfão inválido.');
        }

        $storage = new StorageService();
        $absolutePath = $storage->resolveAbsolutePath($normalizedPath);
        $xml = @file_get_contents($absolutePath);
        if (!is_string($xml) || trim($xml) === '') {
            throw new NfseModuleException('Não foi possível ler o XML órfão.');
        }

        $chaveAcesso = trim((string) (\OpenNfse\Helpers\NfseXmlExtractor::resolveChaveAcesso($xml) ?? ''));
        $historyRepo = new FiscalHistoryRepository();
        $history = $historyRepo->findLatestEmissionByXmlPathOrChave($normalizedPath, $chaveAcesso !== '' ? $chaveAcesso : null) ?? [];
        $idDps = trim((string) (($history['id_dps'] ?? '') !== '' ? $history['id_dps'] : (\OpenNfse\Helpers\NfseXmlExtractor::extractIdDps($xml) ?? '')));
        if ($chaveAcesso === '' && $idDps !== '') {
            $chaveAcesso = trim((string) ((new NfseService())->consultarChaveAcessoPorIdDps($idDps) ?? ''));
        }
        if ($chaveAcesso === '') {
            throw new NfseModuleException('Chave de acesso não encontrada no XML órfão e a DPS ainda não retornou a chave.');
        }
        if (empty($history)) {
            $history = $historyRepo->findLatestEmissionByXmlPathOrChave($normalizedPath, $chaveAcesso) ?? [];
        }
        $invoiceId = (int) ($history['invoiceid'] ?? $this->extractInvoiceIdFromFilename(basename($absolutePath)));

        return [
            'filename' => basename($absolutePath),
            'xml_path' => $normalizedPath,
            'invoiceid' => $invoiceId,
            'numero_nf' => (string) (($history['numero_nf'] ?? '') !== '' ? $history['numero_nf'] : (\OpenNfse\Helpers\NfseXmlExtractor::extractNumeroNfse($xml) ?? '')),
            'id_dps' => $idDps,
            'chave_acesso' => $chaveAcesso,
            'emitida_em' => (string) (($history['emitida_em'] ?? '') !== '' ? $history['emitida_em'] : (\OpenNfse\Helpers\NfseXmlExtractor::extractEmitidaEm($xml) ?? '')),
        ];
    }

    private function extractInvoiceIdFromFilename(string $filename): int
    {
        $filename = trim($filename);
        if ($filename === '') {
            return 0;
        }

        if (preg_match('/^nfse_.+_(\d+)_[0-9]{6}\.xml$/i', $filename, $matches) === 1) {
            return (int) ($matches[1] ?? 0);
        }

        return 0;
    }

    private function normalizeAuditStoragePath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        if (strpos($path, 'attachments/') === 0) {
            $path = ltrim(substr($path, strlen('attachments/')), '/');
        }

        return $path;
    }

    private function isCancelamentoXmlFilename(string $filename): bool
    {
        return strpos(strtolower(trim($filename)), 'cancelamento_nfse_') === 0;
    }

    private function buildXmlAuditStatusSummary(array $statusCounts): string
    {
        if (empty($statusCounts)) {
            return '';
        }

        $parts = [];
        foreach ($statusCounts as $status => $count) {
            $parts[] = $status . ': ' . (int) $count;
        }

        return implode(' | ', $parts);
    }

    private function getXmlAuditDefaultMonth(): string
    {
        try {
            return (new \DateTimeImmutable('first day of last month'))->format('Y-m');
        } catch (\Throwable $e) {
            return date('Y-m');
        }
    }

    private function formatAuditBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1, ',', '.') . ' KB';
        }
        if ($bytes < 1073741824) {
            return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
        }

        return number_format($bytes / 1073741824, 1, ',', '.') . ' GB';
    }

    private function getAuditoriaActiveGatewayMap(): array
    {
        $gatewaySettingsRepo = new PaymentGatewaySettingsRepository();
        $map = [];

        foreach ((new WhmcsPaymentGatewayRepository())->listActive() as $gateway) {
            $key = strtolower(trim((string) ($gateway['gateway'] ?? '')));
            if ($key === '' || !$gatewaySettingsRepo->isEnabled($key)) {
                continue;
            }

            $name = trim((string) ($gateway['name'] ?? ''));
            $map[$key] = $name !== '' ? $name : $key;
        }

        if (!empty($map)) {
            asort($map, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $map;
    }

    private function resolveAuditoriaMonthRange(string $month): array
    {
        $month = trim($month);
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }

        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
        if (!$start instanceof \DateTimeImmutable) {
            $month = date('Y-m');
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
        }

        if (!$start instanceof \DateTimeImmutable) {
            return [date('Y-m'), date('Y-m-01'), date('Y-m-t')];
        }

        return [
            $start->format('Y-m'),
            $start->format('Y-m-d'),
            $start->modify('last day of this month')->format('Y-m-d'),
        ];
    }

    private function formatAuditoriaMonthLabel(string $month): string
    {
        $month = trim($month);
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            return $month !== '' ? $month : date('m/Y');
        }

        try {
            return (new \DateTimeImmutable($month . '-01'))->format('m/Y');
        } catch (\Throwable $e) {
            return $month;
        }
    }

    private function buildRecentCompetenciaZipPresets(): array
    {
        return self::recentCompetenciaPresets();
    }

    /**
     * Os 3 últimos meses fechados antes do mês de $today (padrão: hoje), do mais antigo ao mais recente:
     * label, data_inicial e data_final. Usado nos atalhos da aba Emitidas e no Fechamento contábil.
     *
     * @return array<int, array{label: string, data_inicial: string, data_final: string}>
     */
    public static function recentCompetenciaPresets(?string $today = null): array
    {
        $presets = [];
        $monthNames = [
            1 => 'Janeiro',
            2 => 'Fevereiro',
            3 => 'Marco',
            4 => 'Abril',
            5 => 'Maio',
            6 => 'Junho',
            7 => 'Julho',
            8 => 'Agosto',
            9 => 'Setembro',
            10 => 'Outubro',
            11 => 'Novembro',
            12 => 'Dezembro',
        ];

        try {
            $base = $today === null
                ? new \DateTimeImmutable('first day of this month')
                : (new \DateTimeImmutable($today))->modify('first day of this month');
            for ($offset = 3; $offset >= 1; $offset--) {
                $monthStart = $base->modify('-' . $offset . ' month');
                if (!$monthStart instanceof \DateTimeImmutable) {
                    continue;
                }

                $monthNumber = (int) $monthStart->format('n');
                $presets[] = [
                    'label' => $monthNames[$monthNumber] ?? $monthStart->format('m/Y'),
                    'data_inicial' => $monthStart->format('Y-m-01'),
                    'data_final' => $monthStart->modify('last day of this month')->format('Y-m-d'),
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $presets;
    }

    private function extractZipXmlPathsFromRow(array $row): array
    {
        $paths = [];
        foreach (['xml_path', 'cancel_xml_path'] as $field) {
            $path = trim((string) ($row[$field] ?? ''));
            if ($path === '') {
                continue;
            }

            $paths[$path] = $path;
        }

        return array_values($paths);
    }

    private function buildZipEntryName(\ZipArchive $zip, array $row, string $absPath, string $directory = ''): string
    {
        $directory = trim($directory, '/');
        $filename = basename($absPath);
        $entryName = $directory !== '' ? ($directory . '/' . $filename) : $filename;
        if ($zip->locateName($entryName) === false) {
            return $entryName;
        }

        $filenameWithInvoice = 'invoice_' . (int) ($row['invoiceid'] ?? 0) . '_' . $filename;
        $entryName = $directory !== '' ? ($directory . '/' . $filenameWithInvoice) : $filenameWithInvoice;
        if ($zip->locateName($entryName) === false) {
            return $entryName;
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $baseName = pathinfo($filename, PATHINFO_FILENAME);
        $invoiceId = (int) ($row['invoiceid'] ?? 0);
        for ($index = 2; $index <= 999; $index++) {
            $candidate = $baseName . '_invoice_' . $invoiceId . '_' . $index;
            if ($extension !== '') {
                $candidate .= '.' . $extension;
            }
            $entryName = $directory !== '' ? ($directory . '/' . $candidate) : $candidate;
            if ($zip->locateName($entryName) === false) {
                return $entryName;
            }
        }

        return $directory !== '' ? ($directory . '/' . $filenameWithInvoice) : $filenameWithInvoice;
    }

    private function buildCompetenciaZipFilename(string $dataInicial): string
    {
        return self::competenciaZipFilename($dataInicial);
    }

    /** Nome do ZIP por competência (nfse_xml_MMAAAA.zip), o mesmo do download. */
    public static function competenciaZipFilename(string $dataInicial): string
    {
        return 'nfse_xml_' . self::extractCompetenciaMonthToken($dataInicial) . '.zip';
    }

    /**
     * Parâmetros do POST relatoriosExportZip por competência: os mesmos dos atalhos da aba Emitidas e do
     * card Fechamento contábil do resumo.
     *
     * @return array<string, string>
     */
    public static function competenciaZipParams(string $dataInicial, string $dataFinal, string $invoiceFilter = ''): array
    {
        return [
            'tab' => 'emitidas',
            'invoiceid' => $invoiceFilter,
            'data_inicial' => $dataInicial,
            'data_final' => $dataFinal,
            'status' => 'EMITIDA,CANCELADA',
            'cliente' => '',
            'zip_layout' => 'competencia',
        ];
    }

    private static function extractCompetenciaMonthToken(string $dataInicial): string
    {
        $dataInicial = trim($dataInicial);
        if (preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $dataInicial, $matches)) {
            return $matches[2] . $matches[1];
        }

        try {
            return (new \DateTimeImmutable($dataInicial))->format('mY');
        } catch (\Throwable $e) {
            return date('mY');
        }
    }


    public function showLogView(): void
    {
        $id = (int) ($_REQUEST['id'] ?? 0);
        if ($id <= 0) {
            Module::ui()->renderError('Log inválido.');
            return;
        }

        $row = Capsule::table('mod_opennfse_logs as l')
            ->leftJoin('mod_opennfse_notas as n', 'n.id', '=', 'l.nota_id')
            ->select([
                'l.id',
                'l.tipo',
                'l.created_at',
                'l.request',
                'l.response',
                'n.invoiceid as invoiceid',
            ])
            ->where('l.id', $id)
            ->first();

        if (!$row) {
            Module::ui()->renderError('Log não encontrado.');
            return;
        }

        Module::ui()->renderHeader('OpenNfse');
        $this->renderTabs('relatorios', 'Detalhe do log');

        $invoiceId = (int) ($row->invoiceid ?? 0);
        $back = 'addonmodules.php?module=OpenNfse&action=relatorios&tab=logs';
        echo '<div class="nfse-ui nfse-page">';
        echo Ui::sectionHeader('Log #' . (int) ($row->id ?? $id), (string) ($row->tipo ?? ''), Ui::button('Voltar', ['ghost'], ['href' => $back]), 'nfse-log-titulo');
        echo ReportView::infoCard('', [
            ['Tipo', (string) ($row->tipo ?? '')],
            ['Data', (string) ($row->created_at ?? '')],
            ['Fatura', $invoiceId > 0 ? ReportView::invoiceLink($invoiceId) : '-', $invoiceId > 0],
        ]);
        echo '<section class="nfse-card nfse-card--pad" aria-labelledby="nfse-log-titulo"><div class="nfse-split2">';
        echo '<div class="nfse-split2__item"><label class="nfse-split2__title" for="nfse-log-request">Request</label>';
        echo '<textarea id="nfse-log-request" class="nfse-code" readonly>' . Ui::h((string) ($row->request ?? '')) . '</textarea></div>';
        echo '<div class="nfse-split2__item"><label class="nfse-split2__title" for="nfse-log-response">Response</label>';
        echo '<textarea id="nfse-log-response" class="nfse-code" readonly>' . Ui::h((string) ($row->response ?? '')) . '</textarea></div>';
        echo '</div></section>';
        echo '</div>';

        Module::ui()->renderFooter();
    }


    public function showLogs(): void
    {
        $invoiceId = (int) ($_REQUEST['invoiceid'] ?? 0);
        if ($invoiceId <= 0) {
            Module::ui()->renderError('Informe invoiceid.');
            return;
        }

        $nota = (new NotaRepository())->findByInvoiceId($invoiceId);
        if (!$nota) {
            Module::ui()->renderError('Nota não encontrada para esta fatura.');
            return;
        }

        $notaId = (int) ($nota['id'] ?? 0);
        $rows = Capsule::table('mod_opennfse_logs')
            ->where('nota_id', $notaId)
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get();

        Module::ui()->renderHeader('OpenNfse');
        $this->renderTabs('relatorios', 'Logs da nota');

        $back = 'invoices.php?action=edit&id=' . $invoiceId;
        echo '<div class="nfse-ui nfse-page">';
        echo Ui::sectionHeader('Fatura #' . $invoiceId, 'Até 100 registros mais recentes da nota desta fatura.', Ui::button('Voltar para a fatura', ['ghost'], ['href' => $back]));
        if (count($rows) === 0) {
            echo Ui::callout('info', 'Nenhum log registrado para esta nota.');
        }

        foreach ($rows as $r) {
            $tipo = (string) ($r->tipo ?? '');
            $created = (string) ($r->created_at ?? '');
            $req = (string) ($r->request ?? '');
            $resp = (string) ($r->response ?? '');

            echo '<section class="nfse-card">';
            echo '<div class="nfse-card__head"><h3 class="nfse-card__title">' . Ui::h($tipo) . '</h3><span class="nfse-card__summary">' . Ui::h($created) . '</span></div>';
            echo '<div class="nfse-card__body nfse-split2">';
            if ($req !== '') {
                echo '<div class="nfse-split2__item"><div class="nfse-split2__title">Request</div><pre class="nfse-code">' . Ui::h($req) . '</pre></div>';
            }
            if ($resp !== '') {
                echo '<div class="nfse-split2__item"><div class="nfse-split2__title">Response</div><pre class="nfse-code">' . Ui::h($resp) . '</pre></div>';
            }
            echo '</div>';
            echo '</section>';
        }
        echo '</div>';

        Module::ui()->renderFooter();
    }

}
