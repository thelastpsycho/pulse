<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Issue;
use App\Models\IssueCategory;
use App\Models\IssueType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueSearchTest extends TestCase
{
    use RefreshDatabase;

    private function makeIssues(): array
    {
        $user = User::factory()->create();

        // Pre-seed a department and issue type so the IssueFactory's
        // afterCreating hook attaches these instead of building new ones.
        Department::create(['name' => 'Engineering', 'is_active' => true]);
        $category = IssueCategory::factory()->create();
        IssueType::factory()->create(['issue_category_id' => $category->id]);

        $target = Issue::factory()->create([
            'title' => 'Toilet was Blocked',
            'description' => 'Guest informed IRD that the toilet was blocked.',
            'name' => 'Abe Katsuya',
            'room_number' => '6317',
            'created_by' => $user->id,
        ]);

        $other = Issue::factory()->create([
            'title' => 'Doctor On Call',
            'description' => 'Medical assistance requested.',
            'name' => 'Suzi Rahimovska',
            'room_number' => '2134',
            'created_by' => $user->id,
        ]);

        return [$target, $other];
    }

    public function test_search_matches_guest_name(): void
    {
        [$target] = $this->makeIssues();

        $response = $this->getJson('/api/all-issues?search=abe');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($target->id, $response->json('data.0.id'));
    }

    public function test_search_matches_room_number(): void
    {
        [$target] = $this->makeIssues();

        $response = $this->getJson('/api/all-issues?search=6317');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($target->id, $response->json('data.0.id'));
    }

    public function test_search_matches_issue_id(): void
    {
        [$target] = $this->makeIssues();

        $response = $this->getJson('/api/all-issues?search=' . $target->id);

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($target->id));
    }

    public function test_search_still_matches_title(): void
    {
        [$target] = $this->makeIssues();

        $response = $this->getJson('/api/all-issues?search=toilet');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($target->id, $response->json('data.0.id'));
    }

    public function test_search_with_no_match_returns_empty(): void
    {
        $this->makeIssues();

        $response = $this->getJson('/api/all-issues?search=zzz-no-such-guest');

        $response->assertOk()->assertJsonCount(0, 'data');
    }
}
