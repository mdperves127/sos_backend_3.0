<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Stateless portal tokens verified on the central DB only (no tenant DB).
 * Format: base64url(json).signature
 */
class PortalToken
{
    public static function issue( Tenant $tenant, int $ttlDays = 30 ): string
    {
        $payload = [
            'tenant_id' => (string) $tenant->id,
            'exp'       => now()->addDays( $ttlDays )->timestamp,
            'jti'       => (string) Str::uuid(),
        ];

        $body = self::base64UrlEncode( json_encode( $payload, JSON_THROW_ON_ERROR ) );

        return $body . '.' . self::sign( $body );
    }

    public static function verify( string $token ): ?array
    {
        $parts = explode( '.', $token, 2 );
        if ( count( $parts ) !== 2 ) {
            return null;
        }

        [ $body, $signature ] = $parts;
        if ( ! hash_equals( self::sign( $body ), $signature ) ) {
            return null;
        }

        try {
            $payload = json_decode( self::base64UrlDecode( $body ), true, 512, JSON_THROW_ON_ERROR );
        } catch ( \Throwable ) {
            return null;
        }

        if ( ! is_array( $payload ) ) {
            return null;
        }

        $tenantId = $payload['tenant_id'] ?? null;
        $exp      = $payload['exp'] ?? null;

        if ( ! is_string( $tenantId ) || $tenantId === '' || ! is_numeric( $exp ) ) {
            return null;
        }

        if ( (int) $exp < now()->timestamp ) {
            return null;
        }

        return $payload;
    }

    private static function sign( string $body ): string
    {
        return hash_hmac( 'sha256', $body, (string) config( 'app.key' ) );
    }

    private static function base64UrlEncode( string $value ): string
    {
        return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
    }

    private static function base64UrlDecode( string $value ): string
    {
        $remainder = strlen( $value ) % 4;
        if ( $remainder ) {
            $value .= str_repeat( '=', 4 - $remainder );
        }

        return (string) base64_decode( strtr( $value, '-_', '+/' ), true );
    }
}
