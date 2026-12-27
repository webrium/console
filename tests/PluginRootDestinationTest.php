<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Webrium\App;
use Webrium\Console\Plugin\PluginInstall;
use Webrium\Console\Plugin\PluginRemove;
use Webrium\Console\Plugin\PluginUpdate;
use Webrium\Directory;

/**
 * Files installed with the "root" destination are recorded, updated and removed
 * like any other file, including those recorded as "/file" up to 2.5.0.
 */
class PluginRootDestinationTest extends TestCase
{
    private string $base;
    private string $project;

    protected function setUp(): void
    {
        $this->base    = sys_get_temp_dir() . '/webrium_plugin_root_' . uniqid();
        $this->project = $this->base . '/project';

        foreach (['app/Controllers', 'app/Models', 'app/Routes', 'app/Config', 'storage/logs', 'storage/app'] as $dir) {
            mkdir($this->project . '/' . $dir, 0755, true);
        }

        App::initialize($this->project);
        Directory::initDefaultStructure();
    }

    protected function tearDown(): void
    {
        $this->delete($this->base);
    }

    /** @return array<string,array{string,string}> */
    public static function subpaths(): array
    {
        return [
            'no subpath'     => ['', 'shop.json'],
            'only a slash'   => ['/', 'shop.json'],
            'folder'         => ['docs', 'docs/shop.json'],
            'slashed folder' => ['/docs/', 'docs/shop.json'],
        ];
    }

    /** @dataProvider subpaths */
    public function testRootFilesAreRecordedRelativeAndRemoved(string $subpath, string $expected): void
    {
        $this->install($subpath);
        $this->assertSame([$expected], $this->recordedFiles());
        $this->assertFileExists($this->project . '/' . $expected);

        $tester = $this->execute(new PluginRemove(), ['name' => 'demo'], ['yes']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertFileDoesNotExist($this->project . '/' . $expected);
        $this->assertStringNotContainsString('outside the project', $tester->getDisplay());
        $this->assertCount(1, glob($this->project . "/storage/app/plugins/backups/*/$expected.bak") ?: []);
    }

    public function testRemoveDeletesAFileRecordedByAnOlderVersion(): void
    {
        $this->install();
        $this->changeRecordedFiles(['/shop.json']);

        $tester = $this->execute(new PluginRemove(), ['name' => 'demo'], ['yes']);

        $this->assertFileDoesNotExist($this->project . '/shop.json');
        $this->assertStringNotContainsString('outside the project', $tester->getDisplay());
    }

    public function testUpdateRemovesAnObsoleteFileRecordedByAnOlderVersion(): void
    {
        $this->install();
        $this->changeRecordedFiles(['/shop.json']);

        $this->execute(new PluginUpdate(), ['source' => $this->zip('2.0.0', 'docs')]);

        $this->assertFileDoesNotExist($this->project . '/shop.json');
        $this->assertSame(['docs/shop.json'], $this->recordedFiles());
    }

    public function testUpdateCorrectsAPathRecordedByAnOlderVersion(): void
    {
        $this->install();
        $this->changeRecordedFiles(['/shop.json']);

        $this->execute(new PluginUpdate(), ['source' => $this->zip('2.0.0', '')]);

        $this->assertStringContainsString('2.0.0', (string) file_get_contents($this->project . '/shop.json'));
        $this->assertSame(['shop.json'], $this->recordedFiles());
    }

    public function testAnOldStylePathCannotReachOutsideTheProject(): void
    {
        $this->install();
        $outside = $this->base . '/keep.txt';
        file_put_contents($outside, 'keep');
        $this->changeRecordedFiles([$outside, '/../keep.txt']);

        $tester = $this->execute(new PluginRemove(), ['name' => 'demo'], ['yes']);

        $this->assertFileExists($outside);
        $this->assertSame(2, substr_count($tester->getDisplay(), 'outside the project'));
    }

    private function install(string $subpath = ''): void
    {
        $tester = $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', $subpath)]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    /** @return string[] */
    private function recordedFiles(): array
    {
        $registry = json_decode((string) file_get_contents($this->registry()), true);

        return $registry['installed'][0]['files'];
    }

    /** @param string[] $files */
    private function changeRecordedFiles(array $files): void
    {
        $registry = json_decode((string) file_get_contents($this->registry()), true);
        $registry['installed'][0]['files'] = $files;
        file_put_contents($this->registry(), json_encode($registry));
    }

    private function registry(): string
    {
        return $this->project . '/storage/app/plugins/plugins.json';
    }

    private function zip(string $version, string $subpath): string
    {
        $path = $this->base . "/demo-$version.zip";
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('src/shop.json', (string) json_encode(['version' => $version]));
        $zip->addFromString('plugin.json', (string) json_encode([
            'name'    => 'demo',
            'version' => $version,
            'files'   => [['src' => 'shop.json', 'dest' => 'root', 'subpath' => $subpath]],
        ]));
        $zip->close();

        return $path;
    }

    /**
     * @param array<string,mixed> $input
     * @param string[]            $answers
     */
    private function execute(Command $command, array $input, array $answers = []): CommandTester
    {
        $app = new Application();
        $app->add($command);
        $tester = new CommandTester($app->find((string) $command->getName()));
        $tester->setInputs($answers);
        $tester->execute($input);

        return $tester;
    }

    private function delete(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->delete($path . '/' . $item);
        }
        rmdir($path);
    }
}
