<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Discussion;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\GameCancelledNotification;
use App\Notifications\GameJoinedNotification;
use App\Notifications\GameWaitingListPromotedNotification;
use App\Notifications\NewCommentNotification;
use App\Notifications\TournamentCancelledNotification;
use App\Notifications\TournamentJoinedNotification;
use App\Notifications\TournamentUpdatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class QaDailyApiFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocked_users_cannot_join_comment_or_message_in_either_direction(): void
    {
        $organiser = User::factory()->create(['first_name' => 'Alex']);
        $player = User::factory()->create(['first_name' => 'Blair']);
        $type = GameType::factory()->create(['name' => 'QaBlockSportA']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'max_participants' => 8,
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);
        $discussion = Discussion::factory()->create(['user_id' => $organiser->id, 'title' => 'Court tips']);

        $this->actingAs($organiser, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $player->id])
            ->assertCreated();

        $this->assertTrue($organiser->hasBlockedOrIsBlockedBy($player));
        $this->assertTrue($player->hasBlockedOrIsBlockedBy($organiser));

        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$game->id}/join")
            ->assertForbidden()
            ->assertJsonPath('message', 'You cannot join this game because of a block between you and the organiser.');
        $this->assertDatabaseMissing('game_event_participants', [
            'game_event_id' => $game->id,
            'user_id' => $player->id,
        ]);
        $this->assertSame(0, $organiser->notifications()->count());

        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$game->id}/comments", ['body' => 'Can I still play?'])
            ->assertForbidden();
        $this->assertDatabaseMissing('game_event_comments', [
            'game_event_id' => $game->id,
            'user_id' => $player->id,
        ]);

        $this->actingAs($player, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Hello'])
            ->assertForbidden();
        $this->assertDatabaseMissing('comments', [
            'discussion_id' => $discussion->id,
            'user_id' => $player->id,
        ]);

        $this->actingAs($player, 'api')
            ->postJson('/api/conversations', [
                'type' => 'direct',
                'participant_ids' => [$organiser->id],
            ])
            ->assertForbidden();

        $chat = Conversation::create(['type' => 'direct', 'name' => null, 'context_id' => $game->id]);
        $chat->participants()->attach([$organiser->id, $player->id]);

        $this->actingAs($player, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", ['content' => 'See you there'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You cannot message this user because of a block.');
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $chat->id,
            'user_id' => $player->id,
            'content' => 'See you there',
        ]);
        $this->assertSame(0, $organiser->fresh()->notifications()->count());

        $this->actingAs($organiser, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", ['content' => 'Please leave'])
            ->assertForbidden();
        $this->assertSame(0, $player->fresh()->notifications()->count());
    }

    public function test_the_blocked_user_direction_also_stops_join_comment_and_message(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaBlockSportB']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'max_participants' => 8,
        ]);
        $discussion = Discussion::factory()->create(['user_id' => $organiser->id]);

        $this->actingAs($player, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $organiser->id])
            ->assertCreated();

        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$game->id}/join")
            ->assertForbidden();
        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$game->id}/comments", ['body' => 'Still commenting'])
            ->assertForbidden();
        $this->actingAs($player, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Still commenting'])
            ->assertForbidden();

        $playerDiscussion = Discussion::factory()->create(['user_id' => $player->id]);
        $this->actingAs($organiser, 'api')
            ->postJson("/api/discussions/{$playerDiscussion->id}/comments", ['body' => 'Organiser reply'])
            ->assertForbidden();
        $this->actingAs($organiser, 'api')
            ->postJson('/api/conversations', [
                'type' => 'direct',
                'participant_ids' => [$player->id],
            ])
            ->assertForbidden();

        $this->assertSame(0, $organiser->notifications()->count());
        $this->assertSame(0, $player->notifications()->count());
    }

    public function test_deleting_a_future_game_notifies_participants(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $waiting = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaDeleteSport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Friday Night Hit',
            'starts_at' => now()->addDays(3),
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);
        $game->participants()->attach($player->id, ['is_waiting' => false]);
        $game->participants()->attach($waiting->id, ['is_waiting' => true]);

        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/events/{$game->id}")
            ->assertOk();

        $this->assertDatabaseMissing('game_events', ['id' => $game->id]);
        $this->assertSame(1, $player->notifications()->count());
        $this->assertSame(1, $waiting->notifications()->count());
        $this->assertSame(0, $organiser->notifications()->count());
        $this->assertSame(GameCancelledNotification::class, $player->notifications()->first()->type);
        $this->assertSame('The organiser deleted the game.', $player->notifications()->first()->data['reason']);
    }

    public function test_deleting_a_past_game_does_not_notify_participants(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaPastDeleteSport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->subDays(2),
        ]);
        $game->participants()->attach([$organiser->id, $player->id]);

        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/events/{$game->id}")
            ->assertOk();

        $this->assertSame(0, $player->notifications()->count());
    }

    public function test_account_deletion_skips_past_games_and_only_cancels_future_games(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaAccountSport']);

        $future = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Future Game',
            'starts_at' => now()->addDays(5),
        ]);
        $future->participants()->attach([$organiser->id, $player->id]);

        $past = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Past Game',
            'starts_at' => now()->subDays(30),
        ]);
        $past->participants()->attach([$organiser->id, $player->id]);

        $this->actingAs($organiser, 'api')->deleteJson('/api/profile')->assertOk();

        $future->refresh();
        $this->assertNotNull($future->cancelled_at);
        $this->assertSame($player->id, $future->organiser_id);

        $past->refresh();
        $this->assertNull($past->cancelled_at);
        $this->assertSame($player->id, $past->organiser_id);

        $bodies = $player->notifications()->get()->pluck('data.reason')->all();
        $this->assertContains('The organiser closed their account.', $bodies);
        $this->assertCount(1, $player->notifications);
        $this->assertSame($future->id, $player->notifications()->first()->data['game_event_id']);
    }

    public function test_leaving_a_full_game_promotes_the_earliest_waiting_user(): void
    {
        $organiser = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $third = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaWaitSport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'max_participants' => 2,
            'waiting_list_enabled' => true,
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);

        $this->actingAs($first, 'api')->postJson("/api/events/{$game->id}/join")->assertOk();
        $this->actingAs($second, 'api')
            ->postJson("/api/events/{$game->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'Added to waiting list');
        $this->actingAs($third, 'api')
            ->postJson("/api/events/{$game->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'Added to waiting list');

        $this->actingAs($first, 'api')->deleteJson("/api/events/{$game->id}/leave")->assertOk();

        $this->assertDatabaseHas('game_event_participants', [
            'game_event_id' => $game->id,
            'user_id' => $second->id,
            'is_waiting' => false,
        ]);
        $this->assertDatabaseHas('game_event_participants', [
            'game_event_id' => $game->id,
            'user_id' => $third->id,
            'is_waiting' => true,
        ]);
        $this->assertSame(GameWaitingListPromotedNotification::class, $second->notifications()->first()->type);
        $this->assertSame(0, $third->notifications()->count());
    }

    public function test_raising_capacity_promotes_waiting_list_users(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $waiter = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaCapacitySport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'max_participants' => 2,
            'waiting_list_enabled' => true,
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);
        $game->participants()->attach($player->id, ['is_waiting' => false]);
        $game->participants()->attach($waiter->id, ['is_waiting' => true]);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/events/{$game->id}", ['max_participants' => 5])
            ->assertOk();

        $this->assertDatabaseHas('game_event_participants', [
            'game_event_id' => $game->id,
            'user_id' => $waiter->id,
            'is_waiting' => false,
        ]);
        $this->assertSame(GameWaitingListPromotedNotification::class, $waiter->notifications()->first()->type);
    }

    public function test_updating_a_game_venue_persists_the_full_venue_set(): void
    {
        $organiser = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaVenueSport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'location' => 'Old Court',
            'address' => '1 Old Street',
            'city' => 'London',
            'latitude' => 51.50000000,
            'longitude' => -0.12000000,
        ]);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/events/{$game->id}", [
                'location' => 'New Leisure Centre',
                'address' => '99 New Road',
                'city' => 'Manchester',
                'latitude' => 53.48080000,
                'longitude' => -2.24260000,
            ])
            ->assertOk()
            ->assertJsonPath('data.location', 'New Leisure Centre')
            ->assertJsonPath('data.address', '99 New Road')
            ->assertJsonPath('data.city', 'Manchester');

        $game->refresh();
        $this->assertSame('New Leisure Centre', $game->location);
        $this->assertSame('99 New Road', $game->address);
        $this->assertSame('Manchester', $game->city);
        $this->assertEquals(53.4808, (float) $game->latitude);
        $this->assertEquals(-2.2426, (float) $game->longitude);
    }

    public function test_joining_a_game_notifies_the_organiser_that_the_player_joined(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create(['first_name' => 'Ford']);
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Sunday Tennis',
            'starts_at' => now()->addDays(2),
            'max_participants' => 4,
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);

        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$game->id}/join")
            ->assertOk();

        $notification = $organiser->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertSame(GameJoinedNotification::class, $notification->type);
        $this->assertSame('game_joined', $notification->data['type']);
        $this->assertSame('Player joined your game', $notification->data['title']);
        $this->assertSame('Ford joined Sunday Tennis.', $notification->data['body']);
        $this->assertStringNotContainsString('invited you', $notification->data['body']);
        $this->assertSame($game->id, $notification->data['game_id']);
    }

    public function test_my_games_only_includes_organised_and_joined_games(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaMyGamesSport']);

        $organised = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'title' => 'My organised game',
            'starts_at' => now()->addDays(2),
        ]);
        $joined = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $other->id,
            'title' => 'Joined game',
            'starts_at' => now()->addDays(3),
        ]);
        $joined->participants()->attach($user->id, ['is_waiting' => false]);
        GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $other->id,
            'title' => 'Someone else game',
            'starts_at' => now()->addDays(4),
        ]);

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/events?my_games_only=1&per_page=50');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($organised->id, $ids);
        $this->assertContains($joined->id, $ids);
        $this->assertCount(2, $ids);
    }

    public function test_profile_update_does_not_log_personal_data(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Private',
            'last_name' => 'Person',
            'phone' => '07000000000',
            'location' => 'Secret Lane',
        ]);

        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $tinyPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->actingAs($user, 'api')
            ->postJson('/api/profile', [
                'first_name' => 'Private',
                'phone' => '07111222333',
                'location' => 'Hidden Court',
                'profile_picture' => $tinyPng,
            ])
            ->assertOk();

        $haystack = implode("\n", $logged);
        $this->assertStringNotContainsString('07111222333', $haystack);
        $this->assertStringNotContainsString('Hidden Court', $haystack);
        $this->assertStringNotContainsString('Private', $haystack);
        $this->assertStringNotContainsString($tinyPng, $haystack);
        $this->assertStringNotContainsString('Request all data', $haystack);
    }

    public function test_comment_and_tournament_notifications_include_routing_payload(): void
    {
        $organiser = User::factory()->create();
        $commenter = User::factory()->create(['first_name' => 'Casey']);
        $type = GameType::factory()->create(['name' => 'QaNotifySport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
        ]);
        $discussion = Discussion::factory()->create([
            'user_id' => $organiser->id,
            'title' => 'Need a fourth',
        ]);

        $this->actingAs($commenter, 'api')
            ->postJson("/api/events/{$game->id}/comments", ['body' => 'I can play'])
            ->assertCreated();
        $gameNotice = $organiser->notifications()->first();
        $this->assertSame(NewCommentNotification::class, $gameNotice->type);
        $this->assertSame('/games/'.$game->id, $gameNotice->data['url']);
        $this->assertSame($game->id, $gameNotice->data['game_id']);
        $this->assertSame('game', $gameNotice->data['target_type']);
        $this->assertSame($game->id, $gameNotice->data['target_id']);

        $organiser->notifications()->delete();

        $this->actingAs($commenter, 'api')
            ->postJson("/api/discussions/{$discussion->id}/comments", ['body' => 'Count me in'])
            ->assertCreated();
        $discussionNotice = $organiser->fresh()->notifications()->first();
        $this->assertNotNull($discussionNotice);
        $this->assertSame('/discussions/'.$discussion->id, $discussionNotice->data['url']);
        $this->assertSame($discussion->id, $discussionNotice->data['discussion_id']);
        $this->assertSame('discussion', $discussionNotice->data['target_type']);
        $this->assertSame($discussion->id, $discussionNotice->data['target_id']);

        $tournament = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'name' => 'City Open',
            'status' => 'open',
        ]);

        $joined = (new TournamentJoinedNotification($tournament))->toArray($commenter);
        $updated = (new TournamentUpdatedNotification($tournament, ['location']))->toArray($commenter);
        $cancelled = (new TournamentCancelledNotification($tournament, 'Weather'))->toArray($commenter);

        foreach ([$joined, $updated, $cancelled] as $payload) {
            $this->assertNotEmpty($payload['url']);
            $this->assertSame('/tournament/'.$tournament->id, $payload['url']);
            $this->assertSame($tournament->id, $payload['tournament_id']);
            $this->assertNotEmpty($payload['type']);
        }
    }
}
