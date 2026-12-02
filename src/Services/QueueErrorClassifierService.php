<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Exceptions\NfseValidationException;

final class QueueErrorClassifierService
{
    /**
     * Rejeições da SEFIN que vêm de falha momentânea da consulta dela, e não da DPS.
     * E0160: "situação no Simples Nacional informada não está de acordo com o cadastro",
     * recebido com configuração e cadastro corretos enquanto a consulta ao Simples falhava.
     */
    public const TEMPORARY_SEFIN_REJECTION_CODES = ['E0160'];

    /**
     * Rejeição da SEFIN que a fila pode tentar de novo sozinha: todos os códigos da resposta
     * estão em TEMPORARY_SEFIN_REJECTION_CODES. Uma rejeição com outro código junto continua final.
     */
    public function isTemporarySefinRejection(?string $erroApi): bool
    {
        return $this->temporarySefinRejectionCode($erroApi) !== null;
    }

    /** O código temporário da rejeição (ex.: "E0160"), ou null se a rejeição não for temporária. */
    public function temporarySefinRejectionCode(?string $erroApi): ?string
    {
        $codes = self::sefinErrorCodes((string) $erroApi);
        if ($codes === []) {
            return null;
        }

        foreach ($codes as $code) {
            if (!in_array($code, self::TEMPORARY_SEFIN_REJECTION_CODES, true)) {
                return null;
            }
        }

        return $codes[0];
    }

    /**
     * Códigos de erro da resposta da SEFIN guardada no erro_api ("Codigo":"E0160" no JSON
     * de erros). Sem o par "Codigo" no texto, usa os códigos soltos (E seguido de dígitos).
     *
     * @return list<string>
     */
    public static function sefinErrorCodes(string $erroApi): array
    {
        if (trim($erroApi) === '') {
            return [];
        }

        if (preg_match_all('/"codigo"\s*:\s*"\s*([A-Za-z]\d+)\s*"/i', $erroApi, $m) < 1) {
            preg_match_all('/\b(E\d{3,})\b/', $erroApi, $m);
        }

        $codes = [];
        foreach ($m[1] ?? [] as $code) {
            $codes[] = strtoupper($code);
        }

        return array_values(array_unique($codes));
    }

    public function isTransientApiOutage($error): bool
    {
        $message = $error instanceof \Throwable ? $error->getMessage() : (string) $error;
        $message = mb_strtolower(trim($message), 'UTF-8');
        if ($message === '') {
            return false;
        }

        // 503 só como número isolado: IDs de DPS e CNPJs no corpo da resposta podem conter "503".
        if (preg_match('/(?<!\d)503(?!\d)/', $message) === 1) {
            return true;
        }

        $transientPatterns = [
            'service unavailable',
            'the service is unavailable',
            'timeout',
            'timed out',
            'curl error 28',
            'failed to connect',
            'connection refused',
            'connection reset',
            'could not resolve host',
            'temporarily unavailable',
        ];

        foreach ($transientPatterns as $pattern) {
            if (strpos($message, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }

    public function isRetryable($error): bool
    {
        if ($error instanceof NfseValidationException) {
            return false;
        }

        $message = $error instanceof \Throwable ? $error->getMessage() : (string) $error;
        $message = mb_strtolower(trim($message), 'UTF-8');
        if ($message === '') {
            return true;
        }

        $nonRetryablePatterns = [
            '404 not found',
            'e2404',
            'não foi gerada uma nfs-e com o identificador de dps informado',
            'nao foi gerada uma nfs-e com o identificador de dps informado',
            'validação preventiva falhou',
            'não configurad',
            'nao configurad',
            'não informad',
            'nao informad',
            'inválid',
            'invalid',
            'desativad',
            'não encontrada',
            'nao encontrada',
            'não encontrado',
            'nao encontrado',
            'mínimo',
            'minimo',
            'máximo',
            'maximo',
            'diferentes',
            'mapeamento',
            'só pode',
            'so pode',
            'acesso negado',
            'sem chave',
            'sem id dps',
            'obrigatório',
            'obrigatorio',
            'rejeitad',
        ];

        foreach ($nonRetryablePatterns as $pattern) {
            if (strpos($message, $pattern) !== false) {
                return false;
            }
        }

        return true;
    }
}
