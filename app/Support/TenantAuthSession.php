<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Support\Facades\Hash;

class TenantAuthSession
{
    /**
     * Build next-auth-compatible session payload for a tenant admin user.
     *
     * @return array{user: array, token: string, tenant_id: string, tenant_type: string, domain: string|null, company_name: string|null, email: string|null}|null
     */
    public static function issue( Tenant $tenant, ?string $plainPassword = null ): ?array
    {
        $type = self::resolveTenantType( $tenant );
        if ( ! is_string( $type ) || $type === '' ) {
            return null;
        }

        $domain = $tenant->domains()->value( 'domain' );
        $payload = null;

        $tenant->run( function () use ( $tenant, $type, $domain, $plainPassword, &$payload ) {
            $user = User::on( 'tenant' )
                ->where( 'email', $tenant->email )
                ->orderBy( 'id' )
                ->first();

            if ( ! $user && is_string( $plainPassword ) && $plainPassword !== '' ) {
                // Safety net if CreateTenantUser did not run for some reason.
                $user = User::on( 'tenant' )->create( [
                    'name'      => $tenant->owner_name ?: $tenant->company_name ?: 'Owner',
                    'email'     => $tenant->email,
                    'password'  => Hash::make( $plainPassword ),
                    'last_seen' => now(),
                    'role_type' => 'admin',
                ] );
            }

            if ( ! $user ) {
                return;
            }

            $user->update( ['last_seen' => now()] );

            $usersubscription = UserSubscription::on( 'mysql' )
                ->where( 'tenant_id', $tenant->id )
                ->latest( 'id' )
                ->with( 'subscription:id,card_heading' )
                ->without( 'user' )
                ->first();

            $token = $user->createToken( 'tenant-auth-token' )->plainTextToken;

            $payload = [
                'user' => [
                    'id'               => $user->id,
                    'name'             => $user->name,
                    'email'            => $user->email,
                    'last_seen'        => $user->last_seen,
                    'role_type'        => $user->role_type,
                    'vendor_role_id'   => $user->vendor_role_id,
                    'usersubscription' => $usersubscription ? [
                        'id'           => $usersubscription->id,
                        'subscription' => $usersubscription->subscription,
                    ] : null,
                ],
                'token'         => $token,
                'tenant_id'     => $tenant->id,
                'tenant_type'   => $type,
                'domain'        => $domain,
                'company_name'  => $tenant->company_name,
                'email'         => $tenant->email,
                'owner_name'    => $tenant->owner_name,
            ];
        } );

        return $payload;
    }

    public static function resolveTenantType( Tenant $tenant ): ?string
    {
        $type = $tenant->type;
        if ( is_string( $type ) && $type !== '' ) {
            return $type;
        }

        $dataType = data_get( $tenant->data, 'type' );

        return is_string( $dataType ) && $dataType !== '' ? $dataType : null;
    }

    public static function resolveStoredPasswordHash( Tenant $tenant ): ?string
    {
        $fromData = data_get( $tenant->data, 'password' );
        if ( is_string( $fromData ) && $fromData !== '' ) {
            return $fromData;
        }

        $fromAttribute = $tenant->password;
        if ( is_string( $fromAttribute ) && $fromAttribute !== '' ) {
            return $fromAttribute;
        }

        return null;
    }
}
