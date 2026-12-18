<?php

namespace Tests\Feature\Api;

use App\Enums\GarageStatus;
use App\Enums\WorkshopStatus;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Support\SanctumMobileToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O portão de aprovação (garage.approved:api, workshop.approved:api) barra escrita na API para a
 * loja e a oficina em análise ou recusadas. Ele pegava também o que não escreve no domínio: o
 * POST /logout voltava 403 (o app limpava a sessão local e o token seguia valendo), o DELETE /me
 * também (a App Store exige exclusão de conta dentro do app), e o aparelho não se registrava para
 * receber o push da decisão. Essas rotas moram agora num grupo sem o portão, e este teste trava a
 * lista: rota nova de escrita continua nascendo bloqueada.
 */
class ApprovalGateExemptRoutesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rotas autenticadas da API que escrevem sem passar pelo portão. Acrescentar aqui é decisão:
     * a rota não pode escrever em veículo, histórico de chassi nem falar com terceiros.
     *
     * @var list<string>
     */
    private const EXEMPT_WRITE_ROUTES = [
        'POST api/v1/logout',
        'PUT api/v1/me',
        'DELETE api/v1/me',
        'POST api/v1/me/avatar',
        'PUT api/v1/me/password',
        'POST api/v1/notifications/read-all',
        'POST api/v1/notifications/{notification}/read',
        'POST api/v1/fcm-tokens',
        'DELETE api/v1/fcm-tokens/{token}',
        // routes/api-two-factor.php: segurança da própria conta, já fora do grupo antes.
        'POST api/v1/two-factor/enable',
        'POST api/v1/two-factor/confirm',
        'POST api/v1/two-factor/disable',
        'POST api/v1/two-factor/recovery-codes',
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockedAccounts(): array
    {
        return [
            'loja em análise' => ['garage', GarageStatus::Pending->value],
            'loja recusada' => ['garage', GarageStatus::Rejected->value],
            'oficina em análise' => ['workshop', WorkshopStatus::Pending->value],
            'oficina recusada' => ['workshop', WorkshopStatus::Rejected->value],
        ];
    }

    private function blockedAccount(string $kind, string $status): User
    {
        if ($kind === 'garage') {
            $user = User::factory()->asGarage()->create();
            $user->garage->forceFill(['status' => GarageStatus::from($status)])->save();
        } else {
            $user = User::factory()->asWorkshop()->create();
            $user->workshop->forceFill(['status' => WorkshopStatus::from($status)])->save();
        }

        return $user->fresh();
    }

    public function test_only_the_listed_write_routes_skip_the_approval_gate(): void
    {
        $ungated = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/'))
            ->filter(fn (Route $route): bool => in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->reject(fn (Route $route): bool => array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === [])
            ->reject(fn (Route $route): bool => in_array('garage.approved:api', $route->gatherMiddleware(), true)
                && in_array('workshop.approved:api', $route->gatherMiddleware(), true))
            ->map(fn (Route $route): string => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri())
            ->sort()
            ->values()
            ->all();

        $expected = self::EXEMPT_WRITE_ROUTES;
        sort($expected);

        $this->assertSame($expected, $ungated);
    }

    #[DataProvider('blockedAccounts')]
    public function test_logout_revokes_the_token(string $kind, string $status): void
    {
        $user = $this->blockedAccount($kind, $status);
        $token = $user->createToken(SanctumMobileToken::TOKEN_NAME, SanctumMobileToken::ABILITIES)->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/logout')->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    #[DataProvider('blockedAccounts')]
    public function test_the_account_can_be_deleted(string $kind, string $status): void
    {
        $user = $this->actingAsApiUser($this->blockedAccount($kind, $status));

        $this->deleteJson('/api/v1/me', ['current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('message', 'Account deleted successfully');

        $this->assertSame('Conta excluída', $user->fresh()->name);
    }

    #[DataProvider('blockedAccounts')]
    public function test_the_device_and_the_bell_keep_working(string $kind, string $status): void
    {
        $user = $this->actingAsApiUser($this->blockedAccount($kind, $status));

        // Sem registrar o aparelho, a conta não recebe o push da decisão da equipe.
        $this->postJson('/api/v1/fcm-tokens', ['token' => 'novo-aparelho', 'device_type' => 'ios'])
            ->assertSuccessful();

        UserFcmToken::create(['user_id' => $user->id, 'token' => 'aparelho-antigo', 'device_type' => 'android']);
        $this->deleteJson('/api/v1/fcm-tokens/aparelho-antigo')->assertOk();
        $this->assertDatabaseMissing('user_fcm_tokens', ['token' => 'aparelho-antigo']);

        $notification = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'data' => ['title' => 'Cadastro em análise'],
        ]);

        $this->postJson("/api/v1/notifications/{$notification->id}/read")->assertOk();
        $this->assertNotNull($notification->fresh()->read_at);
    }

    #[DataProvider('blockedAccounts')]
    public function test_a_domain_write_is_still_refused(string $kind, string $status): void
    {
        $this->actingAsApiUser($this->blockedAccount($kind, $status));

        $this->postJson('/api/v1/vehicles', [
            'license_plate' => 'ABC1D23',
            'brand' => 'Honda',
            'model' => 'Civic',
            'year' => 2020,
            'chassis' => '9BRVLDEMO00000099',
        ])->assertForbidden();

        $this->assertDatabaseCount('vehicles', 0);
    }
}
