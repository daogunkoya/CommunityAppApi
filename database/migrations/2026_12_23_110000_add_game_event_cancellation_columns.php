<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_events', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('game_events', function (Blueprint $table) {
            $columns = array_values(array_filter([
                Schema::hasColumn('game_events', 'cancelled_at') ? 'cancelled_at' : null,
                Schema::hasColumn('game_events', 'cancellation_reason') ? 'cancellation_reason' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
