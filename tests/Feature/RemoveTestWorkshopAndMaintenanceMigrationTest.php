<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Maintenance;
use App\Models\MaintenanceItem;
use App\Models\MaintenancePhoto;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WarrantyTemplate;
use App\Models\Workshop;
use App\Models\WorkshopMessageTemplate;
use App\Notifications\WorkshopRecordRegisteredNotification;
use App\Support\AppStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class RemoveTestWorkshopAndMaintenanceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'RVL-RDSL-W7';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(AppStorage::diskName());
        $this->fakeCoversDisk(AppStorage::diskName());
    }

    private function runMigration(): void
    {
        $files = glob(database_path('migrations/*_remove_test_workshop_and_test_maintenance.php')) ?: [];
        $this->assertCount(1, $files);

        /** @var Migration $migration */
        $migration = require $files[0];
        $migration->up();
    }

    private function makeTestMaintenance(?Vehicle $vehicle = null, int $kilometers = 90000): Maintenance
    {
        $vehicle ??= Vehicle::factory()->create(['current_kilometers' => $kilometers]);

        $maintenance = Maintenance::factory()->sealedByWorkshop()->create([
            'vehicle_id' => $vehicle->id,
            'kilometers' => $kilometers,
        ]);
        $maintenance->forceFill(['verification_code' => self::CODE])->saveQuietly();

        return $maintenance;
    }

    private function makeTestWorkshop(array $overrides = []): Workshop
    {
        return Workshop::factory()->create($overrides + [
            'name' => 'Oficina Teste',
            'email' => 'rilliansf@gmail.com',
        ]);
    }

    private function notificationFor(User $user, string $type, array $data): string
    {
        $id = (string) fake()->uuid();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => $type,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode($data),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_deletes_the_test_maintenance_with_children_files_and_refreshes_kilometers(): void
    {
        $vehicle = Vehicle::factory()->create(['current_kilometers' => 90000, 'odometer_at_registration' => 1000]);
        $other = Maintenance::factory()->declaredByOwner()->create(['vehicle_id' => $vehicle->id, 'kilometers' => 50000]);
        $target = $this->makeTestMaintenance($vehicle, 90000);

        $disk = AppStorage::disk();
        $disk->put('invoices/test-nota.pdf', 'pdf');
        $disk->put("maintenance-photos/{$target->id}/legacy.jpg", 'img');
        $invoice = Invoice::factory()->create(['maintenance_id' => $target->id, 'file_path' => 'invoices/test-nota.pdf']);
        $photo = MaintenancePhoto::factory()->create(['maintenance_id' => $target->id, 'path' => "maintenance-photos/{$target->id}/legacy.jpg"]);
        MaintenanceItem::factory()->create(['maintenance_id' => $target->id]);

        $related = $this->notificationFor($target->user, WorkshopRecordRegisteredNotification::class, ['maintenance_id' => $target->id]);
        $unrelated = $this->notificationFor($target->user, WorkshopRecordRegisteredNotification::class, ['maintenance_id' => $other->id]);

        $this->runMigration();

        $this->assertModelMissing($target);
        $this->assertModelMissing($invoice);
        $this->assertModelMissing($photo);
        $this->assertDatabaseCount('maintenance_items', 0);
        $this->assertDatabaseMissing('vehicle_odometer_readings', ['maintenance_id' => $target->id]);
        $this->assertModelExists($other);
        $disk->assertMissing('invoices/test-nota.pdf');
        $disk->assertMissing("maintenance-photos/{$target->id}/legacy.jpg");
        $this->assertSame(50000, $vehicle->fresh()->current_kilometers);
        $this->assertDatabaseMissing('notifications', ['id' => $related]);
        $this->assertDatabaseHas('notifications', ['id' => $unrelated]);
    }

    public function test_leaves_other_maintenances_untouched_when_the_code_differs(): void
    {
        $other = Maintenance::factory()->sealedByWorkshop()->create();
        $other->forceFill(['verification_code' => 'RVL-ABCD-EF'])->saveQuietly();

        $this->runMigration();

        $this->assertModelExists($other);
    }

    public function test_is_a_no_op_when_nothing_matches(): void
    {
        $maintenance = Maintenance::factory()->declaredByOwner()->create();
        $workshop = Workshop::factory()->create();

        $this->runMigration();

        $this->assertModelExists($maintenance);
        $this->assertModelExists($workshop);
    }

    public function test_deletes_the_workshop_keeps_the_user_and_removes_what_only_exists_for_it(): void
    {
        $workshop = $this->makeTestWorkshop(['name' => '  OFICINA teste ', 'email' => ' RillianSF@Gmail.com ']);
        $user = $workshop->user;
        $template = WorkshopMessageTemplate::factory()->forWorkshop($workshop)->create();
        $warranty = WarrantyTemplate::factory()->forWorkshop($workshop)->create();
        $workshop->update(['logo_path' => 'workshop-logos/'.$workshop->id.'_1.png']);
        AppStorage::coversDisk()->put($workshop->logo_path, 'logo');
        DB::table('features')->insert([
            ['name' => 'maintenance-photos', 'scope' => Workshop::class.'|'.$workshop->id, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'maintenance-photos', 'scope' => Workshop::class.'|999999', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $logoPath = $workshop->logo_path;

        $this->runMigration();

        $this->assertModelMissing($workshop);
        $this->assertModelMissing($template);
        $this->assertModelMissing($warranty);
        $this->assertModelExists($user);
        $this->assertSame('workshop', $user->fresh()->user_type);
        AppStorage::coversDisk()->assertMissing($logoPath);
        $this->assertDatabaseCount('features', 1);
    }

    public function test_leaves_other_workshops_untouched(): void
    {
        $sameNameOtherEmail = $this->makeTestWorkshop(['email' => 'outra@example.com']);
        $sameEmailOtherName = $this->makeTestWorkshop(['name' => 'Oficina Real']);

        $this->runMigration();

        $this->assertModelExists($sameNameOtherEmail);
        $this->assertModelExists($sameEmailOtherName);
    }

    public function test_throws_when_more_than_one_workshop_matches(): void
    {
        $first = $this->makeTestWorkshop();
        $second = $this->makeTestWorkshop();

        try {
            $this->runMigration();
            $this->fail('A migração devia abortar.');
        } catch (RuntimeException) {
            $this->assertModelExists($first);
            $this->assertModelExists($second);
        }
    }

    public function test_throws_and_deletes_nothing_when_the_workshop_has_history(): void
    {
        $workshop = $this->makeTestWorkshop();
        $maintenance = Maintenance::factory()->create(['workshop_id' => $workshop->id]);
        $target = $this->makeTestMaintenance();

        try {
            $this->runMigration();
            $this->fail('A migração devia abortar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('maintenances (autora ou citada): 1', $e->getMessage());
        }

        $this->assertModelExists($workshop);
        $this->assertModelExists($maintenance);
        $this->assertModelExists($target);
    }

    public function test_the_test_maintenance_of_the_workshop_does_not_count_as_history(): void
    {
        $workshop = $this->makeTestWorkshop();
        $target = Maintenance::factory()->sealedByWorkshop()->create(['workshop_id' => $workshop->id]);
        $target->forceFill(['verification_code' => self::CODE])->saveQuietly();

        $this->runMigration();

        $this->assertModelMissing($target);
        $this->assertModelMissing($workshop);
    }

    public function test_down_does_nothing(): void
    {
        $workshop = $this->makeTestWorkshop();
        $files = glob(database_path('migrations/*_remove_test_workshop_and_test_maintenance.php')) ?: [];

        /** @var Migration $migration */
        $migration = require $files[0];
        $migration->down();

        $this->assertModelExists($workshop);
    }
}
