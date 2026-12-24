<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiToolsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AiChatController extends Controller
{
    protected AiToolsService $tools;

    public function __construct(AiToolsService $tools)
    {
        $this->tools = $tools;
    }

    public function handle(Request $request, string $name): JsonResponse
    {
        abort_unless($request->user()->hasPermission('ai.chat.view'), 403);

        $requiredPermission = match ($name) {
            'create-issue' => 'issues.create',
            'update-issue' => 'issues.update',
            'close-issue' => 'issues.close',
            default => null,
        };
        if ($requiredPermission) {
            abort_unless($request->user()->hasPermission($requiredPermission), 403);
        }

        $result = match ($name) {
            'summary' => $this->tools->summary(
                $request->input('period', 'last_week'),
                $request->input('start_date'),
                $request->input('end_date'),
                (int) $request->input('limit', 25),
            ),
            'room-search' => $this->tools->roomSearch(
                $request->validate(['room_number' => 'required|string'])['room_number'],
                (int) $request->input('limit', 10),
            ),
            'guest-search' => $this->tools->guestSearch(
                $request->validate(['guest_name' => 'required|string'])['guest_name'],
                (int) $request->input('limit', 10),
            ),
            'search-issues' => $this->tools->searchIssues(
                $request->validate(['query' => 'required|string'])['query'],
                $request->input('exclude'),
                $request->input('period'),
                $request->input('start_date'),
                $request->input('end_date'),
                $request->input('status'),
                (int) $request->input('limit', 50),
                (int) $request->input('offset', 0),
            ),
            'department-stats' => $this->tools->departmentStats(
                $request->input('period'),
            ),
            'urgent-issues' => $this->tools->urgentIssues(
                (int) $request->input('limit', 20),
            ),
            'issue-detail' => $this->tools->issueDetail(
                (int) $request->validate(['id' => 'required|integer'])['id'],
            ),
            'create-issue' => $this->tools->createIssue(
                $request->all(),
                $request->user()->id,
            ),
            'update-issue' => $this->tools->updateIssue(
                (int) $request->validate(['id' => 'required|integer'])['id'],
                $request->except('id'),
                $request->user()->id,
            ),
            'close-issue' => $this->tools->closeIssue(
                (int) $request->validate(['id' => 'required|integer'])['id'],
                $request->input('recovery'),
                $request->filled('recovery_cost') ? (int) $request->input('recovery_cost') : null,
                $request->has('training') ? $request->boolean('training') : null,
            ),
            'add-comment' => $this->tools->addComment(
                (int) $request->validate(['issue_id' => 'required|integer'])['issue_id'],
                $request->validate(['body' => 'required|string'])['body'],
                $request->user()->id,
            ),
            default => throw new NotFoundHttpException("Unknown AI tool [{$name}]."),
        };

        return response()->json($result);
    }
}
