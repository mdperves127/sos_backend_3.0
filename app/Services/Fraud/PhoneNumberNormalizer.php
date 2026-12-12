<?php

namespace App\Services\Fraud;

class PhoneNumberNormalizer
{
    /**
     * Normalize to local BD mobile format: 01XXXXXXXXX (11 digits).
     */
    public function normalize( string $phone ): ?string
    {
        $digits = preg_replace( '/\D+/', '', $phone ) ?? '';

        if ( str_starts_with( $digits, '880' ) && strlen( $digits ) >= 13 ) {
            $digits = substr( $digits, 3 );
        }

        if ( strlen( $digits ) === 10 && str_starts_with( $digits, '1' ) ) {
            $digits = '0' . $digits;
        }

        if ( ! preg_match( '/^01[3-9]\d{8}$/', $digits ) ) {
            return null;
        }

        return $digits;
    }

    /**
     * Stored phone values that should match one normalized number.
     *
     * @return array<int, string>
     */
    public function lookupCandidates( string $normalized ): array
    {
        $intl = '88' . $normalized;

        return array_values( array_unique( [
            $normalized,
            $intl,
            '+' . $intl,
            '880' . substr( $normalized, 1 ),
        ] ) );
    }
}
