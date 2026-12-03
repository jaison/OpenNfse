<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Helpers;

use OpenNfse\Helpers\BrasiliaTime;
use PHPUnit\Framework\TestCase;

final class BrasiliaTimeTest extends TestCase
{
    private const UTC = 0;
    private const SAO_PAULO = -10800;
    private const TOKYO = 32400;

    public function testServerOffsetFromTimezone(): void
    {
        $this->assertSame(0, BrasiliaTime::serverOffsetSeconds('UTC'));
        $this->assertSame(-10800, BrasiliaTime::serverOffsetSeconds('America/Sao_Paulo'));
        $this->assertSame(32400, BrasiliaTime::serverOffsetSeconds('Asia/Tokyo'));
        $this->assertSame(0, BrasiliaTime::serverOffsetSeconds('Fuso/Invalido'));
    }

    public function testShiftToServer(): void
    {
        $this->assertSame(10800, BrasiliaTime::shiftToServerSeconds(self::UTC));
        $this->assertSame(0, BrasiliaTime::shiftToServerSeconds(self::SAO_PAULO));
        $this->assertSame(43200, BrasiliaTime::shiftToServerSeconds(self::TOKYO));
    }

    public function testToServerTime(): void
    {
        $this->assertSame('2026-10-01 13:00:00', BrasiliaTime::toServerTime('2026-10-01 10:00:00', self::UTC));
        $this->assertSame('2026-10-01 10:00:00', BrasiliaTime::toServerTime('2026-10-01 10:00:00', self::SAO_PAULO));
        $this->assertSame('2026-10-01 22:00:00', BrasiliaTime::toServerTime('2026-10-01 10:00:00', self::TOKYO));
        $this->assertSame('2026-10-02 01:30:00', BrasiliaTime::toServerTime('2026-10-01 22:30:00', self::UTC));
        $this->assertNull(BrasiliaTime::toServerTime('', self::UTC));
        $this->assertNull(BrasiliaTime::toServerTime('0000-00-00 00:00:00', self::UTC));
        $this->assertNull(BrasiliaTime::toServerTime('data-ruim', self::UTC));
    }

    public function testServerInUtcDoesNotFlagPaymentMadeBeforeEmission(): void
    {
        // Pago às 12:00 UTC (09:00 em Brasília), nota emitida às 10:00 em Brasília: emissão depois do pagamento.
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 12:00:00', self::UTC));
        // Pago às 14:00 UTC (11:00 em Brasília): pagamento depois da emissão.
        $this->assertTrue(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 14:00:00', self::UTC));
    }

    public function testServerInSaoPauloComparesDirectly(): void
    {
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 09:59:59', self::SAO_PAULO));
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 10:00:00', self::SAO_PAULO));
        // Tolerância de 2 minutos: o dhEmi recuava 120 s até a 1.0.15.
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 10:00:01', self::SAO_PAULO));
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 09:58:00', '2026-10-01 10:00:00', self::SAO_PAULO));
        $this->assertTrue(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 10:02:01', self::SAO_PAULO));
        $this->assertTrue(BrasiliaTime::isPaidAfterEmission('2026-12-31 23:59:00', '2027-01-01 00:01:01', self::SAO_PAULO));
    }

    public function testServerAheadOfBrasilia(): void
    {
        // Tóquio está 12 h à frente de Brasília: 10:00 em Brasília = 22:00 em Tóquio.
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 21:00:00', self::TOKYO));
        $this->assertTrue(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '2026-10-01 23:00:00', self::TOKYO));
    }

    public function testMissingDatesAreNotPaidAfterEmission(): void
    {
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('', '2026-10-01 10:00:00', self::UTC));
        $this->assertFalse(BrasiliaTime::isPaidAfterEmission('2026-10-01 10:00:00', '0000-00-00 00:00:00', self::UTC));
    }

    public function testDpsEmissaoRecuaAFolgaEmBrasilia(): void
    {
        $agora = new \DateTimeImmutable('2026-11-29T21:37:55+00:00');
        $emissao = BrasiliaTime::dpsEmissao($agora);

        $this->assertSame('2026-11-29T18:36:55-03:00', $emissao['dhEmi']);
        $this->assertSame('2026-11-29', $emissao['dCompet']);
    }

    public function testDpsEmissaoIndependeDoFusoDoInstante(): void
    {
        $agora = new \DateTimeImmutable('2026-11-30T09:37:55+12:00');

        $this->assertSame('2026-11-29T18:36:55-03:00', BrasiliaTime::dpsEmissao($agora)['dhEmi']);
    }

    public function testDpsEmissaoNaViradaDoDiaUsaADataDoDhEmi(): void
    {
        // 00:00:30 em Brasília: com a folga, o dhEmi cai no dia anterior e o dCompet acompanha.
        $emissao = BrasiliaTime::dpsEmissao(new \DateTimeImmutable('2026-12-01T00:00:30-03:00'));

        $this->assertSame('2026-11-30T23:59:30-03:00', $emissao['dhEmi']);
        $this->assertSame('2026-11-30', $emissao['dCompet']);
    }

    public function testDpsEmissaoSemInstanteFicaAntesDeAgora(): void
    {
        $emissao = BrasiliaTime::dpsEmissao();
        $dhEmi = new \DateTimeImmutable($emissao['dhEmi']);

        $this->assertStringEndsWith('-03:00', $emissao['dhEmi']);
        $this->assertLessThanOrEqual(time() - BrasiliaTime::FOLGA_DHEMI_SECONDS, $dhEmi->getTimestamp());
        $this->assertSame(substr($emissao['dhEmi'], 0, 10), $emissao['dCompet']);
    }

    public function testFolgaDeUmMinutoMenorQueAEsperaDepoisDoPagamento(): void
    {
        $this->assertSame(60, BrasiliaTime::FOLGA_DHEMI_SECONDS);
        // dhEmi = agora - folga >= datepaid + espera - folga > datepaid.
        $this->assertGreaterThan(
            BrasiliaTime::FOLGA_DHEMI_SECONDS,
            \OpenNfse\Services\QueueStatePolicy::ESPERA_APOS_PAGAMENTO_SECONDS
        );
    }
}
