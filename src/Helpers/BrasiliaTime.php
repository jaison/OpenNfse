<?php

declare(strict_types=1);

namespace OpenNfse\Helpers;

/**
 * Converte datas da NFS-e (dhEmi, horário de Brasília) para o fuso do servidor.
 *
 * O emitida_em das notas vem do dhEmi do XML e fica gravado no relógio de Brasília
 * (UTC-03:00, sem horário de verão desde 2019). As datas do WHMCS, como o datepaid,
 * ficam no fuso do PHP do servidor. Para comparar as duas, o emitida_em é deslocado
 * para o fuso do servidor.
 */
final class BrasiliaTime
{
    public const OFFSET_SECONDS = -10800;

    /**
     * Folga, em segundos, subtraída do dhEmi da DPS. A Sefin rejeita com E0008 uma
     * DPS cujo dhEmi seja posterior ao seu horário de processamento, e o relógio
     * dela pode estar atrás do horário oficial.
     */
    public const FOLGA_DHEMI_SECONDS = 120;

    /**
     * Offset atual, em segundos, do fuso do servidor (ou do fuso informado).
     */
    public static function serverOffsetSeconds(?string $timezone = null): int
    {
        try {
            $zone = new \DateTimeZone($timezone ?? date_default_timezone_get());
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('now', $zone))->getOffset();
    }

    /**
     * Segundos a somar a um horário de Brasília para obter o mesmo instante no fuso do servidor.
     */
    public static function shiftToServerSeconds(?int $serverOffsetSeconds = null): int
    {
        return ($serverOffsetSeconds ?? self::serverOffsetSeconds()) - self::OFFSET_SECONDS;
    }

    /**
     * Mesmo instante de um horário de Brasília ('Y-m-d H:i:s'), no fuso do servidor.
     */
    public static function toServerTime(string $brasiliaDateTime, ?int $serverOffsetSeconds = null): ?string
    {
        $brasiliaDateTime = trim($brasiliaDateTime);
        if ($brasiliaDateTime === '' || str_starts_with($brasiliaDateTime, '0000-00-00')) {
            return null;
        }

        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $brasiliaDateTime, new \DateTimeZone('UTC'));
        if ($dt === false) {
            return null;
        }

        return $dt->modify(sprintf('%+d seconds', self::shiftToServerSeconds($serverOffsetSeconds)))->format('Y-m-d H:i:s');
    }

    /**
     * Tolerância, em segundos, do relatório "NFS-e de faturas não pagas" para pagamento depois da
     * emissão. Até a 1.0.15 o dhEmi recuava 120 s do envio, e uma nota emitida logo após o pagamento
     * ficava com horário até 2 minutos antes dele; essas notas não entram no relatório.
     */
    public const TOLERANCIA_PAGO_DEPOIS_SECONDS = 120;

    /**
     * O pagamento (fuso do servidor) é posterior à emissão (horário de Brasília) mais a tolerância?
     * Espelha a condição SQL do relatório "NFS-e de faturas não pagas".
     */
    public static function isPaidAfterEmission(string $emitidaEm, string $datePaid, ?int $serverOffsetSeconds = null): bool
    {
        $emitidaServer = self::toServerTime($emitidaEm, $serverOffsetSeconds);
        $datePaid = trim($datePaid);
        if ($emitidaServer === null || $datePaid === '' || str_starts_with($datePaid, '0000-00-00')) {
            return false;
        }

        $limite = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $emitidaServer, new \DateTimeZone('UTC'));
        if ($limite === false) {
            return false;
        }
        $limite = $limite->modify(sprintf('+%d seconds', self::TOLERANCIA_PAGO_DEPOIS_SECONDS))->format('Y-m-d H:i:s');

        return strcmp($datePaid, $limite) > 0;
    }

    /**
     * Instante do pagamento de uma fatura paga, para servir de piso ao dhEmi (ver dpsEmissao).
     * O datepaid do WHMCS fica no fuso do PHP do servidor (ou no fuso informado). Retorna null
     * para fatura não paga ou sem datepaid válido.
     */
    public static function pisoPagamento(array $invoice, ?string $timezone = null): ?\DateTimeImmutable
    {
        if (strcasecmp(trim((string) ($invoice['status'] ?? '')), 'Paid') !== 0) {
            return null;
        }
        $datePaid = trim((string) ($invoice['datepaid'] ?? ''));
        if ($datePaid === '' || str_starts_with($datePaid, '0000-00-00')) {
            return null;
        }

        try {
            $zone = new \DateTimeZone($timezone ?? date_default_timezone_get());
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('UTC');
        }
        $pago = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $datePaid, $zone);

        return $pago === false ? null : $pago;
    }

    /**
     * dhEmi e dCompet da DPS, no horário de Brasília, a partir do mesmo instante.
     * O dhEmi recua a folga; o dCompet é a data desse dhEmi, para não ficar depois dele.
     *
     * Com piso (o pagamento da fatura, ver pisoPagamento), o dhEmi não fica antes dele: uma
     * nota emitida logo após o pagamento sai com o horário do pagamento, e não 2 minutos antes.
     * O piso nunca leva o dhEmi para depois de agora.
     *
     * @return array{dhEmi: string, dCompet: string}
     */
    public static function dpsEmissao(?\DateTimeInterface $agora = null, ?\DateTimeInterface $piso = null): array
    {
        $brasilia = new \DateTimeZone('-03:00');
        $agora = ($agora !== null ? \DateTimeImmutable::createFromInterface($agora) : new \DateTimeImmutable('now'))
            ->setTimezone($brasilia);
        $emissao = $agora->modify(sprintf('-%d seconds', self::FOLGA_DHEMI_SECONDS));
        if ($piso !== null && $piso->getTimestamp() > $emissao->getTimestamp()) {
            $emissao = $piso->getTimestamp() > $agora->getTimestamp()
                ? $agora
                : \DateTimeImmutable::createFromInterface($piso)->setTimezone($brasilia);
        }

        return [
            'dhEmi' => $emissao->format('Y-m-d\\TH:i:sP'),
            'dCompet' => $emissao->format('Y-m-d'),
        ];
    }
}
