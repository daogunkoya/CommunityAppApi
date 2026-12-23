<?php

namespace App\Http\Controllers;

use App\Models\Report;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reportable_id' => 'required',
            'reportable_type' => 'required|string|in:discussion,comment,user,game_event,message',
            'reason' => 'required|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ]);

        $map = [
            'discussion' => \App\Models\Discussion::class,
            'comment' => \App\Models\Comment::class,
            'user' => \App\Models\User::class,
            'game_event' => \App\Models\GameEvent::class,
            'message' => \App\Models\Message::class,
        ];

        try {
            $report = \App\Models\Report::create([
                'reporter_id' => $request->user()->id,
                'reportable_id' => $validated['reportable_id'],
                'reportable_type' => $map[$validated['reportable_type']],
                'reason' => $validated['reason'],
                'notes' => $validated['notes'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Report submitted successfully. We will review this shortly.',
                'data' => $report,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit report',
            ], 500);
        }
    }

    /**
     * Display a listing of reports for administrative review.
     */
    public function index(Request $request): JsonResponse
    {
        // Enforce basic admin check (assuming role string exists, or general access for now)
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access. Admins only.',
            ], 403);
        }

        try {
            // users has first_name/last_name and no name column. Keep the paginator
            // payload and expose reporter.name so the admin UI can display it.
            $reports = Report::with(['reporter:id,first_name,last_name,email,profile_picture', 'reportable'])
                ->orderBy('created_at', 'desc')
                ->paginate(20);

            $reports->getCollection()->each(function (Report $report): void {
                $this->addDisplayName($report->reporter);

                if ($report->reportable instanceof \App\Models\User) {
                    $this->addDisplayName($report->reportable);
                }
            });

            return response()->json([
                'success' => true,
                'data' => $reports,
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Report index error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch reports',
            ], 500);
        }
    }

    private function addDisplayName(?\App\Models\User $user): void
    {
        if (! $user) {
            return;
        }

        $user->setAttribute('name', trim(($user->first_name ?? '').' '.($user->last_name ?? '')));
    }

    /**
     * Resolve a report and optionally delete the offensive content.
     */
    public function resolve(Request $request, $id): JsonResponse
    {
        if ($request->user()->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access. Admins only.',
            ], 403);
        }

        $validated = $request->validate([
            'action' => 'required|string|in:dismiss,delete_content',
        ]);

        $report = Report::find($id);
        if (! $report) {
            return response()->json([
                'success' => false,
                'message' => 'Report not found.',
            ], 404);
        }

        try {
            if ($validated['action'] === 'delete_content' && $report->reportable) {
                $report->reportable->delete();
            }

            $report->update([
                'status' => 'resolved',
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Report resolved successfully.',
                'data' => $report->fresh(),
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Report not found.',
            ], 404);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Report resolve error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to resolve report',
            ], 500);
        }
    }
}
