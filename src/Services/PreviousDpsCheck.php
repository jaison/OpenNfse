<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Api\SdkAdapterInterface;
use OpenNfse\Dto\ConsultarDpsResult;
use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Exceptions\NfseValidationException;

/**
 * Antes de montar uma DPS nova para a fatura, confere na SEFIN a DPS anterior da nota quando
 * o resultado dela é incerto. A DPS anterior pode ter sido autorizada sem que a resposta
 * chegasse (ou sem a chave), e uma DPS nova geraria uma segunda NFS-e para a mesma fatura.
 *
 * - NFS-e encontrada e conferida: é registrada na fatura e nenhuma DPS nova é enviada.
 * - DPS não encontrada na SEFIN (404/E2404): a emissão segue com a DPS nova.
 * - Consulta sem resposta conclusiva (rede, 5xx, erro desconhecido): a DPS nova não é
 *   enviada e a emissão fica para nova tentativa.
 * - NFS-e encontrada que não confere com a fatura: a DPS nova não é enviada e o caso
 *   fica para conferência manual, como no E0014.
 */
final class PreviousDpsCheck
{
    public const LOG_FOUND = 'DPS_ANTERIOR_ENCONTRADA';
    public const LOG_CHECK = 'DPS_ANTERIOR_CONSULTA';
    public const ORIGEM = 'dps_anterior';

    public const FOUND = 'encontrada';
    public const NOT_FOUND = 'nao_encontrada';
    public const UNKNOWN = 'indefinida';
    public const MISMATCH = 'divergente';

    /**
     * A nota tem DPS anterior com resultado incerto? Nunca para EMITIDA ou CANCELADA, nem
     * para o reenvio da mesma DPS (reuse_id_dps), nem para rejeição de negócio da SEFIN.
     */
    public static function needsCheck(?array $nota, string $reuseIdDps = ''): bool
    {
        if ($nota === null || trim($reuseIdDps) !== '') {
            return false;
        }
        if (trim((string) ($nota['id_dps'] ?? '')) === '') {
            return false;
        }

        $status = strtoupper(trim((string) ($nota['status'] ?? '')));
        if ($status === 'EMITIDA' || $status === 'CANCELADA') {
            return false;
        }
        if ($status === 'REJEITADA') {
            return self::isUncertainRejection((string) ($nota['erro_api'] ?? ''));
        }

        // PROCESSANDO, ERRO ou status vazio/desconhecido com DPS já gerada.
        return true;
    }

    /**
     * REJEITADA cujo motivo não prova que a SEFIN recusou a DPS: erro não catalogado (E999/500),
     * indisponibilidade, E0014 (já existe NFS-e para a DPS) ou motivo vazio. Uma rejeição com
     * código de negócio (ex.: E1235, E0xxx de validação) significa que a DPS não virou NFS-e.
     */
    public static function isUncertainRejection(string $erroApi): bool
    {
        $erroApi = trim($erroApi);
        if ($erroApi === '') {
            return true;
        }

        return UncertainEmissionRecovery::isUncertain($erroApi)
            || DuplicateDpsRecovery::isDuplicateDpsError($erroApi)
            || stripos($erroApi, 'A SEFIN já tem uma NFS-e para esta DPS') !== false
            || stripos($erroApi, UncertainEmissionRecovery::PENDING_MESSAGE) !== false
            || (new QueueErrorClassifierService())->isTransientApiOutage($erroApi);
    }

    /**
     * A SEFIN respondeu que a DPS não existe (e não um erro de formato, de rede ou de servidor).
     * Falha temporária (HTTP 500/502/503/504, E999, timeout) nunca conta como "não encontrada",
     * mesmo que o texto da resposta cite 404 ou E2404.
     */
    public static function isDpsNotFound(ConsultarDpsResult $result): bool
    {
        if ($result->found) {
            return false;
        }

        $classifier = new QueueErrorClassifierService();
        if ($classifier->temporaryLookupFailure($result->errorMessage, $result->rawResponse, $result->httpStatus) !== null) {
            return false;
        }
        if ($result->httpStatus !== null && $result->httpStatus >= 500) {
            return false;
        }

        $texto = (string) $result->errorMessage . "\n" . (string) $result->rawResponse;

        return preg_match('/\b404\b|\bE2404\b/', $texto) === 1
            || preg_match('/n[ãa]o foi gerada uma nfs-e com o identificador de dps informado/iu', $texto) === 1;
    }

    /**
     * Consulta a DPS anterior e classifica o resultado.
     *
     * @return array{decision: string, chave?: string, nfseXml?: string, reason?: string}
     */
    public static function check(SdkAdapterInterface $adapter, array $sdkConfig, string $idDps, string $dpsXml): array
    {
        $outcome = DuplicateDpsRecovery::lookup($adapter, $sdkConfig, $idDps, $dpsXml);
        if (isset($outcome['chave'], $outcome['nfseXml'])) {
            return ['decision' => self::FOUND, 'chave' => $outcome['chave'], 'nfseXml' => $outcome['nfseXml']];
        }

        $reason = (string) ($outcome['reason'] ?? '');
        $dps = $outcome['dps'] ?? null;
        if ($dps instanceof ConsultarDpsResult && self::isDpsNotFound($dps)) {
            return ['decision' => self::NOT_FOUND, 'reason' => $reason];
        }
        if (DuplicateDpsRecovery::isBindingMismatch($reason)) {
            return ['decision' => self::MISMATCH, 'reason' => $reason];
        }

        return ['decision' => self::UNKNOWN, 'reason' => $reason];
    }

    /**
     * Decide se a DPS nova pode ser enviada.
     *
     * @param callable(string $chave, string $nfseXml): void $registrar grava a NFS-e encontrada
     * @param callable(string $tipo, array $request, array $response): void $log
     * @param callable(string $mensagem): void $marcarPendente grava a mensagem na nota
     * @return bool true para seguir com a DPS nova; false quando a NFS-e anterior foi registrada
     * @throws NfseModuleException consulta inconclusiva (nova tentativa) ou NFS-e que não confere
     */
    public static function resolve(
        SdkAdapterInterface $adapter,
        array $sdkConfig,
        string $idDps,
        string $dpsXml,
        callable $registrar,
        callable $log,
        callable $marcarPendente
    ): bool {
        $result = self::check($adapter, $sdkConfig, $idDps, $dpsXml);
        $request = ['idDps' => $idDps];

        if ($result['decision'] === self::FOUND) {
            $log(self::LOG_FOUND, $request, ['chaveAcesso' => $result['chave']]);
            $registrar($result['chave'], $result['nfseXml']);

            return false;
        }

        $log(self::LOG_CHECK, $request, ['decisao' => $result['decision'], 'motivo' => $result['reason'] ?? null]);

        if ($result['decision'] === self::NOT_FOUND) {
            return true;
        }

        if ($result['decision'] === self::MISMATCH) {
            $mensagem = DuplicateDpsRecovery::unresolvedMessage(
                $idDps,
                (string) $result['reason'],
                'conferência da DPS anterior antes de uma nova emissão'
            );
            $marcarPendente($mensagem);
            throw new NfseValidationException($mensagem);
        }

        $mensagem = self::pendingMessage($idDps);
        $marcarPendente($mensagem);
        throw new NfseModuleException($mensagem);
    }

    /**
     * Mensagem da consulta inconclusiva. Sem o detalhe da SEFIN (que fica no log), para a fila
     * tratar como nova tentativa.
     */
    public static function pendingMessage(string $idDps): string
    {
        return sprintf(
            'Não foi possível confirmar na SEFIN se a DPS anterior desta fatura (%s) gerou NFS-e. '
            . 'Para não emitir a nota em duplicidade, a nova DPS não foi enviada; a emissão será tentada de novo.',
            $idDps
        );
    }
}
