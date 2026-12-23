<?php

namespace App\Http\Controllers\Web;

use App\Enums\Portal;
use App\Enums\RegistrationSource;
use App\Events\UserRegistered;
use App\Exceptions\InvalidAppleIdentityTokenException;
use App\Exceptions\InvalidGoogleIdTokenException;
use App\Http\Controllers\Controller;
use App\Models\Identity;
use App\Models\User;
use App\Rules\AvailableForUserType;
use App\Rules\MatchesIdentityPassword;
use App\Services\Auth\AppleIdentityTokenVerifier;
use App\Services\Auth\GoogleIdTokenVerifier;
use App\Services\Auth\SocialSignIn;
use App\Services\Auth\SocialSignInResult;
use App\Services\Auth\VerifiedSocialIdentity;
use App\Services\User\OwnerSignupService;
use App\Support\Account\PasswordGuessLimit;
use App\Support\PortalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;

/**
 * Entrada web: hub (/login), as 4 telas de login (/login/usuario, /login/lojista, /login/oficina e
 * /login/admin, todas na view auth.login), cadastro público de proprietário e saída.
 *
 * O hub mostra só os 3 perfis públicos; o Painel Administrador abre só pela URL direta.
 *
 * A senha é da identidade (App\Models\Identity) e cada papel é uma conta irmã com o `tenant_id`
 * dele. Como as 4 telas já recebem o portal na URL, o login confere a senha na identidade e loga a
 * irmã **daquele** portal — por isso ele não usa Auth::attempt, que acharia a conta pelo e-mail e
 * com contas irmãs não teria como escolher entre elas. O rate limit continua na rota
 * (throttle:auth-web) e o 2FA segue só na API, como antes desta mudança.
 *
 * Proprietário, lojista e oficina também entram por Google e Apple (loginWithGoogle/loginWithApple),
 * com a mesma regra do app (App\Services\Auth\SocialSignIn): quem nasceu no celular por um desses
 * botões não tem senha conhecida e, sem eles, ficava sem entrada na web. O Painel admin entra só
 * por senha.
 */
class AuthController extends Controller
{
    /**
     * Slug da URL de login => área que ele atende.
     *
     * @var array<string, Portal>
     */
    private const LOGIN_PORTALS = [
        'usuario' => Portal::Owner,
        'lojista' => Portal::Dealer,
        'oficina' => Portal::Workshop,
        'admin' => Portal::Admin,
    ];

    /**
     * Perfis que aparecem no hub, na ordem da tela.
     *
     * @var list<string>
     */
    private const HUB_PORTALS = ['usuario', 'lojista', 'oficina'];

    public const REGISTERED_MESSAGE = 'Conta criada. Enviamos as boas-vindas para :email. Próximo passo: adicione seu veículo.';

    public const LOGGED_OUT_MESSAGE = 'Você saiu da sua conta.';

    public const SOCIAL_LOGIN_FAILED_MESSAGE = 'Não foi possível entrar com :provider. Tente novamente.';

    public const SOCIAL_ADMIN_MESSAGE = 'Esta conta entra só com e-mail e senha.';

    public const SOCIAL_NO_WORKSHOP_MESSAGE = 'Não encontramos uma oficina com este e-mail. Para cadastrar a sua, use "Cadastre sua oficina".';

    public const APPLE_MISSING_EMAIL_MESSAGE = 'A Apple não enviou seu e-mail. Entre de novo e permita compartilhar o e-mail — o e-mail oculto da Apple também funciona.';

    /**
     * Chave da sessão com o nonce cru do Sign in with Apple JS: a tela entrega o hash à Apple e o
     * verificador confere o token contra o hash deste valor. Vale para uma tentativa só.
     */
    private const APPLE_NONCE_SESSION_KEY = 'social_login.apple_nonce';

    /**
     * Portais com Google e Apple na web. O Painel admin fica de fora.
     *
     * @var list<string>
     */
    private const SOCIAL_LOGIN_PORTALS = ['usuario', 'lojista', 'oficina'];

    public function __construct(private OwnerSignupService $ownerSignup) {}

    public function showLoginHub(Request $request): View
    {
        return view('auth.login-hub', [
            'portalOptions' => array_map(fn (string $slug): array => $this->hubOption($slug), self::HUB_PORTALS),
            'intendedNotice' => $this->intendedNotice($request),
        ]);
    }

    public function showLogin(string $portal): View
    {
        abort_unless($this->portalIsValid($portal), 404);

        return view('auth.login', [
            'portal' => $portal,
            'portalConfig' => $this->portalConfig($portal),
            'socialLogin' => $this->socialLoginConfig($portal),
        ]);
    }

    public function loginWithGoogle(Request $request, string $portal, GoogleIdTokenVerifier $tokens, SocialSignIn $socialSignIn): RedirectResponse
    {
        abort_unless(in_array($portal, self::SOCIAL_LOGIN_PORTALS, true), 404);

        $request->validate(['credential' => ['required', 'string']]);

        try {
            $identity = $tokens->verify((string) $request->input('credential'));
        } catch (InvalidGoogleIdTokenException $exception) {
            Log::warning('Web Google sign-in rejected', ['reason' => $exception->getMessage()]);

            return $this->socialLoginFailed('Google');
        }

        return $this->socialLoginResponse(
            $request,
            $socialSignIn->attempt(VerifiedSocialIdentity::fromGoogle($identity), $portal, refuseAdminAccounts: true),
            $portal,
            provider: 'Google',
        );
    }

    public function loginWithApple(Request $request, string $portal, AppleIdentityTokenVerifier $tokens, SocialSignIn $socialSignIn): RedirectResponse
    {
        abort_unless(in_array($portal, self::SOCIAL_LOGIN_PORTALS, true), 404);

        $request->validate([
            'id_token' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $rawNonce = $request->session()->pull(self::APPLE_NONCE_SESSION_KEY);

        if (! is_string($rawNonce) || $rawNonce === '') {
            return $this->socialLoginFailed('Apple');
        }

        try {
            $identity = $tokens->verify((string) $request->input('id_token'), $rawNonce);
        } catch (InvalidAppleIdentityTokenException $exception) {
            Log::warning('Web Apple sign-in rejected', ['reason' => $exception->getMessage()]);

            return $this->socialLoginFailed('Apple');
        }

        // A Apple manda o nome só na primeira autorização, e só para o navegador.
        $name = $request->filled('name') ? trim((string) $request->input('name')) : null;

        return $this->socialLoginResponse(
            $request,
            $socialSignIn->attempt(VerifiedSocialIdentity::fromApple($identity, $name), $portal, refuseAdminAccounts: true),
            $portal,
            provider: 'Apple',
        );
    }

    public function login(Request $request, string $portal): RedirectResponse
    {
        abort_unless($this->portalIsValid($portal), 404);

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $identity = Identity::query()->where('email', $credentials['email'])->first();

        $passwordMatches = PasswordGuessLimit::check(
            $credentials['email'],
            fn (): bool => $identity !== null && Hash::check($credentials['password'], (string) $identity->password),
        );

        if ($passwordMatches === null) {
            return back()->withErrors([
                'credentials' => PasswordGuessLimit::message($credentials['email']),
            ])->onlyInput('email');
        }

        if ($identity === null || ! $passwordMatches) {
            return back()->withErrors([
                'credentials' => 'E-mail ou senha incorretos.',
            ])->onlyInput('email');
        }

        $this->rehashIdentityPasswordIfNeeded($identity, $credentials['password']);

        $user = $identity->accountFor(self::LOGIN_PORTALS[$portal]);

        if ($user === null) {
            return $this->wrongPortalResponse($identity);
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->to($this->redirectAfterLogin($request, $user, self::LOGIN_PORTALS[$portal]));
    }

    public function showRegister(Request $request): View
    {
        $errors = $request->session()->get('errors');

        return view('auth.register', [
            // "Este e-mail já está cadastrado." (lang/pt_BR/validation.php, custom.email.unique):
            // a tela oferece entrar ou redefinir a senha em vez de outro cadastro.
            'emailTaken' => $errors instanceof ViewErrorBag
                && $errors->getBag('default')->first('email') === trans('validation.custom.email.unique'),
            'intendedNotice' => $this->intendedNotice($request),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        if (in_array($request->input('user_type'), ['garage', 'workshop'], true)) {
            return back()->withErrors([
                'user_type' => 'Cadastro público disponível apenas para proprietários de veículos.',
            ])->onlyInput('name', 'email', 'phone', 'document');
        }

        $request->merge([
            'document' => $request->filled('document')
                ? preg_replace('/\D/', '', (string) $request->input('document'))
                : null,
            'phone' => $request->filled('phone')
                ? preg_replace('/\D/', '', (string) $request->input('phone'))
                : null,
        ]);

        // O e-mail já pode ter identidade — a pessoa tem conta de oficina ou de loja e quer o
        // perfil de proprietário. Nesse caso ela não escolhe senha nova: a senha é da identidade e
        // o cadastro pede a dela (App\Rules\MatchesIdentityPassword). O que bloqueia o cadastro é
        // o papel já existir, não o e-mail (App\Rules\AvailableForUserType).
        $identity = Identity::query()
            ->where('email', (string) $request->input('email'))
            ->first();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', new AvailableForUserType(Portal::Owner->value)],
            'password' => $identity === null
                ? ['required', 'string', 'min:8', 'confirmed']
                : ['required', 'string', new MatchesIdentityPassword($identity)],
            'phone' => ['nullable', 'string', 'min:10', 'max:11'],
            'document' => ['nullable', 'string', 'regex:/^(\d{11}|\d{14})$/'],
        ], [
            'password.min' => 'A senha deve ter no mínimo 8 caracteres.',
            'password.confirmed' => 'A confirmação da senha não confere.',
            'document.regex' => 'Informe um CPF (11 dígitos) ou CNPJ (14 dígitos) válido.',
        ]);

        // Conta irmã entra na identidade que já existe, com a senha dela intocada; conta nova ganha
        // a identidade dela ao ser gravada (App\Models\User::save). A criação é a mesma do cadastro
        // em etapas (/cadastro), por isso mora num serviço.
        $user = $this->ownerSignup->register($data, $identity);

        UserRegistered::dispatch($user, RegistrationSource::Web);

        Auth::login($user);
        $request->session()->regenerate();

        // Quem chegou por um link da área (a busca de veículo, por exemplo) volta para ele. O e-mail
        // na mensagem deixa visível um erro de digitação logo depois do cadastro.
        return redirect()
            ->to($this->redirectAfterLogin($request, $user, Portal::Owner))
            ->with('success', str_replace(':email', $user->email, self::REGISTERED_MESSAGE))
            ->with('analytics_event', 'sign_up');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', self::LOGGED_OUT_MESSAGE);
    }

    /**
     * O que a tela precisa para desenhar os botões de Google e Apple, ou null quando nenhum vale
     * para este portal (admin) ou nenhum está configurado.
     *
     * O nonce da Apple nasce aqui, a cada abertura da tela: o cru fica na sessão e a tela recebe só
     * o hash, que a Apple grava no token.
     *
     * @return array{google: array{client_id: string, url: string}|null, apple: array{client_id: string, redirect_uri: string, nonce: string, url: string}|null}|null
     */
    private function socialLoginConfig(string $portal): ?array
    {
        if (! in_array($portal, self::SOCIAL_LOGIN_PORTALS, true)) {
            return null;
        }

        $googleClientId = (string) config('services.google.web_client_id');
        $appleClientId = (string) config('services.apple.web_client_id');
        $appleRedirectUri = (string) config('services.apple.web_redirect_uri');

        $google = $googleClientId === '' ? null : [
            'client_id' => $googleClientId,
            'url' => route('login.google', $portal),
        ];

        $apple = null;

        if ($appleClientId !== '' && $appleRedirectUri !== '') {
            $rawNonce = Str::random(40);
            session()->put(self::APPLE_NONCE_SESSION_KEY, $rawNonce);

            $apple = [
                'client_id' => $appleClientId,
                'redirect_uri' => $appleRedirectUri,
                'nonce' => hash('sha256', $rawNonce),
                'url' => route('login.apple', $portal),
            ];
        }

        if ($google === null && $apple === null) {
            return null;
        }

        return ['google' => $google, 'apple' => $apple];
    }

    /**
     * O resultado do login social virando sessão e redirect, com as mesmas saídas do login por
     * senha: porta errada aponta a área certa, e entrar regenera a sessão.
     */
    private function socialLoginResponse(Request $request, SocialSignInResult $result, string $portal, string $provider): RedirectResponse
    {
        if ($result->status === SocialSignInResult::WRONG_PORTAL) {
            $identity = $this->identityForEmail($result->email, $result->caseInsensitiveEmail);

            if ($identity === null) {
                // Sem conta no e-mail, só a oficina recusa (login social não cria oficina).
                return back()->withErrors([
                    'credentials' => self::LOGIN_PORTALS[$portal] === Portal::Workshop
                        ? self::SOCIAL_NO_WORKSHOP_MESSAGE
                        : $this->socialLoginFailedMessage($provider),
                ]);
            }

            return $this->wrongPortalResponse($identity);
        }

        if (! $result->succeeded()) {
            return back()->withErrors([
                'credentials' => match ($result->status) {
                    SocialSignInResult::ADMIN_REQUIRES_PASSWORD => self::SOCIAL_ADMIN_MESSAGE,
                    SocialSignInResult::MISSING_EMAIL => self::APPLE_MISSING_EMAIL_MESSAGE,
                    default => $this->socialLoginFailedMessage($provider),
                },
            ]);
        }

        Auth::login($result->user);
        $request->session()->regenerate();

        $redirect = redirect()->to($this->redirectAfterLogin($request, $result->user, self::LOGIN_PORTALS[$portal]));

        if ($result->isNewUser) {
            $redirect->with('analytics_event', 'sign_up')
                ->with('analytics_method', Str::lower($provider));
        }

        return $redirect;
    }

    private function socialLoginFailed(string $provider): RedirectResponse
    {
        return back()->withErrors([
            'credentials' => $this->socialLoginFailedMessage($provider),
        ]);
    }

    private function socialLoginFailedMessage(string $provider): string
    {
        return str_replace(':provider', $provider === 'Apple' ? 'a Apple' : 'o Google', self::SOCIAL_LOGIN_FAILED_MESSAGE);
    }

    private function identityForEmail(?string $email, bool $caseInsensitive): ?Identity
    {
        if ($email === null || $email === '') {
            return null;
        }

        return Identity::query()
            ->when(
                $caseInsensitive,
                fn ($query) => $query->whereRaw('lower(email) = ?', [mb_strtolower($email)]),
                fn ($query) => $query->where('email', $email),
            )
            ->first();
    }

    private function portalIsValid(string $portal): bool
    {
        return array_key_exists($portal, self::LOGIN_PORTALS);
    }

    /**
     * O segmento da tela de entrada vem do próprio portal (`App\Enums\Portal::slug`), e não de uma
     * busca invertida no mapa: é a mesma palavra que a API aceita em `portal`, e ter uma fonte só
     * é o que impede as duas pontas de divergirem.
     */
    private function loginSlug(Portal $portal): string
    {
        return $portal->slug();
    }

    /**
     * Cabeçalho (título, descrição e ícone) e link de rodapé da tela de login de cada portal.
     *
     * @return array{title: string, subtitle: string, icon: string, footer: array{prompt: string, label: string, url: string}|null}
     */
    private function portalConfig(string $portal): array
    {
        $partnershipUrl = route('contact.show', ['assunto' => 'partnership']);

        return match (self::LOGIN_PORTALS[$portal]) {
            Portal::Admin => [
                'title' => 'Painel Administrador',
                'subtitle' => 'Acesso exclusivo para a gestão da plataforma.',
                'icon' => 'cog-6-tooth',
                'footer' => null,
            ],
            Portal::Dealer => [
                'title' => 'Área do Lojista',
                'subtitle' => 'Estoque, consignações e manutenções da sua loja.',
                'icon' => 'building-storefront',
                'footer' => ['prompt' => 'Quer trazer sua loja para a RevisaLog?', 'label' => 'Fale com a equipe', 'url' => $partnershipUrl],
            ],
            Portal::Workshop => [
                'title' => 'Área da Oficina',
                'subtitle' => 'Ordens de serviço com o Selo da oficina e o perfil da sua oficina.',
                'icon' => 'wrench-screwdriver',
                'footer' => ['prompt' => 'Quer trazer sua oficina para a RevisaLog?', 'label' => 'Cadastre sua oficina', 'url' => route('workshops.landing')],
            ],
            Portal::Owner => [
                'title' => 'Área do Proprietário',
                'subtitle' => 'Histórico dos seus veículos e manutenções.',
                'icon' => 'user',
                'footer' => ['prompt' => 'Não tem conta?', 'label' => 'Criar conta grátis', 'url' => route('register')],
            ],
        };
    }

    /**
     * Cartão de um perfil no hub.
     *
     * @return array{slug: string, label: string, description: string, icon: string, url: string}
     */
    private function hubOption(string $slug): array
    {
        $portalConfig = $this->portalConfig($slug);

        return [
            'slug' => $slug,
            'label' => match (self::LOGIN_PORTALS[$slug]) {
                Portal::Dealer => 'Lojista',
                Portal::Workshop => 'Oficina',
                default => 'Proprietário de veículo',
            },
            'description' => match (self::LOGIN_PORTALS[$slug]) {
                Portal::Dealer => 'Loja, garagem ou revenda: estoque e manutenções.',
                Portal::Workshop => 'Ordens de serviço com o Selo da oficina.',
                default => 'Histórico dos seus veículos e manutenções.',
            },
            'icon' => $portalConfig['icon'],
            'url' => route(self::LOGIN_PORTALS[$slug]->loginRoute()),
        ];
    }

    /**
     * Por que o visitante está no hub ou no cadastro: 'search' quando o link protegido era a busca
     * de veículo, 'comment' quando era um artigo do blog (entrar para comentar), 'protected' para qualquer outra página que exige conta e null quando ele veio
     * direto.
     */
    private function intendedNotice(Request $request): ?string
    {
        $intendedUrl = $request->session()->get('url.intended');

        if (! is_string($intendedUrl) || $intendedUrl === '') {
            return null;
        }

        $path = '/'.ltrim((string) parse_url($intendedUrl, PHP_URL_PATH), '/');

        return match (true) {
            str_starts_with($path, '/buscar-veiculo') => 'search',
            str_starts_with($path, '/blog/') => 'comment',
            default => 'protected',
        };
    }

    /**
     * Senha certa, porta errada: a mensagem nomeia as áreas que este e-mail abre e o link leva
     * direto à primeira delas, com o e-mail preenchido. Com um papel só — o caso de toda a base de
     * hoje — a frase é a mesma de sempre; com contas irmãs ela lista as áreas, que é justamente
     * quando a pessoa precisa saber qual é qual.
     *
     * A sessão não é invalidada porque ninguém entrou: a senha foi conferida na identidade, sem
     * logar conta nenhuma.
     */
    private function wrongPortalResponse(Identity $identity): RedirectResponse
    {
        $portals = $identity->accessiblePortals();

        // Identidade sem nenhuma conta não deveria existir (toda identidade nasce com um papel);
        // se existir, não há área para sugerir e a resposta é a genérica.
        if ($portals === []) {
            return back()->withErrors([
                'credentials' => 'E-mail ou senha incorretos.',
            ])->onlyInput('email');
        }

        $suggestedPortal = $portals[0];

        return back()
            ->withErrors(['email' => $this->wrongPortalMessage($portals)])
            ->with('suggested_portal', [
                'url' => route($suggestedPortal->loginRoute()),
                'label' => 'Ir para a '.$this->portalConfig($this->loginSlug($suggestedPortal))['title'],
            ])
            ->onlyInput('email');
    }

    /**
     * @param  non-empty-list<Portal>  $portals
     */
    private function wrongPortalMessage(array $portals): string
    {
        if (count($portals) > 1) {
            $titles = array_map(
                fn (Portal $portal): string => $this->portalConfig($this->loginSlug($portal))['title'],
                $portals,
            );

            $last = array_pop($titles);

            return 'Este e-mail não tem perfil nesta área. Com ele você entra em: '
                .implode(', ', $titles).' e '.$last.'.';
        }

        return match ($portals[0]) {
            Portal::Owner => 'Esta conta é de proprietário de veículo. Entre pela Área do Proprietário.',
            Portal::Dealer => 'Esta conta é de lojista. Entre pela Área do Lojista.',
            Portal::Workshop => 'Esta conta é de oficina. Entre pela Área da Oficina.',
            Portal::Admin => 'Esta conta é de administrador. Entre pelo Painel Administrador.',
        };
    }

    /**
     * Mesma atualização de hash que o EloquentUserProvider fazia no Auth::attempt: senha gravada
     * com um custo antigo é regravada no login. Sem isto, trocar o custo do bcrypt deixaria de
     * valer para quem já tem conta.
     */
    private function rehashIdentityPasswordIfNeeded(Identity $identity, #[\SensitiveParameter] string $plainPassword): void
    {
        if (! config('hashing.rehash_on_login', true)) {
            return;
        }

        if (Hash::needsRehash((string) $identity->password)) {
            $identity->forceFill(['password' => $plainPassword])->save();
        }
    }

    /**
     * Volta à página protegida que levou ao login só quando ela é de uma área desta conta. Um
     * visitante que abriu /admin/dashboard e entrou como oficina vai ao Início da oficina, e não
     * a um 403.
     */
    private function redirectAfterLogin(Request $request, User $user, Portal $portal): string
    {
        $intendedUrl = $request->session()->pull('url.intended');

        if (is_string($intendedUrl) && PortalAccess::allowsIntendedUrl($user, $intendedUrl, $request->getHost())) {
            return $intendedUrl;
        }

        return route($portal->dashboardRouteFor($user));
    }
}
