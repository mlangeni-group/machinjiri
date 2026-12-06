<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Artisans\Terminal;

use Symfony\Component\Console\Application;
use Mlangeni\Machinjiri\Core\Database\Utility\DatabaseBackupCommands;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Mlangeni\Machinjiri\Core\Artisans\Terminal\Commands\{
    App,
    DatabaseCommands,
    NotificationCommand,
    Network,
    PHPServerCommands,
    QueueWorkerCommand,
    ServiceProviderCommand,
    TaskSchedulerCommand,
    ViewCommands,
    WebhookCommand
};

class Terminal extends Application
{
    public const TERMINAL_VERSION = '2.1';

    /** @var list<class-string> */
    protected $commandClasses = [
        App::class,
        PHPServerCommands::class,
        ServiceProviderCommand::class,
        QueueWorkerCommand::class,
        TaskSchedulerCommand::class,
        ViewCommands::class,
        WebhookCommand::class,
        Network::class,
        DatabaseCommands::class,
        DatabaseBackupCommands::class,
        NotificationCommand::class,
    ];

    public function __construct()
    {
        parent::__construct('Machinjiri Terminal', self::TERMINAL_VERSION);
        $this->registerCommands();
    }

    protected function registerCommands(): void
    {
        foreach ($this->commandClasses as $commandClass) {
            $this->registerCommandsFromClass($commandClass);
        }

        $this->registerApplicationCommands();
    }

    public function addCommandClass(string $commandClass): void
    {
        if (in_array($commandClass, $this->commandClasses, true)) {
            return;
        }

        $this->registerCommandsFromClass($commandClass);
        $this->commandClasses[] = $commandClass;
    }

    private function registerCommandsFromClass(string $commandClass): void
    {
        if (class_exists($commandClass)
            && is_subclass_of($commandClass, \Symfony\Component\Console\Command\Command::class)
            && !is_callable([$commandClass, 'getCommands'])) {
            $this->add(new $commandClass());
            return;
        }

        if (!class_exists($commandClass) || !is_callable([$commandClass, 'getCommands'])) {
            throw new \InvalidArgumentException(sprintf(
                'Command class "%s" must be an existing Symfony Console command or have a public static getCommands() method.',
                $commandClass
            ));
        }

        $commands = $commandClass::getCommands();
        if (!is_array($commands)) {
            throw new \UnexpectedValueException(sprintf(
                'Command provider "%s" must return an array of Symfony Console commands.',
                $commandClass
            ));
        }

        foreach ($commands as $command) {
            if (!$command instanceof \Symfony\Component\Console\Command\Command) {
                throw new \UnexpectedValueException(sprintf(
                    'Command provider "%s" returned a value that is not a Symfony Console command.',
                    $commandClass
                ));
            }
        }

        foreach ($commands as $command) {
            $this->add($command);
        }
    }

    private function registerApplicationCommands(): void
    {
        $commandsPath = $this->applicationRoot() . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'Commands';
        if (!is_dir($commandsPath)) {
            return;
        }

        $commandsPath = realpath($commandsPath);
        if ($commandsPath === false) {
            throw new \RuntimeException('Unable to resolve the application Commands directory.');
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($commandsPath, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($commandsPath) + 1);
            $className = 'App\\Commands\\' . str_replace(
                DIRECTORY_SEPARATOR,
                '\\',
                substr($relativePath, 0, -4)
            );

            if (!class_exists($className)) {
                throw new \InvalidArgumentException(sprintf(
                    'Custom command class "%s" could not be autoloaded from "%s".',
                    $className,
                    $file->getPathname()
                ));
            }

            $this->addCommandClass($className);
        }
    }

    private function applicationRoot(): string
    {
        if (defined('BASE')) {
            return rtrim(BASE, DIRECTORY_SEPARATOR);
        }

        $entryPoint = $_SERVER['argv'][0] ?? null;
        if (is_string($entryPoint) && is_file($entryPoint)) {
            $resolvedEntryPoint = realpath($entryPoint);
            if ($resolvedEntryPoint !== false && basename($resolvedEntryPoint) === 'artisan') {
                return dirname($resolvedEntryPoint);
            }
        }

        $workingDirectory = getcwd();
        if ($workingDirectory === false) {
            throw new \RuntimeException('Unable to determine the application root directory.');
        }

        return $workingDirectory;
    }
}