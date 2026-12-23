<?php
declare(strict_types=1);
namespace App;

/* Customer and staff email. MAIL_MODE=log writes to storage/logs/mail.log (staging); MAIL_MODE=mail uses PHP mail()
   (Hostinger), with the sender identity from .env. Personal details never go into application logs except here, in staging only. */
final class Mail
{
    public static function send(string $to, string $subject, string $text, array $extra = []): void
    {
        if (preg_match('/[\r\n]/', $to . $subject) || !filter_var($to, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Bad email address or subject');
        $mode = Env::get('MAIL_MODE', 'log');
        if ($mode === 'off') return;
        $from = Env::get('MAIL_FROM', 'orders@example.invalid');
        if ($mode === 'mail') {
            $ok = mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, ['From' => Storefront::NAME . " <$from>", 'Content-Type' => 'text/plain; charset=UTF-8', 'Reply-To' => Settings::get('support_email')] + $extra);
            if (!$ok) { Alerts::raise('mail_failed', 'The server could not send an email'); throw new \RuntimeException('mail() failed'); }
            return;
        }
        $line = sprintf("[%s] to=%s subject=%s\n%s\n---\n", gmdate('c'), $to, $subject, $text);
        file_put_contents(BASE_ROOT . '/storage/logs/mail.log', $line, FILE_APPEND | LOCK_EX);
    }
}
