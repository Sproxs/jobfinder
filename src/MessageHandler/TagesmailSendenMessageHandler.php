<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\TagesmailSenden;
use App\Service\Tagesmail\Tagesmailversand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class TagesmailSendenMessageHandler
{
    public function __construct(
        private Tagesmailversand $versand,
    ) {
    }

    public function __invoke(TagesmailSenden $senden): void
    {
        $this->versand->durchlaufen($senden->jobsuchenderId);
    }
}
