<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueUpdateActivityDiffTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_logs_structured_old_and_new_values(): void
    {
        // IssueFactory attaches departments/issue types after creating; pre-seed one of
        // each so it doesn't fall back to Department::factory(), which doesn't exist.
        Department::create(['name' => 'Engineering', 'is_active' => true]);
        IssueType::create(['name' => 'General Maintenance']);

        $user = User::factory()->create();
        $role = Role::create(['name' => 'Test Role '.uniqid()]);
        $role->givePermission('issues.update');
        $user->roles()->attach($role);

        $issue = Issue::factory()->create([
            'status' => 'open',
            'title' => 'The room did not meet the guest\'s expectation',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/issues/{$issue->id}", [
                'title' => 'Room Did Not Meet Guest Expectations',
            ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Issue::class,
            'subject_id' => $issue->id,
            'action' => 'updated',
        ]);

        $log = $issue->activityLogs()->where('action', 'updated')->first();

        $this->assertSame('title', $log->meta['field']);
        $this->assertSame('Title', $log->meta['field_label']);
        $this->assertSame('The room did not meet the guest\'s expectation', $log->meta['old_value']);
        $this->assertSame('Room Did Not Meet Guest Expectations', $log->meta['new_value']);
    }
}
