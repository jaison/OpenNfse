<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Services\AdminMenuSource;

/** Fonte em memória do item OpenNfse no menu do admin (AdminMenuService). */
final class FakeAdminMenuSource implements AdminMenuSource
{
    /** @var array<string, mixed> */
    public array $config = [];
    public ?int $roleId = 1;
    /** @var list<int> */
    public array $access = [1, 2];
    public int $falhas = 2;
    /** @var array<string, int> */
    public array $attention = ['retry' => 1, 'lookup' => 0, 'slow' => 0, 'stuck' => 0];
    /** @var array<string, mixed> */
    public array $update = [];
    public bool $fail = false;
    public bool $updateFail = false;
    public int $countCalls = 0;

    public function config(): array
    {
        return $this->config;
    }

    public function adminRoleId(int $adminId): ?int
    {
        return $this->roleId;
    }

    public function addonAccessRoleIds(): array
    {
        return $this->access;
    }

    public function falhasCount(): int
    {
        $this->countCalls++;
        if ($this->fail) {
            throw new \RuntimeException('falha simulada');
        }

        return $this->falhas;
    }

    public function attentionCounts(int $now): array
    {
        return $this->attention + ['retry' => 0, 'lookup' => 0, 'slow' => 0, 'stuck' => 0];
    }

    public function updateStatus(array $config): array
    {
        if ($this->updateFail) {
            throw new \RuntimeException('falha simulada');
        }

        return $this->update;
    }
}
