<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\GameJoinedNotification;
use App\Notifications\GameWaitingListPromotedNotification;
use App\Notifications\NewMessageNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QaDailyApiFixesFollowUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_chat_creation_refuses_blocked_participants_in_either_direction(): void
    {
        $creator = User::factory()->create();
        $blocked = User::factory()->create();
        $friend = User::factory()->create();

        $this->actingAs($creator, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $blocked->id])
            ->assertCreated();

        $this->actingAs($creator, 'api')
            ->postJson('/api/conversations', [
                'type' => 'group',
                'name' => 'Saturday hit',
                'participant_ids' => [$friend->id, $blocked->id],
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You cannot start a conversation with this user because of a block.');

        $this->actingAs($blocked, 'api')
            ->postJson('/api/conversations', [
                'type' => 'group',
                'name' => 'Saturday hit',
                'participant_ids' => [$creator->id, $friend->id],
            ])
            ->assertForbidden();
    }

    public function test_shared_group_chat_hides_blocked_messages_and_skips_notifications(): void
    {
        $reader = User::factory()->create(['first_name' => 'Alex']);
        $blocked = User::factory()->create(['first_name' => 'Blair']);
        $friend = User::factory()->create(['first_name' => 'Casey']);

        $chat = Conversation::create(['type' => 'group', 'name' => 'Court chat']);
        $chat->participants()->attach([$reader->id, $blocked->id, $friend->id]);

        $this->actingAs($friend, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", ['content' => 'Visible hello'])
            ->assertOk();
        $this->actingAs($blocked, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", ['content' => 'Hidden hello'])
            ->assertOk();

        $this->actingAs($reader, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $blocked->id])
            ->assertCreated();

        $listed = $this->actingAs($reader, 'api')
            ->getJson("/api/conversations/{$chat->id}/messages");
        $listed->assertOk();
        $contents = collect($listed->json('data'))->pluck('content')->all();
        $this->assertContains('Visible hello', $contents);
        $this->assertNotContains('Hidden hello', $contents);

        $inbox = $this->actingAs($reader, 'api')->getJson('/api/conversations');
        $inbox->assertOk();
        $row = collect($inbox->json('data'))->firstWhere('id', $chat->id);
        $this->assertNotNull($row);
        $this->assertSame('Visible hello', $row['last_message']['content'] ?? null);
        $this->assertSame(0, $row['unread_count']);

        $reader->notifications()->delete();
        $friend->notifications()->delete();

        $this->actingAs($blocked, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", ['content' => 'Still posting'])
            ->assertOk();

        $this->assertSame(0, $reader->fresh()->notifications()->count());
        $this->assertSame(1, $friend->fresh()->notifications()->count());
        $this->assertSame(NewMessageNotification::class, $friend->fresh()->notifications()->first()->type);

        $after = $this->actingAs($reader, 'api')
            ->getJson("/api/conversations/{$chat->id}/messages");
        $this->assertNotContains('Still posting', collect($after->json('data'))->pluck('content')->all());
    }

    public function test_tournament_registration_is_forbidden_when_either_side_has_blocked(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaTourneyBlock']);
        $tournament = Tournament::factory()->open()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'status' => 'open',
            'registration_enabled' => true,
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeeks(2),
            'registration_deadline' => now()->addDays(3),
            'max_participants' => 16,
        ]);

        $this->actingAs($organiser, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $player->id])
            ->assertCreated();

        $this->actingAs($player, 'api')
            ->postJson("/api/tournaments/{$tournament->id}/register")
            ->assertForbidden()
            ->assertJsonPath('message', 'You cannot register for this tournament because of a block between you and the organiser.');
        $this->assertDatabaseMissing('tournament_participants', [
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
        ]);
        $this->assertSame(0, $player->notifications()->count());
        $this->assertSame(0, $organiser->notifications()->count());

        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/users/block/{$player->id}")
            ->assertOk();
        $this->actingAs($player, 'api')
            ->postJson('/api/users/block', ['blocked_user_id' => $organiser->id])
            ->assertCreated();

        $this->actingAs($player, 'api')
            ->postJson("/api/tournaments/{$tournament->id}/register")
            ->assertForbidden();
        $this->assertDatabaseMissing('tournament_participants', [
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
        ]);
    }

    public function test_event_coordinates_must_be_in_range_on_store_and_update(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaCoordSport']);

        $this->actingAs($user, 'api')
            ->postJson('/api/events', [
                'game_type_id' => $type->id,
                'location' => 'Court 1',
                'starts_at' => now()->addDays(2)->toDateTimeString(),
                'skill_level' => 2,
                'latitude' => 91,
                'longitude' => 0,
            ])
            ->assertStatus(422);

        $created = $this->actingAs($user, 'api')
            ->postJson('/api/events', [
                'game_type_id' => $type->id,
                'location' => 'Court 1',
                'starts_at' => now()->addDays(2)->toDateTimeString(),
                'skill_level' => 2,
                'latitude' => 51.5,
                'longitude' => -0.12,
            ]);
        $created->assertCreated();

        $this->actingAs($user, 'api')
            ->putJson('/api/events/'.$created->json('data.id'), [
                'latitude' => 51.5,
                'longitude' => 181,
            ])
            ->assertStatus(422);
    }

    public function test_lowering_capacity_below_confirmed_players_is_rejected(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaCapacityLower']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'max_participants' => 4,
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);
        $game->participants()->attach($player->id, ['is_waiting' => false]);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/events/{$game->id}", ['max_participants' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cannot lower capacity below the number of confirmed players.');

        $this->assertSame(4, $game->fresh()->max_participants);
        $this->assertDatabaseHas('game_event_participants', [
            'game_event_id' => $game->id,
            'user_id' => $player->id,
            'is_waiting' => false,
        ]);
    }

    public function test_unchanged_capacity_can_be_resent_when_confirmed_players_already_exceed_it(): void
    {
        $organiser = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaCapacityUnchanged']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(2),
            'max_participants' => 2,
            'notes' => 'Old notes',
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);
        $game->participants()->attach($first->id, ['is_waiting' => false]);
        $game->participants()->attach($second->id, ['is_waiting' => false]);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/events/{$game->id}", [
                'notes' => 'Notes only',
                'max_participants' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Notes only');

        $game->refresh();
        $this->assertSame(2, $game->max_participants);
        $this->assertSame('Notes only', $game->notes);
        $this->assertSame(3, $game->participants()->wherePivot('is_waiting', false)->count());
    }

    public function test_past_game_successor_prefers_the_earliest_confirmed_participant(): void
    {
        $organiser = User::factory()->create();
        $waiter = User::factory()->create();
        $confirmed = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaSuccessorSport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->subDays(10),
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);
        $game->participants()->attach($waiter->id, ['is_waiting' => true]);
        $game->participants()->attach($confirmed->id, ['is_waiting' => false]);

        $this->actingAs($organiser, 'api')->deleteJson('/api/profile')->assertOk();

        $game->refresh();
        $this->assertSame($confirmed->id, $game->organiser_id);
        $this->assertNull($game->cancelled_at);
        $this->assertSame(0, $confirmed->notifications()->count());
        $this->assertSame(0, $waiter->notifications()->count());
    }

    public function test_my_games_only_excludes_waiting_list_only_games(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaMyGamesWait']);
        $waitingGame = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $other->id,
            'starts_at' => now()->addDays(2),
        ]);
        $waitingGame->participants()->attach($user->id, ['is_waiting' => true]);

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/events?my_games_only=1&per_page=50');
        $response->assertOk();
        $this->assertNotContains($waitingGame->id, collect($response->json('data'))->pluck('id')->all());
    }

    public function test_join_and_promotion_notifications_include_structured_game_routing(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create(['first_name' => 'Ford']);
        $waiter = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaRouteSport']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Route Game',
            'starts_at' => now()->addDays(2),
            'max_participants' => 2,
            'waiting_list_enabled' => true,
        ]);
        $game->participants()->attach($organiser->id, ['is_waiting' => false]);

        $this->actingAs($player, 'api')->postJson("/api/events/{$game->id}/join")->assertOk();
        $joined = $organiser->notifications()->first();
        $this->assertSame(GameJoinedNotification::class, $joined->type);
        $this->assertSame('/games/'.$game->id, $joined->data['url']);
        $this->assertSame($game->id, $joined->data['game_id']);
        $this->assertSame('game', $joined->data['target_type']);
        $this->assertSame($game->id, $joined->data['target_id']);

        $this->actingAs($waiter, 'api')
            ->postJson("/api/events/{$game->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'Added to waiting list');
        $this->actingAs($player, 'api')->deleteJson("/api/events/{$game->id}/leave")->assertOk();

        $promoted = $waiter->fresh()->notifications()->first();
        $this->assertSame(GameWaitingListPromotedNotification::class, $promoted->type);
        $this->assertSame('/games/'.$game->id, $promoted->data['url']);
        $this->assertSame($game->id, $promoted->data['game_id']);
        $this->assertSame('game', $promoted->data['target_type']);
        $this->assertSame($game->id, $promoted->data['target_id']);
    }

    public function test_event_resource_returns_full_venue_fields(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaVenueFields']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'starts_at' => now()->addDays(2),
            'location' => 'Court 1',
            'address' => '1 High Street',
            'city' => 'London',
            'state' => 'England',
            'postal_code' => 'SW1A 1AA',
            'country' => 'UK',
            'latitude' => 51.50100000,
            'longitude' => -0.14100000,
        ]);

        $this->actingAs($user, 'api')
            ->getJson("/api/events/{$game->id}")
            ->assertOk()
            ->assertJsonPath('data.address', '1 High Street')
            ->assertJsonPath('data.city', 'London')
            ->assertJsonPath('data.state', 'England')
            ->assertJsonPath('data.postal_code', 'SW1A 1AA')
            ->assertJsonPath('data.country', 'UK')
            ->assertJsonPath('data.latitude', 51.501)
            ->assertJsonPath('data.longitude', -0.141);
    }

    public function test_starts_at_validation_uses_london_wall_clock_during_bst(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-07-10 16:00:00', 'UTC')); // 17:00 BST

        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'QaBstSport']);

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
}
