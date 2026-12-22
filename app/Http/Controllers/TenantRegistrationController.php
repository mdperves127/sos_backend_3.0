<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\TenantRegistrationRequest;
use App\Services\TenantService;
use App\Services\CustomDomainService;
use App\Support\RegistrationTimer;
use App\Support\TenantAuthSession;
use Illuminate\Http\JsonResponse;

class TenantRegistrationController extends Controller
{
    protected TenantService $tenantService;
    protected CustomDomainService $customDomainService;

    public function __construct(TenantService $tenantService, CustomDomainService $customDomainService)
    {
        $this->tenantService = $tenantService;
        $this->customDomainService = $customDomainService;
    }

    /**
     * Validate tenant registration data without creating a tenant.
     */
    public function validateRegistration( TenantRegistrationRequest $request ): JsonResponse
    {
        $domain   = $request->input( 'domain' );
        $tenantId = preg_replace( '/[^a-zA-Z0-9]/', '', $domain );

        return response()->json( [
            'success' => true,
            'message' => 'Validation passed. You can proceed with registration.',
            'data'    => [
                'company_name' => $request->input( 'company_name' ),
                'domain'       => $domain,
                'tenant_id'    => $tenantId,
                'email'        => $request->input( 'email' ),
                'type'         => $request->input( 'type' ),
            ],
        ] );
    }

    /**
     * Register a new tenant
     *
     * @param TenantRegistrationRequest $request
     * @return JsonResponse
     */
    public function register(TenantRegistrationRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();
            $data['status'] = $data['status'] ?? 'pending';
            $result = $this->tenantService->createTenant( $data );

            $session = TenantAuthSession::issue(
                $result['tenant'],
                (string) ( $data['password'] ?? '' )
            );

            $responseData = [
                'tenant_id'             => $result['tenant_id'],
                'store_id'              => $result['tenant']->store_id,
                'domain'                => $request->domain,
                'type'                  => $request->type ?? 'dropshipper',
                'tenant_type'           => $request->type ?? 'dropshipper',
                'company_name'          => $request->company_name,
                'email'                 => $request->email,
                'phone'                 => $result['tenant']->phone,
                'domain_url'            => $result['domain_url'],
                'welcome_email_sent'    => $result['welcome_email']['sent'] ?? false,
                'welcome_email_error'   => $result['welcome_email']['error'] ?? null,
                'welcome_email_queued'  => $result['welcome_email']['queued'] ?? false,
                'subdomain'             => [
                    'status'  => $result['subdomain']['status'] ?? 0,
                    'message' => $result['subdomain']['message']
                        ?? $result['subdomain']['error']
                        ?? null,
                    'full_domain' => $result['subdomain']['full_domain']
                        ?? $result['domain_url'],
                ],
            ];

            // Attach Sanctum session so storefront can skip wait UX and enter dashboard.
            if ( is_array( $session ) ) {
                $responseData = array_merge( $responseData, $session );
                // Prefer the bare registration domain for frontend redirects.
                $responseData['domain'] = $request->domain;
                $responseData['tenant_type'] = $session['tenant_type'] ?? $responseData['tenant_type'];
            }

            $response = response()->json( [
                'success' => true,
                'message' => 'Tenant registered successfully',
                'data'    => $responseData,
            ], 201 );
            RegistrationTimer::mark( 'response_build_ms' );

            return $response;

        } catch (\Exception $e) {
            RegistrationTimer::mark( 'failed_at_ms' );

            return response()->json([
                'success' => false,
                'message' => 'Failed to register tenant',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function haveTenant( $tenant )
    {
        $resolved = $this->customDomainService->resolveTenantByIdentifier( (string) $tenant );

        if ( ! $resolved ) {
            return response()->json([
                'success' => false,
                'message' => 'No tenant found for this tenant id or custom domain.',
            ], 404);
        }

        return response()->json([
            'success'           => true,
            'message'           => 'Tenant found successfully',
            'matched_by'        => $resolved['matched_by'],
            'tenant_id'         => $resolved['tenant_id'],
            'subdomain'         => $resolved['subdomain'],
            'subdomain_name'    => $resolved['subdomain_name'],
            'has_custom_domain' => $resolved['has_custom_domain'],
            'custom_domain'     => $resolved['custom_domain'],
        ]);
    }
}
