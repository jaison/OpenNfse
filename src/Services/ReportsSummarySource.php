<?php

declare(strict_types=1);

namespace OpenNfse\Services;

/**
 * Dados do resumo de Relatórios (tab=resumo). Só leituras do banco, curtas e com limite: nada de API
 * externa nem de leitura da pasta de XMLs. As datas são Y-m-d.
 */
interface ReportsSummarySource
{
    /**
     * Falhas abertas, como na aba Falhas sem filtro (ReportRepository::listFalhas), as mais recentes primeiro.
     *
     * @return array<int, array<string, mixed>>
     */
    public function falhas(int $limit): array;

    /** Total de falhas abertas (ReportRepository::countFalhas). */
    public function countFalhas(): int;

    /**
     * Faturas pagas sem NFS-e no período (aba auditoria).
     *
     * @return array{has_gateways: bool, total: int, sample: array<int, int>}
     */
    public function pagasSemNota(string $start, string $end, int $sampleLimit): array;

    /**
     * NFS-e de fatura não paga no período (aba nfse_nao_pagas, sem filtro de situação).
     *
     * @return array{total_notas: int, total_nao_pagas: int, total_pagas_depois: int, sample: array<int, array<string, mixed>>}
     */
    public function nfseFaturaNaoPaga(string $start, string $end, int $sampleLimit): array;

    /**
     * Notas do período com a regra da aba emitidas (ReportRepository::summaryNotas).
     *
     * @return array{emitidas: int, canceladas: int, valor_emitidas: float}
     */
    public function notasDoPeriodo(string $start, string $end): array;

    /**
     * Totais do ZIP por competência do mês (um documento por chave de acesso, a partir do histórico
     * fiscal): ReportRepository::competenciaZipSummary.
     *
     * @return array{total: int, canceladas: int, estrangeiras: int, valor_emitidas: float, valor_canceladas: float}
     */
    public function competenciaZip(string $start, string $end): array;

    /**
     * Notas do período por dia, válidas (EMITIDA) e canceladas (CANCELADA), com a mesma base e o mesmo
     * critério de data do número do card (summaryNotas): ReportRepository::notasPorDiaEStatus.
     *
     * @return array<string, array{validas: int, canceladas: int}>
     */
    public function notasPorDia(string $start, string $end): array;

    /**
     * Última execução gravada da auditoria DPS × API (qualquer mês), ou null.
     *
     * @return array<string, mixed>|null
     */
    public function ultimaAuditoriaDps(): ?array;

    /**
     * Última execução gravada da auditoria DPS × API do mês (Y-m), ou null.
     *
     * @return array<string, mixed>|null
     */
    public function auditoriaDpsDoMes(string $month): ?array;

    /**
     * Logs da API no período: total e os mais recentes (id, tipo, created_at, invoiceid).
     *
     * @return array{total: int, recent: array<int, array<string, mixed>>}
     */
    public function logsDoPeriodo(string $start, string $end, int $limit): array;
}
