<?php

namespace App\Command;

use App\Service\Payments\GiftCards;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:gift-cards:expire', description: 'Expire gift cards past their date and post the unspent balance as breakage; safe to run often.')]
final class ExpireGiftCardsCommand extends Command
{
    public function __construct(private readonly GiftCards $giftCards)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->giftCards->expire(new \DateTimeImmutable('today'));
        (new SymfonyStyle($input, $output))->success(sprintf('Expired %d gift card(s).', $count));

        return Command::SUCCESS;
    }
}
