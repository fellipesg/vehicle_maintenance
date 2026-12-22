<?php

namespace App\Http\Controllers\Api;

use App\Enums\Portal;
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
use App\Services\TenantService;
use App\Support\Account\PasswordGuessLimit;
use App\Support\ApiResponse;
use App\Support\SanctumMobileToken;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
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

        $portal = $request->filled('portal') ? $request->string('portal')->toString() : null;
        $user = $this->resolveAccountForPortal((string) $request->email, $portal);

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

            ['user' => $user, 'is_new' => $isNewUser] = $this->findOrCreateSocialUser(
                provider: $provider,
                providerId: (string) $socialUser->getId(),
                email: $socialUser->getEmail(),
                name: $socialUser->getName(),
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
     * do Google. Mesmas regras de portal e de vínculo por e-mail do login com a Apple.
     */
    public function loginWithGoogle(GoogleLoginRequest $request, GoogleIdTokenVerifier $tokens): JsonResponse
    {
        try {
            $identity = $tokens->verify($request->string('id_token')->toString());
        } catch (InvalidGoogleIdTokenException $exception) {
            Log::warning('Google sign-in rejected', ['reason' => $exception->getMessage()]);

            return ApiResponse::error('Unable to authenticate with Google.', 401);
        }

        $portal = $request->filled('portal') ? $request->string('portal')->toString() : null;
        $existing = User::query()
            ->where('provider', 'google')
            ->where('provider_id', $identity->subject)
            ->first()
            ?? $this->resolveAccountForPortal($identity->email, $portal, caseInsensitive: true)
            ?? $this->accountsForEmail($identity->email, caseInsensitive: true)->first();

        if ($existing && $portal && ! $this->userMatchesPortal($existing, $portal)) {
            return $this->wrongPortalResponse($existing->email, caseInsensitive: true);
        }

        // E-mail sem conta nenhuma pedindo Painel admin ou oficina: login social não cria esses
        // papéis. Passa pelo mesmo helper, que sem área a sugerir devolve o 403 pelado.
        if (! $existing && in_array($portal, [Portal::Admin->slug(), Portal::Workshop->slug()], true)) {
            return $this->wrongPortalResponse($identity->email, caseInsensitive: true);
        }

        try {
            ['user' => $user, 'is_new' => $isNewUser] = $this->findOrCreateSocialUser(
                provider: 'google',
                providerId: $identity->subject,
                email: $identity->email,
                name: $identity->name,
                avatar: null,
                userType: $portal === 'lojista' ? 'garage' : null,
            );
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('Unable to authenticate with Google.', 409);
        }

        if ($user->email_verified_at === null) {
            $user->email_verified_at = now();
            $user->save();
        }

        if ($isNewUser) {
            UserRegistered::dispatch($user, RegistrationSource::Oauth);
        }

        if ($twoFactorResponse = $this->maybeIssueTwoFactorChallenge($user)) {
            return $twoFactorResponse;
        }

        return SanctumMobileToken::loginResponse($user);
    }

    public function loginWithApple(AppleLoginRequest $request, AppleIdentityTokenVerifier $tokens): JsonResponse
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

        $portal = $request->filled('portal') ? $request->string('portal')->toString() : null;
        $existing = User::query()
            ->where('provider', 'apple')
            ->where('provider_id', $identity->subject)
            ->first();

        if (! $existing && $identity->email) {
            // Com contas irmãs, a do portal pedido; sem nenhuma do portal, a primeira do e-mail —
            // é ela que faz a checagem logo abaixo responder 403, como antes desta mudança. Login
            // social **não** cria papel novo para um e-mail que já tem conta.
            $existing = $this->resolveAccountForPortal($identity->email, $portal)
                ?? $this->accountsForEmail($identity->email)->first();
        }

        if ($existing && $portal && ! $this->userMatchesPortal($existing, $portal)) {
            return $this->wrongPortalResponse($existing->email);
        }

        // Como no Google: sem conta no e-mail, estes dois papéis não nascem por login social. O
        // helper devolve o 403 pelado, porque não há área a sugerir (a Apple pode nem ter mandado
        // e-mail).
        if (! $existing && in_array($portal, [Portal::Admin->slug(), Portal::Workshop->slug()], true)) {
            return $this->wrongPortalResponse($identity->email);
        }

        if (! $existing && ! $identity->email) {
            return ApiResponse::error('Apple did not share an email address.', 422);
        }

        try {
            ['user' => $user, 'is_new' => $isNewUser] = $this->findOrCreateSocialUser(
                provider: 'apple',
                providerId: $identity->subject,
                email: $identity->email,
                name: $request->filled('name') ? $request->string('name')->toString() : null,
                avatar: null,
                userType: $portal === 'lojista' ? 'garage' : null,
            );
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('Unable to authenticate with Apple.', 409);
        }

        if ($identity->emailVerified && $user->email_verified_at === null) {
            $user->email_verified_at = now();
            $user->save();
        }

        if ($isNewUser) {
            UserRegistered::dispatch($user, RegistrationSource::Oauth);
        }

        if ($twoFactorResponse = $this->maybeIssueTwoFactorChallenge($user)) {
            return $twoFactorResponse;
        }

        return SanctumMobileToken::loginResponse($user);
    }

    /**
     * @return array{user: User, is_new: bool}
     */
    private function findOrCreateSocialUser(
        string $provider,
        string $providerId,
        ?string $email,
        ?string $name,
        ?string $avatar,
        ?string $userType = null,
    ): array {
        $user = User::query()
            ->where('provider', $provider)
            ->where('provider_id', $providerId)
            ->first();

        if ($user) {
            if ($avatar && $user->avatar !== $avatar) {
                $user->update(['avatar' => $avatar]);
            }

            return ['user' => $user, 'is_new' => false];
        }

        if (filled($email)) {
            // Com identidade compartilhada o e-mail pode ter uma conta por papel: o vínculo do
            // provedor vai para a conta do papel que o app pediu (userType), e não para a primeira
            // linha que o e-mail achar.
            $user = $this->resolveAccountForPortal(
                $email,
                $userType === 'garage' ? 'lojista' : null,
            ) ?? $this->accountsForEmail($email)->first();
        }

        if ($user) {
            $user->update(array_filter([
                'provider' => $provider,
                'provider_id' => $providerId,
                'avatar' => $avatar,
            ], fn (?string $value): bool => $value !== null));

            return ['user' => $user, 'is_new' => false];
        }

        if (! filled($email)) {
            throw new \InvalidArgumentException('OAuth provider did not return an email.');
        }

        $user = DB::transaction(function () use ($email, $name, $provider, $providerId, $avatar, $userType): User {
            $attributes = [
                'name' => filled($name) ? $name : 'Usuário',
                'email' => $email,
                'provider' => $provider,
                'provider_id' => $providerId,
                'avatar' => $avatar,
                'password' => Hash::make(uniqid()),
            ];

            if ($userType !== null) {
                $attributes['user_type'] = $userType;
            }

            $user = User::create($attributes);
            (new TenantService)->createForUser($user);

            return $user->refresh();
        });

        return ['user' => $user, 'is_new' => true];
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
     * A conta deste e-mail que atende o portal pedido.
     *
     * Com identidade compartilhada um e-mail pode ter uma conta por papel, e `where('email')->first()`
     * passaria a devolver uma linha qualquer. O app manda `portal` nos três caminhos de entrada —
     * a escolha do hub (`login_hub_page.dart`) chega em `/login`, `/auth/google` e `/auth/apple` —,
     * então a escolha é dele.
     *
     * `portal` segue **opcional** por causa das versões já instaladas: sem ele a ordem é fixa e
     * documentada (proprietário, lojista, oficina). Com uma conta só, o caso de quase toda a base,
     * é sempre a mesma conta de sempre. Com contas irmãs e sem `portal`, a pessoa entra no papel
     * mais antigo dessa ordem sem ter escolhido — é o preço de não quebrar cliente antigo, e o
     * motivo de o campo não poder virar obrigatório sem forçar atualização do app.
     */
    private function resolveAccountForPortal(string $email, ?string $portal, bool $caseInsensitive = false): ?User
    {
        $accounts = $this->accountsForEmail($email, $caseInsensitive);

        if ($portal !== null) {
            return $accounts->first(fn (User $user): bool => $this->userMatchesPortal($user, $portal));
        }

        // Proprietário, lojista, oficina — e **não** `Portal::cases()`, que traria o Admin para a
        // ordem. Cliente que não manda `portal` não está pedindo o Painel admin.
        foreach ([Portal::Owner, Portal::Dealer, Portal::Workshop] as $candidate) {
            $match = $accounts->first(fn (User $user): bool => $candidate->matches($user));

            if ($match !== null) {
                return $match;
            }
        }

        return $accounts->first();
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
        $portals = $this->portalsForEmail($email, $caseInsensitive);

        if ($portals === []) {
            return $response;
        }

        return $response->setData(array_merge((array) $response->getData(true), [
            'error_code' => 'WRONG_PORTAL',
            'data' => ['portals' => $portals],
        ]));
    }

    /**
     * As áreas que este e-mail abre, na ordem do hub — a mesma de `Identity::accessiblePortals`.
     *
     * O `portal` é a palavra que o app devolve em `POST /api/v1/login` (`App\Enums\Portal::slug`) e
     * o `label` é o nome do perfil que o web já mostra, para o app não manter um segundo glossário.
     *
     * @return list<array{portal: string, label: string}>
     */
    private function portalsForEmail(?string $email, bool $caseInsensitive = false): array
    {
        if ($email === null || $email === '') {
            return [];
        }

        $accounts = $this->accountsForEmail($email, $caseInsensitive);
        $portals = [];

        // `Portal::cases()` já está na ordem do hub (proprietário, lojista, oficina, admin), e aqui
        // o Admin entra: é uma área que o e-mail abre de verdade.
        foreach (Portal::cases() as $portal) {
            if ($accounts->contains(fn (User $user): bool => $portal->matches($user))) {
                $portals[] = ['portal' => $portal->slug(), 'label' => $portal->label()];
            }
        }

        return $portals;
    }

    /**
     * Todas as contas deste e-mail, em ordem estável. Um e-mail pode ter uma conta por papel.
     *
     * @return EloquentCollection<int, User>
     */
    private function accountsForEmail(string $email, bool $caseInsensitive = false): EloquentCollection
    {
        return User::query()
            ->when(
                $caseInsensitive,
                fn ($query) => $query->whereRaw('lower(email) = ?', [mb_strtolower($email)]),
                fn ($query) => $query->where('email', $email),
            )
            ->orderBy('id')
            ->get();
    }

    /**
     * O `portal` chega como a palavra que o app mandou. Quem decide se a conta atende é o enum
     * (`App\Enums\Portal::matches`), para a comparação não existir escrita duas vezes; palavra que
     * não é de portal nenhum vira recusa, como antes.
     */
    private function userMatchesPortal(User $user, string $portal): bool
    {
        return Portal::fromSlug($portal)?->matches($user) ?? false;
    }
}
