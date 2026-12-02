<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Services;

use OpenNfse\Api\SdkAdapterInterface;
use OpenNfse\Dto\CancelarResult;
use OpenNfse\Dto\ConsultarDpsResult;
use OpenNfse\Dto\ConsultarNfseResult;
use OpenNfse\Dto\EmitirResult;
use OpenNfse\Exceptions\NfseModuleException;
use OpenNfse\Exceptions\NfseValidationException;
use OpenNfse\Services\PreviousDpsCheck;
use OpenNfse\Services\QueueErrorClassifierService;
use PHPUnit\Framework\TestCase;

/** Conferência da DPS anterior antes de uma DPS nova. Dados fictícios. */
final class PreviousDpsCheckTest extends TestCase
{
    private const ID_DPS = 'DPS355030821234567800019500001000000000000134';
    private const CHAVE = '35503082123456780001950000000000006812345678901234';

    private static function dpsXml(string $cpf = '12345678909', string $valor = '100.00'): string
    {
        return '<DPS xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infDPS Id="' . self::ID_DPS . '">'
            . '<toma><CPF>' . $cpf . '</CPF><xNome>Maria</xNome></toma>'
            . '<valores><vServPrest><vServ>' . $valor . '</vServ></vServPrest></valores></infDPS></DPS>';
    }

    private static function nfseXml(string $cpf = '12345678909', string $valor = '100.00'): string
    {
        return '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01"><infNFSe Id="NFS' . self::CHAVE . '">'
            . '<nNFSe>68</nNFSe><DPS versao="1.01"><infDPS Id="' . self::ID_DPS . '">'
            . '<toma><CPF>' . $cpf . '</CPF><xNome>Maria</xNome></toma>'
            . '<valores><vServPrest><vServ>' . $valor . '</vServ></vServPrest></valores></infDPS></DPS></infNFSe></NFSe>';
    }

    /**
     * @param ConsultarDpsResult $dps resposta da consulta da DPS
     */
    private function adapter(ConsultarDpsResult $dps, ?ConsultarNfseResult $nfse = null): SdkAdapterInterface
    {
        return new class ($dps, $nfse) implements SdkAdapterInterface {
            /** @var string[] */
            public array $calls = [];

            public function __construct(private ConsultarDpsResult $dps, private ?ConsultarNfseResult $nfse)
            {
            }

            public function emitir(array $sdkConfig, object $dpsData, ?string $schemaDps = null): EmitirResult
            {
                $this->calls[] = 'emitir';

                return new EmitirResult(success: true, errorType: null);
            }

            public function consultarNfse(array $sdkConfig, string $chaveAcesso): ConsultarNfseResult
            {
                $this->calls[] = 'consultarNfse:' . $chaveAcesso;

                return $this->nfse ?? new ConsultarNfseResult(found: false, errorMessage: 'sem resposta');
            }

            public function consultarDps(array $sdkConfig, string $idDps): ConsultarDpsResult
            {
                $this->calls[] = 'consultarDps:' . $idDps;

                return $this->dps;
            }

            public function cancelarNfse(array $sdkConfig, object $eventoData): CancelarResult
            {
                $this->calls[] = 'cancelarNfse';

                return new CancelarResult(success: false);
            }

            public function baixarDfe(array $sdkConfig, int $nsu, ?string $cnpjConsulta = null, bool $lote = true): array
            {
                return [];
            }
        };
    }

    /**
     * @return array{0: ?bool, 1: array, 2: array, 3: array, 4: ?\Throwable}
     *               retorno, NFS-e registradas, logs, mensagens gravadas na nota, exceção
     */
    private function resolve(SdkAdapterInterface $adapter, string $dpsXml): array
    {
        $registradas = [];
        $logs = [];
        $mensagens = [];
        $retorno = null;
        $erro = null;
        try {
            $retorno = PreviousDpsCheck::resolve(
                $adapter,
                [],
                self::ID_DPS,
                $dpsXml,
                static function (string $chave, string $xml) use (&$registradas): void {
                    $registradas[] = $chave;
                },
                static function (string $tipo, array $request, array $response) use (&$logs): void {
                    $logs[] = [$tipo, $request, $response];
                },
                static function (string $mensagem) use (&$mensagens): void {
                    $mensagens[] = $mensagem;
                }
            );
        } catch (\Throwable $e) {
            $erro = $e;
        }

        return [$retorno, $registradas, $logs, $mensagens, $erro];
    }

    public function testFoundIsRegisteredWithoutNewDps(): void
    {
        $adapter = $this->adapter(
            new ConsultarDpsResult(found: true, idDps: self::ID_DPS, chaveAcesso: self::CHAVE),
            new ConsultarNfseResult(found: true, chaveAcesso: self::CHAVE, nfseXml: self::nfseXml())
        );

        [$retorno, $registradas, $logs, , $erro] = $this->resolve($adapter, self::dpsXml());

        self::assertNull($erro);
        self::assertFalse($retorno, 'não deve seguir com a DPS nova');
        self::assertSame([self::CHAVE], $registradas);
        self::assertSame(PreviousDpsCheck::LOG_FOUND, $logs[0][0]);
        self::assertSame(['idDps' => self::ID_DPS], $logs[0][1]);
        self::assertSame(['chaveAcesso' => self::CHAVE], $logs[0][2]);
        self::assertNotContains('emitir', $adapter->calls);
    }

    /**
     * @dataProvider naoEncontradaProvider
     */
    public function testNotFoundAllowsNewDps(string $erro, string $raw): void
    {
        $adapter = $this->adapter(new ConsultarDpsResult(found: false, idDps: self::ID_DPS, errorMessage: $erro, rawResponse: $raw));

        [$retorno, $registradas, $logs, $mensagens, $excecao] = $this->resolve($adapter, self::dpsXml());

        self::assertNull($excecao);
        self::assertTrue($retorno);
        self::assertSame([], $registradas);
        self::assertSame([], $mensagens);
        self::assertSame(PreviousDpsCheck::LOG_CHECK, $logs[0][0]);
        self::assertSame(PreviousDpsCheck::NOT_FOUND, $logs[0][2]['decisao']);
    }

    public static function naoEncontradaProvider(): array
    {
        return [
            '404' => ['Erro na requisição: Client error: `GET .../dps/1` resulted in a `404 Not Found` response', ''],
            'E2404' => ['Erro na requisição', '{"erros":[{"Codigo":"E2404","Descricao":"Não foi gerada uma NFS-e com o identificador de DPS informado."}]}'],
        ];
    }

    /**
     * @dataProvider consultaInconclusivaProvider
     */
    public function testInconclusiveConsultaBlocksNewDpsAndIsRetryable(ConsultarDpsResult $dps): void
    {
        $adapter = $this->adapter($dps);

        [$retorno, $registradas, $logs, $mensagens, $erro] = $this->resolve($adapter, self::dpsXml());

        self::assertNull($retorno);
        self::assertInstanceOf(NfseModuleException::class, $erro);
        self::assertNotInstanceOf(NfseValidationException::class, $erro);
        self::assertSame(PreviousDpsCheck::pendingMessage(self::ID_DPS), $erro->getMessage());
        self::assertSame([$erro->getMessage()], $mensagens);
        self::assertSame([], $registradas);
        self::assertSame(PreviousDpsCheck::UNKNOWN, $logs[0][2]['decisao']);
        self::assertTrue((new QueueErrorClassifierService())->isRetryable($erro->getMessage()));
    }

    public static function consultaInconclusivaProvider(): array
    {
        return [
            '503' => [new ConsultarDpsResult(found: false, idDps: self::ID_DPS, errorMessage: 'Server error: 503 Service Unavailable')],
            'rede' => [new ConsultarDpsResult(found: false, idDps: self::ID_DPS, errorMessage: 'cURL error 28: Operation timed out')],
            'E2400 nas duas formas' => [new ConsultarDpsResult(found: false, idDps: self::ID_DPS, errorMessage: 'E2400 Identificador mal formado')],
            'sem chave' => [new ConsultarDpsResult(found: true, idDps: self::ID_DPS, chaveAcesso: null)],
            '500 pelo código HTTP' => [new ConsultarDpsResult(
                found: false,
                idDps: self::ID_DPS,
                errorMessage: 'Erro na requisição: Server error',
                httpStatus: 500
            )],
            '500 no texto do Guzzle' => [new ConsultarDpsResult(
                found: false,
                idDps: self::ID_DPS,
                errorMessage: 'Erro na requisição: Server error: `GET https://sefin.example/SefinNacional/dps/'
                    . substr(self::ID_DPS, 3) . '` resulted in a `500 Internal Server Error` response'
            )],
            '502' => [new ConsultarDpsResult(found: false, idDps: self::ID_DPS, errorMessage: 'Server error', httpStatus: 502)],
            '504' => [new ConsultarDpsResult(found: false, idDps: self::ID_DPS, errorMessage: 'Server error', httpStatus: 504)],
            'E999' => [new ConsultarDpsResult(
                found: false,
                idDps: self::ID_DPS,
                errorMessage: 'Erro na requisição',
                rawResponse: '{"erros":[{"Codigo":"E999","Descricao":"Erro não catalogado"}]}'
            )],
            '500 com E2404 no corpo continua inconclusiva' => [new ConsultarDpsResult(
                found: false,
                idDps: self::ID_DPS,
                errorMessage: 'Erro na requisição: Server error',
                rawResponse: '{"erros":[{"Codigo":"E2404","Descricao":"x"}]}',
                httpStatus: 500
            )],
        ];
    }

    public function testNfseNotDownloadedBlocksNewDps(): void
    {
        $adapter = $this->adapter(new ConsultarDpsResult(found: true, idDps: self::ID_DPS, chaveAcesso: self::CHAVE));

        [$retorno, $registradas, , , $erro] = $this->resolve($adapter, self::dpsXml());

        self::assertNull($retorno);
        self::assertInstanceOf(NfseModuleException::class, $erro);
        self::assertSame([], $registradas);
    }

    public function testNfseOfAnotherTomadorBlocksForManualReview(): void
    {
        $adapter = $this->adapter(
            new ConsultarDpsResult(found: true, idDps: self::ID_DPS, chaveAcesso: self::CHAVE),
            new ConsultarNfseResult(found: true, chaveAcesso: self::CHAVE, nfseXml: self::nfseXml('11144477735'))
        );

        [$retorno, $registradas, $logs, $mensagens, $erro] = $this->resolve($adapter, self::dpsXml());

        self::assertNull($retorno);
        self::assertInstanceOf(NfseValidationException::class, $erro);
        self::assertStringContainsString('Não reemita', $erro->getMessage());
        self::assertSame([$erro->getMessage()], $mensagens);
        self::assertSame([], $registradas);
        self::assertSame(PreviousDpsCheck::MISMATCH, $logs[0][2]['decisao']);
    }

    /**
     * @dataProvider statusProvider
     */
    public function testWhichNotasAreChecked(array $nota, string $reuse, bool $esperado): void
    {
        self::assertSame($esperado, PreviousDpsCheck::needsCheck($nota, $reuse));
    }

    public static function statusProvider(): array
    {
        $id = self::ID_DPS;

        return [
            'sem nota' => [[], '', false],
            'EMITIDA' => [['status' => 'EMITIDA', 'id_dps' => $id], '', false],
            'CANCELADA' => [['status' => 'CANCELADA', 'id_dps' => $id], '', false],
            'ERRO' => [['status' => 'ERRO', 'id_dps' => $id, 'erro_api' => 'Falha ao consultar'], '', true],
            'PROCESSANDO' => [['status' => 'PROCESSANDO', 'id_dps' => $id], '', true],
            'ERRO sem id_dps' => [['status' => 'ERRO', 'id_dps' => ''], '', false],
            'reenvio da mesma DPS' => [['status' => 'PROCESSANDO', 'id_dps' => $id], $id, false],
            'REJEITADA de negócio' => [
                ['status' => 'REJEITADA', 'id_dps' => $id, 'erro_api' => 'Erro na emissão: [{"Codigo":"E0312","Descricao":"Código de tributação nacional inexistente"}]'],
                '',
                false,
            ],
            'REJEITADA por leiaute' => [
                ['status' => 'REJEITADA', 'id_dps' => $id, 'erro_api' => 'Rejeição de leiaute da DPS (E1235): ...'],
                '',
                false,
            ],
            'REJEITADA E999' => [['status' => 'REJEITADA', 'id_dps' => $id, 'erro_api' => 'Erro na emissão: E999 erro não catalogado'], '', true],
            'REJEITADA E0014 sem vínculo' => [
                ['status' => 'REJEITADA', 'id_dps' => $id, 'erro_api' => 'A SEFIN já tem uma NFS-e para esta DPS (série 900, DPS nº 134), mas não foi possível vinculá-la'],
                '',
                true,
            ],
            'REJEITADA indisponível' => [['status' => 'REJEITADA', 'id_dps' => $id, 'erro_api' => '503 Service Unavailable'], '', true],
            'REJEITADA sem motivo' => [['status' => 'REJEITADA', 'id_dps' => $id, 'erro_api' => ''], '', true],
        ];
    }

    public function testEmitidaAndCanceladaNeverConsultSefin(): void
    {
        $adapter = $this->adapter(new ConsultarDpsResult(found: true, idDps: self::ID_DPS, chaveAcesso: self::CHAVE));
        foreach (['EMITIDA', 'CANCELADA'] as $status) {
            $nota = ['status' => $status, 'id_dps' => self::ID_DPS];
            if (PreviousDpsCheck::needsCheck($nota)) {
                PreviousDpsCheck::check($adapter, [], self::ID_DPS, self::dpsXml());
            }
        }

        self::assertSame([], $adapter->calls);
    }
}
