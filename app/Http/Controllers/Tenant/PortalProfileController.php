<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\TenantInstalledAddon;
use App\Models\UserSubscription;
use App\Services\AddonActivationService;
use Illuminate\Http\JsonResponse;

/**
 * Central-host profile for /tenant/* portal (main DB only).
 */
class PortalProfileController extends Controller
{
    public function show(): JsonResponse
    {
        $tenant = tenant();
        if ( ! $tenant ) {
            return response()->json( [
                'status'  => 403,
                'message' => 'Tenant context is required.',
            ], 403 );
        }

        $usersubscription = UserSubscription::on( 'mysql' )
            ->where( 'tenant_id', $tenant->id )
            ->latest( 'id' )
            ->with( 'subscription:id,card_heading' )
            ->without( 'user' )
            ->first();

        $addons = TenantInstalledAddon::on( 'mysql' )
            ->with( [ 'addon.features' ] )
            ->where( 'tenant_id', $tenant->id )
            ->where( 'status', 'active' )
            ->latest( 'activated_at' )
            ->get()
            ->flatMap( function ( TenantInstalledAddon $installation ) {
                return $installation->addon?->features ?? collect();
            } )
            ->reduce( function ( $carry, $feature ) {
                $key = strtolower( trim( (string) $feature->key ) );
                if ( $key === '' ) {
                    return $carry;
                }

                $value = (string) $feature->value;

                if ( $key === 'payment' ) {
                    if ( ! AddonActivationService::isFeatureValueEnabled( $value ) ) {
                        return $carry;
                    }

                    $slot = $key . ':' . strtolower( trim( $value ) );
                    $carry->put( $slot, [
                        'key'        => $feature->key,
                        'value'      => $value,
                        'visibility' => $feature->visibility,
                    ] );

                    return $carry;
                }

                $existing = $carry->get( $key );
                if ( $existing ) {
                    $existingValue = (string) $existing['value'];
                    $preferNew     = false;

                    if ( AddonActivationService::isFeatureValueEnabled( $value )
                        && ! AddonActivationService::isFeatureValueEnabled( $existingValue ) ) {
                        $preferNew = true;
                    } elseif ( is_numeric( $value ) && is_numeric( $existingValue )
                        && (float) $value > (float) $existingValue ) {
                        $preferNew = true;
                    } elseif ( strtolower( $value ) === 'yes' && strtolower( $existingValue ) !== 'yes' ) {
                        $preferNew = true;
                    }

                    if ( ! $preferNew ) {
                        return $carry;
                    }
                }

                $carry->put( $key, [
                    'key'        => $feature->key,
                    'value'      => $value,
                    'visibility' => $feature->visibility,
                ] );

                return $carry;
            }, collect() )
            ->values();

        return response()->json( [
            'status' => 200,
            'user'   => [
                'id'         => $tenant->id,
                'name'       => $tenant->owner_name ?: $tenant->company_name ?: 'Owner',
                'email'      => $tenant->email,
                'last_seen'  => now()->toDateTimeString(),
                'role_type'  => 'admin',
                'image'      => '',
                'number'     => $tenant->phone ?? '',
                'status'     => $tenant->status ?? 'active',
                'balance'    => $tenant->balance ?? 0,
            ],
            'usersubscription' => $usersubscription,
            'cms_setting'      => [
                'theme' => data_get( $tenant->data, 'theme', 'one' ),
            ],
            'addons' => $addons,
            'usage'  => [],
        ] );
    }
}
