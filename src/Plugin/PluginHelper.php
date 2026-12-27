<?php
namespace Webrium\Console\Plugin;

use Symfony\Component\Console\Style\SymfonyStyle;
use Webrium\Directory;

trait PluginHelper
{
    use PluginNpm;

    /** @var array<string, string>|null */
    private ?array $pluginPaths = null;

    private function initializePluginPaths(SymfonyStyle $io): bool
    {
        $this->pluginPaths = PluginPathConfig::resolve($io);
        return $this->pluginPaths !== null;
    }

    private function resolveSource(string $source, SymfonyStyle $io): ?string
    {
        if (filter_var($source, FILTER_VALIDATE_URL)) {
            if (!str_starts_with($source, 'https://')) {
                $io->error('Only HTTPS URLs are allowed.');
                return null;
            }
            return $this->downloadZip($source, $io);
        }

        if (!file_exists($source)) {
            $io->error("File not found: '$source'");
            return null;
        }

        return $source;
    }

    private function downloadZip(string $url, SymfonyStyle $io): ?string
    {
        $io->writeln("<fg=cyan>⬇ Downloading:</> $url");

        $tempFile = sys_get_temp_dir() . '/webrium_dl_' . uniqid() . '.zip';
        $context  = stream_context_create([
            'http' => ['timeout' => 60, 'follow_location' => 1, 'user_agent' => 'Webrium/Console'],
            'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $data = @file_get_contents($url, false, $context);
        if ($data === false) {
            $io->error("Failed to download: $url");
            return null;
        }

        file_put_contents($tempFile, $data);
        $io->writeln('<fg=green>✔ Download complete.</>');
        return $tempFile;
    }

    private function validateZip(string $path, SymfonyStyle $io): bool
    {
        if (!file_exists($path)) {
            $io->error("Zip file not found: $path");
            return false;
        }

        if (filesize($path) > 100 * 1024 * 1024) {
            $io->error('Zip file exceeds the 100 MB size limit.');
            return false;
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            $io->error('Not a valid zip archive.');
            return false;
        }

        if ($zip->count() > 1000) {
            $zip->close();
            $io->error('Zip contains too many files (limit: 1000).');
            return false;
        }

        $zip->close();
        return true;
    }

    private function extractZip(string $zipPath, string $destDir): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) return false;
        @mkdir($destDir, 0755, true);
        $zip->extractTo($destDir);
        $zip->close();
        return true;
    }

    private function readManifest(string $tempDir, SymfonyStyle $io): ?array
    {
        $jsonPath = $tempDir . '/plugin.json';

        if (!file_exists($jsonPath)) {
            $io->error('plugin.json not found in the archive root.');
            return null;
        }

        $data = json_decode(file_get_contents($jsonPath), true);

        if (!is_array($data)) {
            $io->error('plugin.json is not valid JSON.');
            return null;
        }

        foreach (['name', 'version', 'files'] as $field) {
            if (!isset($data[$field]) || ($field !== 'files' && empty($data[$field]))) {
                $io->error("plugin.json missing required field: '$field'.");
                return null;
            }
        }

        if (!preg_match('/^[a-z0-9\-_]+$/', $data['name'])) {
            $io->error("Invalid plugin name '{$data['name']}'. Use lowercase letters, numbers, hyphens, underscores only.");
            return null;
        }

        return $data;
    }

    private function buildPlan(array $manifest, string $tempDir, SymfonyStyle $io): ?array
    {
        $allowed     = [
            'php', 'html', 'htm', 'js', 'jsx', 'css', 'json', 'md', 'txt', 'svg', 'xml', 'vue',
            'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico',
            'woff', 'woff2', 'ttf', 'otf',
        ];
        $rasterImages = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico'];
        $fontFiles    = ['woff', 'woff2', 'ttf', 'otf'];
        $srcBase     = realpath($tempDir . '/src');
        $plan        = [];

        foreach ($manifest['files'] as $i => $entry) {
            if (empty($entry['src']) || empty($entry['dest'])) {
                $io->error("File entry #$i is missing 'src' or 'dest'.");
                return null;
            }

            $ext = strtolower(pathinfo($entry['src'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed, true)) {
                $io->error("Disallowed extension '$ext' in '{$entry['src']}'.");
                return null;
            }

            $srcPath = realpath($tempDir . '/src/' . ltrim($entry['src'], '/'));
            if (!$srcPath || !file_exists($srcPath)) {
                $io->error("Source file not found in archive: src/{$entry['src']}");
                return null;
            }

            if (!str_starts_with($srcPath, $srcBase)) {
                $io->error("Path traversal detected in src: '{$entry['src']}'.");
                return null;
            }

            if ((in_array($ext, $rasterImages, true) || in_array($ext, $fontFiles, true))
                && !$this->hasValidBinaryAssetSignature($srcPath, $ext)) {
                $io->error("File contents do not match the '$ext' extension in '{$entry['src']}'.");
                return null;
            }

            $destDir = Directory::path($entry['dest']);
            if (!$destDir) {
                $io->error("Unknown destination key '{$entry['dest']}'.");
                return null;
            }
            // The "root" key ends with a slash; a doubled one would be recorded as "/file".
            $destDir = rtrim($destDir, '/\\');

            if (!empty($entry['subpath'])) {
                if (!$this->isSafeSubpath($entry['subpath'])) {
                    $io->error("Path traversal detected in subpath for '{$entry['src']}'.");
                    return null;
                }
                $subpath = trim($entry['subpath'], '/\\');
                $destDir = $subpath === '' ? $destDir : $destDir . DIRECTORY_SEPARATOR . $subpath;
            }

            $destPath = $destDir . DIRECTORY_SEPARATOR . basename($entry['src']);

            if (!$this->resolvesInsideProject($destPath)) {
                $io->error("Path traversal detected in destination for '{$entry['src']}'.");
                return null;
            }

            $plan[] = [
                'src'          => $srcPath,
                'dest'         => $destPath,
                'dest_dir'     => $destDir,
                'overwrite'    => $entry['overwrite'] ?? false,
                // The manifest's own "src" string (e.g. "docs/SETUP.md"), kept
                // alongside the resolved absolute paths above so
                // post_install_message_file can find which installed file it
                // refers to without re-deriving it from $srcPath.
                'manifest_src' => $entry['src'],
            ];
        }

        return $plan;
    }

    /** A subpath is refused, not cleaned, when any of its segments is "..". */
    private function isSafeSubpath(mixed $subpath): bool
    {
        return is_string($subpath) && !$this->hasParentSegment($subpath);
    }

    private function hasParentSegment(string $path): bool
    {
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if (trim($segment) === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether writing to $path stays inside the project. The path may not exist
     * yet, so its nearest existing parent is resolved, including symbolic links.
     */
    private function resolvesInsideProject(string $path): bool
    {
        if ($this->hasParentSegment($path)) {
            return false;
        }

        while (!file_exists($path) && !is_link($path)) {
            $parent = dirname($path);
            if ($parent === $path) {
                return false;
            }
            $path = $parent;
        }

        $resolved = realpath($path);
        $root     = $this->projectRoot();

        return $resolved !== false
            && ($resolved === $root || str_starts_with($resolved, $root . DIRECTORY_SEPARATOR));
    }

    /**
     * Keep only the recorded files that belong to the project, so a registry
     * entry can never make a command read or delete a file elsewhere.
     *
     * @param  list<string> $files
     * @return list<string>
     */
    private function projectFilesOnly(array $files, SymfonyStyle $io): array
    {
        // The project may be reached through a symbolic link, so accept both forms.
        $roots = [$this->projectRoot(), dirname((string) Directory::path('app'))];

        $kept = [];
        foreach ($files as $file) {
            $absolute = $this->toAbsolutePath($file);
            foreach ($roots as $root) {
                if (!$this->hasParentSegment($absolute) && str_starts_with($absolute, $root . DIRECTORY_SEPARATOR)) {
                    $kept[] = $file;
                    continue 2;
                }
            }

            // Up to 2.5.0, files installed with the "root" destination were recorded as "/file".
            $relative = ltrim($file, '/');
            $inRoot   = $this->projectRoot() . DIRECTORY_SEPARATOR . $relative;
            if ($relative !== $file && is_file($inRoot) && $this->resolvesInsideProject($inRoot)) {
                $kept[] = $relative;
                continue;
            }

            $io->writeln("<fg=yellow>⚠ Skipped, outside the project:</> $file");
        }

        return $kept;
    }

    /**
     * Verify common raster and font formats by their binary signatures so an
     * executable or arbitrary file cannot be accepted merely by changing its
     * extension.
     */
    private function hasValidBinaryAssetSignature(string $path, string $extension): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $header = fread($handle, 12);
        fclose($handle);

        if (!is_string($header)) {
            return false;
        }

        return match ($extension) {
            'png' => str_starts_with($header, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($header, "\xff\xd8\xff"),
            'gif' => str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a'),
            'webp' => strlen($header) >= 12
                && substr($header, 0, 4) === 'RIFF'
                && substr($header, 8, 4) === 'WEBP',
            'ico' => str_starts_with($header, "\x00\x00\x01\x00"),
            'woff' => str_starts_with($header, 'wOFF'),
            'woff2' => str_starts_with($header, 'wOF2'),
            'ttf' => str_starts_with($header, "\x00\x01\x00\x00")
                || str_starts_with($header, 'true'),
            'otf' => str_starts_with($header, 'OTTO'),
            default => false,
        };
    }

    private function runHooks(array $hooks, string $stage, SymfonyStyle $io): bool
    {
        if (empty($hooks[$stage])) return true;

        $allowed = ['make:controller', 'make:model', 'make:route', 'init'];

        foreach ($hooks[$stage] as $cmd) {
            $parts   = explode(' ', trim($cmd));
            $command = $parts[0] ?? '';

            if (!in_array($command, $allowed, true)) {
                $io->error("Hook command '$command' is not allowed. Allowed: " . implode(', ', $allowed));
                return false;
            }

            $io->writeln("<fg=cyan>⚙ Hook [$stage]:</> php webrium $cmd");

            $app = $this->getApplication();
            if ($app === null) {
                $io->error('Cannot access application for hook execution.');
                return false;
            }

            $args   = array_slice($parts, 1);
            $input  = new \Symfony\Component\Console\Input\StringInput($cmd);
            $result = $app->find($command)->run($input, new \Symfony\Component\Console\Output\NullOutput());

            if ($result !== \Symfony\Component\Console\Command\Command::SUCCESS) {
                $io->error("Hook command failed: php webrium $cmd");
                return false;
            }

            $io->writeln("<fg=green>✔ Hook done.</>");
        }

        return true;
    }

    private function readRegistry(): array
    {
        $path = $this->registryPath();
        if (!file_exists($path)) return ['installed' => []];
        $data = json_decode(file_get_contents($path), true);
        return is_array($data) ? $data : ['installed' => []];
    }

    private function saveRegistry(array $registry): void
    {
        $path = $this->registryPath();
        @mkdir(dirname($path), 0755, true);
        file_put_contents(
            $path,
            json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            LOCK_EX
        );

        // A registry mutation makes any previously compiled view stale.
        $compiledPath = $this->pluginPath('compiled');
        if (is_file($compiledPath)) {
            @unlink($compiledPath);
        }
    }

    private function findInRegistry(array $registry, string $name): ?array
    {
        foreach ($registry['installed'] as $plugin) {
            if ($plugin['name'] === $name) return $plugin;
        }
        return null;
    }

    private function registryPath(): string
    {
        return $this->pluginPath('registry');
    }

    private function backupFiles(array $files, string $pluginName, string $tag, SymfonyStyle $io): void
    {
        $dir = $this->pluginPath('backups') . '/' . $pluginName . '_' . $tag . '_' . date('Ymd_His');
        @mkdir($dir, 0755, true);

        foreach ($files as $file) {
            $absolutePath = $this->toAbsolutePath($file);
            if (file_exists($absolutePath)) {
                $relativePath = $this->toRelativePath($absolutePath);
                $isAbsolute = str_starts_with($relativePath, DIRECTORY_SEPARATOR)
                    || preg_match('/^[A-Z]:\\\\/i', $relativePath);
                $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');

                if ($isAbsolute || $relativePath === '' || str_starts_with($relativePath, '../')) {
                    $relativePath = 'external/' . sha1($absolutePath) . '-' . basename($absolutePath);
                }

                $backupPath = $dir . '/' . $relativePath . '.bak';
                @mkdir(dirname($backupPath), 0755, true);
                copy($absolutePath, $backupPath);
            }
        }

        $io->writeln("<fg=yellow>⚠ Backup saved to:</> $dir");
    }

    /**
     * The installed file list of a registry entry, wherever it is stored:
     * inline in `files` (the original layout) or in the per-plugin JSON file
     * named by `files_path` (project-relative). Returns null when the list is
     * recorded in `files_path` but that file is missing or unreadable, so the
     * caller can stop instead of acting on an empty list.
     *
     * @return list<string>|null
     */
    private function pluginFiles(array $plugin): ?array
    {
        if (isset($plugin['files']) && is_array($plugin['files'])) {
            return array_values($plugin['files']);
        }

        if (!isset($plugin['files_path']) || !is_string($plugin['files_path']) || $plugin['files_path'] === '') {
            return [];
        }

        $absolute = $this->filesPathToAbsolute($plugin['files_path']);
        if ($absolute === null || !is_file($absolute)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($absolute), true);

        return is_array($data) ? array_values(array_map('strval', $data)) : null;
    }

    /** Error text for a plugin whose `files_path` list cannot be read. */
    private function missingFilesMessage(array $plugin): string
    {
        return "The file list of plugin '{$plugin['name']}' is missing or unreadable: "
            . ($plugin['files_path'] ?? '(no files_path)')
            . '. Restore it, or run plugin:files:merge after restoring.';
    }

    /**
     * Applies the configured storage mode to a registry entry's file list.
     * `split` writes it to `files/{name}.json` and keeps only `files_path` in
     * the entry; `inline` keeps `files` in the entry and removes any leftover
     * per-plugin file. The entry is returned with exactly one of the two keys.
     *
     * @param list<string> $files
     */
    private function withStoredFiles(array $entry, string $name, array $files): array
    {
        $split = ($this->pluginPaths['files_storage'] ?? PluginPathConfig::FILES_STORAGE_INLINE)
            === PluginPathConfig::FILES_STORAGE_SPLIT;

        if (!$split) {
            $this->deleteFilesFile($entry);
            unset($entry['files_path']);

            return $this->placeBeforeMeta($entry, 'files', $files);
        }

        $relative = $this->toRelativePath($this->pluginPaths['files'] . DIRECTORY_SEPARATOR . $name . '.json');
        $relative = str_replace('\\', '/', $relative);
        $absolute = $this->toAbsolutePath($relative);

        @mkdir(dirname($absolute), 0755, true);
        file_put_contents(
            $absolute,
            json_encode(array_values($files), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL,
            LOCK_EX
        );

        unset($entry['files']);

        return $this->placeBeforeMeta($entry, 'files_path', $relative);
    }

    /** Sets $key in place when it exists, otherwise inserts it just before `meta` so registry diffs stay small. */
    private function placeBeforeMeta(array $entry, string $key, mixed $value): array
    {
        if (array_key_exists($key, $entry) || !array_key_exists('meta', $entry)) {
            $entry[$key] = $value;

            return $entry;
        }

        $result = [];
        foreach ($entry as $k => $v) {
            if ($k === 'meta') {
                $result[$key] = $value;
            }
            $result[$k] = $v;
        }

        return $result;
    }

    /** Deletes the per-plugin file list a registry entry points to, if any. */
    private function deleteFilesFile(array $plugin): void
    {
        if (!isset($plugin['files_path']) || !is_string($plugin['files_path'])) {
            return;
        }

        $absolute = $this->filesPathToAbsolute($plugin['files_path']);
        if ($absolute !== null && is_file($absolute)) {
            @unlink($absolute);
        }
    }

    /** Resolves a `files_path` to an absolute path, refusing anything outside the project root or not a .json file. */
    private function filesPathToAbsolute(string $path): ?string
    {
        $normalized = str_replace('\\', '/', $path);
        if (str_contains($normalized, '../') || !str_ends_with($normalized, '.json')) {
            return null;
        }

        $absolute = $this->toAbsolutePath($normalized);
        $root = $this->projectRoot() . DIRECTORY_SEPARATOR;

        return str_starts_with($absolute, $root) ? $absolute : null;
    }

    private function pluginPath(string $key): string
    {
        if ($this->pluginPaths === null) {
            $root = $this->projectRoot();
            $defaults = [
                'registry' => 'storage/app/plugins/plugins.json',
                'compiled' => 'storage/framework/cache/plugins.compiled.json',
                'backups' => 'storage/app/plugins/backups',
            ];
            return $root . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $defaults[$key]);
        }

        return $this->pluginPaths[$key];
    }

    private function projectRoot(): string
    {
        return rtrim(realpath(Directory::path('app') . '/../') ?: getcwd(), DIRECTORY_SEPARATOR);
    }

    private function toRelativePath(string $absolutePath): string
    {
        $root = $this->projectRoot() . DIRECTORY_SEPARATOR;
        if (str_starts_with($absolutePath, $root)) {
            return substr($absolutePath, strlen($root));
        }
        return $absolutePath;
    }

    private function toAbsolutePath(string $path): string
    {
        // اگر از قبل absolute است (پلاگین‌های نصب‌شده با نسخه قدیمی) دست نمی‌زنیم
        if (str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Z]:\\\\/i', $path)) {
            return $path;
        }
        return $this->projectRoot() . DIRECTORY_SEPARATOR . $path;
    }

    private function cleanupTemp(string $tempDir, string $zipPath, string $source): void
    {
        $this->deleteDir($tempDir);
        if (filter_var($source, FILTER_VALIDATE_URL) && file_exists($zipPath)) {
            unlink($zipPath);
        }
    }

    private function deleteDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->deleteDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function printHash(string $zipPath, SymfonyStyle $io): void
    {
        $hash = hash_file('sha256', $zipPath);
        $io->writeln("<fg=cyan>SHA-256:</> $hash");
    }

    private function runSqlFiles(array $manifest, string $tempDir, SymfonyStyle $io): bool
    {
        if (empty($manifest['sql'])) return true;

        foreach ($manifest['sql'] as $relativePath) {
            $sqlPath = realpath($tempDir . '/src/' . ltrim($relativePath, '/'));

            if (!$sqlPath || !file_exists($sqlPath)) {
                $io->error("SQL file not found in archive: src/$relativePath");
                return false;
            }

            if (!str_starts_with($sqlPath, realpath($tempDir . '/src'))) {
                $io->error("Path traversal detected in sql entry: '$relativePath'.");
                return false;
            }

            $sql = file_get_contents($sqlPath);
            if (empty(trim($sql))) {
                $io->warning("SQL file is empty, skipping: $relativePath");
                continue;
            }

            $io->writeln("<fg=cyan>⚙ Running SQL:</> $relativePath");

            // Split into individual statements and execute each one
            $statements = array_filter(
                array_map('trim', explode(';', $sql)),
                fn($s) => $s !== ''
            );

            try {
                foreach ($statements as $statement) {
                    // FoxDB v5: DB::query() was removed. Use DB::statement()
                    // for raw SQL execution (DDL or DML). It runs via PDO::exec()
                    // and returns bool. SQL file statements here are arbitrary
                    // schema / data statements, so statement() is the correct
                    // replacement.
                    \Foxdb\DB::statement($statement);
                }
                $io->writeln("<fg=green>✔ SQL executed:</> $relativePath");
            } catch (\Exception $e) {
                $io->error("SQL execution failed for '$relativePath': " . $e->getMessage());
                return false;
            }
        }

        return true;
    }
}
