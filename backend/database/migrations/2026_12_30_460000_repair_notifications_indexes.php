<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('notifications'))
            ->pluck('name')
            ->all();

        $addReadAtIndex = Schema::hasColumn('notifications', 'read_at')
            && ! in_array('notifications_read_at_index', $indexes, true);

        $hasOwnerColumns = Schema::hasColumn('notifications', 'notifiable_type')
            && Schema::hasColumn('notifications', 'notifiable_id')
            && Schema::hasColumn('notifications', 'created_at');
        $addOwnerIndex = $hasOwnerColumns
            && ! in_array('notifications_owner_created_idx', $indexes, true);

        if ($addReadAtIndex || $addOwnerIndex) {
            Schema::table('notifications', function (Blueprint $table) use ($addReadAtIndex, $addOwnerIndex): void {
                if ($addReadAtIndex) {
                    $table->index('read_at', 'notifications_read_at_index');
                }

                if ($addOwnerIndex) {
                    $table->index(
                        ['notifiable_type', 'notifiable_id', 'created_at'],
                        'notifications_owner_created_idx'
                    );
                }
            });
        }
    }

    public function down(): void
    {
        // Keep notification indexes in place: this table may be shared by other modules.
    }
};
