<?php

declare(strict_types=1);

namespace OpenNfse\Views;

use OpenNfse\Controllers\ReportsController;
use OpenNfse\Views\Dashboard\DashboardPeriod;

/**
 * Fechamento de Relatórios: chip no submenu ("Fechamento nov/26 · baixado|pendente", com o atalho de
 * download) e o painel logo abaixo, com os números da competência (ReportsSummaryService::fechamentoCard)
 * e o mesmo POST relatoriosExportZip por competência da aba Emitidas.
 *
 * O chip é o <summary> de um <details>: sem JS, abre e fecha pelo navegador, com o estado inicial vindo
 * do servidor (pendente abre no Resumo; nas outras páginas e depois do download fica fechado). O JS
 * inline só lembra a escolha (localStorage por admin e competência), mostra o "Recolher" e, no clique de
 * baixar, recolhe o painel e marca o chip como baixado. Não acessa o banco.
 */
final class ReportsFechamento
{
    public const RULE = 'Competência = mês da data de emissão da nota. Só XML, sem PDF.';

    private const ICONS = [
        'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"></path>',
        'info' => '<circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8v.5"></path>',
        'chevron' => '<path d="M6 9l6 6 6-6"></path>',
        'up' => '<path d="M6 15l6-6 6 6"></path>',
    ];

    /** Estado inicial do painel: aberto só com o ZIP pendente e no Resumo. */
    public static function openByDefault(bool $downloaded, bool $isResumo): bool
    {
        return !$downloaded && $isResumo;
    }

    /**
     * Chip (summary) e painel, num <details>. O formulário escondido do atalho de download vem antes.
     *
     * @param array<string, mixed> $card ReportsSummaryService::fechamentoCard()
     * @param array{at: string, admin_id: int, admin: string, documentos: int}|null $download FechamentoZipRepository::latest()
     */
    public static function render(array $card, ?array $download, string $token, int $adminId, bool $isResumo): string
    {
        $month = (string) $card['month'];
        $downloaded = $download !== null;
        $open = self::openByDefault($downloaded, $isResumo);
        $total = (int) $card['total'];
        $canceladas = (int) $card['canceladas'];
        $estrangeiras = (int) ($card['estrangeiras'] ?? 0);
        $params = ReportsController::competenciaZipParams((string) $card['start'], (string) $card['end']);
        $monthName = self::monthName($month);
        $resume = self::int($total) . ($total === 1 ? ' nota' : ' notas') . ' · ' . self::money((float) $card['valor_emitidas']);

        // Atalho do chip: o mesmo POST do botão do painel, num formulário fora do <summary>.
        $html = '<form id="nfse-fech-dl" class="nfse-fechchip__form" method="post" action="addonmodules.php" data-fech-download hidden>'
            . Ui::hidden(['module' => 'OpenNfse', 'action' => 'relatoriosExportZip'])
            . ($token !== '' ? Ui::hidden(['token' => $token]) : '')
            . Ui::hidden($params)
            . '</form>';

        $html .= '<details id="nfse-fech" class="nfse-fech2 ' . ($downloaded ? 'is-done' : 'is-pending') . '"'
            . ' data-key="' . Ui::h('opennfse.fechamento.' . $adminId . '.' . $month) . '"' . ($open ? ' open' : '') . '>';
        $tip = ($downloaded ? self::downloadedText($download, false) : 'ZIP de ' . self::competenciaLabel($month) . ' ainda não baixado') . ' · ' . $resume;
        $html .= '<summary class="nfse-fechchip" title="' . Ui::h($tip) . '">'
            . '<span class="nfse-fechchip__dot" aria-hidden="true"></span>'
            . '<span class="nfse-fechchip__label">Fechamento ' . Ui::h(self::shortMonth($month)) . '</span>'
            . '<span class="nfse-fechchip__state" data-fech-state>' . ($downloaded ? 'baixado' : 'pendente') . '</span>'
            . self::icon('chevron', 'nfse-fechchip__chev')
            . '<span class="nfse-fechchip__sep" aria-hidden="true"></span>'
            . '<button type="submit" form="nfse-fech-dl" class="nfse-fechchip__dl" aria-label="' . Ui::h('Baixar ZIP de ' . self::competenciaLabel($month)) . '" title="' . Ui::h('Baixar ZIP de ' . self::competenciaLabel($month)) . '">'
            . self::icon('download') . '</button>'
            . '</summary>';

        $html .= '<section class="nfse-card nfse-fechpanel" aria-labelledby="nfse-fech-title">';
        $html .= '<div class="nfse-fechpanel__head"><div class="nfse-fechpanel__text">';
        $html .= '<h3 class="nfse-fechpanel__title" id="nfse-fech-title">Fechamento de ' . Ui::h(mb_strtolower(self::competenciaLabel($month), 'UTF-8'))
            . ' <span class="nfse-fechpanel__info" title="' . Ui::h(self::RULE) . '">' . self::icon('info') . '<span class="nfse-sr-only">' . Ui::h(self::RULE) . '</span></span></h3>';
        $html .= '<div class="nfse-fechpanel__sub">' . ($downloaded
            ? Ui::h(self::downloadedText($download, true))
            : '<span class="nfse-dot nfse-dot--warn" aria-hidden="true"></span>ZIP ainda não baixado') . '</div>';
        $html .= '</div><div class="nfse-fechpanel__actions">';
        $html .= self::zipForm($params, 'Baixar ZIP de ' . $monthName, $token, $downloaded ? 'nfse-btn' : 'nfse-btn nfse-btn--primary', true, 'XMLs ' . ($total === 1 ? 'da nota' : 'das ' . self::int($total) . ' notas')
            . ' e ' . ($canceladas === 1 ? 'do cancelamento' : 'dos ' . self::int($canceladas) . ' cancelamentos') . ', em pastas: ' . ReportsController::competenciaZipFilename((string) $card['start']));
        $html .= '<button type="button" class="nfse-btn nfse-btn--ghost nfse-fechpanel__close" data-fech-close hidden>' . self::icon('up') . 'Recolher</button>';
        $html .= '</div></div>';

        $html .= '<div class="nfse-fechpanel__kpis">';
        $html .= self::kpi('Emitidas', self::int($total), self::int($total - $canceladas) . ($total - $canceladas === 1 ? ' válida' : ' válidas') . ($estrangeiras > 0 ? ' · ' . self::int($estrangeiras) . ' para estrangeiros' : ''));
        $html .= self::kpi('Valor emitido', self::money((float) $card['valor_emitidas']));
        $html .= self::kpi('Canceladas', self::int($canceladas));
        $html .= self::kpi('Valor cancelado', self::money((float) $card['valor_canceladas']));
        $html .= '</div>';
        if ($total === 0) {
            $html .= '<div class="nfse-fechpanel__empty">Nenhuma nota emitida em ' . Ui::h($monthName) . '. O ZIP sai sem XMLs.</div>';
        }

        $outros = (array) ($card['outros'] ?? []);
        if ($outros !== []) {
            $html .= '<div class="nfse-fechpanel__foot"><span>Meses anteriores</span>';
            foreach ($outros as $outro) {
                $html .= self::zipForm(
                    ReportsController::competenciaZipParams((string) $outro['start'], (string) $outro['end']),
                    self::competenciaLabel((string) $outro['month']),
                    $token,
                    'nfse-fechpanel__link',
                    false
                );
            }
            $html .= '</div>';
        }
        $html .= '</section></details>';

        return $html . self::script();
    }

    /** "Baixado em 03/12 às 09:14 por Ana Souza" (ou "Baixado em 03/12 por Ana Souza", curto). */
    public static function downloadedText(array $download, bool $withTime): string
    {
        $ts = strtotime((string) ($download['at'] ?? ''));
        $when = $ts !== false ? ' em ' . date('d/m', $ts) . ($withTime ? ' às ' . date('H:i', $ts) : '') : '';
        $admin = trim((string) ($download['admin'] ?? ''));

        return 'Baixado' . $when . ($admin !== '' ? ' por ' . $admin : '');
    }

    /** "nov/26" */
    public static function shortMonth(string $month): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1) {
            return $month;
        }

        return mb_strtolower(mb_substr(DashboardPeriod::monthName((int) $m[2]), 0, 3, 'UTF-8'), 'UTF-8') . '/' . substr($m[1], 2);
    }

    /** "Novembro/2026" */
    public static function competenciaLabel(string $month): string
    {
        return preg_match('/^(\d{4})-(\d{2})$/', $month, $m) === 1
            ? DashboardPeriod::monthName((int) $m[2]) . '/' . $m[1]
            : $month;
    }

    private static function monthName(string $month): string
    {
        return preg_match('/^\d{4}-(\d{2})$/', $month, $m) === 1
            ? mb_strtolower(DashboardPeriod::monthName((int) $m[1]), 'UTF-8')
            : $month;
    }

    /** @param array<string, string> $params */
    private static function zipForm(array $params, string $label, string $token, string $class, bool $marked, string $title = ''): string
    {
        $form = ReportView::postButton('relatoriosExportZip', $label, $params, $token, $class);
        $open = '<button type="submit" class="' . Ui::h($class) . '">';
        $form = str_replace($open, '<button type="submit" class="' . Ui::h($class) . '"' . ($title !== '' ? ' title="' . Ui::h($title) . '"' : '') . '>' . self::icon('download'), $form);
        if ($marked) {
            $form = str_replace('<form class="nfse-inline-form"', '<form class="nfse-inline-form" data-fech-download', $form);
        }

        return $form;
    }

    private static function kpi(string $label, string $value, string $sub = ''): string
    {
        return '<div class="nfse-fechpanel__kpi"><span class="nfse-fechpanel__kpilabel">' . Ui::h($label) . '</span>'
            . '<span class="nfse-fechpanel__kpivalue nfse-num">' . Ui::h($value) . '</span>'
            . ($sub !== '' ? '<span class="nfse-fechpanel__kpisub">' . Ui::h($sub) . '</span>' : '') . '</div>';
    }

    /** Lembra a escolha de abrir/fechar, mostra "Recolher" e, ao baixar, recolhe e marca o chip. */
    private static function script(): string
    {
        // Guarda só a escolha que difere do padrão do servidor (o <details> dispara "toggle" ao carregar
        // aberto, e isso não é escolha). Ao baixar, esquece a escolha: o painel volta ao padrão (fechado).
        return '<script>(function(){var d=document.getElementById("nfse-fech");if(!d){return;}'
            . 'var k=d.getAttribute("data-key"),def=d.open,ls=null;try{ls=window.localStorage;}catch(e){}'
            . 'var s=ls?ls.getItem(k):null;if(s==="1"){d.open=true;}else if(s==="0"){d.open=false;}'
            . 'd.addEventListener("toggle",function(){if(!ls){return;}try{if(d.open===def){ls.removeItem(k);}else{ls.setItem(k,d.open?"1":"0");}}catch(e){}});'
            . 'var c=d.querySelector("[data-fech-close]");if(c){c.hidden=false;c.addEventListener("click",function(){d.open=false;});}'
            . 'var f=document.querySelectorAll("[data-fech-download]");for(var i=0;i<f.length;i++){f[i].addEventListener("submit",function(){'
            . 'def=false;d.open=false;try{if(ls){ls.removeItem(k);}}catch(e){}d.className=d.className.replace("is-pending","is-done");'
            . 'var t=d.querySelector("[data-fech-state]");if(t){t.textContent="baixado";}});}'
            . '})();</script>';
    }

    private static function icon(string $name, string $class = 'nfse-fechicon'): string
    {
        return '<svg class="' . $class . '" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . (self::ICONS[$name] ?? '') . '</svg>';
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
