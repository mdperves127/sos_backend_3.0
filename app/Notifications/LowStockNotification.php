<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LowStockNotification extends Notification
{
    use Queueable;

    protected $product;

    protected $user;

    public function __construct( $product, $user )
    {
        $this->product = $product;
        $this->user    = $user;
    }

    public function via( $notifiable )
    {
        return ['mail'];
    }

    public function toMail( $notifiable )
    {
        return ( new MailMessage )
            ->subject( 'Low stock alert' )
            ->view( [
                'text' => 'emails.text.low_stock',
            ], [
                'product' => $this->product,
                'user'    => $this->user,
            ] );
    }

    public function toArray( $notifiable )
    {
        return [];
    }
}
