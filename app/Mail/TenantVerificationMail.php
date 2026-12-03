<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class TenantVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Matches TenantVerificationService::OTP_TTL_MINUTES */
    private const OTP_TTL_MINUTES = 5;

    public function __construct(
        protected string $code,
        protected ?string $userName = null
    ) {
    }

    public function build()
    {
        return $this->subject( 'Verify your registration' )
            ->text( 'emails.text.tenant_verification', [
                'token'          => $this->code,
                'expiresMinutes' => self::OTP_TTL_MINUTES,
            ] );
    }
}
