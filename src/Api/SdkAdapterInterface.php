<?php

declare(strict_types=1);

namespace OpenNfse\Api;

use OpenNfse\Dto\EmitirResult;
use OpenNfse\Dto\CancelarResult;
use OpenNfse\Dto\ConsultarDpsResult;
use OpenNfse\Dto\ConsultarNfseResult;

interface SdkAdapterInterface
{
    /**
     * $schemaDps é o pacote de esquemas da DPS (ver DpsLayoutService). Sem ele,
     * o pacote é deduzido da própria DPS, nunca da tabela de datas da SDK.
     */
    public function emitir(array $sdkConfig, object $dpsData, ?string $schemaDps = null): EmitirResult;

    public function consultarNfse(array $sdkConfig, string $chaveAcesso): ConsultarNfseResult;

    public function consultarDps(array $sdkConfig, string $idDps): ConsultarDpsResult;

    public function cancelarNfse(array $sdkConfig, object $eventoData): CancelarResult;

    public function baixarDfe(array $sdkConfig, int $nsu, ?string $cnpjConsulta = null, bool $lote = true): array;
}
