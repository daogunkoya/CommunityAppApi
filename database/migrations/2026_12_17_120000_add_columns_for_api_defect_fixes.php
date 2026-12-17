<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive columns only. Nothing is dropped or rewritten.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('discussions', 'game_event_id')) {
            Schema::table('discussions', function (Blueprint $table) {
                $table->foreignId('game_event_id')->nullable()->constrained('game_events')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('game_events', 'title')) {
            Schema::table('game_events', function (Blueprint $table) {
                $table->string('title')->nullable();
            });
        }

        if (! Schema::hasColumn('tournaments', 'cancellation_reason')) {
            Schema::table('tournaments', function (Blueprint $table) {
                $table->text('cancellation_reason')->nullable();
                $table->timestamp('cancelled_at')->nullable();
            });
        }

        if (Schema::hasTable('reports') && ! Schema::hasColumn('reports', 'resolved_at')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->timestamp('resolved_at')->nullable();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('reports', 'resolved_by')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->dropConstrainedForeignId('resolved_by');
                $table->dropColumn('resolved_at');
            });
        }

        if (Schema::hasColumn('tournaments', 'cancellation_reason')) {
            Schema::table('tournaments', function (Blueprint $table) {
                $table->dropColumn(['cancellation_reason', 'cancelled_at']);
            });
        }

        if (Schema::hasColumn('game_events', 'title')) {
            Schema::table('game_events', function (Blueprint $table) {
                $table->dropColumn('title');
            });
        }

        if (Schema::hasColumn('discussions', 'game_event_id')) {
            Schema::table('discussions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('game_event_id');
            });
        }
    }
};
