<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Webrium\App;
use Webrium\Console\Plugin\PluginInfo;
use Webrium\Console\Plugin\PluginInstall;
use Webrium\Console\Plugin\PluginRemove;
use Webrium\Console\Plugin\PluginUpdate;
use Webrium\Directory;

/**
 * Plugin commands must never write or delete a file outside the project.
 */
class PluginPathTraversalTest extends TestCase
{
    private string $base;
    private string $project;

    protected function setUp(): void
    {
        $this->base    = sys_get_temp_dir() . '/webrium_plugin_traversal_' . uniqid();
        $this->project = $this->base . '/project';

        foreach (['app/Controllers', 'app/Models', 'app/Routes', 'app/Config', 'storage/logs', 'storage/app'] as $dir) {
            mkdir($this->project . '/' . $dir, 0755, true);
        }

        App::initialize($this->project);
        Directory::initDefaultStructure();
    }

    protected function tearDown(): void
    {
        $this->remove($this->base);
    }

    /** @return array<string,array{string}> */
    public static function unsafeSubpaths(): array
    {
        return [
            'parent'                     => ['../../outside'],
            'hidden from a single pass'  => ['....//....//outside'],
            'nested pairs'               => ['..././..././outside'],
            'after a normal folder'      => ['Plugins/../../../outside'],
            'last segment'               => ['Plugins/..'],
            'leading slash'              => ['/../../outside'],
            'backslashes'                => ['..\\..\\outside'],
            'sibling with same prefix'   => ['../../project-old'],
            'stays inside the project'   => ['Plugins/../Shop'],
        ];
    }

    /** @dataProvider unsafeSubpaths */
    public function testInstallNeverWritesOutsideTheProject(string $subpath): void
    {
        $tester = $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', $subpath)]);

        $this->assertNothingOutside();
        if ($this->hasParentSegment($subpath)) {
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertStringContainsString('Path traversal detected', $tester->getDisplay());
            $this->assertFileDoesNotExist($this->project . '/storage/app/plugins/plugins.json');
        }
    }

    /** @dataProvider unsafeSubpaths */
    public function testUpdateNeverWritesOutsideTheProject(string $subpath): void
    {
        $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', 'Plugins/Demo')]);
        $tester = $this->execute(new PluginUpdate(), ['source' => $this->zip('2.0.0', $subpath)]);

        $this->assertNothingOutside();
        if ($this->hasParentSegment($subpath)) {
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertFileExists($this->project . '/app/Plugins/Demo/Demo.php');
        }
    }

    public function testDryRunAndInfoRefuseAnUnsafeSubpath(): void
    {
        $zip = $this->zip('1.0.0', '../../outside');

        foreach ([[new PluginInstall(), ['source' => $zip, '--dry-run' => true]], [new PluginInfo(), ['source' => $zip]]] as [$command, $input]) {
            $tester = $this->execute($command, $input);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertStringContainsString('Path traversal detected', $tester->getDisplay());
        }
    }

    public function testANewFolderBelowALinkToTheOutsideIsRefused(): void
    {
        mkdir($this->base . '/linked');
        if (!@symlink($this->base . '/linked', $this->project . '/app/Linked')) {
            $this->markTestSkipped('Symbolic links are not available.');
        }

        $tester = $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', 'Linked/New')]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($this->base . '/linked/New');
    }

    public function testNormalSubpathsStillWork(): void
    {
        $tester = $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', '/Plugins/v1..v2')]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertFileExists($this->project . '/app/Plugins/v1..v2/Demo.php');
    }

    /** @return array<string,array{bool}> */
    public static function registryPaths(): array
    {
        return ['relative' => [false], 'absolute' => [true]];
    }

    /** @dataProvider registryPaths */
    public function testRemoveKeepsRecordedFilesOutsideTheProject(bool $absolute): void
    {
        $outside = $this->recordOutsideFile($absolute);
        $tester  = $this->execute(new PluginRemove(), ['name' => 'demo'], ['yes']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertFileExists($outside);
        $this->assertStringContainsString('outside the project', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->project . '/app/Plugins/Demo/Demo.php');
    }

    /** @dataProvider registryPaths */
    public function testUpdateKeepsRecordedFilesOutsideTheProject(bool $absolute): void
    {
        $outside = $this->recordOutsideFile($absolute);
        $tester  = $this->execute(new PluginUpdate(), ['source' => $this->zip('2.0.0', 'Plugins/Demo')]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertFileExists($outside);
    }

    public function testRemoveStillDeletesAbsolutePathsInsideTheProject(): void
    {
        $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', 'Plugins/Demo')]);
        $file = $this->project . '/app/Plugins/Demo/Demo.php';
        $this->changeRecordedFiles([$file]);

        $this->execute(new PluginRemove(), ['name' => 'demo'], ['yes']);

        $this->assertFileDoesNotExist($file);
    }

    private function recordOutsideFile(bool $absolute): string
    {
        $this->execute(new PluginInstall(), ['source' => $this->zip('1.0.0', 'Plugins/Demo')]);
        $outside = $this->base . '/keep.txt';
        file_put_contents($outside, 'keep');
        $this->changeRecordedFiles(['app/Plugins/Demo/Demo.php', $absolute ? $outside : 'app/../../keep.txt']);

        return $outside;
    }

    /** @param string[] $files */
    private function changeRecordedFiles(array $files): void
    {
        $path = $this->project . '/storage/app/plugins/plugins.json';
        $registry = json_decode((string) file_get_contents($path), true);
        $registry['installed'][0]['files'] = $files;
        file_put_contents($path, json_encode($registry));
    }

    private function hasParentSegment(string $subpath): bool
    {
        return in_array('..', explode('/', str_replace('\\', '/', $subpath)), true);
    }

    private function assertNothingOutside(): void
    {
        $entries = array_diff(scandir($this->base) ?: [], ['.', '..', 'project', 'demo-1.0.0.zip', 'demo-2.0.0.zip']);
        $this->assertSame([], array_values($entries), 'A file was written outside the project.');
    }

    private function zip(string $version, string $subpath): string
    {
        $path = $this->base . "/demo-$version.zip";
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('src/Demo.php', "<?php // $version");
        $zip->addFromString('plugin.json', (string) json_encode([
            'name'    => 'demo',
            'version' => $version,
            'files'   => [['src' => 'Demo.php', 'dest' => 'app', 'subpath' => $subpath]],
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

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->remove($path . '/' . $item);
        }
        rmdir($path);
    }
}
