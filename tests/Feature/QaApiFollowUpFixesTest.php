<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\GameEvent;
use App\Models\GameType;
use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\GameCancelledNotification;
use App\Services\Auth\Providers\GoogleAuthAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QaApiFollowUpFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_game_detail_includes_game_type_id_and_nested_game_type(): void
    {
        $viewer = User::factory()->create();
        $organiser = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Padel']);

        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'organiser_id' => $organiser->id,
            'title' => 'Evening Padel',
            'starts_at' => now()->addDays(2),
        ]);

        $this->actingAs($viewer, 'api')
            ->getJson("/api/events/{$game->id}")
            ->assertOk()
            ->assertJsonPath('data.sport', 'Padel')
            ->assertJsonPath('data.game_type_id', $type->id)
            ->assertJsonPath('data.game_type.id', $type->id)
            ->assertJsonPath('data.game_type.name', 'Padel')
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.is_cancelled', false)
            ->assertJsonPath('data.cancelled_at', null)
            ->assertJsonPath('data.cancellation_reason', null)
            ->assertJsonPath('data.user_participation.can_join', true);
    }

    public function test_delete_device_token_removes_one_or_all_of_the_users_rows(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        UserDevice::create([
            'user_id' => $user->id,
            'expo_push_token' => 'ExponentPushToken[user-phone]',
            'platform' => 'ios',
            'is_active' => true,
        ]);
        UserDevice::create([
            'user_id' => $user->id,
            'expo_push_token' => 'ExponentPushToken[user-tablet]',
            'platform' => 'android',
            'is_active' => true,
        ]);
        UserDevice::create([
            'user_id' => $other->id,
            'expo_push_token' => 'ExponentPushToken[other-phone]',
            'platform' => 'ios',
            'is_active' => true,
        ]);

        $this->actingAs($user, 'api')
            ->deleteJson('/api/user/device-token', [
                'expo_push_token' => 'ExponentPushToken[other-phone]',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('user_devices', [
            'expo_push_token' => 'ExponentPushToken[other-phone]',
            'user_id' => $other->id,
        ]);
        $this->assertDatabaseHas('user_devices', [
            'expo_push_token' => 'ExponentPushToken[user-phone]',
            'user_id' => $user->id,
        ]);

        $this->actingAs($user, 'api')
            ->deleteJson('/api/user/device-token', [
                'expo_push_token' => 'ExponentPushToken[user-phone]',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('user_devices', [
            'expo_push_token' => 'ExponentPushToken[user-phone]',
        ]);
        $this->assertDatabaseHas('user_devices', [
            'expo_push_token' => 'ExponentPushToken[user-tablet]',
        ]);

        $this->actingAs($user, 'api')
            ->deleteJson('/api/user/device-token')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('user_devices', ['user_id' => $user->id]);
        $this->assertDatabaseHas('user_devices', [
            'expo_push_token' => 'ExponentPushToken[other-phone]',
            'user_id' => $other->id,
        ]);

        $this->actingAs($user, 'api')
            ->deleteJson('/api/user/device-token')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_registering_an_existing_device_token_reassigns_it_to_the_new_user(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $token = 'ExponentPushToken[shared-phone]';

        $this->actingAs($first, 'api')
            ->postJson('/api/user/device-token', [
                'expo_push_token' => $token,
                'platform' => 'ios',
                'device_model' => 'iPhone',
            ])
            ->assertOk();

        $this->actingAs($second, 'api')
            ->postJson('/api/user/device-token', [
                'expo_push_token' => $token,
                'platform' => 'ios',
                'device_model' => 'iPhone',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(1, UserDevice::where('expo_push_token', $token)->count());
        $this->assertDatabaseHas('user_devices', [
            'expo_push_token' => $token,
            'user_id' => $second->id,
        ]);
        $this->assertDatabaseMissing('user_devices', [
            'expo_push_token' => $token,
            'user_id' => $first->id,
        ]);
    }

    public function test_game_cancelled_notification_payload_explains_the_game_and_links_to_it(): void
    {
        $player = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $game = GameEvent::factory()->create([
            'game_type_id' => $type->id,
            'title' => 'Sunday Hit',
            'starts_at' => now()->addDays(2),
        ]);

        $player->notify(new GameCancelledNotification($game, 'Venue closed'));

        $stored = $player->notifications()->first();
        $this->assertNotNull($stored);
        $this->assertSame('game_cancelled', $stored->data['type']);
        $this->assertSame($game->id, $stored->data['game_event_id']);
        $this->assertSame($game->id, $stored->data['game_id']);
        $this->assertSame('Sunday Hit', $stored->data['title']);
        $this->assertSame('Venue closed', $stored->data['reason']);
        $this->assertSame('Sunday Hit was cancelled. Venue closed', $stored->data['body']);
        $this->assertSame('/game/'.$game->id, $stored->data['url']);

        $payload = (new GameCancelledNotification($game, 'The organiser closed their account.'))->toArray($player);
        $this->assertSame('game_cancelled', $payload['type']);
        $this->assertSame($game->id, $payload['game_id']);
        $this->assertSame('Sunday Hit was cancelled because the organiser deleted their account.', $payload['body']);
        $this->assertSame('/game/'.$game->id, $payload['url']);
    }

    public function test_creating_or_joining_a_game_does_not_auto_join_the_community(): void
    {
        Notification::fake();

        $organiser = User::factory()->create();
        $joiner = User::factory()->create();
        $type = GameType::factory()->create(['name' => 'Tennis']);
        $community = Community::factory()->create([
            'name' => 'Camden QA',
            'city' => 'London',
            'state' => 'England',
            'country' => 'UK',
        ]);
        $communityChat = Conversation::create([
            'type' => 'community',
            'name' => 'Camden QA - Community Chat',
            'context_id' => $community->id,
        ]);

        $created = $this->actingAs($organiser, 'api')->postJson('/api/events', [
            'title' => 'Camden Tennis',
            'game_type_id' => $type->id,
            'location' => 'Regents Park',
            'community_name' => 'Camden QA',
            'city' => 'London',
            'state' => 'England',
            'country' => 'UK',
            'starts_at' => now()->addDays(3)->toDateTimeString(),
            'skill_level' => 1,
        ]);
        $created->assertCreated();
        $gameId = $created->json('data.id');

        $this->assertDatabaseMissing('user_communities', [
            'user_id' => $organiser->id,
            'community_id' => $community->id,
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $communityChat->id,
            'type' => 'community',
            'context_id' => $community->id,
        ]);
        $this->assertSame(1, Conversation::where('type', 'community')
            ->where('context_id', $community->id)
            ->count());
        $this->assertDatabaseMissing('conversation_participants', [
            'conversation_id' => $communityChat->id,
            'user_id' => $organiser->id,
        ]);

        $joined = $this->actingAs($joiner, 'api')->postJson("/api/events/{$gameId}/join");
        $joined->assertOk()->assertJsonPath('success', true);
        $conversationId = $joined->json('data.conversation_id');
        $this->assertNotNull($conversationId);

        $this->assertDatabaseMissing('user_communities', [
            'user_id' => $joiner->id,
            'community_id' => $community->id,
        ]);
        $this->assertDatabaseHas('game_event_participants', [
            'game_event_id' => $gameId,
            'user_id' => $joiner->id,
        ]);

        $this->actingAs($joiner, 'api')
            ->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk();
        $this->actingAs($joiner, 'api')
            ->postJson("/api/conversations/{$conversationId}/messages", [
                'content' => 'See you on court',
            ])
            ->assertOk();
        $this->actingAs($organiser, 'api')
            ->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk();

        $this->actingAs($joiner, 'api')
            ->getJson("/api/conversations/{$communityChat->id}/messages")
            ->assertNotFound();
        $this->actingAs($organiser, 'api')
            ->postJson('/api/conversations', [
                'type' => 'community',
                'name' => 'Camden QA - Community Chat',
                'context_id' => $community->id,
            ])
            ->assertForbidden();
    }

    public function test_community_chat_without_a_community_id_is_limited_to_existing_participants(): void
    {
        $participant = User::factory()->create();
        $outsider = User::factory()->create();

        $chat = Conversation::create([
            'type' => 'community',
            'name' => 'Orphaned Community Chat',
            'context_id' => null,
        ]);
        $chat->participants()->attach($participant->id);

        $this->actingAs($participant, 'api')
            ->getJson("/api/conversations/{$chat->id}/messages")
            ->assertOk();
        $this->actingAs($participant, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", [
                'content' => 'Still here',
            ])
            ->assertOk();

        $listed = $this->actingAs($participant, 'api')->getJson('/api/conversations');
        $listed->assertOk();
        $this->assertTrue(
            collect($listed->json('data'))->contains(fn ($row) => $row['id'] === $chat->id)
        );

        $this->actingAs($outsider, 'api')
            ->getJson("/api/conversations/{$chat->id}/messages")
            ->assertNotFound();
        $this->actingAs($outsider, 'api')
            ->postJson("/api/conversations/{$chat->id}/messages", [
                'content' => 'Let me in',
            ])
            ->assertNotFound();

        $outsiderList = $this->actingAs($outsider, 'api')->getJson('/api/conversations');
        $outsiderList->assertOk();
        $this->assertFalse(
            collect($outsiderList->json('data'))->contains(fn ($row) => $row['id'] === $chat->id)
        );
    }

    public function test_google_sign_in_auth_type_2_and_callback_still_require_13_plus_for_new_accounts(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.ios_client_id' => null,
            'services.google.android_client_id' => null,
            'app.accept_demo_auth_tokens' => false,
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'aud' => 'test-client-id',
                'sub' => 'google-qa-followup',
                'email' => 'qa.followup.google@example.com',
                'email_verified' => true,
            ], 200),
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'google-access-token',
                'token_type' => 'Bearer',
            ], 200),
            'https://www.googleapis.com/oauth2/v2/userinfo' => Http::response([
                'id' => 'google-qa-followup-callback',
                'email' => 'qa.followup.callback@example.com',
                'given_name' => 'Callback',
                'family_name' => 'Player',
                'verified_email' => true,
            ], 200),
        ]);

        $payload = base64_encode(json_encode([
            'sub' => 'google-qa-followup',
            'email' => 'qa.followup.google@example.com',
            'email_verified' => true,
            'given_name' => 'Qa',
            'family_name' => 'Followup',
        ]));

        $googleCredentials = [
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-qa-followup',
            'profile' => [
                'email' => 'qa.followup.google@example.com',
                'first_name' => 'Qa',
                'last_name' => 'Followup',
            ],
        ];

        $this->postJson('/api/auth', [
            'auth_type' => 2,
            'credentials' => $googleCredentials,
        ])->assertStatus(422)
            ->assertJsonPath('requires_date_of_birth', true);
        $this->assertDatabaseMissing('users', ['email' => 'qa.followup.google@example.com']);

        $tooYoung = (new GoogleAuthAdapter)->authenticate([
            'access_token' => 'header.'.$payload.'.signature',
            'provider_id' => 'google-qa-followup',
            'date_of_birth' => now()->subYears(12)->format('Y-m-d'),
        ]);
        $this->assertFalse($tooYoung->isSuccessful());
        $this->assertSame(422, $tooYoung->getStatus());

        $created = $this->postJson('/api/auth', [
            'auth_type' => 2,
            'credentials' => array_merge($googleCredentials, [
                'date_of_birth' => now()->subYears(13)->format('Y-m-d'),
            ]),
        ]);
        $created->assertOk()->assertJsonPath('success', true);
        $this->assertNotEmpty($created->json('data.token.accessToken') ?? $created->json('data.token'));
        $this->assertDatabaseHas('users', ['email' => 'qa.followup.google@example.com']);

        $this->postJson('/api/auth/google/callback', [
            'code' => 'valid-looking-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
        ])->assertStatus(422)
            ->assertJsonPath('requires_date_of_birth', true);
        $this->assertDatabaseMissing('users', ['email' => 'qa.followup.callback@example.com']);

        $callback = $this->postJson('/api/auth/google/callback', [
            'code' => 'valid-looking-code',
            'redirect_uri' => 'https://matchgrinder.com/auth/google/callback',
            'date_of_birth' => now()->subYears(13)->format('Y-m-d'),
        ]);
        $callback->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('users', ['email' => 'qa.followup.callback@example.com']);
    }
}
