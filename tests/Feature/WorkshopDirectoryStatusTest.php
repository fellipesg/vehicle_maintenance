<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\Workshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
