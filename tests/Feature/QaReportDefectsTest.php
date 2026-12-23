<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Discussion;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\Report;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\EmailVerificationNotification;
use App\Notifications\TournamentCancelledNotification;
use App\Notifications\TournamentUpdatedNotification;
use App\Services\Auth\Providers\GoogleAuthAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Tests\TestCase;

class QaReportDefectsTest extends TestCase
{
    use RefreshDatabase;

    public function test_events_hide_private_organiser_fields(): void
    {
        $viewer = User::factory()->create();
        $organiser = User::factory()->create([
            'email' => 'organiser@example.com',
            'gender' => 'female',
            'date_of_birth' => '1990-04-04',
            'role' => 'user',
        ]);
        $event = GameEvent::factory()->create([
            'organiser_id' => $organiser->id,
            'title' => 'Sunday Hit',
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->actingAs($viewer, 'api')->getJson('/api/events');

        $response->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $event->id);
        $this->assertNotNull($row);
        $this->assertSame('Sunday Hit', $row['title']);
        $this->assertSame($organiser->id, $row['organiser']['id']);
        $this->assertArrayHasKey('display_name', $row['organiser']);
        $this->assertArrayHasKey('avatar', $row['organiser']);
        $this->assertArrayNotHasKey('email', $row['organiser']);
        $this->assertArrayNotHasKey('date_of_birth', $row['organiser']);
        $this->assertArrayNotHasKey('age', $row['organiser']);
        $this->assertArrayNotHasKey('gender', $row['organiser']);
        $this->assertArrayNotHasKey('role', $row['organiser']);
    }

    public function test_game_discussions_return_the_event_thread(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $event = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'starts_at' => now()->addDay(),
        ]);
        $discussion = Discussion::factory()->create([
            'user_id' => $user->id,
            'game_type_id' => $type->id,
            'game_event_id' => $event->id,
            'title' => 'Court booked',
        ]);

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/discussions?game_event_id='.$event->id);

        $response->assertOk()
            ->assertJsonPath('success', true);
        $this->assertTrue(
            collect($response->json('data'))->contains(fn ($row) => $row['id'] === $discussion->id)
        );
    }

    public function test_dashboard_and_location_reads_do_not_error(): void
    {
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $user = User::factory()->create([
            'latitude' => 51.5074,
            'longitude' => -0.1278,
            'community_name' => null,
        ]);
        $neighbour = User::factory()->create([
            'latitude' => 51.51,
            'longitude' => -0.12,
            'email' => 'neighbour@example.com',
        ]);
        $event = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'starts_at' => now()->addDays(3),
            'latitude' => 51.51,
            'longitude' => -0.13,
        ]);
        $event->participants()->attach($user->id, ['is_waiting' => false]);

        Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $user->id,
            'status' => 'open',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeeks(2),
            'registration_deadline' => now()->addDays(3),
        ]);

        $this->actingAs($user, 'api')->getJson('/api/dashboard/upcoming-games')->assertOk();
        $this->actingAs($user, 'api')->getJson('/api/dashboard/tournaments')->assertOk();
        $this->actingAs($user, 'api')->getJson('/api/events/stats')->assertOk();

        $nearby = $this->actingAs($user, 'api')->getJson('/api/location/nearby-users');
        $nearby->assertOk();
        $person = collect($nearby->json('data'))->firstWhere('id', $neighbour->id);
        $this->assertNotNull($person);
        $this->assertArrayNotHasKey('email', $person);

        $this->actingAs($user, 'api')
            ->getJson('/api/location/community-users')
            ->assertOk()
            ->assertJsonPath('data', []);

        $dashboard = $this->actingAs($user, 'api')->getJson('/api/dashboard');
        $dashboard->assertOk();
        $this->assertSame(1, $dashboard->json('data.stats.upcoming_games'));
    }

    public function test_tournament_create_accepts_the_form_payload_and_rejects_invalid_data(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);

        $created = $this->actingAs($user, 'api')->postJson('/api/tournaments', [
            'title' => 'Summer Cup',
            'description' => 'Weekend event',
            'sport' => 'Tennis',
            'location' => 'Hyde Park',
            'start_date' => now()->addDays(10)->toDateTimeString(),
            'end_date' => now()->addDays(11)->toDateTimeString(),
            'registrationDeadline' => now()->addDays(7)->toDateTimeString(),
            'max_participants' => 16,
            'skill_level' => 'intermediate',
            'entry_fee' => 0,
        ]);

        $created->assertCreated();
        $this->assertDatabaseHas('tournaments', [
            'name' => 'Summer Cup',
            'game_type_id' => $type->id,
            'skill_level' => 2,
            'organiser_id' => $user->id,
        ]);

        $this->actingAs($user, 'api')->postJson('/api/tournaments', [
            'name' => 'Missing pieces',
        ])->assertStatus(422);
    }

    public function test_missing_accept_header_on_a_protected_route_is_json_401(): void
    {
        $response = $this->get('/api/events');

        $response->assertStatus(401);
        $response->assertHeader('content-type', 'application/json');
        $this->assertSame('Unauthenticated.', $response->json('message'));
        $this->assertStringNotContainsString('App\\Models', $response->getContent());
    }

    public function test_registration_rejects_a_mismatched_password_confirmation(): void
    {
        GameType::factory()->create(['name' => 'Tennis']);

        $this->postJson('/api/registration/register', [
            'fullName' => 'John Doe',
            'dateOfBirth' => '2000-01-01',
            'gender' => 'male',
            'location' => 'London, UK',
            'radius' => 10,
            'selectedSports' => [1],
            'skillLevels' => [1 => 'beginner'],
            'mainGoal' => 'Play',
            'email' => 'mismatch@example.com',
            'password' => 'password123',
            'password_confirmation' => 'different-password',
            'authProvider' => 'email',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->assertDatabaseMissing('users', ['email' => 'mismatch@example.com']);
    }

    public function test_unverified_registration_token_cannot_call_protected_routes(): void
    {
        GameType::factory()->create(['name' => 'Tennis']);

        $response = $this->postJson('/api/registration/register', [
            'fullName' => 'Jane Doe',
            'dateOfBirth' => '1999-02-02',
            'selectedSports' => [1],
            'skillLevels' => [1 => 'beginner'],
            'mainGoal' => 'Play',
            'email' => 'unverified@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'authProvider' => 'email',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.requires_verification', true);
        $this->assertNull($response->json('data.token'));

        $this->postJson('/api/login', [
            'email' => 'unverified@example.com',
            'password' => 'password123',
        ])->assertStatus(403);

        $user = User::where('email', 'unverified@example.com')->firstOrFail();
        $token = $user->createToken('already-signed-in')->accessToken;

        $this->withToken($token)->getJson('/api/events')->assertOk();
    }

    public function test_conversation_validation_is_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'api')
            ->postJson('/api/conversations', [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Validation failed');
    }

    public function test_missing_records_do_not_expose_model_names(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);

        $missingEvent = $this->actingAs($user, 'api')->getJson('/api/events/999999');
        $missingEvent->assertNotFound();
        $this->assertStringNotContainsString('App\\Models', $missingEvent->getContent());

        $missingReport = $this->actingAs($admin, 'api')->postJson('/api/reports/999999/resolve', [
            'action' => 'dismiss',
        ]);
        $missingReport->assertNotFound();
        $this->assertStringNotContainsString('App\\Models', $missingReport->getContent());
        $this->assertSame('Report not found.', $missingReport->json('message'));
    }

    public function test_game_join_and_leave_rules(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $event = GameEvent::factory()->create([
            'organiser_id' => $organiser->id,
            'max_participants' => 10,
            'starts_at' => now()->addDay(),
        ]);

        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$event->id}/join")
            ->assertOk();

        $this->actingAs($player, 'api')
            ->postJson("/api/events/{$event->id}/join")
            ->assertStatus(400)
            ->assertJsonPath('message', 'You have already joined this event');

        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/events/{$event->id}/leave")
            ->assertStatus(400)
            ->assertJsonPath('message', 'The organiser cannot leave their own event');
    }

    public function test_stored_game_title_is_returned(): void
    {
        $user = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);

        $response = $this->actingAs($user, 'api')->postJson('/api/events', [
            'title' => 'Morning Knock',
            'game_type_id' => $type->id,
            'location' => 'Park',
            'starts_at' => now()->addDays(4)->toDateTimeString(),
            'skill_level' => 2,
        ]);

        $response->assertCreated()->assertJsonPath('data.title', 'Morning Knock');
    }

    public function test_current_user_alias_and_tournament_matches(): void
    {
        $user = User::factory()->create();
        $tournament = Tournament::factory()->create([
            'organiser_id' => $user->id,
            'status' => 'open',
        ]);

        $this->actingAs($user, 'api')->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        $this->actingAs($user, 'api')->getJson("/api/tournaments/{$tournament->id}/matches")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson('/api/auth/refresh')->assertNotFound();
        $this->getJson('/api/games')->assertOk();
    }

    public function test_tournament_cancel_and_delete_rules(): void
    {
        Notification::fake();

        $organiser = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $player = User::factory()->create();
        $stranger = User::factory()->create();
        $type = GameType::factory()->create();

        $published = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'status' => 'open',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeeks(2),
            'registration_deadline' => now()->addDays(3),
        ]);
        $published->participants()->attach($player->id, [
            'registration_date' => now(),
            'payment_status' => 'pending',
            'is_waiting' => false,
        ]);

        $this->actingAs($stranger, 'api')
            ->postJson("/api/tournaments/{$published->id}/cancel", ['reason' => 'No'])
            ->assertForbidden();

        $blocked = $this->actingAs($organiser, 'api')
            ->deleteJson("/api/tournaments/{$published->id}");
        $blocked->assertStatus(409);
        $blocked->assertJsonPath('data.current_participants', 1);
        $blocked->assertJsonPath('data.other_participants_count', 1);
        $blocked->assertJsonPath('data.participants.0.id', $player->id);
        $this->assertCount(1, $blocked->json('data.participants'));

        $this->actingAs($organiser, 'api')
            ->postJson("/api/tournaments/{$published->id}/cancel", ['reason' => 'Weather'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $published->refresh();
        $this->assertSame('cancelled', $published->status);
        $this->assertSame('Weather', $published->cancellation_reason);
        $this->assertNotNull($published->cancelled_at);
        Notification::assertSentTo($player, TournamentCancelledNotification::class);
        Notification::assertNotSentTo($organiser, TournamentCancelledNotification::class);

        $this->actingAs($admin, 'api')
            ->deleteJson("/api/tournaments/{$published->id}")
            ->assertStatus(409);

        $empty = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'status' => 'open',
        ]);
        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/tournaments/{$empty->id}")
            ->assertOk();
        $this->assertDatabaseMissing('tournaments', ['id' => $empty->id]);

        $draft = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'status' => 'draft',
        ]);
        $draft->participants()->attach($player->id, [
            'registration_date' => now(),
            'payment_status' => 'pending',
            'is_waiting' => false,
        ]);
        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/tournaments/{$draft->id}")
            ->assertOk();
        $this->assertDatabaseMissing('tournaments', ['id' => $draft->id]);
    }

    public function test_logout_ends_only_the_current_session(): void
    {
        $user = User::factory()->create();
        $phone = $user->createToken('phone');
        $laptop = $user->createToken('laptop');

        $this->withToken($phone->accessToken)
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertTrue((bool) $user->tokens()->where('name', 'phone')->first()->revoked);
        $this->assertFalse((bool) $user->tokens()->where('name', 'laptop')->first()->revoked);

        $this->withToken($laptop->accessToken)
            ->getJson('/api/me')
            ->assertOk();

        $this->withToken($laptop->accessToken)
            ->postJson('/api/logout/all')
            ->assertOk();

        $this->assertFalse(
            $user->tokens()->where('revoked', false)->exists()
        );
    }

    public function test_logout_others_keeps_the_current_token(): void
    {
        $user = User::factory()->create();
        $phone = $user->createToken('phone');
        $laptop = $user->createToken('tablet');

        $this->postJson('/api/logout/others')->assertUnauthorized();

        $this->withToken($phone->accessToken)
            ->postJson('/api/logout/others')
            ->assertOk()
            ->assertJsonPath('message', 'Signed out of other devices');

        $this->assertFalse((bool) $user->tokens()->where('name', 'phone')->first()->revoked);
        $this->assertTrue((bool) $user->tokens()->where('name', 'tablet')->first()->revoked);

        $this->app['auth']->forgetGuards();
        $this->withToken($phone->accessToken)->getJson('/api/me')->assertOk();
    }

    public function test_organiser_can_edit_a_published_tournament_without_shrinking_capacity(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $otherType = GameType::factory()->create(['name' => 'Football']);
        $tournament = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'status' => 'open',
            'name' => 'Open Cup',
            'description' => 'Weekend event',
            'location' => 'Park',
            'address' => '1 Court',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeeks(2),
            'registration_deadline' => now()->addDays(3),
            'max_participants' => 16,
            'entry_fee' => 10,
            'prize_pool' => 100,
            'skill_level' => 2,
        ]);
        $tournament->participants()->attach($player->id, [
            'registration_date' => now(),
            'payment_status' => 'pending',
            'is_waiting' => false,
        ]);
        $tournament->participants()->attach(User::factory()->create()->id, [
            'registration_date' => now(),
            'payment_status' => 'pending',
            'is_waiting' => false,
        ]);

        $payload = [
            'name' => 'Open Cup Revised',
            'description' => 'Weekend event',
            'game_type_id' => $type->id,
            'location' => 'Park',
            'address' => '1 Court',
            'starts_at' => $tournament->starts_at->toDateTimeString(),
            'ends_at' => $tournament->ends_at->toDateTimeString(),
            'registration_deadline' => $tournament->registration_deadline->toDateTimeString(),
            'max_participants' => 16,
            'entry_fee' => 10,
            'prize_pool' => 100,
            'skill_level' => 2,
        ];

        $this->actingAs($organiser, 'api')
            ->getJson("/api/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.user_participation.can_edit', true);

        Notification::fake();

        $this->actingAs($organiser, 'api')
            ->putJson("/api/tournaments/{$tournament->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.name', 'Open Cup Revised')
            ->assertJsonPath('data.user_participation.can_edit', true);

        Notification::assertSentTo($player, TournamentUpdatedNotification::class);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/tournaments/{$tournament->id}", array_merge($payload, [
                'max_participants' => 1,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['max_participants']);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/tournaments/{$tournament->id}", array_merge($payload, [
                'game_type_id' => $otherType->id,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['game_type_id']);

        $tournament->update(['status' => 'cancelled']);

        $this->actingAs($organiser, 'api')
            ->putJson("/api/tournaments/{$tournament->id}", $payload)
            ->assertForbidden();
    }

    public function test_deleting_an_account_revokes_its_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('phone');
        $user->createToken('laptop');

        $this->actingAs($user, 'api')->deleteJson('/api/profile')->assertOk();

        $this->assertFalse(
            \Laravel\Passport\Passport::token()->where('user_id', $user->id)->where('revoked', false)->exists()
        );
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_cors_allows_the_web_app_and_mobile_clients_only(): void
    {
        $this->get('/api/game-types', ['Origin' => 'https://www.matchgrinder.com'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://www.matchgrinder.com');

        $blocked = $this->get('/api/game-types', ['Origin' => 'https://evil.example']);
        $blocked->assertOk();
        $this->assertFalse($blocked->headers->has('Access-Control-Allow-Origin'));

        $noOrigin = $this->get('/api/game-types');
        $noOrigin->assertOk();
        $this->assertFalse($noOrigin->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_password_change_disable_and_delete_end_sessions(): void
    {
        $user = User::factory()->create(['password' => 'current-password']);
        $phone = $user->createToken('phone');
        $laptop = $user->createToken('laptop');

        $this->withToken($phone->accessToken)->postJson('/api/profile/password', [
            'current_password' => 'current-password',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertOk();

        $this->assertFalse((bool) $user->fresh()->tokens()->where('name', 'phone')->first()->revoked);
        $this->assertTrue((bool) $user->fresh()->tokens()->where('name', 'laptop')->first()->revoked);

        $other = User::factory()->create();
        $other->createToken('tablet');
        $other->update(['is_active' => false]);
        $this->assertFalse($other->tokens()->where('revoked', false)->exists());

        $closing = User::factory()->create();
        $closing->createToken('phone');
        $this->actingAs($closing, 'api')->deleteJson('/api/profile')->assertOk();
        $this->assertFalse(
            Passport::token()->where('user_id', $closing->id)->where('revoked', false)->exists()
        );
    }

    public function test_report_resolve_marks_an_existing_report(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $reporter = User::factory()->create();
        $report = Report::create([
            'reporter_id' => $reporter->id,
            'reportable_id' => $reporter->id,
            'reportable_type' => User::class,
            'reason' => 'spam',
        ]);

        $this->actingAs($admin, 'api')->postJson("/api/reports/{$report->id}/resolve", [
            'action' => 'dismiss',
        ])->assertOk();

        $this->assertSame('resolved', $report->fresh()->status);
        $this->assertSame($admin->id, $report->fresh()->resolved_by);
    }

    public function test_google_sign_in_still_verifies_credentials_and_issues_a_working_token(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.ios_client_id' => null,
            'services.google.android_client_id' => null,
            'app.accept_demo_auth_tokens' => false,
        ]);

        $adapter = new GoogleAuthAdapter;
        $rejected = $adapter->authenticate([
            'access_token' => 'demo_google_access_token_should_fail',
            'provider_id' => 'demo-user',
        ]);
        $this->assertFalse($rejected->isSuccessful());

        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::sequence()
                ->push(['error' => 'invalid_token'], 400)
                ->push([
                    'aud' => 'test-client-id',
                    'sub' => 'google-sub-9',
                    'email' => 'google.sign.in@example.com',
                    'email_verified' => true,
                ], 200),
        ]);
        $payload = base64_encode(json_encode([
            'sub' => 'google-rejected',
            'email' => 'rejected.google@example.com',
            'aud' => 'test-client-id',
        ]));
        $invalid = $adapter->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-rejected',
        ]);
        $this->assertFalse($invalid->isSuccessful());
        $this->assertDatabaseMissing('users', ['email' => 'rejected.google@example.com']);
        $acceptedPayload = base64_encode(json_encode([
            'sub' => 'google-sub-9',
            'email' => 'google.sign.in@example.com',
            'given_name' => 'Grace',
            'family_name' => 'Hopper',
            'picture' => 'https://example.com/a.png',
            'aud' => 'test-client-id',
        ]));
        $accepted = $adapter->authenticate([
            'access_token' => 'header.'.$acceptedPayload.'.signature',
            'provider_id' => 'google-sub-9',
            'date_of_birth' => '1990-01-01',
            'profile' => [
                'email' => 'google.sign.in@example.com',
                'first_name' => 'Grace',
                'last_name' => 'Hopper',
            ],
        ]);
        $this->assertTrue($accepted->isSuccessful(), (string) $accepted->getError());
        $googleUser = User::where('email', 'google.sign.in@example.com')->first();
        $this->assertNotNull($googleUser);
        $this->assertNotNull($googleUser->email_verified_at);
        $this->assertNotEmpty($accepted->getToken());

        $this->withToken($accepted->getToken())
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'google.sign.in@example.com');

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::sequence()
                ->push(['error' => 'invalid_grant'], 400)
                ->push([
                    'access_token' => 'google-access-token',
                    'token_type' => 'Bearer',
                ], 200),
            'https://www.googleapis.com/oauth2/v2/userinfo' => Http::response([
                'id' => 'google-callback-user',
                'email' => 'callback.google@example.com',
                'given_name' => 'Callback',
                'family_name' => 'User',
                'picture' => 'https://example.com/callback.png',
                'verified_email' => true,
            ], 200),
        ]);
        $this->postJson('/api/auth/google/callback', [
            'code' => 'not-a-real-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
        ])->assertStatus(400);
        $this->assertDatabaseMissing('users', ['auth_provider_id' => 'not-a-real-code']);

        $callback = $this->postJson('/api/auth/google/callback', [
            'code' => 'valid-looking-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
            'date_of_birth' => '1990-01-01',
        ]);

        $callback->assertOk()->assertJsonPath('success', true);
        $accessToken = $callback->json('data.token.accessToken');
        $this->assertNotEmpty($accessToken, json_encode($callback->json('data.token')));
        $callbackUser = User::where('email', 'callback.google@example.com')->first();
        $this->assertNotNull($callbackUser);
        $this->assertNotNull($callbackUser->email_verified_at);

        $parts = explode('.', (string) $accessToken);
        $claims = json_decode(base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
        $this->assertSame((string) $callbackUser->id, (string) ($claims['sub'] ?? ''));

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withToken($accessToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $callbackUser->id);
    }

    public function test_google_sign_in_verifies_a_linked_unverified_account(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.ios_client_id' => null,
            'services.google.android_client_id' => null,
            'app.accept_demo_auth_tokens' => false,
        ]);

        $existing = User::factory()->unverified()->create([
            'email' => 'link.me@example.com',
            'auth_provider' => 'email',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'test-client-id',
                'sub' => 'google-link-1',
                'email' => 'link.me@example.com',
                'email_verified' => 'true',
            ], 200),
        ]);
        $payload = base64_encode(json_encode([
            'sub' => 'google-link-1',
            'email' => 'link.me@example.com',
            'email_verified' => true,
            'given_name' => 'Link',
            'family_name' => 'User',
        ]));
        $linked = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-link-1',
        ]);

        $this->assertTrue($linked->isSuccessful(), (string) $linked->getError());
        $this->assertNotNull($existing->fresh()->email_verified_at);
        $this->withToken($linked->getToken())->getJson('/api/events')->assertOk();

        $unconfirmed = User::factory()->unverified()->create(['email' => 'no.confirm@example.com']);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'google-access-token',
                'token_type' => 'Bearer',
            ], 200),
            'https://www.googleapis.com/oauth2/v2/userinfo' => Http::response([
                'id' => 'google-unconfirmed',
                'email' => 'no.confirm@example.com',
                'given_name' => 'No',
                'family_name' => 'Confirm',
                'verified_email' => false,
            ], 200),
        ]);
        $this->postJson('/api/auth/google/callback', [
            'code' => 'unconfirmed-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
        ])->assertStatus(403);
        $this->assertNull($unconfirmed->fresh()->email_verified_at);
        $this->assertNotSame('google', $unconfirmed->fresh()->auth_provider?->value ?? $unconfirmed->fresh()->auth_provider);
    }

    public function test_google_sign_in_refuses_unconfirmed_email_before_linking_or_creating_users(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.ios_client_id' => null,
            'services.google.android_client_id' => null,
            'app.accept_demo_auth_tokens' => false,
        ]);

        $verified = User::factory()->create([
            'email' => 'already.verified@example.com',
            'auth_provider' => 'email',
            'auth_provider_id' => null,
            'email_verified_at' => now(),
        ]);

        $existingConfirmed = User::factory()->create([
            'email' => 'confirmed.existing@example.com',
            'auth_provider' => 'email',
            'email_verified_at' => now(),
        ]);

        $callbackEmail = 'already.verified@example.com';
        $callbackSub = 'google-unconfirmed-callback';
        Http::fake(function ($request) use (&$callbackEmail, &$callbackSub) {
            $url = $request->url();
            if (str_contains($url, 'oauth2.googleapis.com/tokeninfo')) {
                $idToken = $request['id_token'] ?? '';
                $parts = explode('.', (string) $idToken);
                $payload = json_decode(base64_decode($parts[1] ?? ''), true) ?: [];

                return Http::response([
                    'aud' => 'test-client-id',
                    'sub' => $payload['sub'] ?? null,
                    'email' => $payload['email'] ?? null,
                    'email_verified' => $payload['email_verified'] ?? false,
                ], 200);
            }
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response([
                    'access_token' => 'google-access-token',
                    'token_type' => 'Bearer',
                ], 200);
            }
            if (str_contains($url, 'googleapis.com/oauth2/v2/userinfo')) {
                return Http::response([
                    'id' => $callbackSub,
                    'email' => $callbackEmail,
                    'given_name' => 'Callback',
                    'family_name' => 'User',
                    'verified_email' => false,
                ], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $confirmedPayload = base64_encode(json_encode([
            'sub' => 'google-confirmed-existing',
            'email' => 'confirmed.existing@example.com',
            'email_verified' => true,
            'given_name' => 'Confirmed',
            'family_name' => 'Existing',
        ]));
        $confirmed = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$confirmedPayload.'.signature',
            'provider_id' => 'google-confirmed-existing',
        ]);
        $this->assertTrue($confirmed->isSuccessful(), (string) $confirmed->getError());
        $this->assertNotEmpty($confirmed->getToken());
        $this->assertSame('google', $existingConfirmed->fresh()->auth_provider?->value ?? $existingConfirmed->fresh()->auth_provider);
        $this->assertSame('google-confirmed-existing', $existingConfirmed->fresh()->auth_provider_id);

        $existingPayload = base64_encode(json_encode([
            'sub' => 'google-unconfirmed-existing',
            'email' => 'already.verified@example.com',
            'email_verified' => false,
            'given_name' => 'Already',
            'family_name' => 'Verified',
        ]));

        $adapterResult = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$existingPayload.'.signature',
            'provider_id' => 'google-unconfirmed-existing',
        ]);
        $this->assertFalse($adapterResult->isSuccessful());
        $this->assertNull($adapterResult->getToken());

        $this->postJson('/api/auth', [
            'auth_type' => 2,
            'credentials' => [
                'access_token' => 'header.'.$existingPayload.'.signature',
                'provider_id' => 'google-unconfirmed-existing',
                'profile' => [
                    'email' => 'already.verified@example.com',
                    'first_name' => 'Already',
                    'last_name' => 'Verified',
                ],
            ],
        ])->assertStatus(401)->assertJsonPath('success', false);

        $verified->refresh();
        $this->assertSame('email', $verified->auth_provider?->value ?? $verified->auth_provider);
        $this->assertNull($verified->auth_provider_id);
        $this->assertNotNull($verified->email_verified_at);
        $this->assertDatabaseMissing('users', ['auth_provider_id' => 'google-unconfirmed-existing']);

        $this->postJson('/api/auth/google/callback', [
            'code' => 'unconfirmed-existing-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
        ])->assertStatus(403)->assertJsonMissingPath('data.token');

        $verified->refresh();
        $this->assertSame('email', $verified->auth_provider?->value ?? $verified->auth_provider);
        $this->assertNull($verified->auth_provider_id);

        $newPayload = base64_encode(json_encode([
            'sub' => 'google-unconfirmed-new',
            'email' => 'brand.new.google@example.com',
            'email_verified' => false,
            'given_name' => 'Brand',
            'family_name' => 'New',
        ]));
        $newUserResult = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$newPayload.'.signature',
            'provider_id' => 'google-unconfirmed-new',
        ]);
        $this->assertFalse($newUserResult->isSuccessful());
        $this->assertNull($newUserResult->getToken());
        $this->assertDatabaseMissing('users', ['email' => 'brand.new.google@example.com']);

        $callbackEmail = 'callback.new.google@example.com';
        $callbackSub = 'google-unconfirmed-new-callback';
        $this->postJson('/api/auth/google/callback', [
            'code' => 'unconfirmed-new-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
        ])->assertStatus(403);
        $this->assertDatabaseMissing('users', ['email' => 'callback.new.google@example.com']);
        $this->assertDatabaseMissing('users', ['auth_provider_id' => 'google-unconfirmed-new-callback']);
    }

    public function test_home_hides_other_users_private_fields(): void
    {
        $viewer = User::factory()->create();
        $author = User::factory()->create([
            'email' => 'author@example.com',
            'phone' => '07000000000',
            'gender' => 'female',
            'date_of_birth' => '1991-02-02',
        ]);
        Discussion::factory()->create([
            'user_id' => $author->id,
            'title' => 'Court',
            'body' => 'Booked',
        ]);

        $response = $this->actingAs($viewer, 'api')->getJson('/api/home');
        $response->assertOk();
        $body = $response->getContent();
        $this->assertStringNotContainsString('author@example.com', $body);
        $this->assertStringNotContainsString('07000000000', $body);
        $this->assertStringNotContainsString('1991-02-02', $body);
        $this->assertSame($author->id, $response->json('data.discussions.0.author.id'));
        $this->assertArrayNotHasKey('email', $response->json('data.discussions.0.author'));
        $this->assertArrayNotHasKey('gender', $response->json('data.discussions.0.author'));
    }

    public function test_coordinate_strings_and_radius_do_not_error(): void
    {
        $viewer = User::factory()->create([
            'latitude' => '51.50740000',
            'longitude' => '-0.12780000',
        ]);
        $event = GameEvent::factory()->create([
            'organiser_id' => User::factory()->create()->id,
            'starts_at' => now()->addDay(),
            'latitude' => '51.51000000',
            'longitude' => '-0.12000000',
        ]);

        $this->actingAs($viewer, 'api')->getJson('/api/events')->assertOk();
        $this->actingAs($viewer, 'api')->getJson("/api/events/{$event->id}")->assertOk();
        $this->actingAs($viewer, 'api')->getJson('/api/location/nearby-users?radius=5')->assertOk();
        $this->actingAs($viewer, 'api')->getJson('/api/location/nearby-events?radius=5')->assertOk();
    }

    public function test_tournament_delete_removes_only_its_own_chat(): void
    {
        $organiser = User::factory()->create();
        $tournament = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'status' => 'draft',
            'name' => 'Draft Cup',
        ]);
        $ownChat = Conversation::create([
            'type' => 'tournament',
            'name' => 'Draft Cup - Tournament Chat',
            'context_id' => $tournament->id,
        ]);
        $ownChat->participants()->attach($organiser->id);
        $otherChat = Conversation::create([
            'type' => 'group',
            'name' => 'Friends planning',
            'context_id' => $tournament->id,
        ]);
        $fakeNamedChat = Conversation::create([
            'type' => 'group',
            'name' => 'Draft Cup - Tournament Chat',
            'context_id' => $tournament->id,
        ]);

        $this->actingAs($organiser, 'api')
            ->deleteJson("/api/tournaments/{$tournament->id}")
            ->assertOk();

        $this->assertDatabaseMissing('conversations', ['id' => $ownChat->id]);
        $this->assertDatabaseHas('conversations', ['id' => $otherChat->id]);
        $this->assertDatabaseHas('conversations', ['id' => $fakeNamedChat->id]);
    }

    public function test_users_cannot_create_group_chats_that_target_a_tournament(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $tournament = Tournament::factory()->create([
            'organiser_id' => $other->id,
            'name' => 'Open Cup',
        ]);

        $this->actingAs($user, 'api')->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Open Cup - Tournament Chat',
            'participant_ids' => [$other->id],
            'context_id' => $tournament->id,
        ])->assertStatus(422);

        $this->actingAs($user, 'api')->postJson('/api/conversations', [
            'type' => 'tournament',
            'name' => 'Open Cup - Tournament Chat',
            'participant_ids' => [$other->id],
            'context_id' => $tournament->id,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('conversations', [
            'name' => 'Open Cup - Tournament Chat',
            'context_id' => $tournament->id,
        ]);
    }

    public function test_tournament_registration_joins_only_the_official_chat(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $tournament = Tournament::factory()->open()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Join Cup',
            'status' => 'open',
            'registration_enabled' => true,
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(11),
            'registration_deadline' => now()->addDays(7),
            'max_participants' => 16,
        ]);

        $ownChat = Conversation::create([
            'type' => 'tournament',
            'name' => 'Join Cup - Tournament Chat',
            'context_id' => $tournament->id,
        ]);
        $ownChat->participants()->attach($organiser->id);

        $fakeChat = Conversation::create([
            'type' => 'group',
            'name' => 'Join Cup - Tournament Chat',
            'context_id' => $tournament->id,
        ]);
        $fakeChat->participants()->attach($organiser->id);

        $response = $this->actingAs($player, 'api')
            ->postJson("/api/tournaments/{$tournament->id}/register");

        $response->assertOk()
            ->assertJsonPath('data.conversation_id', $ownChat->id);

        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $ownChat->id,
            'user_id' => $player->id,
        ]);
        $this->assertDatabaseMissing('conversation_participants', [
            'conversation_id' => $fakeChat->id,
            'user_id' => $player->id,
        ]);
    }

    public function test_tournament_chat_retag_migration_requires_organiser_and_exact_name(): void
    {
        Log::spy();

        $organiser = User::factory()->create();
        $stranger = User::factory()->create();

        $matched = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Match Cup',
        ]);
        $official = Conversation::create([
            'type' => 'group',
            'name' => 'Match Cup - Tournament Chat',
            'context_id' => $matched->id,
        ]);
        $official->participants()->attach($organiser->id);
        $fakeWithoutOrganiser = Conversation::create([
            'type' => 'group',
            'name' => 'Match Cup - Tournament Chat',
            'context_id' => $matched->id,
        ]);
        $fakeWithoutOrganiser->participants()->attach($stranger->id);
        $fakeMismatchedName = Conversation::create([
            'type' => 'group',
            'name' => 'Friends Cup - Tournament Chat',
            'context_id' => $matched->id,
        ]);
        $fakeMismatchedName->participants()->attach($organiser->id);

        $renamed = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Renamed Cup',
        ]);
        $renamedOfficial = Conversation::create([
            'type' => 'group',
            'name' => 'Old Cup - Tournament Chat',
            'context_id' => $renamed->id,
        ]);
        $renamedOfficial->participants()->attach($organiser->id);
        $renamedFake = Conversation::create([
            'type' => 'group',
            'name' => 'Renamed Cup - Tournament Chat',
            'context_id' => $renamed->id,
        ]);
        $renamedFake->participants()->attach($stranger->id);

        $ambiguous = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Twin Cup',
        ]);
        $firstTwin = Conversation::create([
            'type' => 'group',
            'name' => 'Twin Cup - Tournament Chat',
            'context_id' => $ambiguous->id,
        ]);
        $firstTwin->participants()->attach($organiser->id);
        $secondTwin = Conversation::create([
            'type' => 'group',
            'name' => 'Twin Cup - Tournament Chat',
            'context_id' => $ambiguous->id,
        ]);
        $secondTwin->participants()->attach($organiser->id);

        $migration = require database_path('migrations/2026_12_22_100000_mark_official_tournament_chats.php');
        $migration->up();

        $this->assertDatabaseHas('conversations', [
            'id' => $official->id,
            'type' => 'tournament',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $fakeWithoutOrganiser->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $fakeMismatchedName->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $renamedOfficial->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $renamedFake->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $firstTwin->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $secondTwin->id,
            'type' => 'group',
        ]);
        $this->assertTrue(
            Schema::hasTable('schema_change_log')
            && DB::table('schema_change_log')
                ->where('migration', '2026_12_22_100000_mark_official_tournament_chats')
                ->where('column_key', 'conversations.'.$official->id)
                ->exists()
        );

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) use ($renamed, $ambiguous) {
            return $message === 'Skipped tournament chat retag for manual review'
                && in_array($context['tournament_id'] ?? null, [$renamed->id, $ambiguous->id], true);
        })->atLeast()->once();
    }

    public function test_tournament_chat_retag_migration_down_reverts_only_rows_up_changed(): void
    {
        $organiser = User::factory()->create();

        $preExistingTournament = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Already Marked Cup',
        ]);
        $preExisting = Conversation::create([
            'type' => 'tournament',
            'name' => 'Already Marked Cup - Tournament Chat',
            'context_id' => $preExistingTournament->id,
        ]);
        $preExisting->participants()->attach($organiser->id);

        $legacyTournament = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Legacy Cup',
        ]);
        $legacyOfficial = Conversation::create([
            'type' => 'group',
            'name' => 'Legacy Cup - Tournament Chat',
            'context_id' => $legacyTournament->id,
        ]);
        $legacyOfficial->participants()->attach($organiser->id);
        $legacyFake = Conversation::create([
            'type' => 'group',
            'name' => 'Legacy Cup - Tournament Chat',
            'context_id' => $legacyTournament->id,
        ]);

        $migration = require database_path('migrations/2026_12_22_100000_mark_official_tournament_chats.php');
        $migration->up();

        $this->assertDatabaseHas('conversations', [
            'id' => $legacyOfficial->id,
            'type' => 'tournament',
        ]);

        $postDeployTournament = Tournament::factory()->create([
            'organiser_id' => $organiser->id,
            'name' => 'Post Deploy Cup',
        ]);
        $postDeploy = Conversation::create([
            'type' => 'tournament',
            'name' => 'Post Deploy Cup - Tournament Chat',
            'context_id' => $postDeployTournament->id,
        ]);
        $postDeploy->participants()->attach($organiser->id);

        $migration->down();

        $this->assertDatabaseHas('conversations', [
            'id' => $legacyOfficial->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $legacyFake->id,
            'type' => 'group',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $preExisting->id,
            'type' => 'tournament',
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $postDeploy->id,
            'type' => 'tournament',
        ]);
        $this->assertFalse(
            Schema::hasTable('schema_change_log')
            && DB::table('schema_change_log')
                ->where('migration', '2026_12_22_100000_mark_official_tournament_chats')
                ->exists()
        );
    }

    public function test_cancelled_tournament_returns_its_reason(): void
    {
        $user = User::factory()->create();
        $tournament = Tournament::factory()->create([
            'organiser_id' => $user->id,
            'status' => 'cancelled',
            'cancellation_reason' => 'Weather',
            'cancelled_at' => now(),
        ]);

        $this->actingAs($user, 'api')
            ->getJson("/api/tournaments/{$tournament->id}")
            ->assertOk()
            ->assertJsonPath('data.cancellation_reason', 'Weather');
    }

    public function test_email_change_sends_a_verification_email_without_ending_the_session(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);
        $token = $user->createToken('phone');

        $this->withToken($token->accessToken)->postJson('/api/profile', [
            'email' => 'new@example.com',
        ])->assertOk();

        $this->assertNull($user->fresh()->email_verified_at);
        Notification::assertSentTo($user, EmailVerificationNotification::class);

        $this->app['auth']->forgetGuards();
        $this->withToken($token->accessToken)->getJson('/api/me')->assertOk();
    }

    public function test_migration_down_keeps_columns_it_did_not_add(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('discussions', 'game_event_id'));

        $migration = require database_path('migrations/2026_12_17_120000_add_columns_for_api_defect_fixes.php');
        $migration->down();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('discussions', 'game_event_id'));
    }
}
