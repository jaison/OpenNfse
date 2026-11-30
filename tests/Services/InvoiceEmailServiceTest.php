<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Repositories\LogRepository;
use OpenNfse\Services\EmailTemplateService;
use OpenNfse\Services\InvoiceEmailService;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;
use WHMCS\Mail\Template;

final class InvoiceEmailServiceTest extends TestCase
{
    private const TEMPLATE_NAME = 'OpenNfse - Envio de NFS-e';
    private const XML_NAME = 'nfse_123.xml';
    private const PDF_NAME = 'danfse_123.pdf';
    private const XML_BYTES = '<NFSe><infNFSe Id="NFS-TESTE"/></NFSe>';
    private const PDF_BYTES = "%PDF-1.4\n%teste\n";

    /** @var array<int, array> chamadas recebidas pelo sendmessage() falso */
    private array $sendCalls = [];

    /** @var array<int, array> chamadas recebidas pelo envio direto falso */
    private array $providerCalls = [];

    private string $attachmentsDir;

    protected function setUp(): void
    {
        Capsule::reset();
        Template::reset();
        $this->sendCalls = [];
        $this->providerCalls = [];
        $this->attachmentsDir = sys_get_temp_dir() . '/opennfse_attachments_' . bin2hex(random_bytes(4));
        mkdir($this->attachmentsDir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->attachmentsDir . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->attachmentsDir);
        Capsule::reset();
        Template::reset();
    }

    public function testSendmessageIsPrimaryWhenAvailable(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));

        $transport = $this->deliver($service);

        $this->assertSame('sendmessage', $transport);
        $this->assertCount(1, $this->sendCalls);
        $this->assertSame([], $this->providerCalls);

        [$templateName, $invoiceId, $fields, $displayResult] = $this->sendCalls[0];
        $this->assertSame(self::TEMPLATE_NAME, $templateName);
        $this->assertSame(10, $invoiceId);
        $this->assertTrue($displayResult);
        $this->assertSame('NFS-e Fatura #INV-10', $fields['nfse_subject']);
        $this->assertStringContainsString('Segue em anexo', $fields['nfse_message']);
        $this->assertSame('123', $fields['nfse_numero']);
        $this->assertSame('01/11/2026 10:30', $fields['nfse_emitida_em']);
        $this->assertSame('INV-10', $fields['nfse_fatura']);
        $this->assertArrayHasKey('nfse_plain_message', $fields);
    }

    public function testSendmessageReceivesAttachmentsInsideWhmcsAttachmentsDir(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));

        $this->deliver($service);

        $attachments = $this->sendCalls[0][4];
        $this->assertCount(2, $attachments);

        $expected = [self::XML_NAME => self::XML_BYTES, self::PDF_NAME => self::PDF_BYTES];
        foreach ($attachments as $attachment) {
            $this->assertSame(['filepath', 'filename', 'displayname'], array_keys($attachment));
            $this->assertSame($attachment['filepath'], $attachment['filename']);
            $this->assertSame(basename($attachment['filepath']), $attachment['filepath']);
            $this->assertMatchesRegularExpression(
                '/^opennfse_[0-9a-f]{16}_' . preg_quote($attachment['displayname'], '/') . '$/',
                $attachment['filepath']
            );
            $this->assertArrayHasKey($attachment['displayname'], $expected);
            // O arquivo existe na pasta de anexos durante o envio, com o conteúdo certo.
            $this->assertSame(
                $expected[$attachment['displayname']],
                $this->sendCalls[0]['file_contents'][$attachment['filepath']]
            );
            unset($expected[$attachment['displayname']]);
        }
        $this->assertSame([], $expected);

        // Removidos depois do envio.
        $this->assertSame([], glob($this->attachmentsDir . '/*') ?: []);
    }

    public function testStagedFilesAreRemovedWhenSendmessageThrows(): void
    {
        Template::$existing = $this->existingTemplate();
        $sendmessage = function (...$args): bool {
            $this->sendCalls[] = $args;
            throw new \RuntimeException('falha simulada');
        };
        $service = $this->service($sendmessage, $this->fakeProvider(true));

        try {
            $this->deliver($service);
            $this->fail('Era esperada a exceção do sendmessage().');
        } catch (\RuntimeException $e) {
            $this->assertSame('falha simulada', $e->getMessage());
        }

        $this->assertCount(1, $this->sendCalls);
        $this->assertSame([], glob($this->attachmentsDir . '/*') ?: []);
    }

    public function testFallsBackToProviderWhenAttachmentsDirIsUnavailable(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = new InvoiceEmailService(
            $this->fakeSendmessage(true),
            $this->fakeProvider(true),
            null,
            $this->attachmentsDir . '/inexistente'
        );

        $transport = $this->deliver($service);

        $this->assertSame('whmcs_provider', $transport);
        $this->assertSame([], $this->sendCalls);
        $this->assertCount(1, $this->providerCalls);
        $this->assertLogContains('attachments_dir_unavailable');
    }

    public function testFallsBackToProviderWhenAttachmentsDirIsEmpty(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = new InvoiceEmailService($this->fakeSendmessage(true), $this->fakeProvider(true), null, '');

        $this->assertSame('whmcs_provider', $this->deliver($service));
        $this->assertSame([], $this->sendCalls);
        $this->assertLogContains('attachments_dir_unavailable');
    }

    public function testProviderReceivesInMemoryAttachments(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(false), $this->fakeProvider(true));

        $transport = $this->deliver($service);

        $this->assertSame('whmcs_provider', $transport);
        $this->assertCount(1, $this->sendCalls);
        $this->assertCount(1, $this->providerCalls);
        $this->assertSame('cliente@example.com', $this->providerCalls[0][0]['email']);
        $this->assertSame($this->attachments(), $this->providerCalls[0][4]);
        $this->assertLogContains('sendmessage_returned_false');
        $this->assertSame([], glob($this->attachmentsDir . '/*') ?: []);
    }

    public function testLogsNeverContainAttachmentBytesOrPaths(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(false), $this->fakeProvider(true));

        $this->deliver($service);

        $logs = (string) json_encode(Capsule::$inserts['mod_opennfse_logs'] ?? [], JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('infNFSe', $logs);
        $this->assertStringNotContainsString('%PDF', $logs);
        $this->assertStringNotContainsString($this->attachmentsDir, $logs);
        $this->assertStringNotContainsString('opennfse_', $logs);
        $this->assertStringContainsString(self::PDF_NAME, $logs);
    }

    public function testProviderIsUsedWhenSendmessageIsUnavailable(): void
    {
        // Sem callable injetado e sem a função global sendmessage() nos testes.
        $this->assertFalse(function_exists('sendmessage'));
        $service = new InvoiceEmailService(null, $this->fakeProvider(true), null, $this->attachmentsDir);

        $transport = $this->deliver($service);

        $this->assertSame('whmcs_provider', $transport);
        $this->assertCount(1, $this->providerCalls);
        $this->assertSame([], Template::$saved);
        $this->assertLogContains('sendmessage_unavailable');
    }

    public function testProviderIsUsedWhenTemplateClassIsUnavailable(): void
    {
        $service = new InvoiceEmailService(
            $this->fakeSendmessage(true),
            $this->fakeProvider(true),
            'WHMCS\\Mail\\ClasseInexistente',
            $this->attachmentsDir
        );

        $transport = $this->deliver($service);

        $this->assertSame('whmcs_provider', $transport);
        $this->assertSame([], $this->sendCalls);
        $this->assertCount(1, $this->providerCalls);
    }

    public function testFailsWhenBothTransportsFail(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(false), $this->fakeProvider(false));

        $this->expectException(NfseModuleException::class);
        $this->expectExceptionMessage('sendmessage() retornou false');
        $this->deliver($service);
    }

    public function testExistingTemplateIsNotOverwritten(): void
    {
        $template = $this->existingTemplate();
        $template->subject = 'Assunto do admin {$nfse_fatura}';
        $template->message = '<p>Texto do admin</p>{$nfse_message}';
        $template->fromName = 'Financeiro';
        Template::$existing = $template;

        $this->deliver($this->service($this->fakeSendmessage(true), $this->fakeProvider(true)));

        $this->assertSame([], Template::$saved);
        $this->assertSame('Assunto do admin {$nfse_fatura}', $template->subject);
        $this->assertSame('<p>Texto do admin</p>{$nfse_message}', $template->message);
        $this->assertSame('Financeiro', $template->fromName);
    }

    public function testTemplateIsCreatedWhenMissing(): void
    {
        $this->deliver($this->service($this->fakeSendmessage(true), $this->fakeProvider(true)));

        $this->assertCount(1, Template::$saved);
        $created = Template::$saved[0];
        $this->assertSame('invoice', $created->type);
        $this->assertSame(self::TEMPLATE_NAME, $created->name);
        $this->assertSame('{$nfse_subject}', $created->subject);
        $this->assertSame('{$nfse_message}', $created->message);
        $this->assertFalse($created->disabled);
        $this->assertCount(1, $this->sendCalls);
    }

    public function testDisabledTemplateFailsWithoutProviderFallback(): void
    {
        $template = $this->existingTemplate();
        $template->disabled = true;
        Template::$existing = $template;

        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));

        try {
            $this->deliver($service);
            $this->fail('Era esperado erro de modelo desativado.');
        } catch (NfseModuleException $e) {
            $this->assertStringContainsString('"OpenNfse - Envio de NFS-e" está desativado', $e->getMessage());
            $this->assertStringContainsString('Configurações > Modelos de e-mail', $e->getMessage());
        }

        $this->assertTrue($template->disabled);
        $this->assertSame([], Template::$saved);
        $this->assertSame([], $this->sendCalls);
        $this->assertSame([], $this->providerCalls);
        $this->assertSame([], glob($this->attachmentsDir . '/*') ?: []);
    }

    public function testTemplateDataExposesNumeroAndEmissao(): void
    {
        $data = (new EmailTemplateService())->buildNfseEmail(
            ['invoicenum' => ''],
            ['numero_nf' => '', 'emitida_em' => '2026-11-01 10:30:00'],
            42
        );

        $this->assertSame('42', $data['invoice_number']);
        $this->assertSame('-', $data['numero_nf']);
        $this->assertSame('01/11/2026 10:30', $data['emitida_em']);
        $this->assertArrayHasKey('subject', $data);
        $this->assertArrayHasKey('message', $data);
        $this->assertArrayHasKey('plain_text_message', $data);
    }

    private function service(callable $sendmessage, callable $provider): InvoiceEmailService
    {
        return new InvoiceEmailService($sendmessage, $provider, null, $this->attachmentsDir);
    }

    private function deliver(InvoiceEmailService $service): string
    {
        return $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());
    }

    private function fakeSendmessage($result): callable
    {
        return function (...$args) use ($result) {
            $contents = [];
            foreach ($args[4] ?? [] as $attachment) {
                $path = $this->attachmentsDir . '/' . (string) ($attachment['filepath'] ?? '');
                $contents[$attachment['filepath']] = is_file($path) ? file_get_contents($path) : null;
            }
            $args['file_contents'] = $contents;
            $this->sendCalls[] = $args;
            return $result;
        };
    }

    private function fakeProvider(bool $result): callable
    {
        return function (...$args) use ($result): bool {
            $this->providerCalls[] = $args;
            return $result;
        };
    }

    private function existingTemplate(): Template
    {
        $template = new Template();
        $template->type = 'invoice';
        $template->name = self::TEMPLATE_NAME;
        $template->subject = '{$nfse_subject}';
        $template->message = '{$nfse_message}';
        $template->disabled = false;

        return $template;
    }

    private function client(): array
    {
        return ['id' => 7, 'email' => 'cliente@example.com', 'name' => 'Cliente Teste'];
    }

    private function templateData(): array
    {
        return (new EmailTemplateService())->buildNfseEmail(
            ['invoicenum' => 'INV-10'],
            ['numero_nf' => '123', 'emitida_em' => '2026-11-01 10:30:00'],
            10
        );
    }

    private function attachments(): array
    {
        return [
            ['filename' => self::XML_NAME, 'data' => self::XML_BYTES],
            ['filename' => self::PDF_NAME, 'data' => self::PDF_BYTES],
        ];
    }

    private function assertLogContains(string $needle): void
    {
        $logs = json_encode(Capsule::$inserts['mod_opennfse_logs'] ?? []);
        $this->assertStringContainsString($needle, (string) $logs);
    }
}
