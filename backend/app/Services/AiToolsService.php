<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Issue;
use App\Models\IssueComment;
use App\Models\IssueType;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AiToolsService
{
    /**
     * Resolve a named period (or explicit start/end dates) into a date range.
     */
    private function resolveRange(?string $period, ?string $startDate, ?string $endDate): array
    {
        if ($startDate && $endDate) {
            return [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()];
        }

        $start = match ($period) {
            'today' => now()->startOfDay(),
            'yesterday' => now()->subDay()->startOfDay(),
            'this_week' => now()->startOfWeek(),
            'last_month' => now()->subMonth(),
            'this_month' => now()->startOfMonth(),
            'last_week', null => now()->subWeek(),
            default => now()->subWeek(),
        };

        return [$start, now()];
    }

    public function summary(?string $period = 'last_week', ?string $startDate = null, ?string $endDate = null, int $limit = 25): array
    {
        [$start, $end] = $this->resolveRange($period, $startDate, $endDate);
        $limit = min($limit, 50);

        $cacheKey = 'ai:summary:'.$start->format('Y-m-d').':'.$end->format('Y-m-d');

        $stats = Cache::remember($cacheKey, 300, function () use ($start, $end) {
            return Issue::whereBetween('created_at', [$start, $end])
                ->selectRaw("
                    COUNT(*) as total_issues,
                    SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open_issues,
                    SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed_issues,
                    SUM(CASE WHEN priority = 'urgent' THEN 1 ELSE 0 END) as urgent_issues,
                    SUM(CASE WHEN priority = 'high' THEN 1 ELSE 0 END) as high_issues,
                    AVG(TIMESTAMPDIFF(HOUR, created_at, COALESCE(closed_at, NOW()))) as avg_resolution_hours
                ")
                ->first();
        });

        $totalIssues = (int) $stats->total_issues;
        $closedIssues = (int) $stats->closed_issues;

        $issues = Issue::whereBetween('created_at', [$start, $end])
            ->with('departments')
            ->latest()
            ->limit($limit)
            ->get();

        return [
            'period' => [
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'type' => $period,
            ],
            'summary' => [
                'total_issues' => $totalIssues,
                'open_issues' => (int) $stats->open_issues,
                'closed_issues' => $closedIssues,
                'urgent_issues' => (int) $stats->urgent_issues,
                'high_issues' => (int) $stats->high_issues,
                'avg_resolution_hours' => round($stats->avg_resolution_hours ?? 0, 1),
                'closure_rate' => $totalIssues > 0 ? round(($closedIssues / $totalIssues) * 100, 1) : 0,
            ],
            'issues_returned' => $issues->count(),
            'issues' => $issues->map(fn (Issue $issue) => $this->compactIssue($issue))->all(),
        ];
    }

    public function roomSearch(string $roomNumber, int $limit = 10): array
    {
        $limit = min($limit, 50);

        $issues = Issue::where('room_number', 'like', "%{$roomNumber}%")
            ->with('departments')
            ->latest()
            ->limit($limit)
            ->get();

        return [
            'room_number' => $roomNumber,
            'total_found' => $issues->count(),
            'issues' => $issues->map(fn (Issue $issue) => $this->compactIssue($issue))->all(),
        ];
    }

    public function guestSearch(string $guestName, int $limit = 10): array
    {
        $limit = min($limit, 50);

        $issues = Issue::where('name', 'like', "%{$guestName}%")
            ->with('departments')
            ->latest()
            ->limit($limit)
            ->get();

        return [
            'guest_name' => $guestName,
            'total_found' => $issues->count(),
            'issues' => $issues->map(fn (Issue $issue) => $this->compactIssue($issue))->all(),
        ];
    }

    public function departmentStats(?string $period = null): array
    {
        [$start, $end] = $period
            ? $this->resolveRange($period, null, null)
            : [null, null];

        $query = Department::withCount(['issues as open_issues' => function ($q) use ($start) {
            $q->where('status', '!=', 'closed');
            if ($start) {
                $q->where('issues.created_at', '>=', $start);
            }
        }])->withCount(['issues as closed_issues' => function ($q) use ($start) {
            $q->where('status', 'closed');
            if ($start) {
                $q->where('issues.created_at', '>=', $start);
            }
        }]);

        $departments = $query->get();

        $departmentStats = $departments->map(function (Department $department) {
            $total = $department->open_issues + $department->closed_issues;

            return [
                'id' => $department->id,
                'name' => $department->name,
                'open_issues' => $department->open_issues,
                'closed_issues' => $department->closed_issues,
                'total_issues' => $total,
                'closure_rate' => $total > 0 ? round(($department->closed_issues / $total) * 100, 1) : 0,
            ];
        })->sortByDesc('total_issues')->values();

        $topDepartment = $departmentStats->first();

        return [
            'period' => $period ? ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'type' => $period] : null,
            'summary' => [
                'total_departments' => $departmentStats->count(),
                'total_issues' => $departmentStats->sum('total_issues'),
                'top_department' => $topDepartment ? [
                    'name' => $topDepartment['name'],
                    'issues' => $topDepartment['total_issues'],
                ] : null,
            ],
            'departments' => $departmentStats->all(),
        ];
    }

    public function urgentIssues(int $limit = 20): array
    {
        $limit = min($limit, 50);

        $issues = Issue::where('priority', 'urgent')
            ->where('status', '!=', 'closed')
            ->with('departments')
            ->latest()
            ->limit($limit)
            ->get();

        return [
            'total_found' => $issues->count(),
            'issues' => $issues->map(fn (Issue $issue) => $this->compactIssue($issue))->all(),
        ];
    }

    public function issueDetail(int $id): array
    {
        $issue = Issue::with(['departments', 'issueTypes', 'assignedTo', 'createdBy', 'closedBy', 'comments.user'])
            ->findOrFail($id);

        return [
            'id' => $issue->id,
            'title' => $issue->title,
            'description' => $issue->description,
            'recovery' => $issue->recovery,
            'recovery_cost' => $issue->recovery_cost,
            'training' => $issue->training,
            'status' => $issue->status,
            'priority' => $issue->priority,
            'source' => $issue->source,
            'location' => $issue->location,
            'room_number' => $issue->room_number,
            'guest_name' => $issue->name,
            'nationality' => $issue->nationality,
            'contact' => $issue->contact,
            'checkin_date' => optional($issue->checkin_date)->toDateString(),
            'checkout_date' => optional($issue->checkout_date)->toDateString(),
            'issue_date' => optional($issue->issue_date)->toDateString(),
            'departments' => $issue->departments->pluck('name')->all(),
            'issue_types' => $issue->issueTypes->pluck('name')->all(),
            'assigned_to' => optional($issue->assignedTo)->name,
            'created_by' => optional($issue->createdBy)->name,
            'created_at' => optional($issue->created_at)->toDateTimeString(),
            'closed_by' => optional($issue->closedBy)->name,
            'closed_at' => optional($issue->closed_at)->toDateTimeString(),
            'comments' => $issue->comments->map(fn (IssueComment $comment) => [
                'user' => optional($comment->user)->name,
                'body' => $comment->body,
                'created_at' => optional($comment->created_at)->toDateTimeString(),
            ])->all(),
        ];
    }

    public function createIssue(array $data, int $createdByUserId): array
    {
        $validated = Validator::make($data, [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'location' => ['required', 'string', 'max:255'],
            'guest_name' => ['required', 'string', 'max:255'],
            'room_number' => ['required', 'string', 'max:100'],
            'priority' => ['required', 'in:low,medium,high,urgent'],
            'source' => ['required', 'string', 'max:100'],
            'nationality' => ['required', 'string', 'max:100'],
            'contact' => ['required', 'string', 'max:100'],
            'checkin_date' => ['required', 'date'],
            'checkout_date' => ['required', 'date', 'after_or_equal:checkin_date'],
            'issue_date' => ['required', 'date'],
            'issue_type' => ['required', 'string'],
            'departments' => ['required', 'array', 'min:1'],
            'departments.*' => ['string'],
        ])->validate();

        $issue = Issue::create([
            'title' => $validated['title'],
            'description' => $validated['description'],
            'location' => $validated['location'],
            'name' => $validated['guest_name'],
            'room_number' => $validated['room_number'],
            'priority' => $validated['priority'],
            'status' => 'open',
            'source' => $validated['source'],
            'nationality' => $validated['nationality'],
            'contact' => $validated['contact'],
            'checkin_date' => $validated['checkin_date'],
            'checkout_date' => $validated['checkout_date'],
            'issue_date' => $validated['issue_date'],
            'created_by' => $createdByUserId,
        ]);

        $unmatchedDepartments = [];
        $departmentIds = [];
        foreach ($validated['departments'] as $name) {
            $department = Department::where('name', 'like', "%{$name}%")->first();
            if ($department) {
                $departmentIds[] = $department->id;
            } else {
                $unmatchedDepartments[] = $name;
            }
        }
        if ($departmentIds) {
            $issue->departments()->sync($departmentIds);
        }

        $unmatchedIssueType = null;
        if (!empty($validated['issue_type'])) {
            $issueType = IssueType::where('name', 'like', "%{$validated['issue_type']}%")->first();
            if ($issueType) {
                $issue->update(['issue_type_id' => $issueType->id]);
                $issue->issueTypes()->sync([$issueType->id]);
            } else {
                $unmatchedIssueType = $validated['issue_type'];
            }
        }

        $issue->load(['departments', 'issueTypes']);

        return [
            'created' => true,
            'issue' => $this->compactIssue($issue),
            'unmatched_departments' => $unmatchedDepartments,
            'unmatched_issue_type' => $unmatchedIssueType,
        ];
    }

    private function compactIssue(Issue $issue): array
    {
        return [
            'id' => $issue->id,
            'title' => $issue->title,
            'description' => Str::limit($issue->description ?? '', 300),
            'recovery' => Str::limit($issue->recovery ?? '', 300),
            'status' => $issue->status,
            'priority' => $issue->priority,
            'location' => $issue->location,
            'room_number' => $issue->room_number,
            'guest_name' => $issue->name,
            'department' => $issue->departments->pluck('name')->implode(', ') ?: null,
            'created_at' => optional($issue->created_at)->toDateTimeString(),
            'closed_at' => optional($issue->closed_at)->toDateTimeString(),
        ];
    }
}
