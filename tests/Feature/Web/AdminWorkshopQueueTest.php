<?php

namespace Tests\Feature\Web;

use App\Enums\WorkshopStatus;
use App\Http\Controllers\Web\Admin\WorkshopController;
use App\Models\User;
use App\Models\Workshop;
use App\Notifications\WorkshopApprovalDecidedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Web\Concerns\InspectsAdminPages;
use Tests\TestCase;

/**
 * Fila de análise das oficinas em /admin/oficinas. A página continua sendo o diretório (busca,
 * mapa, selos): a análise entra como aba, com o contador de pendentes.
 */
class AdminWorkshopQueueTest extends TestCase
{
    use InspectsAdminPages;
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->asAdmin()->create();
    }

    public function test_the_list_shows_the_review_state_and_the_cnpj(): void
    {
        $workshop = Workshop::factory()->pending()->create([
            'name' => 'Oficina Em Análise',
            'cnpj' => '12345678000190',
        ]);

        $this->actingAs($this->admin())
            ->get(route('admin.workshops.index'))
            ->assertOk()
            ->assertSee('Oficina Em Análise')
            ->assertSee('Em análise')
            ->assertSee('12.345.678/0001-90')
            ->assertSee('data-workshop-row="'.$workshop->id.'"', escape: false);
    }

    public function test_the_default_tab_keeps_showing_every_workshop(): void
    {
        Workshop::factory()->pending()->create(['name' => 'Pendente Mecânica']);
        Workshop::factory()->create(['name' => 'Aprovada Mecânica']);

        $this->actingAs($this->admin())
            ->get(route('admin.workshops.index'))
            ->assertOk()
            ->assertSee('Pendente Mecânica')
            ->assertSee('Aprovada Mecânica');
    }

    public function test_the_pending_tab_filters_to_the_queue(): void
    {
        Workshop::factory()->pending()->create(['name' => 'Pendente Mecânica']);
        Workshop::factory()->create(['name' => 'Aprovada Mecânica']);

        $this->actingAs($this->admin())
            ->get(route('admin.workshops.index', ['filtro' => WorkshopStatus::Pending->value]))
            ->assertOk()
            ->assertSee('Pendente Mecânica')
            ->assertDontSee('Aprovada Mecânica');
    }

    public function test_admin_approves_a_workshop_and_the_account_is_notified(): void
    {
        Notification::fake();

        $user = User::factory()->asWorkshop()->create();
        $workshop = $user->workshop;
        $workshop->forceFill(['status' => WorkshopStatus::Pending])->save();

        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.workshops.approve', $workshop))
            ->assertRedirect()
            ->assertSessionHas('success', "Oficina {$workshop->name} aprovada.");

        $workshop->refresh();

        $this->assertSame(WorkshopStatus::Approved, $workshop->status);
        $this->assertSame($admin->id, $workshop->reviewed_by);
        $this->assertNotNull($workshop->reviewed_at);

        Notification::assertSentTo(
            $user,
            WorkshopApprovalDecidedNotification::class,
            fn (WorkshopApprovalDecidedNotification $notification): bool => $notification->status === WorkshopStatus::Approved,
        );
    }

    public function test_admin_rejects_a_workshop_with_a_reason(): void
    {
        Notification::fake();

        $user = User::factory()->asWorkshop()->create();
        $workshop = $user->workshop;
        $workshop->forceFill(['status' => WorkshopStatus::Pending])->save();

        $this->actingAs($this->admin())
            ->post(route('admin.workshops.reject', $workshop), ['review_notes' => 'CNPJ não encontrado.'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $workshop->refresh();

        $this->assertSame(WorkshopStatus::Rejected, $workshop->status);
        $this->assertSame('CNPJ não encontrado.', $workshop->review_notes);

        Notification::assertSentTo(
            $user,
            WorkshopApprovalDecidedNotification::class,
            fn (WorkshopApprovalDecidedNotification $notification): bool => $notification->status === WorkshopStatus::Rejected,
        );
    }

    /**
     * A decisão fica na coluna "Análise", ao lado do selo de situação. Na última coluna, sem
     * título, ela ficava fora da área visível da tabela (que rola na horizontal) e o admin não
     * achava como aprovar.
     */
    public function test_the_list_puts_the_decision_in_the_review_column(): void
    {
        $pending = Workshop::factory()->pending()->create();
        $approved = Workshop::factory()->create();

        $xpath = $this->adminPage($this->actingAs($this->admin())->get(route('admin.workshops.index')));

        $review = $this->adminElement($xpath, '//tr[@data-workshop-row="'.$pending->id.'"]//td[@data-slot="workshop-review"]');
        $this->adminElement($xpath, './/form[@action="'.route('admin.workshops.approve', $pending).'"]', $review);
        $this->adminElement($xpath, './/form[@action="'.route('admin.workshops.reject', $pending).'"]', $review);

        $this->assertSame([], $this->adminElements($xpath, '//tr[@data-workshop-row="'.$approved->id.'"]//td[@data-slot="workshop-review"]//form'));
    }

    public function test_the_account_page_decides_a_pending_workshop(): void
    {
        Notification::fake();

        $user = User::factory()->asWorkshop()->create();
        $workshop = $user->workshop;
        $workshop->forceFill(['status' => WorkshopStatus::Pending, 'cnpj' => '12345678000190'])->save();
        $admin = $this->admin();

        $xpath = $this->adminPage($this->actingAs($admin)->get(route('admin.users.show', $user)));

        $card = $this->adminElement($xpath, '//*[@id="oficina-vinculada"]');
        $this->assertStringContainsString('Em análise', $this->adminText($this->adminElement($xpath, './/*[@data-slot="workshop-review"]', $card)));
        $this->assertStringContainsString('12.345.678/0001-90', $this->adminText($card));
        $this->adminElement($xpath, './/form[@action="'.route('admin.workshops.approve', $workshop).'"]', $card);
        $this->adminElement($xpath, './/form[@action="'.route('admin.workshops.reject', $workshop).'"]', $card);

        $this->from(route('admin.users.show', $user))
            ->post(route('admin.workshops.approve', $workshop))
            ->assertRedirect(route('admin.users.show', $user));

        $this->assertSame(WorkshopStatus::Approved, $workshop->fresh()->status);
    }

    public function test_the_account_page_of_an_approved_workshop_only_offers_to_reject(): void
    {
        $user = User::factory()->asWorkshop()->create();
        $workshop = $user->workshop;

        $xpath = $this->adminPage($this->actingAs($this->admin())->get(route('admin.users.show', $user)));

        $card = $this->adminElement($xpath, '//*[@id="oficina-vinculada"]');
        $this->assertSame([], $this->adminElements($xpath, './/form[@action="'.route('admin.workshops.approve', $workshop).'"]', $card));
        $this->adminElement($xpath, './/form[@action="'.route('admin.workshops.reject', $workshop).'"]', $card);
    }

    /**
     * Sem o cast de reviewed_at, a primeira oficina decidida derrubava a lista inteira com 500
     * ("Call to a member function format() on string"): a coluna "Análise" formata a data.
     */
    public function test_the_list_still_opens_after_a_decision(): void
    {
        $workshop = Workshop::factory()->pending()->create(['name' => 'Oficina Decidida']);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.workshops.approve', $workshop));

        $this->get(route('admin.workshops.index'))
            ->assertOk()
            ->assertSee('Oficina Decidida')
            ->assertSee($workshop->fresh()->reviewed_at->format('d/m/Y H:i'))
            ->assertSee($admin->name);
    }

    public function test_a_rejected_workshop_can_only_be_approved(): void
    {
        $user = User::factory()->asWorkshop()->create();
        $workshop = $user->workshop;
        $workshop->forceFill(['status' => WorkshopStatus::Rejected])->save();
        $admin = $this->admin();

        $list = $this->adminPage($this->actingAs($admin)->get(route('admin.workshops.index')));
        $row = $this->adminElement($list, '//tr[@data-workshop-row="'.$workshop->id.'"]');
        $this->adminElement($list, './/td[@data-slot="workshop-review"]//form[@action="'.route('admin.workshops.approve', $workshop).'"]', $row);
        $this->assertSame([], $this->adminElements($list, './/form[@action="'.route('admin.workshops.reject', $workshop).'"]', $row));

        $account = $this->adminPage($this->get(route('admin.users.show', $user)));
        $card = $this->adminElement($account, '//*[@id="oficina-vinculada"]');
        $this->adminElement($account, './/form[@action="'.route('admin.workshops.approve', $workshop).'"]', $card);
        $this->assertSame([], $this->adminElements($account, './/form[@action="'.route('admin.workshops.reject', $workshop).'"]', $card));
    }

    /**
     * Aprovada sai da coluna "Análise", mas a revogação fica no menu ⋯ da linha, confirmada.
     * Oficina sem conta (user_id nulo) não tem a página de conta: o menu é o único caminho.
     */
    public function test_an_approved_workshop_without_an_account_can_still_be_revoked_from_the_list(): void
    {
        $workshop = Workshop::factory()->create(['user_id' => null]);

        $xpath = $this->adminPage($this->actingAs($this->admin())->get(route('admin.workshops.index')));

        $row = $this->adminElement($xpath, '//tr[@data-workshop-row="'.$workshop->id.'"]');
        $form = $this->adminElement($xpath, './/form[@action="'.route('admin.workshops.reject', $workshop).'"]', $row);
        $button = $this->adminElement($xpath, './/button[@type="submit"]', $form);
        $this->assertSame('Revogar aprovação', $this->adminText($button));
        $this->assertNotSame('', $button->getAttribute('data-confirm'));
        $this->assertSame('danger', $button->getAttribute('data-confirm-variant'));
    }

    public function test_the_reject_forms_ask_for_confirmation(): void
    {
        $user = User::factory()->asWorkshop()->create();
        $approved = $user->workshop;
        $pending = Workshop::factory()->pending()->create();

        $account = $this->adminPage($this->actingAs($this->admin())->get(route('admin.users.show', $user)));
        $form = $this->adminElement($account, '//*[@id="oficina-vinculada"]//form[@action="'.route('admin.workshops.reject', $approved).'"]');
        $this->assertStringContainsString('perde o acesso', $form->getAttribute('data-confirm'));
        $this->assertSame('danger', $form->getAttribute('data-confirm-variant'));

        $list = $this->adminPage($this->get(route('admin.workshops.index')));
        $form = $this->adminElement($list, '//td[@data-slot="workshop-review"]//form[@action="'.route('admin.workshops.reject', $pending).'"]');
        $this->assertNotSame('', $form->getAttribute('data-confirm'));
    }

    /**
     * Cada linha tem o seu "Motivo": a recusa que falhou volta com o texto e o erro só na oficina
     * enviada, não em todas as que estão em análise.
     */
    public function test_a_failed_rejection_comes_back_only_on_its_own_row(): void
    {
        $sent = Workshop::factory()->pending()->create();
        $other = Workshop::factory()->pending()->create();
        $reason = str_repeat('a', 1001);

        $this->actingAs($this->admin())
            ->from(route('admin.workshops.index'))
            ->post(route('admin.workshops.reject', $sent), ['review_notes' => $reason])
            ->assertRedirect(route('admin.workshops.index'))
            ->assertSessionHasErrors(['review_notes'], null, WorkshopController::reviewBag($sent));

        $this->assertSame(WorkshopStatus::Pending, $sent->fresh()->status);

        $xpath = $this->adminPage($this->get(route('admin.workshops.index')));

        $sentInput = $this->adminElement($xpath, '//input[@id="oficina-'.$sent->id.'-motivo-recusa"]');
        $this->assertSame($reason, $sentInput->getAttribute('value'));
        $this->assertSame('true', $sentInput->getAttribute('aria-invalid'));
        $this->adminElement($xpath, '//*[@id="oficina-'.$sent->id.'-motivo-recusa-erro"]');

        $otherInput = $this->adminElement($xpath, '//input[@id="oficina-'.$other->id.'-motivo-recusa"]');
        $this->assertSame('', $otherInput->getAttribute('value'));
        $this->assertFalse($otherInput->hasAttribute('aria-invalid'));
        $this->assertSame([], $this->adminElements($xpath, '//*[@id="oficina-'.$other->id.'-motivo-recusa-erro"]'));
    }

    public function test_only_an_admin_decides(): void
    {
        $workshop = Workshop::factory()->pending()->create();

        // O middleware 'admin' manda embora com redirect, como em admin.garages.
        $this->actingAs(User::factory()->asUser()->create())
            ->post(route('admin.workshops.approve', $workshop))
            ->assertRedirect();

        $this->actingAs(User::factory()->asWorkshop()->create())
            ->post(route('admin.workshops.approve', $workshop))
            ->assertRedirect();

        $this->assertSame(WorkshopStatus::Pending, $workshop->fresh()->status);
    }
}
