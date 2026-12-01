<?php

namespace App\Support\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Replaces Laravel's `log` mail transport. The stock one writes the whole message to the log: invitation links, approval
 * links, one-time codes and personal data, kept as long as the log is. This one writes only who it was for and the
 * subject, and says plainly that nothing was delivered.
 */
class RedactedLogTransport extends AbstractTransport
{
    public function __construct(private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        $email = $original instanceof Message ? MessageConverter::toEmail($original) : new Email;
        $addresses = fn (array $list) => array_map(fn (Address $address) => $address->getAddress(), $list);

        $this->logger->info('Mail not delivered (log mailer): recipients and subject only.', [
            'to' => $addresses($email->getTo()),
            'cc' => $addresses($email->getCc()),
            'bcc' => count($email->getBcc()),
            'subject' => $email->getSubject(),
        ]);
    }

    public function __toString(): string
    {
        return 'log';
    }
}
