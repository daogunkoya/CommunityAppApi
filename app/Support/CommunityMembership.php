<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;

class CommunityMembership
{
    public static function isMember(User $user, int $communityId): bool
    {
        return $user->communities()
            ->where('communities.id', $communityId)
            ->wherePivot('is_active', true)
            ->exists();
    }

    public static function ensureMember(User $user, Community $community): void
    {
        if (self::isMember($user, (int) $community->id)) {
            return;
        }

        $existing = $user->communities()->where('communities.id', $community->id)->first();
        if ($existing) {
            $user->communities()->updateExistingPivot($community->id, [
                'is_active' => true,
            ]);

            return;
        }

        $hasPrimary = $user->communities()->wherePivot('is_primary', true)->exists();
        $user->communities()->attach($community->id, [
            'is_primary' => ! $hasPrimary,
            'is_active' => true,
            'joined_at' => now(),
        ]);
    }

    public static function canAccessConversation(User $user, Conversation $conversation): bool
    {
        if ($conversation->type !== 'community') {
            return true;
        }

        if (! $conversation->context_id) {
            return false;
        }

        return self::isMember($user, (int) $conversation->context_id);
    }
}
