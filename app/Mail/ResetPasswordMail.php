<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable
{
    use Queueable, SerializesModels;

    protected $token;

    protected ?string $userName;

    protected int $expiresMinutes;

    /**
     * @param  string|int  $token
     * @param  string|null  $userName
     * @param  int  $expiresMinutes  Must match existing reset OTP validation window.
     */
    public function __construct( $token, ?string $userName = null, int $expiresMinutes = 5 )
    {
        $this->token          = $token;
        $this->userName       = $userName;
        $this->expiresMinutes = $expiresMinutes;
    }

    public function build()
    {
        return $this->subject( 'Reset your password' )
            ->text( 'emails.text.reset_password', [
                'token'          => $this->token,
                'expiresMinutes' => $this->expiresMinutes,
            ] );
    }
}
