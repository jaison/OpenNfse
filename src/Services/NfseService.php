<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Api\NfsePhpSdkAdapter;
use OpenNfse\Api\SdkAdapterInterface;
use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Helpers\CorrelationIdGenerator;
use OpenNfse\Helpers\DocumentoFiscal;
use OpenNfse\Helpers\NfseXmlExtractor;
use OpenNfse\Module;
use OpenNfse\Repositories\ConfigRepository;
use OpenNfse\Repositories\FiscalHistoryRepository;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\NotaRepository;
use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Repositories\SequenceRepository;
use OpenNfse\Repositories\WhmcsCustomerRepository;
use OpenNfse\Repositories\WhmcsInvoiceRepository;

final class NfseService
{
    private const MAX_E2404_REEMIT_ATTEMPTS = 2;

    public const LOG_CONSULTA_FALHA_TEMPORARIA = 'CONSULTA_FALHA_TEMPORARIA';

    private ?AutoEmailTrigger $emailTrigger;

    /** Motivo da falha temporária da SEFIN na última consultarStatus() (ex.: "HTTP 500"), ou null. */
    private ?string $consultaFalhaTemporaria = null;

    /** Adaptador da consulta de status; null usa o NfsePhpSdkAdapter (os testes injetam um falso). */
    private ?SdkAdapterInterface $consultaAdapter;

    public function __construct(?AutoEmailTrigger $emailTrigger = null, ?SdkAdapterInterface $consultaAdapter = null)
    {
        $this->emailTrigger = $emailTrigger;
        $this->consultaAdapter = $consultaAdapter;
    }

    public function emitir(int $invoiceId, ?string $correlationId = null, array $options = []): void
    {
        $this->ensureMigrated();
        $correlationId = $correlationId ?: CorrelationIdGenerator::generate($invoiceId);

        // O e-mail automático é avaliado depois de liberar o lock da fatura, mesmo se a emissão lançar exceção.
        $this->emailTrigger()->aroundEmission(
            $invoiceId,
            $correlationId,
            function (callable $markStarted) use ($invoiceId, $correlationId, $options): void {
                $this->emitirComLockDaFatura($invoiceId, $correlationId, $options, $markStarted);
            },
            static fn (): ?array => (new NotaRepository())->findByInvoiceId($invoiceId)
        );
    }

    private function emailTrigger(): AutoEmailTrigger
    {
        return $this->emailTrigger ??= new AutoEmailTrigger();
    }

    /**
     * @param callable(?array): void $markStarted avisa que a emissão começou, com a nota lida sob o lock
     */
    private function emitirComLockDaFatura(
        int $invoiceId,
        string $correlationId,
        array $options,
        callable $markStarted
    ): void {
        // Lock por fatura: impede duas emissões simultâneas (e dois nDPS) para a mesma fatura.
        $lock = new InvoiceLockService();
        if (!$lock->acquire($invoiceId)) {
            (new LogRepository())->insert(
                null,
                'EMISSAO_LOCK_BUSY',
                json_encode(['invoiceid' => $invoiceId], JSON_UNESCAPED_UNICODE),
                InvoiceLockService::BUSY_MESSAGE,
                $correlationId
            );
            throw new NfseModuleException(InvoiceLockService::BUSY_MESSAGE);
        }

        try {
            // Revalida o status com o lock em mãos: outro processo pode ter emitido antes.
            $notaAtual = (new NotaRepository())->findByInvoiceId($invoiceId);
            $blockReason = $this->emissionBlockReason($notaAtual, trim((string) ($options['reuse_id_dps'] ?? '')));
            if ($blockReason !== null) {
                (new LogRepository())->insert(
                    $notaAtual ? (int) ($notaAtual['id'] ?? 0) : null,
                    'EMISSAO_BLOCKED_STATUS',
                    json_encode(
                        ['invoiceid' => $invoiceId, 'status' => $notaAtual['status'] ?? null],
                        JSON_UNESCAPED_UNICODE
                    ),
                    $blockReason,
                    $correlationId
                );
                throw new NfseModuleException($blockReason);
            }

            $markStarted($notaAtual);
            $this->emitirComLock($invoiceId, $correlationId, $options);
        } finally {
            $lock->release($invoiceId);
        }
    }

    /**
     * Decide, já com o lock da fatura, se a emissão pode seguir. Retorna o motivo do bloqueio ou null.
     * As mensagens não usam termos de erro definitivo, para a fila tratar o bloqueio como transitório
     * e reavaliar a nota no próximo ciclo.
     */
    private function emissionBlockReason(?array $nota, string $reuseIdDps): ?string
    {
        if (!$nota) {
            return null;
        }

        $status = trim((string) ($nota['status'] ?? ''));
        $idDps = trim((string) ($nota['id_dps'] ?? ''));

        if ($status === 'EMITIDA') {
            return 'A fatura já possui NFS-e emitida. Nova emissão bloqueada.';
        }

        if ($reuseIdDps !== '') {
            if ($status !== 'PROCESSANDO' || $idDps !== $reuseIdDps) {
                return 'A DPS desta fatura mudou durante o reenvio (esperada ' . $reuseIdDps
                    . '). Reenvio cancelado; consulte o status da nota.';
            }

            return null;
        }

        if ($status === 'PROCESSANDO') {
            return 'Já existe DPS em processamento para esta fatura'
                . ($idDps !== '' ? ' (' . $idDps . ')' : '')
                . '. Consulte o status em vez de emitir de novo.';
        }

        return null;
    }

    private function emitirComLock(int $invoiceId, string $correlationId, array $options): void
    {
        $config = (new ConfigRepository())->get();
        if (empty($config)) {
            throw new NfseModuleException('Configuração do módulo não encontrada.');
        }

        $invoiceRepo = new WhmcsInvoiceRepository();
        $customerRepo = new WhmcsCustomerRepository();
        $notaRepo = new NotaRepository();
        $logRepo = new LogRepository();
        $reuseIdDps = trim((string) ($options['reuse_id_dps'] ?? ''));
        $preserveE2404RetryCounter = (bool) ($options['preserve_e2404_retry_counter'] ?? false);

        $invoice = $invoiceRepo->getInvoice($invoiceId);
        $allowUnpaid = (bool) ($options['allow_unpaid'] ?? false);
        $eligibility = (new EmissionEligibilityService())->check($invoice, $allowUnpaid);
        if ($eligibility !== null) {
            switch ($eligibility['reason']) {
                case EmissionEligibilityService::SKIP_NOT_PAID:
                    $logRepo->insert(
                        null,
                        'EMISSAO_SKIP_NOT_PAID',
                        json_encode(['invoiceid' => $invoiceId, 'status' => $eligibility['status']], JSON_UNESCAPED_UNICODE),
                        null,
                        $correlationId
                    );
                    throw new NfseModuleException('A emissão só pode ser solicitada quando a fatura estiver como Paid.');
                case EmissionEligibilityService::SKIP_CREDIT_PAYMENT:
                    $logRepo->insert(
                        null,
                        'EMISSAO_SKIP_CREDIT_PAYMENT',
                        json_encode(['invoiceid' => $invoiceId, 'paymentmethod' => $eligibility['paymentMethod'], 'credit' => $eligibility['credit']], JSON_UNESCAPED_UNICODE),
                        null,
                        $correlationId
                    );
                    throw new NfseModuleException('A emissão está desativada quando a fatura é paga com crédito.');
                case EmissionEligibilityService::SKIP_GATEWAY_DISABLED:
                    $logRepo->insert(
                        null,
                        'EMISSAO_SKIP_GATEWAY_DISABLED',
                        json_encode(['invoiceid' => $invoiceId, 'paymentmethod' => $eligibility['paymentMethod']], JSON_UNESCAPED_UNICODE),
                        null,
                        $correlationId
                    );
                    throw new NfseModuleException('Emissão desativada para o gateway de pagamento desta fatura.');
                case EmissionEligibilityService::SKIP_ZERO_VALUE:
                    $logRepo->insert(
                        null,
                        'EMISSAO_SKIP_ZERO_VALUE',
                        json_encode(['invoiceid' => $invoiceId, 'total' => $eligibility['total'] ?? 0.0], JSON_UNESCAPED_UNICODE),
                        null,
                        $correlationId
                    );
                    throw new NfseModuleException('Fatura com valor zero: não há serviço a declarar na NFS-e.');
            }
        }
        $items = $invoiceRepo->getItems($invoiceId);
        // Agregadora de Mass Pay: a nota cobre só as filhas sem nota. Recalculado aqui (fila, manual e
        // reemissão), porque uma filha pode ter ganhado nota depois do enfileiramento.
        $nfseValue = (new NfseValueResolver())->resolve($invoice, $items);
        $massPayBlock = EmissionPolicyService::massPayBlock($nfseValue);
        if ($massPayBlock !== null) {
            $logRepo->insert(
                null,
                'EMISSAO_SKIP_POLICY',
                json_encode([
                    'invoiceid' => $invoiceId,
                    'motivo' => $massPayBlock[0],
                    'excluded_children' => $nfseValue['excluded_children'],
                ], JSON_UNESCAPED_UNICODE),
                null,
                $correlationId
            );
            throw new NfseModuleException($massPayBlock[1]);
        }
        if ($nfseValue['partial']) {
            $logRepo->insert(
                null,
                'MASS_PAY_PARTIAL',
                json_encode([
                    'invoiceid' => $invoiceId,
                    'valor' => $nfseValue['value'],
                    'excluded_children' => $nfseValue['excluded_children'],
                ], JSON_UNESCAPED_UNICODE),
                null,
                $correlationId
            );
        }
        $userId = (int) ($invoice['userid'] ?? 0);
        $client = $customerRepo->getClient($userId);

        (new EmissionPreValidationService())->validate($config, $invoice, $items, $client);

        $country = strtoupper(trim((string) ($client['country'] ?? '')));
        if ($country === '') {
            throw new NfseModuleException('País do tomador não informado.');
        }

        $tomadorCpfCnpj = '';
        if ($country === 'BR') {
            $tomadorFieldId = (int) ($config['tomador_cpfcnpj_customfield_id'] ?? 0);
            if ($tomadorFieldId <= 0) {
                throw new NfseModuleException('Custom Field ID do CPF/CNPJ do tomador não configurado.');
            }
            $tomadorCpfCnpj = $customerRepo->getCpfCnpjFromCustomField($userId, $tomadorFieldId);
        }
        $client = (new TomadorBairroService())->withCustomFieldBairro($config, $client, $customerRepo);

        // DPS anterior com resultado incerto: confere na SEFIN antes de gastar um número novo.
        $notaAnterior = $notaRepo->findByInvoiceId($invoiceId);
        if (!$this->previousDpsAllowsNewEmission(
            $invoiceId,
            $userId,
            $config,
            $invoice,
            $items,
            $client,
            $tomadorCpfCnpj,
            $notaAnterior,
            $reuseIdDps,
            $logRepo,
            $correlationId
        )) {
            return;
        }

        [$numeroDps, $reuseIdDps] = $this->resolveDpsNumber($config, $notaAnterior, $reuseIdDps, $logRepo, $correlationId);

        $idDps = null;
        $notaId = null;
        $sdkConfig = null;
        $adapter = new NfsePhpSdkAdapter();

        // Envia a DPS montada com $sendConfig. No reenvio pelo outro leiaute (DpsLayoutAutoRetry),
        // a DPS é a mesma (mesmo número e id_dps), só o leiaute muda.
        $send = function (
            array $sendConfig,
            bool $isRetry
        ) use (
            &$idDps,
            &$notaId,
            &$sdkConfig,
            $config,
            $adapter,
            $invoiceId,
            $userId,
            $invoice,
            $items,
            $client,
            $tomadorCpfCnpj,
            $numeroDps,
            $reuseIdDps,
            $preserveE2404RetryCounter,
            $notaRepo,
            $logRepo,
            $correlationId
        ): array {
            if ($isRetry && ($idDps === null || $idDps === '')) {
                throw new NfseValidationException('DPS sem identificador: reenvio no outro leiaute cancelado.');
            }
            $forcedIdDps = $isRetry ? $idDps : ($reuseIdDps !== '' ? $reuseIdDps : null);
            $dps = (new DpsBuilderService())->build($sendConfig, $invoice, $items, $client, $tomadorCpfCnpj, $numeroDps, $forcedIdDps);

            if (!$isRetry) {
                $idDps = property_exists($dps, 'infDps') && $dps->infDps && property_exists($dps->infDps, 'id')
                    ? (string) $dps->infDps->id
                    : null;

                $this->preserveCancellationBeforeReemission($notaRepo->findByInvoiceId($invoiceId));
                $notaRepo->upsert($this->buildProcessingUpsertData($invoiceId, $userId, $idDps, $preserveE2404RetryCounter));

                $nota = $notaRepo->findByInvoiceId($invoiceId);
                $notaId = $nota ? (int) $nota['id'] : null;
            }

            $requestPayload = $this->safeSerializeDps($dps);
            $requestPayload['_configSnapshot'] = [
                'prestador_informar_im' => $sendConfig['prestador_informar_im'] ?? null,
                'inscricao_municipal' => $sendConfig['inscricao_municipal'] ?? null,
            ];
            // Mesmo pacote de esquemas no XML do log e no envio.
            $schemaDps = DpsLayoutService::schemaForDps($dps);
            if (class_exists(\Nfse\Xml\DpsXmlBuilder::class) && $dps instanceof \Nfse\Dto\Nfse\DpsData) {
                $requestPayload['_dpsXml'] = (new \Nfse\Xml\DpsXmlBuilder($schemaDps))->build($dps);
            }
            $logRepo->insert($notaId, 'EMISSAO_REQUEST', json_encode($requestPayload, JSON_UNESCAPED_UNICODE), null, $correlationId);

            $sdkConfig ??= $this->buildSdkConfig($config);
            $result = $adapter->emitir($sdkConfig, $dps, $schemaDps);
            if (!$result->success) {
                $logRepo->insert($notaId, 'EMISSAO_RESPONSE', null, $result->rawResponse ?? $result->errorMessage, $correlationId);
            }

            return ['dps' => $dps, 'result' => $result, 'requestPayload' => $requestPayload];
        };

        $sent = DpsLayoutAutoRetry::send(
            $config,
            $send,
            static function (string $column): void {
                (new ConfigRepository())->save([DpsLayoutService::CONFIG_DETECTED => $column]);
            },
            static function (string $tipo, array $data) use ($logRepo, &$notaId, $correlationId): void {
                $logRepo->insert($notaId, $tipo, json_encode($data, JSON_UNESCAPED_UNICODE), null, $correlationId);
            }
        );
        $dps = $sent['dps'];
        $result = $sent['result'];
        $requestPayload = $sent['requestPayload'];

        if (!$result->success) {
            $errorClassifier = new QueueErrorClassifierService();
            $isTransientOutage = $errorClassifier->isTransientApiOutage($result->errorMessage ?? $result->rawResponse ?? '');
            $status = $isTransientOutage
                ? 'PROCESSANDO'
                : ($result->errorType === 'tech' ? 'ERRO' : 'REJEITADA');
            $erroApi = $result->errorMessage;
            $layoutEnviado = DpsLayoutService::layoutFromDps($dps);
            $layoutHint = DpsLayoutService::layoutRejectionHint(
                (string) ($erroApi ?? $result->rawResponse ?? ''),
                $layoutEnviado,
                (string) ($config['environment'] ?? 'homologacao')
            );
            if ($layoutHint !== null) {
                $erroApi = $layoutHint . ' Detalhe: ' . (string) $erroApi;
            }
            if ($sent['retried']) {
                $erroApi = DpsLayoutAutoRetry::retryFailedPrefix((string) $sent['firstLayout'], $layoutEnviado) . ' ' . (string) $erroApi;
            }

            $apiText = $result->errorMessage ?? $result->rawResponse ?? null;
            if ($idDps !== null && DuplicateDpsRecovery::isDuplicateDpsError($apiText)) {
                $recovery = $this->recoverDuplicateDps($adapter, $sdkConfig, $logRepo, $notaId, $idDps, $requestPayload['_dpsXml'] ?? null, $correlationId);
                if (isset($recovery['nfseXml'])) {
                    $this->registrarEmissao($invoiceId, $userId, $config, $notaId, $idDps, $recovery['chave'], $recovery['nfseXml'], $logRepo, $correlationId, 'e0014');
                    return;
                }
                $erroApi = DuplicateDpsRecovery::unresolvedMessage($idDps, $recovery['reason'], (string) $erroApi);
            } elseif ($idDps !== null && UncertainEmissionRecovery::isUncertain($result->errorMessage, $result->rawResponse, $result->httpStatus)) {
                $recovery = $this->recoverUncertainEmission(
                    $adapter,
                    $sdkConfig,
                    $logRepo,
                    $notaId,
                    $idDps,
                    $requestPayload['_dpsXml'] ?? null,
                    $correlationId,
                    (string) $erroApi
                );
                if ($recovery['decision'] === UncertainEmissionRecovery::STATUS_EMITIDA) {
                    $this->registrarEmissao($invoiceId, $userId, $config, $notaId, $idDps, $recovery['chave'], $recovery['nfseXml'], $logRepo, $correlationId, 'e999');
                    return;
                }
                $status = $recovery['decision'] === UncertainEmissionRecovery::STATUS_REJEITADA ? 'REJEITADA' : 'PROCESSANDO';
                $erroApi = $recovery['erroApi'];
            }

            $notaRepo->upsert([
                'invoiceid' => $invoiceId,
                'userid' => $userId,
                'status' => $status,
                'erro_api' => $erroApi,
                'id_dps' => $idDps,
                'protocolo' => $idDps,
            ]);
            return;
        }

        $logRepo->insert($notaId, 'EMISSAO_RESPONSE', null, $result->nfseXml ?? 'OK', $correlationId);
        $this->registrarEmissao($invoiceId, $userId, $config, $notaId, $result->idDps, $result->chaveAcesso, $result->nfseXml, $logRepo, $correlationId, 'runtime');
    }

    /**
     * Número da DPS e id_dps a reaproveitar ('' para id novo). Sem reuse_id_dps explícito,
     * a reemissão de nota com recusa certa reaproveita o número da DPS anterior; nos outros
     * casos o número sai da sequência.
     *
     * @return array{0: int, 1: string}
     */
    private function resolveDpsNumber(array $config, ?array $nota, string $reuseIdDps, LogRepository $logRepo, string $correlationId): array
    {
        if ($reuseIdDps === '') {
            $reuseIdDps = $this->sameDpsForReemission($config, $nota, $logRepo, $correlationId) ?? '';
        }

        if ($reuseIdDps !== '') {
            $numeroDps = $this->extractDpsSequenceNumber($reuseIdDps);
            if ($numeroDps === null) {
                throw new NfseModuleException('ID DPS inválido para reemissão controlada após E2404.');
            }

            return [$numeroDps, $reuseIdDps];
        }

        return [
            (new SequenceRepository())->next(
                (string) $config['environment'],
                (string) $config['cnpj_emissor'],
                (string) $config['serie_dps']
            ),
            '',
        ];
    }

    /**
     * Reemissão de nota com recusa certa: o id_dps a reaproveitar (ver SameDpsReemission), ou
     * null para seguir com número novo. Ao reaproveitar, registra REEMISSAO_MESMA_DPS.
     */
    private function sameDpsForReemission(array $config, ?array $nota, LogRepository $logRepo, string $correlationId): ?string
    {
        $candidate = SameDpsReemission::candidate($nota, $config);
        if ($candidate === null) {
            return null;
        }

        $notaId = (int) ($nota['id'] ?? 0);
        $requestLog = $logRepo->latestRequestContaining($notaId, 'EMISSAO_REQUEST', $candidate);
        $idDps = SameDpsReemission::idToReuse($nota, $config, $requestLog);
        if ($idDps === null) {
            return null;
        }

        $logRepo->insert(
            $notaId > 0 ? $notaId : null,
            SameDpsReemission::LOG_REUSED,
            json_encode([
                'invoiceid' => (int) ($nota['invoiceid'] ?? 0),
                'id_dps' => $idDps,
                'status_anterior' => (string) ($nota['status'] ?? ''),
            ], JSON_UNESCAPED_UNICODE),
            null,
            $correlationId
        );

        return $idDps;
    }

    /**
     * Ver PreviousDpsCheck. Retorna false quando a NFS-e da DPS anterior foi registrada e
     * nenhuma DPS nova deve ser enviada.
     */
    private function previousDpsAllowsNewEmission(
        int $invoiceId,
        int $userId,
        array $config,
        array $invoice,
        array $items,
        array $client,
        string $tomadorCpfCnpj,
        ?array $nota,
        string $reuseIdDps,
        LogRepository $logRepo,
        string $correlationId
    ): bool {
        if (!PreviousDpsCheck::needsCheck($nota, $reuseIdDps)) {
            return true;
        }

        $idAnterior = trim((string) $nota['id_dps']);
        $numeroAnterior = $this->extractDpsSequenceNumber($idAnterior);
        if ($numeroAnterior === null || preg_match('/^(?:DPS)?' . DocumentoFiscal::ID_DPS_CORPO_REGEX . '$/', $idAnterior) !== 1) {
            // ID fora do padrão não pode existir na SEFIN.
            return true;
        }

        // A DPS anterior remontada com os dados atuais, só para conferir tomador e valor.
        $dpsAnterior = (new DpsBuilderService())->build($config, $invoice, $items, $client, $tomadorCpfCnpj, $numeroAnterior, $idAnterior);
        $dpsXml = (new \Nfse\Xml\DpsXmlBuilder(DpsLayoutService::schemaForDps($dpsAnterior)))->build($dpsAnterior);

        $notaId = isset($nota['id']) ? (int) $nota['id'] : null;
        $notaRepo = new NotaRepository();

        return PreviousDpsCheck::resolve(
            new NfsePhpSdkAdapter(),
            $this->buildSdkConfig($config),
            $idAnterior,
            $dpsXml,
            function (string $chave, string $nfseXml) use ($invoiceId, $userId, $config, $notaId, $idAnterior, $logRepo, $correlationId): void {
                $this->registrarEmissao($invoiceId, $userId, $config, $notaId, $idAnterior, $chave, $nfseXml, $logRepo, $correlationId, PreviousDpsCheck::ORIGEM);
            },
            static function (string $tipo, array $request, array $response) use ($logRepo, $notaId, $correlationId): void {
                $logRepo->insert(
                    $notaId,
                    $tipo,
                    json_encode($request, JSON_UNESCAPED_UNICODE),
                    json_encode($response, JSON_UNESCAPED_UNICODE),
                    $correlationId
                );
            },
            static function (string $mensagem) use ($notaRepo, $invoiceId, $userId): void {
                $notaRepo->upsert([
                    'invoiceid' => $invoiceId,
                    'userid' => $userId,
                    'erro_api' => $mensagem,
                ]);
            }
        );
    }

    /**
     * E0014: procura a NFS-e já autorizada para esta DPS e confere se é desta fatura.
     *
     * @return array{chave: string, nfseXml: string}|array{reason: string}
     */
    private function recoverDuplicateDps(
        NfsePhpSdkAdapter $adapter,
        array $sdkConfig,
        LogRepository $logRepo,
        ?int $notaId,
        string $idDps,
        ?string $dpsXml,
        string $correlationId
    ): array {
        $outcome = $this->findDuplicateDpsNfse($adapter, $sdkConfig, $idDps, $dpsXml);
        $logRepo->insert(
            $notaId,
            DuplicateDpsRecovery::LOG_TYPE,
            json_encode(['idDps' => $idDps], JSON_UNESCAPED_UNICODE),
            json_encode(
                isset($outcome['chave'])
                    ? ['vinculada' => true, 'chaveAcesso' => $outcome['chave']]
                    : ['vinculada' => false, 'motivo' => $outcome['reason']],
                JSON_UNESCAPED_UNICODE
            ),
            $correlationId
        );

        return $outcome;
    }

    /**
     * E999 ou HTTP 500: a NFS-e pode já existir. Confere como no E0014.
     *
     * @return array{decision: string, chave?: string, nfseXml?: string, erroApi?: string}
     */
    private function recoverUncertainEmission(
        NfsePhpSdkAdapter $adapter,
        array $sdkConfig,
        LogRepository $logRepo,
        ?int $notaId,
        string $idDps,
        ?string $dpsXml,
        string $correlationId,
        string $apiError
    ): array {
        $outcome = $this->findDuplicateDpsNfse($adapter, $sdkConfig, $idDps, $dpsXml);
        $decision = UncertainEmissionRecovery::statusFor($outcome);
        $logRepo->insert(
            $notaId,
            UncertainEmissionRecovery::LOG_TYPE,
            json_encode(['idDps' => $idDps], JSON_UNESCAPED_UNICODE),
            json_encode(
                $decision === UncertainEmissionRecovery::STATUS_EMITIDA
                    ? ['vinculada' => true, 'chaveAcesso' => $outcome['chave']]
                    : ['vinculada' => false, 'decisao' => $decision, 'motivo' => $outcome['reason'] ?? null],
                JSON_UNESCAPED_UNICODE
            ),
            $correlationId
        );

        if ($decision === UncertainEmissionRecovery::STATUS_EMITIDA) {
            return [
                'decision' => $decision,
                'chave' => (string) $outcome['chave'],
                'nfseXml' => (string) $outcome['nfseXml'],
            ];
        }

        return [
            'decision' => $decision,
            'erroApi' => $decision === UncertainEmissionRecovery::STATUS_REJEITADA
                ? DuplicateDpsRecovery::unresolvedMessage($idDps, (string) ($outcome['reason'] ?? ''), $apiError)
                : UncertainEmissionRecovery::PENDING_MESSAGE,
        ];
    }

    /**
     * @return array{chave: string, nfseXml: string}|array{reason: string}
     */
    private function findDuplicateDpsNfse(NfsePhpSdkAdapter $adapter, array $sdkConfig, string $idDps, ?string $dpsXml): array
    {
        $outcome = DuplicateDpsRecovery::lookup($adapter, $sdkConfig, $idDps, $dpsXml);
        unset($outcome['dps']);

        return $outcome;
    }

    /**
     * Grava a NFS-e autorizada: XML, nota EMITIDA, histórico fiscal e observação na fatura.
     */
    private function registrarEmissao(
        int $invoiceId,
        int $userId,
        array $config,
        ?int $notaId,
        ?string $idDps,
        ?string $chaveAcesso,
        ?string $nfseXml,
        LogRepository $logRepo,
        string $correlationId,
        string $origem
    ): void {
        $notaRepo = new NotaRepository();

        $xmlPath = null;
        $numeroNf = null;
        $competencia = null;
        $emitidaEm = null;
        if ($nfseXml) {
            $numeroNf = NfseXmlExtractor::extractNumeroNfse($nfseXml);
            $competencia = NfseXmlExtractor::extractCompetencia($nfseXml);
            $emitidaEm = NfseXmlExtractor::extractEmitidaEm($nfseXml);
            $xmlPath = (new StorageService())->saveXml(
                $invoiceId,
                $nfseXml,
                $numeroNf,
                $emitidaEm,
                (string) ($config['environment'] ?? ''),
                (string) ($config['serie_dps'] ?? '')
            );
        }

        $notaRepo->upsert([
            'invoiceid' => $invoiceId,
            'userid' => $userId,
            'status' => 'EMITIDA',
            'protocolo' => $idDps,
            'chave_acesso' => $chaveAcesso,
            'xml_path' => $xmlPath,
            'numero_nf' => $numeroNf,
            'competencia' => $competencia,
            'emitida_em' => $emitidaEm,
            'erro_api' => null,
            'e2404_reemit_attempts' => 0,
        ]);
        $notaAtual = $notaRepo->findByInvoiceId($invoiceId);
        if ($notaAtual !== null) {
            (new FiscalHistoryRepository())->recordEmission($notaAtual, $origem);
        }
        $this->resolvePreviousQueueErrors($invoiceId, $notaId, $logRepo, $correlationId);

        (new InvoiceHistoryService())->appendEmission(
            $invoiceId,
            $numeroNf,
            $chaveAcesso !== null ? (string) $chaveAcesso : null
        );
    }

    /**
     * Dados do início da emissão. A linha é uma por fatura: a nova DPS zera o cancelamento da nota
     * anterior, que fica preservado no histórico fiscal.
     */
    private function buildProcessingUpsertData(int $invoiceId, int $userId, ?string $idDps, bool $preserveE2404RetryCounter): array
    {
        $data = [
            'invoiceid' => $invoiceId,
            'userid' => $userId,
            'id_dps' => $idDps,
            'protocolo' => $idDps,
            'numero_nf' => null,
            'competencia' => null,
            'chave_acesso' => null,
            'xml_path' => null,
            'status' => 'PROCESSANDO',
            'erro_api' => null,
            'cancelado_em' => null,
            'cancel_xml_path' => null,
            'cancel_codigo_motivo' => null,
            'cancel_motivo' => null,
            'cancel_descricao' => null,
            'cancel_erro' => null,
        ];
        if (!$preserveE2404RetryCounter) {
            $data['e2404_reemit_attempts'] = 0;
        }

        return $data;
    }

    /**
     * Antes de a reemissão limpar a linha, garante a nota cancelada no histórico fiscal
     * (instalações com histórico incompleto). Só vale para status CANCELADA: em outro status,
     * os campos de cancelamento são de tentativa que falhou ou não pertencem à chave da linha.
     */
    private function preserveCancellationBeforeReemission(?array $notaAnterior): void
    {
        if ($notaAnterior === null || strtoupper(trim((string) ($notaAnterior['status'] ?? ''))) !== 'CANCELADA') {
            return;
        }

        (new FiscalHistoryRepository())->ensureCancellationRecorded($notaAnterior, 'runtime');
    }

    /**
     * Motivo curto (ex.: "HTTP 500", "E999") quando a última consultarStatus() não teve resposta
     * conclusiva porque a SEFIN falhou temporariamente. A nota ficou como estava; null quando a
     * consulta respondeu (ou não chegou a consultar).
     */
    public function consultaFalhaTemporaria(): ?string
    {
        return $this->consultaFalhaTemporaria;
    }

    public function consultarStatus(int $invoiceId, ?string $correlationId = null): void
    {
        $this->consultaFalhaTemporaria = null;
        $this->ensureMigrated();
        $correlationId = $correlationId ?: CorrelationIdGenerator::generate($invoiceId);

        $config = (new ConfigRepository())->get();
        if (empty($config)) {
            throw new NfseModuleException('Configuração do módulo não encontrada.');
        }

        $notaRepo = new NotaRepository();
        $logRepo = new LogRepository();
        $nota = $notaRepo->findByInvoiceId($invoiceId);
        if (!$nota) {
            throw new NfseModuleException('Nota não encontrada para esta fatura.');
        }
        // O e-mail automático é avaliado ao fim da consulta, mesmo se ela lançar exceção. Quando a consulta
        // reenvia a DPS por emitir() (503 ou E2404), quem dispara é a emissão.
        $this->emailTrigger()->aroundConsulta(
            $invoiceId,
            $correlationId,
            $nota,
            function () use ($invoiceId, $correlationId, $config, $notaRepo, $logRepo, $nota): void {
                $notaId = (int) $nota['id'];
                if ($this->shouldRetryEmissionAfterTransientOutage($nota)) {
                    $this->retryEmissionAfterTransientOutage(
                        $notaRepo,
                        $logRepo,
                        $nota,
                        $invoiceId,
                        $notaId,
                        $correlationId
                    );
                    return;
                }

                $this->consultarStatusSemEmail($invoiceId, $correlationId, $config, $notaRepo, $logRepo, $nota);
            },
            static fn (): ?array => (new NotaRepository())->findByInvoiceId($invoiceId)
        );
    }

    /**
     * Consulta a nota na API e atualiza o registro local. O e-mail automático fica com consultarStatus().
     */
    private function consultarStatusSemEmail(
        int $invoiceId,
        string $correlationId,
        array $config,
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        array $nota
    ): void {
        $notaId = (int) $nota['id'];
        $statusBefore = (string) ($nota['status'] ?? '');
        $errorBefore = (string) ($nota['erro_api'] ?? '');

        $sdkConfig = $this->buildSdkConfig($config);
        $adapter = $this->consultaAdapter ?? new NfsePhpSdkAdapter();

        $chave = $nota['chave_acesso'] ?? null;
        if ($chave) {
            $resp = $adapter->consultarNfse($sdkConfig, (string) $chave);
            $logRepo->insert($notaId, 'CONSULTA_NFSE', json_encode(['chaveAcesso' => $chave], JSON_UNESCAPED_UNICODE), $resp->nfseXml ?? $resp->errorMessage, $correlationId);
            if ($resp->found && $resp->nfseXml) {
                $numeroNf = NfseXmlExtractor::extractNumeroNfse($resp->nfseXml);
                $competencia = NfseXmlExtractor::extractCompetencia($resp->nfseXml);
                $emitidaEm = NfseXmlExtractor::extractEmitidaEm($resp->nfseXml);
                $xmlPath = (new StorageService())->saveXml(
                    $invoiceId,
                    $resp->nfseXml,
                    $numeroNf,
                    $emitidaEm,
                    (string) ($config['environment'] ?? ''),
                    (string) ($config['serie_dps'] ?? '')
                );
                $update = [
                    'invoiceid' => $invoiceId,
                    'userid' => (int) $nota['userid'],
                    'status' => (string) ($nota['status'] ?? '') === 'CANCELADA' ? 'CANCELADA' : 'EMITIDA',
                    'xml_path' => $xmlPath,
                    'numero_nf' => $numeroNf,
                    'competencia' => $competencia,
                    'erro_api' => null,
                    'e2404_reemit_attempts' => 0,
                ];
                if ((string) ($nota['emitida_em'] ?? '') === '') {
                    if ($emitidaEm !== null) {
                        $update['emitida_em'] = $emitidaEm;
                    }
                }
                $notaRepo->upsert($update, ['touch_last_status_checked_at' => true]);
                $notaAtual = $notaRepo->findByInvoiceId($invoiceId);
                if ($notaAtual !== null) {
                    (new FiscalHistoryRepository())->recordEmission($notaAtual, 'consulta');
                }
                $statusAfter = (string) ($update['status'] ?? $statusBefore);
                if ($statusAfter === 'EMITIDA') {
                    $this->resolvePreviousQueueErrors($invoiceId, $notaId, $logRepo, $correlationId);
                }
                if ($statusAfter !== $statusBefore) {
                    $this->logConsultaStatus($logRepo, $notaId, $invoiceId, $statusBefore, $statusAfter, 'status_atualizado', $correlationId);
                }
                // A emissão confirmada pela consulta (ex.: PROCESSANDO após timeout) também vai para as
                // observações da fatura. Nota que já estava EMITIDA recebeu a linha em emitir().
                if ($statusAfter === 'EMITIDA' && $statusBefore !== 'EMITIDA') {
                    (new InvoiceHistoryService())->appendEmission($invoiceId, $numeroNf, (string) $chave);
                }
            } elseif ($resp->errorMessage) {
                if ($this->handleTemporaryConsultaFailure(
                    $notaRepo,
                    $logRepo,
                    $nota,
                    $invoiceId,
                    'nfse',
                    $resp->errorMessage,
                    $resp->rawResponse,
                    $resp->httpStatus,
                    $correlationId
                )) {
                    return;
                }
                if ($resp->apiError) {
                    // Resposta conclusiva da SEFIN para a chave (ex.: 4xx): fica só no log CONSULTA_NFSE,
                    // sem mudar a nota, como quando a SDK escondia esses erros da consulta por chave.
                    return;
                }
                $errorMessage = $this->shouldKeepExistingErrorTimestamp($statusBefore, $errorBefore, $resp->errorMessage)
                    ? $errorBefore
                    : $resp->errorMessage;
                $notaRepo->upsert([
                    'invoiceid' => $invoiceId,
                    'userid' => (int) $nota['userid'],
                    'status' => 'ERRO',
                    'erro_api' => $errorMessage,
                ], ['touch_last_status_checked_at' => true]);
            }
            return;
        }

        $idDps = $nota['id_dps'] ?? null;
        if (!$idDps) {
            throw new NfseModuleException('Nota sem chave e sem ID DPS para consulta.');
        }

        $resp = $adapter->consultarDps($sdkConfig, (string) $idDps);
        $logRepo->insert(
            $notaId,
            'CONSULTA_DPS',
            json_encode(['idDps' => $idDps], JSON_UNESCAPED_UNICODE),
            json_encode([
                'chaveAcesso' => $resp->chaveAcesso,
                'erro' => $resp->errorMessage,
                'idDpsConsultado' => $resp->idDpsConsultado,
                'httpStatus' => $resp->httpStatus,
            ], JSON_UNESCAPED_UNICODE),
            $correlationId
        );

        if ($resp->found && $resp->chaveAcesso) {
            $update = [
                'invoiceid' => $invoiceId,
                'userid' => (int) $nota['userid'],
                'chave_acesso' => $resp->chaveAcesso,
                'erro_api' => null,
                'e2404_reemit_attempts' => 0,
            ];
            if ((string) ($nota['status'] ?? '') !== 'EMITIDA') {
                $update['status'] = 'PROCESSANDO';
            }
            $notaRepo->upsert($update, ['touch_last_status_checked_at' => true]);
            $notaAtual = $notaRepo->findByInvoiceId($invoiceId);
            if ($notaAtual !== null) {
                if ((string) ($notaAtual['status'] ?? '') === 'EMITIDA') {
                    (new FiscalHistoryRepository())->recordEmission($notaAtual, 'consulta');
                } else {
                    (new FiscalHistoryRepository())->recordSnapshot($notaAtual, 'consulta');
                }
            }
            if ($statusBefore !== 'PROCESSANDO') {
                $this->logConsultaStatus(
                    $logRepo,
                    $notaId,
                    $invoiceId,
                    $statusBefore,
                    (string) ($update['status'] ?? $statusBefore),
                    'chave_localizada',
                    $correlationId
                );
            }
        } elseif ($resp->errorMessage) {
            if ($this->handleTemporaryConsultaFailure(
                $notaRepo,
                $logRepo,
                $nota,
                $invoiceId,
                'dps',
                $resp->errorMessage,
                $resp->rawResponse,
                $resp->httpStatus,
                $correlationId
            )) {
                return;
            } elseif ($this->attemptE2404SameDpsReemit($notaRepo, $logRepo, $nota, $invoiceId, $notaId, $resp->errorMessage, $correlationId)) {
                return;
            } else {
                $errorMessage = $this->shouldKeepExistingErrorTimestamp($statusBefore, $errorBefore, $resp->errorMessage)
                    ? $errorBefore
                    : $resp->errorMessage;
                $notaRepo->upsert([
                    'invoiceid' => $invoiceId,
                    'userid' => (int) $nota['userid'],
                    'status' => 'ERRO',
                    'erro_api' => $errorMessage,
                ], ['touch_last_status_checked_at' => true]);
            }
        }
    }

    public function cancelarNfse(int $invoiceId, string $codigoMotivo, string $motivo, string $descricao, ?string $correlationId = null): void
    {
        $this->ensureMigrated();
        $correlationId = $correlationId ?: CorrelationIdGenerator::generate($invoiceId);

        $codigoMotivo = trim($codigoMotivo);
        if ($codigoMotivo === '3') {
            $codigoMotivo = '9';
        }
        if (!in_array($codigoMotivo, ['1', '2', '9'], true)) {
            throw new NfseModuleException('Código do motivo de cancelamento inválido.');
        }

        $config = (new ConfigRepository())->get();
        if (empty($config)) {
            throw new NfseModuleException('Configuração do módulo não encontrada.');
        }

        $notaRepo = new NotaRepository();
        $logRepo = new LogRepository();
        $nota = $notaRepo->findByInvoiceId($invoiceId);
        if (!$nota) {
            throw new NfseModuleException('Nota não encontrada para esta fatura.');
        }
        $notaId = (int) $nota['id'];

        if ((string) ($nota['status'] ?? '') !== 'EMITIDA') {
            throw new NfseModuleException('Cancelamento disponível apenas quando o status está EMITIDA.');
        }

        $chave = (string) ($nota['chave_acesso'] ?? '');
        if ($chave === '') {
            throw new NfseModuleException('Chave de acesso não encontrada para cancelamento.');
        }

        $cnpjAutor = DocumentoFiscal::normalizar((string) ($config['cnpj_emissor'] ?? ''));
        if (!DocumentoFiscal::ehCnpj($cnpjAutor)) {
            throw new NfseModuleException('CNPJ do emissor inválido para cancelamento.');
        }

        $tpAmb = ($config['environment'] ?? 'homologacao') === 'producao' ? 1 : 2;

        if (!class_exists(\Nfse\Dto\Nfse\PedRegEventoData::class)) {
            throw new NfseModuleException('SDK nfse-nacional/nfse-php não encontrada para cancelamento.');
        }

        $xDesc = 'Cancelamento de NFS-e';
        $xMotivo = trim($descricao);
        if ($xMotivo === '') {
            $xMotivo = trim($motivo);
        } elseif (trim($motivo) !== '') {
            $xMotivo = trim($motivo) . ' - ' . $xMotivo;
        }
        if (mb_strlen($xMotivo, 'UTF-8') < 15) {
            throw new NfseModuleException('Motivo do cancelamento inválido (mínimo 15 caracteres).');
        }
        if (mb_strlen($xMotivo, 'UTF-8') > 255) {
            throw new NfseModuleException('Motivo do cancelamento inválido (máximo 255 caracteres).');
        }

        $evento = new \Nfse\Dto\Nfse\PedRegEventoData([
            'versao' => self::versaoEvento($config),
            'infPedReg' => [
                'tpAmb' => $tpAmb,
                'verAplic' => 'WHMCS-NFSE-ADDON',
                'dhEvento' => date('c'),
                'chNFSe' => $chave,
                'cnpjAutor' => $cnpjAutor,
                'tipoEvento' => '101101',
                'e101101' => [
                    'xDesc' => $xDesc,
                    'cMotivo' => $codigoMotivo,
                    'xMotivo' => $xMotivo,
                ],
            ],
        ]);

        $payload = [
            'invoiceid' => $invoiceId,
            'chaveAcesso' => $chave,
            'cMotivo' => $codigoMotivo,
            'xMotivo' => $xMotivo,
            'xDesc' => $xDesc,
        ];
        if (class_exists(\Nfse\Xml\EventosXmlBuilder::class)) {
            $payload['_eventoXml'] = (new \Nfse\Xml\EventosXmlBuilder())->buildPedRegEvento($evento);
        }
        $logRepo->insert($notaId, 'CANCELAMENTO_REQUEST', json_encode($payload, JSON_UNESCAPED_UNICODE), null, $correlationId);

        $sdkConfig = $this->buildSdkConfig($config);
        $adapter = new NfsePhpSdkAdapter();
        $result = $adapter->cancelarNfse($sdkConfig, $evento);

        if (!$result->success) {
            $notaRepo->upsert([
                'invoiceid' => $invoiceId,
                'userid' => (int) $nota['userid'],
                'cancelado_em' => null,
                'cancel_codigo_motivo' => $codigoMotivo,
                'cancel_motivo' => $xMotivo,
                'cancel_descricao' => $xDesc,
                'cancel_erro' => $result->errorMessage,
            ]);
            $logRepo->insert($notaId, 'CANCELAMENTO_RESPONSE', null, $result->rawResponse ?? $result->errorMessage, $correlationId);
            throw new NfseModuleException('Falha ao cancelar NFS-e: ' . $result->errorMessage);
        }

        $canceladoEm = date('Y-m-d H:i:s');
        $cancelamentoXmlPath = null;
        $cancelamentoXml = $this->decodeCancelamentoXmlPayload((string) ($result->eventoXmlGZipB64 ?? ''));
        if ($cancelamentoXml !== null) {
            $cancelamentoXmlPath = (new StorageService())->saveCancelamentoXml(
                $invoiceId,
                $cancelamentoXml,
                (string) ($nota['numero_nf'] ?? ''),
                $canceladoEm,
                (string) ($config['environment'] ?? ''),
                (string) ($config['serie_dps'] ?? '')
            );
        }

        $notaRepo->upsert([
            'invoiceid' => $invoiceId,
            'userid' => (int) $nota['userid'],
            'status' => 'CANCELADA',
            'cancelado_em' => $canceladoEm,
            'cancel_xml_path' => $cancelamentoXmlPath,
            'cancel_codigo_motivo' => $codigoMotivo,
            'cancel_motivo' => $xMotivo,
            'cancel_descricao' => $xDesc,
            'cancel_erro' => null,
        ]);
        $notaAtual = $notaRepo->findByInvoiceId($invoiceId);
        if ($notaAtual !== null) {
            (new FiscalHistoryRepository())->recordCancellation($notaAtual, 'runtime');
        }
        $cancelResponsePayload = [
            'cancelamento_xml_path' => $cancelamentoXmlPath,
            'eventoXmlGZipB64' => $result->eventoXmlGZipB64,
        ];
        $logRepo->insert($notaId, 'CANCELAMENTO_RESPONSE', null, json_encode($cancelResponsePayload, JSON_UNESCAPED_UNICODE), $correlationId);
        (new InvoiceHistoryService())->appendCancellation($invoiceId, $xMotivo);
    }

    public function consultarChaveAcessoPorIdDps(string $idDps): ?string
    {
        $this->ensureMigrated();

        $idDps = trim($idDps);
        if ($idDps === '') {
            throw new NfseModuleException('ID DPS inválido para consulta.');
        }

        $config = (new ConfigRepository())->get();
        if (empty($config)) {
            throw new NfseModuleException('Configuração do módulo não encontrada.');
        }

        $sdkConfig = $this->buildSdkConfig($config);
        $adapter = new NfsePhpSdkAdapter();
        $resp = $adapter->consultarDps($sdkConfig, $idDps);
        if ($resp->found && $resp->chaveAcesso) {
            return trim((string) $resp->chaveAcesso);
        }

        if ($resp->errorMessage) {
            if ((new QueueErrorClassifierService())->temporaryLookupFailure($resp->errorMessage, $resp->rawResponse, $resp->httpStatus) !== null) {
                throw new NfseModuleException('A consulta da DPS ainda está indisponível no ambiente nacional. Tente novamente em alguns minutos.');
            }

            throw new NfseModuleException('Falha ao consultar DPS para obter a chave de acesso: ' . $resp->errorMessage);
        }

        return null;
    }

    public function cancelarNfseOrfaPorXmlPath(string $xmlPath, string $codigoMotivo, string $motivo, string $descricao, ?string $correlationId = null): void
    {
        $this->ensureMigrated();

        $normalizedPath = $this->normalizeStorageRelativePath($xmlPath);
        if ($normalizedPath === '') {
            throw new NfseModuleException('XML órfão inválido para cancelamento.');
        }

        $config = (new ConfigRepository())->get();
        if (empty($config)) {
            throw new NfseModuleException('Configuração do módulo não encontrada.');
        }

        $storage = new StorageService();
        $absolutePath = $storage->resolveAbsolutePath($normalizedPath);
        $xml = @file_get_contents($absolutePath);
        if (!is_string($xml) || trim($xml) === '') {
            throw new NfseModuleException('Não foi possível ler o XML órfão selecionado.');
        }

        $chave = trim((string) (NfseXmlExtractor::resolveChaveAcesso($xml) ?? ''));
        $historyRepo = new FiscalHistoryRepository();
        $historyEmission = $historyRepo->findLatestEmissionByXmlPathOrChave($normalizedPath, $chave !== '' ? $chave : null) ?? [];
        $idDps = trim((string) (($historyEmission['id_dps'] ?? '') !== '' ? $historyEmission['id_dps'] : (NfseXmlExtractor::extractIdDps($xml) ?? '')));
        if ($chave === '' && $idDps !== '') {
            $chave = trim((string) ($this->consultarChaveAcessoPorIdDps($idDps) ?? ''));
        }
        if ($chave === '') {
            throw new NfseModuleException('Chave de acesso não encontrada no XML órfão e a DPS ainda não retornou a chave.');
        }
        if ($historyRepo->hasCancellationByChave($chave)) {
            throw new NfseModuleException('Esta NFS-e órfã já possui cancelamento registrado no histórico.');
        }
        if (empty($historyEmission)) {
            $historyEmission = $historyRepo->findLatestEmissionByXmlPathOrChave($normalizedPath, $chave) ?? [];
        }
        $invoiceId = (int) ($historyEmission['invoiceid'] ?? $this->extractInvoiceIdFromXmlFilename(basename($absolutePath)));
        if ($invoiceId <= 0) {
            throw new NfseModuleException('Não foi possível identificar a invoice do XML órfão.');
        }

        $correlationId = $correlationId ?: CorrelationIdGenerator::generate($invoiceId);
        $numeroNf = trim((string) (($historyEmission['numero_nf'] ?? '') !== '' ? $historyEmission['numero_nf'] : (NfseXmlExtractor::extractNumeroNfse($xml) ?? '')));
        $emitidaEm = trim((string) (($historyEmission['emitida_em'] ?? '') !== '' ? $historyEmission['emitida_em'] : (NfseXmlExtractor::extractEmitidaEm($xml) ?? '')));
        $notaId = (int) ($historyEmission['nota_id'] ?? 0) ?: null;
        $userId = (int) ($historyEmission['userid'] ?? 0);
        $logRepo = new LogRepository();

        $codigoMotivo = trim($codigoMotivo);
        if ($codigoMotivo === '3') {
            $codigoMotivo = '9';
        }
        if (!in_array($codigoMotivo, ['1', '2', '9'], true)) {
            throw new NfseModuleException('Código do motivo de cancelamento inválido.');
        }

        $cnpjAutor = DocumentoFiscal::normalizar((string) ($config['cnpj_emissor'] ?? ''));
        if (!DocumentoFiscal::ehCnpj($cnpjAutor)) {
            throw new NfseModuleException('CNPJ do emissor inválido para cancelamento.');
        }

        $tpAmb = ($config['environment'] ?? 'homologacao') === 'producao' ? 1 : 2;

        if (!class_exists(\Nfse\Dto\Nfse\PedRegEventoData::class)) {
            throw new NfseModuleException('SDK nfse-nacional/nfse-php não encontrada para cancelamento.');
        }

        $xDesc = 'Cancelamento de NFS-e';
        $xMotivo = trim($descricao);
        if ($xMotivo === '') {
            $xMotivo = trim($motivo);
        } elseif (trim($motivo) !== '') {
            $xMotivo = trim($motivo) . ' - ' . $xMotivo;
        }
        if (mb_strlen($xMotivo, 'UTF-8') < 15) {
            throw new NfseModuleException('Motivo do cancelamento inválido (mínimo 15 caracteres).');
        }
        if (mb_strlen($xMotivo, 'UTF-8') > 255) {
            throw new NfseModuleException('Motivo do cancelamento inválido (máximo 255 caracteres).');
        }

        $evento = new \Nfse\Dto\Nfse\PedRegEventoData([
            'versao' => self::versaoEvento($config),
            'infPedReg' => [
                'tpAmb' => $tpAmb,
                'verAplic' => 'WHMCS-NFSE-ADDON',
                'dhEvento' => date('c'),
                'chNFSe' => $chave,
                'cnpjAutor' => $cnpjAutor,
                'tipoEvento' => '101101',
                'e101101' => [
                    'xDesc' => $xDesc,
                    'cMotivo' => $codigoMotivo,
                    'xMotivo' => $xMotivo,
                ],
            ],
        ]);

        $payload = [
            'invoiceid' => $invoiceId,
            'xml_path' => $normalizedPath,
            'chaveAcesso' => $chave,
            'cMotivo' => $codigoMotivo,
            'xMotivo' => $xMotivo,
            'xDesc' => $xDesc,
        ];
        if (class_exists(\Nfse\Xml\EventosXmlBuilder::class)) {
            $payload['_eventoXml'] = (new \Nfse\Xml\EventosXmlBuilder())->buildPedRegEvento($evento);
        }
        $logRepo->insert($notaId, 'CANCELAMENTO_ORFAO_REQUEST', json_encode($payload, JSON_UNESCAPED_UNICODE), null, $correlationId);

        $sdkConfig = $this->buildSdkConfig($config);
        $adapter = new NfsePhpSdkAdapter();
        $result = $adapter->cancelarNfse($sdkConfig, $evento);
        if (!$result->success) {
            $logRepo->insert($notaId, 'CANCELAMENTO_ORFAO_RESPONSE', null, $result->rawResponse ?? $result->errorMessage, $correlationId);
            throw new NfseModuleException('Falha ao cancelar NFS-e órfã: ' . $result->errorMessage);
        }

        $canceladoEm = date('Y-m-d H:i:s');
        $cancelamentoXmlPath = null;
        $cancelamentoXml = $this->decodeCancelamentoXmlPayload((string) ($result->eventoXmlGZipB64 ?? ''));
        if ($cancelamentoXml !== null) {
            $cancelamentoXmlPath = $storage->saveCancelamentoXml(
                $invoiceId,
                $cancelamentoXml,
                $numeroNf !== '' ? $numeroNf : null,
                $canceladoEm,
                (string) ($config['environment'] ?? ''),
                (string) ($config['serie_dps'] ?? '')
            );
        }

        $historyRepo->recordCancellation([
            'id' => $notaId,
            'invoiceid' => $invoiceId,
            'userid' => $userId,
            'status' => 'CANCELADA',
            'numero_nf' => $numeroNf,
            'protocolo' => $historyEmission['protocolo'] ?? null,
            'id_dps' => $idDps !== '' ? $idDps : ($historyEmission['id_dps'] ?? null),
            'chave_acesso' => $chave,
            'xml_path' => $historyEmission['xml_path'] ?? $normalizedPath,
            'cancel_xml_path' => $cancelamentoXmlPath,
            'competencia' => $historyEmission['competencia'] ?? null,
            'emitida_em' => $emitidaEm !== '' ? $emitidaEm : ($historyEmission['emitida_em'] ?? null),
            'cancelado_em' => $canceladoEm,
            'cancel_codigo_motivo' => $codigoMotivo,
            'cancel_motivo' => $xMotivo,
            'cancel_descricao' => $xDesc,
            'cancel_erro' => null,
        ], 'runtime_orphan');

        $cancelResponsePayload = [
            'xml_path' => $normalizedPath,
            'cancelamento_xml_path' => $cancelamentoXmlPath,
            'eventoXmlGZipB64' => $result->eventoXmlGZipB64,
        ];
        $logRepo->insert($notaId, 'CANCELAMENTO_ORFAO_RESPONSE', null, json_encode($cancelResponsePayload, JSON_UNESCAPED_UNICODE), $correlationId);
        (new InvoiceHistoryService())->appendCancellation($invoiceId, $xMotivo, $chave);
    }

    /**
     * Resultado da consulta de status que muda a nota. Vai só para o log do addon: as observações
     * da fatura (visíveis ao cliente) recebem apenas emissão e cancelamento.
     */
    private function logConsultaStatus(
        LogRepository $logRepo,
        int $notaId,
        int $invoiceId,
        string $statusBefore,
        string $statusAfter,
        string $evento,
        string $correlationId
    ): void {
        try {
            $logRepo->insert(
                $notaId > 0 ? $notaId : null,
                'CONSULTA_STATUS_ATUALIZADO',
                json_encode([
                    'invoiceid' => $invoiceId,
                    'evento' => $evento,
                    'status_antes' => $statusBefore,
                    'status_depois' => $statusAfter,
                ], JSON_UNESCAPED_UNICODE),
                null,
                $correlationId
            );
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * versao do pedido de evento pelo leiaute em vigor no ambiente, e não
     * pelo da nota: a SEFIN valida o evento pelo pacote que aceita hoje (a
     * produção restrita recusa 1.00/1.01 desde 08/12/2026, inclusive para
     * notas emitidas antes em 1.01). Fora do leiaute 1.02 continua 1.01.
     */
    private static function versaoEvento(array $config): string
    {
        return DpsLayoutService::versaoEvento((new DpsLayoutService())->effectiveLayout($config));
    }

    private function buildSdkConfig(array $config): array
    {
        $crypto = new CryptoService();
        $password = $crypto->decrypt((string) $config['certificate_password_enc']);

        $ambiente = ($config['environment'] ?? 'homologacao') === 'producao'
            ? \Nfse\Enums\TipoAmbiente::Producao
            : \Nfse\Enums\TipoAmbiente::Homologacao;

        return [
            'ambiente' => $ambiente,
            'certificatePath' => (string) $config['certificate_path'],
            'certificatePassword' => $password,
            'codigoMunicipio' => (string) ($config['codigo_ibge'] ?? null),
        ];
    }

    private function safeSerializeDps(object $dps): array
    {
        if (method_exists($dps, 'toArray')) {
            return (array) $dps->toArray();
        }
        return json_decode(json_encode($dps, JSON_UNESCAPED_UNICODE), true) ?: [];
    }

    private function decodeCancelamentoXmlPayload(string $payload): ?string
    {
        $payload = trim($payload);
        if ($payload === '') {
            return null;
        }

        if (strpos($payload, '<') === 0) {
            return $payload;
        }

        $binary = base64_decode($payload, true);
        if ($binary === false || $binary === '') {
            return null;
        }

        $candidates = [$binary];
        if (function_exists('gzdecode')) {
            $decoded = @gzdecode($binary);
            if (is_string($decoded) && $decoded !== '') {
                $candidates[] = $decoded;
            }
        }
        if (function_exists('gzuncompress')) {
            $decoded = @gzuncompress($binary);
            if (is_string($decoded) && $decoded !== '') {
                $candidates[] = $decoded;
            }
        }
        if (function_exists('gzinflate')) {
            $decoded = @gzinflate($binary);
            if (is_string($decoded) && $decoded !== '') {
                $candidates[] = $decoded;
            }
        }

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '' && strpos($candidate, '<') === 0) {
                return $candidate;
            }
        }

        return null;
    }

    private function ensureMigrated(): void
    {
        Module::migrator()->up();
        (new FiscalHistoryRepository())->backfillCurrentStateIfNeeded();
    }

    private function normalizeStorageRelativePath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        if (strpos($path, 'attachments/') === 0) {
            $path = ltrim(substr($path, strlen('attachments/')), '/');
        }

        return $path;
    }

    private function extractInvoiceIdFromXmlFilename(string $filename): int
    {
        $filename = trim($filename);
        if ($filename === '') {
            return 0;
        }

        if (preg_match('/^nfse_.+_(\d+)_[0-9]{6}\.xml$/i', $filename, $matches) === 1) {
            return (int) ($matches[1] ?? 0);
        }

        if (preg_match('/^cancelamento_nfse_.+_(\d+)_[0-9]{8}_[0-9]{6}\.xml$/i', $filename, $matches) === 1) {
            return (int) ($matches[1] ?? 0);
        }

        return 0;
    }

    /**
     * Consulta da DPS ou da NFS-e sem resposta conclusiva (HTTP 500/502/503/504, E999, timeout):
     * a nota pode existir na SEFIN, então nada de ERRO. Mantém o status (ERRO antigo volta a
     * PROCESSANDO), registra a falha e guarda o motivo para a fila e o botão de consulta.
     *
     * @return bool true quando a falha foi temporária e já foi tratada
     */
    private function handleTemporaryConsultaFailure(
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        array $nota,
        int $invoiceId,
        string $consulta,
        ?string $errorMessage,
        ?string $rawResponse,
        ?int $httpStatus,
        ?string $correlationId
    ): bool {
        $motivo = (new QueueErrorClassifierService())->temporaryLookupFailure($errorMessage, $rawResponse, $httpStatus);
        if ($motivo === null) {
            return false;
        }

        $this->consultaFalhaTemporaria = $motivo;
        $this->preserveStatusForPendingConsulta($notaRepo, $nota, $invoiceId);
        $logRepo->insert(
            isset($nota['id']) ? (int) $nota['id'] : null,
            self::LOG_CONSULTA_FALHA_TEMPORARIA,
            json_encode([
                'invoiceid' => $invoiceId,
                'consulta' => $consulta,
                'motivo' => $motivo,
                'httpStatus' => $httpStatus,
                'status_mantido' => (string) ($nota['status'] ?? ''),
            ], JSON_UNESCAPED_UNICODE),
            $errorMessage,
            $correlationId
        );

        return true;
    }

    private function attemptE2404SameDpsReemit(
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        array $nota,
        int $invoiceId,
        int $notaId,
        ?string $errorMessage,
        ?string $correlationId
    ): bool {
        if (!$this->canAttemptE2404SameDpsReemit($nota, $errorMessage)) {
            return false;
        }

        $idDps = trim((string) ($nota['id_dps'] ?? ''));
        $attempt = (int) ($nota['e2404_reemit_attempts'] ?? 0);
        $nextAttempt = $attempt + 1;
        $notaRepo->upsert([
            'invoiceid' => $invoiceId,
            'userid' => (int) ($nota['userid'] ?? 0),
            'status' => 'PROCESSANDO',
            'erro_api' => sprintf(
                'E2404 recebido na consulta da DPS. Reemitindo a mesma DPS (%d/%d).',
                $nextAttempt,
                self::MAX_E2404_REEMIT_ATTEMPTS
            ),
            'e2404_reemit_attempts' => $nextAttempt,
        ], ['touch_last_status_checked_at' => true]);
        $logRepo->insert(
            $notaId,
            'E2404_REEMIT_REQUEST',
            json_encode(
                [
                    'invoiceid' => $invoiceId,
                    'id_dps' => $idDps,
                    'attempt' => $nextAttempt,
                    'max_attempts' => self::MAX_E2404_REEMIT_ATTEMPTS,
                ],
                JSON_UNESCAPED_UNICODE
            ),
            $errorMessage,
            $correlationId
        );

        $this->emitir($invoiceId, $correlationId, [
            'reuse_id_dps' => $idDps,
            'preserve_e2404_retry_counter' => true,
        ]);

        $notaAfter = $notaRepo->findByInvoiceId($invoiceId);
        $logRepo->insert(
            $notaId,
            'E2404_REEMIT_RESULT',
            json_encode(
                [
                    'invoiceid' => $invoiceId,
                    'id_dps' => $idDps,
                    'attempt' => $nextAttempt,
                    'status_after' => $notaAfter['status'] ?? null,
                ],
                JSON_UNESCAPED_UNICODE
            ),
            $notaAfter ? (string) ($notaAfter['erro_api'] ?? '') : null,
            $correlationId
        );

        return true;
    }

    private function shouldRetryEmissionAfterTransientOutage(array $nota): bool
    {
        $status = trim((string) ($nota['status'] ?? ''));
        $idDps = trim((string) ($nota['id_dps'] ?? ''));
        $chave = trim((string) ($nota['chave_acesso'] ?? ''));
        $error = trim((string) ($nota['erro_api'] ?? ''));

        if ($status !== 'PROCESSANDO' || $idDps === '' || $chave !== '' || $error === '') {
            return false;
        }

        return (new QueueErrorClassifierService())->isTransientApiOutage($error);
    }

    private function retryEmissionAfterTransientOutage(
        NotaRepository $notaRepo,
        LogRepository $logRepo,
        array $nota,
        int $invoiceId,
        int $notaId,
        ?string $correlationId
    ): void {
        $idDps = trim((string) ($nota['id_dps'] ?? ''));
        $lastError = trim((string) ($nota['erro_api'] ?? ''));

        $notaRepo->upsert([
            'invoiceid' => $invoiceId,
            'userid' => (int) ($nota['userid'] ?? 0),
            'status' => 'PROCESSANDO',
            'erro_api' => sprintf('API indisponivel na emissao. Reenviando a mesma DPS (%s).', $idDps),
        ], ['touch_last_status_checked_at' => true]);
        $logRepo->insert(
            $notaId,
            'RETRY_EMISSAO_TRANSIENT_OUTAGE',
            json_encode(
                [
                    'invoiceid' => $invoiceId,
                    'id_dps' => $idDps,
                ],
                JSON_UNESCAPED_UNICODE
            ),
            $lastError,
            $correlationId
        );

        $this->emitir($invoiceId, $correlationId, [
            'reuse_id_dps' => $idDps,
            'preserve_e2404_retry_counter' => true,
        ]);
    }

    private function canAttemptE2404SameDpsReemit(array $nota, ?string $errorMessage): bool
    {
        if (!$this->isE2404Error($errorMessage)) {
            return false;
        }

        $idDps = trim((string) ($nota['id_dps'] ?? ''));
        if ($idDps === '') {
            return false;
        }

        return (int) ($nota['e2404_reemit_attempts'] ?? 0) < self::MAX_E2404_REEMIT_ATTEMPTS;
    }

    private function shouldKeepExistingErrorTimestamp(string $statusBefore, ?string $errorBefore, ?string $errorAfter): bool
    {
        if (trim($statusBefore) !== 'ERRO') {
            return false;
        }

        $previousCode = $this->extractApiErrorCode($errorBefore);
        $currentCode = $this->extractApiErrorCode($errorAfter);

        return $previousCode !== null && $previousCode === $currentCode;
    }

    private function extractApiErrorCode(?string $message): ?string
    {
        $message = trim((string) $message);
        if ($message === '') {
            return null;
        }

        if (preg_match('/"codigo"\s*:\s*"([^"]+)"/u', $message, $matches) === 1) {
            $code = trim((string) ($matches[1] ?? ''));
            return $code !== '' ? $code : null;
        }

        if (preg_match('/\b(E\d{3,})\b/u', $message, $matches) === 1) {
            $code = trim((string) ($matches[1] ?? ''));
            return $code !== '' ? $code : null;
        }

        return null;
    }

    private function isE2404Error(?string $message): bool
    {
        $message = trim((string) $message);
        if ($message === '') {
            return false;
        }

        if ($this->extractApiErrorCode($message) === 'E2404') {
            return true;
        }

        $normalized = mb_strtolower($message, 'UTF-8');
        return strpos($normalized, 'não foi gerada uma nfs-e com o identificador de dps informado') !== false
            || strpos($normalized, 'nao foi gerada uma nfs-e com o identificador de dps informado') !== false;
    }

    private function extractDpsSequenceNumber(string $idDps): ?int
    {
        $idDps = trim($idDps);
        if ($idDps === '') {
            return null;
        }

        $digits = substr($idDps, -15);
        if (preg_match('/^\d{15}$/', $digits) !== 1) {
            return null;
        }

        return (int) ltrim($digits, '0') ?: 0;
    }

    /**
     * Consulta sem resposta conclusiva: o status da nota fica como estava. Nota em ERRO (ou sem
     * status) volta a PROCESSANDO e perde o erro antigo, que não descreve mais a situação; nos
     * outros status, o erro_api (ex.: aviso de DPS a confirmar) fica como estava.
     */
    private function preserveStatusForPendingConsulta(NotaRepository $notaRepo, array $nota, int $invoiceId): void
    {
        $status = trim((string) ($nota['status'] ?? ''));
        $update = [
            'invoiceid' => $invoiceId,
            'userid' => (int) ($nota['userid'] ?? 0),
        ];

        if ($status === '' || $status === 'ERRO') {
            $update['status'] = 'PROCESSANDO';
            $update['erro_api'] = null;
        }

        $notaRepo->upsert($update, ['touch_last_status_checked_at' => true]);
    }

    private function resolvePreviousQueueErrors(int $invoiceId, ?int $notaId, LogRepository $logRepo, ?string $correlationId): void
    {
        $resolved = (new QueueRepository())->resolvePreviousErrorsByInvoice($invoiceId);
        if ($resolved <= 0) {
            return;
        }

        $logRepo->insert(
            $notaId,
            'QUEUE_RESOLVED',
            json_encode(['invoiceid' => $invoiceId, 'resolved_items' => $resolved], JSON_UNESCAPED_UNICODE),
            null,
            $correlationId
        );
    }
}
