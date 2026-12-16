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
        [$beforeId, $lastId] = $this->periodIdRange($start, $end);
        if ($lastId <= 0 || $beforeId >= $lastId) {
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

    /**
     * Faixa de ids de um período (Y-m-d, dias inteiros), pelo mesmo raciocínio de periodSummary(): o id
     * cresce com created_at. Devolve [id antes do início, último id até o fim]; vazio quando o primeiro
     * é >= o segundo.
     *
     * @return array{0: int, 1: int}
     */
    public function periodIdRange(string $start, string $end): array
    {
        $last = Capsule::table('mod_opennfse_logs')
            ->select(['id'])
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->orderBy('id', 'desc')
            ->first();
        $lastId = $last ? (int) ($last->id ?? 0) : 0;
        if ($lastId <= 0) {
            return [0, 0];
        }

        $before = Capsule::table('mod_opennfse_logs')
            ->select(['id'])
            ->where('created_at', '<', $start . ' 00:00:00')
            ->orderBy('id', 'desc')
            ->first();

        return [$before ? (int) ($before->id ?? 0) : 0, $lastId];
    }

    /**
     * Grupos de tipo da tela de Logs, por prefixo do tipo gravado. Tipos fora dos grupos (alertas,
     * atualizador, cron, relatórios) só aparecem em "Todos".
     */
    public const GROUPS = [
        'emissao' => ['label' => 'Emissão', 'desc' => 'EMISSAO_*, REEMISSAO_*, DPS_* e CONSULTA_*', 'prefixes' => ['EMISSAO_', 'REEMISSAO_', 'DPS_', 'CONSULTA_']],
        'cancelamento' => ['label' => 'Cancelamento', 'desc' => 'CANCELAMENTO_*', 'prefixes' => ['CANCELAMENTO_']],
        'email_pdf' => ['label' => 'E-mail e PDF', 'desc' => 'EMAIL_* e DANFSE_*', 'prefixes' => ['EMAIL_', 'DANFSE_']],
        'fila' => ['label' => 'Fila', 'desc' => 'QUEUE_*', 'prefixes' => ['QUEUE_']],
    ];

    /** Grupo de um tipo de log (chave de GROUPS) ou '' quando ele não está em nenhum. */
    public static function groupOf(string $tipo): string
    {
        $tipo = strtoupper(trim($tipo));
        foreach (self::GROUPS as $key => $group) {
            foreach ($group['prefixes'] as $prefix) {
                if (str_starts_with($tipo, $prefix)) {
                    return $key;
                }
            }
        }

        return '';
    }

    /** Tipo que registra um erro: termina em _ERROR ou _ERRO (QUEUE_ERROR, DANFSE_PDF_ERROR, NFSE_ALERTA_ERRO...). */
    public static function isErrorType(string $tipo): bool
    {
        $tipo = strtoupper(trim($tipo));

        return str_ends_with($tipo, '_ERROR') || str_ends_with($tipo, '_ERRO');
    }

    /**
     * Filtra a consulta pelo grupo (LIKE por prefixo, com o _ escapado). Grupo desconhecido não filtra.
     *
     * @param mixed $q query builder
     */
    public static function applyGroupFilter($q, string $grupo, string $column = 'l.tipo'): void
    {
        $prefixes = self::GROUPS[$grupo]['prefixes'] ?? [];
        if ($prefixes === []) {
            return;
        }
        $q->where(static function ($w) use ($prefixes, $column) {
            foreach ($prefixes as $i => $prefix) {
                $like = str_replace('_', '\\_', $prefix) . '%';
                $i === 0 ? $w->where($column, 'like', $like) : $w->orWhere($column, 'like', $like);
            }
        });
    }

    /**
     * Quantidade de logs por tipo. Com faixa de ids (periodIdRange), conta só o período, pela chave
     * primária; sem faixa, a tabela toda (a mesma varredura da lista de tipos que a tela já fazia).
     *
     * @param array{0: int, 1: int}|null $idRange
     * @return array<string, int> tipo => quantidade, em ordem de tipo
     */
    public function countByType(?array $idRange = null, int $limit = 200): array
    {
        $q = Capsule::table('mod_opennfse_logs')
            ->select(['tipo', Capsule::raw('COUNT(*) as total')]);
        if ($idRange !== null) {
            if ($idRange[1] <= 0 || $idRange[0] >= $idRange[1]) {
                return [];
            }
            $q->where('id', '>', $idRange[0])->where('id', '<=', $idRange[1]);
        }
        $out = [];
        foreach ($q->groupBy('tipo')->orderBy('tipo', 'asc')->limit($limit)->get() as $r) {
            $tipo = trim((string) ($r->tipo ?? ''));
            if ($tipo !== '') {
                $out[$tipo] = (int) ($r->total ?? 0);
            }
        }

        return $out;
    }

    /**
     * Último log gravado (id, tipo, data e fatura da nota), pela chave primária; com $maxId, o último
     * até esse id (o fim de um período, de periodIdRange).
     *
     * @return array{id: int, tipo: string, created_at: string, invoiceid: int}|null
     */
    public function latest(?int $maxId = null): ?array
    {
        $q = Capsule::table('mod_opennfse_logs as l')
            ->leftJoin('mod_opennfse_notas as n', 'n.id', '=', 'l.nota_id')
            ->select(['l.id', 'l.tipo', 'l.created_at', 'n.invoiceid as invoiceid']);
        if ($maxId !== null) {
            $q->where('l.id', '<=', $maxId);
        }
        $r = $q->orderBy('l.id', 'desc')->first();

        return $r ? [
            'id' => (int) ($r->id ?? 0),
            'tipo' => (string) ($r->tipo ?? ''),
            'created_at' => (string) ($r->created_at ?? ''),
            'invoiceid' => (int) ($r->invoiceid ?? 0),
        ] : null;
    }
}
