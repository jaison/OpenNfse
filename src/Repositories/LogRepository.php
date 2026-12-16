<?php

declare(strict_types=1);

namespace OpenNfse\Repositories;

use WHMCS\Database\Capsule;

final class LogRepository
{
    public function insert(?int $notaId, string $tipo, ?string $request, ?string $response, ?string $correlationId = null): void
    {
        Capsule::table('mod_opennfse_logs')->insert([
            'nota_id' => $notaId,
            'correlation_id' => $correlationId,
            'tipo' => $tipo,
            'request' => $request,
            'response' => $response,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Conta os logs $tipo de um correlation_id (indexado) gravados depois do último log $resetTipo.
     */
    public function countByCorrelationSinceLast(string $correlationId, string $tipo, string $resetTipo): int
    {
        $correlationId = trim($correlationId);
        if ($correlationId === '') {
            return 0;
        }

        $resetId = (int) Capsule::table('mod_opennfse_logs')
            ->where('correlation_id', $correlationId)
            ->where('tipo', $resetTipo)
            ->max('id');

        return (int) Capsule::table('mod_opennfse_logs')
            ->where('correlation_id', $correlationId)
            ->where('tipo', $tipo)
            ->where('id', '>', $resetId)
            ->count();
    }

    /**
     * request do último log $tipo da nota que cita $texto (ex.: o id_dps), ou null.
     */
    public function latestRequestContaining(int $notaId, string $tipo, string $texto): ?string
    {
        if ($notaId <= 0 || trim($texto) === '') {
            return null;
        }

        $row = Capsule::table('mod_opennfse_logs')
            ->where('nota_id', $notaId)
            ->where('tipo', $tipo)
            ->where('request', 'like', '%' . addcslashes($texto, '%_\\') . '%')
            ->orderBy('id', 'desc')
            ->first();

        return $row ? (string) ($row->request ?? '') : null;
    }

    /**
     * Logs gravados entre $start e $end (Y-m-d, dias inteiros): total e os $limit mais recentes, sem
     * request/response. created_at não tem índice, mas os logs só são inseridos (insert() grava a hora
     * atual), então o id cresce com created_at: as bordas do período saem de buscas pelo fim da chave
     * primária e o total é uma contagem por faixa de id. Custo proporcional aos logs gravados desde o
     * início do período, não ao tamanho da tabela.
     *
     * A contagem supõe que id e created_at crescem juntos. Se algum log tiver sido gravado fora de ordem
     * (relógio do servidor ajustado, hora gravada por outro caminho), o total pode diferir um pouco, nas
     * bordas do período, do que a aba Logs mostra ao filtrar por created_at.
     *
     * @return array{total: int, recent: array<int, array{id: int, tipo: string, created_at: string, invoiceid: int}>}
     */
    public function periodSummary(string $start, string $end, int $limit = 3): array
    {
        $from = $start . ' 00:00:00';
        $to = $end . ' 23:59:59';

        $last = Capsule::table('mod_opennfse_logs')
            ->select(['id'])
            ->where('created_at', '<=', $to)
            ->orderBy('id', 'desc')
            ->first();
        $lastId = $last ? (int) ($last->id ?? 0) : 0;
        if ($lastId <= 0) {
            return ['total' => 0, 'recent' => []];
        }

        $before = Capsule::table('mod_opennfse_logs')
            ->select(['id'])
            ->where('created_at', '<', $from)
            ->orderBy('id', 'desc')
            ->first();
        $beforeId = $before ? (int) ($before->id ?? 0) : 0;
        if ($beforeId >= $lastId) {
            return ['total' => 0, 'recent' => []];
        }

        $total = (int) Capsule::table('mod_opennfse_logs')
            ->where('id', '>', $beforeId)
            ->where('id', '<=', $lastId)
            ->count();

        $rows = Capsule::table('mod_opennfse_logs as l')
            ->leftJoin('mod_opennfse_notas as n', 'n.id', '=', 'l.nota_id')
            ->select(['l.id', 'l.tipo', 'l.created_at', 'n.invoiceid as invoiceid'])
            ->where('l.id', '>', $beforeId)
            ->where('l.id', '<=', $lastId)
            ->orderBy('l.id', 'desc')
            ->limit(max(1, min(10, $limit)))
            ->get();
        $recent = [];
        foreach ($rows as $r) {
            $recent[] = [
                'id' => (int) ($r->id ?? 0),
                'tipo' => (string) ($r->tipo ?? ''),
                'created_at' => (string) ($r->created_at ?? ''),
                'invoiceid' => (int) ($r->invoiceid ?? 0),
            ];
        }

        return ['total' => $total, 'recent' => $recent];
    }
}
