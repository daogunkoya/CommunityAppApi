<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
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

        $tournaments = DB::table('tournaments')->select('id', 'organiser_id')->orderBy('id')->get();

        foreach ($tournaments as $tournament) {
            $alreadyMarked = DB::table('conversations')
                ->where('type', 'tournament')
                ->where('context_id', $tournament->id)
                ->exists();

            if ($alreadyMarked) {
                continue;
            }

            $candidates = DB::table('conversations')
                ->where('type', 'group')
                ->where('context_id', $tournament->id)
                ->where('name', 'like', '% - Tournament Chat')
                ->orderBy('id')
                ->get();

            $chosenId = null;
            foreach ($candidates as $candidate) {
                $organiserInChat = Schema::hasTable('conversation_participants')
                    && DB::table('conversation_participants')
                        ->where('conversation_id', $candidate->id)
                        ->where('user_id', $tournament->organiser_id)
                        ->exists();

                if ($organiserInChat) {
                    $chosenId = $candidate->id;
                    break;
                }
            }

            if ($chosenId === null && $candidates->isNotEmpty()) {
                $chosenId = $candidates->first()->id;
            }

            if ($chosenId !== null) {
                DB::table('conversations')->where('id', $chosenId)->update([
                    'type' => 'tournament',
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Restore the previous group-chat marker. No rows are deleted.
     */
    public function down(): void
    {
        if (! Schema::hasTable('conversations')) {
            return;
        }

        DB::table('conversations')
            ->where('type', 'tournament')
            ->update([
                'type' => 'group',
                'updated_at' => now(),
            ]);
    }
};
