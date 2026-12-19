<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class PingCommand extends Command
{
    public function __construct()
    {
        parent::__construct('fixture:ping');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('pong');

        return Command::SUCCESS;
    }
}

class SecondCommand extends Command
{
    public function __construct()
    {
        parent::__construct('fixture:second');
    }
}

class ClashingCommand extends Command
{
    public function __construct()
    {
        parent::__construct('init');
    }
}

class NamelessCommand extends Command
{
}

class CommandProvider
{
    /**
     * @return list<Command>
     */
    public static function commands(): array
    {
        return [new PingCommand(), new SecondCommand()];
    }
}

class BadProvider
{
    /**
     * @return list<string>
     */
    public static function commands(): array
    {
        return ['not a command'];
    }
}

class NotACommand
{
}

class InstanceProvider
{
    public function commands(): array
    {
        return [];
    }
}
