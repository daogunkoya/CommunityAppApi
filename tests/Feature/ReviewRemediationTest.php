<?php

use App\Models\User;
use App\Models\Tournament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Passport\Passport;

test('disabled social providers reject requests without linking an account', function (int $provider) {
    $user = User::factory()->create();
    $this->postJson('/api/auth', ['auth_type' => $provider, 'credentials' => [
        'access_token' => 'invalid', 'provider_id' => 'untrusted', 'profile' => ['email' => $user->email],
    ]])->assertStatus(422)->assertJsonPath('success', false);
    expect($user->fresh()->auth_provider_id)->not->toBe('untrusted');
})->with([3, 4]);

test('contact validates input before sending', function () {
    Mail::fake();
    $this->postJson('/api/contact', [])->assertStatus(422)->assertJsonValidationErrors(['email', 'message']);
    Mail::assertNothingSent();
});

test('contact calls transport and reports delivery failures honestly', function () {
    Mail::shouldReceive('raw')->once()->andThrow(new RuntimeException('Transport unavailable'));
    $this->postJson('/api/contact', ['name' => 'QA', 'email' => 'qa@example.com', 'category' => 'bug', 'subject' => 'Test', 'message' => 'Test message'])
        ->assertStatus(503);
});

test('contact succeeds only after transport accepts message', function () {
    Mail::shouldReceive('raw')->once()->andReturnNull();
    $this->postJson('/api/contact', ['name' => 'QA', 'email' => 'qa@example.com', 'category' => 'support', 'subject' => 'Test', 'message' => 'Test message'])
        ->assertOk()->assertJsonPath('message', 'Your message has been sent to our support team.');
});

test('password recovery does not disclose unknown accounts', function () {
    Notification::fake();
    $user = User::factory()->create();
    $known = $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk()->json();
    $unknown = $this->postJson('/api/forgot-password', ['email' => 'unknown@example.com'])->assertOk()->json();
    expect($known)->toBe($unknown);
    Notification::assertSentTo($user, \Illuminate\Auth\Notifications\ResetPassword::class);
});

test('password reset rejects invalid tokens and accepts valid one only once', function () {
    $user = User::factory()->create();
    $payload = ['email' => $user->email, 'password' => 'New-test-password-902!', 'password_confirmation' => 'New-test-password-902!', 'token' => 'invalid'];
    $this->postJson('/api/reset-password', $payload)->assertStatus(422);
    $payload['token'] = Password::createToken($user);
    $this->postJson('/api/reset-password', $payload)->assertOk();
    expect(Hash::check($payload['password'], $user->fresh()->password))->toBeTrue();
    $this->postJson('/api/reset-password', $payload)->assertStatus(422);
});

test('verification returns a usable token and rejects invalid verification', function () {
    $user = User::factory()->create(['email_verified_at' => null]);
    $token = $user->generateEmailVerificationToken();
    $this->getJson('/api/registration/verify-email?id='.$user->id.'&token=incorrect')->assertStatus(400);
    $response = $this->getJson('/api/registration/verify-email?id='.$user->id.'&token='.$token)
        ->assertOk()->assertJsonPath('verified', true);
    expect($response->json('token.accessToken'))->toBeString()->not->toBeEmpty();
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

test('terminal and draft tournaments reject registration', function (string $status) {
    $user = User::factory()->create();
    Passport::actingAs($user);
    $tournament = Tournament::factory()->create(['status' => $status, 'registration_enabled' => true, 'registration_deadline' => now()->addDay(), 'starts_at' => now()->addDays(2)]);
    $this->postJson('/api/tournaments/'.$tournament->id.'/register')->assertStatus(400);
    expect($tournament->participants()->where('user_id', $user->id)->exists())->toBeFalse();
})->with(['draft', 'cancelled', 'completed', 'rejected', 'pending_approval']);

test('tournament detail includes the current user registration state', function () {
    $user = User::factory()->create();
    Passport::actingAs($user);
    $tournament = Tournament::factory()->create();
    $this->getJson('/api/tournaments/'.$tournament->id)->assertOk()->assertJsonPath('data.user_participation.is_registered', false);
});
