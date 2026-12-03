<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Views\AdminNav;

/**
 * Estado do item "OpenNfse" no menu principal do admin: um ponto colorido (o pior estado vence),
 * o número ao lado e o texto do title/aria-label. Regras puras; os números vêm de
 * ReportRepository::countFalhas() e QueueRepository::attentionCounts().
 *
 * - danger (vermelho): falhas que pedem ação do admin, o mesmo total do relatório Falhas
 *   (uma por fatura, sem as resolvidas e sem fatura encerrada sem NFS-e).
 * - warn (amarelo): itens da fila fora do fluxo normal, que o módulo ainda resolve sozinho
 *   (regras em attentionSql()).
 * - ok (verde): nenhum dos dois.
 *
 * O aviso de nova versão (updateNotice) é independente do ponto.
 */
final class AdminMenuStatus
{
    public const STATE_OK = 'ok';
    public const STATE_WARN = 'warn';
    public const STATE_DANGER = 'danger';

    /** Status da fila lidos pelo amarelo (a consulta fica restrita a eles pelo índice de status). */
    public const ATTENTION_STATUSES = ['PENDING', 'WAIT_STATUS', 'RUNNING'];

    /**
     * Consultas sem conclusão a partir das quais o WAIT_STATUS sai do fluxo normal. Com o intervalo
     * padrão de 120 s e a espera dobrando a cada consulta, a terceira consulta sem resposta acontece
     * uns 14 minutos depois do envio; normalmente a SEFIN conclui na primeira ou na segunda.
     */
    public const WAIT_STATUS_SLOW_CHECKS = 3;

    public const URL_FALHAS = 'addonmodules.php?module=OpenNfse&action=relatorios&tab=falhas';
    public const URL_ATUALIZACOES = 'addonmodules.php?module=OpenNfse&action=config&tab=atualizacoes';

    /**
     * Contagem do amarelo, uma coluna por regra (as regras não se sobrepõem):
     * - retry: PENDING com next_check_at no futuro: nova tentativa automática agendada depois de uma
     *   rejeição temporária da SEFIN (E0160 e afins, QueueStatePolicy::TEMPORARY_REJECTION_RETRY_DELAYS).
     *   A espera depois do pagamento (QueueStatePolicy::paymentWaitLikePattern()) é fluxo normal e fica de fora.
     * - lookup: WAIT_STATUS cuja última consulta foi uma falha temporária da SEFIN (HTTP 5xx, E999,
     *   timeout), marcada no last_error (QueueStatePolicy::lookupFailureLikePattern()).
     * - slow: demais WAIT_STATUS com WAIT_STATUS_SLOW_CHECKS consultas ou mais sem conclusão.
     * - stuck: RUNNING há mais de QueueStatePolicy::RUNNING_STALE_SECONDS (mesmo critério da
     *   recuperação de itens travados, QueueRepository::findStaleRunning).
     */
    public static function attentionSql(): string
    {
        return "SUM(CASE WHEN status = 'PENDING' AND next_check_at IS NOT NULL AND next_check_at > ?"
            . ' AND (last_error IS NULL OR last_error NOT LIKE ?) THEN 1 ELSE 0 END) AS retry, '
            . "SUM(CASE WHEN status = 'WAIT_STATUS' AND last_error LIKE ? THEN 1 ELSE 0 END) AS lookup, "
            . "SUM(CASE WHEN status = 'WAIT_STATUS' AND (last_error IS NULL OR last_error NOT LIKE ?)"
            . ' AND status_checks >= ? THEN 1 ELSE 0 END) AS slow, '
            . "SUM(CASE WHEN status = 'RUNNING' AND COALESCE(ultima_tentativa, updated_at, created_at) < ? THEN 1 ELSE 0 END) AS stuck";
    }

    /**
     * @return list<string|int>
     */
    public static function attentionBindings(int $now): array
    {
        $pattern = QueueStatePolicy::lookupFailureLikePattern();

        return [
            date('Y-m-d H:i:s', $now),
            QueueStatePolicy::paymentWaitLikePattern(),
            $pattern,
            $pattern,
            self::WAIT_STATUS_SLOW_CHECKS,
            date('Y-m-d H:i:s', $now - QueueStatePolicy::RUNNING_STALE_SECONDS),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{retry: int, lookup: int, slow: int, stuck: int}
     */
    public static function attentionFromRow(array $row): array
    {
        $out = [];
        foreach (['retry', 'lookup', 'slow', 'stuck'] as $key) {
            $out[$key] = max(0, (int) ($row[$key] ?? 0));
        }

        return $out;
    }

    /**
     * @param array<string, int> $attention attentionFromRow()
     * @param array{version: string, label: string, href: string}|null $update updateNotice()
     * @return array{state: string, count: int, label: string, href: string, update: array{version: string, label: string, href: string}|null}
     */
    public static function compute(int $falhas, array $attention, ?array $update = null): array
    {
        $falhas = max(0, $falhas);
        $attention = self::attentionFromRow($attention);
        $warnCount = array_sum($attention);

        $parts = [];
        if ($falhas > 0) {
            $parts[] = self::plural($falhas, 'falha aguardando ação', 'falhas aguardando ação');
        }
        if ($attention['retry'] > 0) {
            $parts[] = self::plural($attention['retry'], 'item aguardando nova tentativa', 'itens aguardando nova tentativa');
        }
        if ($attention['lookup'] > 0) {
            $parts[] = self::plural($attention['lookup'], 'consulta com falha temporária da SEFIN', 'consultas com falha temporária da SEFIN');
        }
        if ($attention['slow'] > 0) {
            $parts[] = self::plural($attention['slow'], 'item aguardando retorno da SEFIN', 'itens aguardando retorno da SEFIN');
        }
        if ($attention['stuck'] > 0) {
            $parts[] = self::plural($attention['stuck'], 'item travado em processamento', 'itens travados em processamento');
        }

        if ($falhas > 0) {
            $state = self::STATE_DANGER;
            $count = $falhas;
            $href = self::URL_FALHAS;
        } elseif ($warnCount > 0) {
            $state = self::STATE_WARN;
            $count = $warnCount;
            $href = AdminNav::TABS['fila']['url'];
        } else {
            $state = self::STATE_OK;
            $count = 0;
            $href = AdminNav::TABS['dashboard']['url'];
        }

        return [
            'state' => $state,
            'count' => $count,
            'label' => $parts === [] ? 'Tudo em dia' : implode(' · ', $parts),
            'href' => $href,
            'update' => $update,
        ];
    }

    /**
     * Aviso de nova versão a partir do último resultado salvo da checagem de atualização
     * (UpdateCheckService::getStatus(), que só lê a configuração; nunca consulta a rede).
     * Null quando não há versão mais nova conhecida ou a versão salva tem formato inesperado.
     *
     * @param array<string, mixed> $status UpdateCheckService::getStatus()
     * @return array{version: string, label: string, href: string}|null
     */
    public static function updateNotice(array $status): ?array
    {
        if (empty($status['update_available'])) {
            return null;
        }
        $latest = trim((string) ($status['latest_version'] ?? ''));
        $current = trim((string) ($status['current_version'] ?? ''));
        if ($latest === '' || !preg_match(UpdateCheckService::VERSION_PATTERN, $latest)) {
            return null;
        }
        if ($current !== '' && !version_compare($latest, $current, '>')) {
            return null;
        }

        return [
            'version' => $latest,
            'label' => 'Nova versão disponível: ' . $latest,
            'href' => self::URL_ATUALIZACOES,
        ];
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return number_format($n, 0, ',', '.') . ' ' . ($n === 1 ? $one : $many);
    }
}
