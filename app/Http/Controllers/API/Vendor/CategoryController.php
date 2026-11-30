<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CategoryController extends Controller {
    public function index() {
        $categories = Category::latest()->paginate( 10 );
        return response()->json( [
            'status'     => 200,
            'categories' => $categories,
        ] );
    }

    public function active() {
        $categories = Category::where( 'status', 'active' )
            ->latest()
            ->get();
        return response()->json( [
            'status'     => 200,
            'categories' => $categories,
        ] );
    }

    public function store( Request $request ) {
        $validator = Validator::make( $request->all(), [
            'name'  => 'required|unique:categories|max:255',
            'image' => 'nullable',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 400,
                'errors'  => $validator->messages(),
                'message' => 'Please check the required fields.',
            ] );
        } else {
            $category = new Category;
            $image = resolveMediaOrUploadImage( $request, 'image', 'uploads/category' );
            if ( $image ) {
                $category->image = $image;
            }
            $category->name        = $request->input( 'name' );
            $category->slug        = Str::slug( $request->name );
            $category->description = $request->input( 'description' );
            $category->status      = $request->input( 'status' );

            $category->save();
            return response()->json( [
                'status'  => 200,
                'message' => 'Category Added Sucessfully',
            ] );
        }
    }

    public function edit( $id ) {
        $category = Category::find( $id );
        if ( $category ) {
            return response()->json( [
                'status'   => 200,
                'category' => $category,
            ] );
        } else {
            return response()->json( [
                'status'  => 404,
                'message' => 'No Category Id Found',
            ] );
        }
    }
    public function update( Request $request, $id ) {
        $validator = Validator::make( $request->all(), [
            'name'  => 'required|max:191|unique:categories,name,' . $id . ',id',
            'image' => 'nullable',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 400,
                'errors'  => $validator->messages(),
                'message' => 'Please check the required fields.',
            ] );
        } else {
            $category = Category::find( $id );
            if ( $category ) {
                $category->name        = $request->input( 'name' );
                $category->slug        = Str::slug( $request->name );
                $category->description = $request->input( 'description' );
                $category->status      = $request->input( 'status' );

                $image = resolveMediaOrUploadImage( $request, 'image', 'uploads/category' );
                if ( $image ) {
                    if ( $category->image && File::exists( $category->image ) && ! str_contains( (string) $category->image, 'uploads/media/' ) ) {
                        File::delete( $category->image );
                    }
                    $category->image = $image;
                }

                $category->save();
                return response()->json( [
                    'status'  => 200,
                    'message' => 'Category Updated Successfully',
                ] );
            } else {
                return response()->json( [
                    'status'  => 404,
                    'message' => 'No Category ID Found',
                ] );
            }
        }
    }

    public function destroy( $id ) {
        $category = Category::find( $id );
        if ( $category ) {
            $category->delete();
            return response()->json( [
                'status'  => 200,
                'message' => 'Category Deleted Successfully',
            ] );
        } else {
            return response()->json( [
                'status'  => 404,
                'message' => 'No Category ID Found',
            ] );
        }
    }

    function status( Request $request, $id ) {
        $validator = Validator::make( $request->all(), [
            'status' => 'required|in:active,pending',
        ] );

        if ( $validator->fails() ) {
            return response()->json( [
                'status'  => 400,
                'errors'  => $validator->messages(),
                'message' => 'Status is invalid',
            ] );
        }

        $category         = Category::find( $id );
        $category->status = $request->status;
        $category->save();

        return response()->json( [
            'status'  => 200,
            'message' => 'Category updated successfully!',
        ] );

    }

}
