<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\Mailer;
use GameOffers\Engine\UserError;

/** Uses wp_mail(), so the site's own mail setup applies. */
final class WpMailer implements Mailer
{
    public function send(string $to, string $subject, string $body): void
    {
        $reason = '';
        $listen = static function (\WP_Error $error) use (&$reason): void {
            $reason = $error->get_error_message();
        };
        add_action('wp_mail_failed', $listen);
        try {
            $sent = wp_mail($to, $subject, $body);
        } catch (\Exception $e) {
            // SMTP plugins replace wp_mail() and may throw.
            $sent = false;
            $reason = $e->getMessage();
        } finally {
            remove_action('wp_mail_failed', $listen);
        }
        if (!$sent) {
            throw new UserError('WordPress could not send the email. ' . $reason);
        }
    }

    public function defaultRecipient(): string
    {
        return (string) get_option('admin_email');
    }
}
