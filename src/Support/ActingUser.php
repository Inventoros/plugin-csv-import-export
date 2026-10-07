<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Runs queued work as the person who started it, so the core's activity
 * log, observers and hooks attribute every change to them, inside the
 * organization $user works in (PermissionLost loads them into the run's
 * organization, which need not be their home one). The previous user, if
 * any, is restored afterwards.
 */
final class ActingUser
{
    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function run(User $user, callable $work): mixed
    {
        $guard = Auth::guard();
        $previous = $guard->user();

        // A clone: signing in outside a web request puts that instance back
        // in its home organization, and $user must stay where it works.
        $guard->setUser(clone $user);

        try {
            return Members::runAs($user, (int) $user->organization_id, fn () => $work());
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }
}
