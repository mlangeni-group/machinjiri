<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Artisans\Terminal\Commands;

use Mlangeni\Machinjiri\Core\Frontend\FrontendComponentGenerator;
use Mlangeni\Machinjiri\Core\Frontend\FrontendProjectGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

final class FrontendCommands
{
    public static function getCommands(): array
    {
        return [
            new class extends Command {
                use CommandHelper;

                public function __construct()
                {
                    parent::__construct('frontend:setup');
                    $this->setDescription('Scaffold and install a runnable React or Angular frontend');
                }

                protected function configure(): void
                {
                    $this->addArgument('framework', InputArgument::REQUIRED, 'Frontend framework: react or angular');
                    $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Replace generated files and npm scripts');
                    $this->addOption('no-install', null, InputOption::VALUE_NONE, 'Generate files without running npm install');
                }

                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    return $this->executeWithStyle($input, $output, 'Frontend Project Setup', function (SymfonyStyle $io) use ($input): int {
                        $workingDirectory = getcwd();
                        if ($workingDirectory === false) {
                            $io->error('Unable to determine the current application directory.');
                            return Command::FAILURE;
                        }

                        $framework = (string) $input->getArgument('framework');
                        $files = (new FrontendProjectGenerator($workingDirectory))->setup(
                            $framework,
                            (bool) $input->getOption('force')
                        );
                        $io->success(sprintf('%s frontend files generated.', ucfirst($framework)));
                        $io->listing($files);

                        if ($input->getOption('no-install')) {
                            $io->note('Dependencies were not installed. Run npm install in the application directory.');
                            return Command::SUCCESS;
                        }

                        $binary = getenv('NPM_BINARY') ?: 'npm';
                        $process = new Process([$binary, 'install'], $workingDirectory);
                        $process->setTimeout(null);
                        $process->run(static function (string $type, string $buffer) use ($io): void {
                            $io->write($buffer);
                        });

                        if (!$process->isSuccessful()) {
                            $io->error('npm install failed. Generated files were kept; resolve the npm error and run npm install again.');
                            return Command::FAILURE;
                        }

                        $io->success('Frontend dependencies installed.');
                        return Command::SUCCESS;
                    });
                }
            },
            new class extends Command {
                use CommandHelper;

                public function __construct()
                {
                    parent::__construct('make:component');
                    $this->setDescription('Create a React or Angular frontend component');
                }

                protected function configure(): void
                {
                    $this->addArgument('name', InputArgument::REQUIRED, 'PascalCase component name, optionally nested');
                    $this->addOption(
                        'framework',
                        'f',
                        InputOption::VALUE_REQUIRED,
                        'Frontend framework: react or angular',
                        'react'
                    );
                    $this->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite an existing component');
                }

                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    return $this->executeWithStyle($input, $output, 'Frontend Component Generator', function (SymfonyStyle $io) use ($input): int {
                        $framework = (string) $input->getOption('framework');
                        $workingDirectory = getcwd();
                        if ($workingDirectory === false) {
                            $io->error('Unable to determine the current application directory.');
                            return Command::FAILURE;
                        }

                        $path = (new FrontendComponentGenerator($workingDirectory))->make(
                            $framework,
                            (string) $input->getArgument('name'),
                            (bool) $input->getOption('force')
                        );

                        $io->success(sprintf('%s component created.', ucfirst($framework)));
                        $io->definitionList(['Path' => $path]);

                        return Command::SUCCESS;
                    });
                }
            },
            self::npmScriptCommand('frontend:dev', 'dev', 'Start the frontend development server'),
            self::npmScriptCommand('frontend:build', 'build', 'Build production frontend assets'),
        ];
    }

    private static function npmScriptCommand(string $name, string $script, string $description): Command
    {
        return new class($name, $script, $description) extends Command {
            use CommandHelper;

            public function __construct(
                private readonly string $commandName,
                private readonly string $scriptName,
                private readonly string $commandDescription
            ) {
                parent::__construct($commandName);
                $this->setDescription($commandDescription);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return $this->executeWithStyle($input, $output, 'Frontend Assets', function (SymfonyStyle $io): int {
                    $workingDirectory = getcwd();
                    if ($workingDirectory === false || !is_file($workingDirectory . '/package.json')) {
                        $io->error('No package.json found in the current application directory.');
                        return Command::FAILURE;
                    }

                    $binary = getenv('NPM_BINARY') ?: 'npm';
                    $process = new Process([$binary, 'run', $this->scriptName], $workingDirectory);
                    $process->setTimeout(null);
                    $process->run(static function (string $type, string $buffer) use ($io): void {
                        $io->write($buffer);
                    });

                    if (!$process->isSuccessful()) {
                        $io->error(sprintf('Frontend script "%s" failed.', $this->scriptName));
                        return Command::FAILURE;
                    }

                    $io->success(sprintf('Frontend script "%s" completed.', $this->scriptName));
                    return Command::SUCCESS;
                });
            }
        };
    }
}
