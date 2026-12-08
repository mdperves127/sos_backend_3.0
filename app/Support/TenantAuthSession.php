<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\UserSubscription;

class TenantAuthSession
{
    /**
     * Build next-auth-compatible session payload for portal login.
     * Uses the central database only — no tenant DB bootstrap.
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

        $usersubscription = UserSubscription::on( 'mysql' )
            ->where( 'tenant_id', $tenant->id )
            ->latest( 'id' )
            ->with( 'subscription:id,card_heading' )
            ->without( 'user' )
            ->first();

        $token = PortalToken::issue( $tenant );

        return [
            'user' => [
                'id'               => $tenant->id,
                'name'             => $tenant->owner_name ?: $tenant->company_name ?: 'Owner',
                'email'            => $tenant->email,
                'last_seen'        => now()->toDateTimeString(),
                'role_type'        => 'admin',
                'vendor_role_id'   => null,
                'usersubscription' => $usersubscription ? [
                    'id'           => $usersubscription->id,
                    'subscription' => $usersubscription->subscription,
                ] : null,
            ],
            'token'        => $token,
            'tenant_id'    => $tenant->id,
            'tenant_type'  => $type,
            'domain'       => $domain,
            'company_name' => $tenant->company_name,
            'email'        => $tenant->email,
            'owner_name'   => $tenant->owner_name,
        ];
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
