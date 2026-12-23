<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemainingApiQaFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_custom_game_title_from_the_web_form_is_persisted(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Basketball']);

        $created = $this->actingAs($user, 'api')->postJson('/api/events', [
            'title' => 'Friday Night Hoops',
            'game_type_id' => $type->id,
            'location' => 'QA TEST Venue',
            'starts_at' => now()->addDays(5)->toDateTimeString(),
            'skill_level' => 2,
        ]);

        $created->assertCreated()->assertJsonPath('data.title', 'Friday Night Hoops');
        $this->assertDatabaseHas('game_events', [
            'id' => $created->json('data.id'),
            'title' => 'Friday Night Hoops',
        ]);
    }

    public function test_featured_tournament_prefers_an_upcoming_active_event(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);

        $cancelled = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'name' => 'Cancelled September Cup',
            'status' => 'cancelled',
            'is_featured' => true,
            'starts_at' => '2025-09-09 10:00:00',
            'ends_at' => '2025-09-10 10:00:00',
            'registration_deadline' => '2025-09-01 10:00:00',
        ]);
        $upcoming = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'name' => 'Spring Open',
            'status' => 'open',
            'is_featured' => false,
            'starts_at' => now()->addWeeks(2),
            'ends_at' => now()->addWeeks(3),
            'registration_deadline' => now()->addWeek(),
        ]);

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/tournaments?filter_by_interests=false');

        $response->assertOk();
        $this->assertSame($upcoming->id, $response->json('data.0.id'));
        $this->assertSame($upcoming->id, $response->json('meta.featured_tournament_id'));
        $cancelledRow = collect($response->json('data'))->firstWhere('id', $cancelled->id);
        $this->assertNotNull($cancelledRow);
        $this->assertFalse($cancelledRow['is_featured']);
    }

    public function test_creating_games_reuses_the_community_chat(): void
    {
        $organiser = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $community = Community::factory()->create([
            'name' => 'Greater London',
            'city' => 'London',
            'state' => 'England',
            'country' => 'UK',
        ]);
        $organiser->communities()->attach($community->id, [
            'is_primary' => true,
            'is_active' => true,
            'joined_at' => now(),
        ]);

        $payload = [
            'game_type_id' => $type->id,
            'location' => 'Hyde Park',
            'community_name' => 'Greater London',
            'city' => 'London',
            'state' => 'England',
            'country' => 'UK',
            'starts_at' => now()->addDays(4)->toDateTimeString(),
            'skill_level' => 1,
        ];

        $this->actingAs($organiser, 'api')->postJson('/api/events', $payload)->assertCreated();
        $this->actingAs($organiser, 'api')->postJson('/api/events', array_merge($payload, [
            'starts_at' => now()->addDays(6)->toDateTimeString(),
        ]))->assertCreated();

        $this->assertSame(1, Conversation::where('type', 'community')
            ->where('name', 'Greater London - Community Chat')
            ->count());
    }

    public function test_posting_an_existing_community_chat_returns_the_original(): void
    {
        $user = User::factory()->create();
        $community = Community::factory()->create(['name' => 'Greater London']);
        $user->communities()->attach($community->id, [
            'is_primary' => true,
            'is_active' => true,
            'joined_at' => now(),
        ]);
        $existing = Conversation::create([
            'type' => 'community',
            'name' => 'Greater London - Community Chat',
            'context_id' => $community->id,
        ]);
        $existing->participants()->attach($user->id);

        $this->actingAs($user, 'api')->postJson('/api/conversations', [
            'type' => 'community',
            'name' => 'Greater London - Community Chat',
            'context_id' => $community->id,
        ])->assertOk()->assertJsonPath('data.id', $existing->id);

        $this->assertSame(1, Conversation::where('type', 'community')->count());
        $this->assertDatabaseHas('conversations', ['id' => $existing->id]);
    }

    public function test_dashboard_upcoming_events_counts_future_games(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);
        GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'starts_at' => now()->addDays(40),
        ]);

        $stats = $this->actingAs($user, 'api')->getJson('/api/dashboard/stats');
        $stats->assertOk();
        $this->assertGreaterThanOrEqual(1, $stats->json('data.upcoming_events'));

        $dashboard = $this->actingAs($user, 'api')->getJson('/api/dashboard');
        $dashboard->assertOk();
        $this->assertGreaterThanOrEqual(1, $dashboard->json('data.stats.upcoming_events'));
    }

    public function test_mobile_registration_requires_snake_case_date_of_birth(): void
    {
        GameType::factory()->create(['name' => 'Tennis']);

        $withoutDob = $this->postJson('/api/registration/register', [
            'first_name' => 'Mobile',
            'last_name' => 'Player',
            'email' => 'mobile.optional.dob@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'authProvider' => 'email',
            'location' => 'London, UK',
            'radius' => 5,
            'selectedSports' => [1],
            'skillLevels' => [1 => 'beginner'],
            'mainGoal' => 'Play',
        ]);
        $withoutDob->assertStatus(422);
        $this->assertDatabaseMissing('users', [
            'email' => 'mobile.optional.dob@example.com',
        ]);

        $withSnakeCase = $this->postJson('/api/registration/register', [
            'first_name' => 'Snake',
            'last_name' => 'Case',
            'email' => 'mobile.snake.dob@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'authProvider' => 'email',
            'date_of_birth' => '2000-01-01',
            'selectedSports' => [1],
            'skillLevels' => [1 => 'beginner'],
            'mainGoal' => 'Play',
        ]);
        $withSnakeCase->assertCreated();
        $this->assertDatabaseHas('users', [
            'email' => 'mobile.snake.dob@example.com',
        ]);

        $tooYoung = $this->postJson('/api/registration/register', [
            'first_name' => 'Young',
            'last_name' => 'Player',
            'email' => 'mobile.young.dob@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'authProvider' => 'email',
            'date_of_birth' => now()->subYears(12)->format('Y-m-d'),
            'selectedSports' => [1],
            'skillLevels' => [1 => 'beginner'],
            'mainGoal' => 'Play',
        ]);
        $tooYoung->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'mobile.young.dob@example.com']);

        $exactlyThirteen = $this->postJson('/api/registration/register', [
            'first_name' => 'Thirteen',
            'last_name' => 'Today',
            'email' => 'mobile.thirteen.dob@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'authProvider' => 'email',
            'date_of_birth' => now()->subYears(13)->format('Y-m-d'),
            'selectedSports' => [1],
            'skillLevels' => [1 => 'beginner'],
            'mainGoal' => 'Play',
        ]);
        $exactlyThirteen->assertCreated();
    }

    public function test_cors_echoes_the_web_origin_used_by_google_sign_in(): void
    {
        $preflight = $this->options('/api/auth/google/callback', [], [
            'Origin' => 'https://matchgrinder.com',
            'Access-Control-Request-Method' => 'POST',
        ]);
        $preflight->assertHeader('Access-Control-Allow-Origin', 'https://matchgrinder.com');

        $this->get('/api/game-types', ['Origin' => 'https://matchgrinder.com'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://matchgrinder.com');
    }

    public function test_last_seen_minutes_are_whole_numbers(): void
    {
        $viewer = User::factory()->create();
        $other = User::factory()->create([
            'last_seen_at' => now()->subMinutes(1)->subSeconds(20),
            'is_online' => false,
        ]);
        $conversation = Conversation::create([
            'type' => 'direct',
            'name' => null,
        ]);
        $conversation->participants()->attach([$viewer->id, $other->id]);

        $response = $this->actingAs($viewer, 'api')->getJson('/api/conversations');
        $response->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $conversation->id);
        $this->assertNotNull($row);
        $this->assertMatchesRegularExpression('/^\d+m ago$/', $row['participant_last_seen']);
    }
}
