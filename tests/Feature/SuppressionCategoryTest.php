<?php

namespace Tests\Feature;

use App\Enums\SuppressionCategory;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\Workshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A categoria do motivo de uma supressão (App\Enums\SuppressionCategory), nos dois lados.
 *
 * Por que ela é obrigatória e o texto livre não: o texto explica o caso para quem lê a trilha, mas
 * não é legível por código. A lacuna que a supressão deixa no histórico do chassi precisa ser tratada
 * de formas diferentes conforme a razão — OS lançada no chassi errado não deixa lacuna alguma, fraude
 * confirmada deixa —, e decidir isso lendo uma string digitada por uma pessoa é decidir por palpite.
 * Supressão gravada sem categoria não pode ser classificada depois sem adivinhar o que ela quis dizer.
 *
 * A coluna segue anulável para as linhas antigas, que não ganham categoria retroativa: "não
 * classificado" é o que elas são, e inventar uma é o mesmo erro que o backfill da trilha evitou.
 */
class SuppressionCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_suppressing_a_report_without_a_category_is_refused(): void
    {
        $inspection = $this->inspection();

        $this->actingAs($this->admin())
            ->post(route('admin.inspections.hide', $inspection), ['hidden_reason' => 'Fraude confirmada.'])
            ->assertSessionHasErrors('hidden_reason_category');

        $this->assertNull($inspection->fresh()->hidden_from_public_at);
        $this->assertCount(0, $inspection->fresh()->visibilityEvents);
    }

    public function test_suppressing_a_service_order_without_a_category_is_refused(): void
    {
        $maintenance = $this->maintenance();

        $this->actingAs($this->admin())
            ->post(route('admin.maintenances.hide', $maintenance), ['hidden_reason' => 'Fraude confirmada.'])
            ->assertSessionHasErrors('hidden_reason_category');

        $this->assertNull($maintenance->fresh()->hidden_from_public_at);
    }

    public function test_a_category_outside_the_list_is_refused(): void
    {
        $inspection = $this->inspection();

        $this->actingAs($this->admin())
            ->post(route('admin.inspections.hide', $inspection), ['hidden_reason_category' => 'nao_gostei'])
            ->assertSessionHasErrors('hidden_reason_category');

        $this->assertNull($inspection->fresh()->hidden_from_public_at);
    }

    /**
     * A categoria vai para o estado **e** para a trilha. Só no estado ela desapareceria na devolução,
     * junto com as outras colunas; só na trilha o código teria de reconstruí-la por evento.
     */
    public function test_the_category_lands_on_the_report_and_on_its_trail(): void
    {
        $inspection = $this->inspection();

        $this->actingAs($this->admin())->post(route('admin.inspections.hide', $inspection), [
            'hidden_reason' => 'Laudo emitido para outro chassi.',
            'hidden_reason_category' => SuppressionCategory::WrongChassis->value,
        ])->assertSessionHas('success');

        $inspection->refresh();

        $this->assertSame(SuppressionCategory::WrongChassis, $inspection->hidden_reason_category);
        $this->assertSame(SuppressionCategory::WrongChassis, $inspection->visibilityEvents->first()->reason_category);
    }

    public function test_the_category_lands_on_the_service_order_and_on_its_trail(): void
    {
        $maintenance = $this->maintenance();

        $this->actingAs($this->admin())->post(route('admin.maintenances.hide', $maintenance), [
            'hidden_reason' => 'Fraude confirmada em análise.',
            'hidden_reason_category' => SuppressionCategory::ConfirmedFraud->value,
        ])->assertSessionHas('success');

        $maintenance->refresh();

        $this->assertSame(SuppressionCategory::ConfirmedFraud, $maintenance->hidden_reason_category);
        $this->assertSame(SuppressionCategory::ConfirmedFraud, $maintenance->visibilityEvents->first()->reason_category);
    }

    /**
     * Devolver zera a categoria com as outras colunas de estado, pelo mesmo motivo que zera o nome de
     * quem suprimiu: elas descrevem a supressão **corrente**, e depois da devolução não há nenhuma. O
     * que houve fica na trilha, que a devolução acrescenta em vez de apagar.
     */
    public function test_putting_it_back_clears_the_category_but_not_the_trail(): void
    {
        $admin = $this->admin();
        $inspection = $this->inspection();

        $this->actingAs($admin)->post(route('admin.inspections.hide', $inspection), [
            'hidden_reason_category' => SuppressionCategory::LegalRequirement->value,
        ]);
        $this->actingAs($admin)->post(route('admin.inspections.restore', $inspection));

        $inspection->refresh();

        $this->assertNull($inspection->hidden_reason_category);
        $this->assertSame(
            SuppressionCategory::LegalRequirement,
            $inspection->visibilityEvents->firstWhere('reason_category', '!==', null)->reason_category,
        );
    }

    public function test_the_admin_report_screen_offers_the_categories_and_then_shows_the_one_chosen(): void
    {
        $admin = $this->admin();
        $inspection = $this->inspection();

        $response = $this->actingAs($admin)->get(route('admin.inspections.index'))->assertOk();

        $response->assertSee('Categoria do motivo');

        foreach (SuppressionCategory::cases() as $category) {
            $response->assertSee('value="'.$category->value.'"', false)->assertSee($category->label());
        }

        $this->actingAs($admin)->post(route('admin.inspections.hide', $inspection), [
            'hidden_reason' => 'Laudo emitido para outro chassi.',
            'hidden_reason_category' => SuppressionCategory::WrongChassis->value,
        ]);

        // Uma vez na linha do laudo, uma vez na trilha: as duas leituras que a equipe faz da tela.
        $this->actingAs($admin)
            ->get(route('admin.inspections.index'))
            ->assertOk()
            ->assertSeeInOrder([SuppressionCategory::WrongChassis->label(), 'Suprimido', SuppressionCategory::WrongChassis->label()]);
    }

    public function test_the_admin_service_order_screen_offers_the_categories_and_then_shows_the_one_chosen(): void
    {
        $admin = $this->admin();
        $maintenance = $this->maintenance();

        $this->actingAs($admin)
            ->get(route('admin.maintenances.index'))
            ->assertOk()
            ->assertSee('Categoria do motivo')
            ->assertSee('value="'.SuppressionCategory::ConfirmedFraud->value.'"', false);

        $this->actingAs($admin)->post(route('admin.maintenances.hide', $maintenance), [
            'hidden_reason_category' => SuppressionCategory::ConfirmedFraud->value,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.maintenances.index'))
            ->assertOk()
            ->assertSee(SuppressionCategory::ConfirmedFraud->label());
    }

    private function admin(): User
    {
        return User::factory()->asUser()->asAdmin()->create(['name' => 'Equipe RevisaLog'])->fresh();
    }

    private function inspection(): VehicleInspection
    {
        return VehicleInspection::factory()->create([
            'vehicle_id' => Vehicle::factory()->create()->id,
            'workshop_id' => Workshop::factory()->create()->id,
        ]);
    }

    private function maintenance(): Maintenance
    {
        $workshop = Workshop::factory()->create();

        $maintenance = Maintenance::factory()->create([
            'vehicle_id' => Vehicle::factory()->create()->id,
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
