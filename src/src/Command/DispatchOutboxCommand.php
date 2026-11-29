<?php

namespace App\Command;

use App\Service\Ecommerce\WebhookDispatcher;
use App\Service\Module\ModuleGate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:outbox:dispatch', description: 'Deliver due webhook messages from the outbox (signed, retried with backoff); run it every minute.')]
final class DispatchOutboxCommand extends Command
{
    public function __construct(private readonly WebhookDispatcher $dispatcher, private readonly ModuleGate $modules)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Messages to deliver in this run', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->modules->isEnabled('ecommerce')) {
            $io->note('The e-commerce module is off; nothing is delivered.');

            return Command::SUCCESS;
        }
        $result = $this->dispatcher->run(new \DateTimeImmutable(), max(1, min(1000, (int) $input->getOption('limit'))));
        $io->success(sprintf('Delivered %d, will retry %d, gave up on %d message(s).', $result['delivered'], $result['failed'], $result['dead']));

        return Command::SUCCESS;
    }
}
