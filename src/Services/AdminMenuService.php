<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Decide se o item "OpenNfse" aparece no menu principal do admin e com qual estado.
 *
 * Roda em toda página do admin, então:
 * - a decisão (configuração, acesso e estado) fica na sessão do admin por CACHE_TTL_SECONDS. A sessão
 *   não grava nada no banco nem em arquivo do addon e já é por admin; o custo é cada admin calcular a
 *   sua cópia uma vez por minuto (algumas consultas COUNT pelos índices de status);
 * - nas telas do próprio addon ($fresh) o cálculo é refeito, para refletir na hora o que o admin acabou
 *   de fazer (resolver uma falha, desligar a opção);
 * - qualquer erro esconde o item (null) e também fica no cache, para não repetir a falha em cada página.
 */
final class AdminMenuService
{
    public const CACHE_TTL_SECONDS = 60;

    public const SESSION_KEY = 'opennfse_admin_menu';

    /** Coluna de mod_opennfse_config da opção "Mostrar o OpenNfse no menu principal do admin". */
    public const CONFIG_KEY = 'admin_top_menu';

    public function __construct(private AdminMenuSource $source)
    {
    }

    /** Ligado por padrão: sem a coluna (migration ainda não aplicada) ou sem configuração, mostra. */
    public static function isEnabled(array $config): bool
    {
        return trim((string) ($config[self::CONFIG_KEY] ?? '1')) !== '0';
    }

    /**
     * O admin vê o item só se o papel dele está no acesso do addon (Configuração > Módulos Addon).
     *
     * @param list<int> $allowedRoleIds
     */
    public static function hasAccess(?int $roleId, array $allowedRoleIds): bool
    {
        return $roleId !== null && $roleId > 0 && in_array($roleId, $allowedRoleIds, true);
    }

    /**
     * Estado do item para o admin, ou null para não mostrar nada.
     *
     * @param array<string, mixed> $cache a sessão do admin ($_SESSION), por referência
     * @return array{state: string, count: int, label: string, href: string, update: array{version: string, label: string, href: string}|null}|null
     */
    public function resolve(int $adminId, array &$cache, bool $fresh, int $now): ?array
    {
        if ($adminId <= 0) {
            return null;
        }

        $entry = $cache[self::SESSION_KEY] ?? null;
        if (!$fresh && self::isCacheValid($entry, $adminId, $now)) {
            return is_array($entry['menu']) ? $entry['menu'] : null;
        }

        try {
            $menu = $this->compute($adminId, $now);
        } catch (\Throwable $e) {
            $menu = null;
        }

        $cache[self::SESSION_KEY] = ['admin' => $adminId, 'at' => $now, 'menu' => $menu];

        return $menu;
    }

    /** Entrada da sessão do mesmo admin, gravada há menos de CACHE_TTL_SECONDS (e não no futuro). */
    private static function isCacheValid(mixed $entry, int $adminId, int $now): bool
    {
        if (!is_array($entry) || !array_key_exists('menu', $entry) || !isset($entry['at'])) {
            return false;
        }
        $at = (int) $entry['at'];

        return (int) ($entry['admin'] ?? 0) === $adminId && $at <= $now && $now - $at < self::CACHE_TTL_SECONDS;
    }

    /**
     * @return array{state: string, count: int, label: string, href: string, update: array{version: string, label: string, href: string}|null}|null
     */
    private function compute(int $adminId, int $now): ?array
    {
        $config = $this->source->config();
        if (!self::isEnabled($config)) {
            return null;
        }
        if (!self::hasAccess($this->source->adminRoleId($adminId), $this->source->addonAccessRoleIds())) {
            return null;
        }

        $falhas = $this->source->falhasCount();
        $attention = $this->source->attentionCounts($now);

        // O aviso de versão é um extra: se falhar, o menu continua com o estado da fila.
        try {
            $update = AdminMenuStatus::updateNotice($this->source->updateStatus($config));
        } catch (\Throwable $e) {
            $update = null;
        }

        return AdminMenuStatus::compute($falhas, $attention, $update);
    }
}
