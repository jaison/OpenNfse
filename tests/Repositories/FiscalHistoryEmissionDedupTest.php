<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Repositories;

use OpenNfse\Repositories\FiscalHistoryRepository;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class FiscalHistoryEmissionDedupTest extends TestCase
{
    private const TABLE = 'mod_opennfse_notas_history';

    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Capsule::reset();
    }

    private function nota(array $overrides = []): array
    {
        return array_merge([
            'id' => 10,
            'invoiceid' => 1001,
            'userid' => 5,
            'status' => 'EMITIDA',
            'numero_nf' => '42',
            'id_dps' => 'DPS000000000000000000000000000000000000000001',
            'chave_acesso' => null,
            'xml_path' => null,
            'emitida_em' => '2026-01-10 10:00:00',
        ], $overrides);
    }

    /** Passa os inserts para as linhas da tabela, como o banco faria. */
    private function persistInserts(): void
    {
        $id = count(Capsule::$rows[self::TABLE] ?? []);
        foreach (Capsule::$inserts[self::TABLE] ?? [] as $insert) {
            Capsule::$rows[self::TABLE][] = (object) array_merge(['id' => ++$id], $insert);
        }
        Capsule::$inserts = [];
        Capsule::$updates = [];
        Capsule::$deletes = [];
        Capsule::$wheres = [];
    }

    private function fingerprint(string $invoiceId, string $numero, string $chave, string $emitidaEm): string
    {
        return sha1(implode('|', ['EMISSAO', $invoiceId, $numero, $chave, $emitidaEm]));
    }

    /** @return array<int, array<string, mixed>> */
    private function idWheres(): array
    {
        return array_values(array_filter(
            Capsule::$wheres[self::TABLE] ?? [],
            static fn (array $w): bool => array_key_exists('id', $w)
        ));
    }

    public function testConsultaCompletesTheRuntimeRowInsteadOfAddingAnother(): void
    {
        $repo = new FiscalHistoryRepository();
        $repo->recordEmission($this->nota(), 'runtime');
        $this->assertCount(1, Capsule::$inserts[self::TABLE]);
        $this->persistInserts();

        $repo->recordEmission($this->nota([
            'chave_acesso' => 'CHAVEFICTICIA0001',
            'xml_path' => 'nfse/fake.xml',
        ]), 'consulta');

        $this->assertSame([], Capsule::$inserts[self::TABLE] ?? []);
        $this->assertSame([], Capsule::$deletes);
        $this->assertCount(1, Capsule::$updates[self::TABLE]);
        $update = Capsule::$updates[self::TABLE][0];
        $this->assertSame('CHAVEFICTICIA0001', $update['chave_acesso']);
        $this->assertSame('nfse/fake.xml', $update['xml_path']);
        $this->assertSame($this->fingerprint('1001', '42', 'CHAVEFICTICIA0001', '2026-01-10 10:00:00'), $update['fingerprint']);
        $this->assertArrayNotHasKey('origem', $update);
        $this->assertArrayNotHasKey('created_at', $update);
        $this->assertSame([['id' => 1]], $this->idWheres());
    }

    public function testNullValuesDoNotEraseTheEarlierRow(): void
    {
        Capsule::$rows[self::TABLE] = [(object) [
            'id' => 3,
            'tipo_registro' => 'EMISSAO',
            'origem' => 'runtime',
            'invoiceid' => 1001,
            'id_dps' => 'DPS000000000000000000000000000000000000000001',
            'numero_nf' => '42',
            'chave_acesso' => null,
            'xml_path' => 'nfse/fake.xml',
            'emitida_em' => '2026-01-10 10:00:00',
            'fingerprint' => $this->fingerprint('1001', '42', '', '2026-01-10 10:00:00'),
        ]];

        (new FiscalHistoryRepository())->recordEmission($this->nota(['chave_acesso' => 'CHAVEFICTICIA0001']), 'consulta');

        $update = Capsule::$updates[self::TABLE][0];
        $this->assertArrayNotHasKey('xml_path', $update);
        $this->assertSame('CHAVEFICTICIA0001', $update['chave_acesso']);
        $this->assertSame([['id' => 3]], $this->idWheres());
    }

    public function testCompleteTwinIsKeptAndIncompleteRowIsDeleted(): void
    {
        $complete = $this->fingerprint('1001', '42', 'CHAVEFICTICIA0001', '2026-01-10 10:00:00');
        Capsule::$rows[self::TABLE] = [
            (object) [
                'id' => 3,
                'tipo_registro' => 'EMISSAO',
                'origem' => 'runtime',
                'invoiceid' => 1001,
                'id_dps' => 'DPS000000000000000000000000000000000000000001',
                'numero_nf' => '42',
                'chave_acesso' => null,
                'emitida_em' => '2026-01-10 10:00:00',
                'fingerprint' => $this->fingerprint('1001', '42', '', '2026-01-10 10:00:00'),
            ],
            (object) [
                'id' => 4,
                'tipo_registro' => 'EMISSAO',
                'origem' => 'consulta',
                'invoiceid' => 1001,
                'id_dps' => null,
                'numero_nf' => '42',
                'chave_acesso' => 'CHAVEFICTICIA0001',
                'emitida_em' => '2026-01-10 10:00:00',
                'fingerprint' => $complete,
            ],
        ];

        // A linha 4 não tem id_dps: só aparece pelo fingerprint completo.
        (new FiscalHistoryRepository())->recordEmission($this->nota([
            'chave_acesso' => 'CHAVEFICTICIA0001',
            'xml_path' => 'nfse/fake.xml',
        ]), 'consulta');

        $this->assertSame([], Capsule::$inserts[self::TABLE] ?? []);
        $this->assertSame([self::TABLE], Capsule::$deletes);
        $this->assertCount(1, Capsule::$updates[self::TABLE]);
        $this->assertArrayNotHasKey('fingerprint', Capsule::$updates[self::TABLE][0]);
        $this->assertSame([['id' => 4], ['id' => 3]], $this->idWheres());
    }

    public function testDifferentNotesSharingIdDpsStayAsTwoRows(): void
    {
        $repo = new FiscalHistoryRepository();
        $repo->recordEmission($this->nota(['chave_acesso' => 'CHAVEFICTICIA0001']), 'backfill');
        $this->persistInserts();

        // Homologação e produção com a mesma série e número: outra fatura, outra chave.
        $repo->recordEmission($this->nota([
            'id' => 11,
            'invoiceid' => 2002,
            'numero_nf' => '7',
            'chave_acesso' => 'CHAVEFICTICIA0002',
            'emitida_em' => '2026-02-01 09:00:00',
        ]), 'backfill');

        $this->assertCount(1, Capsule::$inserts[self::TABLE]);
        $this->assertSame([], Capsule::$updates[self::TABLE] ?? []);
        $this->assertSame([], Capsule::$deletes);
    }

    public function testSameInvoiceWithAnotherKeyIsNotMerged(): void
    {
        $repo = new FiscalHistoryRepository();
        $repo->recordEmission($this->nota(['chave_acesso' => 'CHAVEFICTICIA0001']), 'runtime');
        $this->persistInserts();

        $repo->recordEmission($this->nota(['chave_acesso' => 'CHAVEFICTICIA0003']), 'consulta');

        $this->assertCount(1, Capsule::$inserts[self::TABLE]);
        $this->assertSame([], Capsule::$updates[self::TABLE] ?? []);
    }

    public function testSameCallTwiceKeepsOneRow(): void
    {
        $repo = new FiscalHistoryRepository();
        $nota = $this->nota(['chave_acesso' => 'CHAVEFICTICIA0001']);
        $repo->recordEmission($nota, 'consulta');
        $this->persistInserts();

        $repo->recordEmission($nota, 'consulta');

        $this->assertSame([], Capsule::$inserts[self::TABLE] ?? []);
        $this->assertSame([], Capsule::$deletes);
        $this->assertCount(1, Capsule::$updates[self::TABLE]);
        $this->assertSame([['id' => 1]], $this->idWheres());
    }
}
