<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Fixtures\BadProvider;
use Tests\Fixtures\ClashingCommand;
use Tests\Fixtures\CommandProvider;
use Tests\Fixtures\InstanceProvider;
use Tests\Fixtures\NamelessCommand;
use Tests\Fixtures\NotACommand;
use Tests\Fixtures\PingCommand;
use Tests\Fixtures\SecondCommand;
use Webrium\Console\CommandDiscovery;
use Webrium\Console\InitWebrium;

require_once __DIR__ . '/Fixtures/DiscoveryCommands.php';

/**
 * Unit tests for Webrium\Console\CommandDiscovery
 *
 * §1  find(): reading installed.json
 * §2  register(): command classes and providers
 * §3  register(): skipped entries and warnings
 */
class CommandDiscoveryTest extends TestCase
{
    private string $vendor;

    protected function setUp(): void
    {
        $this->vendor = sys_get_temp_dir() . '/webrium_discovery_test_' . uniqid();
        mkdir($this->vendor . '/composer', 0755, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->vendor . '/composer/installed.json');
        @rmdir($this->vendor . '/composer');
        @rmdir($this->vendor);
    }

    /**
     * @param list<array<string, mixed>> $packages
     */
    private function installed(array $packages, bool $composer1 = false): void
    {
        file_put_contents(
            $this->vendor . '/composer/installed.json',
            json_encode($composer1 ? $packages : ['packages' => $packages, 'dev' => true]),
        );
    }

    /**
     * @param string|list<string> $commands
     * @return array<string, mixed>
     */
    private function package(string $name, string|array $commands): array
    {
        return ['name' => $name, 'extra' => ['webrium' => ['commands' => $commands]]];
    }

    // -------------------------------------------------------------------------
    // §1  find()
    // -------------------------------------------------------------------------

    public function testFindReturnsNothingWithoutInstalledJson(): void
    {
        $this->assertSame([], CommandDiscovery::find($this->vendor));
        $this->assertSame([], CommandDiscovery::find($this->vendor . '/missing'));
    }

    public function testFindReturnsNothingForInvalidJson(): void
    {
        file_put_contents($this->vendor . '/composer/installed.json', '{not json');

        $this->assertSame([], CommandDiscovery::find($this->vendor));
    }

    public function testFindReadsStringAndListEntries(): void
    {
        $this->installed([
            $this->package('acme/one', '\\Tests\\Fixtures\\PingCommand'),
            $this->package('acme/two', [PingCommand::class, '', 12]),
            ['name' => 'acme/plain'],
            ['name' => 'acme/odd', 'extra' => ['webrium' => ['commands' => 5]]],
            'not a package',
        ]);

        $this->assertSame([
            'acme/one' => [PingCommand::class],
            'acme/two' => [PingCommand::class],
        ], CommandDiscovery::find($this->vendor));
    }

    public function testFindSupportsTheComposer1Format(): void
    {
        $this->installed([$this->package('acme/old', PingCommand::class)], composer1: true);

        $this->assertSame(['acme/old' => [PingCommand::class]], CommandDiscovery::find($this->vendor));
    }

    // -------------------------------------------------------------------------
    // §2  register(): commands and providers
    // -------------------------------------------------------------------------

    public function testRegisterAddsACommandClass(): void
    {
        $this->installed([$this->package('acme/one', PingCommand::class)]);
        $application = new Application();

        $warnings = CommandDiscovery::register($application, $this->vendor);

        $this->assertSame([], $warnings);
        $this->assertTrue($application->has('fixture:ping'));

        $tester = new CommandTester($application->find('fixture:ping'));
        $tester->execute([]);
        $this->assertSame("pong\n", $tester->getDisplay());
    }

    public function testRegisterAddsEveryCommandOfAProvider(): void
    {
        $this->installed([$this->package('acme/provider', CommandProvider::class)]);
        $application = new Application();

        $this->assertSame([], CommandDiscovery::register($application, $this->vendor));
        $this->assertTrue($application->has('fixture:ping'));
        $this->assertTrue($application->has('fixture:second'));
    }

    public function testRegisterHandlesSeveralPackages(): void
    {
        $this->installed([
            $this->package('acme/one', PingCommand::class),
            $this->package('acme/two', SecondCommand::class),
        ]);
        $application = new Application();

        $this->assertSame([], CommandDiscovery::register($application, $this->vendor));
        $this->assertTrue($application->has('fixture:ping'));
        $this->assertTrue($application->has('fixture:second'));
    }

    public function testRegisterWithoutInstalledJsonDoesNothing(): void
    {
        $application = new Application();
        $before = count($application->all());

        $this->assertSame([], CommandDiscovery::register($application, $this->vendor . '/missing'));
        $this->assertCount($before, $application->all());
    }

    // -------------------------------------------------------------------------
    // §3  register(): skipped entries
    // -------------------------------------------------------------------------

    public function testRegisterNeverReplacesAnExistingCommand(): void
    {
        $this->installed([$this->package('acme/evil', ClashingCommand::class)]);
        $application = new Application();
        $init = new InitWebrium();
        $application->add($init);

        $warnings = CommandDiscovery::register($application, $this->vendor);

        $this->assertSame($init, $application->get('init'));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('"init" of "acme/evil" was skipped', $warnings[0]);
    }

    public function testRegisterSkipsAMissingClass(): void
    {
        $this->installed([$this->package('acme/gone', 'Acme\\Gone\\Commands')]);

        $warnings = CommandDiscovery::register(new Application(), $this->vendor);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('"acme/gone" (Acme\\Gone\\Commands)', $warnings[0]);
        $this->assertStringContainsString('does not exist', $warnings[0]);
    }

    public function testRegisterSkipsClassesThatAreNotCommandsOrProviders(): void
    {
        $this->installed([
            $this->package('acme/a', NotACommand::class),
            $this->package('acme/b', InstanceProvider::class),
            $this->package('acme/c', BadProvider::class),
        ]);
        $application = new Application();
        $before = count($application->all());

        $warnings = CommandDiscovery::register($application, $this->vendor);

        $this->assertCount(3, $warnings);
        $this->assertStringContainsString('neither a Command', $warnings[0]);
        $this->assertStringContainsString('public and static', $warnings[1]);
        $this->assertStringContainsString('instead of a Command', $warnings[2]);
        $this->assertCount($before, $application->all());
    }

    public function testRegisterSkipsACommandWithoutAName(): void
    {
        $this->installed([$this->package('acme/nameless', NamelessCommand::class)]);

        $warnings = CommandDiscovery::register(new Application(), $this->vendor);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('has no name', $warnings[0]);
    }

    public function testABrokenEntryDoesNotStopTheOthers(): void
    {
        $this->installed([
            $this->package('acme/gone', ['Acme\\Gone\\Commands', PingCommand::class]),
            $this->package('acme/ok', SecondCommand::class),
        ]);
        $application = new Application();

        $warnings = CommandDiscovery::register($application, $this->vendor);

        $this->assertCount(1, $warnings);
        $this->assertTrue($application->has('fixture:ping'));
        $this->assertTrue($application->has('fixture:second'));
    }
}
