<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\MatchesIdentityPassword;
use App\Support\Account\PasswordGuessLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Teto de senhas erradas por e-mail, somando todos os IPs. Cada tentativa sai de um IP novo, para
 * nenhum balde por IP (auth, auth-web, signup) chegar perto do limite dele.
 */
class PasswordGuessLimitTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'dona@teste.dev';

    private const PASSWORD = 'senha-certa-123';

    private const BLOCKED_MESSAGE = 'Muitas senhas erradas para este e-mail. Aguarde 60 minutos ou redefina sua senha.';

    private int $lastIp = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_the_api_blocks_the_email_after_twenty_wrong_passwords_from_different_ips(): void
    {
        $this->createOwner();

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->apiLogin('chute-errado')->assertUnauthorized();
        }

        $this->apiLogin(self::PASSWORD)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '3600')
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', self::BLOCKED_MESSAGE);
    }

    public function test_the_web_login_blocks_too_and_shows_how_to_get_back_in(): void
    {
        $this->createOwner();
        $this->spendQuota();

        $this->webLogin(self::PASSWORD)
            ->assertRedirect(route('login.usuario'))
            ->assertSessionHasErrors(['credentials' => self::BLOCKED_MESSAGE]);
        $this->assertGuest();

        $this->get(route('login.usuario'))->assertSee(self::BLOCKED_MESSAGE);
    }

    public function test_web_and_api_share_the_quota_and_the_case_of_the_email_does_not_matter(): void
    {
        $this->createOwner();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->apiLogin('chute-errado', 'DONA@teste.dev')->assertUnauthorized();
            $this->webLogin('chute-errado')->assertSessionHasErrors(['credentials' => 'E-mail ou senha incorretos.']);
        }

        $this->apiLogin('chute-errado')->assertStatus(429);
    }

    public function test_right_passwords_do_not_spend_the_quota_nor_reset_it(): void
    {
        $this->createOwner();

        for ($attempt = 1; $attempt <= 25; $attempt++) {
            $this->apiLogin(self::PASSWORD)->assertOk();
        }

        $this->spendQuota(19);
        $this->apiLogin(self::PASSWORD)->assertOk();
        $this->apiLogin('chute-errado')->assertUnauthorized();
        $this->apiLogin(self::PASSWORD)->assertStatus(429);
    }

    public function test_an_email_without_account_is_blocked_the_same_way(): void
    {
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->apiLogin('chute-errado', 'ninguem@teste.dev')->assertUnauthorized();
        }

        $this->apiLogin('chute-errado', 'ninguem@teste.dev')
            ->assertStatus(429)
            ->assertJsonPath('message', self::BLOCKED_MESSAGE);
    }

    public function test_the_block_is_only_for_that_email_and_ends_after_an_hour(): void
    {
        $this->createOwner();
        User::factory()->asUser()->create(['email' => 'outra@teste.dev', 'password' => self::PASSWORD]);
        $this->spendQuota();

        $this->apiLogin(self::PASSWORD, 'outra@teste.dev')->assertOk();
        $this->apiLogin(self::PASSWORD)->assertStatus(429);

        $this->travel(61)->minutes();

        $this->apiLogin(self::PASSWORD)->assertOk();
    }

    public function test_trying_while_blocked_does_not_extend_the_block(): void
    {
        $this->createOwner();
        $this->spendQuota();

        $this->travel(59)->minutes();
        $this->apiLogin('chute-errado')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Muitas senhas erradas para este e-mail. Aguarde 1 minuto ou redefina sua senha.');

        $this->travel(2)->minutes();
        $this->apiLogin(self::PASSWORD)->assertOk();
    }

    public function test_resetting_the_password_by_email_unblocks_the_login(): void
    {
        $owner = $this->createOwner();
        $this->spendQuota();

        $this->post(route('password.update'), [
            'token' => Password::createToken($owner->identity),
            'email' => self::EMAIL,
            'password' => 'senha-nova-456',
            'password_confirmation' => 'senha-nova-456',
        ])->assertSessionHasNoErrors();

        $this->webLogin('senha-nova-456')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($owner);
    }

    public function test_the_signup_that_asks_for_the_account_password_shares_the_quota(): void
    {
        User::factory()->asWorkshop()->create(['email' => self::EMAIL, 'password' => self::PASSWORD]);

        $this->register('chute-errado')
            ->assertSessionHasErrors(['password' => MatchesIdentityPassword::MESSAGE]);

        $this->spendQuota(19);

        $this->register(self::PASSWORD)->assertSessionHasErrors(['password' => self::BLOCKED_MESSAGE]);
        $this->assertGuest();
    }

    private function createOwner(): User
    {
        return User::factory()->asUser()->create(['email' => self::EMAIL, 'password' => self::PASSWORD]);
    }

    private function spendQuota(int $wrongPasswords = PasswordGuessLimit::MAX_WRONG_PASSWORDS): void
    {
        for ($attempt = 1; $attempt <= $wrongPasswords; $attempt++) {
            PasswordGuessLimit::check(self::EMAIL, fn (): bool => false);
        }
    }

    private function fromNewIp(): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(++$this->lastIp)]);
    }

    private function apiLogin(string $password, string $email = self::EMAIL): TestResponse
    {
        return $this->fromNewIp()->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
    }

    private function webLogin(string $password): TestResponse
    {
        return $this->fromNewIp()
            ->from(route('login.usuario'))
            ->post(route('login.submit', 'usuario'), ['email' => self::EMAIL, 'password' => $password]);
    }

    private function register(string $password): TestResponse
    {
        return $this->fromNewIp()->from(route('register'))->post('/register', [
            'name' => 'Dona da Conta',
            'email' => self::EMAIL,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }
}
