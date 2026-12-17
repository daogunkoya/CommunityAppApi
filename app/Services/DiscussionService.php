<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\DiscussionRepository;
use App\Repositories\GameEventRepository;

class DiscussionService
{
    public function __construct(
        protected DiscussionRepository $repository,
        public GameEventRepository $service
    ) {}

    public function fetchDashboardContent(): array
    {
        return [
            'discussions' => $this->repository->allWithCommentsAndLikes()->map(function ($discussion) {
                return [
                    'id' => $discussion->id,
                    'title' => $discussion->title,
                    'body' => $discussion->body,
                    'author' => $this->publicPerson($discussion->user),
                    'comments' => $discussion->comments->map(function ($comment) {
                        return [
                            'id' => $comment->id,
                            'body' => $comment->body,
                            'author' => $this->publicPerson($comment->user),
                            'created_at' => $comment->created_at?->toDateTimeString(),
                        ];
                    })->values(),
                    'created_at' => $discussion->created_at?->toDateTimeString(),
                ];
            })->values(),
            'upcoming_games' => $this->service->upcomingEventsForUser(auth()->user())->map(function ($event) {
                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'location' => $event->location,
                    'starts_at' => $event->starts_at,
                    'organiser' => $this->publicPerson($event->organiser),
                    'participants' => $event->participants->map(fn ($person) => $this->publicPerson($person))->values(),
                ];
            })->values(),
        ];
    }

    private function publicPerson(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'display_name' => $user->display_name,
            'name' => $user->display_name,
            'avatar' => $user->profile_picture,
        ];
    }
}
