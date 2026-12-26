<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueBulkActivityLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // IssueFactory attaches departments/issue types after creating; pre-seed one of
        // each so it doesn't fall back to Department::factory(), which doesn't exist.
        Department::create(['name' => 'Engineering', 'is_active' => true]);
        IssueType::create(['name' => 'General Maintenance']);
    }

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

    public function test_bulk_create_logs_a_created_activity_entry_per_issue(): void
    {
        $user = $this->actingUser(['issues.create']);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/issues/bulk/create', [
            'issues' => [
                ['title' => 'Bulk issue one', 'priority' => 'medium'],
                ['title' => 'Bulk issue two', 'priority' => 'high'],
            ],
        ]);

        $response->assertStatus(201);
        $issueIds = Issue::where('title', 'like', 'Bulk issue%')->pluck('id');

        $this->assertCount(2, $issueIds);
        foreach ($issueIds as $issueId) {
            $this->assertDatabaseHas('activity_logs', [
                'subject_type' => Issue::class,
                'subject_id' => $issueId,
                'action' => 'created',
                'actor_user_id' => $user->id,
            ]);
        }
    }

    public function test_bulk_update_logs_an_updated_activity_entry(): void
    {
        $user = $this->actingUser(['issues.update']);
        $issue = Issue::factory()->create(['status' => 'open', 'priority' => 'low']);

        $response = $this->actingAs($user, 'sanctum')->putJson('/api/issues/bulk/update', [
            'issue_ids' => [$issue->id],
            'updates' => ['priority' => 'urgent'],
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Issue::class,
            'subject_id' => $issue->id,
            'action' => 'updated',
            'actor_user_id' => $user->id,
        ]);
    }

    public function test_bulk_close_logs_a_closed_activity_entry(): void
    {
        $user = $this->actingUser(['issues.update']);
        $issue = Issue::factory()->create(['status' => 'open']);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/issues/bulk/close', [
            'issue_ids' => [$issue->id],
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Issue::class,
            'subject_id' => $issue->id,
            'action' => 'closed',
            'actor_user_id' => $user->id,
        ]);
    }

    public function test_bulk_delete_logs_a_deleted_activity_entry(): void
    {
        $user = $this->actingUser(['issues.delete']);
        $issue = Issue::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->deleteJson('/api/issues/bulk/delete', [
            'issue_ids' => [$issue->id],
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Issue::class,
            'subject_id' => $issue->id,
            'action' => 'deleted',
            'actor_user_id' => $user->id,
        ]);
    }
}
