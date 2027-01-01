<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\Discussion;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\User;
use App\Notifications\GameCancelledNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QaDailyApiFixesRound3Test extends TestCase
{
    use RefreshDatabase;

    public function test_community_chat_creation_ignores_blocked_participant_ids(): void
    {
        $blocker = User::factory()->create();
        $creator = User::factory()->create();
        $community = Community::factory()->create();
        $blocker->communities()->attach($community->id, ['is_primary' => true, 'is_active' => true, 'joined_at' => now()]);
        $creator->communities()->attach($community->id, ['is_primary' => true, 'is_active' => true, 'joined_at' => now()]);

        $this->actingAs($blocker, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $creator->id])
            ->assertCreated();

        $response = $this->actingAs($creator, 'api')
            ->postJson('/api/conversations', [
                'type' => 'community',
                'name' => 'Community Chat',
                'context_id' => $community->id,
                'participant_ids' => [$blocker->id],
            ]);

        $response->assertOk();
        $chatId = $response->json('data.id');
        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $chatId,
            'user_id' => $creator->id,
        ]);
        $this->assertDatabaseMissing('conversation_participants', [
            'conversation_id' => $chatId,
            'user_id' => $blocker->id,
        ]);
    }

    public function test_blocked_comments_are_hidden_from_third_party_game_and_discussion_views(): void
    {
        $viewer = User::factory()->create();
        $blocked = User::factory()->create();
        $organiser = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaCommentHide']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
        ]);
        $discussion = Discussion::factory()->create(['user_id' => $organiser->id]);

        $this->actingAs($blocked, 'api')
            ->postJson("/api/events/{$game->id}/comments", ['body' => 'Blocked game comment'])
            ->assertCreated();
        $this->actingAs($organiser, 'api')
            ->postJson("/api/events/{$game->id}/comments", ['body' => 'Visible game comment'])
            ->assertCreated();
        $this->actingAs($blocked, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Blocked discussion comment'])
            ->assertCreated();
        $this->actingAs($organiser, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Visible discussion comment'])
            ->assertCreated();

        $this->actingAs($viewer, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $blocked->id])
            ->assertCreated();

        $gameComments = $this->actingAs($viewer, 'api')->getJson("/api/events/{$game->id}/comments");
        $gameComments->assertOk();
        $gameBodies = collect($gameComments->json('data'))->pluck('body')->all();
        $this->assertContains('Visible game comment', $gameBodies);
        $this->assertNotContains('Blocked game comment', $gameBodies);

        $discussionComments = $this->actingAs($viewer, 'api')->getJson("/api/discussions/{$discussion->id}/comments");
        $discussionComments->assertOk();
        $discussionBodies = collect($discussionComments->json('data'))->pluck('body')->all();
        $this->assertContains('Visible discussion comment', $discussionBodies);
        $this->assertNotContains('Blocked discussion comment', $discussionBodies);

        $show = $this->actingAs($viewer, 'api')->getJson("/api/discussions/{$discussion->id}");
        $show->assertOk()->assertJsonPath('data.stats.comments_count', 1);
    }

    public function test_blocked_users_are_hidden_from_notifications_and_typing_indicators(): void
    {
        $viewer = User::factory()->create();
        $blocked = User::factory()->create();
        $friend = User::factory()->create();
        $discussion = Discussion::factory()->create(['user_id' => $viewer->id, 'title' => 'Need a fourth']);

        $this->actingAs($blocked, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'I can play'])
            ->assertCreated();
        $this->assertSame(1, $viewer->notifications()->count());

        $chat = Conversation::create(['type' => 'group', 'name' => 'Typing chat']);
        $chat->participants()->attach([$viewer->id, $blocked->id, $friend->id]);

        $this->actingAs($blocked, 'api')
            ->postJson("/api/conversations/{$chat->id}/typing/start")
            ->assertOk();
        $this->actingAs($friend, 'api')
            ->postJson("/api/conversations/{$chat->id}/typing/start")
            ->assertOk();

        $before = $this->actingAs($viewer, 'api')->getJson("/api/conversations/{$chat->id}/typing");
        $before->assertOk();
        $this->assertCount(2, $before->json('data'));

        $this->actingAs($viewer, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $blocked->id])
            ->assertCreated();

        $notifications = $this->actingAs($viewer, 'api')->getJson('/api/user/notifications');
        $notifications->assertOk();
        $this->assertCount(0, $notifications->json('data.notifications'));
        $this->assertSame(0, $notifications->json('data.unread_count'));

        $after = $this->actingAs($viewer, 'api')->getJson("/api/conversations/{$chat->id}/typing");
        $after->assertOk();
        $typingIds = collect($after->json('data'))->pluck('user_id')->all();
        $this->assertContains($friend->id, $typingIds);
        $this->assertNotContains($blocked->id, $typingIds);
    }

    public function test_starts_at_honours_explicit_offsets_and_zone_less_london_wall_clock_during_bst(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-07-10 16:00:00', 'UTC')); // 17:00 BST

        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaOffsetSport']);

        $this->actingAs($user, 'api')
            ->postJson('/api/events', [
                'game_type_id' => $type->id,
                'location' => 'Court 1',
                'starts_at' => '2027-07-10T17:30:00+01:00',
                'skill_level' => 2,
            ])
            ->assertCreated();

        $this->actingAs($user, 'api')
            ->postJson('/api/events', [
                'game_type_id' => $type->id,
                'location' => 'Court 1',
                'starts_at' => '2027-07-10T16:30:00Z',
                'skill_level' => 2,
            ])
            ->assertCreated();

        $this->actingAs($user, 'api')
            ->postJson('/api/events', [
                'game_type_id' => $type->id,
                'location' => 'Court 1',
                'starts_at' => '2027-07-10 16:30:00',
                'skill_level' => 2,
            ])
            ->assertStatus(422);

        $this->actingAs($user, 'api')
            ->postJson('/api/events', [
                'game_type_id' => $type->id,
                'location' => 'Court 1',
                'starts_at' => '2027-07-10 17:30:00',
                'skill_level' => 2,
            ])
            ->assertCreated();

        Carbon::setTestNow();
    }

    public function test_london_wall_clock_now_hides_recently_started_games_and_skips_delete_notices(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-07-10 16:00:00', 'UTC')); // 17:00 BST

        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaBstListSport']);
        $started = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Already started',
            'starts_at' => '2027-07-10 16:30:00',
        ]);
        $started->participants()->attach([$organiser->id, $player->id]);
        $upcoming = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Still upcoming',
            'starts_at' => '2027-07-10 17:30:00',
        ]);

        $list = $this->actingAs($player, 'api')->getJson('/api/events?per_page=50');
        $list->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();
        $this->assertContains($upcoming->id, $ids);
        $this->assertNotContains($started->id, $ids);

        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/events/{$started->id}")
            ->assertOk();
        $this->assertSame(0, $player->notifications()->count());
        $this->assertFalse(
            $player->notifications()->where('type', GameCancelledNotification::class)->exists()
        );

        Carbon::setTestNow();
    }
}
