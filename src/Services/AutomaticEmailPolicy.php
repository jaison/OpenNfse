<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Regras puras (sem banco) do envio automático do e-mail da NFS-e.
 * O controle é por nota: o e-mail automático sai uma vez para cada chave de acesso.
 */
final class AutomaticEmailPolicy
{
    public const SKIP_CONFIG_DISABLED = 'config_desligada';
    public const SKIP_CLIENT_DISABLED = 'cliente_nao_recebe';
    public const SKIP_ALREADY_SENT = 'ja_enviado_para_chave';
    public const SKIP_NOT_EMITIDA = 'nota_nao_emitida';
    public const SKIP_NO_KEY = 'nota_sem_chave';

    // Opções do custom field do cliente (auto_email_customfield_id).
    public const CF_NAO_CONFIGURADO = 'Não configurado';
    public const CF_ENVIAR = 'Enviar automaticamente';
    public const CF_NAO_ENVIAR = 'Não enviar automaticamente';

    public const MSG_CUSTOMFIELD_MISSING = 'O custom field configurado para o envio automático por e-mail não existe '
        . 'mais; a regra por cliente está sendo ignorada.';
    public const MSG_CUSTOMFIELD_UNKNOWN = 'Valor desconhecido no custom field de envio automático por e-mail; '
        . 'tratado como "' . self::CF_NAO_CONFIGURADO . '".';

    // Espera antes de cada nova tentativa depois de uma falha (15 min, 1 h, 6 h).
    public const RETRY_DELAYS_SECONDS = [900, 3600, 21600];

    // Novas tentativas automáticas depois da primeira.
    public const MAX_RETRIES = 3;

    // Total de tentativas automáticas: a primeira mais as novas tentativas.
    public const TOTAL_ATTEMPTS = self::MAX_RETRIES + 1;

    /**
     * Opções do custom field e a decisão de cada uma (null = segue a configuração global).
     *
     * @return array<string, bool|null>
     */
    public static function customFieldOptions(): array
    {
        return [
            self::CF_NAO_CONFIGURADO => null,
            self::CF_ENVIAR => true,
            self::CF_NAO_ENVIAR => false,
        ];
    }

    /**
     * Decide se o cliente recebe o e-mail automático: vale o custom field e, sem regra própria, a global.
     * O texto é comparado sem diferenciar maiúsculas, acentos nem espaços extras.
     *
     * @param string|null $customFieldValue null quando o campo não é usado, não existe ou não tem valor
     * @return array{enabled: bool, reason: string, unknown: bool} reason só vale com enabled = false
     */
    public static function decide(bool $globalEnabled, ?string $customFieldValue): array
    {
        $value = EmissionPolicyService::normalizeText((string) $customFieldValue);
        $unknown = $value !== '';
        $choice = null;
        foreach (self::customFieldOptions() as $option => $optionChoice) {
            if ($value === EmissionPolicyService::normalizeText($option)) {
                $unknown = false;
                $choice = $optionChoice;
                break;
            }
        }

        return [
            'enabled' => $choice ?? $globalEnabled,
            'reason' => $choice === false ? self::SKIP_CLIENT_DISABLED : self::SKIP_CONFIG_DISABLED,
            'unknown' => $unknown,
        ];
    }

    public static function chave(?array $nota): string
    {
        return $nota ? trim((string) ($nota['chave_acesso'] ?? '')) : '';
    }

    public static function isEmitidaComChave(?array $nota): bool
    {
        return $nota !== null
            && trim((string) ($nota['status'] ?? '')) === 'EMITIDA'
            && self::chave($nota) !== '';
    }

    /**
     * A nota passou a EMITIDA com chave nesta operação: antes não estava EMITIDA com a mesma chave.
     * Cobre a emissão, a consulta que conclui uma nota PROCESSANDO e a recuperação da chave de
     * uma nota EMITIDA sem chave. Consultar de novo uma nota já emitida não é transição.
     */
    public static function isEmissionTransition(?array $before, ?array $after): bool
    {
        if (!self::isEmitidaComChave($after)) {
            return false;
        }

        return !self::isEmitidaComChave($before) || self::chave($before) !== self::chave($after);
    }

    /**
     * Motivo para não disparar o e-mail automático, ou null quando o disparo pode seguir para o claim.
     *
     * @param string $disabledReason motivo devolvido quando $enabled é false (ver decide())
     */
    public static function skipReason(
        bool $enabled,
        ?array $nota,
        string $disabledReason = self::SKIP_CONFIG_DISABLED
    ): ?string {
        if (!$enabled) {
            return $disabledReason;
        }

        if ($nota === null || trim((string) ($nota['status'] ?? '')) !== 'EMITIDA') {
            return self::SKIP_NOT_EMITIDA;
        }

        $chave = self::chave($nota);
        if ($chave === '') {
            return self::SKIP_NO_KEY;
        }

        if (self::alreadyClaimedForKey($nota, $chave)) {
            return self::SKIP_ALREADY_SENT;
        }

        return null;
    }

    /**
     * Só vira log EMAIL_NFSE_AUTO_SKIPPED quando o envio está ligado e houve tentativa real de disparo,
     * ou quando o custom field do cliente impede o envio.
     * Com a opção global desligada (padrão), não há log: seria uma linha a mais por emissão.
     * $logAlreadySent = false omite também o "já enviado para esta chave" (rede de segurança da fila).
     */
    public static function shouldLogSkip(string $reason, bool $logAlreadySent = true): bool
    {
        if ($reason === self::SKIP_CONFIG_DISABLED) {
            return false;
        }

        return $logAlreadySent || $reason !== self::SKIP_ALREADY_SENT;
    }

    /**
     * O e-mail automático já foi disparado para esta chave (enviado, em envio ou falho).
     * A mesma regra está no WHERE do claim atômico (NotaRepository::claimAutomaticEmail).
     */
    public static function alreadyClaimedForKey(array $nota, string $chave): bool
    {
        $chaveEnviada = trim((string) ($nota['email_automatico_chave'] ?? ''));
        return $chave !== '' && $chaveEnviada === $chave;
    }

    /**
     * Quando fazer a próxima tentativa depois de uma falha, ou null quando as tentativas acabaram.
     *
     * @param int $attemptsMade tentativas já feitas, contando a que acabou de falhar
     */
    public static function nextRetryAt(int $attemptsMade, int $now): ?string
    {
        if ($attemptsMade < 1 || $attemptsMade > self::MAX_RETRIES) {
            return null;
        }

        return date('Y-m-d H:i:s', $now + self::RETRY_DELAYS_SECONDS[$attemptsMade - 1]);
    }
}
