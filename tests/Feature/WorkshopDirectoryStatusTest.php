<?php

namespace Tests\Feature;

use App\Enums\WorkshopStatus;
use App\Models\Invoice;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Workshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A oficina **recusada** deixa de ser oferecida: sai do diretório da rede, da busca da API e dos
 * seletores de "declarar manutenção" (App\Models\Workshop::scopeListedPublicly).
 *
 * O portão (App\Http\Middleware\EnsureWorkshopApproved) resolve o lado de **escrever**; este é o
 * lado de **ser anunciada**, que ninguém tinha fechado: a equipe olhava o cadastro, recusava, e a
 * oficina seguia listada como oficina da rede — e podia ser escolhida como autora de uma declarada,
 * caindo na fila de validação de um cadastro que o produto já tinha negado.
 *
 * Duas fronteiras ficam fixadas aqui, porque as duas são decisão e não descuido:
 *
 * - **em análise continua listada** — ela espera a equipe, não foi recusada, e sem aprovação não
 *   escreve nada mesmo;
 * - **a ficha de uma oficina conhecida continua resolvendo** (GET /api/v1/workshops/{id}), senão o
 *   nome da oficina sumiria de uma OS que já está no histórico do chassi.
 */
class WorkshopDirectoryStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_network_directory_leaves_out_the_rejected_workshop(): void
    {
        Workshop::factory()->create(['name' => 'Mecânica Aprovada']);
        Workshop::factory()->rejected()->create(['name' => 'Mecânica Recusada']);

        $this->actingAs(User::factory()->asUser()->create())
            ->get(route('user.workshops.index'))
            ->assertOk()
            ->assertSee('Mecânica Aprovada')
            ->assertDontSee('Mecânica Recusada');
    }

    public function test_a_workshop_waiting_for_review_stays_in_the_directory(): void
    {
        Workshop::factory()->pending()->create(['name' => 'Mecânica Em Análise']);

        $this->actingAs(User::factory()->asUser()->create())
            ->get(route('user.workshops.index'))
            ->assertOk()
            ->assertSee('Mecânica Em Análise');
    }

    public function test_the_api_directory_leaves_out_the_rejected_workshop(): void
    {
        $approved = Workshop::factory()->create(['name' => 'Mecânica Aprovada']);
        $pending = Workshop::factory()->pending()->create(['name' => 'Mecânica Em Análise']);
        $rejected = Workshop::factory()->rejected()->create(['name' => 'Mecânica Recusada']);

        $response = $this->getJson('/api/v1/workshops')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertContains($approved->id, $ids);
        $this->assertContains($pending->id, $ids, 'Em análise continua no diretório.');
        $this->assertNotContains($rejected->id, $ids);
    }

    public function test_the_api_still_resolves_a_rejected_workshop_by_id(): void
    {
        $rejected = Workshop::factory()->rejected()->create(['name' => 'Mecânica Recusada']);

        // A OS que ela registrou antes da recusa continua no histórico do chassi, e o nome da
        // oficina precisa resolver para quem abrir aquele registro.
        $this->getJson('/api/v1/workshops/'.$rejected->id)
            ->assertOk()
            ->assertJsonPath('data.name', 'Mecânica Recusada');
    }

    public function test_the_owner_declaring_a_service_is_not_offered_the_rejected_workshop(): void
    {
        $owner = User::factory()->asUser()->create();
        $this->attachVehicleToUser($owner, Vehicle::factory()->create());

        Workshop::factory()->create(['name' => 'Mecânica Aprovada']);
        Workshop::factory()->pending()->create(['name' => 'Mecânica Em Análise']);
        Workshop::factory()->rejected()->create(['name' => 'Mecânica Recusada']);

        $this->actingAs($owner->fresh())
            ->get(route('user.maintenances.create'))
            ->assertOk()
            ->assertSee('Mecânica Aprovada')
            ->assertSee('Mecânica Em Análise')
            ->assertDontSee('Mecânica Recusada');
    }

    /**
     * A lista deixou de oferecer, mas o `workshop_id` enviado direto ainda virava autora: uma
     * página aberta antes da recusa, ou a lista em cache no app, chegava à fila de validação de um
     * cadastro que o produto já tinha negado (App\Models\Workshop::offeredRule).
     */
    public function test_the_owner_cannot_declare_a_service_with_a_rejected_workshop(): void
    {
        Storage::fake('public');
        $owner = User::factory()->asUser()->create();
        $vehicle = Vehicle::factory()->create([
            'current_kilometers' => 10_000,
            'odometer_at_registration' => 10_000,
        ]);
        $this->attachVehicleToUser($owner, $vehicle);
        $rejected = Workshop::factory()->rejected()->create(['name' => 'Mecânica Recusada']);

        $this->actingAs($owner->fresh())
            ->post(route('user.maintenances.store'), [
                'vehicle_id' => $vehicle->id,
                'workshop_id' => $rejected->id,
                'maintenance_type' => 'Revisão',
                'maintenance_date' => '2026-01-01',
                'kilometers' => 10_000,
                'service_category' => 'mechanical',
                'invoices' => [UploadedFile::fake()->create('nota.pdf', 100, 'application/pdf')],
            ])
            ->assertSessionHasErrors('workshop_id');

        $this->assertDatabaseMissing('maintenances', ['workshop_id' => $rejected->id]);
    }

    /**
     * O outro lado da mesma fronteira: a OS que já tem a oficina continua com ela depois da
     * recusa. O seletor precisa oferecê-la (senão o <select> abre no placeholder) e a validação
     * precisa aceitá-la (senão a correção é recusada) — do contrário, corrigir a quilometragem
     * apagaria a autoria de um registro que está no histórico do chassi.
     */
    public function test_correcting_a_service_keeps_the_workshop_that_was_rejected_later(): void
    {
        $owner = User::factory()->asUser()->create();
        $vehicle = Vehicle::factory()->create([
            'current_kilometers' => 10_000,
            'odometer_at_registration' => 10_000,
        ]);
        $this->attachVehicleToUser($owner, $vehicle);

        $workshop = Workshop::factory()->create(['name' => 'Mecânica Depois Recusada']);
        $maintenance = Maintenance::factory()->declaredByOwner()->create([
            'vehicle_id' => $vehicle->id,
            'user_id' => $owner->id,
            'tenant_id' => $owner->tenant_id,
            'workshop_id' => $workshop->id,
            'workshop_name' => 'Mecânica Depois Recusada',
            'maintenance_date' => '2026-01-10',
            'kilometers' => 10_000,
        ]);
        Invoice::factory()->create(['maintenance_id' => $maintenance->id]);

        // `status` não é fillable: a recusa é sempre pelo App\Services\Workshop\WorkshopReview,
        // que grava com forceFill.
        $workshop->forceFill(['status' => WorkshopStatus::Rejected])->save();

        $this->actingAs($owner->fresh())
            ->get(route('user.maintenances.edit', $maintenance))
            ->assertOk()
            // A <option> da oficina vinculada, marcada: sem ela o <select> abre no placeholder e
            // o envio chega com workshop_id vazio. O nome aparece noutros pontos da página, então
            // a asserção precisa ser a da opção.
            ->assertSee('value="'.$workshop->id.'" selected', false);

        $this->actingAs($owner->fresh())
            ->put(route('user.maintenances.update', $maintenance), [
                'workshop_id' => $workshop->id,
                'maintenance_type' => 'Revisão corrigida',
                'maintenance_date' => '2026-01-10',
                'kilometers' => 10_000,
                'service_category' => 'mechanical',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($workshop->id, $maintenance->fresh()->workshop_id);
        $this->assertSame('Mecânica Depois Recusada', $maintenance->fresh()->workshop_name);
    }

    /**
     * O app ainda não lê `workshop_status`, então a API é onde a recusada chega com mais
     * facilidade: pela lista que o aparelho guardou antes da recusa.
     */
    public function test_the_api_refuses_a_rejected_workshop_sent_by_the_app(): void
    {
        $user = $this->actingAsApiUser();
        $vehicle = Vehicle::factory()->create([
            'current_kilometers' => 10_000,
            'odometer_at_registration' => 10_000,
        ]);
        $this->attachVehicleToUser($user, $vehicle);
        $rejected = Workshop::factory()->rejected()->create();

        $this->postJson('/api/v1/maintenances', [
            'vehicle_id' => $vehicle->id,
            'workshop_id' => $rejected->id,
            'maintenance_type' => 'Revisão',
            'maintenance_date' => '2026-01-01',
            'kilometers' => 10_000,
            'service_category' => 'mechanical',
        ])->assertJsonValidationErrors('workshop_id');

        $this->assertDatabaseMissing('maintenances', ['workshop_id' => $rejected->id]);
    }
}
