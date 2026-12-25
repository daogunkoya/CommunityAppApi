<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Discussion;
use App\Models\GameEvent;
use App\Models\Message;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_table_has_first_and_last_name_without_a_name_column(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'name'));
        $this->assertTrue(Schema::hasColumn('users', 'first_name'));
        $this->assertTrue(Schema::hasColumn('users', 'last_name'));
    }

    public function test_admin_can_list_reports_with_reporter_name_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $reporter = User::factory()->create([
            'first_name' => 'Rita',
            'last_name' => 'Reporter',
            'email' => 'rita.reporter@example.com',
        ]);
        $author = User::factory()->create();
        $discussion = Discussion::factory()->create([
            'user_id' => $author->id,
            'title' => 'Flagged thread',
            'body' => 'Needs review',
        ]);
        $report = Report::create([
            'reporter_id' => $reporter->id,
            'reportable_id' => $discussion->id,
            'reportable_type' => Discussion::class,
            'reason' => 'spam',
            'notes' => 'Looks automated',
        ]);

        $response = $this->actingAs($admin, 'api')->getJson('/api/reports');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.id', $report->id)
            ->assertJsonPath('data.data.0.reason', 'spam')
            ->assertJsonPath('data.data.0.reporter.id', $reporter->id)
            ->assertJsonPath('data.data.0.reporter.first_name', 'Rita')
            ->assertJsonPath('data.data.0.reporter.last_name', 'Reporter')
            ->assertJsonPath('data.data.0.reporter.email', 'rita.reporter@example.com')
            ->assertJsonPath('data.data.0.reporter.name', 'Rita Reporter')
            ->assertJsonPath('data.data.0.reportable.id', $discussion->id);

        $this->assertIsArray($response->json('data.data'));
        $this->assertArrayHasKey('current_page', $response->json('data'));
        $this->assertArrayHasKey('total', $response->json('data'));
    }

    public function test_non_admin_cannot_list_reports(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $this->actingAs($user, 'api')
            ->getJson('/api/reports')
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_store_and_resolve_report_endpoints_succeed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $reporter = User::factory()->create([
            'first_name' => 'Sam',
            'last_name' => 'Submitter',
        ]);
        $author = User::factory()->create();
        $discussion = Discussion::factory()->create(['user_id' => $author->id]);
        $comment = Comment::factory()->create([
            'user_id' => $author->id,
            'discussion_id' => $discussion->id,
        ]);
        $event = GameEvent::factory()->create(['organiser_id' => $author->id]);
        $message = Message::factory()->create(['user_id' => $author->id]);

        $this->actingAs($reporter, 'api')->postJson('/api/reports', [
            'reportable_id' => $discussion->id,
            'reportable_type' => 'discussion',
            'reason' => 'Spam',
            'notes' => 'Repeated posts',
        ])->assertCreated()->assertJsonPath('success', true);

        $this->actingAs($reporter, 'api')->postJson('/api/reports', [
            'reportable_id' => $comment->id,
            'reportable_type' => 'comment',
            'reason' => 'Abuse',
        ])->assertCreated();

        $this->actingAs($reporter, 'api')->postJson('/api/reports', [
            'reportable_id' => $author->id,
            'reportable_type' => 'user',
            'reason' => 'Harassment',
        ])->assertCreated();

        $this->actingAs($reporter, 'api')->postJson('/api/reports', [
            'reportable_id' => $event->id,
            'reportable_type' => 'game_event',
            'reason' => 'Fake event',
        ])->assertCreated();

        $this->actingAs($reporter, 'api')->postJson('/api/reports', [
            'reportable_id' => $message->id,
            'reportable_type' => 'message',
            'reason' => 'Spam',
        ])->assertCreated();

        $list = $this->actingAs($admin, 'api')->getJson('/api/reports');
        $list->assertOk()->assertJsonPath('success', true);
        $this->assertCount(5, $list->json('data.data'));
        foreach ($list->json('data.data') as $row) {
            $this->assertSame('Sam', $row['reporter']['first_name']);
            $this->assertSame('Submitter', $row['reporter']['last_name']);
            $this->assertSame('Sam Submitter', $row['reporter']['name']);
            $this->assertNotNull($row['reportable']);
        }

        $reportId = $list->json('data.data.0.id');
        $this->actingAs($admin, 'api')->postJson("/api/reports/{$reportId}/resolve", [
            'action' => 'dismiss',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame('resolved', Report::find($reportId)->status);
        $this->assertDatabaseHas('discussions', ['id' => $discussion->id]);
        $this->assertDatabaseHas('comments', ['id' => $comment->id]);
        $this->assertDatabaseHas('users', ['id' => $author->id]);
        $this->assertDatabaseHas('game_events', ['id' => $event->id]);
        $this->assertDatabaseHas('messages', ['id' => $message->id]);
    }
}
