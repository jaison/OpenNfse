<?php

declare(strict_types=1);

namespace OpenNfse\Repositories;

use OpenNfse\Services\AdminMenuStatus;
use OpenNfse\Services\ClosedInvoiceQueuePolicy;
use WHMCS\Database\Capsule;

final class QueueRepository
{
    /** Status em aberto mostrados na Dashboard. ERROR é o erro não resolvido; o resolvido vira RESOLVIDO. */
    public const OPEN_STATUSES = ['PENDING', 'RUNNING', 'WAIT_STATUS', 'ERROR'];

    public function findById(int $id): ?array
    {
        $row = Capsule::table('mod_opennfse_queue')->where('id', $id)->first();
        return $row ? (array) $row : null;
    }

    /** Se a fatura tem algum item na fila, em qualquer status. */
    public function hasAnyItem(int $invoiceId): bool
    {
        if ($invoiceId <= 0) {
            return false;
        }

        return Capsule::table('mod_opennfse_queue')->where('invoiceid', $invoiceId)->first() !== null;
    }

    public function hasActive(int $invoiceId): bool
    {
        $row = Capsule::table('mod_opennfse_queue')
            ->where('invoiceid', $invoiceId)
            ->whereIn('status', ['PENDING', 'RUNNING', 'WAIT_STATUS'])
            ->first();

        return $row !== null;
    }

    /**
     * Status do item ativo da fatura (PENDING, RUNNING ou WAIT_STATUS), ou null se não houver.
     */
    public function activeStatus(int $invoiceId): ?string
    {
        $row = $this->activeItem($invoiceId);

        return $row !== null ? (string) $row['status'] : null;
    }

    /**
     * Item ativo da fatura (PENDING, RUNNING ou WAIT_STATUS), ou null se não houver.
     */
    public function activeItem(int $invoiceId): ?array
    {
        $row = Capsule::table('mod_opennfse_queue')
            ->where('invoiceid', $invoiceId)
            ->whereIn('status', ['PENDING', 'RUNNING', 'WAIT_STATUS'])
            ->orderBy('id', 'desc')
            ->first();

        if ($row === null) {
            return null;
        }

        $row = (array) $row;
        $status = (string) ($row['status'] ?? '');

        return in_array($status, ['PENDING', 'RUNNING', 'WAIT_STATUS'], true) ? $row : null;
    }

    /**
     * Estado atual da fila para o card "Fila agora" da Dashboard, numa consulta só:
     * contagem por status em aberto e o created_at do PENDING mais antigo.
     *
     * @return array{counts: array{PENDING: int, RUNNING: int, WAIT_STATUS: int, ERROR: int}, oldest_pending: string}
     */
    public function currentSnapshot(): array
    {
        $rows = Capsule::table('mod_opennfse_queue')
            ->select([
                'status',
                Capsule::raw('COUNT(*) as total'),
                Capsule::raw('MIN(created_at) as oldest'),
            ])
            ->whereIn('status', self::OPEN_STATUSES)
            ->groupBy('status')
            ->get();

        return self::snapshotFromRows($rows);
    }

    /**
     * @param iterable<int, object|array<string, mixed>> $rows linhas com status, total e oldest
     * @return array{counts: array{PENDING: int, RUNNING: int, WAIT_STATUS: int, ERROR: int}, oldest_pending: string}
     */
    public static function snapshotFromRows(iterable $rows): array
    {
        $counts = array_fill_keys(self::OPEN_STATUSES, 0);
        $oldestPending = '';
        foreach ($rows as $row) {
            $row = (array) $row;
            $status = (string) ($row['status'] ?? '');
            if (!array_key_exists($status, $counts)) {
                continue;
            }
            $counts[$status] += (int) ($row['total'] ?? 0);
            if ($status === 'PENDING') {
                $oldestPending = trim((string) ($row['oldest'] ?? ''));
            }
        }

        return ['counts' => $counts, 'oldest_pending' => $oldestPending];
    }

    /**
     * Itens fora do fluxo normal para o status do menu do admin (regras em AdminMenuStatus::attentionSql),
     * numa consulta só, restrita aos status em aberto pelo índice de status.
     *
     * @return array{retry: int, lookup: int, slow: int, stuck: int}
     */
    public function attentionCounts(int $now): array
    {
        $row = Capsule::table('mod_opennfse_queue')
            ->selectRaw(AdminMenuStatus::attentionSql(), AdminMenuStatus::attentionBindings($now))
            ->whereIn('status', AdminMenuStatus::ATTENTION_STATUSES)
            ->first();

        return AdminMenuStatus::attentionFromRow($row !== null ? (array) $row : []);
    }

    public function hasPendingOrRunning(int $invoiceId): bool
    {
        $row = Capsule::table('mod_opennfse_queue')
            ->where('invoiceid', $invoiceId)
            ->whereIn('status', ['PENDING', 'RUNNING'])
            ->first();

        return $row !== null;
    }

    public function hasInFlightSequentialJob(): bool
    {
        $row = Capsule::table('mod_opennfse_queue')
            ->whereIn('status', ['RUNNING', 'WAIT_STATUS'])
            ->orderBy('created_at', 'asc')
            ->first();

        return $row !== null;
    }

    /**
     * Cria o item PENDING se a fatura não tiver item ativo. Retorna false quando já existe um.
     * O check-then-insert não é atômico: quem chama deve segurar o lock da fatura (InvoiceLockService).
     * $origem identifica o gatilho (ex.: "gerada", "paga", "manual"); nulo mantém o DEFAULT do banco.
     * Com $nextCheckAt, o claim só pega o item a partir desse horário (espera depois do pagamento),
     * e $note fica no last_error explicando a espera.
     */
    public function enqueue(
        int $invoiceId,
        ?string $correlationId = null,
        ?bool $allowUnpaid = null,
        ?string $origem = null,
        ?string $nextCheckAt = null,
        ?string $note = null
    ): bool {
        if ($invoiceId <= 0) {
            return false;
        }
        if ($this->hasActive($invoiceId)) {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        $row = [
            'invoiceid' => $invoiceId,
            'correlation_id' => $correlationId,
            'status' => 'PENDING',
            'tentativas' => 0,
            'ultima_tentativa' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'last_error' => $nextCheckAt !== null ? $note : null,
            'status_checks' => 0,
            'next_check_at' => $nextCheckAt,
        ];
        // Sem valor informado, a coluna fica com o DEFAULT do banco.
        if ($allowUnpaid !== null) {
            $row['allow_unpaid'] = $allowUnpaid ? 1 : 0;
        }
        if ($origem !== null && $origem !== '') {
            $row['origem'] = substr($origem, 0, 16);
        }
        Capsule::table('mod_opennfse_queue')->insert($row);

        return true;
    }

    /**
     * PENDING com next_check_at no futuro está esperando a próxima tentativa (rejeição temporária
     * da SEFIN) ou o fim da espera depois do pagamento, e fica de fora até o horário. Os demais PENDING (next_check_at nulo) seguem como antes.
     */
    public function claimNext(int $limit): array
    {
        $now = date('Y-m-d H:i:s');

        return $this->claimNextByStatus('PENDING', $limit, true, [
            static function ($q) use ($now) {
                $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now);
            },
        ]);
    }

    public function claimNextStatus(int $limit): array
    {
        $now = date('Y-m-d H:i:s');

        return $this->claimNextByStatus('WAIT_STATUS', $limit, false, [
            static function ($q) use ($now) {
                $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now);
            },
        ]);
    }

    private function claimNextByStatus(string $status, int $limit, bool $incrementAttempts, array $extraWhere = []): array
    {
        if ($limit <= 0) {
            return [];
        }

        $query = Capsule::table('mod_opennfse_queue')
            ->where('status', $status);

        foreach ($extraWhere as $cb) {
            $query->where($cb);
        }

        $rows = $query->orderBy('created_at', 'asc')
            ->limit($limit)
            ->get();

        $claimed = [];
        $now = date('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            if ($id <= 0) {
                continue;
            }

            $update = [
                'status' => 'RUNNING',
                'ultima_tentativa' => $now,
                'updated_at' => $now,
                'last_error' => null,
            ];
            if ($incrementAttempts) {
                $update['tentativas'] = Capsule::raw('tentativas + 1');
                // O agendamento da espera já foi cumprido; não fica como "próxima" no item em RUNNING/ERROR.
                $update['next_check_at'] = null;
            }

            $updated = Capsule::table('mod_opennfse_queue')
                ->where('id', $id)
                ->where('status', $status)
                ->update($update);

            if ($updated) {
                $claimed[] = (array) $row;
            }
        }

        return $claimed;
    }

    /**
     * Devolve um item recém-pego pelo claim para PENDING até $nextCheckAt, sem gastar tentativa:
     * desfaz o incremento de tentativas do claim e restaura a ultima_tentativa anterior.
     * Só altera se o item ainda estiver em RUNNING.
     */
    public function deferUntil(int $id, string $nextCheckAt, ?string $note = null, ?string $previousLastAttempt = null): bool
    {
        $updated = Capsule::table('mod_opennfse_queue')
            ->where('id', $id)
            ->where('status', 'RUNNING')
            ->update([
                'status' => 'PENDING',
                // CASE em vez de "tentativas - 1": a coluna pode ser UNSIGNED.
                'tentativas' => Capsule::raw('CASE WHEN tentativas > 0 THEN tentativas - 1 ELSE 0 END'),
                'ultima_tentativa' => $previousLastAttempt !== null && trim($previousLastAttempt) !== '' ? $previousLastAttempt : null,
                'updated_at' => date('Y-m-d H:i:s'),
                'last_error' => $note,
                'next_check_at' => $nextCheckAt,
            ]);

        return (bool) $updated;
    }

    public function markDone(int $id): void
    {
        $now = date('Y-m-d H:i:s');
        Capsule::table('mod_opennfse_queue')->where('id', $id)->update([
            'status' => 'DONE',
            'updated_at' => $now,
            'last_error' => null,
            'next_check_at' => null,
        ]);
    }

    public function markRunningForStatusCheck(int $id): bool
    {
        $now = date('Y-m-d H:i:s');
        $updated = Capsule::table('mod_opennfse_queue')
            ->where('id', $id)
            ->where('status', 'WAIT_STATUS')
            ->update([
                'status' => 'RUNNING',
                'ultima_tentativa' => $now,
                'updated_at' => $now,
                'last_error' => null,
            ]);
        return (bool) $updated;
    }

    public function markWaitStatus(int $id, int $nextIntervalSeconds, ?string $error = null): void
    {
        $now = date('Y-m-d H:i:s');
        $next = date('Y-m-d H:i:s', time() + max(0, $nextIntervalSeconds));
        Capsule::table('mod_opennfse_queue')->where('id', $id)->update([
            'status' => 'WAIT_STATUS',
            'updated_at' => $now,
            'last_error' => $error,
            'status_checks' => 0,
            'next_check_at' => $next,
        ]);
    }

    public function touchWaitStatus(int $id, int $nextIntervalSeconds, ?string $error = null): void
    {
        $now = date('Y-m-d H:i:s');
        $next = date('Y-m-d H:i:s', time() + max(0, $nextIntervalSeconds));
        Capsule::table('mod_opennfse_queue')->where('id', $id)->update([
            'status' => 'WAIT_STATUS',
            'updated_at' => $now,
            'last_error' => $error,
            'status_checks' => Capsule::raw('status_checks + 1'),
            'next_check_at' => $next,
        ]);
    }

    /**
     * Volta o item para PENDING. Com $delaySeconds, o claim só pega o item depois desse tempo
     * (next_check_at); sem ele, a nova tentativa pode ser no próximo ciclo.
     *
     * @return string|null o next_check_at gravado
     */
    public function markRetry(int $id, string $error, ?int $delaySeconds = null): ?string
    {
        $now = time();
        $nextCheckAt = $delaySeconds !== null && $delaySeconds > 0
            ? date('Y-m-d H:i:s', $now + $delaySeconds)
            : null;
        Capsule::table('mod_opennfse_queue')->where('id', $id)->update([
            'status' => 'PENDING',
            'updated_at' => date('Y-m-d H:i:s', $now),
            'last_error' => $error,
            'next_check_at' => $nextCheckAt,
        ]);

        return $nextCheckAt;
    }

    /**
     * Reprocessar manual: volta para PENDING com as tentativas zeradas, sem agendamento
     * pendente e sem erro. Só altera se o item ainda estiver no status esperado.
     * Não mexe na nota (o contador de reemissão por E2404 é controle fiscal e fica como está).
     */
    public function resetToPending(int $id, string $expectedStatus): bool
    {
        $now = date('Y-m-d H:i:s');
        $updated = Capsule::table('mod_opennfse_queue')
            ->where('id', $id)
            ->where('status', $expectedStatus)
            ->update([
                'status' => 'PENDING',
                'tentativas' => 0,
                'status_checks' => 0,
                'next_check_at' => null,
                'updated_at' => $now,
                'last_error' => null,
            ]);

        return (bool) $updated;
    }

    public function hasActiveOtherThan(int $invoiceId, int $exceptId): bool
    {
        $row = Capsule::table('mod_opennfse_queue')
            ->where('invoiceid', $invoiceId)
            ->where('id', '<>', $exceptId)
            ->whereIn('status', ['PENDING', 'RUNNING', 'WAIT_STATUS'])
            ->first();

        return $row !== null;
    }

    /**
     * Itens em RUNNING desde antes de $cutoff (o claim grava ultima_tentativa).
     */
    public function findStaleRunning(string $cutoff, int $limit = 50): array
    {
        $rows = Capsule::table('mod_opennfse_queue')
            ->where('status', 'RUNNING')
            ->whereRaw('COALESCE(ultima_tentativa, updated_at, created_at) < ?', [$cutoff])
            ->orderBy('created_at', 'asc')
            ->limit(max(1, $limit))
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[] = (array) $row;
        }

        return $result;
    }

    /**
     * Tira um item travado de RUNNING. Só altera se ele ainda estiver em RUNNING.
     */
    public function recoverStaleRunning(int $id, string $targetStatus, string $message): bool
    {
        $now = date('Y-m-d H:i:s');
        $update = [
            'status' => $targetStatus,
            'updated_at' => $now,
            'last_error' => $message,
        ];
        if ($targetStatus === 'WAIT_STATUS') {
            $update['next_check_at'] = $now;
        }

        $updated = Capsule::table('mod_opennfse_queue')
            ->where('id', $id)
            ->where('status', 'RUNNING')
            ->update($update);

        return (bool) $updated;
    }

    public function markError(int $id, string $error): void
    {
        $now = date('Y-m-d H:i:s');
        Capsule::table('mod_opennfse_queue')->where('id', $id)->update([
            'status' => 'ERROR',
            'updated_at' => $now,
            'last_error' => $error,
        ]);
    }

    public function resolvePreviousErrorsByInvoice(int $invoiceId): int
    {
        if ($invoiceId <= 0) {
            return 0;
        }

        $now = date('Y-m-d H:i:s');

        return (int) Capsule::table('mod_opennfse_queue')
            ->where('invoiceid', $invoiceId)
            ->where('status', 'ERROR')
            ->update([
                'status' => 'RESOLVIDO',
                'updated_at' => $now,
            ]);
    }

    public function resolveErrorsForIssuedInvoices(int $limit = 100): int
    {
        $limit = max(1, $limit);

        $invoiceIds = Capsule::table('mod_opennfse_queue as q')
            ->join('mod_opennfse_notas as n', 'n.invoiceid', '=', 'q.invoiceid')
            ->where('q.status', 'ERROR')
            ->where('n.status', 'EMITIDA')
            ->whereNotNull('n.chave_acesso')
            ->where('n.chave_acesso', '<>', '')
            ->distinct()
            ->limit($limit)
            ->pluck('q.invoiceid')
            ->all();

        $resolved = 0;
        foreach ($invoiceIds as $invoiceId) {
            $resolved += $this->resolvePreviousErrorsByInvoice((int) $invoiceId);
        }

        return $resolved;
    }

    /**
     * @return list<array{id: int, invoiceid: int, correlation_id: string}>
     */
    public function listErrorItemsByInvoice(int $invoiceId): array
    {
        if ($invoiceId <= 0) {
            return [];
        }

        $out = [];
        foreach (Capsule::table('mod_opennfse_queue')
            ->where('invoiceid', $invoiceId)
            ->where('status', 'ERROR')
            ->orderBy('id', 'asc')
            ->get() as $row) {
            $arr = (array) $row;
            $out[] = [
                'id' => (int) ($arr['id'] ?? 0),
                'invoiceid' => (int) ($arr['invoiceid'] ?? 0),
                'correlation_id' => (string) ($arr['correlation_id'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Itens ERROR cuja fatura está Cancelled/Refunded e não tem NFS-e com chave.
     *
     * @return list<array{id: int, invoiceid: int, correlation_id: string, invoice_status: string}>
     */
    public function listErrorItemsForClosedInvoices(int $limit): array
    {
        $limit = max(1, $limit);
        $out = [];
        foreach (Capsule::table('mod_opennfse_queue as q')
            ->join('tblinvoices as i', 'i.id', '=', 'q.invoiceid')
            ->where('q.status', 'ERROR')
            ->whereRaw(ClosedInvoiceQueuePolicy::closedWithoutIssuedNfseSql('q.invoiceid'))
            ->orderBy('q.id', 'asc')
            ->limit($limit)
            ->select(['q.id', 'q.invoiceid', 'q.correlation_id', 'i.status as invoice_status'])
            ->get() as $row) {
            $arr = (array) $row;
            $out[] = [
                'id' => (int) ($arr['id'] ?? 0),
                'invoiceid' => (int) ($arr['invoiceid'] ?? 0),
                'correlation_id' => (string) ($arr['correlation_id'] ?? ''),
                'invoice_status' => (string) ($arr['invoice_status'] ?? ''),
            ];
        }

        return $out;
    }

    public function markErrorResolved(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $updated = Capsule::table('mod_opennfse_queue')
            ->where('id', $id)
            ->where('status', 'ERROR')
            ->update([
                'status' => 'RESOLVIDO',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        return (int) $updated > 0;
    }
}
