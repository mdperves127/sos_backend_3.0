<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdminProfileOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    private const OTP_TTL_MINUTES = 5;

    public function __construct(
        protected string $code,
        protected string $purpose,
        protected ?string $userName = null
    ) {
    }

    public function build()
    {
        $isEmailChange = $this->purpose === 'email_change';

        return $this->subject( $isEmailChange ? 'Confirm your email change' : 'Confirm your password change' )
            ->text( 'emails.text.admin_profile_otp', [
                'token'          => $this->code,
                'expiresMinutes' => self::OTP_TTL_MINUTES,
                'label'          => $isEmailChange ? 'Email change OTP' : 'Password change OTP',
            ] );
    }
}
