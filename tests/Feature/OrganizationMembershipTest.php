<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Inventory\Supplier;
use App\Models\User;
use Database\Factories\SupplierFactory;
use Illuminate\Support\Facades\Auth;
use Inventoros\Plugins\CsvImportExport\Jobs\ProcessImport;
use Inventoros\Plugins\CsvImportExport\Jobs\RunExport;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

/**
 * Runs started by someone who works in the organization through a
 * membership (their home organization is another one) are processed in the
 * run's organization as that person; a user of another organization with
 * no membership still cannot own a run there.
 */
final class OrganizationMembershipTest extends TestCase
{
    private const MEMBERSHIPS = 'App\\Services\\Organizations\\OrganizationMembershipService';

    private User $secondary;

    private User $outsider;

    private int $home;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(self::MEMBERSHIPS)) {
            $this->markTestSkipped('This core has no organization memberships.');
        }

        $home = $this->makeOrganization('Globex');
        $this->home = $home->id;
        $this->secondary = $this->makeUser($home, 'admin');
        app(self::MEMBERSHIPS)->add($this->organization->fresh(), $this->secondary, 'admin');
        $this->outsider = $this->makeUser($home, 'admin');
    }

    public function test_an_export_started_by_a_member_from_another_organization_holds_this_organizations_rows(): void
    {
        SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'OURS']);
        SupplierFactory::new()->create(['organization_id' => $this->home, 'code' => 'HOME']);

        $run = $this->exportRun($this->secondary);
        (new RunExport($run->id))->handle();

        $done = $run->fresh();
        $this->assertSame(Run::STATUS_COMPLETED, $done->status, (string) $done->message);
        $this->assertSame(1, $done->total_rows, 'only the run organization\'s suppliers, not the member\'s home ones');
    }

    public function test_an_export_owned_by_a_user_of_another_organization_without_a_membership_fails(): void
    {
        $run = $this->exportRun($this->outsider);
        (new RunExport($run->id))->handle();

        $failed = $run->fresh();
        $this->assertSame(Run::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('no longer a member', (string) $failed->message);
    }

    public function test_an_import_committed_by_a_member_from_another_organization_lands_in_this_organization(): void
    {
        $run = $this->checkedImportOwnedBy($this->secondary);

        (new ProcessImport($run->id))->handle();

        $done = $run->fresh();
        $this->assertSame(Run::STATUS_COMPLETED, $done->status, (string) $done->message);
        $supplier = Supplier::withoutGlobalScopes()->where('code', 'S1')->sole();
        $this->assertSame($this->organization->id, (int) $supplier->organization_id);
    }

    public function test_an_import_owned_by_a_user_of_another_organization_without_a_membership_fails_without_touching_data(): void
    {
        $run = $this->checkedImportOwnedBy($this->outsider);

        (new ProcessImport($run->id))->handle();

        $failed = $run->fresh();
        $this->assertSame(Run::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('no longer a member', (string) $failed->message);
        $this->assertSame(0, Supplier::withoutGlobalScopes()->where('code', 'S1')->count());
    }

    private function exportRun(User $owner): Run
    {
        return Run::query()->create([
            'organization_id' => $this->organization->id,
            'user_id' => $owner->id,
            'direction' => Run::EXPORT,
            'entity' => 'suppliers',
            'format' => 'csv',
            'status' => Run::STATUS_QUEUED,
        ]);
    }

    /**
     * A checked supplier import, queued and owned by $owner, picked up by a
     * worker with nobody signed in.
     */
    private function checkedImportOwnedBy(User $owner): Run
    {
        $run = $this->uploadAndCheck($this->admin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'One']]));
        $this->assertSame(Run::STATUS_VALIDATED, $run->status, (string) $run->message);

        $run->forceFill(['status' => Run::STATUS_QUEUED, 'user_id' => $owner->id])->save();
        Auth::forgetGuards();

        return $run->fresh();
    }
}
