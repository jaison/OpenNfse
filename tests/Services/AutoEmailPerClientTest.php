<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Services\AutoEmailService;
use OpenNfse\Services\AutomaticEmailPolicy;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * Envio automático do e-mail da NFS-e por cliente (custom field). Dados fictícios.
 */
final class AutoEmailPerClientTest extends TestCase
{
    private const FIELD = 50;
    private const ENVIAR = AutomaticEmailPolicy::CF_ENVIAR;
    private const NAO_ENVIAR = AutomaticEmailPolicy::CF_NAO_ENVIAR;

    /** @var array<int, int> faturas enviadas */
    private array $sent = [];

    protected function setUp(): void
    {
        Capsule::reset();
        Capsule::$liveTables = ['mod_opennfse_notas', 'tblcustomfieldsvalues', 'tblcustomfields'];
        Capsule::$rows['tblcustomfields'] = [(object) ['id' => self::FIELD, 'type' => 'client']];
        $this->sent = [];
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    private function config(string $global, int $fieldId = self::FIELD): void
    {
        Capsule::$rows['mod_opennfse_config'] = [
            (object) ['id' => 1, 'auto_send_nfse_email' => $global, 'auto_email_customfield_id' => $fieldId],
        ];
    }

    /** Nota da fatura 100 + $id, do cliente 1000 + $id, com o valor do custom field. */
    private function nota(int $id, ?string $value, array $overrides = []): object
    {
        $nota = (object) ($overrides + [
            'id' => $id,
            'invoiceid' => 100 + $id,
            'status' => 'EMITIDA',
            'chave_acesso' => 'CHAVE-' . $id,
            'email_automatico_chave' => null,
            'email_automatico_status' => null,
            'email_automatico_tentativas' => 0,
            'email_automatico_proxima_tentativa_at' => null,
        ]);
        Capsule::$rows['mod_opennfse_notas'][] = $nota;
        Capsule::$rows['tblinvoices'][] = (object) ['id' => 100 + $id, 'userid' => 1000 + $id];
        if ($value !== null) {
            Capsule::$rows['tblcustomfieldsvalues'][] = (object) [
                'id' => $id, 'relid' => 1000 + $id, 'fieldid' => self::FIELD, 'value' => $value,
            ];
        }

        return $nota;
    }

    private function dueNota(int $id, ?string $value, int $attempts = 1): object
    {
        return $this->nota($id, $value, [
            'email_automatico_chave' => 'CHAVE-' . $id,
            'email_automatico_status' => 'FALHOU',
            'email_automatico_tentativas' => $attempts,
            'email_automatico_proxima_tentativa_at' => date('Y-m-d H:i:s', 1700000000 + $id),
        ]);
    }

    private function service(): AutoEmailService
    {
        return new AutoEmailService(function (int $invoiceId): void {
            $this->sent[] = $invoiceId;
        });
    }

    /** @return array<int, string> */
    private function logTypes(): array
    {
        return array_column(Capsule::$inserts['mod_opennfse_logs'] ?? [], 'tipo');
    }

    /** @return array<string, array{0: string, 1: ?string, 2: bool, 3: array<int, string>}> */
    public static function emissionCases(): array
    {
        $sent = ['EMAIL_NFSE_AUTO_SENT'];
        $warning = 'EMAIL_NFSE_AUTO_WARNING';

        return [
            'global sim, sem valor' => ['1', null, true, $sent],
            'global sim, vazio' => ['1', '', true, $sent],
            'global sim, não configurado' => ['1', 'Não configurado', true, $sent],
            'global sim, enviar' => ['1', self::ENVIAR, true, $sent],
            'global sim, não enviar' => ['1', self::NAO_ENVIAR, false, ['EMAIL_NFSE_AUTO_SKIPPED']],
            'global sim, desconhecido' => ['1', 'Talvez', true, [$warning, ...$sent]],
            'global não, sem valor' => ['0', null, false, []],
            'global não, vazio' => ['0', '', false, []],
            'global não, não configurado' => ['0', 'Não configurado', false, []],
            'global não, enviar' => ['0', self::ENVIAR, true, $sent],
            'global não, não enviar' => ['0', self::NAO_ENVIAR, false, ['EMAIL_NFSE_AUTO_SKIPPED']],
            'global não, desconhecido' => ['0', 'Talvez', false, [$warning]],
        ];
    }

    /**
     * @dataProvider emissionCases
     * @param array<int, string> $logs
     */
    public function testEmission(string $global, ?string $value, bool $sends, array $logs): void
    {
        $this->config($global);
        $nota = $this->nota(1, $value);

        $this->service()->onNotaEmitida(101, 'corr');

        $this->assertSame($sends ? [101] : [], $this->sent);
        $this->assertSame($logs, $this->logTypes());
        $this->assertSame($sends ? 'ENVIADO' : null, $nota->email_automatico_status);
    }

    public function testOptOutReasonIsLoggedAndUnknownValueIsNotExposed(): void
    {
        $this->config('1');
        $this->nota(1, self::NAO_ENVIAR);
        $this->nota(2, 'valor-qualquer');

        $this->service()->onNotaEmitida(101, 'corr');
        $this->service()->onNotaEmitida(102, 'corr');

        $logs = Capsule::$inserts['mod_opennfse_logs'];
        $this->assertSame('cliente_nao_recebe', json_decode((string) $logs[0]['request'], true)['motivo']);
        $this->assertStringNotContainsString('valor-qualquer', serialize($logs));
    }

    public function testFieldZeroIgnoresClientValue(): void
    {
        $this->nota(1, self::NAO_ENVIAR);
        $this->nota(2, self::ENVIAR);

        $this->config('1', 0);
        $this->service()->onNotaEmitida(101, 'corr');
        $this->config('0', 0);
        $this->service()->onNotaEmitida(102, 'corr');

        $this->assertSame([101], $this->sent);
        $this->assertSame(['EMAIL_NFSE_AUTO_SENT'], $this->logTypes());
    }

    public function testMissingFieldFollowsGlobalWithoutLog(): void
    {
        Capsule::$rows['tblcustomfields'] = [];
        $this->nota(1, self::NAO_ENVIAR);
        $this->nota(2, self::ENVIAR);

        $this->config('1');
        $this->service()->onNotaEmitida(101, 'corr');
        $this->config('0');
        $this->service()->onNotaEmitida(102, 'corr');

        $this->assertSame([101], $this->sent);
        $this->assertSame(['EMAIL_NFSE_AUTO_SENT'], $this->logTypes());
    }

    public function testReadFailureDoesNotSendAndIsDecidedAgainLater(): void
    {
        $this->config('1');
        $blocked = $this->nota(1, self::NAO_ENVIAR);
        $allowed = $this->nota(2, self::ENVIAR);
        Capsule::$firstErrors['tblcustomfieldsvalues'] = new \RuntimeException('banco fora');

        $this->service()->onNotaEmitida(101, 'corr');
        $this->service()->onNotaEmitida(102, 'corr');

        $this->assertSame([], $this->sent);
        $this->assertSame(['EMAIL_NFSE_AUTO_ERROR', 'EMAIL_NFSE_AUTO_ERROR'], $this->logTypes());
        foreach ([$blocked, $allowed] as $nota) {
            $this->assertSame('FALHOU', $nota->email_automatico_status);
            $this->assertGreaterThan(date('Y-m-d H:i:s'), $nota->email_automatico_proxima_tentativa_at);
            $nota->email_automatico_proxima_tentativa_at = '2020-01-01 00:00:00';
        }

        Capsule::$firstErrors = [];
        $this->service()->processRetries();

        $this->assertSame([102], $this->sent);
        $this->assertNull($blocked->email_automatico_proxima_tentativa_at);
    }

    public function testReadFailureOnRetryConsumesAttemptsUntilTheLast(): void
    {
        $this->config('1');
        $nota = $this->dueNota(1, self::ENVIAR, 2);
        Capsule::$firstErrors['tblcustomfields'] = new \RuntimeException('banco fora');

        $this->service()->processRetries();
        $this->assertSame(3, $nota->email_automatico_tentativas);
        $this->assertNotNull($nota->email_automatico_proxima_tentativa_at);

        $nota->email_automatico_proxima_tentativa_at = '2020-01-01 00:00:00';
        $this->service()->processRetries();
        $this->assertSame(4, $nota->email_automatico_tentativas);
        $this->assertNull($nota->email_automatico_proxima_tentativa_at);
        $this->assertSame([], $this->sent);
    }

    public function testRetriesWithGlobalOffOnlyReachClientsThatOptedIn(): void
    {
        $this->config('0');
        $optOut = $this->dueNota(1, self::NAO_ENVIAR);
        $parked = $this->dueNota(2, null);
        $optIn = $this->dueNota(3, self::ENVIAR);

        $this->service()->processRetries();

        $this->assertSame([103], $this->sent);
        $this->assertSame('ENVIADO', $optIn->email_automatico_status);
        $this->assertNull($optOut->email_automatico_proxima_tentativa_at, 'Tentativa cancelada.');
        $this->assertNotNull($parked->email_automatico_proxima_tentativa_at, 'Segue a global: fica parada.');
        $this->assertSame(['EMAIL_NFSE_AUTO_SKIPPED', 'EMAIL_NFSE_AUTO_SENT'], $this->logTypes());

        // No ciclo seguinte, a cancelada não volta e a parada não gera log.
        $this->service()->processRetries();
        $this->assertCount(2, $this->logTypes());
    }

    public function testRetriesWithGlobalOnSkipClientsThatOptedOut(): void
    {
        $this->config('1');
        $this->dueNota(1, self::NAO_ENVIAR);
        $this->dueNota(2, null);

        $this->service()->processRetries();

        $this->assertSame([102], $this->sent);
    }

    public function testClientsThatDoNotReceiveDoNotBlockTheBatch(): void
    {
        $this->config('0');
        for ($id = 1; $id <= 45; $id++) {
            $this->dueNota($id, $id % 2 === 0 ? self::NAO_ENVIAR : null);
        }
        for ($id = 46; $id <= 70; $id++) {
            $this->dueNota($id, self::ENVIAR);
        }

        $this->service()->processRetries();
        $this->assertSame(range(146, 165), $this->sent, 'Até 20 envios por ciclo, em ordem de vencimento.');

        $this->service()->processRetries();
        $this->assertSame(range(146, 170), $this->sent);
    }

    public function testRetriesWithFieldZeroKeepTheGlobalBehavior(): void
    {
        $this->config('0', 0);
        for ($id = 1; $id <= 25; $id++) {
            $this->dueNota($id, self::ENVIAR);
        }

        $this->service()->processRetries();
        $this->assertSame([], $this->sent);

        $this->config('1', 0);
        $this->service()->processRetries();
        $this->assertSame(range(101, 120), $this->sent);
    }
}
