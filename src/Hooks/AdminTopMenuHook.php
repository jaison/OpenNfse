<?php

declare(strict_types=1);

namespace OpenNfse\Hooks;

use OpenNfse\Repositories\AdminMenuRepository;
use OpenNfse\Services\AdminMenuService;
use OpenNfse\Updater\MaintenanceMode;
use OpenNfse\Views\AdminTopNav;

/**
 * Item "OpenNfse" no menu principal do admin: estilo no AdminAreaHeadOutput e script no
 * AdminAreaFooterOutput. Os dois usam a mesma decisão, calculada uma vez por requisição
 * (AdminMenuService, com cache de 60 s na sessão). Qualquer erro devolve string vazia.
 */
final class AdminTopMenuHook
{
    private static ?self $instance = null;

    private bool $resolved = false;

    /** @var array<string, mixed>|null */
    private ?array $menu = null;

    public function __construct(private AdminMenuService $service, private ?\Closure $isPaused = null)
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(
            new AdminMenuService(new AdminMenuRepository()),
            static fn (): bool => MaintenanceMode::isPaused()
        );
    }

    /**
     * @param array<string, mixed> $vars parâmetros do hook
     * @param array<string, mixed> $session $_SESSION, por referência (cache)
     * @param array<string, mixed> $query $_GET
     */
    public function head(array $vars, array &$session, array $query, ?int $now = null): string
    {
        try {
            return $this->menu($vars, $session, $query, $now ?? time()) !== null ? AdminTopNav::style() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function footer(array $vars, array &$session, array $query, ?int $now = null): string
    {
        try {
            $menu = $this->menu($vars, $session, $query, $now ?? time());

            return $menu !== null ? AdminTopNav::script($menu) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Telas do próprio addon (addonmodules.php?module=OpenNfse): o estado é recalculado, sem cache.
     *
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $query
     */
    public static function isAddonPage(array $vars, array $query): bool
    {
        $filename = isset($vars['filename']) && is_string($vars['filename'])
            ? $vars['filename']
            : (string) ($_SERVER['SCRIPT_NAME'] ?? '');

        return basename(trim($filename), '.php') === 'addonmodules' && (string) ($query['module'] ?? '') === 'OpenNfse';
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null
     */
    private function menu(array $vars, array &$session, array $query, int $now): ?array
    {
        if ($this->resolved) {
            return $this->menu;
        }
        $this->resolved = true;

        // Durante a atualização as tabelas do addon podem estar mudando: nada no menu.
        if ($this->isPaused !== null && ($this->isPaused)()) {
            return $this->menu = null;
        }

        $adminId = (int) ($session['adminid'] ?? 0);

        return $this->menu = $this->service->resolve($adminId, $session, self::isAddonPage($vars, $query), $now);
    }
}
