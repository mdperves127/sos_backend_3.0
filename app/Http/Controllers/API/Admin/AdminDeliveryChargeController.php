<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDeliveryCharge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AdminDeliveryChargeController extends Controller {
    public function index() {
        if ( checkpermission( 'setting' ) != 1 ) {
            return $this->permissionmessage();
        }

        return response()->json( [
            'status'         => 200,
            'deliveryCharge' => AdminDeliveryCharge::latest()->select( 'id', 'area', 'charge', 'status' )->get(),
        ] );
    }

    public function store( Request $request ) {
        if ( checkpermission( 'setting' ) != 1 ) {
            return $this->permissionmessage();
        }

        $validator = Validator::make( $request->all(), [
            'area'   => ['required', 'string', 'max:255', Rule::unique( 'mysql.delivery_charges', 'area' )],
            'charge' => ['required', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in( ['active', 'deactive'] )],
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'            => 400,
                'validation_errors' => $validator->messages(),
                'errors'            => $validator->messages(),
            ] );
        }

        AdminDeliveryCharge::create( [
            'user_id'   => Auth::id(),
            'vendor_id' => Auth::id(),
            'area'      => $request->area,
            'charge'    => $request->charge,
            'status'    => $request->status ?: 'active',
        ] );

        return response()->json( [
            'status'  => 200,
            'message' => 'Delivery charge Added Successfully!',
        ] );
    }

    public function edit( $id ) {
        if ( checkpermission( 'setting' ) != 1 ) {
            return $this->permissionmessage();
        }

        $deliveryCharge = AdminDeliveryCharge::select( 'id', 'area', 'charge', 'status' )->find( $id );

        if ( ! $deliveryCharge ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Not found!',
            ] );
        }

        return response()->json( [
            'status'  => 200,
            'message' => $deliveryCharge,
        ] );
    }

    public function update( Request $request, $id ) {
        if ( checkpermission( 'setting' ) != 1 ) {
            return $this->permissionmessage();
        }

        $validator = Validator::make( $request->all(), [
            'area'   => ['required', 'string', 'max:255', Rule::unique( 'mysql.delivery_charges', 'area' )->ignore( $id )],
            'charge' => ['required', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in( ['active', 'deactive'] )],
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'            => 400,
                'validation_errors' => $validator->messages(),
                'errors'            => $validator->messages(),
            ] );
        }

        $deliveryCharge = AdminDeliveryCharge::find( $id );

        if ( ! $deliveryCharge ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Not found!',
            ] );
        }

        $deliveryCharge->area    = $request->area;
        $deliveryCharge->charge  = $request->charge;
        $deliveryCharge->status  = $request->status ?: $deliveryCharge->status;
        $deliveryCharge->user_id = Auth::id();
        $deliveryCharge->save();

        return response()->json( [
            'status'  => 200,
            'message' => 'Delivery charge Updated Successfully!',
        ] );
    }

    public function destroy( $id ) {
        if ( checkpermission( 'setting' ) != 1 ) {
            return $this->permissionmessage();
        }

        $deliveryCharge = AdminDeliveryCharge::find( $id );

        if ( ! $deliveryCharge ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Not found!',
            ] );
        }

        $deliveryCharge->delete();

        return response()->json( [
            'status'  => 200,
            'message' => 'Delivery charge Successfully !',
        ] );
    }

    public function status( $id ) {
        if ( checkpermission( 'setting' ) != 1 ) {
            return $this->permissionmessage();
        }

        $data = AdminDeliveryCharge::find( $id );

        if ( ! $data ) {
            return response()->json( [
                'status'  => 400,
                'message' => 'Not found!',
            ] );
        }

        $data->status = $data->status == 'active' ? 'deactive' : 'active';
        $data->save();

        return response()->json( [
            'status'  => 200,
            'message' => $data->status == 'active'
                ? 'Delivery charge Active Successfully !'
                : 'Delivery charge Deactive Successfully !',
        ] );
    }
}
