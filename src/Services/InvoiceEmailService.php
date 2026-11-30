<?php

declare(strict_types=1);

namespace OpenNfse\Services;

use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Repositories\NotaRepository;
use OpenNfse\Repositories\WhmcsInvoiceRepository;
use WHMCS\Database\Capsule;

final class InvoiceEmailService
{
    private const EMAIL_TEMPLATE_NAME = 'OpenNfse - Envio de NFS-e';

    /** @var callable|null substitui sendmessage() do WHMCS (testes) */
    private $sendMessage;

    /** @var callable|null substitui o envio direto pelo provedor de e-mail (testes) */
    private $providerSender;

    private string $templateClass;

    /** Pasta de anexos do WHMCS; null usa o global $attachments_dir. */
    private ?string $attachmentsDir;

    public function __construct(
        ?callable $sendMessage = null,
        ?callable $providerSender = null,
        ?string $templateClass = null,
        ?string $attachmentsDir = null
    ) {
        $this->sendMessage = $sendMessage;
        $this->providerSender = $providerSender;
        $this->templateClass = $templateClass ?? \WHMCS\Mail\Template::class;
        $this->attachmentsDir = $attachmentsDir;
    }

    public function sendToClient(int $invoiceId): void
    {
        if ($invoiceId <= 0) {
            throw new NfseModuleException('Invoice inválida.');
        }

        $notaRepo = new NotaRepository();
        $invoiceRepo = new WhmcsInvoiceRepository();
        $logRepo = new LogRepository();
        $storage = new StorageService();

        $nota = $notaRepo->findByInvoiceId($invoiceId);
        if (!$nota) {
            throw new NfseModuleException('NFS-e não encontrada para esta fatura.');
        }

        $status = (string) ($nota['status'] ?? '');
        if ($status !== 'EMITIDA') {
            throw new NfseModuleException('O envio por e-mail está disponível apenas para NFS-e emitida.');
        }

        $xmlPath = (string) ($nota['xml_path'] ?? '');
        if ($xmlPath === '') {
            throw new NfseModuleException('XML da NFS-e não disponível.');
        }

        $xmlAbsPath = $storage->resolveAbsolutePath($xmlPath);
        $pdfService = new DanfsePdfService();
        $pdfBytes = $pdfService->generatePdfBytes($invoiceId);
        if ($pdfBytes === '') {
            throw new NfseModuleException('PDF da NFS-e não disponível.');
        }
        $pdfFilename = $pdfService->getDownloadFilename($invoiceId);

        $invoice = $invoiceRepo->getInvoice($invoiceId);
        $templateData = (new EmailTemplateService())->buildNfseEmail($invoice, $nota, $invoiceId);
        $invoiceNumber = (string) ($templateData['invoice_number'] ?? $invoiceId);
        $subject = (string) ($templateData['subject'] ?? ('NFS-e Fatura #' . $invoiceNumber));
        $client = $this->getClientForInvoice($invoice);

        $notaId = (int) ($nota['id'] ?? 0);
        $logRepo->insert(
            $notaId > 0 ? $notaId : null,
            'EMAIL_NFSE_REQUEST',
            json_encode([
                'invoiceid' => $invoiceId,
                'xml_path' => $storage->relativePathFromAbsolute($xmlAbsPath) ?? $xmlPath,
                'pdf_filename' => $pdfFilename,
                'subject' => $subject,
                'transport' => 'sendmessage',
                'to' => $client['email'],
            ], JSON_UNESCAPED_UNICODE),
            null
        );

        try {
            if (!is_file($xmlAbsPath)) {
                throw new NfseModuleException('Arquivo XML da NFS-e não foi encontrado.');
            }

            $xmlBytes = @file_get_contents($xmlAbsPath);
            if (!is_string($xmlBytes) || $xmlBytes === '') {
                throw new NfseModuleException('Falha ao ler o XML da NFS-e.');
            }

            $attachments = [
                ['filename' => basename($xmlAbsPath), 'data' => $xmlBytes],
                ['filename' => $pdfFilename, 'data' => $pdfBytes],
            ];

            $transport = $this->deliver(
                $invoiceId,
                $notaId > 0 ? $notaId : null,
                $client,
                $templateData,
                $attachments,
                $logRepo
            );
        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage() !== '' ? $e->getMessage() : 'Falha ao enviar e-mail pelo WHMCS.';
            $logRepo->insert($notaId > 0 ? $notaId : null, 'EMAIL_NFSE_RESPONSE', null, $errorMessage);
            throw new NfseModuleException($errorMessage);
        }

        $logRepo->insert(
            $notaId > 0 ? $notaId : null,
            'EMAIL_NFSE_RESPONSE',
            null,
            json_encode(['result' => 'success', 'invoiceid' => $invoiceId, 'transport' => $transport], JSON_UNESCAPED_UNICODE)
        );
        $this->cancelPendingAutomaticRetry($notaRepo, $invoiceId);
    }

    /**
     * Envia o e-mail já preparado. O caminho principal é sendmessage() com o modelo nativo
     * "OpenNfse - Envio de NFS-e" (tipo fatura), que aplica o cabeçalho/rodapé global do WHMCS
     * e registra o envio no histórico de e-mails do cliente. O envio direto pelo provedor de
     * e-mail do WHMCS só é usado quando sendmessage() não está disponível ou retorna false.
     *
     * $attachments chega em memória (['filename' => nome exibido, 'data' => bytes]). Para o
     * sendmessage(), cada anexo é gravado na pasta de anexos do WHMCS com nome único e
     * removido logo depois do envio. Sem a pasta, o envio segue pelo provedor, nunca sem anexos.
     *
     * @internal Público apenas para os testes; use sendToClient().
     * @return string transporte usado: "sendmessage" ou "whmcs_provider"
     */
    public function deliver(int $invoiceId, ?int $notaId, array $client, array $templateData, array $attachments, LogRepository $logRepo): string
    {
        $invoiceNumber = (string) ($templateData['invoice_number'] ?? $invoiceId);
        $subject = (string) ($templateData['subject'] ?? ('NFS-e Fatura #' . $invoiceNumber));
        $message = (string) ($templateData['message'] ?? '');
        $plainTextMessage = trim((string) ($templateData['plain_text_message'] ?? ''));

        $sendMessage = $this->resolveSendMessage();
        $nativeAvailable = $sendMessage !== null && class_exists($this->templateClass);
        $fallbackReason = $nativeAvailable ? 'sendmessage_returned_false' : 'sendmessage_unavailable';

        if ($nativeAvailable) {
            // Modelo desativado gera erro aqui, sem cair no envio direto pelo provedor.
            $this->ensureNativeEmailTemplate();
        }

        $staged = $nativeAvailable ? $this->stageNativeAttachments($attachments) : null;
        if ($nativeAvailable && $staged === null) {
            $fallbackReason = 'attachments_dir_unavailable';
        }

        if ($staged !== null) {
            $mergeFields = [
                'nfse_subject' => $subject,
                'nfse_message' => $message,
                'nfse_plain_message' => $plainTextMessage,
                'nfse_numero' => (string) ($templateData['numero_nf'] ?? '-'),
                'nfse_emitida_em' => (string) ($templateData['emitida_em'] ?? '-'),
                'nfse_fatura' => $invoiceNumber,
            ];

            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_MAILER_DEBUG',
                json_encode([
                    'transport' => 'sendmessage',
                    'stage' => 'before_send',
                    'template' => self::EMAIL_TEMPLATE_NAME,
                    'invoice_id' => $invoiceId,
                    'attachments' => $this->describeAttachments($attachments),
                ], JSON_UNESCAPED_UNICODE),
                null
            );

            ob_start();
            try {
                $result = $sendMessage(self::EMAIL_TEMPLATE_NAME, $invoiceId, $mergeFields, true, $staged['attachments']);
            } finally {
                $sendmessageOutput = trim((string) ob_get_clean());
                $this->removeStagedFiles($staged['paths']);
            }

            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_MAILER_DEBUG',
                json_encode([
                    'transport' => 'sendmessage',
                    'stage' => 'after_send',
                    'template' => self::EMAIL_TEMPLATE_NAME,
                    'result_type' => gettype($result),
                    'result' => $this->normalizeDebugValue($result),
                    'displayresult_output' => $sendmessageOutput,
                    'attachments' => $this->describeAttachments($attachments),
                ], JSON_UNESCAPED_UNICODE),
                null
            );

            if ($result !== false) {
                return 'sendmessage';
            }
        }

        $logRepo->insert(
            $notaId,
            'EMAIL_NFSE_MAILER_DEBUG',
            json_encode([
                'transport' => 'whmcs_provider',
                'stage' => 'fallback',
                'reason' => $fallbackReason,
            ], JSON_UNESCAPED_UNICODE),
            null
        );

        $providerSender = $this->providerSender ?? function (...$args): bool {
            return $this->sendViaWhmcsProvider(...$args);
        };
        $providerSent = (bool) $providerSender(
            $client,
            $subject,
            $message,
            $plainTextMessage,
            $attachments,
            $notaId,
            $logRepo
        );

        if ($providerSent) {
            return 'whmcs_provider';
        }

        if ($fallbackReason === 'attachments_dir_unavailable') {
            throw new NfseModuleException('A pasta de anexos do WHMCS não está disponível e o envio direto pelo provedor de e-mail falhou.');
        }

        if ($nativeAvailable) {
            throw new NfseModuleException('sendmessage() retornou false e o envio direto pelo provedor de e-mail do WHMCS também falhou.');
        }

        throw new NfseModuleException('Função sendmessage() não está disponível no WHMCS e o envio direto pelo provedor de e-mail falhou.');
    }

    /**
     * Grava os anexos na pasta de anexos do WHMCS, que é onde o sendmessage() os procura.
     * O formato aceito é ['filepath' => nome dentro da pasta, 'filename' => o mesmo nome,
     * 'displayname' => nome exibido ao cliente]. Retorna null (sem deixar arquivos) quando a
     * pasta não existe, não é gravável ou alguma gravação falha.
     *
     * @return array{attachments: array<int, array<string, string>>, paths: array<int, string>}|null
     */
    private function stageNativeAttachments(array $attachments): ?array
    {
        $dir = $this->resolveAttachmentsDir();
        if ($dir === '' || !is_dir($dir) || !is_writable($dir) || $attachments === []) {
            return null;
        }

        $staged = ['attachments' => [], 'paths' => []];
        try {
            foreach ($attachments as $attachment) {
                $displayName = trim((string) ($attachment['filename'] ?? ''));
                $data = (string) ($attachment['data'] ?? '');
                if ($displayName === '' || $data === '') {
                    throw new \RuntimeException('Anexo vazio.');
                }

                $uniqueName = 'opennfse_' . bin2hex(random_bytes(8)) . '_' . $this->sanitizeAttachmentName($displayName);
                $path = $dir . DIRECTORY_SEPARATOR . $uniqueName;
                $handle = @fopen($path, 'xb');
                if ($handle === false) {
                    throw new \RuntimeException('Falha ao criar anexo.');
                }
                $staged['paths'][] = $path;
                $written = @fwrite($handle, $data);
                fclose($handle);
                if ($written !== strlen($data)) {
                    throw new \RuntimeException('Falha ao gravar anexo.');
                }

                $staged['attachments'][] = [
                    'filepath' => $uniqueName,
                    'filename' => $uniqueName,
                    'displayname' => $displayName,
                ];
            }
        } catch (\Throwable $e) {
            $this->removeStagedFiles($staged['paths']);
            return null;
        }

        return $staged;
    }

    /** @param array<int, string> $paths */
    private function removeStagedFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function resolveAttachmentsDir(): string
    {
        $dir = $this->attachmentsDir;
        if ($dir === null) {
            global $attachments_dir;
            $dir = is_string($attachments_dir ?? null) ? $attachments_dir : '';
        }

        return rtrim(trim($dir), '/\\');
    }

    private function sanitizeAttachmentName(string $name): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', basename($name));
        $name = ltrim($name, '.');

        return $name !== '' ? $name : 'anexo';
    }

    /** Resumo dos anexos para log: só nome e tamanho, nunca o conteúdo. */
    private function describeAttachments(array $attachments): array
    {
        return array_map(static function (array $attachment): array {
            return [
                'filename' => (string) ($attachment['filename'] ?? ''),
                'size' => strlen((string) ($attachment['data'] ?? '')),
            ];
        }, $attachments);
    }

    private function resolveSendMessage(): ?callable
    {
        if ($this->sendMessage !== null) {
            return $this->sendMessage;
        }

        return function_exists('sendmessage') ? 'sendmessage' : null;
    }

    /**
     * Depois de um envio bem-sucedido, a nova tentativa automática pendente da mesma nota
     * não é mais necessária. Uma falha aqui não afeta o envio já feito.
     */
    private function cancelPendingAutomaticRetry(NotaRepository $notaRepo, int $invoiceId): void
    {
        try {
            $notaRepo->cancelAutomaticEmailRetryAfterManualSend($invoiceId);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Cria o modelo nativo só quando ele ainda não existe. Um modelo existente nunca é
     * alterado, para preservar o assunto, o texto e as demais opções definidos pelo admin.
     */
    private function ensureNativeEmailTemplate(): void
    {
        $templateClass = $this->templateClass;
        if (!class_exists($templateClass)) {
            throw new NfseModuleException('Classe de template de e-mail do WHMCS não está disponível.');
        }

        $template = $templateClass::where('type', 'invoice')
            ->where('name', self::EMAIL_TEMPLATE_NAME)
            ->where(function ($query) {
                $query->whereNull('language')->orWhere('language', '');
            })
            ->first();

        if ($template) {
            if (!empty($template->disabled)) {
                throw new NfseModuleException(
                    'O modelo de e-mail "' . self::EMAIL_TEMPLATE_NAME . '" está desativado. '
                    . 'Ative-o em Configurações > Modelos de e-mail para enviar a NFS-e por e-mail.'
                );
            }

            return;
        }

        $template = new $templateClass();
        $template->type = 'invoice';
        $template->name = self::EMAIL_TEMPLATE_NAME;
        $template->subject = '{$nfse_subject}';
        $template->message = '{$nfse_message}';
        $template->attachments = [];
        $template->fromName = '';
        $template->fromEmail = '';
        $template->disabled = false;
        $template->custom = true;
        $template->language = '';
        $template->copyTo = [];
        if (property_exists($template, 'blindCopyTo')) {
            $template->blindCopyTo = [];
        }
        $template->plaintext = false;
        $template->save();
    }

    private function getClientForInvoice(array $invoice): array
    {
        $userId = (int) ($invoice['userid'] ?? 0);
        if ($userId <= 0) {
            throw new NfseModuleException('Cliente da fatura não encontrado.');
        }

        $client = Capsule::table('tblclients')->where('id', $userId)->first();
        if (!$client) {
            throw new NfseModuleException('Cliente da fatura não encontrado.');
        }

        $email = trim((string) ($client->email ?? ''));
        if ($email === '') {
            throw new NfseModuleException('E-mail do cliente não encontrado.');
        }

        return [
            'id' => $userId,
            'email' => $email,
            'name' => trim(((string) ($client->firstname ?? '')) . ' ' . ((string) ($client->lastname ?? ''))),
        ];
    }

    private function sendViaWhmcsProvider(array $client, string $subject, string $htmlBody, string $plainTextBody, array $attachments, ?int $notaId, LogRepository $logRepo): bool
    {
        if (!class_exists(\WHMCS\Mail\Message::class) || !interface_exists(\WHMCS\Module\Contracts\SenderModuleInterface::class)) {
            return false;
        }

        $config = $this->getMailConfiguration();
        $moduleName = trim((string) (($config['_mailconfig_raw']['module'] ?? '')));
        if ($moduleName === '') {
            return false;
        }

        $providerClass = $this->resolveWhmcsProviderClass($moduleName);
        if ($providerClass === null) {
            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_MAILER_DEBUG',
                json_encode([
                    'transport' => 'whmcs_provider',
                    'stage' => 'provider_class_missing',
                    'provider_class' => '\\WHMCS\\Module\\Mail\\' . $moduleName,
                    'module_name' => $moduleName,
                    'root_path' => $this->getWhmcsRootPath(),
                ], JSON_UNESCAPED_UNICODE),
                null
            );
            return false;
        }

        $providerConfig = $this->buildProviderConfiguration($config);
        $message = new \WHMCS\Mail\Message();
        $simpleHtmlBody = $this->buildSimpleHtmlEmail($plainTextBody !== '' ? $plainTextBody : $this->buildPlainTextBody($htmlBody));
        $message->setType('general');
        $message->setSubject($subject);
        $message->setBody($simpleHtmlBody);
        $message->setPlainText($plainTextBody !== '' ? $plainTextBody : $this->buildPlainTextBody($htmlBody));
        $message->setFromEmail((string) ($config['from_email'] ?? ''));
        $message->setFromName((string) ($config['from_name'] ?? ''));
        $message->addRecipient('to', (string) ($client['email'] ?? ''), (string) ($client['name'] ?? ''));

        foreach ($attachments as $attachment) {
            $filename = trim((string) ($attachment['filename'] ?? ''));
            $data = (string) ($attachment['data'] ?? '');
            if ($filename === '' || $data === '') {
                continue;
            }
            $message->addStringAttachment($filename, $data);
        }

        $logRepo->insert(
            $notaId,
            'EMAIL_NFSE_MAILER_DEBUG',
            json_encode([
                'transport' => 'whmcs_provider',
                'stage' => 'before_send',
                'provider_class' => $providerClass,
                'message_type' => 'general',
                'provider_config_keys' => array_keys($providerConfig),
                'attachments' => array_map(static function (array $attachment): array {
                    return ['filename' => (string) ($attachment['filename'] ?? '')];
                }, $attachments),
            ], JSON_UNESCAPED_UNICODE),
            null
        );

        try {
            $provider = new $providerClass();
            $provider->send($providerConfig, $message);
        } catch (\Throwable $e) {
            $logRepo->insert(
                $notaId,
                'EMAIL_NFSE_MAILER_DEBUG',
                json_encode([
                    'transport' => 'whmcs_provider',
                    'stage' => 'send_exception',
                    'provider_class' => $providerClass,
                    'error' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE),
                null
            );
            return false;
        }

        $logRepo->insert(
            $notaId,
            'EMAIL_NFSE_MAILER_DEBUG',
            json_encode([
                'transport' => 'whmcs_provider',
                'stage' => 'after_send',
                'provider_class' => $providerClass,
            ], JSON_UNESCAPED_UNICODE),
            null
        );

        return true;
    }

    private function resolveWhmcsProviderClass(string $moduleName): ?string
    {
        $candidateClasses = [
            '\\WHMCS\\Module\\Mail\\' . $moduleName,
            '\\WHMCS\\Module\\Mail\\' . $moduleName . '\\' . $moduleName,
        ];

        foreach ($candidateClasses as $candidateClass) {
            if (class_exists($candidateClass)) {
                return $candidateClass;
            }
        }

        $rootPath = $this->getWhmcsRootPath();
        $moduleNameLower = strtolower($moduleName);
        $candidateFiles = [
            $rootPath . '/modules/mail/' . $moduleName . '/' . $moduleName . '.php',
            $rootPath . '/modules/mail/' . $moduleName . '/' . $moduleNameLower . '.php',
            $rootPath . '/modules/mail/' . $moduleNameLower . '/' . $moduleName . '.php',
            $rootPath . '/modules/mail/' . $moduleNameLower . '/' . $moduleNameLower . '.php',
        ];

        foreach ($candidateFiles as $candidateFile) {
            if (is_file($candidateFile)) {
                require_once $candidateFile;
            }
        }

        foreach ($candidateClasses as $candidateClass) {
            if (class_exists($candidateClass)) {
                return $candidateClass;
            }
        }

        foreach (get_declared_classes() as $declaredClass) {
            if (!is_string($declaredClass)) {
                continue;
            }
            if (stripos($declaredClass, $moduleName) === false) {
                continue;
            }
            if (in_array(\WHMCS\Module\Contracts\SenderModuleInterface::class, class_implements($declaredClass) ?: [], true)) {
                return $declaredClass;
            }
        }

        return null;
    }

    private function getWhmcsRootPath(): string
    {
        return dirname(__DIR__, 5);
    }

    private function buildProviderConfiguration(array $config): array
    {
        $providerConfig = is_array($config['_mailconfig_raw']['configuration'] ?? null)
            ? $config['_mailconfig_raw']['configuration']
            : [];

        $providerConfig['host'] = trim((string) ($providerConfig['host'] ?? $config['SMTPHost'] ?? ''));
        $providerConfig['port'] = trim((string) ($providerConfig['port'] ?? $config['SMTPPort'] ?? ''));
        $providerConfig['username'] = (string) ($providerConfig['username'] ?? $config['SMTPUsername'] ?? '');
        $providerConfig['password'] = (string) ($providerConfig['password'] ?? $config['SMTPPassword'] ?? '');
        $providerConfig['secure'] = (string) ($providerConfig['secure'] ?? $config['SMTPSSLType'] ?? '');
        $providerConfig['auth_type'] = (string) ($providerConfig['auth_type'] ?? $config['SMTPAuthType'] ?? '');

        return $providerConfig;
    }

    private function normalizeDebugValue($value): string
    {
        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }

        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        if (is_string($json) && $json !== false) {
            return $json;
        }

        return var_export($value, true);
    }

    private function sendDirectEmail(array $client, string $subject, string $htmlBody, array $attachments): void
    {
        $mailer = $this->instantiateMailer();
        $config = $this->getMailConfiguration();

        $fromEmail = trim((string) ($config['from_email'] ?? ''));
        if ($fromEmail === '') {
            throw new NfseModuleException('E-mail remetente do WHMCS não configurado.');
        }

        $fromName = trim((string) ($config['from_name'] ?? ''));
        if ($fromName === '') {
            $fromName = 'WHMCS';
        }

        $logRepo = new LogRepository();
        $logRepo->insert(
            null,
            'EMAIL_NFSE_MAILER_DEBUG',
            json_encode([
                'provider' => (string) ($config['detected_mail_provider'] ?? ''),
                'mailconfig_detected' => !empty($config['_mailconfig_flat'] ?? []),
                'mailconfig_keys' => array_keys((array) ($config['_mailconfig_flat'] ?? [])),
                'from_email' => $fromEmail,
                'smtp_host' => trim((string) ($config['SMTPHost'] ?? '')),
                'smtp_port' => (string) ($config['SMTPPort'] ?? ''),
                'smtp_ssl' => (string) ($config['SMTPSSLType'] ?? $config['SMTPSSL'] ?? ''),
                'smtp_auth_type' => (string) ($config['SMTPAuthType'] ?? ''),
            ], JSON_UNESCAPED_UNICODE),
            null
        );

        $this->configureMailerTransport($mailer, $config);

        $mailer->CharSet = 'UTF-8';
        $mailer->isHTML(true);
        $mailer->setFrom($fromEmail, $fromName);
        $mailer->addAddress((string) $client['email'], (string) ($client['name'] ?? ''));
        $mailer->Subject = $subject;
        $mailer->Body = $htmlBody;
        $mailer->AltBody = $this->buildPlainTextBody($htmlBody);

        foreach ($attachments as $attachment) {
            $data = (string) ($attachment['data'] ?? '');
            $filename = trim((string) ($attachment['filename'] ?? ''));
            if ($data === '' || $filename === '') {
                continue;
            }
            $mailer->addStringAttachment($data, $filename);
        }

        if (!$mailer->send()) {
            $error = property_exists($mailer, 'ErrorInfo') ? trim((string) $mailer->ErrorInfo) : '';
            throw new NfseModuleException($error !== '' ? $error : 'Falha ao enviar e-mail diretamente pelo WHMCS.');
        }
    }

    private function instantiateMailer(): object
    {
        foreach (['\\PHPMailer\\PHPMailer\\PHPMailer', '\\PHPMailer'] as $className) {
            if (class_exists($className)) {
                return new $className(true);
            }
        }

        throw new NfseModuleException('PHPMailer não está disponível na instalação do WHMCS.');
    }

    private function getMailConfiguration(): array
    {
        $settings = [];
        $rows = Capsule::table('tblconfiguration')
            ->whereIn('setting', [
                'MailType',
                'MailProvider',
                'MailMailProvider',
                'MailConfig',
                'SMTPHost',
                'SMTPUsername',
                'SMTPPassword',
                'SMTPPort',
                'SMTPSSLType',
                'SMTPSSL',
                'SMTPAuthType',
                'Email',
                'SystemEmailsFromEmail',
                'SystemEmailsFromName',
                'CompanyName',
            ])
            ->get();

        foreach ($rows as $row) {
            $settings[(string) $row->setting] = (string) $row->value;
        }

        global $CONFIG;
        if (isset($CONFIG) && is_array($CONFIG)) {
            foreach ([
                'MailType',
                'MailProvider',
                'MailMailProvider',
                'MailConfig',
                'SMTPHost',
                'SMTPUsername',
                'SMTPPassword',
                'SMTPPort',
                'SMTPSSLType',
                'SMTPSSL',
                'SMTPAuthType',
                'Email',
                'SystemEmailsFromEmail',
                'SystemEmailsFromName',
                'CompanyName',
            ] as $key) {
                if ((trim((string) ($settings[$key] ?? '')) === '') && isset($CONFIG[$key])) {
                    $settings[$key] = is_scalar($CONFIG[$key]) ? (string) $CONFIG[$key] : '';
                }
            }
        }

        $mailConfigData = $this->parseMailConfig((string) ($settings['MailConfig'] ?? ''));
        $settings = $this->mergeMailConfigIntoSettings($settings, $mailConfigData);
        $settings['_mailconfig_raw'] = $mailConfigData;

        $smtpPassword = trim((string) ($settings['SMTPPassword'] ?? ''));
        if ($smtpPassword !== '' && function_exists('localAPI')) {
            try {
                $decrypted = localAPI('DecryptPassword', ['password2' => $smtpPassword]);
                if (is_array($decrypted) && (string) ($decrypted['result'] ?? '') === 'success') {
                    $settings['SMTPPassword'] = (string) ($decrypted['password'] ?? '');
                }
            } catch (\Throwable $e) {
            }
        }

        $settings['from_email'] = trim((string) ($settings['SystemEmailsFromEmail'] ?? ''));
        if ($settings['from_email'] === '') {
            $settings['from_email'] = trim((string) ($settings['Email'] ?? ''));
        }

        $settings['from_name'] = trim((string) ($settings['SystemEmailsFromName'] ?? ''));
        if ($settings['from_name'] === '') {
            $settings['from_name'] = trim((string) ($settings['CompanyName'] ?? ''));
        }

        $settings['detected_mail_provider'] = $this->detectMailProvider($settings);

        return $settings;
    }

    private function configureMailerTransport(object $mailer, array $config): void
    {
        $mailProvider = strtolower(trim((string) ($config['detected_mail_provider'] ?? '')));
        $smtpHost = trim((string) ($config['SMTPHost'] ?? ''));
        $smtpAuthType = strtolower(trim((string) ($config['SMTPAuthType'] ?? '')));
        $supportedDirectProviders = ['', 'mail', 'phpmail', 'php mail', 'smtp'];

        if ($smtpAuthType === 'oauth' || $mailProvider === 'microsoft') {
            throw new NfseModuleException('O provedor de e-mail configurado no WHMCS usa OAuth e não e suportado por este envio direto.');
        }
        if (!in_array($mailProvider, $supportedDirectProviders, true)) {
            throw new NfseModuleException('O provedor de e-mail configurado no WHMCS (' . $mailProvider . ') nao e suportado por este envio direto.');
        }

        $useSmtp = $mailProvider === 'smtp';
        if (!$useSmtp) {
            if (method_exists($mailer, 'isMail')) {
                $mailer->isMail();
                return;
            }
            throw new NfseModuleException('O transporte de e-mail padrao do WHMCS nao esta disponivel.');
        }

        if (!method_exists($mailer, 'isSMTP')) {
            throw new NfseModuleException('Transporte SMTP nao disponivel no PHPMailer do WHMCS.');
        }
        if ($smtpHost === '') {
            throw new NfseModuleException('O WHMCS esta configurado para SMTP, mas o host SMTP nao foi definido.');
        }

        $mailer->isSMTP();
        $mailer->Host = $smtpHost;
        $mailer->Port = max(1, (int) ($config['SMTPPort'] ?? 25));

        $smtpUser = trim((string) ($config['SMTPUsername'] ?? ''));
        $smtpPass = (string) ($config['SMTPPassword'] ?? '');
        $mailer->SMTPAuth = $smtpUser !== '' || $smtpPass !== '';
        if ($mailer->SMTPAuth) {
            $mailer->Username = $smtpUser;
            $mailer->Password = $smtpPass;
        }

        $sslType = strtolower(trim((string) ($config['SMTPSSLType'] ?? '')));
        if ($sslType === '') {
            $legacySsl = strtolower(trim((string) ($config['SMTPSSL'] ?? '')));
            if (in_array($legacySsl, ['1', 'on', 'true', 'ssl'], true)) {
                $sslType = 'ssl';
            } elseif ($legacySsl === 'tls') {
                $sslType = 'tls';
            }
        }

        if (in_array($sslType, ['ssl', 'tls'], true)) {
            $mailer->SMTPSecure = $sslType;
        }
    }

    private function detectMailProvider(array $settings): string
    {
        foreach (['MailProvider', 'MailMailProvider', 'MailType'] as $key) {
            $value = strtolower(trim((string) ($settings[$key] ?? '')));
            if ($value !== '') {
                return $value;
            }
        }

        $mailConfig = trim((string) ($settings['MailConfig'] ?? ''));
        if ($mailConfig !== '') {
            $decoded = json_decode($mailConfig, true);
            if (is_array($decoded)) {
                foreach (['provider', 'mailProvider', 'type', 'name'] as $key) {
                    if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                        return strtolower(trim($decoded[$key]));
                    }
                }
            }

            $unserialized = @unserialize($mailConfig);
            if (is_array($unserialized)) {
                foreach (['provider', 'mailProvider', 'type', 'name'] as $key) {
                    if (!empty($unserialized[$key]) && is_string($unserialized[$key])) {
                        return strtolower(trim($unserialized[$key]));
                    }
                }
            }

            $mailConfigLower = strtolower($mailConfig);
            foreach (['smtp', 'phpmail', 'php mail', 'mailgun', 'sendgrid', 'sparkpost', 'microsoft', 'google'] as $provider) {
                if (strpos($mailConfigLower, $provider) !== false) {
                    return $provider;
                }
            }
        }

        return '';
    }

    private function parseMailConfig(string $mailConfig): array
    {
        $mailConfig = trim($mailConfig);
        if ($mailConfig === '') {
            return [];
        }

        $candidates = [$mailConfig, base64_decode($mailConfig, true)];
        $decryptedMailConfig = $this->decryptConfigValue($mailConfig);
        if ($decryptedMailConfig !== '') {
            $candidates[] = $decryptedMailConfig;
            $candidates[] = base64_decode($decryptedMailConfig, true);
        }

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $decoded = json_decode($candidate, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            if ($this->looksSerialized($candidate)) {
                $unserialized = @unserialize($candidate);
                if (is_array($unserialized)) {
                    return $unserialized;
                }
            }
        }

        return [];
    }

    private function decryptConfigValue(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (function_exists('localAPI')) {
            try {
                $decrypted = localAPI('DecryptPassword', ['password2' => $value]);
                if (is_array($decrypted) && (string) ($decrypted['result'] ?? '') === 'success') {
                    $password = (string) ($decrypted['password'] ?? '');
                    if ($password !== '') {
                        return $password;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        if (function_exists('decrypt')) {
            try {
                $decrypted = decrypt($value);
                if (is_string($decrypted) && trim($decrypted) !== '') {
                    return $decrypted;
                }
            } catch (\Throwable $e) {
            }
        }

        return '';
    }

    private function looksSerialized(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }

        return preg_match('/^(a|s|i|b|d|O|C):/', $value) === 1;
    }

    private function mergeMailConfigIntoSettings(array $settings, array $mailConfigData): array
    {
        if (empty($mailConfigData)) {
            $settings['_mailconfig_flat'] = [];
            return $settings;
        }

        $flat = [];
        $this->flattenConfigArray($mailConfigData, '', $flat);
        $settings['_mailconfig_flat'] = $flat;

        if (trim((string) ($settings['SMTPHost'] ?? '')) === '') {
            $settings['SMTPHost'] = $this->findFirstConfigValue($flat, [
                'smtp.host',
                'smtp.hostname',
                'smtp.server',
                'settings.host',
                'settings.hostname',
                'settings.server',
                'configuration.host',
                'configuration.hostname',
                'configuration.server',
                'host',
                'hostname',
                'server',
            ]);
        }

        if (trim((string) ($settings['SMTPPort'] ?? '')) === '') {
            $settings['SMTPPort'] = $this->findFirstConfigValue($flat, [
                'smtp.port',
                'settings.port',
                'configuration.port',
                'port',
            ]);
        }

        if (trim((string) ($settings['SMTPUsername'] ?? '')) === '') {
            $settings['SMTPUsername'] = $this->findFirstConfigValue($flat, [
                'smtp.username',
                'smtp.user',
                'settings.username',
                'settings.user',
                'configuration.username',
                'configuration.user',
                'username',
                'user',
            ]);
        }

        if (trim((string) ($settings['SMTPPassword'] ?? '')) === '') {
            $settings['SMTPPassword'] = $this->findFirstConfigValue($flat, [
                'smtp.password',
                'settings.password',
                'configuration.password',
                'password',
            ]);
        }

        if (trim((string) ($settings['SMTPSSLType'] ?? '')) === '') {
            $settings['SMTPSSLType'] = $this->normalizeSslType($this->findFirstConfigValue($flat, [
                'smtp.secure',
                'smtp.encryption',
                'smtp.ssltype',
                'settings.secure',
                'settings.encryption',
                'settings.ssltype',
                'configuration.secure',
                'configuration.encryption',
                'configuration.ssltype',
                'secure',
                'encryption',
                'ssltype',
            ]));
        }

        if (trim((string) ($settings['SMTPAuthType'] ?? '')) === '') {
            $settings['SMTPAuthType'] = $this->findFirstConfigValue($flat, [
                'smtp.authtype',
                'settings.authtype',
                'configuration.authtype',
                'authtype',
            ]);
        }

        return $settings;
    }

    private function flattenConfigArray(array $data, string $prefix, array &$flat): void
    {
        foreach ($data as $key => $value) {
            $key = strtolower((string) $key);
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $this->flattenConfigArray($value, $path, $flat);
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $flat[$path] = $value === null ? '' : (string) $value;
            }
        }
    }

    private function findFirstConfigValue(array $flat, array $candidateKeys): string
    {
        foreach ($candidateKeys as $candidateKey) {
            if (isset($flat[$candidateKey])) {
                $value = trim((string) $flat[$candidateKey]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        $tailCandidates = [];
        foreach ($candidateKeys as $candidateKey) {
            $parts = explode('.', $candidateKey);
            $tailCandidates[] = end($parts);
        }
        $tailCandidates = array_unique($tailCandidates);

        foreach ($flat as $key => $value) {
            $tail = (string) substr($key, (int) strrpos('.' . $key, '.'));
            $tail = ltrim($tail, '.');
            if (in_array($tail, $tailCandidates, true)) {
                $value = trim((string) $value);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private function normalizeSslType(string $value): string
    {
        $value = strtolower(trim($value));
        return match ($value) {
            'none', 'off', 'false', '0' => '',
            'starttls' => 'tls',
            default => $value,
        };
    }

    private function buildPlainTextBody(string $htmlBody): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ["\n", "\n", "\n", "\n\n"], $htmlBody)), ENT_QUOTES, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        $text = trim((string) $text);

        return $text !== '' ? $text : 'Segue em anexo o XML e o PDF da sua NFS-e.';
    }

    private function buildSimpleHtmlEmail(string $plainTextBody): string
    {
        $lines = preg_split("/\r\n|\n|\r/", trim($plainTextBody)) ?: [];
        $paragraphs = [];
        $currentParagraph = [];

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                if ($currentParagraph !== []) {
                    $paragraphs[] = implode('<br />', $currentParagraph);
                    $currentParagraph = [];
                }
                continue;
            }

            $currentParagraph[] = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
        }

        if ($currentParagraph !== []) {
            $paragraphs[] = implode('<br />', $currentParagraph);
        }

        if ($paragraphs === []) {
            $paragraphs[] = 'Segue em anexo o XML e o PDF da sua NFS-e.';
        }

        return '<!DOCTYPE html><html><body style="margin:0;padding:0;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#333;">'
            . implode('', array_map(static fn (string $paragraph): string => '<p style="margin:0 0 12px 0;">' . $paragraph . '</p>', $paragraphs))
            . '</body></html>';
    }
}
