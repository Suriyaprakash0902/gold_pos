<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
 | Housekeeping. Runs as the restricted app role with platform context so RLS still applies
 | (only these narrowly scoped statements run cross-tenant).
 */
Schedule::call(function () {
    DB::statement("SELECT set_config('app.platform', 'on', false)");
    try {
        // Unused discount / rate tokens and stale requests expire.
        DB::table('approval_requests')->where('status', 'pending')->whereNotNull('expires_at')->where('expires_at', '<', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);
        // Idempotency keys are only needed for retry windows.
        DB::table('idempotency_keys')->where('created_at', '<', now()->subDays(7))->delete();
        // Old notifications.
        DB::table('notifications')->whereNotNull('read_at')->where('created_at', '<', now()->subDays(90))->delete();
    } finally {
        DB::statement("SELECT set_config('app.platform', 'off', false)");
    }
})->hourly()->name('housekeeping')->withoutOverlapping();

Schedule::command('queue:prune-failed --hours=720')->daily();
Schedule::command('queue:prune-batches --hours=168')->daily();
