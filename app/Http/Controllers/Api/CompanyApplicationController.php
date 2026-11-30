<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateApplicationStatusRequest;
use App\Http\Resources\ApplicationResource;
use App\Models\Application;
use App\Models\JobPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyApplicationController extends Controller
{
    public function index(Request $request, $jobId): JsonResponse
    {
        $job = JobPosting::findOrFail($jobId);
        Gate::authorize('viewAny', [Application::class, $job]);

        $applications = $job->applications()
            ->with('studentProfile.user')
            ->latest('applied_at')
            ->paginate(10);

        return ApplicationResource::collection($applications)
            ->additional(['success' => true])
            ->response();
    }

    public function show(Request $request, $id): JsonResponse
    {
        $application = Application::with('studentProfile.user', 'jobPosting')->findOrFail($id);
        Gate::authorize('view', $application);

        return response()->json([
            'success' => true,
            'data' => new ApplicationResource($application),
        ]);
    }

    public function updateStatus(UpdateApplicationStatusRequest $request, $id): JsonResponse
    {
        $application = Application::with('jobPosting')->findOrFail($id);
        Gate::authorize('update', $application);

        $newStatus = $request->input('status');
        $allowed = [
            'pending' => ['reviewing', 'accepted', 'rejected'],
            'reviewing' => ['accepted', 'rejected'],
            'accepted' => [],
            'rejected' => [],
        ];

        if (! in_array($newStatus, $allowed[$application->status] ?? [], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid status transition.',
            ], 422);
        }

        $application->update(['status' => $newStatus]);

        return response()->json([
            'success' => true,
            'message' => 'Application status updated successfully.',
            'data' => new ApplicationResource($application->fresh()->load('studentProfile.user')),
        ]);
    }

    public function downloadCv(Request $request, $id): StreamedResponse|JsonResponse
    {
        $application = Application::with('jobPosting')->findOrFail($id);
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
