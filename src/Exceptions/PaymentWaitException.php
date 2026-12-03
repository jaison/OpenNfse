<?php

declare(strict_types=1);

namespace OpenNfse\Exceptions;

/**
 * Emissão pedida antes do fim da espera depois do pagamento (QueueStatePolicy::ESPERA_APOS_PAGAMENTO_SECONDS).
 * A fila adia o item até releaseAt em vez de tratar como erro.
 */
final class PaymentWaitException extends NfseValidationException
{
    public function __construct(string $message, private int $releaseAt, private string $datePaid)
    {
        parent::__construct($message);
    }

    public function releaseAt(): int
    {
        return $this->releaseAt;
    }

    public function datePaid(): string
    {
        return $this->datePaid;
    }
}
