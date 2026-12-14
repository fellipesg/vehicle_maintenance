<?php

namespace Tests\Feature\Api;

use App\Enums\WorkshopStatus;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A situação da análise do cadastro da oficina (`workshops.status`) nas respostas da API, para o app
 * esconder as ações de escrita **antes** do formulário em vez de esperar o 403 do
 * EnsureWorkshopApproved (tests/Feature/WorkshopApprovalGateTest.php guarda o portão em si).
 *
 * São duas chaves, com o mesmo vocabulário do enum e do admin: `workshop_status` no UserResource
 * (GET /api/v1/me, login e cadastro) e `status` no WorkshopResource. As duas só existem para a
 * conta dona da oficina e para o admin — o WorkshopResource é também o diretório público, aberto a
 * visitante, e o autor/selador aninhado de uma OS, que o proprietário do veículo lê.
 */
class WorkshopReviewStatusApiTest extends TestCase
{
    use RefreshDatabase;

    private function workshopUser(WorkshopStatus $status): User
    {
        $user = User::factory()->asWorkshop()->create();
        $user->workshop->forceFill(['status' => $status])->save();

        return $user->fresh();
    }

    public function test_workshop_account_under_review_reads_its_status_in_me(): void
    {
        $this->actingAsApiUser($this->workshopUser(WorkshopStatus::Pending));

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.workshop_status', WorkshopStatus::Pending->value);
    }

    public function test_approved_workshop_account_reads_its_status_in_me(): void
    {
        $this->actingAsApiUser($this->workshopUser(WorkshopStatus::Approved));

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.workshop_status', WorkshopStatus::Approved->value);
    }

    public function test_rejected_workshop_account_reads_its_status_in_me(): void
    {
        $this->actingAsApiUser($this->workshopUser(WorkshopStatus::Rejected));

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.workshop_status', WorkshopStatus::Rejected->value);
    }

    /**
     * O app guarda o usuário do login: sem a chave aqui ele só saberia da espera no /me seguinte.
     */
    public function test_the_login_response_already_carries_the_status(): void
    {
        $user = $this->workshopUser(WorkshopStatus::Pending);
        $user->forceFill(['email' => 'oficina@example.com', 'password' => bcrypt('password123')])->save();

        $this->postJson('/api/v1/login', [
            'email' => 'oficina@example.com',
            'password' => 'password123',
            'portal' => 'oficina',
        ])->assertOk()
            ->assertJsonPath('data.user.workshop_status', WorkshopStatus::Pending->value);
    }

    /**
     * Conta de oficina que ainda não cadastrou a oficina passa pelo portão de propósito (não há o
     * que conferir). A chave existe com null, e não some: "ainda não cadastrei" é outro estado que
     * "não é a minha conta", e o app precisa distinguir os dois.
     */
    public function test_workshop_account_without_a_workshop_row_gets_the_key_with_null(): void
    {
        $user = User::factory()->asWorkshop()->create();
        $user->workshop()->delete();

        $this->actingAsApiUser($user->fresh());

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.workshop_status', null);
    }

    public function test_owner_account_has_no_workshop_status_key(): void
    {
        $this->actingAsApiUser();

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonMissingPath('data.workshop_status');
    }

    public function test_workshop_account_reads_the_status_on_its_own_workshop(): void
    {
        $user = $this->workshopUser(WorkshopStatus::Pending);
        $this->actingAsApiUser($user);

        $this->getJson("/api/v1/workshops/{$user->workshop->id}")
            ->assertOk()
            ->assertJsonPath('data.status', WorkshopStatus::Pending->value);
    }

    public function test_admin_reads_the_status_on_any_workshop(): void
    {
        $user = $this->workshopUser(WorkshopStatus::Rejected);
        $this->actingAsApiUser(User::factory()->asAdmin()->create());

        $this->getJson("/api/v1/workshops/{$user->workshop->id}")
            ->assertOk()
            ->assertJsonPath('data.status', WorkshopStatus::Rejected->value);
    }

    /**
     * O diretório de oficinas é aberto (fica fora do auth:sanctum). A resposta da equipe sobre o
     * cadastro de uma empresa não é dado de diretório.
     */
    public function test_the_public_directory_never_exposes_the_status(): void
    {
        $user = $this->workshopUser(WorkshopStatus::Pending);

        $this->getJson('/api/v1/workshops')
            ->assertOk()
            ->assertJsonPath('data.0.id', $user->workshop->id)
            ->assertJsonMissingPath('data.0.status');

        $this->getJson("/api/v1/workshops/{$user->workshop->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $user->workshop->id)
            ->assertJsonMissingPath('data.status');
    }

    public function test_another_workshop_account_does_not_read_this_workshops_status(): void
    {
        $owner = $this->workshopUser(WorkshopStatus::Pending);
        $this->actingAsApiUser($this->workshopUser(WorkshopStatus::Approved));

        $this->getJson("/api/v1/workshops/{$owner->workshop->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $owner->workshop->id)
            ->assertJsonMissingPath('data.status');
    }

    public function test_an_owner_account_does_not_read_the_status_of_the_workshop_that_wrote_the_record(): void
    {
        $workshopUser = $this->workshopUser(WorkshopStatus::Pending);
        $owner = $this->actingAsApiUser();
        $vehicle = Vehicle::factory()->create();
        $this->attachVehicleToUser($owner, $vehicle);

        Maintenance::factory()->create([
            'vehicle_id' => $vehicle->id,
            'user_id' => $owner->id,
            'tenant_id' => $owner->tenant_id,
            'workshop_id' => $workshopUser->workshop->id,
        ]);

        $this->getJson('/api/v1/maintenances')
            ->assertOk()
            ->assertJsonPath('data.0.workshop.id', $workshopUser->workshop->id)
            ->assertJsonMissingPath('data.0.workshop.status');
    }

    /**
     * O autor de uma OS viaja aninhado como UserResource (MaintenanceController carrega
     * `user.workshop`): a conta de oficina ali também não leva a situação da análise.
     */
    public function test_the_nested_author_of_a_record_does_not_carry_the_workshop_status(): void
    {
        $workshopUser = $this->workshopUser(WorkshopStatus::Pending);
        $owner = $this->actingAsApiUser();
        $vehicle = Vehicle::factory()->create();
        $this->attachVehicleToUser($owner, $vehicle);

        Maintenance::factory()->create([
            'vehicle_id' => $vehicle->id,
            'user_id' => $workshopUser->id,
            'tenant_id' => $owner->tenant_id,
            'workshop_id' => $workshopUser->workshop->id,
        ]);

        $this->getJson('/api/v1/maintenances')
            ->assertOk()
            ->assertJsonPath('data.0.user.id', $workshopUser->id)
            ->assertJsonMissingPath('data.0.user.workshop_status');
    }
}
