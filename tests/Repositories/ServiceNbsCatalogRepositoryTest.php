<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Repositories;

use OpenNfse\Repositories\ServiceNbsCatalogRepository;
use OpenNfse\Views\Ui;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** Descrição lida por conexão latin1 chega em latin1; o repositório devolve UTF-8. */
final class ServiceNbsCatalogRepositoryTest extends TestCase
{
    private const TABLE = 'mod_opennfse_service_nbs_catalog';

    protected function setUp(): void
    {
        parent::setUp();
        Capsule::reset();
        Capsule::$rows[self::TABLE] = [
            (object) ['id' => 1, 'codigo_servico' => '010301', 'nbs' => '115061000', 'descricao' => "Servi\xE7os de hospedagem"],
            (object) ['id' => 2, 'codigo_servico' => '010301', 'nbs' => '115090000', 'descricao' => 'Serviços de processamento de dados'],
        ];
    }

    protected function tearDown(): void
    {
        Capsule::reset();
        parent::tearDown();
    }

    public function testOpcoesDeNbsEmUtf8EJsonValido(): void
    {
        $options = (new ServiceNbsCatalogRepository())->getNbsOptionsByServiceCode();

        $this->assertSame([
            '010301' => [
                '115061000' => '115061000 - Serviços de hospedagem',
                '115090000' => '115090000 - Serviços de processamento de dados',
            ],
        ], $options);
        $this->assertIsString(json_encode($options, JSON_UNESCAPED_UNICODE));
    }

    public function testListaETelaDeEdicaoEmUtf8(): void
    {
        $repo = new ServiceNbsCatalogRepository();

        $rows = $repo->listAll();
        $this->assertSame('Serviços de hospedagem', $rows[0]['descricao']);
        $this->assertSame('Serviços de processamento de dados', $rows[1]['descricao']);
        $this->assertSame('Serviços de hospedagem', Ui::h($rows[0]['descricao']));

        $this->assertSame('Serviços de hospedagem', $repo->findById(1)['descricao']);
    }

    public function testEscapeHtmlNaoApagaTextoLatin1(): void
    {
        $this->assertSame('Serviços', Ui::h("Servi\xE7os"));
        $this->assertSame('a &amp; &lt;b&gt; &quot;ç&quot;', Ui::h('a & <b> "ç"'));
    }
}
