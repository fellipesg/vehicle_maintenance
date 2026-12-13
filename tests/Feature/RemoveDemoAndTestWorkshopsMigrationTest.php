<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Maintenance;
use App\Models\MaintenanceItem;
use App\Models\MaintenancePhoto;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\WarrantyTemplate;
use App\Models\Workshop;
use App\Models\WorkshopMessageDispatch;
use App\Models\WorkshopMessageTemplate;
use App\Notifications\WorkshopRecordRegisteredNotification;
use App\Support\AppStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class RemoveDemoAndTestWorkshopsMigrationTest extends TestCase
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
        $files = glob(database_path('migrations/*_remove_demo_and_test_workshops.php')) ?: [];
        $this->assertCount(1, $files);

        /** @var Migration $migration */
        $migration = require $files[0];
        $migration->up();
    }

    private function makeTestWorkshop(array $overrides = []): Workshop
    {
        return Workshop::factory()->create($overrides + [
            'name' => 'Oficina Teste',
            'email' => 'rilliansf@gmail.com',
        ]);
    }

    private function makeDemoWorkshop(string $name, array $overrides = []): Workshop
    {
        return Workshop::factory()->create($overrides + [
            'name' => $name,
            'street' => 'Rua Demonstração',
            'number' => '100',
            'neighborhood' => 'Centro',
            'city' => 'Londrina',
            'state' => 'PR',
            'cnpj' => null,
        ]);
    }

    private function vehicleAt(int $kilometers): Vehicle
    {
        return Vehicle::factory()->create(['current_kilometers' => $kilometers, 'odometer_at_registration' => 1000]);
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

    public function test_deletes_the_coded_maintenance_with_children_files_notifications_and_refreshes_kilometers(): void
    {
        $vehicle = $this->vehicleAt(90000);
        $other = Maintenance::factory()->declaredByOwner()->create(['vehicle_id' => $vehicle->id, 'kilometers' => 50000]);
        $target = Maintenance::factory()->sealedByWorkshop()->create(['vehicle_id' => $vehicle->id, 'kilometers' => 90000]);
        $target->forceFill(['verification_code' => self::CODE])->saveQuietly();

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
        $this->assertModelExists($other);
        $disk->assertMissing('invoices/test-nota.pdf');
        $disk->assertMissing("maintenance-photos/{$target->id}/legacy.jpg");
        $this->assertSame(50000, $vehicle->fresh()->current_kilometers);
        $this->assertDatabaseMissing('notifications', ['id' => $related]);
        $this->assertDatabaseHas('notifications', ['id' => $unrelated]);
    }

    public function test_is_a_no_op_when_nothing_matches(): void
    {
        $maintenance = Maintenance::factory()->declaredByOwner()->create();
        $workshop = Workshop::factory()->create();

        $this->runMigration();

        $this->assertModelExists($maintenance);
        $this->assertModelExists($workshop);
    }

    public function test_deletes_all_four_workshops_and_their_maintenances_across_the_three_columns(): void
    {
        $workshops = [
            $this->makeTestWorkshop(['name' => '  OFICINA teste ', 'email' => ' RillianSF@Gmail.com ']),
            $this->makeDemoWorkshop('Mercedes-Benz DIVESA Londrina'),
            $this->makeDemoWorkshop('Oficina Exemplo RevisaLog'),
            $this->makeDemoWorkshop('Premium Motors Centro'),
        ];
        $users = collect($workshops)->map->user;
        $realWorkshop = Workshop::factory()->create();

        $vehicleA = $this->vehicleAt(90000);
        $vehicleB = $this->vehicleAt(70000);
        $keep = Maintenance::factory()->declaredByOwner()->create(['vehicle_id' => $vehicleA->id, 'kilometers' => 40000]);
        $byAuthor = Maintenance::factory()->create(['vehicle_id' => $vehicleA->id, 'kilometers' => 90000, 'workshop_id' => $workshops[1]->id]);
        $bySeal = Maintenance::factory()->declaredByOwner()->create(['vehicle_id' => $vehicleB->id, 'kilometers' => 70000]);
        $bySeal->forceFill(['verified_workshop_id' => $workshops[2]->id])->saveQuietly();
        $byRejection = Maintenance::factory()->declaredByOwner()->create(['vehicle_id' => $vehicleB->id, 'kilometers' => 60000]);
        $byRejection->forceFill(['rejected_workshop_id' => $workshops[3]->id])->saveQuietly();
        $realOne = Maintenance::factory()->create(['vehicle_id' => $vehicleB->id, 'kilometers' => 20000, 'workshop_id' => $realWorkshop->id]);

        $template = WorkshopMessageTemplate::factory()->forWorkshop($workshops[0])->create();
        $warranty = WarrantyTemplate::factory()->forWorkshop($workshops[1])->create();
        $logo = 'workshop-logos/'.$workshops[3]->id.'_1.png';
        $workshops[3]->update(['logo_path' => $logo]);
        AppStorage::coversDisk()->put($logo, 'logo');
        DB::table('features')->insert([
            ['name' => 'maintenance-photos', 'scope' => Workshop::class.'|'.$workshops[0]->id, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'maintenance-photos', 'scope' => Workshop::class.'|'.$realWorkshop->id, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->runMigration();

        foreach ($workshops as $workshop) {
            $this->assertModelMissing($workshop);
        }
        foreach ($users as $user) {
            $this->assertModelExists($user);
            $this->assertSame('workshop', $user->fresh()->user_type);
        }
        foreach ([$byAuthor, $bySeal, $byRejection] as $maintenance) {
            $this->assertModelMissing($maintenance);
        }
        $this->assertModelExists($keep);
        $this->assertModelExists($realOne);
        $this->assertModelExists($realWorkshop);
        $this->assertModelMissing($template);
        $this->assertModelMissing($warranty);
        $this->assertModelExists($vehicleA->fresh());
        $this->assertModelExists($vehicleB->fresh());
        $this->assertSame(40000, $vehicleA->fresh()->current_kilometers);
        $this->assertSame(20000, $vehicleB->fresh()->current_kilometers);
        AppStorage::coversDisk()->assertMissing($logo);
        $this->assertDatabaseCount('features', 1);
    }

    public function test_deletes_inspections_with_their_report_and_the_odometer_readings(): void
    {
        $workshop = $this->makeDemoWorkshop('Oficina Exemplo RevisaLog');
        $vehicle = $this->vehicleAt(90000);
        $report = 'inspection-reports/laudo.pdf';
        AppStorage::diskForPath($report)->put($report, 'pdf');
        $inspection = VehicleInspection::factory()->create([
            'vehicle_id' => $vehicle->id,
            'workshop_id' => $workshop->id,
            'odometer_km' => 90000,
        ]);
        $inspection->forceFill(['report_path' => $report])->saveQuietly();
        $realInspection = VehicleInspection::factory()->create(['vehicle_id' => $vehicle->id]);

        $this->runMigration();

        $this->assertModelMissing($inspection);
        $this->assertModelExists($realInspection);
        $this->assertFalse(AppStorage::diskForPath($report)->exists($report));
        $this->assertDatabaseMissing('vehicle_odometer_readings', ['vehicle_inspection_id' => $inspection->id]);
        $this->assertModelExists($vehicle);
    }

    public function test_leaves_look_alike_workshops_untouched(): void
    {
        $sameNameOtherEmail = $this->makeTestWorkshop(['email' => 'outra@example.com']);
        $demoNameOtherCity = $this->makeDemoWorkshop('Premium Motors Centro', ['city' => 'Maringá']);
        $demoNameWithCnpj = $this->makeDemoWorkshop('Oficina Exemplo RevisaLog', ['cnpj' => '19131243000197']);
        $placeholderOtherName = $this->makeDemoWorkshop('Mecânica Real');

        $this->runMigration();

        foreach ([$sameNameOtherEmail, $demoNameOtherCity, $demoNameWithCnpj, $placeholderOtherName] as $workshop) {
            $this->assertModelExists($workshop);
        }
    }

    public function test_throws_when_more_than_one_workshop_matches_a_name(): void
    {
        $first = $this->makeDemoWorkshop('Premium Motors Centro');
        $second = $this->makeDemoWorkshop('premium motors centro ');
        $maintenance = Maintenance::factory()->create(['workshop_id' => $first->id]);

        try {
            $this->runMigration();
            $this->fail('A migração devia abortar.');
        } catch (RuntimeException) {
            $this->assertModelExists($first);
            $this->assertModelExists($second);
            $this->assertModelExists($maintenance);
        }
    }

    public function test_throws_and_deletes_nothing_when_a_workshop_has_customer_messages(): void
    {
        $withMessages = $this->makeDemoWorkshop('Premium Motors Centro');
        $other = $this->makeDemoWorkshop('Oficina Exemplo RevisaLog');
        $maintenance = Maintenance::factory()->create(['workshop_id' => $other->id]);
        WorkshopMessageDispatch::factory()->create(['workshop_id' => $withMessages->id]);

        try {
            $this->runMigration();
            $this->fail('A migração devia abortar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('workshop_message_dispatches: 1', $e->getMessage());
        }

        $this->assertModelExists($withMessages);
        $this->assertModelExists($other);
        $this->assertModelExists($maintenance);
    }

    public function test_down_does_nothing(): void
    {
        $workshop = $this->makeTestWorkshop();
        $files = glob(database_path('migrations/*_remove_demo_and_test_workshops.php')) ?: [];

        /** @var Migration $migration */
        $migration = require $files[0];
        $migration->down();

        $this->assertModelExists($workshop);
    }
}
