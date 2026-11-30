<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationResource;
use App\Models\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudentApplicationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $student = $user->studentProfile;

        if (! $student) {
            return response()->json([
                'success' => false,
                'message' => 'Student profile not found.',
            ], 404);
        }

        $applications = $student->applications()
            ->with('jobPosting.companyProfile')
            ->latest('applied_at')
            ->paginate(10);

        return ApplicationResource::collection($applications)
            ->additional(['success' => true])
            ->response();
    }

    public function show(Request $request, $id): JsonResponse
    {
        $application = Application::with('jobPosting.companyProfile')->findOrFail($id);
        Gate::authorize('view', $application);

        return response()->json([
            'success' => true,
            'data' => new ApplicationResource($application),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $application = Application::findOrFail($id);
        Gate::authorize('delete', $application);

        if ($application->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Only pending applications can be cancelled.',
            ], 403);
        }

        $application->delete();

        return response()->json([
            'success' => true,
            'message' => 'Application cancelled successfully.',
        ]);
    }

    public function downloadCv(Request $request, $id): StreamedResponse|JsonResponse
    {
        $application = Application::findOrFail($id);
        Gate::authorize('view', $application);

        if (! $application->cv_path || ! Storage::disk('private')->exists($application->cv_path)) {
            return response()->json([
                'success' => false,
                'message' => 'CV not found.',
            ], 404);
        }

        return Storage::disk('private')->download($application->cv_path);
    }
}
