<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Regras puras de estado da fila (sem banco), usadas pelo reprocessar manual,
 * pelo botão "Marcar como resolvido" e pela recuperação de itens presos em RUNNING.
 */
final class QueueStatePolicy
{
    // Novas tentativas automáticas depois da primeira (QueueService::processEmissaoBatch).
    public const MAX_TENTATIVAS = 5;

    // Total de tentativas automáticas de emissão: a primeira mais as novas tentativas.
    public const TOTAL_TENTATIVAS = self::MAX_TENTATIVAS + 1;

    // Tempo em RUNNING a partir do qual o item é considerado travado (processo morto).
    public const RUNNING_STALE_SECONDS = 900;

    // Recuperações para WAIT_STATUS permitidas antes de desistir do item (a consulta derruba o processo).
    public const MAX_RUNNING_RECOVERIES = 3;

    /**
     * Espera antes de cada nova tentativa automática depois de uma rejeição temporária da SEFIN
     * (QueueErrorClassifierService::TEMPORARY_SEFIN_REJECTION_CODES): 5, 10, 20 e 30 minutos.
     * São até 4 novas tentativas (5 envios), cobrindo pouco mais de 1 hora, dentro de MAX_TENTATIVAS.
     */
    public const TEMPORARY_REJECTION_RETRY_DELAYS = [300, 600, 1200, 1800];

    /**
     * Tempo máximo de falhas temporárias seguidas da SEFIN na consulta de um item em WAIT_STATUS
     * (HTTP 5xx, E999, timeout). Passado esse tempo, o item vai para ERROR; a nota fica como estava.
     */
    public const LOOKUP_FAILURE_LIMIT_SECONDS = 86400;

    public const LOOKUP_FAILURE_LIMIT_MESSAGE = 'A SEFIN não respondeu à consulta da nota nas últimas 24 horas. '
        . 'Clique em Consultar status para tentar de novo.';

    /** Aviso do botão Consultar status quando a SEFIN falhou temporariamente. */
    public const MANUAL_LOOKUP_TEMPORARY_MESSAGE = 'A SEFIN falhou temporariamente ao responder à consulta. '
        . 'O status da nota não foi alterado. Tente consultar de novo em alguns minutos.';

    /**
     * Espera mínima entre o pagamento da fatura (datepaid) e a emissão da NFS-e. Com a folga do dhEmi
     * (BrasiliaTime::FOLGA_DHEMI_SECONDS), o dhEmi fica pelo menos 60 s depois do pagamento, e a nota
     * não aparece como emitida antes de a fatura ser paga (relatório "NFS-e de faturas não pagas").
     */
    public const ESPERA_APOS_PAGAMENTO_SECONDS = 120;

    /** Trecho fixo do last_error do item PENDING que espera o fim de ESPERA_APOS_PAGAMENTO_SECONDS. */
    private const PAYMENT_WAIT_MARK = 'após o pagamento (libera às ';

    /** Trecho do last_error que guarda o início das falhas seguidas (formato d/m/Y H:i:s). */
    private const LOOKUP_FAILURE_SINCE_MARK = 'falhas seguidas desde ';

    /**
     * Segundos de espera até a próxima tentativa depois de uma rejeição temporária da SEFIN,
     * ou null quando as tentativas acabaram e a rejeição fica como erro final.
     *
     * @param int $tentativasAnteriores tentativas do item antes desta (o claim devolve o valor anterior ao incremento)
     */
    public static function temporaryRejectionRetryDelay(int $tentativasAnteriores): ?int
    {
        $index = max(0, $tentativasAnteriores);
        if ($index >= self::MAX_TENTATIVAS || !isset(self::TEMPORARY_REJECTION_RETRY_DELAYS[$index])) {
            return null;
        }

        return self::TEMPORARY_REJECTION_RETRY_DELAYS[$index];
    }

    /**
     * last_error do item em WAIT_STATUS depois de uma falha temporária da SEFIN na consulta.
     * Guarda o início das falhas seguidas, lido de volta por lookupFailureSince().
     */
    public static function lookupFailureMessage(string $motivo, int $since): string
    {
        return sprintf(
            'A SEFIN falhou temporariamente ao responder à consulta da nota (%s). O status da nota não mudou; '
            . 'a consulta será repetida automaticamente (%s%s).',
            $motivo,
            self::LOOKUP_FAILURE_SINCE_MARK,
            date('d/m/Y H:i:s', $since)
        );
    }

    /**
     * Início das falhas temporárias seguidas, lido do last_error anterior do item, ou null quando a
     * consulta anterior não foi uma falha temporária (qualquer outro resultado zera a contagem).
     */
    public static function lookupFailureSince(?string $lastError): ?int
    {
        $pattern = '/' . preg_quote(self::LOOKUP_FAILURE_SINCE_MARK, '/') . '(\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}:\d{2})/';
        if (preg_match($pattern, (string) $lastError, $m) !== 1) {
            return null;
        }

        $date = \DateTime::createFromFormat('!d/m/Y H:i:s', $m[1]);

        return $date !== false ? $date->getTimestamp() : null;
    }

    /**
     * Padrão LIKE do last_error de item em WAIT_STATUS com falhas temporárias seguidas da consulta
     * (o trecho gravado por lookupFailureMessage()). Usado pelo status do menu do admin.
     */
    public static function lookupFailureLikePattern(): string
    {
        return '%' . self::LOOKUP_FAILURE_SINCE_MARK . '%';
    }

    public static function isLookupFailureLimitReached(int $since, int $now): bool
    {
        return ($now - $since) >= self::LOOKUP_FAILURE_LIMIT_SECONDS;
    }

    /** Mensagem do item que passou do limite, com o motivo da última falha para diagnóstico. */
    public static function lookupFailureLimitMessage(string $motivo): string
    {
        return self::LOOKUP_FAILURE_LIMIT_MESSAGE . ' Última falha: ' . $motivo . '.';
    }

    /**
     * Horário (timestamp) em que a emissão de uma fatura paga fica liberada, ou null quando não há
     * espera: fatura não paga (emissão na geração segue como antes), sem datepaid ou paga há mais de
     * ESPERA_APOS_PAGAMENTO_SECONDS. O datepaid do WHMCS está no fuso do PHP do servidor.
     */
    public static function paymentWaitUntil(array $invoice, ?int $now = null): ?int
    {
        if (strtolower(trim((string) ($invoice['status'] ?? ''))) !== 'paid') {
            return null;
        }

        $datePaid = trim((string) ($invoice['datepaid'] ?? ''));
        if ($datePaid === '' || str_starts_with($datePaid, '0000-00-00')) {
            return null;
        }

        $paidAt = strtotime($datePaid);
        if ($paidAt === false) {
            return null;
        }

        $releaseAt = $paidAt + self::ESPERA_APOS_PAGAMENTO_SECONDS;

        return $releaseAt > ($now ?? time()) ? $releaseAt : null;
    }

    /** last_error do item PENDING que espera o fim do intervalo depois do pagamento. */
    public static function paymentWaitMessage(int $releaseAt): string
    {
        return sprintf(
            'Aguardando %d minutos %s%s).',
            intdiv(self::ESPERA_APOS_PAGAMENTO_SECONDS, 60),
            self::PAYMENT_WAIT_MARK,
            date('H:i:s', $releaseAt)
        );
    }

    public static function isPaymentWaitMessage(?string $lastError): bool
    {
        return $lastError !== null && str_contains($lastError, self::PAYMENT_WAIT_MARK);
    }

    /** Padrão LIKE do last_error gravado por paymentWaitMessage(). Usado pelo status do menu do admin. */
    public static function paymentWaitLikePattern(): string
    {
        return '%' . self::PAYMENT_WAIT_MARK . '%';
    }

    /** Recusa da emissão direta (botão Emitir/Reemitir sem fila) antes do fim da espera. */
    public static function paymentWaitRefusalMessage(int $releaseAt, int $now): string
    {
        $paidAt = $releaseAt - self::ESPERA_APOS_PAGAMENTO_SECONDS;

        return sprintf(
            'Fatura paga há %d s. A emissão fica liberada às %s (%d minutos após o pagamento), para a NFS-e'
            . ' não sair com horário anterior ao pagamento.',
            max(0, $now - $paidAt),
            date('H:i:s', $releaseAt),
            intdiv(self::ESPERA_APOS_PAGAMENTO_SECONDS, 60)
        );
    }

    /**
     * Item PENDING pode ser pego pelo claim? Sem agendamento (next_check_at vazio) ou com o horário já atingido.
     */
    public static function isPendingDue(?string $nextCheckAt, int $now): bool
    {
        $nextCheckAt = trim((string) $nextCheckAt);
        if ($nextCheckAt === '') {
            return true;
        }

        $ts = strtotime($nextCheckAt);

        return $ts === false || $ts <= $now;
    }

    /**
     * Momento em que o item entrou em RUNNING. O claim grava ultima_tentativa;
     * updated_at e created_at são apenas fallback para linhas antigas.
     */
    public static function runningSince(array $row): ?string
    {
        foreach (['ultima_tentativa', 'updated_at', 'created_at'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    public static function isRunningStale(?string $since, int $now, int $threshold = self::RUNNING_STALE_SECONDS): bool
    {
        $since = trim((string) $since);
        if ($since === '') {
            return true;
        }

        $sinceTs = strtotime($since);
        if ($sinceTs === false) {
            return true;
        }

        return ($now - $sinceTs) > $threshold;
    }

    /** "Marcar como resolvido" só existe para item em ERROR. RESOLVIDO continua terminal. */
    public static function canMarkResolved(string $status): bool
    {
        return trim($status) === 'ERROR';
    }

    /**
     * Retorna a mensagem de bloqueio do "Reprocessar" para o item, ou null se for permitido.
     */
    public static function manualRetryBlockReason(array $row, int $now): ?string
    {
        $status = trim((string) ($row['status'] ?? ''));

        switch ($status) {
            case 'ERROR':
            case 'PENDING':
                return null;
            case 'WAIT_STATUS':
                return 'Este item está em WAIT_STATUS: a DPS já foi enviada e aguarda a consulta. '
                    . 'Use "Consultar agora" (botão Consultar) em vez de reprocessar.';
            case 'RUNNING':
                if (self::isRunningStale(self::runningSince($row), $now)) {
                    return null;
                }

                return 'Este item está em execução (RUNNING) desde ' . (string) self::runningSince($row) . '. '
                    . 'Reprocessar só é permitido quando ele está travado há mais de '
                    . (int) (self::RUNNING_STALE_SECONDS / 60) . ' minutos.';
            case 'DONE':
            case 'RESOLVIDO':
                return 'Este item está em status terminal (DONE/RESOLVIDO). '
                    . 'Reprocessar está bloqueado para evitar inconsistências e duplicidade.';
            default:
                return 'Reprocessar não é permitido para o status ' . ($status !== '' ? $status : '(vazio)') . '.';
        }
    }

    /**
     * Para onde volta um item travado em RUNNING.
     * - WAIT_STATUS se a nota já está PROCESSANDO com DPS (ou EMITIDA sem chave): a consulta resolve, sem nova DPS.
     *   Depois de MAX_RUNNING_RECOVERIES recuperações assim, vai para ERROR: a consulta derruba o processo sempre.
     * - ERROR se as tentativas automáticas já se esgotaram, para não repetir um processo que morre sempre.
     * - PENDING nos demais casos (o claim seguinte reavalia a nota antes de emitir).
     *
     * @param int $tentativas valor gravado na fila (já inclui a tentativa interrompida)
     * @param int $previousRecoveries recuperações anteriores do item (desde o último reprocessar manual)
     */
    public static function recoveryTargetStatus(?array $nota, int $tentativas, int $previousRecoveries = 0): string
    {
        $notaStatus = $nota ? trim((string) ($nota['status'] ?? '')) : '';
        $idDps = $nota ? trim((string) ($nota['id_dps'] ?? '')) : '';
        $chave = $nota ? trim((string) ($nota['chave_acesso'] ?? '')) : '';

        if ($idDps !== '' && ($notaStatus === 'PROCESSANDO' || ($notaStatus === 'EMITIDA' && $chave === ''))) {
            return self::isRecoveryLimitReached($previousRecoveries) ? 'ERROR' : 'WAIT_STATUS';
        }

        $notaEmitida = $notaStatus === 'EMITIDA' && $chave !== '';
        if (!$notaEmitida && $tentativas >= self::TOTAL_TENTATIVAS) {
            return 'ERROR';
        }

        return 'PENDING';
    }

    public static function isRecoveryLimitReached(int $previousRecoveries): bool
    {
        return $previousRecoveries >= self::MAX_RUNNING_RECOVERIES;
    }

    public static function attemptsLabel(int $tentativas): string
    {
        return 'Tentativa ' . max(0, $tentativas) . ' de ' . self::TOTAL_TENTATIVAS;
    }
}
