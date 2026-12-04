<?php

namespace Tests\Feature;

use App\Enums\SuppressionCategory;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\Workshop;
use App\Services\Inspection\InspectionPublicVisibilityService;
use App\Services\Maintenance\MaintenancePublicVisibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A conferência de um código cujo registro a equipe tirou de circulação: **410 Gone**, não 404.
 *
 * O 404 daquela página quer dizer "nunca existiu", e é a frase errada para quem está com o documento
 * na mão: ele lê "o documento é falso" ou "este site não confere nada". Nos dois casos a supressão de
 * um registro passa a lançar dúvida sobre todos os outros, que é o oposto do que ela serve para
 * fazer. O código existiu; dizer isso, com o mês e sem nada do documento, é o que mantém a
 * conferência confiável (.ai/rules/public-lookup.md).
 *
 * O que **não** muda de resposta: código que nunca existiu (404, e é verdade) e a OS do fluxo antigo,
 * ocultada pelo proprietário — ali não houve ato da equipe para anunciar, e anunciar a existência do
 * registro contrariaria a oposição que o dono exerceu.
 */
class SuppressedCodeAnswersRemovedTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_seal_the_team_suppressed_says_the_code_existed_and_when_it_left(): void
    {
        $maintenance = $this->sealedMaintenance();

        Carbon::setTestNow('2026-11-20 10:00:00');
        app(MaintenancePublicVisibilityService::class)
            ->hide($maintenance, $this->admin(), 'Chassi de outro veículo.', SuppressionCategory::WrongChassis);
        Carbon::setTestNow();

        $this->get(route('verification.show', 'RVL-TEST-12'))
            ->assertStatus(410)
            ->assertSee('Código removido')
            ->assertSee('Este código existiu')
            ->assertSee('11/2026')
            ->assertSee('<meta name="robots" content="noindex">', false);
    }

    public function test_a_report_the_team_suppressed_answers_the_same_way(): void
    {
        $inspection = $this->inspection();

        Carbon::setTestNow('2026-10-02 10:00:00');
        app(InspectionPublicVisibilityService::class)
            ->hide($inspection, $this->admin(), 'Fraude confirmada em análise.', SuppressionCategory::ConfirmedFraud);
        Carbon::setTestNow();

        $this->get('/laudo/LDO-TEST-12')
            ->assertStatus(410)
            ->assertSee('Código removido')
            ->assertSee('10/2026');
    }

    /**
     * A página diz que o código existiu, e só isso. Mostrar o documento seria republicar o que a
     * equipe tirou do ar; mostrar o motivo escrito seria publicar a análise interna — e dizer a
     * categoria diria, sobre um carro à venda, qual das três aconteceu.
     */
    public function test_the_page_shows_nothing_of_the_document_and_nothing_of_the_decision(): void
    {
        $inspection = $this->inspection();

        app(InspectionPublicVisibilityService::class)
            ->hide($inspection, $this->admin(), 'Laudo comprado, oficina descredenciada.', SuppressionCategory::ConfirmedFraud);

        $response = $this->get('/laudo/LDO-TEST-12')->assertStatus(410);

        // Do documento: placa, chassi, veredito e quem assinou.
        $response->assertDontSee('ABC1D23')
            ->assertDontSee('9BWZZZ377VT004251')
            ->assertDontSee('Aprovado')
            ->assertDontSee('Vistoria Confiável');

        // Da decisão: o texto da equipe, o nome de quem decidiu e qual categoria se aplica.
        $response->assertDontSee('Laudo comprado')
            ->assertDontSee('Equipe RevisaLog');

        // As três categorias aparecem como explicação do *instituto*, nunca uma delas marcada.
        foreach (SuppressionCategory::cases() as $category) {
            $response->assertSee($category->label())->assertSee($category->hint());
        }

        $response->assertSee('não é informação pública');
    }

    public function test_a_code_that_never_existed_still_answers_not_found(): void
    {
        $this->get(route('verification.show', 'RVL-XXXX-99'))
            ->assertNotFound()
            ->assertSee('Código não encontrado');

        $this->get('/laudo/LDO-XXXX-99')
            ->assertNotFound()
            ->assertSee('Código não encontrado');
    }

    /**
     * O ocultar do fluxo antigo era do proprietário (`hidden_by_user_id` nulo, a mesma distinção que
     * `Maintenance::scopeCountsTowardOdometer` faz). Dizer "a equipe removeu" ali seria falso, e
     * anunciar que o registro existiu republicaria parte do que o dono tirou — decisão de produto e
     * jurídico, não de uma página de conferência.
     */
    public function test_a_record_the_owner_hid_in_the_old_flow_keeps_answering_not_found(): void
    {
        $maintenance = $this->sealedMaintenance();
        $maintenance->forceFill(['hidden_from_public_at' => now()])->saveQuietly();

        $this->get(route('verification.show', 'RVL-TEST-12'))
            ->assertNotFound()
            ->assertSee('Código não encontrado');
    }

    /**
     * O 410 é a resposta para o mundo. Quem assinou o laudo continua lendo o laudo: é a oficina que
     * corrige o que emitiu, e trancá-la na página de removido trancaria a correção.
     */
    public function test_the_issuing_workshop_still_reads_its_suppressed_report(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create()->fresh();
        $inspection = $this->inspection($workshopUser->workshop);

        app(InspectionPublicVisibilityService::class)
            ->hide($inspection, $this->admin(), null, SuppressionCategory::LegalRequirement);

        $this->actingAs($workshopUser->fresh())
            ->get('/laudo/LDO-TEST-12')
            ->assertOk()
            ->assertDontSee('Código removido');
    }

    /**
     * O campo único de /verificar precisa levar o código suprimido à página que sabe responder por
     * ele. Sem prefixo o código é ambíguo entre selo e laudo, e o desempate era só pela existência
     * **no ar**: um laudo suprimido caía na página do selo, que responde "código não encontrado" —
     * exatamente o 404 que a página de removido existe para não dar.
     */
    public function test_a_bare_code_of_a_suppressed_report_lands_on_the_removed_page(): void
    {
        $inspection = $this->inspection();

        app(InspectionPublicVisibilityService::class)
            ->hide($inspection, $this->admin(), null, SuppressionCategory::ConfirmedFraud);

        $this->get('/verificar?codigo=test12')
            ->assertRedirect(route('inspections.public', 'LDO-TEST-12'));

        $this->get('/laudo/LDO-TEST-12')->assertStatus(410);
    }

    public function test_a_bare_code_of_a_suppressed_seal_lands_on_the_removed_page(): void
    {
        $maintenance = $this->sealedMaintenance();

        app(MaintenancePublicVisibilityService::class)
            ->hide($maintenance, $this->admin(), null, SuppressionCategory::LegalRequirement);

        $this->get('/verificar?codigo=test12')
            ->assertRedirect(route('verification.show', 'RVL-TEST-12'));

        $this->get(route('verification.show', 'RVL-TEST-12'))->assertStatus(410);
    }

    /**
     * E o que não existe em nenhum dos dois documentos continua caindo na página do selo, que é a que
     * explica o formato do código.
     */
    public function test_a_bare_code_that_matches_nothing_still_falls_back_to_the_seal_page(): void
    {
        $this->get('/verificar?codigo=nada00')
            ->assertRedirect(route('verification.show', 'RVL-NADA-00'));
    }

    private function admin(): User
    {
        return User::factory()->asUser()->asAdmin()->create(['name' => 'Equipe RevisaLog'])->fresh();
    }

    private function vehicle(): Vehicle
    {
        return Vehicle::factory()->create([
            'license_plate' => 'ABC1D23',
            'chassis' => '9BWZZZ377VT004251',
        ]);
    }

    private function inspection(?Workshop $workshop = null): VehicleInspection
    {
        $workshop ??= Workshop::factory()->create(['name' => 'Vistoria Confiável']);

        return VehicleInspection::factory()->create([
            'vehicle_id' => $this->vehicle()->id,
            'workshop_id' => $workshop->id,
            'workshop_name' => $workshop->name,
            'verification_code' => 'LDO-TEST-12',
        ]);
    }

    private function sealedMaintenance(): Maintenance
    {
        $workshop = Workshop::factory()->create();

        $maintenance = Maintenance::factory()->create([
            'vehicle_id' => $this->vehicle()->id,
            'workshop_id' => $workshop->id,
        ]);

        $maintenance->forceFill([
            'registered_by_type' => 'workshop',
            'verified_at' => now(),
            'verified_workshop_id' => $workshop->id,
            'verification_code' => 'RVL-TEST-12',
        ])->saveQuietly();

        return $maintenance->fresh();
    }
}
