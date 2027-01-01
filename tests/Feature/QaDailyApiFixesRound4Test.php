<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Discussion;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\Tournament;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QaDailyApiFixesRound4Test extends TestCase
{
    use RefreshDatabase;

    public function test_offset_starts_at_is_stored_as_london_wall_clock_and_stays_upcoming(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-07-10 16:00:00', 'UTC')); // 17:00 BST

        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaWallClockStore']);

        $created = $this->actingAs($user, 'api')->postJson('/api/events', [
            'game_type_id' => $type->id,
            'location' => 'Court 1',
            'starts_at' => '2027-07-10T16:30:00Z',
            'skill_level' => 2,
        ]);
        $created->assertCreated();

        $eventId = $created->json('data.id');
        $this->assertDatabaseHas('game_events', [
            'id' => $eventId,
            'starts_at' => '2027-07-10 17:30:00',
        ]);

        $list = $this->actingAs($user, 'api')->getJson('/api/events');
        $list->assertOk();
        $this->assertContains($eventId, collect($list->json('data'))->pluck('id')->all());

        $this->actingAs($user, 'api')->putJson("/api/events/{$eventId}", [
            'starts_at' => '2027-07-10T16:45:00Z',
        ])->assertOk();

        $this->assertDatabaseHas('game_events', [
            'id' => $eventId,
            'starts_at' => '2027-07-10 17:45:00',
        ]);

        $zoneLess = $this->actingAs($user, 'api')->postJson('/api/events', [
            'game_type_id' => $type->id,
            'location' => 'Court 2',
            'starts_at' => '2027-07-10 18:00:00',
            'skill_level' => 2,
        ]);
        $zoneLess->assertCreated();
        $this->assertDatabaseHas('game_events', [
            'id' => $zoneLess->json('data.id'),
            'starts_at' => '2027-07-10 18:00:00',
        ]);

        Carbon::setTestNow();
    }

    public function test_discussion_list_comments_count_and_trending_sort_ignore_blocked_authors(): void
    {
        $viewer = User::factory()->create();
        $blocked = User::factory()->create();
        $friend = User::factory()->create();

        $busy = Discussion::factory()->create(['user_id' => $friend->id, 'title' => 'Busy thread']);
        $quiet = Discussion::factory()->create(['user_id' => $friend->id, 'title' => 'Quiet thread']);

        $this->actingAs($blocked, 'api')
            ->postJson("/api/discussions/{$busy->id}/comments", ['body' => 'One'])
            ->assertCreated();
        $this->actingAs($blocked, 'api')
            ->postJson("/api/discussions/{$busy->id}/comments", ['body' => 'Two'])
            ->assertCreated();
        $this->actingAs($blocked, 'api')
            ->postJson("/api/discussions/{$busy->id}/comments", ['body' => 'Three'])
            ->assertCreated();
        $this->actingAs($friend, 'api')
            ->postJson("/api/discussions/{$quiet->id}/comments", ['body' => 'Visible'])
            ->assertCreated();

        $this->actingAs($viewer, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $blocked->id])
            ->assertCreated();

        $list = $this->actingAs($viewer, 'api')->getJson('/api/discussions?sort=trending');
        $list->assertOk();

        $rows = collect($list->json('data'));
        $busyRow = $rows->firstWhere('id', $busy->id);
        $quietRow = $rows->firstWhere('id', $quiet->id);

        $this->assertSame(0, $busyRow['stats']['comments_count']);
        $this->assertSame(1, $quietRow['stats']['comments_count']);
        $this->assertSame($quiet->id, $rows->first()['id']);

        $show = $this->actingAs($viewer, 'api')->getJson("/api/discussions/{$busy->id}");
        $show->assertOk()->assertJsonPath('data.stats.comments_count', 0);
    }

    public function test_marking_one_notification_read_returns_block_filtered_unread_count(): void
    {
        $viewer = User::factory()->create();
        $blocked = User::factory()->create();
        $friend = User::factory()->create();
        $discussion = Discussion::factory()->create(['user_id' => $viewer->id, 'title' => 'Need a fourth']);

        $this->actingAs($blocked, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Blocked comment'])
            ->assertCreated();
        $this->actingAs($friend, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Friend comment'])
            ->assertCreated();

        $this->actingAs($viewer, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $blocked->id])
            ->assertCreated();

        $friendNotification = $viewer->notifications()->get()->first(function ($notification) use ($friend) {
            return (int) ($notification->data['commenter_id'] ?? 0) === $friend->id;
        });
        $this->assertNotNull($friendNotification);

        $response = $this->actingAs($viewer, 'api')
            ->putJson('/api/user/notifications/'.$friendNotification->id.'/read');

        $response->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_community_chat_creation_ignores_invalid_participant_ids(): void
    {
        $creator = User::factory()->create();
        $community = Community::factory()->create();
        $creator->communities()->attach($community->id, ['is_primary' => true, 'is_active' => true, 'joined_at' => now()]);

        $response = $this->actingAs($creator, 'api')
            ->postJson('/api/conversations', [
                'type' => 'community',
                'name' => 'Community Chat',
                'context_id' => $community->id,
                'participant_ids' => [999999],
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $response->json('data.id'),
            'user_id' => $creator->id,
        ]);
    }

    public function test_tournament_times_use_london_wall_clock_during_bst(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-07-10 16:00:00', 'UTC')); // 17:00 BST

        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);

        $this->actingAs($user, 'api')->postJson('/api/tournaments', [
            'name' => 'Past BST Cup',
            'description' => 'Already started in London',
            'game_type_id' => $type->id,
            'location' => 'Hyde Park',
            'starts_at' => '2027-07-10 16:30:00',
            'ends_at' => '2027-07-11 16:30:00',
            'registration_deadline' => '2027-07-10 16:00:00',
            'max_participants' => 16,
            'skill_level' => 2,
        ])->assertStatus(422);

        $created = $this->actingAs($user, 'api')->postJson('/api/tournaments', [
            'name' => 'Offset Cup',
            'description' => 'Starts later in London',
            'game_type_id' => $type->id,
            'location' => 'Hyde Park',
            'starts_at' => '2027-07-10T16:30:00Z',
            'ends_at' => '2027-07-11T16:30:00Z',
            'registration_deadline' => '2027-07-10T16:00:00Z',
            'max_participants' => 16,
            'skill_level' => 2,
        ]);
        $created->assertCreated();

        $this->assertDatabaseHas('tournaments', [
            'name' => 'Offset Cup',
            'starts_at' => '2027-07-10 17:30:00',
            'ends_at' => '2027-07-11 17:30:00',
            'registration_deadline' => '2027-07-10 17:00:00',
        ]);

        Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'name' => 'London Past Cup',
            'status' => 'open',
            'starts_at' => '2027-07-10 16:30:00',
            'ends_at' => '2027-07-11 16:30:00',
            'registration_deadline' => '2027-07-10 16:00:00',
        ]);

        $dashboard = $this->actingAs($user, 'api')->getJson('/api/dashboard/tournaments?limit=10');
        $dashboard->assertOk();
        $titles = collect($dashboard->json('data'))->pluck('title')->all();
        $this->assertContains('Offset Cup', $titles);
        $this->assertNotContains('London Past Cup', $titles);

        Carbon::setTestNow();
    }
}
