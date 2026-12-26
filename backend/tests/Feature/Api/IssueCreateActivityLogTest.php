<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueCreateActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_logs_a_created_activity_entry(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Test Role '.uniqid()]);
        $role->givePermission('issues.create');
        $user->roles()->attach($role);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/issues', [
                'title' => 'Leaking faucet',
                'description' => 'Guest reports a leaking bathroom faucet.',
                'priority' => 'medium',
            ]);

        $response->assertStatus(201);

        $issueId = $response->json('data.id');

        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => \App\Models\Issue::class,
            'subject_id' => $issueId,
            'action' => 'created',
            'actor_user_id' => $user->id,
        ]);

        $response->assertJsonPath('data.activityLogs.0.action', 'created');
        $response->assertJsonPath('data.activityLogs.0.actor.id', $user->id);
    }
}
