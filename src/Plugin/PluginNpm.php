<?php

namespace Webrium\Console\Plugin;

use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * npm packages a plugin's frontend needs.
 *
 * A plugin definition (and so plugin.json) may carry `"npm": {"package": "range"}`. Installing a plugin adds the
 * packages the project does not have yet to `dependencies` in the project's package.json; it never installs
 * anything itself (run `npm install`, then the frontend build). A package the project already lists is left alone,
 * whatever its range. The registry remembers what the plugin declared (`npm`) and which packages it added itself
 * (`npm_added`), so removing or updating the plugin only takes out what it brought and nobody else needs.
 */
trait PluginNpm
{
    private const NPM_NAME  = '/^(?:@[a-z0-9][a-z0-9._~-]*\/)?[a-z0-9][a-z0-9._~-]*$/';
    // A version range or dist-tag only: no URL, git, file or path specifier (":" and "/" are not allowed).
    private const NPM_RANGE = '/^[A-Za-z0-9^~<>=*.+| _-]{1,100}$/';

    /** Validates the `npm` field of a manifest or definition. Returns name => range, or null (error printed). */
    private function npmDeclared(array $manifest, SymfonyStyle $io): ?array
    {
        $npm = $manifest['npm'] ?? [];
        if ($npm === []) {
            return [];
        }
        if (!is_array($npm) || array_is_list($npm)) {
            $io->error("'npm' must be an object of package => version range.");
            return null;
        }

        $out = [];
        foreach ($npm as $name => $range) {
            if (!is_string($name) || strlen($name) > 214 || !preg_match(self::NPM_NAME, $name)) {
                $io->error("Invalid npm package name '$name'.");
                return null;
            }
            if (!is_string($range) || trim($range) === '' || !preg_match(self::NPM_RANGE, $range)) {
                $io->error("Invalid npm version range for '$name' (a version range or tag only, no URL, git or path).");
                return null;
            }
            $out[$name] = trim($range);
        }

        return $out;
    }

    private function npmPackageJsonPath(): string
    {
        return $this->projectRoot() . DIRECTORY_SEPARATOR . 'package.json';
    }

    /** @return array{0: array|null, 1: string, 2: string} decoded package.json (null if missing/invalid), indent, trailing newline */
    private function npmReadPackageJson(): array
    {
        $path = $this->npmPackageJsonPath();
        if (!is_file($path)) {
            return [null, '  ', "\n"];
        }
        $raw  = (string) file_get_contents($path);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [null, '  ', "\n"];
        }
        $indent = preg_match('/^\{\R([ \t]+)"/', $raw, $m) ? $m[1] : '  ';

        return [$data, $indent, str_ends_with($raw, "\n") ? "\n" : ''];
    }

    private function npmWritePackageJson(array $data, string $indent, string $newline): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($indent !== '    ') {
            $json = preg_replace_callback('/^( +)/m', fn($m) => str_repeat($indent, intdiv(strlen($m[1]), 4)), $json);
        }
        file_put_contents($this->npmPackageJsonPath(), $json . $newline, LOCK_EX);
    }

    private function npmListed(array $package, string $name): bool
    {
        foreach (['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies'] as $key) {
            if (isset($package[$key][$name])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adds the declared packages the project lacks. $previousAdded are the packages an earlier version of this
     * plugin added (update): they stay ours. Returns the names added now plus $previousAdded that are still declared.
     * With $dryRun nothing is written.
     *
     * @return string[] packages this plugin owns in package.json after the call
     */
    private function npmInstall(array $declared, array $previousAdded, SymfonyStyle $io, bool $dryRun = false): array
    {
        if ($declared === []) {
            return [];
        }

        [$package, $indent, $newline] = $this->npmReadPackageJson();
        $io->writeln('');
        $io->writeln('<fg=cyan>npm packages:</>');
        if ($package === null) {
            $io->warning('No valid package.json in the project root: add the packages below by hand.');
            foreach ($declared as $name => $range) {
                $io->writeln("  ⚠ $name@$range");
            }
            return [];
        }

        $owned = [];
        foreach ($declared as $name => $range) {
            if (in_array($name, $previousAdded, true)) {
                $owned[] = $name;
                $io->writeln("  <fg=gray>= $name (added by this plugin earlier)</>");
            } elseif ($this->npmListed($package, $name)) {
                $io->writeln("  <fg=gray>= $name already in package.json (kept as is)</>");
            } else {
                $owned[] = $name;
                $package['dependencies'][$name] = $range;
                $io->writeln("  <fg=green>+ $name@$range</>");
            }
        }

        if (isset($package['dependencies'])) {
            ksort($package['dependencies']);
        }
        if (!$dryRun && array_diff($owned, $previousAdded) !== []) {
            $this->npmWritePackageJson($package, $indent, $newline);
            $io->note('package.json changed: run "npm install", then the frontend build.');
        }

        return $owned;
    }

    /**
     * Gives up the packages in $owned: those no other plugin declares are removed from package.json; those another
     * plugin still declares stay, and that plugin becomes their owner (so removing it later takes them out).
     * Returns the registry with the ownership moved; the caller saves it.
     */
    private function npmRelease(array $owned, array $registry, string $pluginName, SymfonyStyle $io): array
    {
        if ($owned === []) {
            return $registry;
        }
        [$package, $indent, $newline] = $this->npmReadPackageJson();

        $changed = false;
        foreach ($owned as $name) {
            $heir = null;
            foreach ($registry['installed'] ?? [] as $index => $plugin) {
                if (($plugin['name'] ?? '') !== $pluginName && isset($plugin['npm'][$name])) {
                    $heir = $index;
                    break;
                }
            }
            if ($heir !== null) {
                $registry['installed'][$heir] = $this->withNpm(
                    $registry['installed'][$heir],
                    $registry['installed'][$heir]['npm'],
                    array_values(array_unique([...($registry['installed'][$heir]['npm_added'] ?? []), $name]))
                );
                continue;
            }
            if ($package !== null && isset($package['dependencies'][$name])) {
                unset($package['dependencies'][$name]);
                $changed = true;
                $io->writeln("<fg=red>✖ npm package removed from package.json:</> $name");
            }
        }
        if ($changed) {
            if ($package['dependencies'] === []) {
                unset($package['dependencies']);
            }
            $this->npmWritePackageJson($package, $indent, $newline);
            $io->note('package.json changed: run "npm install" to prune node_modules.');
        }

        return $registry;
    }

    /** Sets or drops the registry fields `npm` and `npm_added` of an entry. */
    private function withNpm(array $entry, array $declared, array $owned): array
    {
        foreach (['npm' => $declared, 'npm_added' => $owned] as $key => $value) {
            if ($value === []) {
                unset($entry[$key]);
            } else {
                $entry = $this->placeBeforeMeta($entry, $key, $value);
            }
        }
        return $entry;
    }
}
