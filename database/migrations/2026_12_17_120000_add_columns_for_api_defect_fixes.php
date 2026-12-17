<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            $this->remember('discussions.game_event_id');
        }

        if (! Schema::hasColumn('game_events', 'title')) {
            Schema::table('game_events', function (Blueprint $table) {
                $table->string('title')->nullable();
            });
            $this->remember('game_events.title');
        }

        if (! Schema::hasColumn('tournaments', 'cancellation_reason')) {
            Schema::table('tournaments', function (Blueprint $table) {
                $table->text('cancellation_reason')->nullable();
                $table->timestamp('cancelled_at')->nullable();
            });
            $this->remember('tournaments.cancellation_reason');
            $this->remember('tournaments.cancelled_at');
        }

        if (Schema::hasTable('reports') && ! Schema::hasColumn('reports', 'resolved_at')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->timestamp('resolved_at')->nullable();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            });
            $this->remember('reports.resolved_at');
            $this->remember('reports.resolved_by');
        }
    }

    public function down(): void
    {
        $added = Schema::hasTable('schema_change_log')
            ? DB::table('schema_change_log')->where('migration', $this->name())->pluck('column_key')->all()
            : [];

        if (in_array('reports.resolved_by', $added, true) && Schema::hasColumn('reports', 'resolved_by')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->dropConstrainedForeignId('resolved_by');
            });
        }

        if (in_array('reports.resolved_at', $added, true) && Schema::hasColumn('reports', 'resolved_at')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->dropColumn('resolved_at');
            });
        }

        $tournamentColumns = array_values(array_filter([
            in_array('tournaments.cancellation_reason', $added, true) ? 'cancellation_reason' : null,
            in_array('tournaments.cancelled_at', $added, true) ? 'cancelled_at' : null,
        ]));
        if ($tournamentColumns !== []) {
            Schema::table('tournaments', function (Blueprint $table) use ($tournamentColumns) {
                $table->dropColumn($tournamentColumns);
            });
        }

        if (in_array('game_events.title', $added, true) && Schema::hasColumn('game_events', 'title')) {
            Schema::table('game_events', function (Blueprint $table) {
                $table->dropColumn('title');
            });
        }

        if (in_array('discussions.game_event_id', $added, true) && Schema::hasColumn('discussions', 'game_event_id')) {
            Schema::table('discussions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('game_event_id');
            });
        }

        if (Schema::hasTable('schema_change_log')) {
            DB::table('schema_change_log')->where('migration', $this->name())->delete();
            if (DB::table('schema_change_log')->count() === 0) {
                Schema::drop('schema_change_log');
            }
        }
    }

    private function name(): string
    {
        return '2026_12_17_120000_add_columns_for_api_defect_fixes';
    }

    private function remember(string $columnKey): void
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
            'column_key' => $columnKey,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
