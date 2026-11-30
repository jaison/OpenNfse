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
     * @return array{label: string, hint: string}|null null quando o status da nota deve ser mostrado como está
     */
    public static function forQueue(?string $queueStatus, string $notaStatus): ?array
    {
        if (!in_array($notaStatus, self::SUPERSEDED, true)) {
            return null;
        }

        switch ($queueStatus) {
            case 'PENDING':
                return ['label' => 'NA FILA', 'hint' => 'aguardando o próximo ciclo da fila'];
            case 'RUNNING':
                return ['label' => 'ENVIANDO', 'hint' => 'a fila está processando esta fatura'];
            case 'WAIT_STATUS':
                return ['label' => 'AGUARDANDO A SEFIN', 'hint' => 'a DPS foi enviada e a fila vai consultar o resultado'];
        }

        return null;
    }
}
