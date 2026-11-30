<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApplicationRequest;
use App\Http\Resources\ApplicationResource;
use App\Models\Application;
use App\Models\JobPosting;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApplicationController extends Controller
{
    public function apply(ApplicationRequest $request, $jobId): JsonResponse
    {
        $user = $request->user();
        $job = JobPosting::findOrFail($jobId);

        if ($job->status !== 'published') {
            return response()->json([
                'success' => false,
                'message' => 'Job is not available for applications.',
            ], 403);
        }

        if ($job->deadline && Carbon::now()->gt($job->deadline)) {
            return response()->json([
                'success' => false,
                'message' => 'Application deadline has passed.',
            ], 403);
        }

        $student = $user->studentProfile;

        if (! $student) {
            return response()->json([
                'success' => false,
                'message' => 'Student profile not found.',
            ], 404);
        }

        $application = DB::transaction(function () use ($request, $job, $student): Application|JsonResponse {
            $today = Carbon::today();
            $dailyCount = Application::where('student_id', $student->id)
                ->whereDate('applied_at', $today)
                ->lockForUpdate()
                ->count();

            if ($dailyCount >= 5) {
                return response()->json([
                    'success' => false,
                    'message' => 'Daily application limit (5) reached.',
                ], 429);
            }

            $existing = Application::where('job_posting_id', $job->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return response()->json([
                    'success' => false,
                    'message' => 'You have already applied for this job.',
                ], 422);
            }

            $data = [
                'job_posting_id' => $job->id,
                'student_id' => $student->id,
                'cover_letter' => $request->input('cover_letter'),
                'status' => 'pending',
                'applied_at' => now(),
            ];

            if ($request->hasFile('cv')) {
                $filename = Str::uuid().'.'.$request->file('cv')->extension();
                $path = $request->file('cv')->storeAs('cvs', $filename, 'private');
                $data['cv_path'] = $path;
            } elseif ($student->cv_path) {
                $data['cv_path'] = $student->cv_path;
            }

            return Application::create($data);
        });

        if ($application instanceof JsonResponse) {
            return $application;
        }

        return response()->json([
            'success' => true,
            'message' => 'Application submitted successfully.',
            'data' => new ApplicationResource($application->load('jobPosting.companyProfile')),
        ], 201);
    }

    public function dailyLimit(Request $request): JsonResponse
    {
        $user = $request->user();
        $student = $user->studentProfile;

        if (! $student) {
            return response()->json([
                'success' => false,
                'message' => 'Student profile not found.',
            ], 404);
        }

        $today = Carbon::today();
        $used = Application::where('student_id', $student->id)
            ->whereDate('applied_at', $today)
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'limit' => 5,
                'used' => $used,
                'remaining' => max(0, 5 - $used),
                'date' => $today->toDateString(),
            ],
        ]);
    }
}
