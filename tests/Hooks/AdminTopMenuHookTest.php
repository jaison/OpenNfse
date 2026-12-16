<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Hooks;

use OpenNfse\Hooks\AdminTopMenuHook;
use OpenNfse\Services\AdminMenuService;
use OpenNfse\Tests\Services\FakeAdminMenuSource;
use OpenNfse\Views\AdminTopNav;
use PHPUnit\Framework\TestCase;

/**
 * Saída dos hooks do item OpenNfse no menu do admin: nada sem opção, acesso ou admin, e tudo escapado.
 * Dados fictícios.
 */
final class AdminTopMenuHookTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private static function hook(FakeAdminMenuSource $source, bool $paused = false): AdminTopMenuHook
    {
        return new AdminTopMenuHook(new AdminMenuService($source), static fn (): bool => $paused);
    }

    public function testOutputsStyleAndScriptForAdminWithAccess(): void
    {
        $hook = self::hook(new FakeAdminMenuSource());
        $session = ['adminid' => 7];

        $head = $hook->head([], $session, [], self::NOW);
        $footer = $hook->footer([], $session, [], self::NOW);

        $this->assertStringContainsString('#Menu-OpenNfse', $head);
        $this->assertStringContainsString('"id":"Menu-OpenNfse"', $footer);
        $this->assertStringContainsString('document.getElementById("Menu-Addons")', $footer);
        $this->assertStringContainsString('"state":"danger"', $footer);
        $this->assertStringContainsString('"badge":"2"', $footer);
        $this->assertStringContainsString('2 falhas aguardando ação', $footer);
        $this->assertStringContainsString('action=relatorios\u0026tab=falhas', $footer);
    }

    public function testItemDeFalhasFicaLegivelNoHoverENoFoco(): void
    {
        $style = AdminTopNav::style();

        // Fora do hover, vermelho; no hover e no foco (mouse ou teclado), branco. Só o item de estado do OpenNfse.
        $this->assertStringContainsString('li[data-opennfse-state="danger"] .opennfse-topnav-estado{color:var(--opennfse-nav-danger)!important;font-weight:600}', $style);
        $this->assertStringContainsString(
            'li[data-opennfse-state="danger"] .opennfse-topnav-estado:hover,'
            . 'li[data-opennfse-state="danger"] .opennfse-topnav-estado:focus,'
            . 'li[data-opennfse-state="danger"] .opennfse-topnav-estado:focus-visible,'
            . 'li[data-opennfse-state="danger"] li:hover>.opennfse-topnav-estado,'
            . 'li[data-opennfse-state="danger"] li:focus-within>.opennfse-topnav-estado{color:var(--opennfse-nav-on)!important}',
            $style
        );
        $this->assertStringContainsString('--opennfse-nav-on:#FFFFFF', $style);
        preg_match_all('/([^{}]+)\{[^}]*\}/', $style, $rules);
        foreach ($rules[1] as $selector) {
            foreach (explode(',', $selector) as $part) {
                if (str_contains($part, ':hover') || str_contains($part, ':focus')) {
                    $this->assertStringContainsString('.opennfse-topnav-estado', $part, 'Hover/foco só no item de estado do OpenNfse.');
                    $this->assertStringStartsWith('li[data-opennfse-state="danger"] ', trim($part));
                }
            }
        }
    }

    public function testSettingOffOutputsNothing(): void
    {
        $source = new FakeAdminMenuSource();
        $source->config = ['admin_top_menu' => '0'];
        $hook = self::hook($source);
        $session = ['adminid' => 7];

        $this->assertSame('', $hook->head([], $session, [], self::NOW));
        $this->assertSame('', $hook->footer([], $session, [], self::NOW));
    }

    public function testAdminWithoutAccessOutputsNothing(): void
    {
        $source = new FakeAdminMenuSource();
        $source->access = [9];
        $hook = self::hook($source);
        $session = ['adminid' => 7];

        $this->assertSame('', $hook->head([], $session, [], self::NOW));
        $this->assertSame('', $hook->footer([], $session, [], self::NOW));
    }

    public function testNoAdminSessionOrPausedOutputsNothing(): void
    {
        $session = [];
        $this->assertSame('', self::hook(new FakeAdminMenuSource())->footer([], $session, [], self::NOW));

        $session = ['adminid' => 7];
        $this->assertSame('', self::hook(new FakeAdminMenuSource(), true)->footer([], $session, [], self::NOW));
    }

    public function testComputedOncePerRequest(): void
    {
        $source = new FakeAdminMenuSource();
        $hook = self::hook($source);
        $session = ['adminid' => 7];
        $query = ['module' => 'OpenNfse'];
        $vars = ['filename' => 'addonmodules'];

        $hook->head($vars, $session, $query, self::NOW);
        $hook->footer($vars, $session, $query, self::NOW);

        $this->assertSame(1, $source->countCalls, 'mesmo nas telas do addon (sem cache), uma vez por requisição');
    }

    public function testAddonPageDetection(): void
    {
        $this->assertTrue(AdminTopMenuHook::isAddonPage(['filename' => 'addonmodules'], ['module' => 'OpenNfse']));
        $this->assertTrue(AdminTopMenuHook::isAddonPage(['filename' => '/admin/addonmodules.php'], ['module' => 'OpenNfse']));
        $this->assertFalse(AdminTopMenuHook::isAddonPage(['filename' => 'addonmodules'], ['module' => 'outro']));
        $this->assertFalse(AdminTopMenuHook::isAddonPage(['filename' => 'invoices'], ['module' => 'OpenNfse']));
    }

    public function testScriptEscapesLabelsAndLinks(): void
    {
        $script = AdminTopNav::script([
            'state' => 'warn',
            'count' => 1,
            'label' => '</script><img src=x onerror=alert(1)> & "aspas" \'simples\'',
            'href' => 'addonmodules.php?module=OpenNfse&action=fila',
            'update' => ['version' => '1.0.16', 'label' => 'Nova versão disponível: 1.0.16</script>', 'href' => 'addonmodules.php?a=1&b=2'],
        ]);

        $inner = substr($script, strlen('<script>'), -strlen('</script>'));
        $this->assertStringNotContainsString('</script', $inner);
        $this->assertStringNotContainsString('<img', $inner);
        $this->assertStringContainsString('\u003C/script\u003E\u003Cimg', $inner);
        $this->assertStringContainsString('\u0026 \u0022aspas\u0022 \u0027simples\u0027', $inner);
        $this->assertStringContainsString('a=1\u0026b=2', $inner);
        $this->assertStringContainsString('textContent', $inner);
    }

    public function testScriptConfigNormalizesStateAndBadge(): void
    {
        $cfg = AdminTopNav::config(['state' => 'x"y', 'count' => 5, 'label' => 'Tudo em dia', 'href' => 'h']);
        $this->assertSame('ok', $cfg['state']);
        $this->assertSame('', $cfg['badge']);
        $this->assertCount(4, $cfg['items']);
        $this->assertNull($cfg['update']);

        $cfg = AdminTopNav::config(['state' => 'danger', 'count' => 1500, 'label' => 'x', 'href' => 'h']);
        $this->assertSame('999+', $cfg['badge']);
    }

    public function testUpdateAddsDropdownItemAndLabel(): void
    {
        $cfg = AdminTopNav::config([
            'state' => 'ok',
            'count' => 0,
            'label' => 'Tudo em dia',
            'href' => 'h',
            'update' => ['version' => '1.0.16', 'label' => 'Nova versão disponível: 1.0.16', 'href' => 'u'],
        ]);

        $this->assertSame('Tudo em dia · Nova versão disponível: 1.0.16', $cfg['label']);
        $this->assertSame(['id' => 'Menu-OpenNfse-atualizacoes', 'href' => 'u', 'label' => 'Atualizar para 1.0.16', 'title' => 'Nova versão disponível: 1.0.16'], $cfg['items'][4]);
        $this->assertSame(['label' => 'Nova versão disponível: 1.0.16', 'href' => 'u'], $cfg['update']);
    }

    public function testDropdownItemsUseAddonPages(): void
    {
        $cfg = AdminTopNav::config(['state' => 'ok', 'count' => 0, 'label' => '', 'href' => 'h']);
        $this->assertSame(
            ['Dashboard', 'Fila', 'Relatórios', 'Configurações'],
            array_column($cfg['items'], 'label')
        );
        $this->assertSame('addonmodules.php?module=OpenNfse&action=config', $cfg['items'][3]['href']);
    }
}
