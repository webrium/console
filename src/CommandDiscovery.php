<?php

declare(strict_types=1);

namespace Webrium\Console;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;

/**
 * Registers the console commands that installed Composer packages declare.
 *
 * A package announces its commands in its own composer.json:
 *
 * ```json
 * {
 *     "extra": {
 *         "webrium": {
 *             "commands": ["Vendor\\Package\\Console\\Commands"]
 *         }
 *     }
 * }
 * ```
 *
 * Each entry is a class name, given as a string or as a list of strings, and is one of:
 *  - a {@see Command} subclass with a constructor that takes no required
 *    arguments, which is instantiated and registered;
 *  - any class with a public static `commands()` method returning an iterable
 *    of {@see Command} instances (a "command provider").
 *
 * The packages are read from Composer's vendor/composer/installed.json, so
 * nothing needs to be edited in the project after `composer require`.
 *
 * Discovery never stops the console: a broken entry is skipped and reported
 * through the returned warnings. A package command cannot replace a command
 * that is already registered, so a package cannot hijack a built-in command.
 */
final class CommandDiscovery
{
    /**
     * Read the "extra.webrium.commands" entries of every installed package.
     *
     * @param string $vendorDir Composer's vendor directory
     * @return array<string, list<string>> Package name => command class names
     */
    public static function find(string $vendorDir): array
    {
        $file = rtrim($vendorDir, '/\\') . '/composer/installed.json';

        if (!is_file($file)) {
            return [];
        }

        $installed = json_decode((string) file_get_contents($file), true);

        if (!is_array($installed)) {
            return [];
        }

        // Composer 2 wraps the packages in a "packages" key; Composer 1 lists them directly.
        $packages = isset($installed['packages']) && is_array($installed['packages']) ? $installed['packages'] : $installed;
        $found = [];

        foreach ($packages as $package) {
            if (!is_array($package) || !isset($package['name']) || !is_string($package['name'])) {
                continue;
            }

            $classes = $package['extra']['webrium']['commands'] ?? null;
            $classes = is_string($classes) ? [$classes] : $classes;

            if (!is_array($classes)) {
                continue;
            }

            $classes = array_values(array_filter($classes, static fn (mixed $class): bool => is_string($class) && $class !== ''));

            if ($classes !== []) {
                $found[$package['name']] = array_map(static fn (string $class): string => ltrim($class, '\\'), $classes);
            }
        }

        return $found;
    }

    /**
     * Register the commands of all installed packages.
     *
     * @param string $vendorDir Composer's vendor directory
     * @return list<string> Warnings about entries that were skipped
     */
    public static function register(Application $application, string $vendorDir): array
    {
        $warnings = [];

        foreach (self::find($vendorDir) as $package => $classes) {
            foreach ($classes as $class) {
                try {
                    $commands = self::commandsOf($class);
                } catch (\Throwable $e) {
                    $warnings[] = sprintf('Commands of "%s" (%s) were skipped: %s', $package, $class, $e->getMessage());

                    continue;
                }

                foreach ($commands as $command) {
                    $name = $command->getName();

                    if ($name === null || $name === '') {
                        $warnings[] = sprintf('A command of "%s" (%s) has no name and was skipped.', $package, $class);

                        continue;
                    }

                    if ($application->has($name)) {
                        $warnings[] = sprintf('The command "%s" of "%s" was skipped: that name is already registered.', $name, $package);

                        continue;
                    }

                    try {
                        method_exists($application, 'addCommand') ? $application->addCommand($command) : $application->add($command);
                    } catch (\Throwable $e) {
                        $warnings[] = sprintf('The command "%s" of "%s" was skipped: %s', $name, $package, $e->getMessage());
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * @param class-string|string $class
     * @return list<Command>
     */
    private static function commandsOf(string $class): array
    {
        if (!class_exists($class)) {
            throw new \RuntimeException('the class does not exist or cannot be autoloaded.');
        }

        if (is_subclass_of($class, Command::class)) {
            return [new $class()];
        }

        if (!method_exists($class, 'commands')) {
            throw new \RuntimeException('it is neither a Command nor a class with a static commands() method.');
        }

        $method = new \ReflectionMethod($class, 'commands');

        if (!$method->isStatic() || !$method->isPublic()) {
            throw new \RuntimeException('commands() must be public and static.');
        }

        $commands = [];

        foreach ($class::commands() as $command) {
            if (!$command instanceof Command) {
                throw new \RuntimeException(sprintf('commands() returned %s instead of a Command.', get_debug_type($command)));
            }

            $commands[] = $command;
        }

        return $commands;
    }
}
