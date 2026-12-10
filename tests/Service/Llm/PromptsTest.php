<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Service\Llm\Prompts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PromptsTest extends TestCase
{
    private string $verzeichnis;

    protected function setUp(): void
    {
        $this->verzeichnis = sys_get_temp_dir().'/jobfinder-prompts-'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->verzeichnis);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->verzeichnis);
    }

    public function testLiestVersionUndText(): void
    {
        file_put_contents($this->verzeichnis.'/test.md', "---\nprompt_version: 3\n---\nDu bist hilfreich.\n\nZweiter Absatz.\n");

        $prompt = (new Prompts($this->verzeichnis))->laden('test');

        self::assertSame('test', $prompt->name);
        self::assertSame(3, $prompt->version);
        self::assertSame("Du bist hilfreich.\n\nZweiter Absatz.", $prompt->text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function kaputteDateien(): iterable
    {
        yield 'ohne Kopf' => ["Nur Text\n", 'keinen Kopf'];
        yield 'ohne Version' => ["---\nautor: x\n---\nText\n", 'prompt_version'];
        yield 'Version 0' => ["---\nprompt_version: 0\n---\nText\n", 'prompt_version'];
        yield 'Version als Text' => ["---\nprompt_version: \"2\"\n---\nText\n", 'prompt_version'];
        yield 'leer' => ["---\nprompt_version: 1\n---\n\n", 'leer'];
    }

    #[DataProvider('kaputteDateien')]
    public function testKaputteDateienWerdenAbgelehnt(string $inhalt, string $meldung): void
    {
        file_put_contents($this->verzeichnis.'/kaputt.md', $inhalt);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($meldung);
        (new Prompts($this->verzeichnis))->laden('kaputt');
    }

    public function testFehlendeDatei(): void
    {
        $this->expectExceptionMessage('fehlt');
        (new Prompts($this->verzeichnis))->laden('gibtsnicht');
    }

    public function testNamenMitPfadangabenWerdenAbgelehnt(): void
    {
        $this->expectExceptionMessage('Ungültiger Prompt-Name');
        (new Prompts($this->verzeichnis))->laden('../geheim');
    }

    public function testDieDateienImRepoSindLesbar(): void
    {
        $prompts = new Prompts(\dirname(__DIR__, 3).'/prompts');

        foreach (glob(\dirname(__DIR__, 3).'/prompts/*.md') ?: [] as $datei) {
            $prompt = $prompts->laden(basename($datei, '.md'));
            self::assertGreaterThanOrEqual(1, $prompt->version);
        }
        self::assertSame(1, $prompts->laden('probe')->version);
    }
}
