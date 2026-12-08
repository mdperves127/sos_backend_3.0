<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Tenant;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use App\Models\UserSubscription;
use App\Models\CmsSetting;
use App\Models\TenantCustomDomain;
use App\Models\TenantInstalledAddon;
use App\Models\Product;
use App\Models\PosSales;
use App\Models\VendorService;
use App\Services\AddonActivationService;
use App\Services\CustomDomainService;
use App\Services\DropshipperAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProfileController extends Controller
{
    public function TenantProfile()
    {
        if ( ! function_exists( 'tenant' ) || ! tenant() ) {
            return response()->json( [
                'status'  => 403,
                'message' => 'Tenant context is required.',
            ], 403 );
        }

        // Tenant-domain: Auth user from tenant DB. Central portal: tenant row on mysql.
        if ( Auth::check() ) {
            $user = User::query()->where( 'id', Auth::id() )->first();
        } else {
            $tenant = tenant();
            $user   = [
                'id'         => $tenant->id,
                'name'       => $tenant->owner_name ?: $tenant->company_name,
                'email'      => $tenant->email,
                'image'      => $tenant->image,
                'phone'      => $tenant->phone,
                'role_type'  => 'admin',
                'company_name' => $tenant->company_name,
                'owner_name'   => $tenant->owner_name,
                'address'      => $tenant->address,
                'type'         => $tenant->type,
                'balance'      => $tenant->balance,
            ];
        }

        $usersubscription = UserSubscription::on( 'mysql' )
            ->where( 'tenant_id', tenant()->id )
            ->with( 'subscription:id,card_heading' )
            ->first();

        $cmsSetting = null;
        if ( config( 'database.default' ) === 'tenant' ) {
            try {
                $cmsSetting = CmsSetting::on( 'tenant' )->first( ['theme'] );
            } catch ( \Throwable $e ) {
                // Theme is optional when tenant CMS is unavailable.
            }
        }

        $usage = $this->tenantSegmentUsage( $usersubscription );

        $addons = TenantInstalledAddon::on( 'mysql' )
            ->with( [ 'addon.features' ] )
            ->where( 'tenant_id', tenant()->id )
            ->where( 'status', 'active' )
            ->latest( 'activated_at' )
            ->get()
            ->flatMap( function ( TenantInstalledAddon $installation ) {
                return $installation->addon?->features ?? collect();
            } )
            ->reduce( function ( $carry, $feature ) use ( $usage ) {
                $key = strtolower( trim( (string) $feature->key ) );
                if ( $key === '' ) {
                    return $carry;
                }

                $value = (string) $feature->value;

                // Payment gateways share key "payment" with different provider values
                // (eps, uddokta) — keep every enabled provider row.
                if ( $key === 'payment' ) {
                    if ( ! AddonActivationService::isFeatureValueEnabled( $value ) ) {
                        return $carry;
                    }

                    $slot = $key . ':' . strtolower( trim( $value ) );
                    $row  = [
                        'key'        => $feature->key,
                        'value'      => $value,
                        'visibility' => $feature->visibility,
                    ];
                    $carry->put( $slot, $row );

                    return $carry;
                }

                $existing = $carry->get( $key );

                // Prefer enabling values; for numeric quotas keep the larger amount.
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

                $row = [
                    'key'        => $feature->key,
                    'value'      => $value,
                    'visibility' => $feature->visibility,
                ];

                if ( isset( $usage[ $key ] ) ) {
                    $row['used']  = $usage[ $key ]['used'];
                    $row['limit'] = $usage[ $key ]['limit'];
                }

                $carry->put( $key, $row );

                return $carry;
            }, collect() )
            ->values();

        return response()->json([
            'status' => 200,
            'user' => $user,
            'usersubscription' => $usersubscription,
            'cms_setting' => $cmsSetting,
            'addons' => $addons,
            'usage' => $usage,
        ]);
    }

    /**
     * Current tenant usage vs package limits for subscription/addon segments.
     *
     * @return array<string, array{used: int, limit: int|null}>
     */
    private function tenantSegmentUsage( ?UserSubscription $subscription ): array
    {
        $ownerId    = vendorId();
        $tenantType = $this->currentTenantType();

        $productQtyUsed       = 0;
        $productRequestUsed   = 0;
        $productApproveUsed   = 0;
        $affiliateRequestUsed = 0;
        $posSaleQtyUsed       = 0;

        try {
            $productQtyUsed = Product::on( 'tenant' )->count();
        } catch ( \Throwable $e ) {
            Log::warning( 'tenant_usage.product_qty_failed', [
                'tenant_id' => tenant()?->id,
                'message'   => $e->getMessage(),
            ] );
        }

        // Dropshipper: listings live in this tenant DB (user_id/vendor_id often 0).
        if ( $tenantType === 'dropshipper' ) {
            try {
                // Keep assigned products synced before reading usage.
                DropshipperAccessService::ensureAssignedListings( (string) tenant()->id );

                $productRequestUsed = (int) DB::connection( 'tenant' )->table( 'product_details' )->count();
                $productApproveUsed = (int) DB::connection( 'tenant' )->table( 'product_details' )
                    ->where( 'status', DropshipperAccessService::DETAIL_ACTIVE )
                    ->count();
            } catch ( \Throwable $e ) {
                Log::warning( 'tenant_usage.dropshipper_listings_failed', [
                    'tenant_id' => tenant()?->id,
                    'message'   => $e->getMessage(),
                ] );
            }
        }

        // Merchant: affiliate slots = dropshipper listings and/or active assignment coverage.
        if ( $tenantType === 'merchant' ) {
            try {
                $affiliateRequestUsed = DropshipperAccessService::countMerchantAffiliateUsage( tenant()->id );
            } catch ( \Throwable $e ) {
                Log::warning( 'tenant_usage.merchant_affiliate_failed', [
                    'tenant_id' => tenant()?->id,
                    'message'   => $e->getMessage(),
                ] );
            }
        }

        try {
            if ( Schema::connection( 'tenant' )->hasTable( 'pos_sales' ) ) {
                $posSaleQtyUsed = PosSales::on( 'tenant' )
                    ->when( $ownerId, fn ( $q ) => $q->where( 'vendor_id', $ownerId ) )
                    ->count();
            }
        } catch ( \Throwable $e ) {
            Log::warning( 'tenant_usage.pos_sales_failed', [
                'tenant_id' => tenant()?->id,
                'message'   => $e->getMessage(),
            ] );
        }

        $serviceCreateUsed = VendorService::on( 'mysql' )
            ->where( 'tenant_id', tenant()->id )
            ->count();

        $addonBonus = $this->addonFeatureBonuses( (string) tenant()->id );

        $limit = function ( string $field ) use ( $subscription, $addonBonus ): ?int {
            if ( ! $subscription ) {
                return $addonBonus[ $field ] ?? null;
            }

            $base = $subscription->{$field} ?? null;
            $base = $base === null ? null : (int) $base;
            $bonus = (int) ( $addonBonus[ $field ] ?? 0 );

            if ( $base === null && $bonus === 0 ) {
                return null;
            }

            return ( $base ?? 0 ) + $bonus;
        };

        return [
            'website_visits'    => [
                'used'  => (int) ( $subscription?->already_visits ?? 0 ),
                'limit' => $limit( 'website_visits' ),
            ],
            'product_request'   => [
                'used'  => $productRequestUsed,
                'limit' => $limit( 'product_request' ),
            ],
            'product_approve'   => [
                'used'  => $productApproveUsed,
                'limit' => $limit( 'product_approve' ),
            ],
            'product_qty'       => [
                'used'  => $productQtyUsed,
                'limit' => $limit( 'product_qty' ),
            ],
            'service_create'    => [
                'used'  => $serviceCreateUsed,
                'limit' => $limit( 'service_create' ),
            ],
            'pos_sale_qty'      => [
                'used'  => $posSaleQtyUsed,
                'limit' => $limit( 'pos_sale_qty' ),
            ],
            'affiliate_request' => [
                'used'  => $affiliateRequestUsed,
                'limit' => $limit( 'affiliate_request' ),
            ],
        ];
    }

    private function currentTenantType(): ?string {
        if ( ! function_exists( 'tenant' ) || ! tenant() ) {
            return null;
        }

        // Prefer Stancl helper / raw column — VirtualColumn can shadow `type` via data JSON.
        return tenant( 'type' )
            ?? ( tenant()->getAttributes()['type'] ?? null )
            ?? tenant()->type;
    }

    /**
     * Sum numeric feature values from active addons for known segment keys.
     *
     * @return array<string, int>
     */
    private function addonFeatureBonuses( string $tenantId ): array
    {
        $keys = [
            'website_visits',
            'product_request',
            'product_approve',
            'product_qty',
            'service_create',
            'pos_sale_qty',
            'affiliate_request',
        ];

        $bonuses = array_fill_keys( $keys, 0 );

        $installations = TenantInstalledAddon::on( 'mysql' )
            ->with( [ 'addon.features' ] )
            ->where( 'tenant_id', $tenantId )
            ->where( 'status', 'active' )
            ->get();

        foreach ( $installations as $installation ) {
            foreach ( $installation->addon?->features ?? [] as $feature ) {
                $key = strtolower( trim( (string) $feature->key ) );
                if ( ! array_key_exists( $key, $bonuses ) ) {
                    continue;
                }
                if ( is_numeric( $feature->value ) ) {
                    $bonuses[ $key ] += max( 0, (int) $feature->value );
                }
            }
        }

        return $bonuses;
    }

    public function TenantUpdateProfile(Request $request)
    {
        if ( ! function_exists( 'tenant' ) || ! tenant() ) {
            return response()->json( [
                'status'  => 403,
                'message' => 'Tenant context is required.',
            ], 403 );
        }

        // Central portal: update tenants row on mysql (no tenant Auth user).
        if ( ! Auth::check() ) {
            return $this->updateCentralTenantProfile( $request );
        }

        $validator =  Validator::make($request->all(), [
            'name' => 'required',
            'old_password' => 'nullable',
            'new_password' => 'nullable',
        ]);

        if ($request->has('old_password') && $request->input('old_password') !== null) {
            $validator->addRules([
                'new_password' => 'required|min:8|max:32',
            ]);
        }

        if ($validator->fails()) {
            return response()->json([
                'status' => 400,
                'message' => $validator->messages()
            ]);
        }


        $data = User::find(Auth::user()->id);
        $data->name = $request->name;

        if($request->has('new_password') && $request->has('old_password')) {
            if($request->new_password == $request->old_password) {
                return response()->json([
                    'status' => 400,
                    'message' => 'New Password and Old Password cannot be the same!'
                ]);
            }
        }

        if ($request->has('old_password')) {
            if (!Hash::check($request->old_password, $data->password)) {
                return response()->json([
                    'status' => 400,
                    'message' => 'Old Password Not Match!'
                ]);
            } else {
                $data->password = bcrypt($request->new_password);
            }
        }


        if ($request->hasFile('image')) {
            if (File::exists($data->image)) {
                File::delete($data->image);
            }
            $image =  fileUpload($request->image, 'uploads/vendor');
            $data->image = $image;
        }

        $data->save();
        return response()->json([
            'status' => 200,
            'message' => 'Profile updated Sucessfully!',
            'user' => $data,
            'tenant_type' => Tenant::on('mysql')->where('id', tenant()->id)->first()->type,
        ]);
    }

    /**
     * Update central tenants.* (+ data.password) for portal sessions without tenant Auth.
     */
    private function updateCentralTenantProfile( Request $request )
    {
        $validator = Validator::make( $request->all(), [
            'name'         => 'required|string|max:255',
            'old_password' => 'nullable|string',
            'new_password' => 'nullable|string',
            'image'        => 'nullable|image|max:5120',
        ] );

        if ( $request->filled( 'old_password' ) ) {
            $validator->addRules( [
                'new_password' => 'required|min:8|max:32',
            ] );
        }

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 400,
                'message' => $validator->messages(),
            ] );
        }

        $tenant = Tenant::on( 'mysql' )->find( tenant()->id );
        if ( ! $tenant ) {
            return response()->json( [
                'status'  => 404,
                'message' => 'Tenant not found.',
            ], 404 );
        }

        if ( $request->filled( 'old_password' ) ) {
            if ( $request->input( 'new_password' ) === $request->input( 'old_password' ) ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'New Password and Old Password cannot be the same!',
                ] );
            }

            $storedHash = data_get( $tenant->data, 'password' ) ?: $tenant->password;
            if ( ! is_string( $storedHash ) || $storedHash === '' || ! Hash::check( $request->input( 'old_password' ), $storedHash ) ) {
                return response()->json( [
                    'status'  => 400,
                    'message' => 'Old Password Not Match!',
                ] );
            }

            $tenant->password = Hash::make( $request->input( 'new_password' ) );
        }

        $tenant->owner_name = $request->input( 'name' );

        if ( $request->hasFile( 'image' ) ) {
            if ( $tenant->image && File::exists( public_path( $tenant->image ) ) ) {
                File::delete( public_path( $tenant->image ) );
            }
            $tenant->image = fileUpload( $request->file( 'image' ), 'uploads/vendor' );
        }

        $tenant->save();

        return response()->json( [
            'status'      => 200,
            'message'     => 'Profile updated Sucessfully!',
            'user'        => [
                'id'           => $tenant->id,
                'name'         => $tenant->owner_name ?: $tenant->company_name,
                'email'        => $tenant->email,
                'image'        => $tenant->image,
                'phone'        => $tenant->phone,
                'role_type'    => 'admin',
                'company_name' => $tenant->company_name,
                'owner_name'   => $tenant->owner_name,
                'address'      => $tenant->address,
                'type'         => $tenant->type,
                'balance'      => $tenant->balance,
            ],
            'tenant_type' => $tenant->type,
        ] );
    }

    public function shopInfo()
    {
        $tenant = Tenant::on('mysql')->where('id', tenant()->id)->first();
        $domainRecord = TenantCustomDomain::on('mysql')->where('tenant_id', tenant()->id)->first();
        $targetIp = app(CustomDomainService::class)->targetIp();
        $package = UserSubscription::on('mysql')
            ->where('tenant_id', tenant()->id)
            ->latest('id')
            ->first();

        return response()->json([
            'status' => 200,
            'shop_info' => $tenant,
            'has_custom_domain' => AddonActivationService::tenantHasFlagAccess(
                (string) tenant()->id,
                'has_custom_domain',
                $package?->has_custom_domain ?? 'no',
            ) ? 'yes' : 'no',
            'custom_domain_connection' => $domainRecord ? [
                'domain' => $domainRecord->domain,
                'status' => $domainRecord->status,
                'verification' => $domainRecord->verification,
                'ssl' => $domainRecord->ssl,
                'target_ip' => $domainRecord->target_ip,
                'verified_at' => $domainRecord->verified_at,
                'activated_at' => $domainRecord->activated_at,
                'last_dns_check' => $domainRecord->last_dns_check,
            ] : null,
            'dns_instructions' => [
                'type' => 'A',
                'host' => '@',
                'value' => $targetIp,
            ],
        ]);
    }

    public function shopInfoUpdate(Request $request)
    {

        $tenant = Tenant::on('mysql')->where('id', tenant()->id)->first();


        $validator = Validator::make($request->all(), [
            'company_name' => 'required',
            'owner_name' => 'required',
            'phone' => 'required|unique:mysql.tenants,phone,' . $tenant->id,
            'address' => 'required',
            'image' => 'nullable|image|max:5120',
            'custom_domain' => 'nullable|string|max:255|unique:mysql.tenants,custom_domain,' . $tenant->id,
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 400,
                'validation_errors' => $validator->messages(),
            ]);
        }


        $updateData = [
            'company_name' => $request->company_name,
            'owner_name'   => $request->owner_name,
            'phone'        => $request->phone,
            'address'      => $request->address,
        ];

        if ( $request->hasFile( 'image' ) ) {
            if ( $tenant->image && File::exists( public_path( $tenant->image ) ) ) {
                File::delete( public_path( $tenant->image ) );
            }
            $updateData['image'] = fileUpload( $request->file( 'image' ), 'uploads/shop' );
        }

        if ( $request->filled( 'custom_domain' ) ) {
            $package = UserSubscription::on('mysql')
                ->where('tenant_id', tenant()->id)
                ->latest('id')
                ->first();

            if ( ! AddonActivationService::tenantHasFlagAccess(
                (string) tenant()->id,
                'has_custom_domain',
                $package?->has_custom_domain ?? 'no',
            ) ) {
                return response()->json( [
                    'status'  => 403,
                    'message' => 'Your package does not include custom domain.',
                ], 403 );
            }

            $updateData['custom_domain'] = $request->custom_domain;
        }

        Tenant::on('mysql')->where('id', tenant()->id)->update( $updateData );

        return response()->json([
            "status" => 200,
            "message" => 'Sucessfully update',
            'shop_info' => Tenant::on( 'mysql' )->where( 'id', tenant()->id )->first(),
        ]);
    }
}
