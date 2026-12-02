<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiCreateIssueTest extends TestCase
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

    private function fullPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'AC not cooling',
            'description' => 'Guest reports the room AC is not cooling.',
            'location' => 'Room',
            'guest_name' => 'John Doe',
            'room_number' => '101',
            'priority' => 'high',
            'source' => 'phone',
            'nationality' => 'Australian',
            'contact' => '+61 400 000 000',
            'checkin_date' => '2026-12-01',
            'checkout_date' => '2026-12-05',
            'issue_date' => '2026-12-02',
            'issue_type' => 'Air Conditioning',
            'departments' => ['Engineering'],
        ], $overrides);
    }

    public function test_create_issue_requires_ai_chat_view_permission(): void
    {
        $user = $this->actingUser(['issues.create']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/create-issue', $this->fullPayload());

        $response->assertStatus(403);
    }

    public function test_create_issue_requires_issues_create_permission(): void
    {
        $user = $this->actingUser(['ai.chat.view']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/create-issue', $this->fullPayload());

        $response->assertStatus(403);
    }

    public function test_create_issue_rejects_incomplete_payload(): void
    {
        $user = $this->actingUser(['ai.chat.view', 'issues.create']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/create-issue', $this->fullPayload(['description' => null]));

        $response->assertStatus(422);
    }

    public function test_create_issue_succeeds_with_full_payload_and_resolves_names(): void
    {
        Department::create(['name' => 'Engineering', 'is_active' => true]);
        IssueType::create(['name' => 'Air Conditioning']);
        $user = $this->actingUser(['ai.chat.view', 'issues.create']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/create-issue', $this->fullPayload());

        $response->assertStatus(200);
        $response->assertJsonPath('created', true);
        $response->assertJsonPath('issue.title', 'AC not cooling');
        $response->assertJsonPath('issue.department', 'Engineering');
        $response->assertJsonPath('unmatched_departments', []);
        $response->assertJsonPath('unmatched_issue_type', null);

        $this->assertDatabaseHas('issues', [
            'title' => 'AC not cooling',
            'created_by' => $user->id,
            'status' => 'open',
        ]);
    }

    public function test_create_issue_reports_unmatched_department_and_issue_type(): void
    {
        $user = $this->actingUser(['ai.chat.view', 'issues.create']);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/ai/tools/create-issue', $this->fullPayload([
                'departments' => ['Nonexistent Dept'],
                'issue_type' => 'Nonexistent Type',
            ]));

        $response->assertStatus(200);
        $response->assertJsonPath('unmatched_departments', ['Nonexistent Dept']);
        $response->assertJsonPath('unmatched_issue_type', 'Nonexistent Type');
    }
}
