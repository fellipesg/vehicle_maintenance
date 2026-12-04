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
use App\Services\Vehicle\VehicleMaintenancePdfExporter;
use App\Support\DemoWarrantyPdfValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A lápide no chassi: o histórico anota quantos registros a equipe removeu e quando, sem conteúdo.
 *
 * O que ela resolve: suprimir muda o número de manutenções, o hodômetro e a faixa de procedência sem
 * explicação visível, e "carro sem histórico" fica indistinguível de "histórico suprimido". A
 * confiança num produto de procedência não vem de não haver lacuna — vem de a lacuna ser
 * contabilizada. O comprador descobre sozinho de qualquer jeito: o PDF que ele exportou ontem não
 * bate com a ficha de hoje.
 *
 * O que ela **não** faz é insinuar. Três linhas de defesa estão fixadas aqui: registro lançado no
 * chassi errado não deixa lacuna nenhuma e não ganha marcador; o ocultar do fluxo antigo da OS, que
 * era do proprietário, não é atribuído à equipe — distinção que o laudo não tem, porque lá ator nulo
 * é admin excluído depois; e o marcador não mostra nada do registro, nem a categoria,
 * nem o motivo escrito, nem quem decidiu (App\Support\Suppression\HistoryGap,
 * .ai/rules/public-lookup.md).
 */
class SuppressionTombstoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_chassis_says_how_many_records_the_team_removed_and_when(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $maintenance = $this->maintenance($vehicle);

        $this->suppress($maintenance, SuppressionCategory::ConfirmedFraud, '2026-11-20 10:00');

        $this->search($vehicle)
            ->assertOk()
            ->assertSee('1 registro removido pela equipe em 11/2026');
    }

    /**
     * O caso do contra-argumento, e o motivo de a categoria vir antes da lápide: laudo ou OS lançado
     * no chassi errado nunca foi daquele carro. Marcar lacuna ali é ruído para quem compra e
     * injustiça com quem vende — e no chassi certo não há lacuna a mostrar.
     */
    public function test_a_record_removed_for_the_wrong_chassis_leaves_no_mark(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $maintenance = $this->maintenance($vehicle);

        $this->suppress($maintenance, SuppressionCategory::WrongChassis, '2026-11-20 10:00');

        $this->search($vehicle)->assertOk()->assertDontSee('removido pela equipe');
    }

    /**
     * Supressão anterior à categoria obrigatória: "não classificado" não é afirmação de que a lacuna
     * não existe. A única categoria que dispensa o marcador afirma algo positivo ("este registro não
     * era deste veículo"), e isso alguém precisa ter afirmado.
     */
    public function test_a_suppression_with_no_category_still_counts(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $maintenance = $this->maintenance($vehicle);

        $maintenance->forceFill([
            'hidden_from_public_at' => '2026-11-20 13:00',
            'hidden_by_user_id' => $this->admin()->id,
            'hidden_reason' => 'Removido antes de a categoria existir.',
        ])->saveQuietly();

        $this->search($vehicle)->assertOk()->assertSee('1 registro removido pela equipe em 11/2026');
    }

    /**
     * O que o **proprietário** ocultou no fluxo antigo não é ato da equipe: dizer "a equipe removeu"
     * ali seria falso, e anunciar que o registro existiu republicaria parte do que ele se opôs a
     * publicar. É a mesma distinção que o hodômetro e a página de código removido fazem.
     */
    public function test_what_the_owner_hid_in_the_old_flow_is_not_attributed_to_the_team(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $maintenance = $this->maintenance($vehicle);

        $maintenance->forceFill([
            'hidden_from_public_at' => '2026-11-20 13:00',
            'hidden_by_user_id' => null,
        ])->saveQuietly();

        $this->search($vehicle)->assertOk()->assertDontSee('removido pela equipe');
    }

    /**
     * No laudo não existe o fluxo do proprietário: `hidden_*` só é escrito pela equipe
     * (InspectionPublicVisibilityService), então ator nulo ali é supressão de equipe cujo admin foi
     * excluído depois — a FK é `nullOnDelete`, e é o estado que o backfill da trilha já tratou assim.
     * Exigir ator esconderia a lacuna justamente onde a página de código removido e o número da
     * política continuam contando o registro.
     */
    public function test_a_report_suppressed_by_a_since_deleted_admin_still_counts(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $inspection = $this->inspection($vehicle);

        $this->suppress($inspection, SuppressionCategory::ConfirmedFraud, '2026-11-20 10:00');

        // O admin sai da linha; o ato fica.
        $inspection->fresh()->forceFill(['hidden_by_user_id' => null])->saveQuietly();

        $this->search($vehicle)->assertOk()->assertSee('1 registro removido pela equipe em 11/2026');
    }

    public function test_a_suppressed_report_counts_too_and_the_mark_names_the_most_recent_month(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();

        $this->suppress($this->maintenance($vehicle), SuppressionCategory::LegalRequirement, '2026-10-05 10:00');
        $this->suppress($this->inspection($vehicle), SuppressionCategory::ConfirmedFraud, '2026-11-20 10:00');

        $this->search($vehicle)
            ->assertOk()
            ->assertSee('2 registros removidos pela equipe, o mais recente em 11/2026');
    }

    public function test_the_mark_shows_nothing_of_the_record_and_nothing_of_the_decision(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $maintenance = $this->maintenance($vehicle, ['maintenance_type' => 'Retifica de motor']);

        $this->suppress(
            $maintenance,
            SuppressionCategory::ConfirmedFraud,
            '2026-11-20 10:00',
            reason: 'Nota fiscal adulterada pela oficina.',
            adminName: 'Marina da Equipe RevisaLog',
        );

        $response = $this->search($vehicle)->assertOk();

        $response->assertSee('1 registro removido pela equipe em 11/2026');
        $response->assertDontSee('Nota fiscal adulterada');
        $response->assertDontSee('Marina da Equipe RevisaLog');
        $response->assertDontSee(SuppressionCategory::ConfirmedFraud->label());
        $response->assertDontSee('Retifica de motor');

        // A política é o que separa marcador de insinuação: ela diz quem remove e em que situações.
        $response->assertSee(route('legal.removals'), false);
    }

    public function test_putting_the_record_back_takes_the_mark_down(): void
    {
        [, $vehicle] = $this->ownerWithVehicle();
        $maintenance = $this->maintenance($vehicle);
        $admin = $this->admin();

        app(MaintenancePublicVisibilityService::class)->hide($maintenance, $admin, null, SuppressionCategory::ConfirmedFraud);
        app(MaintenancePublicVisibilityService::class)->restore($maintenance->fresh(), $admin);

        $this->search($vehicle)->assertOk()->assertDontSee('removido pela equipe');
    }

    /**
     * A conta é do chassi, não do leitor: o dono vê o mesmo marcador que o comprador, porque o
     * registro saiu da ficha dele também.
     */
    public function test_the_owner_reads_the_same_mark_on_the_vehicle_page(): void
    {
        [$owner, $vehicle] = $this->ownerWithVehicle();

        $this->suppress($this->maintenance($vehicle), SuppressionCategory::ConfirmedFraud, '2026-11-20 10:00');

        $this->actingAs($owner->fresh())
            ->get(route('user.vehicles.show', $vehicle))
            ->assertOk()
            ->assertSee('1 registro removido pela equipe em 11/2026');
    }

    /**
     * O PDF é o documento que o comprador leva, e é nele que a divergência entre "o que eu exportei"
     * e "o que a ficha mostra hoje" aparece. A lápide vai junto, e aponta a política.
     */
    public function test_the_history_pdf_carries_the_mark(): void
    {
        Storage::fake('public');
        $this->fakeCoversDisk('r2');

        [$owner, $vehicle] = $this->ownerWithVehicle();
        $this->maintenance($vehicle);
        $this->suppress($this->maintenance($vehicle), SuppressionCategory::ConfirmedFraud, '2026-11-20 10:00');

        $exporter = app(VehicleMaintenancePdfExporter::class);
        $file = $exporter->generate($vehicle->fresh(), viewer: $owner->fresh());

        try {
            $text = DemoWarrantyPdfValidator::extractText($file['content']);

            $this->assertStringContainsString('1 registro removido pela equipe em 11/2026', $text);
            $this->assertStringContainsString('revisalog.com.br/politica-de-remocao', $text);
        } finally {
            $exporter->cleanupTemps($file['temps']);
        }
    }

    private function search(Vehicle $vehicle): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->asUser()->create()->fresh())
            ->get(route('vehicle.search', ['identifier' => $vehicle->license_plate]));
    }

    private function suppress(
        Maintenance|VehicleInspection $record,
        SuppressionCategory $category,
        string $removedAt,
        ?string $reason = null,
        string $adminName = 'Equipe RevisaLog',
    ): void {
        $admin = $this->admin($adminName);

        // A supressão passa pelos serviços de verdade (estado + trilha + hodômetro) e só depois a
        // data é fixada, para o mês conferido aqui não depender do dia em que o teste roda.
        $this->travelTo(Carbon::parse($removedAt, 'America/Sao_Paulo'));

        try {
            if ($record instanceof Maintenance) {
                app(MaintenancePublicVisibilityService::class)->hide($record, $admin, $reason, $category);
            } else {
                app(InspectionPublicVisibilityService::class)->hide($record, $admin, $reason, $category);
            }
        } finally {
            $this->travelBack();
        }
    }

    private function admin(string $name = 'Equipe RevisaLog'): User
    {
        return User::factory()->asUser()->asAdmin()->create(['name' => $name])->fresh();
    }

    /**
     * @return array{0: User, 1: Vehicle}
     */
    private function ownerWithVehicle(): array
    {
        $owner = User::factory()->asUser()->create();
        $vehicle = Vehicle::factory()->create(['license_plate' => 'ABC1D23']);
        $this->attachVehicleToUser($owner, $vehicle);

        return [$owner->fresh(), $vehicle->fresh()];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function maintenance(Vehicle $vehicle, array $attributes = []): Maintenance
    {
        return Maintenance::factory()->sealedByWorkshop()->create(array_merge([
            'vehicle_id' => $vehicle->id,
            'workshop_id' => Workshop::factory()->create()->id,
        ], $attributes))->fresh();
    }

    private function inspection(Vehicle $vehicle): VehicleInspection
    {
        return VehicleInspection::factory()->create([
            'vehicle_id' => $vehicle->id,
            'workshop_id' => Workshop::factory()->create()->id,
        ])->fresh();
    }
}
