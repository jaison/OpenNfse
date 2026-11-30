<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Códigos e avisos do "Reprocessar" da fila.
 *
 * O Reprocessar volta para a própria fila (com filtros e página) e mostra o resultado no topo,
 * para que vários itens possam ser reprocessados em sequência. Só códigos fixos passam pela URL.
 */
final class QueueRetryFeedback
{
    public const DONE = 'retry_done';
    public const NOT_FOUND = 'retry_not_found';
    public const BLOCKED = 'retry_blocked';
    public const QUEUE_BUSY = 'retry_queue_busy';
    public const INVOICE_BUSY = 'retry_invoice_busy';
    public const DUPLICATE = 'retry_duplicate';
    public const CONFLICT = 'retry_conflict';

    private const CODES = [
        self::DONE,
        self::NOT_FOUND,
        self::BLOCKED,
        self::QUEUE_BUSY,
        self::INVOICE_BUSY,
        self::DUPLICATE,
        self::CONFLICT,
    ];

    public static function handles(string $msg): bool
    {
        return in_array($msg, self::CODES, true);
    }

    /**
     * Aviso a mostrar no topo da fila, ou null se o código não for do Reprocessar.
     *
     * @param string|null $blockReason motivo atual do bloqueio (QueueStatePolicy), só para BLOCKED
     * @return array{tone: string, title: string, body: string}|null
     */
    public static function callout(string $msg, int $invoiceId, ?string $blockReason = null): ?array
    {
        $fatura = $invoiceId > 0 ? 'Fatura ' . $invoiceId : 'Item';

        switch ($msg) {
            case self::DONE:
                return [
                    'tone' => 'ok',
                    'title' => $fatura . ' voltou para a fila',
                    'body' => 'As tentativas automáticas foram reiniciadas (PENDING). O item será processado no próximo ciclo, '
                        . 'ou clique em "Processar a fila agora".',
                ];
            case self::NOT_FOUND:
                return ['tone' => 'danger', 'title' => 'Item da fila não encontrado', 'body' => ''];
            case self::BLOCKED:
                return [
                    'tone' => 'warn',
                    'title' => $fatura . ': reprocessar não permitido',
                    'body' => $blockReason ?? 'O status do item mudou. Confira a linha dele na lista.',
                ];
            case self::QUEUE_BUSY:
                return [
                    'tone' => 'warn',
                    'title' => $fatura . ': processamento da fila em andamento',
                    'body' => 'Tente novamente em instantes.',
                ];
            case self::INVOICE_BUSY:
                return ['tone' => 'warn', 'title' => $fatura . ': emissão em andamento', 'body' => InvoiceLockService::BUSY_MESSAGE];
            case self::DUPLICATE:
                return [
                    'tone' => 'warn',
                    'title' => $fatura . ': já existe outro item ativo na fila',
                    'body' => 'Reprocessar este item criaria duplicidade.',
                ];
            case self::CONFLICT:
                return [
                    'tone' => 'warn',
                    'title' => $fatura . ': o status do item mudou durante a operação',
                    'body' => 'Confira a linha dele na lista e tente de novo, se ainda for preciso.',
                ];
        }

        return null;
    }
}
