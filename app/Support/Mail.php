<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\Repositories\ToolRepositoryInterface;
use App\Jobs\SendLegacyMail;
use App\Logging\SensitiveDataRedactor;
use App\Models\Setting;
use App\Support\Config\SiteConfig;
use Illuminate\Support\Facades\Request;

/**
 * Legacy mail-sending helper extracted from `include/functions.php`.
 *
 * Backs `sent_mail()`. It keeps the three transport modes (`default`,
 * `advanced`, `external`) and no longer calls `stderr()` from inside the
 * mailer; failures are returned as `false` and the caller decides how to
 * report them. Site/SMTP configuration is read directly from `Setting`.
 */
final class Mail
{
    /**
     * Send a legacy mail using the configured transport, reading the
     * site/smtp configuration from legacy globals.
     *
     * Backs the `sent_mail()` helper.
     *
     * @param  string|array<int, string>  $multipleMail
     */
    public static function sentLegacy(
        string $to,
        string $fromName,
        string $fromEmail,
        string $subject,
        string $body,
        string $type,
        bool $showMsg,
        bool $multiple,
        array|string $multipleMail,
        string $hdrEncoding,
    ): bool {
        if (is_array($multipleMail)) {
            $multipleMail = implode(',', $multipleMail);
        }

        return self::sent(
            $to,
            $fromName,
            $fromEmail,
            $subject,
            $body,
            $type,
            $multiple,
            $multipleMail,
            $hdrEncoding,
            [
                'site_name' => (string) SiteConfig::current()->basic->siteName(''),
                'site_email' => (string) SiteConfig::current()->main->siteEmail(''),
                'smtp_type' => (string) SiteConfig::current()->smtp->type('none'),
                'smtp' => (string) SiteConfig::current()->smtp->smtp(''),
                'smtp_host' => (string) SiteConfig::current()->smtp->host(''),
                'smtp_port' => (string) SiteConfig::current()->smtp->port(''),
                'smtp_from' => (string) SiteConfig::current()->smtp->from(''),
            ]
        );
    }

    /**
     * Queue a legacy mail on the 'mail' queue — same envelope as
     * {@see sentLegacy()} but the SMTP round-trip happens in a Horizon
     * worker instead of the request path. Returns whether the job was
     * accepted by the queue, not whether the mail was delivered.
     *
     * @param  string|array<int, string>  $multipleMail
     */
    public static function queueLegacy(
        string $to,
        string $fromName,
        string $fromEmail,
        string $subject,
        string $body,
        string $type,
        bool $showMsg,
        bool $multiple,
        array|string $multipleMail,
        string $hdrEncoding,
    ): bool {
        if (is_array($multipleMail)) {
            $multipleMail = implode(',', $multipleMail);
        }

        try {
            SendLegacyMail::dispatch(
                $to,
                $fromName,
                $fromEmail,
                $subject,
                $body,
                $type,
                $multiple,
                $multipleMail,
                $hdrEncoding,
            );
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Send a legacy mail using the configured transport.
     *
     * Mirrors `sent_mail()`.
     */
    /**
     * @param  array<string, mixed>  $mailConfig
     */
    public static function sent(
        string $to,
        string $fromName,
        string $fromEmail,
        string $subject,
        string $body,
        string $type,
        bool $multiple,
        string $multipleMail,
        string $hdrEncoding,
        array $mailConfig,
    ): bool {
        $logBody = SensitiveDataRedactor::instance()->redactString($body);
        Logger::writeWithContext("to: $to, fromname: $fromName, fromemail: $fromEmail, subject: $subject, body: $logBody. type: $type");

        $siteName = $mailConfig['site_name'] ?? '';
        $siteEmail = $mailConfig['site_email'] ?? '';
        $smtpType = $mailConfig['smtp_type'] ?? 'none';
        $smtp = $mailConfig['smtp'] ?? '';
        $smtpHost = $mailConfig['smtp_host'] ?? '';
        $smtpPort = $mailConfig['smtp_port'] ?? '';
        $smtpFrom = $mailConfig['smtp_from'] ?? '';

        $eol = match (strtoupper(substr(PHP_OS, 0, 3))) {
            'WIN' => "\r\n",
            'MAC' => "\r",
            default => "\n",
        };
        $windows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';

        // Header-interpolated values must not carry CR/LF.
        $to = self::stripHeaderBreaks(Cast::toStr($to));
        $fromName = self::stripHeaderBreaks(Cast::toStr($fromName));
        $fromEmail = self::stripHeaderBreaks(Cast::toStr($fromEmail));
        $siteEmail = self::stripHeaderBreaks(Cast::toStr($siteEmail));
        $smtpFrom = self::stripHeaderBreaks(Cast::toStr($smtpFrom));

        if ($smtpType === 'none' || $smtpType === '') {
            return false;
        }

        if ($smtpType === 'default') {
            return (bool) @mail(
                $to,
                '=?'.$hdrEncoding.'?B?'.base64_encode($subject).'?=',
                $body,
                'From: '.$siteEmail.$eol.'Content-type: text/html; charset='.$hdrEncoding.$eol,
                "-f$siteEmail"
            );
        }

        if ($smtpType === 'advanced') {
            $mid = md5(Network::clientIp().$fromName);
            $name = self::stripHeaderBreaks(Cast::toStr(Request::server('SERVER_NAME', $siteName)));
            $headers = '';
            $headers .= "From: $fromName <$fromEmail>".$eol;
            $headers .= "Reply-To: $fromName <$fromEmail>".$eol;
            $headers .= "Return-Path: $fromName <$fromEmail>".$eol;
            $headers .= "Message-ID: <$mid thesystem@$name>".$eol;
            $headers .= 'X-Mailer: PHP v'.phpversion().$eol;
            $headers .= 'MIME-Version: 1.0'.$eol;
            $headers .= 'Content-type: text/html; charset='.$hdrEncoding.$eol;
            $headers .= 'X-Sender: PHP'.$eol;

            if ($multiple) {
                $bccMultipleMail = '';
                foreach (explode(',', $multipleMail) as $toemail) {
                    $toemail = self::stripHeaderBreaks(trim($toemail));
                    if ($toemail === '') {
                        continue;
                    }
                    $bccMultipleMail = $bccMultipleMail.($bccMultipleMail !== '' ? ',' : '').$toemail;
                }
                $headers .= "Bcc: $bccMultipleMail".$eol;
            }

            if ($smtp === 'yes') {
                ini_set('SMTP', Cast::toStr($smtpHost));
                ini_set('smtp_port', Cast::toStr($smtpPort));
                if ($windows) {
                    ini_set('sendmail_from', $smtpFrom);
                }
            }

            $result = (bool) @mail(
                $to,
                '=?'.$hdrEncoding.'?B?'.base64_encode($subject).'?=',
                $body,
                $headers
            );

            ini_restore('SMTP');
            ini_restore('smtp_port');
            if ($windows) {
                ini_restore('sendmail_from');
            }

            return $result;
        }

        if ($smtpType === 'external') {
            $toolRep = app(ToolRepositoryInterface::class);

            return (bool) $toolRep->sendMail($to, $subject, $body);
        }

        return false;
    }

    private static function stripHeaderBreaks(string $value): string
    {
        return str_replace(["\r", "\n"], '', $value);
    }
}
