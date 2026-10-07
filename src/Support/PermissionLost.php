<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use App\Models\User;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use RuntimeException;

/**
 * The person a run belongs to can no longer do what it does: their account
 * was removed, moved to another organization, or lost a permission between
 * starting the run and the worker picking it up. Queued work re-checks this
 * before touching anything.
 */
final class PermissionLost extends RuntimeException
{
    public static function importer(Run $run): User
    {
        $user = self::owner($run);

        if (! Permissions::allows($user, Permissions::IMPORT) || ! Registry::get($run->entity)->canImport($user)) {
            throw new self('The person who started this import no longer has permission to import '.str_replace('_', ' ', $run->entity).'.');
        }

        return $user;
    }

    public static function exporter(Run $run): User
    {
        $user = self::owner($run);
        $ability = $run->schedule_id === null ? Permissions::EXPORT : Permissions::SCHEDULE_EXPORTS;

        if (! Permissions::allows($user, $ability) || ! Registry::get($run->entity)->canExport($user)) {
            throw new self('The person who started this export no longer has permission to export '.str_replace('_', ' ', $run->entity).'.');
        }

        return $user;
    }

    private static function owner(Run $run): User
    {
        // Working in the run's organization (with their role there), which
        // need not be their home organization.
        $user = Members::userIn($run->user_id, (int) $run->organization_id);

        if ($user === null) {
            throw new self('The person who started this run is no longer a member of the organization.');
        }

        return $user;
    }
}
