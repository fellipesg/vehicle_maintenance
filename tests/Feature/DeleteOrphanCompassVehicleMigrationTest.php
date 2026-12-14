<?php

namespace Tests\Feature;

use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleConsignment;
use App\Models\VehicleInspection;
use App\Models\VehiclePdfExport;
use App\Models\VehiclePlate;
use App\Models\WorkshopMessageDispatch;
use App\Support\AppStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DeleteOrphanCompassVehicleMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(AppStorage::diskName());
        $this->fakeCoversDisk(AppStorage::diskName());
    }

    private function runMigration(): void
    {
        $files = glob(database_path('migrations/*_delete_orphan_compass_vehicle.php')) ?: [];
        $this->assertCount(1, $files);

        /** @var Migration $migration */
        $migration = require $files[0];
        $migration->up();
    }

    private function orphanCompass(array $overrides = []): Vehicle
    {
        return Vehicle::factory()->create($overrides + [
            'license_plate' => 'KZM7J89',
            'brand' => 'Jeep',
            'model' => 'Compass',
            'year' => 2018,
            'renavam' => '11111111111',
        ]);
    }

    private function notificationFor(User $user, array $data): string
    {
        $id = (string) fake()->uuid();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\MaintenanceKmReminderNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode($data),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function assertAbortsWithNothingDeleted(Vehicle $vehicle, string $messagePart): void
    {
        try {
            $this->runMigration();
            $this->fail('A migration deveria abortar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }

        $this->assertModelExists($vehicle);
    }

    public function test_deletes_the_ownerless_vehicle_with_dependents_notifications_and_files(): void
    {
        $vehicle = $this->orphanCompass([
            'cover_photo_path' => AppStorage::COVERS_PREFIX.'1_landscape.jpg',
            'cover_photo_portrait_path' => AppStorage::COVERS_PREFIX.'1_portrait.jpg',
            'cover_photo_thumb_path' => AppStorage::COVERS_PREFIX.'1_thumb.jpg',
        ]);
        $other = Vehicle::factory()->create([
            'cover_photo_path' => AppStorage::COVERS_PREFIX.'other.jpg',
        ]);

        $covers = AppStorage::coversDisk();
        foreach ([$vehicle->cover_photo_path, $vehicle->cover_photo_portrait_path, $vehicle->cover_photo_thumb_path, $other->cover_photo_path] as $path) {
            $covers->put($path, 'img');
        }

        $pastOwner = User::factory()->create();
        $vehicle->owners()->attach($pastOwner->id, ['is_current_owner' => false, 'tenant_id' => $pastOwner->tenant_id, 'sale_date' => now()]);
        VehiclePlate::factory()->create(['vehicle_id' => $vehicle->id, 'plate' => 'KZM7J89']);
        $otherPlate = VehiclePlate::factory()->create(['vehicle_id' => $other->id]);

        $this->assertGreaterThan(0, DB::table('vehicle_odometer_readings')->where('vehicle_id', $vehicle->id)->count());
        $otherReadings = DB::table('vehicle_odometer_readings')->where('vehicle_id', $other->id)->count();

        AppStorage::disk()->put('exports/vehicle-pdfs/orphan.pdf', 'pdf');
        $export = VehiclePdfExport::factory()->completed()->create([
            'vehicle_id' => $vehicle->id,
            'file_path' => 'exports/vehicle-pdfs/orphan.pdf',
        ]);
        $otherExport = VehiclePdfExport::factory()->create(['vehicle_id' => $other->id]);

        $related = $this->notificationFor($pastOwner, ['vehicle_id' => $vehicle->id]);
        $relatedString = $this->notificationFor($pastOwner, ['vehicle_id' => (string) $vehicle->id]);
        $unrelated = $this->notificationFor($pastOwner, ['vehicle_id' => $other->id]);
        $lookalike = $this->notificationFor($pastOwner, ['vehicle_id' => $vehicle->id * 100 + 3]);

        $this->runMigration();

        $this->assertModelMissing($vehicle);
        $this->assertModelMissing($export);
        $this->assertDatabaseMissing('user_vehicles', ['vehicle_id' => $vehicle->id]);
        $this->assertDatabaseMissing('vehicle_plates', ['vehicle_id' => $vehicle->id]);
        $this->assertDatabaseMissing('vehicle_odometer_readings', ['vehicle_id' => $vehicle->id]);
        $this->assertDatabaseMissing('notifications', ['id' => $related]);
        $this->assertDatabaseMissing('notifications', ['id' => $relatedString]);
        $covers->assertMissing($vehicle->cover_photo_path);
        $covers->assertMissing($vehicle->cover_photo_portrait_path);
        $covers->assertMissing($vehicle->cover_photo_thumb_path);
        AppStorage::disk()->assertMissing('exports/vehicle-pdfs/orphan.pdf');

        $this->assertModelExists($other);
        $this->assertModelExists($otherPlate);
        $this->assertModelExists($otherExport);
        $this->assertModelExists($pastOwner);
        $this->assertSame($otherReadings, DB::table('vehicle_odometer_readings')->where('vehicle_id', $other->id)->count());
        $this->assertDatabaseHas('notifications', ['id' => $unrelated]);
        $this->assertDatabaseHas('notifications', ['id' => $lookalike]);
        $covers->assertExists($other->cover_photo_path);
    }

    public function test_finds_the_plate_regardless_of_case_and_punctuation(): void
    {
        $vehicle = $this->orphanCompass(['license_plate' => 'kzm-7j89']);

        $this->runMigration();

        $this->assertModelMissing($vehicle);
    }

    public function test_is_a_no_op_when_the_vehicle_is_absent(): void
    {
        $other = Vehicle::factory()->create(['license_plate' => 'ABC1D23']);

        $this->runMigration();

        $this->assertModelExists($other);
        $this->assertDatabaseCount('vehicles', 1);
    }

    public function test_aborts_when_there_is_a_current_owner(): void
    {
        $vehicle = $this->orphanCompass();
        $owner = User::factory()->create();
        $this->attachVehicleToUser($owner, $vehicle);

        $this->assertAbortsWithNothingDeleted($vehicle, 'dono atual');
        $this->assertDatabaseHas('user_vehicles', ['vehicle_id' => $vehicle->id, 'user_id' => $owner->id]);
    }

    public function test_aborts_when_there_are_maintenances(): void
    {
        $vehicle = $this->orphanCompass();
        $maintenance = Maintenance::factory()->declaredByOwner()->create(['vehicle_id' => $vehicle->id]);

        $this->assertAbortsWithNothingDeleted($vehicle, 'manutenções: 1');
        $this->assertModelExists($maintenance);
    }

    public function test_aborts_when_there_are_inspections(): void
    {
        $vehicle = $this->orphanCompass();
        $inspection = VehicleInspection::factory()->create(['vehicle_id' => $vehicle->id]);

        $this->assertAbortsWithNothingDeleted($vehicle, 'vistorias');
        $this->assertModelExists($inspection);
    }

    public function test_aborts_when_there_is_an_active_consignment(): void
    {
        $vehicle = $this->orphanCompass();
        $consignment = VehicleConsignment::factory()->create(['vehicle_id' => $vehicle->id, 'status' => VehicleConsignment::STATUS_ACTIVE]);

        $this->assertAbortsWithNothingDeleted($vehicle, 'consignações ativas: 1');
        $this->assertModelExists($consignment);
    }

    public function test_aborts_when_there_is_an_ended_consignment(): void
    {
        $vehicle = $this->orphanCompass();
        VehicleConsignment::factory()->ended()->create(['vehicle_id' => $vehicle->id]);

        $this->assertAbortsWithNothingDeleted($vehicle, 'consignações encerradas: 1');
    }

    public function test_aborts_when_there_are_access_grants(): void
    {
        $vehicle = $this->orphanCompass();
        DB::table('vehicle_access_grants')->insert([
            'user_id' => User::factory()->create()->id,
            'vehicle_id' => $vehicle->id,
            'grant_type' => 'consignment',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertAbortsWithNothingDeleted($vehicle, 'vehicle_access_grants');
    }

    public function test_deletes_the_workshop_message_dispatch_log_with_the_vehicle(): void
    {
        $vehicle = $this->orphanCompass();
        $dispatch = WorkshopMessageDispatch::factory()->create(['vehicle_id' => $vehicle->id]);
        $otherDispatch = WorkshopMessageDispatch::factory()->create();

        $this->runMigration();

        $this->assertModelMissing($vehicle);
        $this->assertModelMissing($dispatch);
        $this->assertModelExists($otherDispatch);
    }

    public function test_aborts_when_two_vehicles_share_the_plate(): void
    {
        $first = $this->orphanCompass();
        $second = $this->orphanCompass(['license_plate' => 'KZM-7J89', 'renavam' => '22222222222']);

        try {
            $this->runMigration();
            $this->fail('A migration deveria abortar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Mais de um veículo', $e->getMessage());
        }

        $this->assertModelExists($first);
        $this->assertModelExists($second);
    }

    public function test_aborts_when_another_vehicle_had_the_plate_in_its_history(): void
    {
        $vehicle = $this->orphanCompass();
        $previous = Vehicle::factory()->create(['license_plate' => 'ABC1D23']);
        VehiclePlate::factory()->ended()->create(['vehicle_id' => $previous->id, 'plate' => 'KZM7J89']);

        $this->assertAbortsWithNothingDeleted($vehicle, 'histórico');
        $this->assertModelExists($previous);
    }
}
