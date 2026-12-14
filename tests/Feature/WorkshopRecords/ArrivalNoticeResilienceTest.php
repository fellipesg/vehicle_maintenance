<?php

namespace Tests\Feature\WorkshopRecords;

use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsOwnerlessRecords;
use Tests\TestCase;

/**
 * O aviso de chegada é consequência do registro, não condição dele.
 *
 * Os três avisos de WorkshopRecordsArrivalNotifier saem **depois** do commit de quem os chama (seis
 * call sites), e as
 * notificações são ShouldQueue: o `notify()` empurra um job, e um push recusado — fila fora do ar —
 * estoura depois de o registro existir. Sem guarda quem gravou recebe erro sobre um registro que já
 * está no histórico e retenta, criando o segundo. A janela é estreita enquanto a fila é o próprio
 * banco (se ele caiu, não houve commit) e abre com a mudança para Redis (.ai/rules/messaging.md).
 *
 * O push FCM continua saindo: é outro canal, e já tinha a guarda antes desta.
 */
class ArrivalNoticeResilienceTest extends TestCase
{
    use BuildsOwnerlessRecords;
    use RefreshDatabase;

    /**
     * Fila inalcançável, como estaria com o Redis fora do ar: o push do job recusa.
     */
    private function breakTheQueue(): void
    {
        config(['queue.default' => 'fila-fora-do-ar']);
    }

    /**
     * Store da oficina na web (`notifyOwnerOfWorkshopRecord`).
     */
    public function test_a_failing_queue_does_not_turn_a_committed_record_into_an_error(): void
    {
        $this->mock(FcmService::class)->shouldReceive('sendToUser')->once();

        $owner = User::factory()->asUser()->create();
        $vehicle = Vehicle::factory()->create([
            'license_plate' => 'QOS6H54',
            'current_kilometers' => 10_000,
            'odometer_at_registration' => 10_000,
        ]);
        $this->attachVehicleToUser($owner, $vehicle);

        $workshopUser = User::factory()->asWorkshop()->create();

        $this->breakTheQueue();

        $this->actingAs($workshopUser->fresh())
            ->post('/oficina/manutencoes', [
                'license_plate' => 'QOS6H54',
                'maintenance_type' => 'Revisão geral',
                'maintenance_date' => '2026-01-10',
                'kilometers' => 10_000,
                'service_category' => 'mechanical',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Uma OS, não zero (o commit valeu) e não duas (a oficina não precisou retentar).
        $this->assertSame(1, Maintenance::query()->count());
    }

    /**
     * Mesmo aviso pelo store da API (`notifyOwnerOfWorkshopRecord`), o segundo caminho.
     */
    public function test_a_failing_queue_does_not_turn_a_record_created_by_the_api_into_an_error(): void
    {
        $this->mock(FcmService::class)->shouldReceive('sendToUser')->once();

        $owner = User::factory()->asUser()->create();
        $vehicle = Vehicle::factory()->create([
            'license_plate' => 'QOS6H54',
            'current_kilometers' => 10_000,
            'odometer_at_registration' => 10_000,
        ]);
        $this->attachVehicleToUser($owner, $vehicle);

        $this->actingAsApiUser(User::factory()->asWorkshop()->create());

        $this->breakTheQueue();

        $this->postJson('/api/v1/maintenances', [
            'vehicle_id' => $vehicle->id,
            'maintenance_type' => 'Troca de óleo',
            'description' => 'Óleo e filtro',
            'maintenance_date' => now()->toDateString(),
            'kilometers' => 12_000,
            'service_category' => 'mechanical',
        ])->assertCreated();

        $this->assertSame(1, Maintenance::query()->count());
    }

    /**
     * Chegada do proprietário a um carro que já tinha registros pendentes (`notify`), o terceiro
     * caminho. Aqui o que não pode quebrar é o **vínculo**: o aviso é sobre registros que já
     * estavam ali antes de ele chegar.
     */
    public function test_a_failing_queue_does_not_break_linking_a_vehicle_with_pending_records(): void
    {
        $this->mock(FcmService::class)->shouldReceive('sendToUser')->once();

        $vehicle = $this->ownerlessVehicle();
        $this->ownerlessRecord($this->workshopAccount(), $vehicle);
        $owner = $this->actingAsApiUser();

        $this->breakTheQueue();

        $this->postJson('/api/v1/vehicles', [
            'license_plate' => 'ABC1D23',
            'renavam' => '12345678901',
            'brand' => 'Fiat',
            'model' => 'Argo',
            'year' => 2021,
            'chassis' => self::OWNERLESS_CHASSIS,
            'current_kilometers' => 50_000,
            'terms_accepted' => true,
        ])->assertCreated()->assertJsonPath('data.id', $vehicle->id);

        $this->assertTrue($owner->fresh()->vehicles()->where('vehicle_id', $vehicle->id)->exists());
    }
}
