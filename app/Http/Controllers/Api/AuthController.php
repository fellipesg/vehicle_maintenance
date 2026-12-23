<?php

namespace App\Http\Controllers\Api;

use App\Enums\RegistrationSource;
use App\Events\UserRegistered;
use App\Exceptions\InvalidAppleIdentityTokenException;
use App\Exceptions\InvalidGoogleIdTokenException;
use App\Http\Controllers\Api\Concerns\ResolvesPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AppleLoginRequest;
use App\Http\Requests\Api\V1\GoogleLoginRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\Auth\AppleIdentityTokenVerifier;
use App\Services\Auth\GoogleIdTokenVerifier;
use App\Services\Auth\PortalAccounts;
use App\Services\Auth\SocialSignIn;
use App\Services\Auth\SocialSignInResult;
use App\Services\Auth\VerifiedSocialIdentity;
use App\Services\TenantService;
use App\Support\Account\PasswordGuessLimit;
use App\Support\ApiResponse;
use App\Support\SanctumMobileToken;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

#[Group('Authentication', weight: 0)]
class AuthController extends Controller
{
    use ResolvesPagination;

    /**
     * Register a new user.
     *
     * Returns a Bearer token on success, or a 2FA challenge when two-factor is enabled.
     */
    #[Endpoint(title: 'Register')]
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'user_type' => 'user',
                'phone' => $request->phone,
                'postal_code' => $request->postal_code,
                'street' => $request->street,
                'number' => $request->number,
                'complement' => $request->complement,
                'city' => $request->city,
                'state' => $request->state,
                'country' => $request->country ?? 'Brasil',
            ]);

            (new TenantService)->createForUser($user);

            return $user->refresh();
        });

        UserRegistered::dispatch($user, RegistrationSource::Api);

        if ($twoFactorResponse = $this->maybeIssueTwoFactorChallenge($user)) {
            return $twoFactorResponse;
        }

        $token = SanctumMobileToken::issue($user);

        return ApiResponse::created([
            'user' => new UserResource($user),
            'token' => $token,
            'token_type' => 'Bearer',
        ], 'User registered successfully');
    }

    /**
     * Login with email and password.
     *
     * Returns a Bearer token on success, or a 2FA challenge when two-factor is enabled.
     */
    #[Endpoint(title: 'Login')]
    public function login(LoginRequest $request): JsonResponse
    {
        $email = (string) $request->validated('email');
        $passwordMatches = PasswordGuessLimit::check(
            $email,
            fn (): bool => Auth::validate($request->only('email', 'password')),
        );

        if ($passwordMatches === null) {
            return ApiResponse::error(PasswordGuessLimit::message($email), 429)
                ->header('Retry-After', (string) PasswordGuessLimit::secondsUntilRetry($email));
        }

        if (! $passwordMatches) {
            return ApiResponse::error('Invalid login credentials', 401);
        }

        $user = app(PortalAccounts::class)->resolveForPortal((string) $request->email, $this->requestedPortal($request));

        if ($user === null) {
            return $this->wrongPortalResponse((string) $request->email);
        }

        if ($twoFactorResponse = $this->maybeIssueTwoFactorChallenge($user)) {
            return $twoFactorResponse;
        }

        return SanctumMobileToken::loginResponse($user);
    }

    #[Endpoint(title: 'Logout')]
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::success(message: 'Logged out successfully');
    }

    #[Endpoint(title: 'Current user')]
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->load('currentVehicles');

        $data = (new UserResource($user))->resolve($request);
        // Registros que oficinas fizeram nos veículos da conta e esperam a decisão do proprietário.
        $data['pending_workshop_records_count'] = app(\App\Services\Maintenance\MaintenanceOwnerDecisionService::class)->pendingCountFor($user);

        return ApiResponse::success($data);
    }

    /**
     * Get the OAuth provider authorization URL (browser flow).
     */
    #[Group('OAuth (Advanced)', 'Optional browser-based OAuth for mobile/web clients. Email/password login is the primary method.', weight: 90)]
    #[Endpoint(
        title: 'OAuth redirect URL',
        description: 'Returns a URL to open in a browser. After authorization, the provider redirects to the callback endpoint.',
    )]
    public function redirectToProvider(string $provider): JsonResponse
    {
        $validProviders = ['google', 'twitter', 'facebook'];

        if (! in_array($provider, $validProviders)) {
            return ApiResponse::error('Invalid provider', 400);
        }

        if (! config('services.mobile_oauth_enabled')) {
            return $this->mobileOAuthUnavailable($provider);
        }

        $clientId = config("services.{$provider}.client_id");
        $clientSecret = config("services.{$provider}.client_secret");
        $redirectUri = config("services.{$provider}.redirect");

        if (empty($clientId) || empty($clientSecret) || empty($redirectUri)) {
            return ApiResponse::error(
                ucfirst($provider).' OAuth credentials not configured.',
                500,
            );
        }

        try {
            $redirectUrl = Socialite::driver($provider)
                ->stateless()
                ->redirectUrl($redirectUri)
                ->redirect()
                ->getTargetUrl();

            return ApiResponse::success([
                'redirect_url' => $redirectUrl,
            ]);
        } catch (\Exception $e) {
            return ApiResponse::error(
                app()->hasDebugModeEnabled()
                    ? 'Error generating OAuth URL: '.$e->getMessage()
                    : 'Unable to generate OAuth URL.',
                500,
            );
        }
    }

    /**
     * Login social pelo navegador desligado: o retorno nunca volta ao app (sem deep link) e o callback
     * de produção apontava para localhost. Responde 200 com error_code OAUTH_NOT_CONFIGURED porque é o
     * formato que o app (1.0) já entende e transforma em "use o login com e-mail e senha".
     */
    private function mobileOAuthUnavailable(string $provider): JsonResponse
    {
        $response = ApiResponse::error(
            'Login com '.ucfirst($provider).' ainda não está disponível no app. Entre com e-mail e senha ou com a Apple.',
            200,
        );

        return $response->setData(array_merge((array) $response->getData(true), [
            'error_code' => 'OAUTH_NOT_CONFIGURED',
        ]));
    }

    /**
     * Handle OAuth provider callback and issue a Bearer token.
     */
    #[Group('OAuth (Advanced)', 'Optional browser-based OAuth for mobile/web clients. Email/password login is the primary method.', weight: 90)]
    #[Endpoint(
        title: 'OAuth callback',
        description: 'Called by the OAuth provider after user authorization. Returns a Bearer token or 2FA challenge.',
    )]
    public function handleProviderCallback(string $provider): JsonResponse
    {
        $validProviders = ['google', 'twitter', 'facebook'];

        if (! in_array($provider, $validProviders)) {
            return ApiResponse::error('Invalid provider', 400);
        }

        try {
            $redirectUri = config("services.{$provider}.redirect");

            $socialUser = Socialite::driver($provider)
                ->stateless()
                ->redirectUrl($redirectUri)
                ->user();

            ['user' => $user, 'is_new' => $isNewUser] = app(SocialSignIn::class)->findOrCreate(
                new VerifiedSocialIdentity(
                    provider: $provider,
                    subject: (string) $socialUser->getId(),
                    email: $socialUser->getEmail(),
                    emailVerified: false,
                    name: $socialUser->getName(),
                    matchEmailCaseInsensitively: false,
                ),
                avatar: $socialUser->getAvatar(),
            );

            if ($isNewUser) {
                UserRegistered::dispatch($user, RegistrationSource::Oauth);
            }

            if ($twoFactorResponse = $this->maybeIssueTwoFactorChallenge($user)) {
                return $twoFactorResponse;
            }

            return SanctumMobileToken::loginResponse($user);
        } catch (\Exception $e) {
            Log::error('OAuth callback failed', [
                'provider' => $provider,
                'exception' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                app()->hasDebugModeEnabled()
                    ? 'Error authenticating with '.$provider.': '.$e->getMessage()
                    : 'Unable to authenticate with the selected provider.',
                500,
            );
        }
    }

    /**
     * Sign in with Apple (native iOS identity token).
     *
     * Accepts the relay address Apple issues when the user hides their email.
     */
    #[Group('OAuth (Advanced)', 'Optional browser-based OAuth for mobile/web clients. Email/password login is the primary method.', weight: 90)]
    #[Endpoint(
        title: 'Sign in with Apple',
        description: 'Verifies a native Sign in with Apple identity token and returns a Bearer token or a 2FA challenge. The token audience is the iOS bundle id.',
    )]
    /**
     * Login nativo com Google: o app (google_sign_in) envia o ID token, conferido aqui contra as chaves
     * do Google. As regras de portal e de vínculo por e-mail são as do `SocialSignIn`, as mesmas da
     * Apple e da web.
     */
    public function loginWithGoogle(GoogleLoginRequest $request, GoogleIdTokenVerifier $tokens, SocialSignIn $socialSignIn): JsonResponse
    {
        try {
            $identity = $tokens->verify($request->string('id_token')->toString());
        } catch (InvalidGoogleIdTokenException $exception) {
            Log::warning('Google sign-in rejected', ['reason' => $exception->getMessage()]);

            return ApiResponse::error('Unable to authenticate with Google.', 401);
        }

        return $this->socialSignInResponse(
            $socialSignIn->attempt(VerifiedSocialIdentity::fromGoogle($identity), $this->requestedPortal($request)),
            providerLabel: 'Google',
        );
    }

    public function loginWithApple(AppleLoginRequest $request, AppleIdentityTokenVerifier $tokens, SocialSignIn $socialSignIn): JsonResponse
    {
        try {
            $identity = $tokens->verify(
                $request->string('identity_token')->toString(),
                $request->string('nonce')->toString(),
            );
        } catch (InvalidAppleIdentityTokenException $exception) {
            Log::warning('Apple sign-in rejected', ['reason' => $exception->getMessage()]);

            return ApiResponse::error('Unable to authenticate with Apple.', 401);
        }

        $name = $request->filled('name') ? $request->string('name')->toString() : null;

        return $this->socialSignInResponse(
            $socialSignIn->attempt(VerifiedSocialIdentity::fromApple($identity, $name), $this->requestedPortal($request)),
            providerLabel: 'Apple',
        );
    }

    /**
     * O resultado do login social no formato que o app já entende — as frases em inglês são as de
     * sempre, porque o app 1.x compara algumas delas.
     */
    private function socialSignInResponse(SocialSignInResult $result, string $providerLabel): JsonResponse
    {
        return match ($result->status) {
            SocialSignInResult::WRONG_PORTAL => $this->wrongPortalResponse($result->email, $result->caseInsensitiveEmail),
            // Sem conta a sugerir: a mesma recusa pelada de quando o e-mail não tem conta.
            SocialSignInResult::ADMIN_REQUIRES_PASSWORD => $this->wrongPortalResponse(null),
            SocialSignInResult::MISSING_EMAIL => ApiResponse::error('Apple did not share an email address.', 422),
            SocialSignInResult::CONFLICT => ApiResponse::error("Unable to authenticate with {$providerLabel}.", 409),
            default => $this->maybeIssueTwoFactorChallenge($result->user)
                ?? SanctumMobileToken::loginResponse($result->user),
        };
    }

    private function requestedPortal(Request $request): ?string
    {
        return $request->filled('portal') ? $request->string('portal')->toString() : null;
    }

    private function maybeIssueTwoFactorChallenge(User $user): ?JsonResponse
    {
        if (class_exists(\App\Services\TwoFactorChallengeService::class)) {
            $challenge = app(\App\Services\TwoFactorChallengeService::class);
            if ($challenge->isEnabled($user)) {
                return $challenge->issuePendingResponse($user);
            }
        }

        return null;
    }

    /**
     * Senha certa (ou provedor conferido), porta errada: a mesma resposta de sempre, mais as áreas
     * que este e-mail abre.
     *
     * A `message` **não** muda: o app 1.x decide a frase que mostra comparando essa string
     * (`login_page.dart`, `raw.contains('does not have access to this portal')`), e
     * `.ai/rules/locale.md` só libera traduzir mensagem da API depois de confirmar que o app não a
     * compara. O que entra é aditivo — `error_code` e `data.portals` —, então cliente antigo segue
     * se comportando igual e o novo tem como dizer "este e-mail entra na Área da Oficina" em vez de
     * um beco sem saída. É o que o web já faz em `Web\AuthController::wrongPortalResponse`.
     *
     * Sem nenhuma conta no e-mail não há área a sugerir, e aí a resposta é exatamente a de hoje:
     * uma lista vazia contaria que o endereço não existe, para quem talvez só esteja chutando. Esse
     * é o caminho dos dois 403 do login social em que o e-mail não tem conta e o portal pedido é
     * Painel admin ou oficina — login social não cria papel novo. Pelo `/login` não dá: o
     * `Auth::validate` já teria falhado (401) para um e-mail sem conta, então lá a lista nunca vem
     * vazia. A Apple pode não mandar e-mail nenhum, daí o `?string`.
     */
    private function wrongPortalResponse(?string $email, bool $caseInsensitive = false): JsonResponse
    {
        $response = ApiResponse::error('This account does not have access to this portal.', 403);
        $portals = app(PortalAccounts::class)->portalsForEmail($email, $caseInsensitive);

        if ($portals === []) {
            return $response;
        }

        return $response->setData(array_merge((array) $response->getData(true), [
            'error_code' => 'WRONG_PORTAL',
            'data' => ['portals' => $portals],
        ]));
    }
}
