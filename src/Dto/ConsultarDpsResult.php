<?php

declare(strict_types=1);

namespace OpenNfse\Dto;

final class ConsultarDpsResult
{
    public function __construct(
        public bool $found,
        public string $idDps,
        public ?string $chaveAcesso = null,
        public ?string $errorMessage = null,
        public ?string $rawResponse = null,
        /** Forma do ID enviada à SEFIN na última tentativa (com ou sem "DPS"). */
        public ?string $idDpsConsultado = null,
        /** Status HTTP da resposta de erro da SEFIN (código da NfseApiException), quando houver. */
        public ?int $httpStatus = null,
    ) {
    }
}

