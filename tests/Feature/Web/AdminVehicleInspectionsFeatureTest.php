<?php

namespace Tests\Feature\Web;

use App\Features\VehicleInspections;
use App\Http\Controllers\Web\Admin\VehicleInspectionsFeatureController;
use App\Models\User;
use App\Models\Workshop;
use App\Support\Inspection\InspectionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;
use Tests\Feature\Web\Concerns\InspectsAdminPages;
use Tests\TestCase;

/**
 * O admin liga e desliga a vistoria cautelar (App\Features\VehicleInspections) numa conta de oficina
 * ou na oficina dela.
 *
 * Antes desta tela a funcionalidade inteira estava no ar e apagada: nascia desligada e a única forma
 * de acender a primeira oficina era `tinker` no servidor. O teste que guarda isso é
 * `test_turning_it_on_lights_up_the_issuing_screen` — o resto confere quem pode mexer e onde o
 * interruptor aparece.
 *
 * Loja não entra de propósito, e conta de proprietário também não: quem emite é oficina aprovada, e
 * ligar a flag numa conta que não emite deixaria uma permissão latente sem dono
 * (App\Support\Inspection\InspectionAccess).
 */
class AdminVehicleInspectionsFeatureTest extends TestCase
{
    use InspectsAdminPages;
    use RefreshDatabase;

    public function test_admin_turns_the_feature_on_and_off_for_a_workshop(): void
    {
        $admin = $this->adminUser();
        $workshopUser = User::factory()->asWorkshop()->create()->refresh();
        $workshop = $workshopUser->workshop;
        Log::spy();

        $this->actingAs($admin)
            ->from(route('admin.workshops.index'))
            ->put(route('admin.workshops.vehicle-inspections', $workshop), ['enabled' => '1'])
            ->assertRedirect(route('admin.workshops.index'))
            ->assertSessionHas('success');

        $this->assertTrue(InspectionAccess::isActiveFor($workshop));
        $this->assertTrue(InspectionAccess::allowsIssuing($workshopUser->fresh()));
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['admin_id'] === $admin->id
            && $context['scope_type'] === $workshop->getMorphClass()
            && $context['scope_id'] === $workshop->id
            && $context['enabled'] === true);

        $this->actingAs($admin)
            ->put(route('admin.workshops.vehicle-inspections', $workshop), ['enabled' => '0'])
            ->assertRedirect();

        $this->assertFalse(InspectionAccess::isActiveFor($workshop->fresh()));
        $this->assertFalse(InspectionAccess::allowsIssuing($workshopUser->fresh()));
    }

    /**
     * O ponto da tela: antes dela a vistoria cautelar estava publicada e inacessível, porque a flag
     * nasce desligada e nenhuma tela a ligava. Aqui o caminho é só do produto — admin clica, a
     * oficina passa a ter o formulário.
     */
    public function test_turning_it_on_lights_up_the_issuing_screen(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create()->refresh();

        $this->actingAs($workshopUser->fresh())
            ->get(route('workshop.inspections.create'))
            ->assertOk()
            ->assertSee('data-inspections-feature-off', false)
            ->assertDontSee('data-plate-search', false);

        $this->actingAs($this->adminUser())
            ->put(route('admin.workshops.vehicle-inspections', $workshopUser->workshop), ['enabled' => '1'])
            ->assertRedirect();

        $this->actingAs($workshopUser->fresh())
            ->get(route('workshop.inspections.create'))
            ->assertOk()
            ->assertSee('data-plate-search', false)
            ->assertDontSee('data-inspections-feature-off', false);
    }

    /**
     * O escopo da conta vale junto com o da oficina (InspectionAccess::scopesOf soma os dois), e
     * existe para o dia em que uma oficina tiver mais de um usuário.
     */
    public function test_admin_turns_the_feature_on_for_the_workshop_account_itself(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create()->refresh();

        $this->actingAs($this->adminUser())
            ->put(route('admin.users.vehicle-inspections', $workshopUser), ['enabled' => '1'])
            ->assertRedirect();

        $this->assertTrue(InspectionAccess::isActiveFor($workshopUser->fresh()));
        $this->assertFalse(InspectionAccess::isActiveFor($workshopUser->workshop));
        $this->assertTrue(InspectionAccess::allowsIssuing($workshopUser->fresh()));
    }

    /**
     * Ligar numa conta que não emite não libera nada hoje (a policy exige oficina aprovada) e
     * deixaria uma permissão latente para o dia em que a conta mudasse de tipo. A recusa é explícita
     * em vez de silenciosa para o admin saber que não foi feito.
     */
    public function test_it_refuses_an_account_that_is_not_a_workshop(): void
    {
        $owner = User::factory()->asUser()->create();
        $dealer = User::factory()->asGarage()->create()->refresh();

        foreach ([$owner, $dealer] as $account) {
            $this->actingAs($this->adminUser())
                ->put(route('admin.users.vehicle-inspections', $account), ['enabled' => '1'])
                ->assertRedirect()
                ->assertSessionHasErrors(['enabled' => VehicleInspectionsFeatureController::NOT_A_WORKSHOP_MESSAGE]);

            $this->assertFalse(InspectionAccess::isActiveFor($account->fresh()));
            $this->assertFalse(InspectionAccess::allowsIssuing($account->fresh()));
        }
    }

    public function test_non_admins_cannot_change_the_feature(): void
    {
        $owner = User::factory()->asUser()->create();
        $workshopUser = User::factory()->asWorkshop()->create()->refresh();
        $routes = [
            route('admin.users.vehicle-inspections', $workshopUser),
            route('admin.workshops.vehicle-inspections', $workshopUser->workshop),
        ];

        foreach ($routes as $url) {
            $this->actingAs($owner)->put($url, ['enabled' => '1'])->assertRedirect();
            $this->actingAs($workshopUser->fresh())->put($url, ['enabled' => '1'])->assertRedirect();
        }

        auth()->logout();
        $this->put($routes[0], ['enabled' => '1'])->assertRedirect();

        $this->assertFalse(InspectionAccess::allowsIssuing($workshopUser->fresh()));
    }

    public function test_the_value_is_required_and_boolean(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create()->refresh();

        $this->actingAs($this->adminUser())
            ->put(route('admin.workshops.vehicle-inspections', $workshopUser->workshop), [])
            ->assertSessionHasErrors('enabled');
        $this->actingAs($this->adminUser())
            ->put(route('admin.workshops.vehicle-inspections', $workshopUser->workshop), ['enabled' => 'talvez'])
            ->assertSessionHasErrors('enabled');

        $this->assertFalse(InspectionAccess::isActiveFor($workshopUser->workshop));
    }

    public function test_user_detail_shows_both_toggles_for_a_workshop_account(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create(['name' => 'Oficina do Zé'])->refresh();
        Feature::for($workshopUser->workshop)->activate(VehicleInspections::class);

        $xpath = $this->adminPage($this->actingAs($this->adminUser())->get(route('admin.users.show', $workshopUser)));
        $toggles = $this->adminElements($xpath, '//*[@data-slot="vehicle-inspections-toggle"]');

        $this->assertCount(2, $toggles);
        $this->assertSame('false', $toggles[0]->getAttribute('data-enabled'));
        $this->assertStringContainsString('Ligada pela oficina', $this->adminText($toggles[0]));
        $this->assertSame('true', $toggles[1]->getAttribute('data-enabled'));
        $this->assertSame(
            route('admin.workshops.vehicle-inspections', $workshopUser->workshop),
            $this->adminElement($xpath, './/form', $toggles[1])->getAttribute('action'),
        );
    }

    /**
     * Proprietário e lojista não têm o interruptor: oferecer um botão que o controller recusa seria
     * a oferta falsa que .ai/rules/features.md manda varrer.
     */
    public function test_user_detail_hides_the_toggle_for_accounts_that_do_not_issue(): void
    {
        $owner = User::factory()->asUser()->create();
        $dealer = User::factory()->asGarage()->create()->refresh();

        foreach ([$owner, $dealer] as $account) {
            $xpath = $this->adminPage($this->actingAs($this->adminUser())->get(route('admin.users.show', $account)));

            $this->assertSame([], $this->adminElements($xpath, '//*[@data-slot="vehicle-inspections-toggle"]'));
        }
    }

    /**
     * A flag é metade da resposta: a policy também exige oficina aprovada. Ligar numa oficina em
     * análise não dá erro e não libera nada, então a tela avisa em vez de deixar o admin esperando.
     */
    public function test_user_detail_warns_when_the_workshop_is_not_approved(): void
    {
        $workshopUser = User::factory()->asWorkshop()->create()->refresh();
        $workshopUser->workshop->forceFill(['status' => \App\Enums\WorkshopStatus::Pending])->save();

        $xpath = $this->adminPage($this->actingAs($this->adminUser())->get(route('admin.users.show', $workshopUser)));
        $toggles = $this->adminElements($xpath, '//*[@data-slot="vehicle-inspections-toggle"]');

        $this->assertStringContainsString('ainda não foi aprovada', $this->adminText($toggles[1]));
    }

    public function test_workshop_list_shows_the_state_and_offers_the_opposite_action(): void
    {
        $on = User::factory()->asWorkshop()->create()->refresh();
        $off = Workshop::factory()->create(['name' => 'Vistoria Desligada']);
        Feature::for($on->workshop)->activate(VehicleInspections::class);

        $xpath = $this->adminPage($this->actingAs($this->adminUser())->get(route('admin.workshops.index')));

        $rowOf = fn (int $id) => $this->adminElement($xpath, '//tr[@data-workshop-row="'.$id.'"]');
        $stateOf = fn (int $id) => $this->adminElement($xpath, './/*[@data-slot="vehicle-inspections-status"]', $rowOf($id));
        $actionOf = fn (int $id) => $this->adminElement($xpath, './/*[@data-slot="vehicle-inspections-action"]', $rowOf($id));

        $this->assertSame('true', $stateOf($on->workshop->id)->getAttribute('data-enabled'));
        $this->assertStringContainsString('Vistoria ligada', $this->adminText($stateOf($on->workshop->id)));
        $this->assertSame('Desligar vistoria cautelar', $this->adminText($actionOf($on->workshop->id)));
        $this->assertSame(
            route('admin.workshops.vehicle-inspections', [$on->workshop, 'enabled' => '0']),
            $this->adminElement($xpath, 'ancestor::form', $actionOf($on->workshop->id))->getAttribute('action'),
        );

        $this->assertSame('false', $stateOf($off->id)->getAttribute('data-enabled'));
        $this->assertSame('Ligar vistoria cautelar', $this->adminText($actionOf($off->id)));
        $this->assertSame(
            route('admin.workshops.vehicle-inspections', [$off, 'enabled' => '1']),
            $this->adminElement($xpath, 'ancestor::form', $actionOf($off->id))->getAttribute('action'),
        );
    }

    /**
     * "Nenhuma vistoria emitida" quase sempre é "ninguém ligada ainda", e a tela de vistorias não
     * dizia onde se liga (`.ai/rules/features.md`: varra o que *sugere* a ação).
     */
    public function test_the_empty_inspections_list_points_at_the_workshops_list(): void
    {
        $this->actingAs($this->adminUser())
            ->get(route('admin.inspections.index'))
            ->assertOk()
            ->assertSee('desligada por padrão');

        // O menu do admin também linka /admin/oficinas: a asserção é o botão do estado vazio.
        $xpath = $this->adminPage($this->actingAs($this->adminUser())->get(route('admin.inspections.index')));
        $lever = $this->adminElement($xpath, '//*[@data-slot="inspections-feature-lever"]');

        $this->assertSame(route('admin.workshops.index'), $lever->getAttribute('href'));
        $this->assertSame('Ligar em uma oficina', $this->adminText($lever));
    }
}
