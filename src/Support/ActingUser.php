<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Runs queued work as the person who started it, so the core's activity
 * log, observers and hooks attribute every change to them (and the core's
 * organization scope applies to their organization). The previous user, if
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

        $guard->setUser($user);

        try {
            return $work();
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }
}
