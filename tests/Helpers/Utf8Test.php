<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Helpers;

use OpenNfse\Helpers\Utf8;
use PHPUnit\Framework\TestCase;

/** Texto vindo de conexão latin1: converte para UTF-8 sem mexer no que já é UTF-8. */
final class Utf8Test extends TestCase
{
    public function testUtf8ValidoVoltaIgual(): void
    {
        $this->assertSame('Serviços de hospedagem', Utf8::normalizar('Serviços de hospedagem'));
        $this->assertSame('', Utf8::normalizar(''));
        $this->assertSame('ASCII puro', Utf8::normalizar('ASCII puro'));
        $this->assertSame('emoji 😀 e ção', Utf8::normalizar('emoji 😀 e ção'));
    }

    public function testLatin1ViraUtf8(): void
    {
        $this->assertSame('Serviços', Utf8::normalizar("Servi\xE7os"));
        $this->assertSame('não classificados', Utf8::normalizar("n\xE3o classificados"));
        $this->assertSame('ÁÉÍÓÚ', Utf8::normalizar("\xC1\xC9\xCD\xD3\xDA"));
    }

    public function testBytesDoWindows1252(): void
    {
        // 0x93/0x94 são aspas curvas e 0x96 é o travessão curto no Windows-1252 (o "latin1" do MySQL).
        $this->assertSame('“a” – b', Utf8::normalizar("\x93a\x94 \x96 b"));
    }

    public function testNormalizarValorPercorreArraysEChaves(): void
    {
        $this->assertSame(
            ['010301' => ['115061000' => '115061000 - Serviços'], "a\xC3\xA7" => 'ok', 1 => 2, 'x' => null],
            Utf8::normalizarValor(['010301' => ['115061000' => "115061000 - Servi\xE7os"], "a\xE7" => 'ok', 1 => 2, 'x' => null])
        );
    }

    public function testJsonParaScriptComTextoLatin1(): void
    {
        $this->assertSame(
            '{"010301":{"115061000":"115061000 - Serviços"}}',
            Utf8::jsonParaScript(['010301' => ['115061000' => "115061000 - Servi\xE7os"]])
        );
    }

    public function testJsonParaScriptEscapaFechamentoDeTag(): void
    {
        $json = Utf8::jsonParaScript(['x' => '</script><b>&']);
        $this->assertStringNotContainsString('</script>', $json);
        $this->assertSame(['x' => '</script><b>&'], json_decode($json, true));
    }

    public function testJsonParaScriptEscalar(): void
    {
        $this->assertSame('"115061000"', Utf8::jsonParaScript('115061000', '""'));
        $this->assertSame('""', Utf8::jsonParaScript('', '""'));
    }

    public function testJsonParaScriptUsaFallbackQuandoNaoCodifica(): void
    {
        $this->assertSame('{}', Utf8::jsonParaScript(['n' => NAN]));
        $this->assertSame('""', Utf8::jsonParaScript(NAN, '""'));
    }
}
