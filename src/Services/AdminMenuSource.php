<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Dados lidos pelo item "OpenNfse" do menu principal do admin (AdminMenuService).
 * Implementação real: Repositories\AdminMenuRepository. Nada aqui consulta a SEFIN ou a rede.
 */
interface AdminMenuSource
{
    /** Linha de mod_opennfse_config (vazia sem configuração). */
    public function config(): array;

    /** tbladmins.roleid do admin, ou null se o admin não existir. */
    public function adminRoleId(int $adminId): ?int;

    /**
     * Papéis com acesso ao addon (tbladdonmodules, module=OpenNfse, setting=access).
     *
     * @return list<int>
     */
    public function addonAccessRoleIds(): array;

    /** Total do relatório Falhas (uma falha por fatura). */
    public function falhasCount(): int;

    /**
     * @return array{retry: int, lookup: int, slow: int, stuck: int}
     */
    public function attentionCounts(int $now): array;

    /**
     * Último resultado salvo da checagem de atualização (UpdateCheckService::getStatus), sem rede.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function updateStatus(array $config): array;
}
