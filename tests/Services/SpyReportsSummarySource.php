<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Services\ReportsSummarySource;

/**
 * Fonte falsa do resumo: devolve os dados configurados e anota cada chamada.
 */
final class SpyReportsSummarySource implements ReportsSummarySource
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<int, array<string, mixed>> */
    public array $falhas = [];
    public int $countFalhas = 0;
    /** @var array{has_gateways: bool, total: int, sample: array<int, int>} */
    public array $pagas = ['has_gateways' => true, 'total' => 0, 'sample' => []];
    /** @var array{total_notas: int, total_nao_pagas: int, total_pagas_depois: int, sample: array<int, array<string, mixed>>} */
    public array $naoPagas = ['total_notas' => 0, 'total_nao_pagas' => 0, 'total_pagas_depois' => 0, 'sample' => []];
    /** @var array{emitidas: int, canceladas: int, valor_emitidas: float} */
    public array $notas = ['emitidas' => 0, 'canceladas' => 0, 'valor_emitidas' => 0.0];
    /** @var array{total: int, canceladas: int, estrangeiras: int, valor_emitidas: float, valor_canceladas: float} */
    public array $competencia = ['total' => 0, 'canceladas' => 0, 'estrangeiras' => 0, 'valor_emitidas' => 0.0, 'valor_canceladas' => 0.0];
    /** @var array<string, int|array{validas: int, canceladas: int}> número sozinho = só válidas */
    public array $porDia = [];
    /** Erro lançado por falhas(), para testar a tela de falha do resumo. */
    public ?\Throwable $error = null;
    /** @var array<string, mixed>|null */
    public ?array $ultimaDps = null;
    /** @var array<string, array<string, mixed>> */
    public array $dpsPorMes = [];
    /** @var array{total: int, recent: array<int, array<string, mixed>>} */
    public array $logs = ['total' => 0, 'recent' => []];

    public function falhas(int $limit): array
    {
        $this->calls[] = 'falhas';
        if ($this->error !== null) {
            throw $this->error;
        }
        return array_slice($this->falhas, 0, $limit);
    }

    public function countFalhas(): int
    {
        $this->calls[] = 'countFalhas';
        return $this->countFalhas;
    }

    public function pagasSemNota(string $start, string $end, int $sampleLimit): array
    {
        $this->calls[] = 'pagasSemNota ' . $start . ' ' . $end;
        return $this->pagas;
    }

    public function nfseFaturaNaoPaga(string $start, string $end, int $sampleLimit): array
    {
        $this->calls[] = 'nfseFaturaNaoPaga ' . $start . ' ' . $end;
        return $this->naoPagas;
    }

    public function notasDoPeriodo(string $start, string $end): array
    {
        $this->calls[] = 'notasDoPeriodo ' . $start . ' ' . $end;
        return $this->notas;
    }

    public function competenciaZip(string $start, string $end): array
    {
        $this->calls[] = 'competenciaZip ' . $start . ' ' . $end;
        return $this->competencia;
    }

    public function notasPorDia(string $start, string $end): array
    {
        $this->calls[] = 'notasPorDia ' . $start . ' ' . $end;
        $out = [];
        foreach ($this->porDia as $dia => $value) {
            $out[$dia] = is_array($value) ? $value : ['validas' => $value, 'canceladas' => 0];
        }
        return $out;
    }

    public function ultimaAuditoriaDps(): ?array
    {
        $this->calls[] = 'ultimaAuditoriaDps';
        return $this->ultimaDps;
    }

    public function auditoriaDpsDoMes(string $month): ?array
    {
        $this->calls[] = 'auditoriaDpsDoMes ' . $month;
        return $this->dpsPorMes[$month] ?? null;
    }

    public function logsDoPeriodo(string $start, string $end, int $limit): array
    {
        $this->calls[] = 'logsDoPeriodo ' . $start . ' ' . $end;
        return $this->logs;
    }
}
