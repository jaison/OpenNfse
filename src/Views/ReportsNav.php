<?php

declare(strict_types=1);

namespace OpenNfse\Views;

use OpenNfse\Controllers\ReportsController;

/**
 * Submenu dentro de uma aba de Relatórios: "← Resumo" e os 6 relatórios na ordem dos cards do resumo.
 * Item que agrupa mais de uma aba ganha uma segunda linha para alternar entre as abas originais.
 * Todos os links passam por ReportsController::subnavUrl() (só tab e filtros de período).
 * Não acessa o banco: as contagens chegam prontas.
 */
final class ReportsNav
{
    /**
     * Itens do submenu, na ordem dos cards. tabs: aba original => rótulo na segunda linha; a primeira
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

    /**
     * @param array<string, mixed> $query normalmente $_GET (só os filtros de período seguem nos links)
     * @param array<string, array{text: string, tone?: string}> $pills contagem por item (chave de GROUPS)
     */
    public static function render(string $activeTab, array $query, array $pills = []): string
    {
        $activeGroup = self::groupOf($activeTab);

        $html = '<nav class="nfse-card nfse-relnav" aria-label="Relatórios">';
        $html .= '<div class="nfse-relnav__main">';
        $html .= '<a class="nfse-relnav__back" href="' . Ui::h(ReportsController::subnavUrl('resumo', $query)) . '">'
            . '<span aria-hidden="true">←</span> Resumo</a>';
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
                $html .= Ui::badge((string) $pill['text'], (string) ($pill['tone'] ?? ''));
            }
            $html .= '</a>';
        }
        $html .= '</div>';

        if ($activeGroup !== '' && count(self::GROUPS[$activeGroup]['tabs']) > 1) {
            $html .= '<div class="nfse-relnav__sub" role="group" aria-label="' . Ui::h(self::GROUPS[$activeGroup]['label']) . '">';
            foreach (self::GROUPS[$activeGroup]['tabs'] as $tab => $label) {
                $html .= '<a class="nfse-relnav__subitem" href="' . Ui::h(ReportsController::subnavUrl($tab, $query)) . '"'
                    . ($tab === $activeTab ? ' aria-current="page"' : '') . '>' . Ui::h($label) . '</a>';
            }
            $html .= '</div>';
        }

        return $html . '</nav>';
    }
}
