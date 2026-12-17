<?php

declare(strict_types=1);

namespace OpenNfse\Views;

/**
 * Item "OpenNfse" no menu principal do admin do WHMCS, ao lado de Addons.
 *
 * O WHMCS não tem API para item novo no topo do admin: um script curto, no rodapé da página, copia a
 * estrutura do item Addons (#Menu-Addons: classes e atributos do li, do link e do submenu) e insere o
 * nosso logo depois dele. Sem #Menu-Addons, ou com o item já inserido, não faz nada. O item
 * "Addons > OpenNfse" do WHMCS continua como está.
 *
 * O estilo só mexe no próprio item (#Menu-OpenNfse e o li[data-opennfse-nav]). O estado também vai em
 * texto (title e aria-label), não só na cor.
 */
final class AdminTopNav
{
    public const ID = 'Menu-OpenNfse';

    private const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private const STATES = ['ok', 'warn', 'danger'];

    /** Estilo do item, no head. */
    public static function style(): string
    {
        return '<style id="opennfse-topnav-style">'
            . 'li[data-opennfse-nav]{--opennfse-nav-ok:#2E9E5B;--opennfse-nav-warn:#F2B544;--opennfse-nav-warn-fg:#3D2600;'
            . '--opennfse-nav-danger:#C8302B;--opennfse-nav-on:#FFFFFF;--opennfse-nav-update:#1F6FB2}'
            // O blend limita a largura dos itens do menu (110px) e corta o texto; o item precisa de espaço
            // para o ponto, o contador e a seta de atualização.
            . 'li[data-opennfse-nav]{max-width:none!important}'
            . '#Menu-OpenNfse .opennfse-topnav-dot{display:inline-block;width:9px;height:9px;margin:0 0 0 2px;border-radius:50%;'
            . 'vertical-align:middle;background:var(--opennfse-nav-ok);box-shadow:0 0 0 2px rgba(255,255,255,.55)}'
            . 'li[data-opennfse-state="warn"]>#Menu-OpenNfse .opennfse-topnav-dot{background:var(--opennfse-nav-warn)}'
            . 'li[data-opennfse-state="danger"]>#Menu-OpenNfse .opennfse-topnav-dot{background:var(--opennfse-nav-danger)}'
            . '#Menu-OpenNfse .opennfse-topnav-badge{display:inline-block;min-width:18px;height:18px;margin:0 2px 0 4px;padding:0 5px;'
            . 'border-radius:9px;font-size:11px;font-weight:700;line-height:18px;text-align:center;vertical-align:middle;'
            . 'background:var(--opennfse-nav-warn);color:var(--opennfse-nav-warn-fg)}'
            . 'li[data-opennfse-state="danger"]>#Menu-OpenNfse .opennfse-topnav-badge{background:var(--opennfse-nav-danger);color:var(--opennfse-nav-on)}'
            // Com pendência, o contador colorido já indica o estado; o ponto aparece só quando está tudo em dia.
            . 'li[data-opennfse-state="warn"]>#Menu-OpenNfse .opennfse-topnav-dot,'
            . 'li[data-opennfse-state="danger"]>#Menu-OpenNfse .opennfse-topnav-dot{display:none}'
            . 'li[data-opennfse-state="danger"] .opennfse-topnav-estado{color:var(--opennfse-nav-danger)!important;font-weight:600}'
            // No hover/foco o tema (blend) pinta o fundo de azul escuro: o "Ver N falhas" fica branco para ser legível.
            . 'li[data-opennfse-state="danger"] .opennfse-topnav-estado:hover,'
            . 'li[data-opennfse-state="danger"] .opennfse-topnav-estado:focus,'
            . 'li[data-opennfse-state="danger"] .opennfse-topnav-estado:focus-visible,'
            . 'li[data-opennfse-state="danger"] li:hover>.opennfse-topnav-estado,'
            . 'li[data-opennfse-state="danger"] li:focus-within>.opennfse-topnav-estado{color:var(--opennfse-nav-on)!important}'
            . 'li[data-opennfse-state="warn"] .opennfse-topnav-estado{font-weight:600}'
            . '#Menu-OpenNfse .opennfse-topnav-update{display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;'
            . 'margin:0 2px;border-radius:50%;vertical-align:middle;background:var(--opennfse-nav-update);color:var(--opennfse-nav-on);cursor:pointer}'
            . '#Menu-OpenNfse .opennfse-topnav-update svg{display:block}'
            . '#Menu-OpenNfse [hidden]{display:none}'
            . '</style>';
    }

    /**
     * Script do rodapé que insere o item. $menu vem de AdminMenuService::resolve().
     *
     * @param array{state: string, count: int, label: string, href: string, update?: array{version: string, label: string, href: string}|null} $menu
     */
    public static function script(array $menu): string
    {
        $json = json_encode(self::config($menu), self::JSON_FLAGS);
        if (!is_string($json)) {
            return '';
        }

        return '<script>(function () {try {var cfg = ' . $json . ';' . self::JS . '} catch (e) {}})();</script>';
    }

    /**
     * Dados do script: textos e links já prontos. O script só usa textContent e setAttribute.
     *
     * @param array<string, mixed> $menu
     * @return array<string, mixed>
     */
    public static function config(array $menu): array
    {
        $state = (string) ($menu['state'] ?? 'ok');
        if (!in_array($state, self::STATES, true)) {
            $state = 'ok';
        }
        $count = max(0, (int) ($menu['count'] ?? 0));
        $label = trim((string) ($menu['label'] ?? ''));

        $items = [];
        foreach (AdminNav::TABS as $key => $tab) {
            $items[] = ['id' => self::ID . '-' . $key, 'href' => $tab['url'], 'label' => $tab['label']];
        }

        $statusLabel = $label;
        $update = null;
        if (isset($menu['update']) && is_array($menu['update'])) {
            $update = [
                'label' => (string) ($menu['update']['label'] ?? ''),
                'href' => (string) ($menu['update']['href'] ?? ''),
            ];
            // O submenu do tema tem largura fixa (~200px): texto curto aqui; o completo fica no title.
            $versao = (string) ($menu['update']['version'] ?? '');
            $items[] = [
                'id' => self::ID . '-atualizacoes',
                'href' => $update['href'],
                'label' => $versao !== '' ? 'Atualizar para ' . $versao : $update['label'],
                'title' => $update['label'],
            ];
            $label .= ($label !== '' ? ' · ' : '') . $update['label'];
        }

        return [
            'id' => self::ID,
            'title' => 'OpenNfse',
            'state' => $state,
            'badge' => $state === 'ok' || $count === 0 ? '' : ($count > 999 ? '999+' : (string) $count),
            'label' => $label,
            'statusLabel' => $statusLabel,
            'statusShort' => $state === 'danger'
                ? 'Ver ' . $count . ($count === 1 ? ' falha' : ' falhas')
                : ($count === 1 ? 'Ver 1 pendência' : 'Ver ' . $count . ' pendências'),
            'href' => (string) ($menu['href'] ?? AdminNav::TABS['dashboard']['url']),
            'items' => $items,
            'update' => $update,
        ];
    }

    /**
     * Corpo do script (ES5). Copia li, link e submenu do Addons com cloneNode(false), para herdar as
     * classes e os atributos que o tema usa no dropdown; o ícone do Addons dá lugar ao ponto, e o que
     * vem depois do texto (a seta) é copiado. O link do topo leva à tela do estado (falhas, fila ou
     * Dashboard) pela primeira linha do submenu e pelo contador; o clique no item abre o submenu, como nos
     * outros itens do tema. O ícone de versão leva às atualizações.
     */
    private const JS = <<<'JS'
if (document.getElementById(cfg.id)) { return; }
var addons = document.getElementById("Menu-Addons");
var li = addons && addons.parentNode;
if (!li || li.tagName !== "LI" || !li.parentNode) { return; }
var list = li.parentNode;
var strip = function (el) { el.removeAttribute("id"); el.className = (el.className || "").replace(/(^|\s)active(\s|$)/g, " ").replace(/^\s+|\s+$/g, ""); if (!el.className) { el.removeAttribute("class"); } };
var item = li.cloneNode(false); strip(item);
item.setAttribute("data-opennfse-nav", ""); item.setAttribute("data-opennfse-state", cfg.state);
var a = addons.cloneNode(false); strip(a);
a.id = cfg.id;
a.setAttribute("title", cfg.label); a.setAttribute("aria-label", cfg.title + ": " + cfg.label);
a.appendChild(document.createTextNode(cfg.title + " "));
var dot = document.createElement("span"); dot.className = "opennfse-topnav-dot"; dot.setAttribute("aria-hidden", "true"); a.appendChild(dot);
var badge = document.createElement("span"); badge.className = "opennfse-topnav-badge"; badge.setAttribute("aria-hidden", "true");
badge.textContent = cfg.badge; if (!cfg.badge) { badge.hidden = true; } a.appendChild(badge);
if (cfg.badge) { badge.style.cursor = "pointer"; badge.addEventListener("click", function (ev) { ev.preventDefault(); ev.stopPropagation(); window.location.href = cfg.href; }); }
if (cfg.update) {
  var up = document.createElement("span"); up.className = "opennfse-topnav-update"; up.setAttribute("title", cfg.update.label); up.setAttribute("aria-hidden", "true");
  up.innerHTML = '<svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"></path></svg>';
  up.addEventListener("click", function (ev) { ev.preventDefault(); ev.stopPropagation(); window.location.href = cfg.update.href; });
  a.appendChild(up);
}
var seenText = false;
for (var n = addons.firstChild; n; n = n.nextSibling) {
  if (n.nodeType === 3 && /\S/.test(n.nodeValue)) { seenText = true; } else if (n.nodeType === 1 && seenText) { a.appendChild(n.cloneNode(true)); }
}
item.appendChild(a);
var origUl = null;
for (var c = li.firstElementChild; c; c = c.nextElementSibling) { if (c.tagName === "UL") { origUl = c; break; } }
var ul = origUl ? origUl.cloneNode(false) : document.createElement("ul"); ul.removeAttribute("id");
var sampleLi = origUl ? origUl.querySelector("li") : null;
if (cfg.state !== "ok") {
  var st = sampleLi ? sampleLi.cloneNode(false) : document.createElement("li"); strip(st);
  var sx = document.createElement("a"); sx.id = cfg.id + "-estado"; sx.className = "opennfse-topnav-estado"; sx.setAttribute("href", cfg.href); sx.textContent = cfg.statusShort; sx.setAttribute("title", cfg.statusLabel);
  st.appendChild(sx); ul.appendChild(st);
}
for (var k = 0; k < cfg.items.length; k++) {
  var it = cfg.items[k];
  var sl = sampleLi ? sampleLi.cloneNode(false) : document.createElement("li"); strip(sl);
  var x = document.createElement("a"); x.id = it.id; x.setAttribute("href", it.href); x.textContent = it.label; if (it.title) { x.setAttribute("title", it.title); }
  sl.appendChild(x); ul.appendChild(sl);
}
item.appendChild(ul);
list.insertBefore(item, li.nextSibling);
JS;
}
