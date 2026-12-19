<?php

namespace Webrium\Console\Plugin;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;
use Webrium\Directory;

class PluginInstall extends Command
{
    use PluginHelper;

    protected static $defaultName        = 'plugin:install';
    protected static $defaultDescription = 'Install a plugin from a local zip file or URL';

    protected function configure()
    {
        Directory::initDefaultStructure();
        $this
            ->addArgument('source', InputArgument::REQUIRED, 'Path to plugin zip or https:// URL')
            ->addOption('force',    'f',  InputOption::VALUE_NONE, 'Overwrite existing files')
            ->addOption('dry-run',  null, InputOption::VALUE_NONE, 'Preview without making changes')
            ->addOption('no-backup', null, InputOption::VALUE_NONE, 'Skip backup of overwritten files');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $io       = new SymfonyStyle($input, $output);
        $source   = $input->getArgument('source');
        $force    = $input->getOption('force');
        $dryRun   = $input->getOption('dry-run');
        $noBackup = $input->getOption('no-backup');

        if (!$this->initializePluginPaths($io)) {
            return Command::FAILURE;
        }

        if ($dryRun) $io->note('Dry-run mode: no files will be written.');

        // 1. Resolve source
        $zipPath = $this->resolveSource($source, $io);
        if ($zipPath === null) return Command::FAILURE;

        $zipHash = hash_file('sha256', $zipPath);

        // 2. Validate zip
        if (!$this->validateZip($zipPath, $io)) {
            $this->cleanupTemp('', $zipPath, $source);
            return Command::FAILURE;
        }

        // 3. Extract to temp
        $tempDir = sys_get_temp_dir() . '/webrium_plugin_' . uniqid();
        if (!$this->extractZip($zipPath, $tempDir)) {
            $io->error('Failed to extract zip archive.');
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 4. Read manifest
        $manifest = $this->readManifest($tempDir, $io);
        if ($manifest === null) {
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 5. Check if already installed
        $registry = $this->readRegistry();
        if ($this->findInRegistry($registry, $manifest['name']) !== null) {
            $io->error("Plugin '{$manifest['name']}' is already installed. Use plugin:update to upgrade.");
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        $npm = $this->npmDeclared($manifest, $io);
        if ($npm === null) {
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 6. Build install plan
        $plan = $this->buildPlan($manifest, $tempDir, $io);
        if ($plan === null) {
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 7. Conflict check
        $conflicts = array_filter($plan, fn($e) => file_exists($e['dest']));
        if (!empty($conflicts) && !$force) {
            $io->warning('The following files already exist (use --force to overwrite):');
            foreach ($conflicts as $c) $io->writeln("  <fg=yellow>✖</> {$c['dest']}");
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 8. Show plan
        $io->title("{$manifest['name']} v{$manifest['version']}");
        $io->writeln('<fg=cyan>Files to be installed:</>');
        foreach ($plan as $entry) {
            $tag = file_exists($entry['dest']) ? '<fg=yellow>[overwrite]</>' : '<fg=green>[new]      </>';
            $io->writeln("  $tag {$entry['dest']}");
        }

        // 9. Show hooks
        if (!empty($manifest['hooks']['before_install'])) {
            $io->writeln('');
            $io->writeln('<fg=cyan>Before-install hooks:</>');
            foreach ($manifest['hooks']['before_install'] as $cmd) $io->writeln("  ⚙ $cmd");
        }
        if (!empty($manifest['hooks']['after_install'])) {
            $io->writeln('');
            $io->writeln('<fg=cyan>After-install hooks:</>');
            foreach ($manifest['hooks']['after_install'] as $cmd) $io->writeln("  ⚙ $cmd");
        }

        $this->npmInstall($npm, [], $io, true);

        $io->writeln('');
        $this->printHash($zipPath, $io);

        if ($dryRun) {
            $io->success('Dry-run complete. No files were written.');
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::SUCCESS;
        }

        // 10. Before-install hooks
        if (!$this->runHooks($manifest['hooks'] ?? [], 'before_install', $io)) {
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 11. Backup conflicts
        if (!$noBackup && !empty($conflicts)) {
            $conflictPaths = array_column(array_values($conflicts), 'dest');
            $this->backupFiles($conflictPaths, $manifest['name'], 'pre-install', $io);
        }

        // 12. Copy files
        $installed = [];
        foreach ($plan as $entry) {
            @mkdir($entry['dest_dir'], 0755, true);
            if (!copy($entry['src'], $entry['dest'])) {
                $io->error("Failed to copy file to: {$entry['dest']}");
                $this->cleanupTemp($tempDir, $zipPath, $source);
                return Command::FAILURE;
            }
            $installed[] = $this->toRelativePath($entry['dest']);
            $io->writeln("<fg=green>✔ Installed:</> {$entry['dest']}");
        }

        if (!$this->runSqlFiles($manifest, $tempDir, $io)) {
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        $npmOwned = $this->npmInstall($npm, [], $io);

        // 13. After-install hooks
        if (!$this->runHooks($manifest['hooks'] ?? [], 'after_install', $io)) {
            $this->cleanupTemp($tempDir, $zipPath, $source);
            return Command::FAILURE;
        }

        // 14. Register
        $registry['installed'][] = $this->withStoredFiles([
            'status' => 'active',  // disabled or active
            'name'         => $manifest['name'],
            'version'      => $manifest['version'],
            'description'  => $manifest['description'] ?? '',
            'author'       => $manifest['author'] ?? '',
            'installed_at' => date('Y-m-d H:i:s'),
            'hash'         => $zipHash,
            'meta'         => $manifest['meta'] ?? [],
        ], $manifest['name'], $installed);
        $entryIndex = array_key_last($registry['installed']);
        $registry['installed'][$entryIndex] = $this->withNpm($registry['installed'][$entryIndex], $npm, $npmOwned);

        $this->saveRegistry($registry);

        $this->cleanupTemp($tempDir, $zipPath, $source);
        $io->success("Plugin '{$manifest['name']}' v{$manifest['version']} installed successfully.");

        $this->showPostInstallMessage($manifest, $plan, $io);

        return Command::SUCCESS;
    }

    /**
     * Print a plugin-authored message after a successful install, if the
     * manifest defines one. post_install_message_file (a "src" value that
     * must match one of the plugin's own installed files) takes priority —
     * its installed content is read fresh off disk — falling back to the
     * literal post_install_message string. Neither is required; nothing is
     * printed if both are absent.
     */
    private function showPostInstallMessage(array $manifest, array $plan, SymfonyStyle $io): void
    {
        $message = null;

        if (!empty($manifest['post_install_message_file'])) {
            foreach ($plan as $entry) {
                if ($entry['manifest_src'] === $manifest['post_install_message_file']) {
                    $content = @file_get_contents($entry['dest']);
                    if ($content !== false) {
                        $message = $content;
                    }
                    break;
                }
            }
        }

        if ($message === null && !empty($manifest['post_install_message'])) {
            $message = $manifest['post_install_message'];
        }

        if ($message === null) {
            return;
        }

        $io->newLine();
        $io->writeln('<fg=yellow>Next steps:</>');
        $io->writeln($message);
    }
}
