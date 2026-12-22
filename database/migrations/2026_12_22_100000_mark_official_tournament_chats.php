<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retag existing official tournament chats. The conversations.type enum
     * already includes tournament, so this only updates rows.
     */
    public function up(): void
    {
        if (! Schema::hasTable('tournaments') || ! Schema::hasTable('conversations')) {
            return;
        }

        $tournaments = DB::table('tournaments')->select('id', 'name', 'organiser_id')->orderBy('id')->get();

        foreach ($tournaments as $tournament) {
            $alreadyMarked = DB::table('conversations')
                ->where('type', 'tournament')
                ->where('context_id', $tournament->id)
                ->exists();

            if ($alreadyMarked) {
                continue;
            }

            $expectedName = $tournament->name.' - Tournament Chat';
            $matches = [];

            $candidates = DB::table('conversations')
                ->where('type', 'group')
                ->where('context_id', $tournament->id)
                ->where('name', $expectedName)
                ->orderBy('id')
                ->get();

            foreach ($candidates as $candidate) {
                $organiserInChat = Schema::hasTable('conversation_participants')
                    && DB::table('conversation_participants')
                        ->where('conversation_id', $candidate->id)
                        ->where('user_id', $tournament->organiser_id)
                        ->exists();

                if ($organiserInChat) {
                    $matches[] = $candidate->id;
                }
            }

            if (count($matches) !== 1) {
                $hasRelatedGroupChat = DB::table('conversations')
                    ->where('type', 'group')
                    ->where('context_id', $tournament->id)
                    ->exists();

                if ($hasRelatedGroupChat || count($matches) > 1) {
                    Log::warning('Skipped tournament chat retag for manual review', [
                        'tournament_id' => $tournament->id,
                        'match_count' => count($matches),
                    ]);
                }

                continue;
            }

            $conversationId = $matches[0];
            DB::table('conversations')->where('id', $conversationId)->update([
                'type' => 'tournament',
                'updated_at' => now(),
            ]);
            $this->remember($conversationId);
        }
    }

    /**
     * Revert only the conversation rows that up() retagged. No rows are deleted.
     */
    public function down(): void
    {
        if (! Schema::hasTable('conversations') || ! Schema::hasTable('schema_change_log')) {
            return;
        }

        $conversationIds = DB::table('schema_change_log')
            ->where('migration', $this->name())
            ->pluck('column_key')
            ->map(function ($columnKey) {
                if (! is_string($columnKey) || ! str_starts_with($columnKey, 'conversations.')) {
                    return null;
                }

                return (int) substr($columnKey, strlen('conversations.'));
            })
            ->filter()
            ->values()
            ->all();

        if ($conversationIds !== []) {
            DB::table('conversations')
                ->whereIn('id', $conversationIds)
                ->where('type', 'tournament')
                ->update([
                    'type' => 'group',
                    'updated_at' => now(),
                ]);
        }

        DB::table('schema_change_log')->where('migration', $this->name())->delete();
        if (DB::table('schema_change_log')->count() === 0) {
            Schema::drop('schema_change_log');
        }
    }

    private function name(): string
    {
        return '2026_12_22_100000_mark_official_tournament_chats';
    }

    private function remember(int $conversationId): void
    {
        if (! Schema::hasTable('schema_change_log')) {
            Schema::create('schema_change_log', function (Blueprint $table) {
                $table->id();
                $table->string('migration');
                $table->string('column_key')->unique();
                $table->timestamps();
            });
        }

        DB::table('schema_change_log')->insertOrIgnore([
            'migration' => $this->name(),
            'column_key' => 'conversations.'.$conversationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
