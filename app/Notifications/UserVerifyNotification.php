<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserVerifyNotification extends Notification
{
    use Queueable;

    public $user;

    /** Matches AuthController user verification OTP window (addMinutes(5)). */
    private const OTP_TTL_MINUTES = 5;

    public function __construct( $user )
    {
        $this->user = $user;
    }

    public function via( $notifiable )
    {
        return ['mail'];
    }

    public function toMail( $notifiable )
    {
        return ( new MailMessage )
            ->subject( 'Verify your email' )
            ->view( [
                'text' => 'emails.text.user_verification',
            ], [
                'user'           => $this->user,
                'expiresMinutes' => self::OTP_TTL_MINUTES,
            ] );
    }

    public function toArray( $notifiable )
    {
        return [];
    }
}
