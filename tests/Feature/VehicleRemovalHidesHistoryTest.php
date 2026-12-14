<?php

namespace Tests\Feature;

use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\User\OwnerDashboard;
use App\Services\Vehicle\VehicleOwnershipEndingService;
use App\Support\NotificationLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Quem deixa de ser dono de um veículo (removeu da conta ou a equipe encerrou o vínculo) não vê mais
 * as manutenções dele nem os avisos que o citam. O histórico fica com o chassi, para o dono atual:
 * nada é apagado de `maintenances`.
 */
class VehicleRemovalHidesHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Vehicle $vehicle;

    private Vehicle $keptVehicle;

    private Maintenance $maintenance;

    private Maintenance $keptMaintenance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->asUser()->create()->refresh();
        $this->vehicle = Vehicle::factory()->create(['brand' => 'Marca Removida', 'model' => 'Modelo A']);
        $this->keptVehicle = Vehicle::factory()->create(['brand' => 'Marca Mantida', 'model' => 'Modelo B']);
        $this->attachVehicleToUser($this->owner, $this->vehicle);
        $this->attachVehicleToUser($this->owner, $this->keptVehicle);

        $this->maintenance = Maintenance::factory()->declaredByOwner()->create([
            'vehicle_id' => $this->vehicle->id,
            'user_id' => $this->owner->id,
            'tenant_id' => $this->owner->tenant_id,
        ]);
        $this->keptMaintenance = Maintenance::factory()->declaredByOwner()->create([
            'vehicle_id' => $this->keptVehicle->id,
            'user_id' => $this->owner->id,
            'tenant_id' => $this->owner->tenant_id,
        ]);
    }

    public function test_current_owner_sees_every_maintenance_and_the_vehicle_link(): void
    {
        $scope = app(OwnerDashboard::class)->maintenancesOf($this->owner);

        $this->assertSame(2, (clone $scope)->count());

        $this->actingAs($this->owner)
            ->get(route('user.maintenances.show', $this->maintenance))
            ->assertOk()
            ->assertSee('data-maintenance-vehicle-link', false)
            ->assertSee('href="'.route('user.vehicles.show', $this->vehicle).'"', false);

        $this->actingAsApiUser($this->owner);
        $this->getJson('/api/v1/maintenances')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_removing_the_vehicle_hides_its_maintenances_everywhere_for_the_ex_owner(): void
    {
        $this->actingAsApiUser($this->owner);

        $this->deleteJson("/api/v1/vehicles/{$this->vehicle->id}")->assertOk();

        $scope = app(OwnerDashboard::class)->maintenancesOf($this->owner);
        $this->assertSame([$this->keptMaintenance->id], (clone $scope)->pluck('id')->all());

        $this->getJson('/api/v1/maintenances')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->keptMaintenance->id);
        $this->getJson("/api/v1/maintenances/{$this->maintenance->id}")->assertForbidden();

        $page = $this->actingAs($this->owner)->get(route('user.maintenances.index'))->assertOk();
        $page->assertSee($this->keptMaintenance->maintenance_type);
        $page->assertDontSee('Marca Removida');
        $this->actingAs($this->owner)->get(route('user.maintenances.show', $this->maintenance))->assertForbidden();
        $this->actingAs($this->owner)
            ->get(route('user.maintenances.index', ['veiculo' => $this->vehicle->id]))
            ->assertOk()
            ->assertDontSee($this->maintenance->maintenance_type);

        $this->assertDatabaseHas('maintenances', ['id' => $this->maintenance->id]);
    }

    public function test_removing_the_vehicle_deletes_only_that_accounts_notifications_for_it(): void
    {
        $other = User::factory()->asUser()->create()->refresh();
        $this->attachVehicleToUser($other, $this->vehicle);

        $mine = $this->notify($this->owner, ['vehicle_id' => $this->vehicle->id]);
        $mineAsText = $this->notify($this->owner, ['vehicle_id' => (string) $this->vehicle->id]);
        $keptVehicleNotice = $this->notify($this->owner, ['vehicle_id' => $this->keptVehicle->id]);
        $noVehicle = $this->notify($this->owner, ['title' => 'Aviso sem veículo']);
        $othersNotice = $this->notify($other, ['vehicle_id' => $this->vehicle->id]);

        $this->actingAsApiUser($this->owner);
        $this->deleteJson("/api/v1/vehicles/{$this->vehicle->id}")->assertOk();

        $this->assertNull(DatabaseNotification::find($mine->id));
        $this->assertNull(DatabaseNotification::find($mineAsText->id));
        $this->assertNotNull(DatabaseNotification::find($keptVehicleNotice->id));
        $this->assertNotNull(DatabaseNotification::find($noVehicle->id));
        $this->assertNotNull(DatabaseNotification::find($othersNotice->id));
    }

    public function test_team_ending_the_ownership_hides_the_history_and_clears_the_notifications(): void
    {
        $admin = User::factory()->asAdmin()->create();
        $notice = $this->notify($this->owner, ['vehicle_id' => $this->vehicle->id]);

        $this->assertTrue(app(VehicleOwnershipEndingService::class)->endByTeam($this->vehicle, $this->owner, $admin, 'Motivo de teste'));

        $this->assertNull(DatabaseNotification::find($notice->id));
        $this->assertSame([$this->keptMaintenance->id], app(OwnerDashboard::class)->maintenancesOf($this->owner)->pluck('id')->all());
        $this->actingAs($this->owner)->get(route('user.maintenances.show', $this->maintenance))->assertForbidden();
    }

    public function test_notification_link_is_offered_only_when_the_account_can_view_the_vehicle(): void
    {
        $notice = $this->notify($this->owner, ['vehicle_id' => $this->vehicle->id]);

        $this->assertSame(route('user.vehicles.show', $this->vehicle, absolute: false), NotificationLink::actionUrl($notice, $this->owner));
        $this->assertSame('Ver veículo', NotificationLink::actionLabel($notice, $this->owner));

        $this->owner->vehicles()->updateExistingPivot($this->vehicle->id, ['is_current_owner' => false, 'sale_date' => now()]);

        $this->assertNull(NotificationLink::actionUrl($notice, $this->owner->fresh()));
        $this->assertNull(NotificationLink::actionLabel($notice, $this->owner->fresh()));
    }

    public function test_notification_link_is_absent_for_a_vehicle_that_no_longer_exists(): void
    {
        $notice = $this->notify($this->owner, ['vehicle_id' => 999999]);

        $this->assertNull(NotificationLink::vehicleUrl($notice, $this->owner));
    }

    public function test_api_notification_resource_does_not_expose_the_web_vehicle_url(): void
    {
        $this->notify($this->owner, ['vehicle_id' => $this->vehicle->id, 'vehicle_url' => '/usuario/veiculos/'.$this->vehicle->id]);

        $this->actingAsApiUser($this->owner);
        $payload = $this->getJson('/api/v1/notifications')->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('vehicle_url', $payload['data']);
        $this->assertArrayNotHasKey('action_url', $payload['data']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notify(User $user, array $data): DatabaseNotification
    {
        /** @var DatabaseNotification $notification */
        $notification = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\MaintenanceKmReminderNotification',
            'data' => $data,
        ]);

        return $notification;
    }
}
