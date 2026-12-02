<?php

declare(strict_types=1);

namespace OpenNfse\Dto;

final class ConsultarNfseResult
{
    public function __construct(
        public bool $found,
        public ?string $chaveAcesso = null,
        public ?string $nfseXml = null,
        public ?string $errorMessage = null,
        public ?string $rawResponse = null,
        /** Status HTTP da resposta de erro da SEFIN (código da NfseApiException), quando houver. */
        public ?int $httpStatus = null,
        /** O erro veio da API (resposta da SEFIN ou falha de rede), e não de um erro local. */
        public bool $apiError = false,
    ) {
    }
}

