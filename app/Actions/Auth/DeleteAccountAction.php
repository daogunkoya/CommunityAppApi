<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\GameEvent;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\GameCancelledNotification;
use App\Notifications\TournamentCancelledNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

class DeleteAccountAction
{
    public function execute(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->handleOrganisedGames($user);
            $this->handleOrganisedTournaments($user);

            if ($user->profile_picture && ! str_starts_with($user->profile_picture, 'http')) {
                Storage::disk('public')->delete($user->profile_picture);
            }

            $user->revokeAllAccessTokens();
            $user->delete();
        });
    }

    private function handleOrganisedGames(User $user): void
    {
        $games = GameEvent::query()->where('organiser_id', $user->id)->get();

        foreach ($games as $game) {
            $others = $game->participants()
                ->where('users.id', '!=', $user->id)
                ->orderBy('users.id')
                ->get();

            $isPastGame = $game->starts_at && \App\Support\EventWallClock::isPast($game->starts_at);

            if ($isPastGame) {
                // Keep historical games. Reassign so organiser_id cascade-on-delete
                // does not remove a game that has already been played.
                // Prefer confirmed participants (earliest joined first), never
                // waiting-list players when a confirmed successor exists.
                $confirmedOthers = $game->participants()
                    ->where('users.id', '!=', $user->id)
                    ->wherePivot('is_waiting', false)
                    ->orderBy('game_event_participants.id')
                    ->get();

                if ($confirmedOthers->isNotEmpty()) {
                    $game->update(['organiser_id' => $confirmedOthers->first()->id]);
                } elseif ($others->isEmpty()) {
                    $game->delete();
                } else {
                    $game->update(['organiser_id' => $others->first()->id]);
                }

                continue;
            }

            if ($others->isEmpty()) {
                $game->delete();

                continue;
            }

            $successor = $others->first();
            $game->update([
                'organiser_id' => $successor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => 'The organiser closed their account.',
            ]);

            try {
                Notification::send($others, new GameCancelledNotification($game->fresh(), 'The organiser closed their account.'));
            } catch (\Throwable $e) {
                Log::error('Game cancel notification failed: '.$e->getMessage());
            }
        }
    }

    private function handleOrganisedTournaments(User $user): void
    {
        $tournaments = Tournament::query()->where('organiser_id', $user->id)->get();

        foreach ($tournaments as $tournament) {
            $others = $tournament->participants()
                ->where('users.id', '!=', $user->id)
                ->orderBy('users.id')
                ->get();

            if ($others->isEmpty() || $tournament->status === 'draft') {
                $tournament->delete();

                continue;
            }

            $successor = $others->first();
            $tournament->update([
                'organiser_id' => $successor->id,
                'status' => 'cancelled',
                'cancellation_reason' => 'The organiser closed their account.',
                'cancelled_at' => now(),
                'registration_enabled' => false,
            ]);

            try {
                Notification::send($others, new TournamentCancelledNotification($tournament->fresh(), 'The organiser closed their account.'));
            } catch (\Throwable $e) {
                Log::error('Tournament cancel notification failed: '.$e->getMessage());
            }
        }
    }
}
