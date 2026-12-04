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
     * E0008: dhEmi posterior ao horário de processamento da SEFIN, recebido quando o relógio
     * dela está atrasado (o dhEmi já recua BrasiliaTime::FOLGA_DHEMI_SECONDS).
     */
    public const TEMPORARY_SEFIN_REJECTION_CODES = ['E0160', 'E0008'];

    /**
     * Descrição da rejeição temporária para o painel e o log, quando o código pede uma mais
     * específica que "rejeição temporária da SEFIN".
     */
    private const TEMPORARY_REJECTION_DESCRIPTIONS = [
        'E0008' => 'a SEFIN recusou o horário de emissão (relógio dela atrasado, E0008)',
    ];

    /** Descrição específica do código de rejeição temporária, ou null para usar a genérica. */
    public static function temporaryRejectionDescription(?string $code): ?string
    {
        return self::TEMPORARY_REJECTION_DESCRIPTIONS[strtoupper(trim((string) $code))] ?? null;
    }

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

    /**
     * Status HTTP de falha temporária da SEFIN numa consulta (GET da DPS ou da NFS-e).
     * Na consulta, um erro do servidor não diz nada sobre a nota: ela pode existir.
     */
    public const TEMPORARY_LOOKUP_HTTP_STATUSES = [500, 502, 503, 504];

    /**
     * A consulta de uma DPS ou NFS-e falhou por um problema temporário da SEFIN (HTTP 500, 502,
     * 503 ou 504, código E999, timeout ou falha de conexão)? Devolve o motivo curto para log e
     * mensagens (ex.: "HTTP 500", "E999") ou null quando o erro é uma resposta conclusiva
     * (ex.: 404/E2404) ou um erro local.
     *
     * Só para consultas: na emissão, 500 e E999 são resultado incerto (UncertainEmissionRecovery)
     * e 503/timeout seguem isTransientApiOutage().
     *
     * O status vem do código da exceção da API quando houver. No texto, o número só conta junto
     * da frase do status HTTP ("500 Internal Server Error", "resulted in a `502 ...", "HTTP 504"),
     * nunca como parte de IDs de DPS, chaves ou CNPJs.
     */
    public function temporaryLookupFailure(?string $message, ?string $rawResponse = null, ?int $httpStatus = null): ?string
    {
        if ($httpStatus !== null && in_array($httpStatus, self::TEMPORARY_LOOKUP_HTTP_STATUSES, true)) {
            return 'HTTP ' . $httpStatus;
        }

        $text = trim((string) $message . "\n" . (string) $rawResponse);
        if ($text === '') {
            return null;
        }

        if (preg_match('/\bE999\b/', $text) === 1) {
            return 'E999';
        }

        // Resposta da SEFIN com status 4xx (ex.: 404 da DPS não encontrada) é conclusiva.
        if ($httpStatus !== null && $httpStatus >= 400 && $httpStatus < 500) {
            return null;
        }

        $status = self::httpStatusInText($text);
        if ($status !== null && in_array($status, self::TEMPORARY_LOOKUP_HTTP_STATUSES, true)) {
            return 'HTTP ' . $status;
        }

        if ($this->isTransientApiOutage($message ?? '')) {
            return 'sem resposta da SEFIN';
        }

        return null;
    }

    /**
     * Status HTTP citado no texto do erro do Guzzle/SDK, só quando vem com o contexto de status:
     * "resulted in a `500 Internal Server Error` response", "HTTP/1.1 502", "HTTP 504" ou o número
     * seguido da frase padrão do status. Um número solto (ID, CNPJ, valor) não conta.
     */
    public static function httpStatusInText(string $text): ?int
    {
        $patterns = [
            '/resulted in an?\s+`?\s*([1-5]\d\d)(?!\d)/i',
            '/\bHTTP(?:\/\d(?:\.\d)?)?\s+([1-5]\d\d)(?!\d)/i',
            '/(?<![\d\/.\-])([1-5]\d\d)\s+(?:Internal Server Error|Bad Gateway|Service Unavailable|Gateway Time-?out)\b/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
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
