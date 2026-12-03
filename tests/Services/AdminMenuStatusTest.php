<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Repositories\QueueRepository;
use OpenNfse\Services\AdminMenuStatus;
use OpenNfse\Services\QueueStatePolicy;
use OpenNfse\Services\UpdateCheckService;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;
use WHMCS\Database\CapsuleQueryStub;

/**
 * Estado do item OpenNfse no menu principal do admin: verde, amarelo e vermelho (o pior vence),
 * contagens, textos e o aviso de nova versão. Dados fictícios.
 */
final class AdminMenuStatusTest extends TestCase
{
    private const NONE = ['retry' => 0, 'lookup' => 0, 'slow' => 0, 'stuck' => 0];

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    public function testGreenWhenNothingPending(): void
    {
        $s = AdminMenuStatus::compute(0, self::NONE);

        $this->assertSame('ok', $s['state']);
        $this->assertSame(0, $s['count']);
        $this->assertSame('Tudo em dia', $s['label']);
        $this->assertSame('addonmodules.php?module=OpenNfse&action=dashboard', $s['href']);
        $this->assertNull($s['update']);
    }

    public function testYellowSumsAttentionItemsAndLinksToQueue(): void
    {
        $s = AdminMenuStatus::compute(0, ['retry' => 1, 'lookup' => 2, 'slow' => 0, 'stuck' => 1]);

        $this->assertSame('warn', $s['state']);
        $this->assertSame(4, $s['count']);
        $this->assertSame('addonmodules.php?module=OpenNfse&action=fila', $s['href']);
        $this->assertSame(
            '1 item aguardando nova tentativa · 2 consultas com falha temporária da SEFIN · 1 item travado em processamento',
            $s['label']
        );
    }

    public function testYellowSlowWaitText(): void
    {
        $s = AdminMenuStatus::compute(0, ['slow' => 3]);

        $this->assertSame('warn', $s['state']);
        $this->assertSame('3 itens aguardando retorno da SEFIN', $s['label']);
    }

    public function testRedWinsOverYellowAndCountsOnlyFailures(): void
    {
        $s = AdminMenuStatus::compute(2, ['retry' => 1, 'lookup' => 0, 'slow' => 0, 'stuck' => 0]);

        $this->assertSame('danger', $s['state']);
        $this->assertSame(2, $s['count']);
        $this->assertSame('addonmodules.php?module=OpenNfse&action=relatorios&tab=falhas', $s['href']);
        $this->assertSame('2 falhas aguardando ação · 1 item aguardando nova tentativa', $s['label']);
    }

    public function testSingularFailureAndThousandsSeparator(): void
    {
        $this->assertSame('1 falha aguardando ação', AdminMenuStatus::compute(1, self::NONE)['label']);
        $this->assertSame('1.200 falhas aguardando ação', AdminMenuStatus::compute(1200, self::NONE)['label']);
    }

    public function testNegativeAndMissingCountsAreZero(): void
    {
        $s = AdminMenuStatus::compute(-3, ['retry' => -1]);

        $this->assertSame('ok', $s['state']);
        $this->assertSame(0, $s['count']);
    }

    public function testAttentionSqlUsesQueuePolicyRules(): void
    {
        $now = (int) strtotime('2026-12-02 10:00:00');
        $bindings = AdminMenuStatus::attentionBindings($now);

        $this->assertSame('2026-12-02 10:00:00', $bindings[0], 'retry: next_check_at no futuro');
        $this->assertSame(QueueStatePolicy::paymentWaitLikePattern(), $bindings[1], 'retry: sem a espera depois do pagamento');
        $this->assertSame(QueueStatePolicy::lookupFailureLikePattern(), $bindings[2]);
        $this->assertSame(QueueStatePolicy::lookupFailureLikePattern(), $bindings[3]);
        $this->assertSame(AdminMenuStatus::WAIT_STATUS_SLOW_CHECKS, $bindings[4]);
        $this->assertSame(date('Y-m-d H:i:s', $now - QueueStatePolicy::RUNNING_STALE_SECONDS), $bindings[5]);
        $this->assertSame(substr_count(AdminMenuStatus::attentionSql(), '?'), count($bindings));
    }

    public function testLookupFailurePatternMatchesTheQueueMessage(): void
    {
        $message = QueueStatePolicy::lookupFailureMessage('HTTP 500', (int) strtotime('2026-12-02 09:00:00'));
        $regex = '/^' . str_replace('%', '.*', preg_quote(QueueStatePolicy::lookupFailureLikePattern(), '/')) . '$/s';

        $this->assertMatchesRegularExpression($regex, $message);
    }

    public function testQueueRepositoryAttentionCountsReadsOneRow(): void
    {
        Capsule::$rows['mod_opennfse_queue'] = [(object) ['retry' => '2', 'lookup' => null, 'slow' => '1', 'stuck' => '0']];

        $counts = (new QueueRepository())->attentionCounts((int) strtotime('2026-12-02 10:00:00'));

        $this->assertSame(['retry' => 2, 'lookup' => 0, 'slow' => 1, 'stuck' => 0], $counts);
        $this->assertSame(AdminMenuStatus::attentionSql(), CapsuleQueryStub::$selectRaws['mod_opennfse_queue'][0][0]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function versionCases(): array
    {
        $installed = (string) (new UpdateCheckService())->getCurrentVersion();
        [$major, $minor, $patch] = array_map('intval', explode('.', preg_replace('/-.*$/', '', $installed)));
        $next = $major . '.' . $minor . '.' . ($patch + 1);
        $base = $major . '.' . $minor . '.' . $patch;
        $prev = $major . '.' . $minor . '.' . max(0, $patch - 1);

        return [
            'stable newer' => ['stable', $next, true],
            'beta pre-release of next' => ['beta', $next . '-beta.1', true],
            'pre-release of installed is older' => ['beta', $base . '-beta.2', false],
            'equal' => ['stable', $base, false],
            'older' => ['stable', $prev, false],
            'no cache' => ['stable', '', false],
        ];
    }

    /**
     * @dataProvider versionCases
     */
    public function testUpdateNoticeFromCachedCheck(string $channel, string $latest, bool $shown): void
    {
        $config = ['update_channel' => $channel, 'update_latest_version' => $latest, 'update_last_status' => 'ok'];
        $notice = AdminMenuStatus::updateNotice((new UpdateCheckService())->getStatus($config));

        if (!$shown) {
            $this->assertNull($notice);
            return;
        }
        $this->assertSame($latest, $notice['version']);
        $this->assertSame('Nova versão disponível: ' . $latest, $notice['label']);
        $this->assertSame('addonmodules.php?module=OpenNfse&action=config&tab=atualizacoes', $notice['href']);
    }

    public function testUpdateNoticeRejectsUnexpectedVersionText(): void
    {
        $this->assertNull(AdminMenuStatus::updateNotice([
            'update_available' => true,
            'current_version' => '1.0.15',
            'latest_version' => '9.9.9"><script>alert(1)</script>',
        ]));
    }

    public function testUpdateNoticeIsIndependentOfTheDot(): void
    {
        $update = ['version' => '1.0.16', 'label' => 'Nova versão disponível: 1.0.16', 'href' => AdminMenuStatus::URL_ATUALIZACOES];
        $s = AdminMenuStatus::compute(0, self::NONE, $update);

        $this->assertSame('ok', $s['state']);
        $this->assertSame($update, $s['update']);
    }
}
