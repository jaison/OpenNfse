<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Status da NFS-e no painel da fatura enquanto há item ativo na fila.
 *
 * Depois de um Emitir/Reemitir, a nota ainda guarda o resultado da tentativa anterior
 * (REJEITADA, ERRO ou CANCELADA) até a fila processar. Nesse intervalo o painel mostra o
 * estado da fila, e a tentativa anterior fica recolhida.
 */
final class InvoiceQueueStatusView
{
    /** Status da nota que ficam "para trás" quando há uma nova tentativa na fila. */
    private const SUPERSEDED = ['', 'REJEITADA', 'ERRO', 'CANCELADA'];

    /**
     * @param string|null $nextAttemptAt next_check_at do item; num PENDING, horário da nova tentativa
     *                                   agendada depois de uma rejeição temporária da SEFIN
     * @param string|null $rejectionCode código da rejeição temporária (ex.: "E0008"), para descrevê-la
     * @return array{label: string, hint: string}|null null quando o status da nota deve ser mostrado como está
     */
    public static function forQueue(?string $queueStatus, string $notaStatus, ?string $nextAttemptAt = null, ?int $now = null, ?string $rejectionCode = null): ?array
    {
        if (!in_array($notaStatus, self::SUPERSEDED, true)) {
            return null;
        }

        switch ($queueStatus) {
            case 'PENDING':
                $now = $now ?? time();
                if (!QueueStatePolicy::isPendingDue($nextAttemptAt, $now)) {
                    return [
                        'label' => 'NA FILA',
                        'hint' => (QueueErrorClassifierService::temporaryRejectionDescription($rejectionCode) ?? 'rejeição temporária da SEFIN')
                            . '; nova tentativa automática a partir de '
                            . date('d/m/Y H:i', (int) strtotime((string) $nextAttemptAt)),
                    ];
                }

                return ['label' => 'NA FILA', 'hint' => 'aguardando o próximo ciclo da fila'];
            case 'RUNNING':
                return ['label' => 'ENVIANDO', 'hint' => 'a fila está processando esta fatura'];
            case 'WAIT_STATUS':
                return ['label' => 'AGUARDANDO A SEFIN', 'hint' => 'a DPS foi enviada e a fila vai consultar o resultado'];
        }

        return null;
    }
}
