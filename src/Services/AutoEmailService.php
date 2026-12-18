<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Helpers\CorrelationIdGenerator;
use OpenNfse\Repositories\ConfigRepository;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\NotaRepository;
use OpenNfse\Repositories\WhmcsCustomerRepository;
use OpenNfse\Repositories\WhmcsInvoiceRepository;

/**
 * Envio automático do e-mail da NFS-e (XML e PDF), controlado por nota (chave de acesso).
 *
 * - onNotaEmitida(): ponto único de disparo, chamado pelo NfseService sempre que a nota passa a
 *   EMITIDA com chave (emissão pela fila ou direta, consulta pela fila, pelo cron ou manual).
 * - processRetries(): novas tentativas depois de falha, executadas pelo cron sob o lock do cron.
 *
 * Quem recebe: vale o custom field do cliente (auto_email_customfield_id) e, sem regra própria, a
 * configuração global (auto_send_nfse_email). Se a leitura do cliente falhar, o e-mail não sai, porque
 * o cliente pode ter pedido para não receber: a falha conta como tentativa e o cron decide de novo depois.
 *
 * Nenhum método lança exceção: uma falha de e-mail não pode derrubar a emissão nem mudar a fila.
 */
final class AutoEmailService
{
    private const RETRY_BATCH_LIMIT = 20;

    /** @var callable(int): void */
    private $sender;

    /** @var array<int, bool> existência do custom field, consultada uma vez por instância */
    private array $customFieldExists = [];

    /**
     * @param (callable(int): void)|null $sender envia o e-mail da fatura; padrão: InvoiceEmailService
     */
    public function __construct(?callable $sender = null)
    {
        $this->sender = $sender ?? static function (int $invoiceId): void {
            (new InvoiceEmailService())->sendToClient($invoiceId);
        };
    }

    /**
     * @param bool $logAlreadySent false na rede de segurança da fila (QUEUE_SKIP_ALREADY_EMITIDA), onde
     *        "já enviado para esta chave" é o resultado esperado e o log seria só ruído
     */
    public function onNotaEmitida(int $invoiceId, ?string $correlationId = null, bool $logAlreadySent = true): void
    {
        try {
            $correlationId = $this->resolveCorrelationId($invoiceId, $correlationId);
            $notaRepo = new NotaRepository();
            $logRepo = new LogRepository();
            $nota = $notaRepo->findByInvoiceId($invoiceId);
            $notaId = $nota ? (int) ($nota['id'] ?? 0) : 0;
            $chave = AutomaticEmailPolicy::chave($nota);

            $config = (new ConfigRepository())->get();
            // Com o e-mail já disparado ou a nota fora de EMITIDA, o valor do cliente não muda o resultado.
            $notaReason = AutomaticEmailPolicy::skipReason(true, $nota);
            try {
                $decision = $this->decideForInvoice($config, $invoiceId);
            } catch (\Throwable $e) {
                if ($notaReason === null) {
                    if ($notaRepo->claimAutomaticEmail($notaId, $chave)) {
                        $this->registerReadFailure($invoiceId, $notaId, $chave, 1, $e, $notaRepo, $logRepo, $correlationId);
                    }
                    return;
                }
                $decision = ['enabled' => true, 'reason' => '', 'unknown' => false];
            }
            if ($decision['unknown'] && $notaReason === null) {
                $this->logUnknownValue($invoiceId, $notaId, $logRepo, $correlationId);
            }

            $reason = AutomaticEmailPolicy::skipReason($decision['enabled'], $nota, $decision['reason']);
            if ($reason === null && !$notaRepo->claimAutomaticEmail($notaId, $chave)) {
                // Outro processo ganhou o claim (ou a nota mudou entre a leitura e o UPDATE).
                $reason = AutomaticEmailPolicy::skipReason(true, $notaRepo->findByInvoiceId($invoiceId))
                    ?? AutomaticEmailPolicy::SKIP_ALREADY_SENT;
            }

            if ($reason !== null) {
                if (!AutomaticEmailPolicy::shouldLogSkip($reason, $logAlreadySent)) {
                    return;
                }
                $this->logSkipped($invoiceId, $notaId, $chave, $reason, $logRepo, $correlationId);
                return;
            }

            $this->send($invoiceId, $notaId, $chave, 1, $notaRepo, $logRepo, $correlationId);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Executa as novas tentativas vencidas, até $limit por ciclo.
     *
     * Sem custom field configurado, a global desligada deixa tudo parado. Com o campo, a decisão é por
     * cliente: "Não enviar automaticamente" cancela a tentativa pendente; cliente que segue a global
     * desligada fica com ela parada. Nenhum dos dois conta no limite, e a busca segue para as próximas
     * notas, para não travar as tentativas dos outros clientes.
     */
    public function processRetries(int $limit = self::RETRY_BATCH_LIMIT): void
    {
        try {
            $config = (new ConfigRepository())->get();
            $perClient = self::customFieldId($config) > 0;
            if (!$perClient && !self::isGloballyEnabled($config)) {
                return;
            }

            $notaRepo = new NotaRepository();
            $logRepo = new LogRepository();
            $now = date('Y-m-d H:i:s');
            $limit = max(1, $limit);
            $attempts = 0;
            $seen = [];

            do {
                $newRows = 0;
                foreach ($notaRepo->findAutomaticEmailRetriesDue($now, $limit, array_values($seen)) as $row) {
                    $notaId = (int) ($row['id'] ?? 0);
                    if ($notaId <= 0 || isset($seen[$notaId])) {
                        continue;
                    }
                    $seen[$notaId] = $notaId;
                    $newRows++;

                    try {
                        $attempts += $this->processRetry($row, $config, $now, $notaRepo, $logRepo) ? 1 : 0;
                    } catch (\Throwable $e) {
                    }
                    if ($attempts >= $limit) {
                        return;
                    }
                }
            } while ($perClient && $newRows > 0);
        } catch (\Throwable $e) {
        }
    }

    /**
     * @return bool true quando a nota consumiu uma tentativa
     */
    private function processRetry(
        array $row,
        array $config,
        string $now,
        NotaRepository $notaRepo,
        LogRepository $logRepo
    ): bool {
        $invoiceId = (int) ($row['invoiceid'] ?? 0);
        $notaId = (int) ($row['id'] ?? 0);
        $chave = AutomaticEmailPolicy::chave($row);
        if ($invoiceId <= 0 || $chave === '') {
            return false;
        }

        $correlationId = CorrelationIdGenerator::generate($invoiceId);
        $readError = null;
        $decision = null;
        try {
            $decision = $this->decideForInvoice($config, $invoiceId);
        } catch (\Throwable $e) {
            $readError = $e;
        }

        if ($decision !== null && !$decision['enabled']) {
            if ($decision['reason'] === AutomaticEmailPolicy::SKIP_CLIENT_DISABLED) {
                $notaRepo->markAutomaticEmailFailed($notaId, $chave, null);
                $this->logSkipped($invoiceId, $notaId, $chave, $decision['reason'], $logRepo, $correlationId);
            }
            return false;
        }

        if (!$notaRepo->claimAutomaticEmailRetry($notaId, $chave, $now)) {
            return false;
        }

        $attempt = (int) ($row['email_automatico_tentativas'] ?? 0) + 1;
        if ($readError !== null) {
            $this->registerReadFailure(
                $invoiceId,
                $notaId,
                $chave,
                $attempt,
                $readError,
                $notaRepo,
                $logRepo,
                $correlationId
            );
            return true;
        }

        if ($decision['unknown']) {
            $this->logUnknownValue($invoiceId, $notaId, $logRepo, $correlationId);
        }
        $this->send($invoiceId, $notaId, $chave, $attempt, $notaRepo, $logRepo, $correlationId);

        return true;
    }

    private function send(
        int $invoiceId,
        int $notaId,
        string $chave,
        int $attempt,
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        string $correlationId
    ): void {
        try {
            ($this->sender)($invoiceId);
            $notaRepo->markAutomaticEmailSent($notaId, $chave);
            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_AUTO_SENT',
                json_encode(self::attemptContext($invoiceId, $chave, $attempt), JSON_UNESCAPED_UNICODE),
                null,
                $correlationId
            );
        } catch (\Throwable $e) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : 'Falha no envio automático da NFS-e.';
            $this->registerFailure($invoiceId, $notaId, $chave, $attempt, $message, $notaRepo, $logRepo, $correlationId);
        }
    }

    /** Não foi possível saber se o cliente recebe: nada é enviado e a tentativa é reagendada. */
    private function registerReadFailure(
        int $invoiceId,
        int $notaId,
        string $chave,
        int $attempt,
        \Throwable $error,
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        string $correlationId
    ): void {
        $message = trim('Falha ao ler a regra de e-mail do cliente; nada foi enviado. ' . $error->getMessage());
        $this->registerFailure($invoiceId, $notaId, $chave, $attempt, $message, $notaRepo, $logRepo, $correlationId);
    }

    private function registerFailure(
        int $invoiceId,
        int $notaId,
        string $chave,
        int $attempt,
        string $message,
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        string $correlationId
    ): void {
        $nextRetryAt = AutomaticEmailPolicy::nextRetryAt($attempt, time());
        try {
            $notaRepo->markAutomaticEmailFailed($notaId, $chave, $nextRetryAt);
        } catch (\Throwable $ignored) {
        }
        try {
            $context = self::attemptContext($invoiceId, $chave, $attempt) + ['proxima_tentativa_at' => $nextRetryAt];
            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_AUTO_ERROR',
                json_encode($context, JSON_UNESCAPED_UNICODE),
                $message,
                $correlationId
            );
        } catch (\Throwable $ignored) {
        }
    }

    private static function attemptContext(int $invoiceId, string $chave, int $attempt): array
    {
        return [
            'invoiceid' => $invoiceId,
            'chave_acesso' => $chave,
            'tentativa' => $attempt,
            'total_tentativas' => AutomaticEmailPolicy::TOTAL_ATTEMPTS,
        ];
    }

    private function logSkipped(
        int $invoiceId,
        int $notaId,
        string $chave,
        string $reason,
        LogRepository $logRepo,
        string $correlationId
    ): void {
        $logRepo->insert(
            $notaId > 0 ? $notaId : null,
            'EMAIL_NFSE_AUTO_SKIPPED',
            json_encode(
                ['invoiceid' => $invoiceId, 'chave_acesso' => $chave, 'motivo' => $reason],
                JSON_UNESCAPED_UNICODE
            ),
            null,
            $correlationId
        );
    }

    /** O valor não vai para o log: um campo escolhido por engano pode guardar dado pessoal. */
    private function logUnknownValue(
        int $invoiceId,
        int $notaId,
        LogRepository $logRepo,
        string $correlationId
    ): void {
        try {
            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_AUTO_WARNING',
                json_encode(['invoiceid' => $invoiceId], JSON_UNESCAPED_UNICODE),
                AutomaticEmailPolicy::MSG_CUSTOMFIELD_UNKNOWN,
                $correlationId
            );
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * @return array{enabled: bool, reason: string, unknown: bool}
     * @throws \Throwable quando o custom field do cliente não pode ser lido
     */
    private function decideForInvoice(array $config, int $invoiceId): array
    {
        $value = null;
        $customFieldId = self::customFieldId($config);
        if ($customFieldId > 0) {
            $customerRepo = new WhmcsCustomerRepository();
            $this->customFieldExists[$customFieldId] ??= $customerRepo->clientCustomFieldExists($customFieldId);
            // Campo apagado no WHMCS: segue a global, sem log; o aviso fica na tela de Configurações.
            if ($this->customFieldExists[$customFieldId]) {
                $userId = (int) ((new WhmcsInvoiceRepository())->getInvoice($invoiceId)['userid'] ?? 0);
                if ($userId <= 0) {
                    throw new NfseModuleException('Cliente da fatura não encontrado.');
                }
                $value = $customerRepo->getCustomFieldValue($userId, $customFieldId);
            }
        }

        return AutomaticEmailPolicy::decide(self::isGloballyEnabled($config), $value);
    }

    private static function customFieldId(array $config): int
    {
        return (int) ($config['auto_email_customfield_id'] ?? 0);
    }

    private static function isGloballyEnabled(array $config): bool
    {
        return (string) ($config['auto_send_nfse_email'] ?? '0') === '1';
    }

    private function resolveCorrelationId(int $invoiceId, ?string $correlationId): string
    {
        $correlationId = trim((string) $correlationId);
        return $correlationId !== '' ? $correlationId : CorrelationIdGenerator::generate($invoiceId);
    }
}
