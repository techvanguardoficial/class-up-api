<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SchoolInvite;
use App\Traits\EnforcesSchoolAccess;
use App\Traits\PaginatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Convites da escola. Somente admin emite.
 */
class SchoolInviteController extends Controller
{
    use EnforcesSchoolAccess;
    use PaginatesRequests;

    public function index(Request $request): JsonResponse
    {
        $this->requireSchoolAdmin();

        return response()->json(
            SchoolInvite::with('creator:id,name,last_name')
                ->orderByDesc('id')
                ->paginate($this->perPage($request))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireSchoolAdmin();

        $validated = $request->validate([
            'role' => 'required|string|in:admin,user',
            'email' => 'nullable|email|max:255',
            'max_uses' => 'nullable|integer|min:1|max:500',
            'expires_in_days' => 'nullable|integer|min:1|max:365',
        ]);

        $invite = SchoolInvite::create([
            'school_id' => $this->currentSchoolId(),
            'created_by' => $request->user()->id,
            'code' => SchoolInvite::generateCode(),
            'role' => $validated['role'],
            'email' => $validated['email'] ?? null,
            'max_uses' => $validated['max_uses'] ?? 1,
            'expires_at' => isset($validated['expires_in_days'])
                ? now()->addDays($validated['expires_in_days'])
                : now()->addDays(7),
        ]);

        return response()->json($invite, Response::HTTP_CREATED);
    }

    public function destroy(SchoolInvite $invite): JsonResponse
    {
        $this->requireSchoolAdmin();
        $this->requireSameSchool($invite->school_id);

        $invite->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
