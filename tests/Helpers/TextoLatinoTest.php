<?php

declare(strict_types=1);

namespace OpenNfse\Tests\Helpers;

use OpenNfse\Helpers\TextoLatino;
use PHPUnit\Framework\TestCase;

final class TextoLatinoTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function conversoes(): array
    {
        return [
            'russo' => ['Иван Петренко', 'Ivan Petrenko'],
            'ucraniano' => ['Євгенія Їжакевич Ґудзь', 'Yevgeniya Yizhakevich Gudz'],
            'maiúsculas' => ['ЩУКИН Юрий', 'SHCHUKIN Yuriy'],
            'grego' => ['Γιώργος Παπαδόπουλος', 'Giorgos Papadopoylos'],
            'português intacto' => ['João Conceição & Irmãos Ltda. Nº 5, à Praça', 'João Conceição & Irmãos Ltda. Nº 5, à Praça'],
            'acento decomposto' => ["Joa\u{0303}o", 'João'],
            'misto' => ['Acme Ромашка São José', 'Acme Romashka São José'],
            'pontuação tipográfica' => ["D’Ávila — Мар’яна…", "D'Ávila - Mar'yana..."],
            'latino estendido' => ['Łukasz Dvořák', 'Lukasz Dvorák'],
            'latin1 bruto' => ["Jos\xE9", 'José'],
            'espaços' => ["  Иван\t\u{3000}Петренко\n", 'Ivan Petrenko'],
            'só símbolos' => ['★★ ✓', ''],
            'símbolos com pontuação' => ['★ - (★)', ''],
            'vazio' => ['', ''],
        ];
    }

    /**
     * @dataProvider conversoes
     */
    public function testComESemIntl(string $entrada, string $esperado): void
    {
        foreach ([null, false] as $intl) {
            $saida = TextoLatino::converter($entrada, $intl);
            $this->assertSame($esperado, $saida, var_export($intl, true));
        }
    }

    public function testOutroAlfabetoDependeDaIntl(): void
    {
        $this->assertSame('', TextoLatino::converter('李明', false));

        if (!class_exists(\Transliterator::class)) {
            $this->markTestSkipped('Sem a extensão intl.');
        }
        $this->assertSame('li ming', TextoLatino::converter('李明'));
    }
}
