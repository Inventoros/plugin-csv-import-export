<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use App\Models\User;
use App\Services\WarehouseAccessService;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;

/**
 * Server-side checks shared by the controllers and page props. Hiding a
 * button is never the control: every request goes through these.
 */
final class Access
{
    /**
     * A run of the user's organization, or 404 (another organization's run
     * does not exist for this user).
     */
    public static function run(User $user, int|string|null $id): Run
    {
        $run = is_numeric($id)
            ? Run::query()->forOrganization((int) $user->organization_id)->whereKey((int) $id)->first()
            : null;

        abort_if($run === null, 404);

        return $run;
    }

    /**
     * Whether the user may open this run: the plugin permission for its
     * direction plus the core permissions of its entity.
     */
    public static function mayView(User $user, Run $run): bool
    {
        if (! array_key_exists($run->entity, Registry::ENTITIES)) {
            return false;
        }

        $entity = Registry::get($run->entity);

        return $run->isImport()
            ? Permissions::allows($user, Permissions::IMPORT) && $entity->canImport($user)
            : (Permissions::allows($user, Permissions::EXPORT) || Permissions::allows($user, Permissions::SCHEDULE_EXPORTS)) && $entity->canExport($user);
    }

    /**
     * Whether the user may download an export's file. Locations and stock
     * levels depend on warehouse access, so a user limited to some
     * warehouses only gets files they produced themselves.
     */
    public static function mayDownload(User $user, Run $run): bool
    {
        if (! self::mayView($user, $run)) {
            return false;
        }

        if (in_array($run->entity, ['locations', 'stock_levels'], true)
            && $run->user_id !== $user->id
            && app(WarehouseAccessService::class)->isRestricted($user)) {
            return false;
        }

        return true;
    }

    public static function authorizeView(User $user, Run $run): void
    {
        abort_unless(self::mayView($user, $run), 403);
    }

    public static function authorizeImport(User $user, string $entity): void
    {
        abort_unless(
            array_key_exists($entity, Registry::ENTITIES)
            && Permissions::allows($user, Permissions::IMPORT)
            && Registry::get($entity)->canImport($user),
            403,
        );
    }

    public static function authorizeExport(User $user, string $entity, string $ability = Permissions::EXPORT): void
    {
        abort_unless(
            array_key_exists($entity, Registry::ENTITIES)
            && Permissions::allows($user, $ability)
            && Registry::get($entity)->canExport($user),
            403,
        );
    }
}
