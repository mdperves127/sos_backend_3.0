<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderCallFollowUp;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OrderCallFollowUpService
{
    public const STATUSES = [
        'new'                  => 'New',
        'called'               => 'Called',
        'connected'            => 'Connected',
        'no_answer'            => 'No Answer',
        'busy'                 => 'Busy',
        'switched_off'         => 'Switched Off',
        'wrong_number'         => 'Wrong Number',
        'interested'           => 'Interested',
        'not_interested'       => 'Not Interested',
        'order_confirmed'      => 'Order Confirmed',
        'call_back_requested'  => 'Call Back Requested',
        'follow_up_required'   => 'Follow-up Required',
        'closed'               => 'Closed',
    ];

    public static function ensureTable(): void
    {
        if ( ! Schema::hasTable( 'order_call_follow_ups' ) ) {
            Schema::create( 'order_call_follow_ups', function ( $table ) {
                $table->id();
                $table->unsignedBigInteger( 'order_id' )->index();
                $table->string( 'call_status', 40 )->index();
                $table->text( 'note' )->nullable();
                $table->unsignedBigInteger( 'user_id' )->nullable()->index();
                $table->string( 'user_name' )->nullable();
                $table->string( 'user_role', 30 )->nullable();
                $table->timestamps();
            } );
        }

        if ( Schema::hasTable( 'orders' ) && ! Schema::hasColumn( 'orders', 'call_status' ) ) {
            Schema::table( 'orders', function ( $table ) {
                $table->string( 'call_status', 40 )->nullable()->index();
            } );
        }
    }

    public static function statuses(): array
    {
        $rows = [];
        foreach ( self::STATUSES as $value => $label ) {
            $rows[] = ['value' => $value, 'label' => $label];
        }

        return $rows;
    }

    public static function history( Order $order ): array
    {
        self::ensureTable();

        return OrderCallFollowUp::query()
            ->where( 'order_id', $order->id )
            ->latest( 'id' )
            ->get()
            ->map( fn ( OrderCallFollowUp $row ) => self::payload( $row ) )
            ->values()
            ->all();
    }

    public static function add( Order $order, array $input ): OrderCallFollowUp
    {
        self::ensureTable();

        $status = (string) ( $input['call_status'] ?? '' );
        if ( ! array_key_exists( $status, self::STATUSES ) ) {
            throw ValidationException::withMessages( [
                'call_status' => 'Select a valid call status.',
            ] );
        }

        $note = trim( (string) ( $input['note'] ?? '' ) );
        if ( mb_strlen( $note ) > 1000 ) {
            throw ValidationException::withMessages( [
                'note' => 'Note cannot be longer than 1000 characters.',
            ] );
        }

        $user = Auth::user();

        $followUp = OrderCallFollowUp::query()->create( [
            'order_id'    => $order->id,
            'call_status' => $status,
            'note'        => $note !== '' ? $note : null,
            'user_id'     => $user?->id,
            'user_name'   => $user?->name,
            'user_role'   => $user?->role_type,
        ] );

        $order->call_status = $status;
        $order->save();

        return $followUp;
    }

    public static function payload( OrderCallFollowUp $row ): array
    {
        return [
            'id'          => (int) $row->id,
            'order_id'    => (int) $row->order_id,
            'call_status' => $row->call_status,
            'status_label'=> self::STATUSES[$row->call_status] ?? $row->call_status,
            'note'        => $row->note,
            'user_id'     => $row->user_id ? (int) $row->user_id : null,
            'user_name'   => $row->user_name,
            'user_role'   => $row->user_role,
            'created_at'  => optional( $row->created_at )->toDateTimeString(),
        ];
    }
}
