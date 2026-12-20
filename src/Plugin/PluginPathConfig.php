<?php

declare(strict_types=1);

namespace Webrium\Console\Plugin;

use JsonException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Webrium\Directory;

final class PluginPathConfig
{
    public const CONFIG_FILE = '.webrium.conf.json';

    private const DEFAULTS = [
        'registry' => 'storage/app/plugins/plugins.json',
        'overrides' => 'storage/app/plugins/plugins.overrides.json',
        'compiled' => 'storage/framework/cache/plugins.compiled.json',
        'definitions' => 'storage/app/plugins/definitions',
        'dist' => 'storage/app/plugins/dist',
        'backups' => 'storage/app/plugins/backups',
        'files' => 'storage/app/plugins/files',
    ];

    /** How an installed plugin's file list is stored: inside the registry, or one JSON file per plugin. */
    public const FILES_STORAGE_INLINE = 'inline';
    public const FILES_STORAGE_SPLIT = 'split';

    /**
     * Resolve every plugin-system path to an absolute path inside the project.
     *
     * Plugin definitions and exported archives live in one or more "sources",
     * each a {definitions, dist} directory pair. A config without
     * `console.plugins.sources` has exactly one source built from the
     * `definitions` and `dist` keys (or their defaults), so existing projects
     * resolve exactly as before. The returned `definitions` and `dist` keys are
     * those of the first source; `sources` lists every source in order:
     * `[['name' => ..., 'definitions' => ..., 'dist' => ...], ...]`.
     *
     * @return array<string, mixed>|null
     */
    public static function resolve(SymfonyStyle $io): ?array
    {
        $projectRoot = self::projectRoot();
        $values = self::DEFAULTS;
        $sourcesConfig = null;
        $config = self::readConfig($projectRoot, $io);

        if ($config === null) {
            return null;
        }

        $console = $config->console ?? new \stdClass();
        if (!$console instanceof \stdClass) {
            $io->error("The 'console' key in " . self::CONFIG_FILE . ' must be an object.');
            return null;
        }

        if (property_exists($console, 'authoring_root')) {
            $io->error(
                "The 'console.authoring_root' setting is not supported. "
                . "Configure 'console.plugins.definitions' and 'console.plugins.dist' instead."
            );
            return null;
        }

        $filesStorage = self::FILES_STORAGE_INLINE;
        if (property_exists($console, 'files_storage')) {
            $filesStorage = $console->files_storage;
            if (!in_array($filesStorage, [self::FILES_STORAGE_INLINE, self::FILES_STORAGE_SPLIT], true)) {
                $io->error("The 'console.files_storage' value must be \"inline\" or \"split\".");
                return null;
            }
        }

        if (property_exists($console, 'plugins')) {
            if (!$console->plugins instanceof \stdClass) {
                $io->error("The 'console.plugins' key in " . self::CONFIG_FILE . ' must be an object.');
                return null;
            }

            $pluginPaths = get_object_vars($console->plugins);
            $unknown = array_diff(array_keys($pluginPaths), array_keys(self::DEFAULTS), ['sources']);
            if ($unknown !== []) {
                $io->error('Unknown console.plugins path key(s): ' . implode(', ', $unknown));
                return null;
            }

            if (array_key_exists('sources', $pluginPaths)) {
                if (array_key_exists('definitions', $pluginPaths) || array_key_exists('dist', $pluginPaths)) {
                    $io->error(
                        "Use either 'console.plugins.sources' or the single "
                        . "'console.plugins.definitions' and 'console.plugins.dist' pair, not both."
                    );
                    return null;
                }

                $sourcesConfig = self::parseSources($pluginPaths['sources'], $io);
                if ($sourcesConfig === null) {
                    return null;
                }
                unset($pluginPaths['sources'], $values['definitions'], $values['dist']);
            }

            foreach ($pluginPaths as $key => $value) {
                if (!is_string($value) || trim($value) === '') {
                    $io->error("The 'console.plugins.$key' value must be a non-empty string.");
                    return null;
                }
                $values[$key] = $value;
            }
        }

        $resolved = [];
        foreach ($values as $key => $value) {
            $path = self::resolveRelativePath($projectRoot, $value, $key, $io);
            if ($path === null) {
                return null;
            }
            $resolved[$key] = $path;
        }

        if ($sourcesConfig === null) {
            $sources = [[
                'name' => 'default',
                'definitions' => $resolved['definitions'],
                'dist' => $resolved['dist'],
            ]];
        } else {
            $sources = [];
            foreach ($sourcesConfig as $index => $source) {
                $definitions = self::resolveRelativePath(
                    $projectRoot,
                    $source['definitions'],
                    "sources[$index].definitions",
                    $io
                );
                $dist = self::resolveRelativePath($projectRoot, $source['dist'], "sources[$index].dist", $io);
                if ($definitions === null || $dist === null) {
                    return null;
                }
                $sources[] = ['name' => $source['name'], 'definitions' => $definitions, 'dist' => $dist];
            }
        }

        $allPaths = array_values($resolved);
        if ($sourcesConfig !== null) {
            foreach ($sources as $source) {
                $allPaths[] = $source['definitions'];
                $allPaths[] = $source['dist'];
            }
        }
        if (count(array_unique($allPaths)) !== count($allPaths)) {
            $io->error('Each console.plugins path must resolve to a distinct location.');
            return null;
        }

        foreach (['registry', 'overrides', 'compiled'] as $fileKey) {
            if (is_dir($resolved[$fileKey])) {
                $io->error("The 'console.plugins.$fileKey' path must point to a file, not a directory.");
                return null;
            }
        }

        foreach (['backups', 'files'] as $directoryKey) {
            if (is_file($resolved[$directoryKey])) {
                $io->error("The 'console.plugins.$directoryKey' path must point to a directory, not a file.");
                return null;
            }
        }

        foreach ($sources as $index => $source) {
            foreach (['definitions', 'dist'] as $directoryKey) {
                if (is_file($source[$directoryKey])) {
                    $label = $sourcesConfig === null ? $directoryKey : "sources[$index].$directoryKey";
                    $io->error("The 'console.plugins.$label' path must point to a directory, not a file.");
                    return null;
                }
            }
        }

        $resolved['definitions'] = $sources[0]['definitions'];
        $resolved['dist'] = $sources[0]['dist'];
        $resolved['sources'] = $sources;
        $resolved['files_storage'] = $filesStorage;

        return $resolved;
    }

    /**
     * Source names that hold `{name}.json`, in configured order.
     *
     * @param array<string, mixed> $paths A result of resolve().
     * @return list<array{name: string, definitions: string, dist: string}>
     */
    public static function sourcesWithDefinition(array $paths, string $name): array
    {
        return array_values(array_filter(
            $paths['sources'],
            static fn(array $source): bool => is_file($source['definitions'] . '/' . $name . '.json')
        ));
    }

    /**
     * Validate `console.plugins.sources` and return its entries with generated names filled in.
     *
     * @return list<array{name: string, definitions: string, dist: string}>|null
     */
    private static function parseSources(mixed $raw, SymfonyStyle $io): ?array
    {
        if (!is_array($raw) || $raw === []) {
            $io->error("The 'console.plugins.sources' value must be a non-empty array.");
            return null;
        }

        $sources = [];
        $names = [];
        foreach (array_values($raw) as $index => $entry) {
            if (!$entry instanceof \stdClass) {
                $io->error("Each 'console.plugins.sources' entry must be an object.");
                return null;
            }

            $unknown = array_diff(array_keys(get_object_vars($entry)), ['name', 'definitions', 'dist']);
            if ($unknown !== []) {
                $io->error("Unknown key(s) in console.plugins.sources[$index]: " . implode(', ', $unknown));
                return null;
            }

            foreach (['definitions', 'dist'] as $key) {
                if (!isset($entry->$key) || !is_string($entry->$key) || trim($entry->$key) === '') {
                    $io->error("The 'console.plugins.sources[$index].$key' value must be a non-empty string.");
                    return null;
                }
            }

            $name = $entry->name ?? 'source-' . ($index + 1);
            if (!is_string($name) || !preg_match('/^[a-z0-9_-]+$/i', $name)) {
                $io->error(
                    "The 'console.plugins.sources[$index].name' value must use only letters, numbers, hyphens and underscores."
                );
                return null;
            }
            if (in_array($name, $names, true)) {
                $io->error("Duplicate console.plugins source name '$name'.");
                return null;
            }

            $names[] = $name;
            $sources[] = ['name' => $name, 'definitions' => $entry->definitions, 'dist' => $entry->dist];
        }

        return $sources;
    }

    /** Absolute project root, for resolving project-relative registry paths. */
    public static function projectRootPath(): string
    {
        return rtrim(self::projectRoot(), DIRECTORY_SEPARATOR);
    }

    private static function readConfig(string $projectRoot, SymfonyStyle $io): ?\stdClass
    {
        $configPath = $projectRoot . DIRECTORY_SEPARATOR . self::CONFIG_FILE;
        if (!is_file($configPath)) {
            return new \stdClass();
        }

        try {
            $config = json_decode(
                (string) file_get_contents($configPath),
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            $io->error(self::CONFIG_FILE . ' is not valid JSON: ' . $e->getMessage());
            return null;
        }

        if (!$config instanceof \stdClass) {
            $io->error(self::CONFIG_FILE . ' must contain a JSON object.');
            return null;
        }

        return $config;
    }

    private static function resolveRelativePath(
        string $projectRoot,
        string $path,
        string $key,
        SymfonyStyle $io
    ): ?string {
        $relative = str_replace('\\', '/', trim($path));
        if ($relative === '' || str_starts_with($relative, '/') || preg_match('/^[A-Za-z]:\//', $relative)) {
            $io->error("The 'console.plugins.$key' path must be relative to the project root.");
            return null;
        }

        $segments = [];
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                $io->error("Invalid path traversal in 'console.plugins.$key': '..' segments are not allowed.");
                return null;
            }
            $segments[] = $segment;
        }

        if ($segments === []) {
            $io->error("The 'console.plugins.$key' path must not resolve to the project root.");
            return null;
        }

        $absolute = $projectRoot . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $existing = $absolute;
        while (!file_exists($existing)) {
            $parent = dirname($existing);
            if ($parent === $existing) {
                break;
            }
            $existing = $parent;
        }

        $resolvedExisting = realpath($existing);
        $prefix = $projectRoot . DIRECTORY_SEPARATOR;
        if ($resolvedExisting === false || (
            $resolvedExisting !== $projectRoot
            && !str_starts_with($resolvedExisting, $prefix)
        )) {
            $io->error("The 'console.plugins.$key' path must resolve inside the project root.");
            return null;
        }

        if (file_exists($absolute)) {
            $resolved = realpath($absolute);
            if ($resolved === false || (
                $resolved !== $projectRoot
                && !str_starts_with($resolved, $prefix)
            )) {
                $io->error("The 'console.plugins.$key' path must resolve inside the project root.");
                return null;
            }
            return $resolved;
        }

        return $absolute;
    }

    private static function projectRoot(): string
    {
        $root = Directory::path('root');
        $resolved = $root !== null ? realpath($root) : false;

        return $resolved ?: (realpath(Directory::path('app') . '/../') ?: getcwd());
    }
}
