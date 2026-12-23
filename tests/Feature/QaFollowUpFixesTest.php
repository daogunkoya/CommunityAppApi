<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\Providers\GoogleAuthAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class QaFollowUpFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_google_account_requires_a_13_plus_date_of_birth(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'app.accept_demo_auth_tokens' => false,
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'test-client-id',
                'sub' => 'google-new-dob',
                'email' => 'new.google.dob@example.com',
                'email_verified' => true,
            ], 200),
        ]);
        $payload = base64_encode(json_encode([
            'sub' => 'google-new-dob',
            'email' => 'new.google.dob@example.com',
            'email_verified' => true,
            'given_name' => 'New',
            'family_name' => 'Google',
        ]));

        $missing = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-new-dob',
        ]);
        $this->assertFalse($missing->isSuccessful());
        $this->assertSame(422, $missing->getStatus());
        $this->assertTrue($missing->getExtra()['requires_date_of_birth']);
        $this->assertDatabaseMissing('users', ['email' => 'new.google.dob@example.com']);

        $underage = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-new-dob',
            'date_of_birth' => now()->subYears(12)->format('Y-m-d'),
        ]);
        $this->assertFalse($underage->isSuccessful());
        $this->assertSame(422, $underage->getStatus());
        $this->assertDatabaseMissing('users', ['email' => 'new.google.dob@example.com']);

        $created = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-new-dob',
            'date_of_birth' => now()->subYears(13)->format('Y-m-d'),
        ]);
        $this->assertTrue($created->isSuccessful(), (string) $created->getError());
        $this->assertDatabaseHas('users', ['email' => 'new.google.dob@example.com']);
    }

    public function test_existing_google_user_can_sign_in_without_a_stored_date_of_birth(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'app.accept_demo_auth_tokens' => false,
        ]);

        $existing = User::factory()->create([
            'email' => 'existing.google@example.com',
            'auth_provider' => 'google',
            'auth_provider_id' => 'google-existing-1',
            'date_of_birth' => null,
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'test-client-id',
                'sub' => 'google-existing-1',
                'email' => 'existing.google@example.com',
                'email_verified' => true,
            ], 200),
        ]);
        $payload = base64_encode(json_encode([
            'sub' => 'google-existing-1',
            'email' => 'existing.google@example.com',
            'email_verified' => true,
        ]));

        $result = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-existing-1',
        ]);

        $this->assertTrue($result->isSuccessful(), (string) $result->getError());
        $this->assertSame($existing->id, $result->getUser()->id);
        $this->withToken($result->getToken())->getJson('/api/me')->assertOk();
    }

    public function test_google_callback_requires_date_of_birth_for_a_new_account(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'google-access-token',
                'token_type' => 'Bearer',
            ], 200),
            'https://www.googleapis.com/oauth2/v2/userinfo' => Http::response([
                'id' => 'google-callback-new',
                'email' => 'callback.new.dob@example.com',
                'given_name' => 'Callback',
                'family_name' => 'New',
                'verified_email' => true,
            ], 200),
        ]);

        $this->postJson('/api/auth/google/callback', [
            'code' => 'valid-looking-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
        ])->assertStatus(422)
            ->assertJsonPath('requires_date_of_birth', true);

        $this->assertDatabaseMissing('users', ['email' => 'callback.new.dob@example.com']);
    }

    public function test_community_chat_requires_membership_and_looks_up_by_community_id(): void
    {
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $community = Community::factory()->create(['name' => 'Greater London']);
        $other = Community::factory()->create(['name' => 'Greater London']);
        $member->communities()->attach($community->id, [
            'is_primary' => true,
            'is_active' => true,
            'joined_at' => now(),
        ]);

        $chat = Conversation::create([
            'type' => 'community',
            'name' => 'Greater London - Community Chat',
            'context_id' => $community->id,
        ]);
        $chat->participants()->attach($member->id);
        $otherChat = Conversation::create([
            'type' => 'community',
            'name' => 'Greater London - Community Chat',
            'context_id' => $other->id,
        ]);

        $this->actingAs($outsider, 'api')->postJson('/api/conversations', [
            'type' => 'community',
            'name' => 'Greater London - Community Chat',
            'context_id' => $community->id,
        ])->assertForbidden();
        $this->assertDatabaseMissing('conversation_participants', [
            'conversation_id' => $chat->id,
            'user_id' => $outsider->id,
        ]);

        $opened = $this->actingAs($member, 'api')->postJson('/api/conversations', [
            'type' => 'community',
            'name' => 'Some other name',
            'context_id' => $community->id,
        ]);
        $opened->assertOk()->assertJsonPath('data.id', $chat->id);
        $this->assertNotSame($otherChat->id, $opened->json('data.id'));

        $chat->participants()->attach($outsider->id);
        $this->actingAs($outsider, 'api')
            ->getJson("/api/conversations/{$chat->id}/messages")
            ->assertForbidden();
    }

    public function test_deleting_an_organiser_cancels_games_and_tournaments_others_joined(): void
    {
        $organiser = User::factory()->create();
        $player = User::factory()->create();
        $type = GameType::factory()->create();

        $joinedGame = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(3),
        ]);
        $joinedGame->participants()->attach([$organiser->id, $player->id]);

        $soloGame = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'starts_at' => now()->addDays(4),
        ]);
        $soloGame->participants()->attach($organiser->id);

        $joinedTournament = Tournament::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'status' => 'open',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeeks(2),
            'registration_deadline' => now()->addDays(3),
        ]);
        $joinedTournament->participants()->attach($player->id, [
            'registration_date' => now(),
            'payment_status' => 'pending',
            'is_waiting' => false,
        ]);

        $organiser->createToken('phone');
        $organiser->createToken('laptop');

        $this->actingAs($organiser, 'api')->deleteJson('/api/profile')->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $organiser->id]);
        $this->assertFalse(
            Passport::token()->where('user_id', $organiser->id)->where('revoked', false)->exists()
        );

        $joinedGame->refresh();
        $this->assertNotNull($joinedGame->cancelled_at);
        $this->assertSame($player->id, $joinedGame->organiser_id);
        $this->assertDatabaseHas('game_event_participants', [
            'game_event_id' => $joinedGame->id,
            'user_id' => $player->id,
        ]);
        $this->assertDatabaseMissing('game_events', ['id' => $soloGame->id]);

        $joinedTournament->refresh();
        $this->assertSame('cancelled', $joinedTournament->status);
        $this->assertSame($player->id, $joinedTournament->organiser_id);
        $this->assertDatabaseHas('tournament_participants', [
            'tournament_id' => $joinedTournament->id,
            'user_id' => $player->id,
        ]);
    }
}
