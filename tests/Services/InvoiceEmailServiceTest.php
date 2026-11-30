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
    private const XML_BYTES = '<NFSe><infNFSe Id="NFS-TESTE"/></NFSe>';
    private const PDF_BYTES = "%PDF-1.4\n%teste\n";

    /** @var array<int, array> chamadas recebidas pelo sendmessage() falso */
    private array $sendCalls = [];

    /** @var array<int, array> chamadas recebidas pelo envio direto falso */
    private array $providerCalls = [];

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        Capsule::reset();
        Template::reset();
        $this->sendCalls = [];
        $this->providerCalls = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        Capsule::reset();
        Template::reset();
    }

    public function testSendmessageIsPrimaryWhenAvailable(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));

        $transport = $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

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

    public function testSendmessageReceivesXmlAndPdfAttachmentsWithBytesAndFiles(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));

        $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

        $attachments = $this->sendCalls[0][4];
        $this->assertCount(2, $attachments);

        $byName = [];
        foreach ($attachments as $attachment) {
            $byName[$attachment['filename']] = $attachment;
        }
        $this->assertArrayHasKey('nfse-123.xml', $byName);
        $this->assertArrayHasKey('nfse-123.pdf', $byName);
        $this->assertSame(self::XML_BYTES, $byName['nfse-123.xml']['data']);
        $this->assertSame(self::PDF_BYTES, $byName['nfse-123.pdf']['data']);

        foreach ($attachments as $attachment) {
            $this->assertSame($attachment['filename'], $attachment['displayname']);
            $this->assertNotSame('', $attachment['data']);
            // O arquivo precisa existir no momento do envio.
            $this->assertSame($attachment['data'], $this->sendCalls[0]['file_contents'][$attachment['filename']]);
        }
    }

    public function testAttachmentFormatCarriesFilenameDataAndFilepath(): void
    {
        $method = new \ReflectionMethod(InvoiceEmailService::class, 'buildAttachment');
        $method->setAccessible(true);

        $attachment = $method->invoke(new InvoiceEmailService(), 'nota.xml', self::XML_BYTES, '/tmp/opennfse_xml_x');

        $this->assertSame([
            'filename' => 'nota.xml',
            'displayname' => 'nota.xml',
            'data' => self::XML_BYTES,
            'filepath' => '/tmp/opennfse_xml_x',
        ], $attachment);
    }

    public function testLogsNeverContainAttachmentBytes(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(false), $this->fakeProvider(true));

        $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

        $logs = json_encode(Capsule::$inserts['mod_opennfse_logs'] ?? []);
        $this->assertStringNotContainsString('infNFSe', (string) $logs);
        $this->assertStringNotContainsString('%PDF', (string) $logs);
        $this->assertStringContainsString('nfse-123.pdf', (string) $logs);
    }

    public function testProviderIsUsedWhenSendmessageReturnsFalse(): void
    {
        Template::$existing = $this->existingTemplate();
        $service = $this->service($this->fakeSendmessage(false), $this->fakeProvider(true));

        $transport = $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

        $this->assertSame('whmcs_provider', $transport);
        $this->assertCount(1, $this->sendCalls);
        $this->assertCount(1, $this->providerCalls);
        $this->assertSame('cliente@example.com', $this->providerCalls[0][0]['email']);
        $this->assertCount(2, $this->providerCalls[0][4]);
        $this->assertLogContains('sendmessage_returned_false');
    }

    public function testProviderIsUsedWhenSendmessageIsUnavailable(): void
    {
        // Sem callable injetado e sem a função global sendmessage() nos testes.
        $this->assertFalse(function_exists('sendmessage'));
        $service = new InvoiceEmailService(null, $this->fakeProvider(true));

        $transport = $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

        $this->assertSame('whmcs_provider', $transport);
        $this->assertCount(1, $this->providerCalls);
        $this->assertSame([], Template::$saved);
        $this->assertLogContains('sendmessage_unavailable');
    }

    public function testProviderIsUsedWhenTemplateClassIsUnavailable(): void
    {
        $service = new InvoiceEmailService($this->fakeSendmessage(true), $this->fakeProvider(true), 'WHMCS\\Mail\\ClasseInexistente');

        $transport = $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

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
        $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());
    }

    public function testExistingTemplateIsNotOverwritten(): void
    {
        $template = $this->existingTemplate();
        $template->subject = 'Assunto do admin {$nfse_fatura}';
        $template->message = '<p>Texto do admin</p>{$nfse_message}';
        $template->fromName = 'Financeiro';
        Template::$existing = $template;

        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));
        $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

        $this->assertSame([], Template::$saved);
        $this->assertSame('Assunto do admin {$nfse_fatura}', $template->subject);
        $this->assertSame('<p>Texto do admin</p>{$nfse_message}', $template->message);
        $this->assertSame('Financeiro', $template->fromName);
    }

    public function testTemplateIsCreatedWhenMissing(): void
    {
        $service = $this->service($this->fakeSendmessage(true), $this->fakeProvider(true));
        $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());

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
            $service->deliver(10, 5, $this->client(), $this->templateData(), $this->attachments(), new LogRepository());
            $this->fail('Era esperado erro de modelo desativado.');
        } catch (NfseModuleException $e) {
            $this->assertStringContainsString('"OpenNfse - Envio de NFS-e" está desativado', $e->getMessage());
            $this->assertStringContainsString('Configurações > Modelos de e-mail', $e->getMessage());
        }

        $this->assertTrue($template->disabled);
        $this->assertSame([], Template::$saved);
        $this->assertSame([], $this->sendCalls);
        $this->assertSame([], $this->providerCalls);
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
        return new InvoiceEmailService($sendmessage, $provider);
    }

    private function fakeSendmessage($result): callable
    {
        return function (...$args) use ($result) {
            $contents = [];
            foreach ($args[4] ?? [] as $attachment) {
                $path = (string) ($attachment['filepath'] ?? '');
                $contents[$attachment['filename']] = is_file($path) ? file_get_contents($path) : null;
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
        $method = new \ReflectionMethod(InvoiceEmailService::class, 'buildAttachment');
        $method->setAccessible(true);
        $service = new InvoiceEmailService();

        return [
            $method->invoke($service, 'nfse-123.xml', self::XML_BYTES, $this->tempFile(self::XML_BYTES)),
            $method->invoke($service, 'nfse-123.pdf', self::PDF_BYTES, $this->tempFile(self::PDF_BYTES)),
        ];
    }

    private function tempFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'opennfse_test_');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function assertLogContains(string $needle): void
    {
        $logs = json_encode(Capsule::$inserts['mod_opennfse_logs'] ?? []);
        $this->assertStringContainsString($needle, (string) $logs);
    }
}
