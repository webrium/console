<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Webrium\App;
use Webrium\Console\Plugin\PluginExport;
use Webrium\Console\Plugin\PluginInstall;
use Webrium\Console\Plugin\PluginRemove;
use Webrium\Console\Plugin\PluginUpdate;
use Webrium\Directory;

/**
 * A plugin can declare the npm packages its frontend imports ("npm": {"name": "range"} in plugin.json).
 * Install adds the missing ones to package.json (never installs), the registry remembers what the plugin
 * brought, and remove/update take out only that.
 */
class PluginNpmTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/webrium_npm_' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        App::initialize($this->tmpDir);
        Directory::initDefaultStructure();

        foreach (['app/Controllers', 'app/Models', 'app/Routes', 'app/Config', 'storage/logs', 'storage/app'] as $dir) {
            mkdir($this->tmpDir . '/' . $dir, 0755, true);
        }
        $this->writePackage(['name' => 'site', 'private' => true, 'dependencies' => ['vue' => '^3.5.0', 'zod' => '^3.0.0']]);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testInstallAddsMissingPackagesAndKeepsExistingOnes(): void
    {
        $this->install('replay', '1.0.0', ['rrweb-player' => '^2.0.0', 'vue' => '^3.0.0']);

        $package = $this->package();
        $this->assertSame('^2.0.0', $package['dependencies']['rrweb-player']);
        $this->assertSame('^3.5.0', $package['dependencies']['vue'], 'an existing range is never changed');
        $this->assertSame(['rrweb-player', 'vue', 'zod'], array_keys($package['dependencies']), 'sorted like npm does');
        $this->assertTrue($package['private']);

        $entry = $this->entry('replay');
        $this->assertSame(['rrweb-player' => '^2.0.0', 'vue' => '^3.0.0'], $entry['npm']);
        $this->assertSame(['rrweb-player'], $entry['npm_added'], 'vue was the project\'s own');
    }

    public function testPackageJsonIndentIsKept(): void
    {
        file_put_contents($this->tmpDir . '/package.json', "{\n\t\"name\": \"site\",\n\t\"dependencies\": {\n\t\t\"vue\": \"^3.5.0\"\n\t}\n}\n");
        $this->install('replay', '1.0.0', ['rrweb-player' => '^2.0.0']);

        $raw = (string) file_get_contents($this->tmpDir . '/package.json');
        $this->assertStringContainsString("\n\t\t\"rrweb-player\": \"^2.0.0\"", $raw);
        $this->assertStringEndsWith("}\n", $raw);
    }

    public function testPluginWithoutNpmLeavesPackageJsonAndRegistryAlone(): void
    {
        $before = (string) file_get_contents($this->tmpDir . '/package.json');
        $this->install('plain', '1.0.0', []);

        $this->assertSame($before, (string) file_get_contents($this->tmpDir . '/package.json'));
        $entry = $this->entry('plain');
        $this->assertArrayNotHasKey('npm', $entry);
        $this->assertArrayNotHasKey('npm_added', $entry);
    }

    public function testDryRunWritesNothing(): void
    {
        $before = (string) file_get_contents($this->tmpDir . '/package.json');
        $tester = $this->tester(new PluginInstall());
        $tester->execute(['source' => $this->buildZip('replay', '1.0.0', ['rrweb-player' => '^2.0.0']), '--dry-run' => true]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('rrweb-player@^2.0.0', $tester->getDisplay());
        $this->assertSame($before, (string) file_get_contents($this->tmpDir . '/package.json'));
        $this->assertSame([], $this->readRegistry()['installed']);
    }

    public function testUnsafeSpecifiersAreRejected(): void
    {
        foreach (['https://evil.example/x.tgz', 'git+ssh://git@github.com/a/b.git', 'file:../x', 'github:a/b'] as $range) {
            $tester = $this->tester(new PluginInstall());
            $tester->execute(['source' => $this->buildZip('bad', '1.0.0', ['pkg' => $range])]);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $range);
        }
        $tester = $this->tester(new PluginInstall());
        $tester->execute(['source' => $this->buildZip('bad', '1.0.0', ['Bad Name' => '^1.0.0'])]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame([], $this->readRegistry()['installed']);
        $this->assertArrayNotHasKey('pkg', $this->package()['dependencies']);
    }

    public function testRemoveTakesOutOnlyWhatThePluginBroughtAndNobodyElseNeeds(): void
    {
        $this->install('one', '1.0.0', ['shared-lib' => '^1.0.0', 'only-one' => '^1.0.0', 'vue' => '^3.0.0']);
        $this->install('two', '1.0.0', ['shared-lib' => '^1.0.0']);

        $this->remove('one');

        $deps = $this->package()['dependencies'];
        $this->assertArrayNotHasKey('only-one', $deps);
        $this->assertArrayHasKey('shared-lib', $deps, 'plugin two still declares it');
        $this->assertArrayHasKey('vue', $deps, 'the project\'s own package stays');

        $this->remove('two');
        $deps = $this->package()['dependencies'];
        $this->assertArrayNotHasKey('shared-lib', $deps);
        $this->assertSame(['vue', 'zod'], array_keys($deps));
    }

    public function testUpdateAddsNewAndDropsNoLongerDeclaredPackages(): void
    {
        $this->install('replay', '1.0.0', ['old-lib' => '^1.0.0', 'kept-lib' => '^1.0.0']);
        $this->update('replay', '1.1.0', ['kept-lib' => '^1.2.0', 'new-lib' => '^3.0.0']);

        $deps = $this->package()['dependencies'];
        $this->assertArrayNotHasKey('old-lib', $deps);
        $this->assertSame('^1.0.0', $deps['kept-lib'], 'an added range is not rewritten');
        $this->assertSame('^3.0.0', $deps['new-lib']);

        $entry = $this->entry('replay');
        $this->assertSame(['kept-lib' => '^1.2.0', 'new-lib' => '^3.0.0'], $entry['npm']);
        $this->assertEqualsCanonicalizing(['kept-lib', 'new-lib'], $entry['npm_added']);
    }

    public function testInstallWorksWithoutPackageJson(): void
    {
        unlink($this->tmpDir . '/package.json');
        $this->install('replay', '1.0.0', ['rrweb-player' => '^2.0.0']);

        $this->assertFileDoesNotExist($this->tmpDir . '/package.json');
        $entry = $this->entry('replay');
        $this->assertSame(['rrweb-player' => '^2.0.0'], $entry['npm']);
        $this->assertArrayNotHasKey('npm_added', $entry);
    }

    public function testExportCopiesNpmIntoThePackageAndRejectsBadRanges(): void
    {
        mkdir($this->tmpDir . '/storage/app/plugins/definitions', 0755, true);
        file_put_contents($this->tmpDir . '/app/Controllers/DemoController.php', '<?php // demo');
        $definition = fn(array $npm) => json_encode([
            'name' => 'exported', 'version' => '1.0.0', 'npm' => $npm,
            'export' => [['file' => 'app/Controllers/DemoController.php', 'dest' => 'controllers', 'subpath' => null, 'overwrite' => false]],
        ]);

        file_put_contents($this->tmpDir . '/storage/app/plugins/definitions/exported.json', $definition(['rrweb-player' => '^2.0.0']));
        $tester = $this->tester(new PluginExport());
        $tester->execute(['name' => 'exported', 'version' => '1.0.0', '--force' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->tmpDir . '/storage/app/plugins/dist/exported-v1.0.0.zip') === true);
        $manifest = json_decode((string) $zip->getFromName('plugin.json'), true);
        $zip->close();
        $this->assertSame(['rrweb-player' => '^2.0.0'], $manifest['npm']);

        file_put_contents($this->tmpDir . '/storage/app/plugins/definitions/exported.json', $definition(['rrweb-player' => 'https://x.example/p.tgz']));
        $tester = $this->tester(new PluginExport());
        $tester->execute(['name' => 'exported', 'version' => '1.0.1', '--force' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    // ---- helpers

    private function install(string $name, string $version, array $npm): void
    {
        $tester = $this->tester(new PluginInstall());
        $tester->execute(['source' => $this->buildZip($name, $version, $npm)]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function update(string $name, string $version, array $npm): void
    {
        $tester = $this->tester(new PluginUpdate());
        $tester->execute(['source' => $this->buildZip($name, $version, $npm), '--no-backup' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function remove(string $name): void
    {
        $tester = $this->tester(new PluginRemove());
        $tester->setInputs(['yes']);
        $tester->execute(['name' => $name, '--no-backup' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function buildZip(string $name, string $version, array $npm): string
    {
        $tempDir = $this->tmpDir . '/zip_build_' . uniqid();
        mkdir($tempDir . '/src/app/Controllers', 0755, true);
        file_put_contents($tempDir . '/src/app/Controllers/' . ucfirst($name) . 'Controller.php', '<?php // demo');

        $manifest = [
            'name' => $name,
            'version' => $version,
            'files' => [['src' => 'app/Controllers/' . ucfirst($name) . 'Controller.php', 'dest' => 'controllers', 'subpath' => null, 'overwrite' => true]],
            'meta' => ['type' => 'test'],
        ];
        if ($npm !== []) {
            $manifest['npm'] = $npm;
        }
        file_put_contents($tempDir . '/plugin.json', json_encode($manifest));

        $zipPath = $this->tmpDir . "/{$name}-{$version}-" . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFile($tempDir . '/plugin.json', 'plugin.json');
        $zip->addFile($tempDir . '/src/app/Controllers/' . ucfirst($name) . 'Controller.php', 'src/app/Controllers/' . ucfirst($name) . 'Controller.php');
        $zip->close();
        $this->removeDir($tempDir);

        return $zipPath;
    }

    private function tester(object $command): CommandTester
    {
        $app = new Application();
        $app->add($command);

        return new CommandTester($command);
    }

    private function writePackage(array $data): void
    {
        file_put_contents($this->tmpDir . '/package.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private function package(): array
    {
        return json_decode((string) file_get_contents($this->tmpDir . '/package.json'), true);
    }

    private function readRegistry(): array
    {
        $path = $this->tmpDir . '/storage/app/plugins/plugins.json';

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : ['installed' => []];
    }

    private function entry(string $name): array
    {
        foreach ($this->readRegistry()['installed'] as $plugin) {
            if ($plugin['name'] === $name) {
                return $plugin;
            }
        }

        $this->fail("Plugin '$name' is not in the registry.");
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
