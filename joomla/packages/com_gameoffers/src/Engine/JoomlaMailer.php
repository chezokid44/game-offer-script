<?php

declare(strict_types=1);

namespace GameOffers\Component\Gameoffers\Administrator\Engine;

defined('_JEXEC') or die;

use GameOffers\Engine\Mailer;
use GameOffers\Engine\UserError;
use Joomla\CMS\Factory;
use Joomla\CMS\Mail\MailerFactoryInterface;

/** Uses the mail settings in Joomla's Global Configuration. */
final class JoomlaMailer implements Mailer
{
    public function send(string $to, string $subject, string $body): void
    {
        $reason = '';
        try {
            $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
            $mailer->addRecipient($to);
            $mailer->setSubject($subject);
            $mailer->setBody($body);
            $sent = $mailer->send() !== false;
        } catch (\Exception $e) {
            $sent = false;
            $reason = $e->getMessage();
        }
        if (!$sent) {
            throw new UserError('Joomla could not send the email. ' . $reason);
        }
    }

    public function defaultRecipient(): string
    {
        return (string) Factory::getApplication()->get('mailfrom');
    }
}
