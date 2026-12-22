<?php

namespace Tests\Feature\Web;

use App\Enums\Portal;
use App\Http\Controllers\Web\AuthController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Google e Apple nas telas de login da web: a mesma regra do app (SocialSignIn), com sessão e
 * redirect no lugar do token. É o que deixa quem nasceu no celular por um desses botões entrar
 * também pelo navegador.
 */
class SocialLoginTest extends TestCase
{
    use RefreshDatabase;

    private const GOOGLE_AUDIENCE = 'web-client.apps.googleusercontent.com';

    private const APPLE_SERVICES_ID = 'br.com.revisalog.web';

    private string $privateKey;

    /** @var array<string, string> */
    private array $jwk;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.web_client_id' => self::GOOGLE_AUDIENCE,
            'services.google.token_audiences' => [self::GOOGLE_AUDIENCE],
            'services.apple.client_id' => 'br.com.revisalog.app',
            'services.apple.web_client_id' => self::APPLE_SERVICES_ID,
            'services.apple.web_redirect_uri' => 'https://revisalog.com.br/login',
        ]);
        Cache::flush();
        RateLimiter::clear('oauth-web:login.google|127.0.0.1');
        RateLimiter::clear('oauth-web:login.apple|127.0.0.1');
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($key);
        openssl_pkey_export($key, $privateKey);

        $this->privateKey = $privateKey;
        $this->jwk = [
            'kty' => 'RSA', 'kid' => 'test-key', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $this->base64Url($details['rsa']['n']),
            'e' => $this->base64Url($details['rsa']['e']),
        ];
        Http::fake([
            'www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [$this->jwk]]),
            'https://appleid.apple.com/auth/keys' => Http::response(['keys' => [$this->jwk]]),
        ]);
    }

    public function test_owner_lojista_and_oficina_login_pages_show_google_and_apple(): void
    {
        foreach (['usuario', 'lojista', 'oficina'] as $portal) {
            $this->get(route('login.'.$portal))
                ->assertOk()
                ->assertSee('data-social-login-google', false)
                ->assertSee(route('login.google', $portal), false)
                ->assertSee('data-social-login-apple', false)
                ->assertSee(route('login.apple', $portal), false)
                ->assertSee('data-client-id="'.self::APPLE_SERVICES_ID.'"', false);
        }
    }

    public function test_the_admin_login_page_has_no_social_buttons_and_no_social_route(): void
    {
        $this->get(route('login.admin'))
            ->assertOk()
            ->assertDontSee('data-social-login', false);

        $this->post('/login/admin/google', ['credential' => 'x'])->assertNotFound();
        $this->post('/login/admin/apple', ['id_token' => 'x'])->assertNotFound();
    }

    public function test_buttons_stay_hidden_until_the_provider_is_configured(): void
    {
        config(['services.apple.web_client_id' => null]);

        $this->get(route('login.usuario'))
            ->assertSee('data-social-login-google', false)
            ->assertDontSee('data-social-login-apple', false);

        config(['services.google.web_client_id' => '']);

        $this->get(route('login.usuario'))->assertDontSee('data-social-login', false);
    }

    public function test_an_owner_created_in_the_app_with_google_signs_in_on_the_web(): void
    {
        $owner = User::factory()->create([
            'email' => 'ana@gmail.com',
            'provider' => 'google',
            'provider_id' => 'google-sub-1',
        ]);

        $this->fromLoginPage('usuario')
            ->post(route('login.google', 'usuario'), ['credential' => $this->googleToken()])
            ->assertRedirect(route(Portal::Owner->dashboardRouteFor($owner)))
            ->assertSessionMissing('analytics_event');

        $this->assertAuthenticatedAs($owner);
    }

    public function test_a_new_google_owner_is_created_and_counted_as_a_sign_up(): void
    {
        $this->fromLoginPage('usuario')
            ->post(route('login.google', 'usuario'), ['credential' => $this->googleToken()])
            ->assertSessionHas('analytics_event', 'sign_up')
            ->assertSessionHas('analytics_method', 'google');

        $user = User::query()->where('provider_id', 'google-sub-1')->sole();
        $this->assertTrue($user->isUser());
        $this->assertNotNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_new_lojista_signs_up_through_google_on_the_web(): void
    {
        $this->fromLoginPage('lojista')
            ->post(route('login.google', 'lojista'), ['credential' => $this->googleToken()]);

        $user = User::query()->where('provider_id', 'google-sub-1')->sole();
        $this->assertTrue($user->isGarage());
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_existing_workshop_signs_in_with_google_but_a_new_one_is_not_created(): void
    {
        $workshop = User::factory()->asWorkshop()->create(['email' => 'ana@gmail.com']);

        $this->fromLoginPage('oficina')
            ->post(route('login.google', 'oficina'), ['credential' => $this->googleToken()])
            ->assertRedirect(route(Portal::Workshop->dashboardRouteFor($workshop)));
        $this->assertAuthenticatedAs($workshop);

        auth()->logout();
        $this->flushSession();

        $this->fromLoginPage('oficina')
            ->post(route('login.google', 'oficina'), ['credential' => $this->googleToken(['sub' => 'other', 'email' => 'nova@gmail.com'])])
            ->assertRedirect(route('login.oficina'))
            ->assertSessionHasErrors(['credentials' => AuthController::SOCIAL_NO_WORKSHOP_MESSAGE]);

        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'nova@gmail.com')->count());
    }

    public function test_the_wrong_portal_points_to_the_right_area_without_signing_in(): void
    {
        User::factory()->asWorkshop()->create(['email' => 'ana@gmail.com']);

        $this->fromLoginPage('usuario')
            ->post(route('login.google', 'usuario'), ['credential' => $this->googleToken()])
            ->assertRedirect(route('login.usuario'))
            ->assertSessionHasErrors(['email' => 'Esta conta é de oficina. Entre pela Área da Oficina.'])
            ->assertSessionHas('suggested_portal.url', route('login.oficina'));

        $this->assertGuest();
        $this->assertSame(1, User::count());
    }

    public function test_an_admin_account_never_enters_through_google_on_any_portal(): void
    {
        User::factory()->asAdmin()->create(['email' => 'ana@gmail.com']);

        $this->fromLoginPage('usuario')
            ->post(route('login.google', 'usuario'), ['credential' => $this->googleToken()])
            ->assertSessionHasErrors(['credentials' => AuthController::SOCIAL_ADMIN_MESSAGE]);

        $this->assertGuest();
    }

    public function test_an_invalid_google_token_is_refused(): void
    {
        $this->fromLoginPage('usuario')
            ->post(route('login.google', 'usuario'), ['credential' => $this->googleToken(['aud' => 'someone-else'])])
            ->assertRedirect(route('login.usuario'))
            ->assertSessionHasErrors(['credentials' => 'Não foi possível entrar com o Google. Tente novamente.']);

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_an_owner_created_in_the_app_with_apple_signs_in_on_the_web(): void
    {
        $owner = User::factory()->create([
            'email' => 'relay.user@privaterelay.appleid.com',
            'provider' => 'apple',
            'provider_id' => 'apple-user-1',
        ]);

        $this->fromLoginPage('usuario');
        $rawNonce = session('social_login.apple_nonce');

        $this->post(route('login.apple', 'usuario'), ['id_token' => $this->appleToken($rawNonce)])
            ->assertRedirect(route(Portal::Owner->dashboardRouteFor($owner)));

        $this->assertAuthenticatedAs($owner);
        $this->assertNull(session('social_login.apple_nonce'));
    }

    public function test_a_new_apple_lojista_keeps_the_name_sent_by_the_browser(): void
    {
        $this->fromLoginPage('lojista');

        $this->post(route('login.apple', 'lojista'), [
            'id_token' => $this->appleToken(session('social_login.apple_nonce')),
            'name' => 'Loja do Zé',
        ])->assertSessionHas('analytics_method', 'apple');

        $user = User::query()->where('provider_id', 'apple-user-1')->sole();
        $this->assertTrue($user->isGarage());
        $this->assertSame('Loja do Zé', $user->name);
    }

    public function test_an_apple_token_with_another_nonce_or_a_reused_nonce_is_refused(): void
    {
        $this->fromLoginPage('usuario');
        $rawNonce = session('social_login.apple_nonce');

        $this->post(route('login.apple', 'usuario'), ['id_token' => $this->appleToken('not-the-session-nonce')])
            ->assertSessionHasErrors(['credentials' => 'Não foi possível entrar com a Apple. Tente novamente.']);

        // O nonce vale uma tentativa: o mesmo token, agora certo, não passa sem abrir a tela de novo.
        $this->post(route('login.apple', 'usuario'), ['id_token' => $this->appleToken($rawNonce)])
            ->assertSessionHasErrors('credentials');

        $this->assertGuest();
    }

    public function test_the_app_bundle_id_is_still_accepted_by_the_api(): void
    {
        $this->postJson('/api/v1/auth/apple', [
            'identity_token' => $this->appleToken('app-nonce', ['aud' => 'br.com.revisalog.app']),
            'nonce' => 'app-nonce',
        ])->assertOk();
    }

    public function test_login_pages_allow_the_provider_hosts_and_other_pages_do_not(): void
    {
        $loginPolicy = (string) $this->get(route('login.usuario'))->headers->get('Content-Security-Policy-Report-Only');
        $this->assertStringContainsString('https://accounts.google.com', $loginPolicy);
        $this->assertStringContainsString('https://appleid.cdn-apple.com', $loginPolicy);
        $this->assertStringContainsString('https://appleid.apple.com', $loginPolicy);

        $adminPolicy = (string) $this->get(route('login.admin'))->headers->get('Content-Security-Policy-Report-Only');
        $this->assertStringNotContainsString('accounts.google.com', $adminPolicy);
        $this->assertStringNotContainsString('appleid', $adminPolicy);
    }

    private function fromLoginPage(string $portal): static
    {
        $this->get(route('login.'.$portal))->assertOk();

        return $this->from(route('login.'.$portal));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function googleToken(array $overrides = []): string
    {
        return $this->signToken([
            'iss' => 'https://accounts.google.com',
            'aud' => self::GOOGLE_AUDIENCE,
            'sub' => 'google-sub-1',
            'email' => 'Ana@gmail.com',
            'email_verified' => true,
            'name' => 'Ana Souza',
            'iat' => now()->getTimestamp(),
            'exp' => now()->addHour()->getTimestamp(),
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function appleToken(string $rawNonce, array $overrides = []): string
    {
        return $this->signToken([
            'iss' => 'https://appleid.apple.com',
            'aud' => self::APPLE_SERVICES_ID,
            'exp' => now()->addHour()->getTimestamp(),
            'iat' => now()->getTimestamp(),
            'sub' => 'apple-user-1',
            'email' => 'relay.user@privaterelay.appleid.com',
            'email_verified' => 'true',
            'nonce' => hash('sha256', $rawNonce),
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signToken(array $payload): string
    {
        $header = $this->base64Url((string) json_encode(['alg' => 'RS256', 'kid' => 'test-key'], JSON_THROW_ON_ERROR));
        $body = $this->base64Url((string) json_encode($payload, JSON_THROW_ON_ERROR));
        openssl_sign($header.'.'.$body, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $header.'.'.$body.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
