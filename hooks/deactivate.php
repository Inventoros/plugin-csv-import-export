<?php

/**
 * Runs on deactivation, and before every update. Keeps every row: a
 * deactivated plugin may come back, and an update must find its data.
 */

use Illuminate\Support\Facades\Log;

// Queued imports and exports of a deactivated plugin fail safely (their job
// class is no longer loaded) and can be started again after reactivation.
// Templates, run history, schedules and files are kept.
Log::info('CSV Import/Export plugin deactivated; its data is kept until the plugin is deleted.');
