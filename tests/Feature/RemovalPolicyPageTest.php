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
use App\Support\Seo\LlmsTxt;
use App\Support\Suppression\RemovalReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A política de remoção de registros (/politica-de-remocao) e o número agregado dela.
 *
 * Por que a página existe: a equipe precisa da alavanca — chassi trocado, fraude confirmada, ordem
 * judicial —, mas política não declarada é lida como política arbitrária. A página diz quem decide, em
 * que situações, a pedido de quem, o que fica gravado e o que o público passa a ver no lugar. O
 * agregado ("N registros removidos nos últimos 12 meses") é o que permite ao comprador saber se a
 * lápide que ele viu num chassi é rotina ou exceção, e não custa privacidade nenhuma: não identifica
 * veículo, proprietário nem oficina.
 *
 * O texto mora em config/legal.php e só afirma o que o código sustenta, pela régua que
 * .ai/rules/seo.md aplica à página /sobre.
 */
class RemovalPolicyPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_says_who_removes_and_in_which_situations(): void
    {
        $response = $this->get(route('legal.removals'))->assertOk();

        $response->assertSee('Política de remoção de registros');
        $response->assertSee('Somente a equipe do RevisaLog');

        // As três situações da página são as três categorias do enum, não uma lista paralela.
        foreach (SuppressionCategory::cases() as $category) {
            $response->assertSee($category->label());
        }

        // E o que a página promete não remover.
        $response->assertSee('é recusado');
        $response->assertSee(config('legal.removal_policy_version'));
    }

    /**
     * Página pública e indexável: uma política que só quem tem conta pode ler não declara nada.
     */
    public function test_a_visitor_reads_it_without_an_account(): void
    {
        $this->get(route('legal.removals'))
            ->assertOk()
            ->assertDontSee('noindex', false);
    }

    public function test_the_aggregate_counts_what_the_team_removed_in_the_last_twelve_months(): void
    {
        $vehicle = $this->vehicle();

        $this->suppress($this->maintenance($vehicle), SuppressionCategory::ConfirmedFraud);
        $this->suppress($this->maintenance($vehicle), SuppressionCategory::ConfirmedFraud);
        $this->suppress($this->inspection($vehicle), SuppressionCategory::LegalRequirement);

        $this->get(route('legal.removals'))
            ->assertOk()
            ->assertSee('3 registros removidos');

        $this->assertSame(
            [
                'Chassi errado' => 0,
                'Fraude confirmada' => 2,
                'Exigência legal' => 1,
            ],
            $this->countsByLabel(),
        );
    }

    public function test_a_removal_older_than_twelve_months_is_out_of_the_count(): void
    {
        $vehicle = $this->vehicle();

        $this->travelTo(now()->subMonths(13));
        $this->suppress($this->maintenance($vehicle), SuppressionCategory::ConfirmedFraud);
        $this->travelBack();

        $this->get(route('legal.removals'))
            ->assertOk()
            ->assertSee('0 registros removidos')
            ->assertSee('Nenhum registro foi removido do histórico nesse período.');
    }

    /**
     * A conta vem da trilha, não das colunas de estado: devolver o registro ao histórico zera o
     * estado, e um registro que esteve três meses fora do ar foi removido de verdade. Removido duas
     * vezes continua sendo **um** registro, e vale a categoria da remoção mais recente — sem isso o
     * total e a divisão por categoria discordariam na própria página.
     */
    public function test_a_record_removed_twice_counts_once_with_its_latest_category(): void
    {
        $vehicle = $this->vehicle();
        $maintenance = $this->maintenance($vehicle);
        $admin = $this->admin();
        $visibility = app(MaintenancePublicVisibilityService::class);

        $visibility->hide($maintenance, $admin, null, SuppressionCategory::ConfirmedFraud);
        $visibility->restore($maintenance->fresh(), $admin);
        $visibility->hide($maintenance->fresh(), $admin, null, SuppressionCategory::LegalRequirement);

        $this->get(route('legal.removals'))->assertOk()->assertSee('1 registro removido');

        $this->assertSame(
            ['Chassi errado' => 0, 'Fraude confirmada' => 0, 'Exigência legal' => 1],
            $this->countsByLabel(),
        );
    }

    /**
     * Linha anterior à categoria obrigatória aparece como "não classificado", e não ganha categoria
     * retroativa: inventar classificação para decisão que ninguém classificou é o mesmo erro que o
     * backfill da trilha evitou.
     */
    public function test_a_removal_with_no_category_shows_as_unclassified(): void
    {
        $vehicle = $this->vehicle();

        app(MaintenancePublicVisibilityService::class)->hide($this->maintenance($vehicle), $this->admin());

        $this->get(route('legal.removals'))
            ->assertOk()
            ->assertSee('1 registro removido')
            ->assertSee('Não classificado');

        $this->assertSame(1, $this->countsByLabel()['Não classificado']);
    }

    public function test_the_number_says_nothing_about_the_vehicle_the_owner_or_the_workshop(): void
    {
        $owner = User::factory()->asUser()->create(['name' => 'Joana Proprietária']);
        $vehicle = Vehicle::factory()->create(['license_plate' => 'XYZ9W88', 'chassis' => '9BWZZZ377VT004251']);
        $this->attachVehicleToUser($owner, $vehicle);

        $workshop = Workshop::factory()->create(['name' => 'Oficina do Teste']);
        $maintenance = Maintenance::factory()->sealedByWorkshop()->create([
            'vehicle_id' => $vehicle->id,
            'workshop_id' => $workshop->id,
        ])->fresh();

        app(MaintenancePublicVisibilityService::class)->hide(
            $maintenance,
            $this->admin(),
            'Nota fiscal adulterada pela oficina.',
            SuppressionCategory::ConfirmedFraud,
        );

        $this->get(route('legal.removals'))
            ->assertOk()
            ->assertSee('1 registro removido')
            ->assertDontSee('XYZ9W88')
            ->assertDontSee('9BWZZZ377VT004251')
            ->assertDontSee('Joana Proprietária')
            ->assertDontSee('Oficina do Teste')
            ->assertDontSee('Nota fiscal adulterada');
    }

    public function test_the_footer_the_sitemap_and_the_llms_file_point_at_the_policy(): void
    {
        $this->get(route('home'))->assertOk()->assertSee(route('legal.removals'), false);
        $this->get('/sitemap.xml')->assertOk()->assertSee(route('legal.removals'), false);
        $this->assertStringContainsString(route('legal.removals'), LlmsTxt::body());
    }

    /**
     * @return array<string, int>
     */
    private function countsByLabel(): array
    {
        $counts = [];

        foreach (RemovalReport::lastTwelveMonths()->byCategory as $line) {
            $counts[$line['label']] = $line['count'];
        }

        return $counts;
    }

    private function suppress(Maintenance|VehicleInspection $record, SuppressionCategory $category): void
    {
        $admin = $this->admin();

        if ($record instanceof Maintenance) {
            app(MaintenancePublicVisibilityService::class)->hide($record, $admin, null, $category);

            return;
        }

        app(InspectionPublicVisibilityService::class)->hide($record, $admin, null, $category);
    }

    private function admin(): User
    {
        return User::factory()->asUser()->asAdmin()->create()->fresh();
    }

    private function vehicle(): Vehicle
    {
        return Vehicle::factory()->create(['license_plate' => 'ABC1D23']);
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
