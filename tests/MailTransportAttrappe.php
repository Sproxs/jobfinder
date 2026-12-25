<?php

declare(strict_types=1);

namespace App\Tests;

use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/**
 * Mail-Transport für Tests: nimmt Mails an und merkt sie sich, lehnt aber Mails an die angegebenen Adressen ab wie ein
 * Mailserver, dessen Meldung die Adresse nennt (550 … Recipient address rejected). Mit dem Event-Dispatcher des
 * Containers rendert er Twig-Mails wie ein echter Transport.
 */
final class MailTransportAttrappe extends AbstractTransport
{
    /** @var list<Email> */
    public array $angenommen = [];

    public int $abgelehnt = 0;

    /** Läuft bei jedem Versuch vor dem Annehmen oder Ablehnen, etwa um im Test einen Fehler danach auszulösen */
    public ?\Closure $beimSenden = null;

    /**
     * @param list<string> $ablehnen Empfänger, deren Mails scheitern; im Test änderbar
     */
    public function __construct(EventDispatcherInterface $dispatcher, public array $ablehnen = [])
    {
        parent::__construct($dispatcher);
    }

    protected function doSend(SentMessage $message): void
    {
        if (null !== $this->beimSenden) {
            ($this->beimSenden)();
        }
        foreach ($message->getEnvelope()->getRecipients() as $empfaenger) {
            if (\in_array($empfaenger->getAddress(), $this->ablehnen, true)) {
                ++$this->abgelehnt;

                throw new TransportException(\sprintf('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <%s>: Recipient address rejected".', $empfaenger->getAddress()));
            }
        }
        $original = $message->getOriginalMessage();
        \assert($original instanceof Email);
        $this->angenommen[] = $original;
    }

    public function __toString(): string
    {
        return 'attrappe://';
    }
}
