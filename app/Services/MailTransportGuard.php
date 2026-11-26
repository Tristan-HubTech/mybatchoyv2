<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;

class MailTransportGuard
{
    public static function isSafeForOtp(): bool
    {
        return self::unavailableReason() === null;
    }

    /**
     * Non-technical message safe for business roles (Owner/Staff) without exposing server .env internals.
     */
    public static function businessUnavailableReason(): ?string
    {
        if (self::isSafeForOtp()) {
            return null;
        }

        return 'Email verification codes are currently unavailable because outbound email delivery is not configured on this server. Use Authenticator App MFA (works offline) or ask your System Administrator to configure outbound SMTP mail.';
    }

    public static function unavailableReason(): ?string
    {
        $mailer = (string) config('mail.default', 'log');
        $transport = strtolower((string) config("mail.mailers.{$mailer}.transport", $mailer));

        if ($transport === '' || in_array($transport, ['log', 'failover'], true)) {
            if (app()->isProduction()) {
                return "Email verification codes are unavailable because production SMTP mail is not configured (MAIL_MAILER={$mailer}). Use your Authenticator app or configure SMTP mail settings.";
            }

            return "Email verification codes are disabled while MAIL_MAILER={$mailer} (non-delivery driver). Use Authenticator App MFA (works offline) or configure SMTP mail settings in .env.";
        }

        if ($transport === 'array' && !(Mail::getFacadeRoot() instanceof MailFake)) {
            return 'Email verification codes are unavailable while MAIL_MAILER=array. Use Authenticator App MFA or configure SMTP mail settings in .env.';
        }

        if (app()->isProduction() && $transport === 'smtp') {
            $host = strtolower(trim((string) config("mail.mailers.{$mailer}.host", '')));
            if (in_array($host, ['', 'mailpit', 'mailhog', 'localhost', '127.0.0.1'], true)) {
                return 'Email verification codes are unavailable because production SMTP mail is not configured. Use your Authenticator app or configure SMTP mail settings.';
            }
        }

        return null;
    }
}

