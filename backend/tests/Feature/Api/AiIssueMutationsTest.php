<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Issue;
use App\Models\IssueCategory;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiIssueMutationsTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(array $permissions): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Test Role '.uniqid()]);
        foreach ($permissions as $permission) {
            $role->givePermission($permission);
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function seedDeptAndType(): void
    {
        Department::create(['name' => 'Engineering', 'is_active' => true]);
        $category = IssueCategory::factory()->create();
        IssueType::factory()->create(['issue_category_id' => $category->id]);
    }

    private function makeIssue(array $attrs = []): Issue
    {
        return Issue::factory()->create(array_merge(['created_by' => User::factory()->create()->id], $attrs));
    }

    // --- update-issue ---------------------------------------------------

    public function test_update_issue_requires_issues_update_permission(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue(['status' => 'open']);
        $user = $this->actingUser(['ai.chat.view']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/update-issue', ['id' => $issue->id, 'title' => 'New title']);

        $response->assertStatus(403);
    }

    public function test_update_issue_rejects_closed_issue(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue(['status' => 'closed']);
        $user = $this->actingUser(['ai.chat.view', 'issues.update']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/update-issue', ['id' => $issue->id, 'title' => 'New title']);

        $response->assertStatus(409);
    }

    public function test_update_issue_requires_at_least_one_field(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue(['status' => 'open']);
        $user = $this->actingUser(['ai.chat.view', 'issues.update']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/update-issue', ['id' => $issue->id]);

        $response->assertStatus(422);
    }

    public function test_update_issue_applies_partial_changes_and_resolves_names(): void
    {
        $this->seedDeptAndType();
        Department::create(['name' => 'Housekeeping', 'is_active' => true]);
        IssueType::create(['name' => 'Plumbing']);
        $issue = $this->makeIssue(['status' => 'open', 'title' => 'Old title']);
        $user = $this->actingUser(['ai.chat.view', 'issues.update']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/update-issue', [
                'id' => $issue->id,
                'title' => 'Updated title',
                'departments' => ['Housekeeping'],
                'issue_type' => 'Plumbing',
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('updated', true);
        $response->assertJsonPath('issue.title', 'Updated title');
        $response->assertJsonPath('issue.departments', ['Housekeeping']);
        $response->assertJsonPath('issue.issue_types', ['Plumbing']);

        $this->assertDatabaseHas('issues', ['id' => $issue->id, 'title' => 'Updated title']);
    }

    // --- close-issue ------------------------------------------------------

    public function test_close_issue_requires_issues_close_permission(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue(['status' => 'open']);
        $user = $this->actingUser(['ai.chat.view']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/close-issue', ['id' => $issue->id]);

        $response->assertStatus(403);
    }

    public function test_close_issue_rejects_already_closed_issue(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue(['status' => 'closed']);
        $user = $this->actingUser(['ai.chat.view', 'issues.close']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/close-issue', ['id' => $issue->id]);

        $response->assertStatus(409);
    }

    public function test_close_issue_sets_recovery_and_closes(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue(['status' => 'open']);
        $user = $this->actingUser(['ai.chat.view', 'issues.close']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/close-issue', [
                'id' => $issue->id,
                'recovery' => 'Engineering fixed the AC unit.',
                'recovery_cost' => 150000,
                'training' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('closed', true);
        $response->assertJsonPath('issue.status', 'closed');
        $response->assertJsonPath('issue.recovery', 'Engineering fixed the AC unit.');

        $this->assertDatabaseHas('issues', [
            'id' => $issue->id,
            'status' => 'closed',
            'recovery_cost' => 150000,
            'training' => true,
        ]);
    }

    // --- add-comment --------------------------------------------------

    public function test_add_comment_requires_only_ai_chat_view_permission(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue();
        $user = $this->actingUser(['ai.chat.view']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/add-comment', ['issue_id' => $issue->id, 'body' => 'Checked on this, following up with guest.']);

        $response->assertStatus(200);
        $response->assertJsonPath('added', true);
        $response->assertJsonPath('comment.body', 'Checked on this, following up with guest.');
        $response->assertJsonPath('comment.user', $user->name);

        $this->assertDatabaseHas('issue_comments', [
            'issue_id' => $issue->id,
            'user_id' => $user->id,
            'body' => 'Checked on this, following up with guest.',
        ]);
    }

    public function test_add_comment_requires_body(): void
    {
        $this->seedDeptAndType();
        $issue = $this->makeIssue();
        $user = $this->actingUser(['ai.chat.view']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/add-comment', ['issue_id' => $issue->id]);

        $response->assertStatus(422);
    }
}
