<?php

declare(strict_types=1);

use GameOffers\Engine\Admin\AdminApp;
use GameOffers\Engine\Mailer;
use GameOffers\Engine\UserError;
use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

/** Sends email through the server's own mail program or an SMTP server, as chosen in the admin. */
final class StandaloneMailer implements Mailer
{
    private const METHODS = ['mail' => 'This web server (PHP mail)', 'smtp' => 'An SMTP server'];
    private const SECURITY = ['tls' => 'STARTTLS (usually port 587)', 'ssl' => 'SSL/TLS (usually port 465)', 'none' => 'None'];
    /** Seconds to wait for each reply. */
    private const TIMEOUT = 15;

    public function __construct(private readonly App $app)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        foreach (['Exception', 'SMTP', 'PHPMailer'] as $file) {
            require_once __DIR__ . "/PHPMailer/$file.php";
        }
        $settings = $this->app->engine->settings;
        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->setFrom($settings->get('mail_from'), 'Game Offers');
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->Body = $body;
            if ($settings->get('mail_method') === 'smtp') {
                $security = $settings->get('smtp_security');
                $mail->isSMTP();
                $mail->Timeout = self::TIMEOUT;
                // Otherwise a server that connects but never answers holds up the page for 5 minutes.
                $mail->getSMTPInstance()->Timelimit = self::TIMEOUT;
                $mail->Host = $settings->get('smtp_host');
                $mail->Port = (int) $settings->get('smtp_port');
                $mail->SMTPSecure = $security === 'none' ? '' : $security;
                $mail->SMTPAutoTLS = $security !== 'none';
                $mail->SMTPAuth = $settings->get('smtp_user') !== '';
                $mail->Username = $settings->get('smtp_user');
                $mail->Password = $settings->get('smtp_password');
            }
            $mail->send();
        } catch (MailException $e) {
            throw new UserError('The email could not be sent. ' . trim(strip_tags($e->getMessage())));
        }
    }

    public function defaultRecipient(): string
    {
        return '';
    }

    public function fields(): string
    {
        $settings = $this->app->engine->settings;

        return AdminApp::field('Send emails from', 'go_mail_from', $settings->get('mail_from'), 'maxlength="254"', 'Use an address at your own domain, or the one your SMTP account belongs to.', 'email')
            . AdminApp::select('Send using', 'go_mail_method', self::METHODS, $settings->get('mail_method') ?: 'mail', 'If the test email does not arrive, use an SMTP server. Your email provider or web host has the details.')
            . '<h3>SMTP server</h3><p>Only needed when sending through an SMTP server.</p>'
            . AdminApp::field('Server', 'go_smtp_host', $settings->get('smtp_host'), 'maxlength="253" placeholder="smtp.example.com"')
            . AdminApp::select('Security', 'go_smtp_security', self::SECURITY, $settings->get('smtp_security') ?: 'tls')
            . AdminApp::field('Port', 'go_smtp_port', $settings->get('smtp_port') ?: '587', 'inputmode="numeric" maxlength="5"')
            . AdminApp::field('Username', 'go_smtp_user', $settings->get('smtp_user'), 'maxlength="255" autocomplete="off"', 'Leave empty if the server does not ask for a login.')
            . AdminApp::field(
                'Password',
                'go_smtp_password',
                '',
                'maxlength="1000" autocomplete="new-password"',
                $settings->get('smtp_password') === '' ? '' : 'A password is saved. Leave this empty to keep it.',
                'password',
            );
    }

    /** @param array<string, mixed> $post */
    public function save(array $post, bool $needed): void
    {
        $values = [];
        foreach (['mail_from', 'mail_method', 'smtp_host', 'smtp_security', 'smtp_port', 'smtp_user'] as $name) {
            $values[$name] = AdminApp::text($post, "go_$name");
        }
        $smtp = $needed && $values['mail_method'] === 'smtp';
        $from = $values['mail_from'];
        if (!isset(self::METHODS[$values['mail_method']], self::SECURITY[$values['smtp_security']])) {
            throw new UserError('Choose one of the options listed.');
        }
        if ($from === '' ? $needed : filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserError('Enter the email address to send from, such as offers@example.com.');
        }
        if ($values['smtp_host'] === '' ? $smtp : preg_match('/^[a-z0-9.-]+$/i', $values['smtp_host']) !== 1) {
            throw new UserError('Enter the SMTP server\'s name only, such as smtp.example.com.');
        }
        if (!ctype_digit($values['smtp_port']) || (int) $values['smtp_port'] < 1 || (int) $values['smtp_port'] > 65535) {
            throw new UserError('The SMTP port must be a number from 1 to 65535.');
        }
        // Not trimmed: a password can start or end with a space.
        $password = is_string($post['go_smtp_password'] ?? null) ? $post['go_smtp_password'] : '';
        if ($values['smtp_user'] === '') {
            $values['smtp_password'] = '';
        } elseif ($password !== '') {
            $values['smtp_password'] = $password;
        }
        foreach ($values as $name => $value) {
            $this->app->engine->settings->set($name, $value);
        }
    }
}
