<?php

namespace Tests\Feature\Api;

use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WarrantyTemplate;
use App\Models\Workshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Garantia é promessa da oficina: só o portal dela emite uma.
 *
 * `POST /api/v1/maintenances` resolvia a oficina do applicator por `workshop_id`, então a conta de
 * proprietário (ou de lojista) que declarava a OS citando uma oficina e mandava no mesmo corpo um
 * `general_warranty_template_id` (ou `items.*.warranty_template_id`) ativo daquela oficina via a
 * garantia nascer em nome de quem nunca prometeu nada — com o nome e o termo copiados do modelo.
 * O `PUT` já restringia o sync ao portal da oficina; estes testes trancam o `POST`.
 */
class MaintenanceWarrantyIssuerTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_citing_a_workshop_cannot_issue_its_warranty(): void
    {
        Storage::fake('public');

        $owner = User::factory()->asUser()->create();
        $vehicle = $this->vehicleOwnedBy($owner);
        [$workshop, $orderTemplate, $itemTemplate] = $this->workshopWithTemplates();

        $this->actingAsApiUser($owner);

        $this->postJson('/api/v1/maintenances', $this->payload($vehicle, $workshop, [
            'general_warranty_template_id' => $orderTemplate->id,
            'items' => [
                ['name' => 'Pastilha de freio', 'quantity' => 1, 'warranty_template_id' => $itemTemplate->id],
            ],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.general_warranty', null)
            ->assertJsonPath('data.items.0.warranty', null)
            ->assertJsonPath('data.items.0.has_warranty', false)
            // O termo do modelo da outra oficina não volta nem pelo envelope da OS criada.
            ->assertJsonMissing(['body' => $orderTemplate->body]);

        $maintenance = Maintenance::firstOrFail();
        $this->assertSame($workshop->id, $maintenance->workshop_id);
        $this->assertSame(0, $maintenance->warranties()->count());
        $this->assertDatabaseCount('maintenance_warranties', 0);
    }

    public function test_dealer_citing_a_workshop_cannot_issue_its_warranty(): void
    {
        Storage::fake('public');

        $dealer = User::factory()->asGarage()->create();
        $vehicle = $this->vehicleOwnedBy($dealer);
        [$workshop, $orderTemplate] = $this->workshopWithTemplates();

        $this->actingAsApiUser($dealer);

        $this->postJson('/api/v1/maintenances', $this->payload($vehicle, $workshop, [
            'general_warranty_template_id' => $orderTemplate->id,
        ]))
            ->assertCreated()
            ->assertJsonPath('data.general_warranty', null);

        $this->assertDatabaseCount('maintenance_warranties', 0);
    }

    /**
     * Conta de oficina que ainda não cadastrou a oficina dela caía no mesmo caminho: sem
     * `$user->workshop` a resolução por `workshop_id` pegava a oficina citada.
     */
    public function test_workshop_account_without_a_workshop_cannot_issue_another_ones_warranty(): void
    {
        Storage::fake('public');

        $workshopUser = User::factory()->asWorkshop()->create();
        $workshopUser->workshop?->delete();
        $workshopUser->refresh();
        $this->assertNull($workshopUser->workshop);

        $vehicle = $this->vehicleOwnedBy($workshopUser);
        [$workshop, $orderTemplate] = $this->workshopWithTemplates();

        $this->actingAsApiUser($workshopUser);

        $this->postJson('/api/v1/maintenances', $this->payload($vehicle, $workshop, [
            'general_warranty_template_id' => $orderTemplate->id,
        ]))
            ->assertCreated()
            ->assertJsonPath('data.general_warranty', null);

        $this->assertDatabaseCount('maintenance_warranties', 0);
    }

    /**
     * O caminho feliz continua: a oficina emite a garantia dela na OS que ela mesma registra.
     */
    public function test_workshop_portal_still_issues_its_own_warranty(): void
    {
        Storage::fake('public');

        $owner = User::factory()->asUser()->create();
        $vehicle = $this->vehicleOwnedBy($owner);

        $workshopUser = User::factory()->asWorkshop()->create();
        $workshop = $workshopUser->workshop;
        $orderTemplate = WarrantyTemplate::factory()->forWorkshop($workshop)->orderScope()->create([
            'duration_days' => 90,
            'name' => 'Garantia da própria oficina',
        ]);

        $this->actingAsApiUser($workshopUser);

        $this->postJson('/api/v1/maintenances', [
            'vehicle_id' => $vehicle->id,
            'maintenance_type' => 'Revisão',
            'maintenance_date' => '2026-02-01',
            'kilometers' => 50_000,
            'service_category' => 'mechanical',
            'general_warranty_template_id' => $orderTemplate->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.general_warranty.name', 'Garantia da própria oficina');

        $this->assertSame(1, Maintenance::firstOrFail()->warranties()->count());
    }

    /**
     * Sem pedido de garantia nenhum, a OS declarada que cita a oficina (com a nota fiscal que
     * `RequiresInvoiceWhenWorkshopAssigned` exige) continua nascendo como sempre.
     */
    public function test_declared_record_citing_a_workshop_still_works_without_warranty(): void
    {
        Storage::fake('public');

        $owner = User::factory()->asUser()->create();
        $vehicle = $this->vehicleOwnedBy($owner);
        $workshop = Workshop::factory()->create();

        $this->actingAsApiUser($owner);

        $this->postJson('/api/v1/maintenances', $this->payload($vehicle, $workshop, [
            'items' => [
                ['name' => 'Pastilha de freio', 'quantity' => 1],
            ],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.workshop_id', $workshop->id)
            ->assertJsonPath('data.items.0.name', 'Pastilha de freio');

        $maintenance = Maintenance::firstOrFail();
        $this->assertSame($workshop->id, $maintenance->workshop_id);
        $this->assertSame($workshop->name, $maintenance->workshop_name);
        $this->assertSame(1, $maintenance->items()->count());
        $this->assertSame(1, $maintenance->invoices()->count());
        $this->assertDatabaseCount('maintenance_warranties', 0);
    }

    private function vehicleOwnedBy(User $user): Vehicle
    {
        $vehicle = Vehicle::factory()->create([
            'year' => now()->year - 8,
            'current_kilometers' => 50_000,
            'odometer_at_registration' => 50_000,
        ]);

        $this->attachVehicleToUser($user, $vehicle);

        return $vehicle;
    }

    /**
     * @return array{0: Workshop, 1: WarrantyTemplate, 2: WarrantyTemplate}
     */
    private function workshopWithTemplates(): array
    {
        $workshop = User::factory()->asWorkshop()->create()->workshop;

        return [
            $workshop,
            WarrantyTemplate::factory()->forWorkshop($workshop)->orderScope()->create([
                'duration_days' => 365,
                'name' => 'Garantia total da oficina',
                'body' => 'Termo de garantia que só a oficina promete.',
            ]),
            WarrantyTemplate::factory()->forWorkshop($workshop)->itemScope()->create([
                'duration_days' => 180,
                'name' => 'Garantia de peça',
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(Vehicle $vehicle, Workshop $workshop, array $extra = []): array
    {
        return array_merge([
            'vehicle_id' => $vehicle->id,
            'workshop_id' => $workshop->id,
            'maintenance_type' => 'Revisão',
            'maintenance_date' => '2026-02-01',
            'kilometers' => 50_000,
            'service_category' => 'mechanical',
            // A OS declarada que cita oficina cadastrada exige nota fiscal.
            'invoices' => [UploadedFile::fake()->create('nota.pdf', 100, 'application/pdf')],
        ], $extra);
    }
}
