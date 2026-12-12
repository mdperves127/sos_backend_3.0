<?php

namespace App\Services\Fraud;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class LocalFraudCheckEngine
{
    public function __construct(
        private PhoneNumberNormalizer $normalizer,
        private FraudHistoryRepository $history,
        private FraudScoringEngine $scoring,
        private FraudResponseFormatter $formatter,
    ) {
    }

    /**
     * @return array{phone:string,total_orders:int,delivered:int,cancelled:int,success_rate:float|null,risk:string}
     */
    public function check( string $normalizedPhone ): array
    {
        if ( ! function_exists( 'tenant' ) || ! tenant() ) {
            throw new RuntimeException( 'Tenant context is required.' );
        }

        $cacheKey = $this->cacheKey( (string) tenant( 'id' ), $normalizedPhone );
        $ttl      = max( 30, (int) config( 'fraud.cache_ttl', 300 ) );

        // Stancl TenantCacheManager wraps Cache::* in tags(). File/database stores
        // cannot tag and throw BadMethodCallException, which the controller maps to 500.
        return $this->store()->remember( $cacheKey, $ttl, function () use ( $normalizedPhone ) {
            $history = $this->history->summarize( $normalizedPhone );
            $scored  = $this->scoring->score( $history );

            return $this->formatter->format( $normalizedPhone, $history, $scored );
        } );
    }

    public function forget( string $tenantId, string $phone ): void
    {
        $normalized = $this->normalizer->normalize( $phone );
        if ( $normalized === null || $tenantId === '' ) {
            return;
        }

        $this->store()->forget( $this->cacheKey( $tenantId, $normalized ) );
    }

    public function cacheKey( string $tenantId, string $normalizedPhone ): string
    {
        return 'fraud:local:' . $tenantId . ':' . $normalizedPhone;
    }

    /**
     * Named store bypasses tenant cache tags. Keys already include tenant id.
     */
    private function store()
    {
        return Cache::store( config( 'cache.default', 'file' ) );
    }
}
