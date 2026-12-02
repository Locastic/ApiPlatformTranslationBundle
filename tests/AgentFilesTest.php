<?php

declare(strict_types=1);

namespace Locastic\ApiPlatformTranslationBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The agent instructions and skills that Symfony AI Mate installs from
 * `extra.ai-mate` in composer.json.
 */
class AgentFilesTest extends TestCase
{
    private const ROOT = __DIR__.'/..';

    public function testComposerPointsToExistingFiles(): void
    {
        $aiMate = self::aiMateConfig();

        $this->assertFileExists(self::ROOT.'/'.$aiMate['instructions']);
        $this->assertNotEmpty($aiMate['skills']);

        foreach ($aiMate['skills'] as $directory) {
            $this->assertDirectoryExists(self::ROOT.'/'.$directory);
        }
    }

    #[DataProvider('provideSkills')]
    public function testSkillHasValidFrontMatter(string $directory): void
    {
        $frontMatter = self::frontMatter($directory.'/SKILL.md');
        $name = $frontMatter['name'] ?? '';
        $description = $frontMatter['description'] ?? '';

        $this->assertSame(basename($directory), $name, 'The skill name must match its directory.');
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name);
        $this->assertLessThanOrEqual(64, \strlen($name));
        $this->assertNotSame('', $description);
        $this->assertLessThanOrEqual(1024, \strlen($description));
    }

    #[DataProvider('provideSkills')]
    public function testSkillLinksStayInsideTheSkill(string $directory): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        $skillRoot = (string) realpath($directory);
        $badLinks = [];

        foreach ($files as $file) {
            if ('md' !== $file->getExtension()) {
                continue;
            }

            preg_match_all('/\]\(([^)#\s]+)(?:#[^)]*)?\)/', (string) file_get_contents($file->getPathname()), $matches);

            foreach ($matches[1] as $link) {
                if (preg_match('#^[a-z]+://#i', $link)) {
                    continue;
                }

                // Mate copies each skill directory alone, so a link must
                // resolve to a file inside it.
                $target = realpath($file->getPath().'/'.$link);
                if (false === $target || !str_starts_with($target, $skillRoot.'/')) {
                    $badLinks[] = $file->getFilename().': '.$link;
                }
            }
        }

        $this->assertSame([], $badLinks);
    }

    public function testInstructionsListEverySkill(): void
    {
        $instructions = (string) file_get_contents(self::ROOT.'/'.self::aiMateConfig()['instructions']);

        preg_match_all('/`(api-translation-[a-z-]+)`/', $instructions, $matches);
        $listed = array_values(array_unique($matches[1]));
        sort($listed);

        $shipped = array_map('basename', array_column(self::provideSkills(), 0));
        sort($shipped);

        $this->assertSame($shipped, $listed);
    }

    /**
     * INSTRUCTIONS.md stays short (Mate merges it into every project's agent
     * instructions), so it repeats only some rules, word for word.
     */
    public function testInstructionsRulesAreContext7Rules(): void
    {
        $context7 = json_decode((string) file_get_contents(self::ROOT.'/context7.json'), true, 512, \JSON_THROW_ON_ERROR);
        $instructions = (string) file_get_contents(self::ROOT.'/'.self::aiMateConfig()['instructions']);

        $this->assertSame(1, preg_match('/^### Rules\n\n((?:- .+\n)+)/m', $instructions, $matches), 'INSTRUCTIONS.md needs a "### Rules" list.');

        $rules = array_map(
            static fn (string $line): string => substr($line, 2),
            explode("\n", rtrim($matches[1])),
        );

        $this->assertSame([], array_values(array_diff($rules, $context7['rules'])), 'Each rule in INSTRUCTIONS.md must be a context7.json rule, word for word.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideSkills(): array
    {
        $skills = [];

        foreach (self::aiMateConfig()['skills'] as $skillsDirectory) {
            foreach (glob(self::ROOT.'/'.$skillsDirectory.'/*', \GLOB_ONLYDIR) ?: [] as $directory) {
                $skills[basename($directory)] = [$directory];
            }
        }

        return $skills;
    }

    /**
     * @return array{instructions: string, skills: list<string>}
     */
    private static function aiMateConfig(): array
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, \JSON_THROW_ON_ERROR);

        return $composer['extra']['ai-mate'];
    }

    /**
     * Reads the single-line `key: value` pairs of a Markdown front matter.
     *
     * @return array<string, string>
     */
    private static function frontMatter(string $file): array
    {
        $content = (string) file_get_contents($file);

        if (1 !== preg_match('/\A---\n(.*?)\n---\n/s', $content, $matches)) {
            return [];
        }

        $values = [];
        foreach (explode("\n", $matches[1]) as $line) {
            if (1 === preg_match('/^([a-z-]+):\s*(.+)$/', $line, $pair)) {
                $values[$pair[1]] = trim($pair[2]);
            }
        }

        return $values;
    }
}
