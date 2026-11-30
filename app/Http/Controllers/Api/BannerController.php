<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Traits\PaginatesRequests;
use App\Traits\EnforcesSchoolAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BannerController extends Controller
{
    use PaginatesRequests;

    use EnforcesSchoolAccess;

    public function index(Request $request)
    {
        return response()->json(
            Banner::where('school_id', $this->currentSchoolId())->paginate($this->perPage($request))
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'required|string|max:500',
            'image_url' => 'required|string|url',
            'status' => 'required|string|in:active,inactive',
            'position' => 'required|string|max:100',
            'link' => 'nullable|string|url',
        ]);

        $validated['school_id'] = $request->user()->school_id;
        $banner = Banner::create($validated);
        return response()->json($banner, Response::HTTP_CREATED);
    }

    public function show(Banner $banner)
    {
        $this->requireSameSchool($banner->school_id);

        return response()->json($banner);
    }

    public function update(Request $request, Banner $banner)
    {
        $this->requireSameSchool($banner->school_id);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'description' => 'string|max:500',
            'image_url' => 'string|url',
            'status' => 'string|in:active,inactive',
            'position' => 'string|max:100',
            'link' => 'nullable|string|url',
        ]);

        $banner->update($validated);
        return response()->json($banner);
    }

    public function destroy(Banner $banner)
    {
        $this->requireSameSchool($banner->school_id);

        $banner->delete();
        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
