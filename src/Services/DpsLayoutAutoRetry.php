<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Dto\EmitirResult;
use OpenNfse\Exceptions\NfseValidationException;

/**
 * Envio da DPS com detecção do leiaute no modo Automático.
 *
 * Se a SEFIN recusa a DPS com E1235 de leiaute (ver DpsLayoutService::layoutRejectionHint),
 * o leiaute que ela espera fica gravado para o ambiente e o emissor, e a MESMA DPS (mesmo
 * id_dps) é reenviada uma única vez no outro leiaute. Uma DPS recusada pelo schema não vira
 * NFS-e nem gasta o número, então o id pode ser reaproveitado. Se o reenvio também falhar,
 * vale a rejeição normal do reenvio, sem nova troca.
 *
 * A recusa da versao (TVerNFSe) também conta: em homologação a DPS 1.00/1.01 recusada
 * passa para a 1.02 (pacote 20261208), e a 1.02 recusada volta para a 1.01. Em produção
 * só a volta da 1.02 é aprendida (ver DpsLayoutService::expectedLayoutFromRejection).
 *
 * Nada muda no modo forçado (pre_nt009/nt009/nt009_v102) nem em E1235 de valor.
 */
final class DpsLayoutAutoRetry
{
    public const LOG_DETECTED = 'DPS_LEIAUTE_DETECTADO';
    public const LOG_RETRY_SKIPPED = 'DPS_LEIAUTE_REENVIO_IGNORADO';

    /**
     * @param callable(array, bool): array{dps: object, result: EmitirResult} $send envia a DPS montada
     *        com a configuração recebida; o bool diz se é o reenvio (que reaproveita o id_dps).
     *        O array devolvido pode trazer outras chaves, que voltam como estão.
     * @param callable(string): void $saveDetected grava o novo valor da coluna DpsLayoutService::CONFIG_DETECTED
     * @param callable(string, array): void $log tipo e dados do log
     * @return array<string, mixed> o retorno do último $send, mais config (a usada no último envio),
     *         retried (bool), firstLayout e firstError (só com retried)
     */
    public static function send(
        array $config,
        callable $send,
        callable $saveDetected,
        callable $log,
        ?\DateTimeInterface $now = null
    ): array {
        $first = $send($config, false);
        $first['config'] = $config;
        $first['retried'] = false;

        /** @var EmitirResult $result */
        $result = $first['result'];
        if ($result->success || !DpsLayoutService::isAutomatic($config)) {
            return $first;
        }

        $sent = DpsLayoutService::layoutFromDps($first['dps']);
        $errorText = trim((string) $result->errorMessage . "\n" . (string) $result->rawResponse);
        $expected = DpsLayoutService::expectedLayoutFromRejection(
            $errorText,
            $sent,
            (string) ($config['environment'] ?? 'homologacao')
        );
        if ($expected === null) {
            return $first;
        }

        $now = $now ?? new \DateTimeImmutable('now');
        $column = DpsLayoutService::detectedColumnWith($config, $expected, $sent, $now);
        $retryConfig = $config;
        $retryConfig[DpsLayoutService::CONFIG_DETECTED] = $column;

        $saved = true;
        try {
            $saveDetected($column);
        } catch (\Throwable $e) {
            // Sem gravar, o reenvio ainda usa o leiaute certo; a próxima nota detecta de novo.
            $saved = false;
        }
        $log(self::LOG_DETECTED, [
            'environment' => (string) ($config['environment'] ?? ''),
            'leiaute_recusado' => $sent,
            'leiaute_detectado' => $expected,
            'gravado' => $saved,
        ]);

        try {
            $second = $send($retryConfig, true);
        } catch (NfseValidationException $e) {
            // Ex.: CNPJ alfanumérico no leiaute anterior. Fica a rejeição do primeiro envio.
            $log(self::LOG_RETRY_SKIPPED, ['leiaute' => $expected, 'motivo' => $e->getMessage()]);

            return $first;
        }

        $second['config'] = $retryConfig;
        $second['retried'] = true;
        $second['firstLayout'] = $sent;
        $second['firstError'] = $result->errorMessage ?? $result->rawResponse;

        return $second;
    }

    /**
     * Prefixo do erro_api quando o reenvio no outro leiaute também falhou.
     * $retryLayout é o leiaute do reenvio; sem ele, vale o outro leiaute de produção.
     */
    public static function retryFailedPrefix(string $firstLayout, ?string $retryLayout = null): string
    {
        return sprintf(
            'A SEFIN recusou o leiaute %s (E1235) e o reenvio automático da mesma DPS no leiaute %s também falhou.',
            DpsLayoutService::layoutLabel($firstLayout),
            DpsLayoutService::layoutLabel($retryLayout ?? DpsLayoutService::otherLayout($firstLayout))
        );
    }
}
