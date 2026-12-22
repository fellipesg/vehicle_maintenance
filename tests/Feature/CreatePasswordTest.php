<?php

namespace Tests\Feature;

use App\Http\Requests\Web\Account\UpdateAccountRequest;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\Auth\SocialSignIn;
use App\Services\Auth\VerifiedSocialIdentity;
use App\Support\SanctumMobileToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * "Criar senha": quem nasceu pelo Google ou pela Apple não conhece a senha que o sistema gravou.
 * A senha nasce por um link enviado ao e-mail da conta, nunca só pela sessão aberta.
 */
class CreatePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_social_sign_up_is_born_without_a_chosen_password(): void
    {
        $this->assertFalse($this->socialAccount()->hasChosenPassword());
        $this->assertTrue(User::factory()->create()->fresh()->hasChosenPassword());
    }

    public function test_linking_a_provider_keeps_the_password_the_person_chose(): void
    {
        $user = User::factory()->asUser()->create(['email' => 'ana@gmail.com', 'password' => 'senha-dela-1']);

        $linked = $this->socialAccount('ana@gmail.com');

        $this->assertTrue($linked->is($user));
        $this->assertTrue($linked->hasChosenPassword());
        $this->assertTrue(Hash::check('senha-dela-1', $linked->password));
    }

    public function test_account_page_offers_to_create_the_password_instead_of_asking_for_it(): void
    {
        $this->actingAs($this->socialAccount())
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSee('Criar senha')
            ->assertSee('action="'.route('account.password-link').'"', false)
            ->assertDontSee('action="'.route('account.password').'"', false)
            ->assertDontSee('id="delete_account_password"', false)
            ->assertSee('href="'.route('account-deletion.show').'"', false);
    }

    public function test_account_page_with_a_password_also_offers_the_link(): void
    {
        $this->actingAs(User::factory()->asUser()->create())
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSee('action="'.route('account.password').'"', false)
            ->assertSee('action="'.route('account.password-link').'"', false)
            ->assertDontSee('Criar senha');
    }

    public function test_the_link_goes_only_to_the_account_email_and_says_create(): void
    {
        Notification::fake();
        $user = $this->socialAccount();

        $this->actingAs($user)
            ->post(route('account.password-link'), ['email' => 'outra@example.com'])
            ->assertRedirect(route('account.edit'))
            ->assertSessionHas('success');

        Notification::assertCount(1);
        Notification::assertSentTo($user->identity, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use ($user): bool {
            $mail = $notification->toMail($user->identity);

            $this->assertSame('Crie sua senha na RevisaLog', $mail->subject);
            $this->assertStringContainsString('criar uma senha', (string) $mail->render());

            return true;
        });

        $this->actingAs($user)
            ->post(route('account.password-link'))
            ->assertSessionHas('warning');
        Notification::assertCount(1);
    }

    public function test_a_guest_cannot_ask_for_the_link(): void
    {
        $this->post(route('account.password-link'))->assertRedirect(route('login'));
    }

    public function test_the_link_opened_while_signed_in_creates_the_password_and_ends_the_session(): void
    {
        $user = $this->socialAccount();
        $user->createToken(SanctumMobileToken::TOKEN_NAME, SanctumMobileToken::ABILITIES);
        $token = Password::createToken($user->identity);

        $this->actingAs($user)
            ->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee('name="password"', false);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'senha-nova-123',
            'password_confirmation' => 'senha-nova-123',
        ])->assertRedirect(route('login.usuario'));

        $this->assertGuest('web');

        $user = $user->fresh();
        $this->assertTrue($user->hasChosenPassword());
        $this->assertSame(0, $user->tokens()->count());

        $this->post(route('login.submit', 'usuario'), [
            'email' => $user->email,
            'password' => 'senha-nova-123',
        ])->assertRedirect(route('user.dashboard'));
    }

    public function test_an_expired_link_opened_while_signed_in_points_back_to_the_account(): void
    {
        $user = $this->socialAccount();

        $this->actingAs($user)
            ->get(route('password.reset', ['token' => 'velho', 'email' => $user->email]))
            ->assertOk()
            ->assertSee('Este link expirou')
            ->assertSee('href="'.route('account.edit').'#senha"', false);
    }

    public function test_an_open_session_alone_never_sets_the_password(): void
    {
        $user = $this->socialAccount();

        $this->actingAs($user)
            ->put(route('account.password'), [
                'password' => 'senha-nova-123',
                'password_confirmation' => 'senha-nova-123',
            ])
            ->assertSessionHasErrorsIn('updatePassword', 'current_password');

        $this->actingAs($user)
            ->putJson('/api/v1/me/password', [
                'password' => 'senha-nova-123',
                'password_confirmation' => 'senha-nova-123',
            ])
            ->assertUnprocessable();

        $this->assertFalse($user->fresh()->hasChosenPassword());
    }

    public function test_changing_the_email_asks_to_create_a_password_first(): void
    {
        $user = $this->socialAccount();

        foreach ([[], ['current_password' => 'qualquer-uma']] as $extra) {
            $this->actingAs($user)
                ->put(route('account.update'), ['name' => 'Ana', 'email' => 'nova@example.com'] + $extra)
                ->assertSessionHasErrors(['current_password' => UpdateAccountRequest::CREATE_PASSWORD_FIRST_MESSAGE]);
        }
    }

    public function test_the_api_tells_the_app_whether_the_account_has_a_password(): void
    {
        $this->actingAs($this->socialAccount(), 'sanctum')
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.has_password', false);

        $this->actingAs(User::factory()->asUser()->create(), 'sanctum')
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.has_password', true);
    }

    private function socialAccount(string $email = 'social@gmail.com'): User
    {
        return app(SocialSignIn::class)->findOrCreate(new VerifiedSocialIdentity(
            provider: 'google',
            subject: 'sub-'.$email,
            email: $email,
            emailVerified: true,
            name: 'Ana Social',
            matchEmailCaseInsensitively: true,
        ))['user']->fresh();
    }
}
