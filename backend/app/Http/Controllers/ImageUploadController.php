<?php

namespace App\Http\Controllers;

use App\Support\Uploads\ImageUpload;
use App\Support\Uploads\ImageUploads;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Any uploaded image, for the platform admin comparing repeated pictures. */
class ImageUploadController extends Controller
{
    public function __invoke(Request $request, ImageUpload $upload, ImageUploads $images): StreamedResponse
    {
        abort_unless($request->user()->is_platform_admin, 403);

        return $images->response($upload->disk, $upload->path, cache: false);
    }
}
