<?php

declare(strict_types=1);

namespace OpenNfse\Views;

use OpenNfse\Controllers\ReportsController;

/**
 * Submenu de Relatórios, num card branco como a barra do addon: "Resumo" primeiro (ativo no resumo) e os
 * 6 relatórios na ordem dos cards. Item que agrupa mais de uma aba fica marcado em todas elas; a troca
 * entre as abas originais é feita pelas abas internas da página (ReportsPage::groupTabs).
 * Contagens em cinza; cor só na exceção: ponto e número vermelhos (danger) ou ponto âmbar (warn).
 * À direita, o chip do Fechamento (ReportsFechamento), que chega pronto em $fechamentoHtml.
 * Todos os links passam por ReportsController::subnavUrl() (só tab e filtros de período).
 * Não acessa o banco: as contagens chegam prontas.
 */
final class ReportsNav
{
    /**
     * Itens do submenu, na ordem dos cards. tabs: aba original => rótulo da aba interna; a primeira
     * é a que o item abre.
     */
    public const GROUPS = [
        'falhas' => ['label' => 'Falhas de emissão', 'tabs' => ['falhas' => 'Falhas de emissão']],
        'fatura_nfse' => ['label' => 'Fatura × NFS-e', 'tabs' => ['auditoria' => 'Pagas sem NFS-e', 'nfse_nao_pagas' => 'NFS-e de fatura não paga']],
        'notas' => ['label' => 'Notas do período', 'tabs' => ['emitidas' => 'Emitidas', 'cancelamentos' => 'Cancelamentos']],
        'historico' => ['label' => 'Histórico fiscal', 'tabs' => ['historico_fiscal' => 'Histórico fiscal']],
        'integridade' => ['label' => 'Integridade', 'tabs' => ['auditoria_api_dps' => 'DPS × API', 'xml_auditoria' => 'Pasta de XMLs']],
        'logs' => ['label' => 'Logs da API', 'tabs' => ['logs' => 'Logs da API']],
    ];

    /** Item do submenu que contém a aba, ou '' (ex.: resumo). */
    public static function groupOf(string $tab): string
    {
        foreach (self::GROUPS as $key => $group) {
            if (isset($group['tabs'][$tab])) {
                return $key;
            }
        }

        return '';
    }

    private const RESUMO_ICON = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M3 9h18M9 9v11"></path></svg>';

    /**
     * @param array<string, mixed> $query normalmente $_GET (só os filtros de período seguem nos links)
     * @param array<string, array{text: string, tone?: string}> $pills contagem por item (chave de GROUPS)
     * @param string $fechamentoHtml chip e painel do Fechamento (ReportsFechamento::render), ou ''
     */
    public static function render(string $activeTab, array $query, array $pills = [], string $fechamentoHtml = ''): string
    {
        $activeGroup = self::groupOf($activeTab);
        $isResumo = $activeGroup === '';

        $html = '<div class="nfse-relbar' . ($fechamentoHtml !== '' ? ' nfse-relbar--fech' : '') . '">';
        $html .= '<nav class="nfse-card nfse-relnav" aria-label="Relatórios">';
        $html .= '<div class="nfse-relnav__main">';
        $html .= '<a class="nfse-relnav__item nfse-relnav__item--resumo" href="' . Ui::h(ReportsController::subnavUrl('resumo', $query)) . '"'
            . ($isResumo ? ' aria-current="page"' : '') . '>' . self::RESUMO_ICON . '<span class="nfse-relnav__label">Resumo</span></a>';
        $html .= '<span class="nfse-relnav__sep" aria-hidden="true"></span>';
        foreach (self::GROUPS as $key => $group) {
            $tabs = array_keys($group['tabs']);
            $current = $key === $activeGroup;
            // Item com uma aba só é a própria página; o que agrupa abas aponta para o grupo atual.
            $ariaCurrent = $current ? (count($tabs) > 1 ? ' aria-current="true"' : ' aria-current="page"') : '';
            $html .= '<a class="nfse-relnav__item" href="' . Ui::h(ReportsController::subnavUrl($tabs[0], $query)) . '"' . $ariaCurrent . '>';
            $html .= '<span class="nfse-relnav__label">' . Ui::h($group['label']) . '</span>';
            $pill = $pills[$key] ?? null;
            if (is_array($pill) && (string) ($pill['text'] ?? '') !== '') {
                $tone = (string) ($pill['tone'] ?? '');
                $html .= self::count((string) $pill['text'], $tone);
            }
            $html .= '</a>';
        }
        $html .= '</div>';

        return $html . '</nav>' . $fechamentoHtml . '</div>';
    }

    /** Contagem do item: cinza; danger com ponto e número vermelhos; warn com ponto âmbar. */
    private static function count(string $text, string $tone): string
    {
        $dot = in_array($tone, ['danger', 'warn'], true) ? '<span class="nfse-dot nfse-dot--' . $tone . '" aria-hidden="true"></span>' : '';

        return '<span class="nfse-relnav__count' . ($tone === 'danger' ? ' nfse-relnav__count--danger' : '') . '">' . $dot . Ui::h($text) . '</span>';
    }
}
