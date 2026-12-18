<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Controllers;

use OpenNfse\Controllers\ConfigController;
use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Services\AutomaticEmailPolicy;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Custom field do envio automático por e-mail em Configurações: tela, validação e gravação.
 */
final class ConfigControllerAutoEmailFieldTest extends TestCase
{
    private const INVALID = 'Custom field do envio automático por e-mail inválido.';
    private const UNKNOWN = 'O custom field selecionado para o envio automático por e-mail não existe.';

    private ?string $certificate = null;

    protected function setUp(): void
    {
        Capsule::reset();
        Capsule::$rows['tblcustomfields'] = [
            (object) ['id' => 50, 'type' => 'client', 'fieldname' => 'E-mail <NFS-e>', 'fieldtype' => 'dropdown'],
        ];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        $_POST = [];
        if ($this->certificate !== null) {
            unlink($this->certificate);
        }
    }

    private function render(array $config): string
    {
        $method = new \ReflectionMethod(ConfigController::class, 'renderAutoEmailCustomFieldRow');
        $method->setAccessible(true);
        ob_start();
        $method->invoke(new ConfigController(), $config);

        return (string) ob_get_clean();
    }

    public function testRenderDefaultsToNotUsed(): void
    {
        $html = $this->render([]);

        $this->assertStringContainsString('name="auto_email_customfield_id"', $html);
        $this->assertMatchesRegularExpression('/<option value="0" selected[^>]*>Não usar \(desligado\)/', $html);
        $this->assertStringContainsString('E-mail &lt;NFS-e&gt; (#50, dropdown)', $html);
        $this->assertStringContainsString('Não configurado,Enviar automaticamente,Não enviar automaticamente', $html);
        $this->assertStringContainsString('<strong>Admin Only</strong>', $html);
        $this->assertStringContainsString(
            '<strong>Field Name: Enviar NFS-e por e-mail</strong> (sugestão: o addon identifica o campo pelo id, não pelo nome)',
            $html
        );
        $this->assertStringNotContainsString(AutomaticEmailPolicy::MSG_CUSTOMFIELD_MISSING, $html);
    }

    public function testRenderSelectsConfiguredField(): void
    {
        $html = $this->render(['auto_email_customfield_id' => 50]);

        $this->assertMatchesRegularExpression('/<option value="50" selected/', $html);
        $this->assertStringNotContainsString(AutomaticEmailPolicy::MSG_CUSTOMFIELD_MISSING, $html);
    }

    public function testRenderWarnsWhenFieldIsMissing(): void
    {
        $html = $this->render(['auto_email_customfield_id' => 77]);

        $this->assertStringContainsString('#77 (campo não encontrado)', $html);
        $this->assertStringContainsString(AutomaticEmailPolicy::MSG_CUSTOMFIELD_MISSING, $html);
    }

    private function saveError(string $fieldId): string
    {
        $_POST = ['auto_email_customfield_id' => $fieldId];
        try {
            (new ConfigController())->saveConfig();
        } catch (NfseModuleException $e) {
            return $e->getMessage();
        }
        $this->fail('Um POST incompleto precisa ser recusado.');
    }

    public function testPostValidation(): void
    {
        Capsule::$rows['mod_opennfse_config'] = [(object) ['id' => 1, 'auto_email_customfield_id' => 77]];

        foreach (['abc', '-1', '5.5'] as $value) {
            $this->assertStringContainsString(self::INVALID, $this->saveError($value), $value);
        }
        $this->assertStringContainsString(self::UNKNOWN, $this->saveError('99'));
        // 77 já estava salvo: o campo apagado no WHMCS não impede salvar o resto da tela.
        foreach (['', '0', '50', '77'] as $value) {
            $message = $this->saveError($value);
            $this->assertStringNotContainsString(self::INVALID, $message, $value);
            $this->assertStringNotContainsString(self::UNKNOWN, $message, $value);
        }
    }

    public function testPostIsSaved(): void
    {
        foreach (['encrypt', 'decrypt'] as $function) {
            if (!function_exists($function)) {
                eval('function ' . $function . '($value) { return (string) $value; }');
            }
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Teste'], $key), null, $key, 30);
        openssl_pkcs12_export($cert, $pfx, $key, 'senha-teste');
        $this->certificate = sys_get_temp_dir() . '/opennfse-' . bin2hex(random_bytes(6)) . '.pfx';
        file_put_contents($this->certificate, $pfx);

        Capsule::$rows['mod_opennfse_config'] = [(object) ['id' => 1]];
        // Interrompe logo depois da gravação, antes do redirecionamento com exit.
        Capsule::$rows['tblpaymentgateways as pg'] = [new class () {
            public function __isset(string $name): bool
            {
                throw new \LogicException('parada do teste');
            }
        }];
        $_POST = [
            'environment' => 'homologacao',
            'certificate_path' => $this->certificate,
            'certificate_password' => 'senha-teste',
            'prestador_op_simp_nac' => '1',
            'client_area_notice_enabled' => '0',
            'auto_email_customfield_id' => '50',
        ];

        try {
            (new ConfigController())->saveConfig();
        } catch (\LogicException $e) {
            $this->assertSame('parada do teste', $e->getMessage());
        }

        $this->assertSame(50, Capsule::$updates['mod_opennfse_config'][0]['auto_email_customfield_id']);
    }
}
