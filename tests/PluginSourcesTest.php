<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Webrium\App;
use Webrium\Console\Plugin\PluginExport;
use Webrium\Console\Plugin\PluginNew;
use Webrium\Directory;

/**
 * Plugin definitions and exported archives live in one or more sources, each a
 * {definitions, dist} directory pair. Without `console.plugins.sources` the
 * single definitions/dist pair (or its defaults) is the one and only source.
 */
class PluginSourcesTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/webrium_plugin_sources_' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        App::initialize($this->tmpDir);
        Directory::initDefaultStructure();

        foreach (['app/Controllers', 'app/Models', 'app/Routes', 'app/Config', 'storage/logs', 'storage/app'] as $dir) {
            mkdir($this->tmpDir . '/' . $dir, 0755, true);
        }
        file_put_contents($this->tmpDir . '/app/Controllers/ExampleController.php', '<?php // example');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    // ---- unchanged behavior --------------------------------------------

    public function testWithoutConfigTheDefaultDirectoriesAreUsed(): void
    {
        $this->createDefinition('plain');
        $this->assertFileExists($this->tmpDir . '/storage/app/plugins/definitions/plain.json');

        $this->export('plain');
        $this->assertFileExists($this->tmpDir . '/storage/app/plugins/dist/plain-v1.0.0.zip');
    }

    public function testTheSingleDefinitionsAndDistPairStillWorks(): void
    {
        $this->config(['definitions' => 'authoring/defs', 'dist' => 'authoring/out']);

        $this->createDefinition('legacy');
        $this->assertFileExists($this->tmpDir . '/authoring/defs/legacy.json');

        $this->export('legacy');
        $this->assertFileExists($this->tmpDir . '/authoring/out/legacy-v1.0.0.zip');
    }

    public function testASingleKeyKeepsTheDefaultForTheOther(): void
    {
        $this->config(['dist' => 'authoring/out']);

        $this->createDefinition('half');
        $this->assertFileExists($this->tmpDir . '/storage/app/plugins/definitions/half.json');

        $this->export('half');
        $this->assertFileExists($this->tmpDir . '/authoring/out/half-v1.0.0.zip');
    }

    // ---- sources ---------------------------------------------------------

    public function testNewCreatesInTheFirstSourceByDefault(): void
    {
        $this->useTwoSources();

        $this->createDefinition('first');

        $this->assertFileExists($this->tmpDir . '/shared/defs/first.json');
        $this->assertFileDoesNotExist($this->tmpDir . '/site/defs/first.json');
    }

    public function testNewCanTargetANamedSource(): void
    {
        $this->useTwoSources();

        $this->createDefinition('local-one', 'site');

        $this->assertFileExists($this->tmpDir . '/site/defs/local-one.json');
        $this->assertFileDoesNotExist($this->tmpDir . '/shared/defs/local-one.json');
    }

    public function testNewRefusesAnUnknownSource(): void
    {
        $this->useTwoSources();

        $tester = $this->tester(new PluginNew());
        $tester->execute(['name' => 'oops', '--source' => 'nope']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString("Unknown plugin source 'nope'", $tester->getDisplay());
        $this->assertStringContainsString('shared, site', $tester->getDisplay());
    }

    public function testNewRefusesANameThatExistsInAnotherSource(): void
    {
        $this->useTwoSources();
        $this->createDefinition('taken', 'shared');

        $tester = $this->tester(new PluginNew());
        $tester->execute(['name' => 'taken', '--source' => 'site']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString("'shared' plugin source", $tester->getDisplay());
        $this->assertFileDoesNotExist($this->tmpDir . '/site/defs/taken.json');
    }

    public function testExportWritesToTheDistOfTheSourceThatHoldsTheDefinition(): void
    {
        $this->useTwoSources();
        $this->createDefinition('core-plugin', 'shared');
        $this->createDefinition('site-plugin', 'site');

        $this->export('core-plugin');
        $this->export('site-plugin');

        $this->assertFileExists($this->tmpDir . '/shared/out/core-plugin-v1.0.0.zip');
        $this->assertFileDoesNotExist($this->tmpDir . '/site/out/core-plugin-v1.0.0.zip');
        $this->assertFileExists($this->tmpDir . '/site/out/site-plugin-v1.0.0.zip');
        $this->assertFileDoesNotExist($this->tmpDir . '/shared/out/site-plugin-v1.0.0.zip');
    }

    public function testExportRefusesADefinitionFoundInSeveralSources(): void
    {
        $this->useTwoSources();
        $this->createDefinition('twin', 'shared');
        mkdir($this->tmpDir . '/site/defs', 0755, true);
        copy($this->tmpDir . '/shared/defs/twin.json', $this->tmpDir . '/site/defs/twin.json');

        $tester = $this->tester(new PluginExport());
        $tester->execute(['name' => 'twin', 'version' => '1.0.0']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('more than one plugin source: shared, site', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->tmpDir . '/shared/out/twin-v1.0.0.zip');
    }

    public function testExportReportsEverySearchedDirectoryWhenMissing(): void
    {
        $this->useTwoSources();

        $tester = $this->tester(new PluginExport());
        $tester->execute(['name' => 'ghost', 'version' => '1.0.0']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Definition file not found', $tester->getDisplay());
        $this->assertStringContainsString('shared/defs', $tester->getDisplay());
        $this->assertStringContainsString('site/defs', $tester->getDisplay());
    }

    public function testUnnamedSourcesGetPositionalNames(): void
    {
        $this->config(['sources' => [
            ['definitions' => 'a/defs', 'dist' => 'a/out'],
            ['definitions' => 'b/defs', 'dist' => 'b/out'],
        ]]);

        $this->createDefinition('second', 'source-2');

        $this->assertFileExists($this->tmpDir . '/b/defs/second.json');
    }

    // ---- invalid configuration ------------------------------------------

    /**
     * @dataProvider invalidConfigProvider
     */
    public function testInvalidSourcesConfigIsRejected(array $plugins, string $message): void
    {
        $this->config($plugins);

        $tester = $this->tester(new PluginNew());
        $tester->execute(['name' => 'anything']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($message, $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($this->tmpDir . '/storage/app/plugins/definitions');
    }

    public static function invalidConfigProvider(): array
    {
        $pair = ['definitions' => 'x/defs', 'dist' => 'x/out'];

        return [
            'sources with the single pair' => [
                ['sources' => [$pair], 'dist' => 'y/out'],
                "Use either 'console.plugins.sources'",
            ],
            'sources is not a list' => [['sources' => 'x/defs'], 'must be a non-empty array'],
            'sources is empty' => [['sources' => []], 'must be a non-empty array'],
            'entry is not an object' => [['sources' => ['x/defs']], 'must be an object'],
            'entry without dist' => [['sources' => [['definitions' => 'x/defs']]], 'sources[0].dist'],
            'entry with an empty definitions' => [
                ['sources' => [['definitions' => ' ', 'dist' => 'x/out']]],
                'sources[0].definitions',
            ],
            'entry with an unknown key' => [['sources' => [$pair + ['extra' => 1]]], 'Unknown key(s)'],
            'entry with a bad name' => [['sources' => [$pair + ['name' => 'a b']]], 'sources[0].name'],
            'duplicate names' => [
                ['sources' => [
                    $pair + ['name' => 'same'],
                    ['name' => 'same', 'definitions' => 'y/defs', 'dist' => 'y/out'],
                ]],
                "Duplicate console.plugins source name 'same'",
            ],
            'shared directory' => [
                ['sources' => [$pair, ['definitions' => 'y/defs', 'dist' => 'x/out']]],
                'distinct location',
            ],
            'path outside the project' => [
                ['sources' => [['definitions' => '../defs', 'dist' => 'x/out']]],
                'sources[0].definitions',
            ],
        ];
    }

    public function testASourceDirectoryThatIsAFileIsRejected(): void
    {
        file_put_contents($this->tmpDir . '/site-defs', 'not a directory');
        $this->config(['sources' => [['definitions' => 'site-defs', 'dist' => 'site/out']]]);

        $tester = $this->tester(new PluginNew());
        $tester->execute(['name' => 'anything']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('sources[0].definitions', $tester->getDisplay());
    }

    // ---------------------------------------------------------------------

    private function useTwoSources(): void
    {
        $this->config(['sources' => [
            ['name' => 'shared', 'definitions' => 'shared/defs', 'dist' => 'shared/out'],
            ['name' => 'site', 'definitions' => 'site/defs', 'dist' => 'site/out'],
        ]]);
    }

    private function config(array $plugins): void
    {
        file_put_contents(
            $this->tmpDir . '/.webrium.conf.json',
            json_encode(['console' => ['plugins' => $plugins]])
        );
    }

    private function createDefinition(string $name, ?string $source = null): void
    {
        $tester = $this->tester(new PluginNew());
        $input = ['name' => $name];
        if ($source !== null) {
            $input['--source'] = $source;
        }
        $tester->execute($input);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function export(string $name): void
    {
        $tester = $this->tester(new PluginExport());
        $tester->execute(['name' => $name, 'version' => '1.0.0']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function tester(Command $command): CommandTester
    {
        return new CommandTester($command);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
