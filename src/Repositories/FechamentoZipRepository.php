<?php

declare(strict_types=1);

namespace OpenNfse\Repositories;

use WHMCS\Database\Capsule;

/**
 * Registro do download do ZIP por competência (Fechamento de Relatórios).
 *
 * Cada download que dá certo vira um log RELATORIOS_ZIP_BAIXADO em mod_opennfse_logs, com o
 * correlation_id "fechamento-zip:YYYY-MM". A leitura do último download de uma competência busca por
 * esse correlation_id, que tem índice (idx_mod_opennfse_logs_correlation_id, migração 020), mais o
 * tipo, em ordem decrescente de id e com LIMIT 1: lê só as poucas linhas daquela competência. Buscar
 * só pelo tipo (sem índice) varreria a tabela de logs inteira a cada página de Relatórios.
 */
final class FechamentoZipRepository
{
    /** Fora de Logs da API (LogRepository::NOT_API_TYPES). */
    public const TIPO = 'RELATORIOS_ZIP_BAIXADO';

    public function __construct(private ?LogRepository $logs = null)
    {
    }

    public static function correlationId(string $month): string
    {
        return 'fechamento-zip:' . $month;
    }

    /** Grava um download de ZIP da competência (YYYY-MM) feito pelo admin: XMLs no ZIP e documentos. */
    public function record(string $month, int $adminId, int $xmls, int $documents): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            return;
        }
        ($this->logs ?? new LogRepository())->insert(
            null,
            self::TIPO,
            json_encode([
                'competencia' => $month,
                'admin_id' => $adminId > 0 ? $adminId : null,
                'xmls' => $xmls,
                'documentos' => $documents,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null,
            null,
            self::correlationId($month)
        );
    }

    /**
     * Último download da competência: data, admin e nome do admin (tbladmins), ou null.
     *
     * @return array{at: string, admin_id: int, admin: string, xmls: int, documentos: int}|null
     */
    public function latest(string $month): ?array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            return null;
        }
        $row = Capsule::table('mod_opennfse_logs')
            ->select(['id', 'request', 'created_at'])
            ->where('correlation_id', self::correlationId($month))
            ->where('tipo', self::TIPO)
            ->orderBy('id', 'desc')
            ->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        $payload = json_decode((string) ($row['request'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $adminId = (int) ($payload['admin_id'] ?? 0);

        return [
            'at' => (string) ($row['created_at'] ?? ''),
            'admin_id' => $adminId,
            'admin' => $adminId > 0 ? $this->adminName($adminId) : '',
            'xmls' => (int) ($payload['xmls'] ?? 0),
            'documentos' => (int) ($payload['documentos'] ?? 0),
        ];
    }

    /** Nome do admin (nome e sobrenome, ou o usuário), ou '' quando não existe. */
    public function adminName(int $adminId): string
    {
        try {
            $row = Capsule::table('tbladmins')->where('id', $adminId)->first();
        } catch (\Throwable $e) {
            return '';
        }
        if ($row === null) {
            return '';
        }
        $row = (array) $row;
        $name = trim(trim((string) ($row['firstname'] ?? '')) . ' ' . trim((string) ($row['lastname'] ?? '')));

        return $name !== '' ? $name : trim((string) ($row['username'] ?? ''));
    }
}
