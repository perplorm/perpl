<?php

declare(strict_types = 1);

namespace Propel\Generator;

use Propel\Runtime\Perpl;
use ReflectionClass;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;
use function extension_loaded;
use function in_array;

class Application extends SymfonyApplication
{
    /**
     * @return self
     */
    public static function perplCli(): self
    {
        $finder = new Finder();
        $finder->files()->name('*.php')->in(__DIR__ . '/Command')->depth(0);

        $app = new self('Perpl CLI', Perpl::VERSION);

        $namespace = '\\Propel\\Generator\\Command\\';

        foreach ($finder as $file) {
            /** @var class-string $classString */
            $classString = $namespace . $file->getBasename('.php');
            $r = new ReflectionClass($classString);
            if ($r->isSubclassOf(Command::class) && !$r->isAbstract()) {
                $app->addCommands([$r->newInstance()]); // Using addCommands for BC with Symfony <8.0
            }
        }

        return $app;
    }

    /**
     * @param \Symfony\Component\Console\Input\InputInterface $input
     * @param \Symfony\Component\Console\Output\OutputInterface $output
     *
     * @return int
     */
    #[\Override]
    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        $command = $input->getFirstArgument();
        $xdebugNoWarn = in_array($command, ['completion', '_complete']);

        if (!$xdebugNoWarn && extension_loaded('xdebug')) {
            $output->writeln(
                '<comment>You are running perpl with xdebug enabled. This has a major impact on runtime performance.</comment>' . "\n",
            );
        }

        return parent::doRun($input, $output);
    }
}
