<?php

declare(strict_types=1);

namespace OpenNfse\Repositories;

use OpenNfse\Services\AdminMenuSource;
use OpenNfse\Services\UpdateCheckService;
use WHMCS\Database\Capsule;

/**
 * Leituras do item "OpenNfse" do menu principal do admin: configuração, acesso do admin ao addon,
 * total de falhas, itens da fila fora do fluxo normal e o último resultado da checagem de versão.
 */
final class AdminMenuRepository implements AdminMenuSource
{
    public function config(): array
    {
        return (new ConfigRepository())->get();
    }

    public function adminRoleId(int $adminId): ?int
    {
        if ($adminId <= 0) {
            return null;
        }
        $row = Capsule::table('tbladmins')->where('id', $adminId)->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;

        return isset($row['roleid']) ? (int) $row['roleid'] : null;
    }

    public function addonAccessRoleIds(): array
    {
        $row = Capsule::table('tbladdonmodules')
            ->where('module', 'OpenNfse')
            ->where('setting', 'access')
            ->first();

        return self::parseRoleIds($row !== null ? (string) (((array) $row)['value'] ?? '') : '');
    }

    public function falhasCount(): int
    {
        return (new ReportRepository())->countFalhas();
    }

    public function attentionCounts(int $now): array
    {
        return (new QueueRepository())->attentionCounts($now);
    }

    public function updateStatus(array $config): array
    {
        return (new UpdateCheckService())->getStatus($config);
    }

    /**
     * "1,3" (como o WHMCS grava o acesso do addon) em [1, 3]; ignora o que não for ID positivo.
     *
     * @return list<int>
     */
    public static function parseRoleIds(string $value): array
    {
        $ids = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        return array_values(array_unique($ids));
    }
}
