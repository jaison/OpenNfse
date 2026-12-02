<?php

declare(strict_types=1);

namespace OpenNfse\Api;

use OpenNfse\Dto\CancelarResult;
use OpenNfse\Dto\ConsultarDpsResult;
use OpenNfse\Dto\ConsultarNfseResult;
use OpenNfse\Dto\EmitirResult;
use OpenNfse\Helpers\DocumentoFiscal;
use OpenNfse\Helpers\NfseXmlExtractor;
use OpenNfse\Services\DpsLayoutService;

final class NfsePhpSdkAdapter implements SdkAdapterInterface
{
    public function emitir(array $sdkConfig, object $dpsData, ?string $schemaDps = null): EmitirResult
    {
        $this->assertSdkAvailable();

        try {
            $nfse = $this->makeSdk($sdkConfig);
            $service = $nfse->contribuinte();
            // Pacote sempre explícito: a virada do leiaute segue o DpsLayoutService.
            $schemaDps = $schemaDps ?? DpsLayoutService::schemaForDps($dpsData);
            $nfseData = $service->emitir($dpsData, $schemaDps);

            $chave = self::chaveAcessoDaEmissao($nfseData);

            $xml = null;
            if (property_exists($nfseData, 'nfseXml')) {
                $xml = (string) $nfseData->nfseXml;
            }

            $idDps = null;
            if (property_exists($dpsData, 'infDps') && $dpsData->infDps && property_exists($dpsData->infDps, 'id')) {
                $idDps = (string) $dpsData->infDps->id;
            }

            return new EmitirResult(
                success: true,
                errorType: null,
                idDps: $idDps,
                chaveAcesso: $chave,
                nfseXml: $xml
            );
        } catch (\Nfse\Http\Exceptions\NfseApiException $e) {
            $httpStatus = $e->getCode();

            return new EmitirResult(
                success: false,
                errorType: 'api',
                errorMessage: $e->getMessage(),
                rawResponse: $e->getRawResponse(),
                httpStatus: $httpStatus >= 100 && $httpStatus <= 599 ? $httpStatus : null
            );
        } catch (\Throwable $e) {
            return new EmitirResult(
                success: false,
                errorType: 'tech',
                errorMessage: $e->getMessage()
            );
        }
    }

    public function consultarNfse(array $sdkConfig, string $chaveAcesso): ConsultarNfseResult
    {
        $this->assertSdkAvailable();

        try {
            // Direto no cliente da SEFIN: o ContribuinteService::consultar() da SDK troca qualquer erro
            // da API por null, e a consulta precisa saber se foi falha temporária (5xx, E999, rede).
            $context = $this->makeContext($sdkConfig);
            $response = (new \Nfse\Http\Client\SefinClient($context))->consultarNfse($chaveAcesso);
            $gzipB64 = (string) ($response->nfseXmlGZipB64 ?? '');
            if ($gzipB64 === '') {
                return new ConsultarNfseResult(found: false, chaveAcesso: $chaveAcesso);
            }

            $nfseData = (new \Nfse\Xml\NfseXmlParser())->parse((string) gzdecode((string) base64_decode($gzipB64)));

            $xml = null;
            if (property_exists($nfseData, 'nfseXml')) {
                $xml = (string) $nfseData->nfseXml;
            }

            return new ConsultarNfseResult(found: true, chaveAcesso: $chaveAcesso, nfseXml: $xml);
        } catch (\Nfse\Http\Exceptions\NfseApiException $e) {
            return new ConsultarNfseResult(
                found: false,
                chaveAcesso: $chaveAcesso,
                errorMessage: $e->getMessage(),
                rawResponse: $e->getRawResponse(),
                httpStatus: self::httpStatusFromCode((int) $e->getCode()),
                apiError: true
            );
        } catch (\Throwable $e) {
            return new ConsultarNfseResult(found: false, chaveAcesso: $chaveAcesso, errorMessage: $e->getMessage());
        }
    }

    /** Código da NfseApiException como status HTTP (100 a 599), ou null. */
    public static function httpStatusFromCode(int $code): ?int
    {
        return $code >= 100 && $code <= 599 ? $code : null;
    }

    public function consultarDps(array $sdkConfig, string $idDps): ConsultarDpsResult
    {
        $this->assertSdkAvailable();

        try {
            $nfse = $this->makeSdk($sdkConfig);
            $service = $nfse->contribuinte();
        } catch (\Throwable $e) {
            return new ConsultarDpsResult(found: false, idDps: $idDps, errorMessage: $e->getMessage());
        }

        return self::consultarDpsPorFormas(
            static fn (string $id): object => $service->consultarDps($id),
            $idDps
        );
    }

    /**
     * Formas do ID da DPS para a consulta na SEFIN, na ordem de tentativa. A
     * produção restrita passou a exigir só os 42 números (E2400 "O ID da DPS
     * deve conter 42 números"); a forma com o prefixo "DPS" fica como segunda
     * tentativa, para o ambiente que ainda a exigir. Com CNPJ alfanumérico os
     * "42 números" têm letras na inscrição (TSIdDPS do pacote 20261124) e as
     * duas formas seguem a mesma ordem. Um ID fora desse formato vai como veio.
     *
     * @return string[]
     */
    public static function formasIdDps(string $idDps): array
    {
        $id = trim($idDps);
        if (preg_match('/^(?:DPS)?(' . DocumentoFiscal::ID_DPS_CORPO_REGEX . ')$/i', $id, $m) !== 1) {
            return [$idDps];
        }
        $corpo = strtoupper($m[1]);

        return [$corpo, 'DPS' . $corpo];
    }

    /**
     * Resposta que justifica tentar a outra forma do ID: rejeição do formato
     * (E2400 ou 4xx que fala do ID da DPS) ou DPS não encontrada (404), porque
     * um ambiente que ainda espera a outra forma pode responder 404.
     */
    public static function isErroFormatoIdDps(string $mensagem, int $httpStatus = 0): bool
    {
        if (stripos($mensagem, 'E2400') !== false) {
            return true;
        }
        if ($httpStatus === 404) {
            return true;
        }
        $is4xx = $httpStatus >= 400 && $httpStatus < 500;

        return $is4xx && preg_match('/identificador|ID da DPS/iu', $mensagem) === 1;
    }

    /**
     * Consulta a DPS com a primeira forma do ID e, se a SEFIN recusar o
     * formato, uma única vez com a outra. O resultado mantém o ID recebido em
     * idDps e diz em idDpsConsultado qual forma foi aceita.
     *
     * @param callable(string): object $consulta
     */
    public static function consultarDpsPorFormas(callable $consulta, string $idDps): ConsultarDpsResult
    {
        $formas = self::formasIdDps($idDps);
        $resultado = null;
        foreach ($formas as $i => $forma) {
            try {
                $resp = $consulta($forma);
                $chave = null;
                if (property_exists($resp, 'chaveAcesso')) {
                    $chave = $resp->chaveAcesso !== null ? (string) $resp->chaveAcesso : null;
                }

                return new ConsultarDpsResult(found: true, idDps: $idDps, chaveAcesso: $chave, idDpsConsultado: $forma);
            } catch (\Nfse\Http\Exceptions\NfseApiException $e) {
                $resultado = new ConsultarDpsResult(
                    found: false,
                    idDps: $idDps,
                    errorMessage: $e->getMessage(),
                    rawResponse: $e->getRawResponse(),
                    idDpsConsultado: $forma,
                    httpStatus: self::httpStatusFromCode((int) $e->getCode())
                );
                $texto = $e->getMessage() . ' ' . (string) $e->getRawResponse();
                $temOutraForma = $i + 1 < count($formas);
                if (!$temOutraForma || !self::isErroFormatoIdDps($texto, (int) $e->getCode())) {
                    return $resultado;
                }
            } catch (\Throwable $e) {
                return new ConsultarDpsResult(found: false, idDps: $idDps, errorMessage: $e->getMessage(), idDpsConsultado: $forma);
            }
        }

        return $resultado ?? new ConsultarDpsResult(found: false, idDps: $idDps);
    }

    public function cancelarNfse(array $sdkConfig, object $eventoData): CancelarResult
    {
        $this->assertSdkAvailable();

        try {
            $nfse = $this->makeSdk($sdkConfig);
            $service = $nfse->contribuinte();
            $resp = $service->cancelar($eventoData);

            $xmlB64 = null;
            if (property_exists($resp, 'eventoXmlGZipB64')) {
                $xmlB64 = $resp->eventoXmlGZipB64 !== null ? (string) $resp->eventoXmlGZipB64 : null;
            }

            return new CancelarResult(success: true, eventoXmlGZipB64: $xmlB64);
        } catch (\Nfse\Http\Exceptions\NfseApiException $e) {
            return new CancelarResult(
                success: false,
                errorType: 'api',
                errorMessage: $e->getMessage(),
                rawResponse: $e->getRawResponse()
            );
        } catch (\Throwable $e) {
            return new CancelarResult(
                success: false,
                errorType: 'tech',
                errorMessage: $e->getMessage()
            );
        }
    }

    public function baixarDfe(array $sdkConfig, int $nsu, ?string $cnpjConsulta = null, bool $lote = true): array
    {
        $this->assertSdkAvailable();

        try {
            $nfse = $this->makeSdk($sdkConfig);
            $service = $nfse->contribuinte();
            $resp = $service->baixarDfe($nsu, $cnpjConsulta, $lote);

            $items = [];
            foreach ((array) ($resp->lNSU ?? []) as $item) {
                $items[] = [
                    'nsu' => (int) ($item->nsu ?? 0),
                    'chave_acesso' => isset($item->chAcesso) ? (string) $item->chAcesso : null,
                    'dfe_xml_gzip_b64' => isset($item->dfeXmlGZipB64) ? (string) $item->dfeXmlGZipB64 : null,
                ];
            }

            return [
                'success' => true,
                'ultimo_nsu' => isset($resp->ultNSU) ? (int) $resp->ultNSU : $nsu,
                'maior_nsu' => isset($resp->maiorNSU) ? (int) $resp->maiorNSU : null,
                'dh_proc' => isset($resp->dhProc) ? (string) $resp->dhProc : null,
                'items' => $items,
                'alertas' => $this->mapMessages((array) ($resp->alertas ?? [])),
                'errors' => $this->mapMessages((array) ($resp->erros ?? [])),
            ];
        } catch (\Nfse\Http\Exceptions\NfseApiException $e) {
            return [
                'success' => false,
                'ultimo_nsu' => $nsu,
                'maior_nsu' => null,
                'items' => [],
                'error_message' => $e->getMessage(),
                'raw_response' => $e->getRawResponse(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'ultimo_nsu' => $nsu,
                'maior_nsu' => null,
                'items' => [],
                'error_message' => $e->getMessage(),
                'raw_response' => null,
            ];
        }
    }

    /**
     * A chave não existe como campo do DTO: está em infNfse->id ("NFS" + 50 dígitos)
     * e, no XML, só no atributo Id de infNFSe.
     */
    public static function chaveAcessoDaEmissao(object $nfseData): ?string
    {
        $infNfse = $nfseData->infNfse ?? null;
        if (is_object($infNfse)) {
            $id = $infNfse->id ?? null;
            $chave = NfseXmlExtractor::chaveDeInfNfseId(is_scalar($id) ? (string) $id : null);
            if ($chave !== null) {
                return $chave;
            }
        }

        $xml = $nfseData->nfseXml ?? null;
        if (!is_string($xml) || $xml === '') {
            return null;
        }

        return NfseXmlExtractor::chaveDeInfNfseId(NfseXmlExtractor::extractChaveAcessoFromInfNfseId($xml));
    }

    private function makeSdk(array $sdkConfig): \Nfse\Nfse
    {
        return new \Nfse\Nfse($this->makeContext($sdkConfig));
    }

    private function makeContext(array $sdkConfig): \Nfse\Http\NfseContext
    {
        $ambiente = $sdkConfig['ambiente'];
        $certificatePath = $sdkConfig['certificatePath'];
        $certificatePassword = $sdkConfig['certificatePassword'];

        $context = new \Nfse\Http\NfseContext(
            ambiente: $ambiente,
            certificatePath: $certificatePath,
            certificatePassword: $certificatePassword,
            codigoMunicipio: $sdkConfig['codigoMunicipio'] ?? null
        );

        return $context;
    }

    private function assertSdkAvailable(): void
    {
        if (!class_exists(\Nfse\Nfse::class)) {
            throw new \RuntimeException('SDK nfse-nacional/nfse-php não encontrada. Instale a pasta vendor do módulo e garanta o autoload.');
        }
    }

    private function mapMessages(array $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            if (is_object($message)) {
                $out[] = [
                    'codigo' => property_exists($message, 'codigo') ? (string) ($message->codigo ?? '') : '',
                    'mensagem' => property_exists($message, 'mensagem') ? (string) ($message->mensagem ?? '') : '',
                    'descricao' => property_exists($message, 'descricao') ? (string) ($message->descricao ?? '') : '',
                    'complemento' => property_exists($message, 'complemento') ? (string) ($message->complemento ?? '') : '',
                ];
            }
        }

        return $out;
    }
}
