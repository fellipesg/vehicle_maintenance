<?php

namespace App\Providers;

use App\Database\PostgresConnection;
use App\Models\BlogComment;
use App\Models\Invoice;
use App\Models\Maintenance;
use App\Models\MaintenancePhoto;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\Workshop;
use App\Policies\BlogCommentPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\MaintenancePhotoPolicy;
use App\Policies\MaintenancePolicy;
use App\Policies\VehicleInspectionPolicy;
use App\Policies\VehiclePolicy;
use App\Policies\WorkshopPolicy;
use App\Services\Maintenance\MaintenanceOwnerDecisionService;
use App\Support\ApiResponse;
use App\Support\Maintenance\MaintenancePhotoUrls;
use App\Support\StorageEndpointResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    private const AUTH_PER_IP_PER_MINUTE = 30;

    public function register(): void
    {
        Connection::resolverFor('pgsql', function ($connection, $database, $prefix, $config) {
            return new PostgresConnection($connection, $database, $prefix, $config);
        });

        // scoped, não singleton: o serviço guarda em memória o resultado de isCurrentOwner por
        // (conta, veículo), e sem uma instância única por requisição esse memo não existe — o
        // MaintenanceResource resolve o serviço por registro para responder can_dispute, e cada
        // instância nova repetia a consulta de policy, uma por linha da listagem. O container
        // esquece instâncias scoped a cada requisição e a cada job da fila, que é o que impede a
        // resposta de propriedade de envelhecer dentro de um worker.
        $this->app->scoped(MaintenanceOwnerDecisionService::class);
    }

    public function boot(): void
    {
        $this->configureLocale();

        // `nonce="@cspNonce"` nos scripts inline. Fora de um pedido web (console, teste de view
        // isolada) sai vazio, e um `nonce` vazio não muda o comportamento da tag.
        Blade::directive(
            'cspNonce',
            fn (): string => "<?php echo e(\App\Support\Security\ContentSecurityPolicy::nonce() ?? ''); ?>",
        );

        MaintenancePhotoUrls::registerLocalTemporaryUrls(Storage::disk('public'));

        Model::preventLazyLoading(! $this->app->isProduction());

        // Em produção, nenhum comando que apaga dados pode rodar: o deploy usa `migrate --force`,
        // e migrate:fresh/refresh/reset/rollback e db:wipe não fazem parte dele. Vale para quem
        // abrir um shell na instância com o .env de produção carregado.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        if (! $this->app->runningInConsole() && $this->requestIsHttps()) {
            URL::forceScheme('https');
        }

        RateLimiter::for('auth', fn (Request $request) => $this->buildAuthRateLimit(
            $request,
            fn (Request $request, array $headers) => $this->tooManyAttemptsJson($headers),
        ));

        // O formulário web volta com aviso, mas um cliente que pede JSON (um XHR no mesmo
        // formulário) não lê o erro do flash: para ele o redirect esconderia o 429 e o Retry-After.
        RateLimiter::for('auth-web', fn (Request $request) => $this->buildAuthRateLimit(
            $request,
            fn (Request $request, array $headers) => $request->expectsJson()
                ? $this->tooManyAttemptsJson($headers)
                : redirect()
                    ->back()
                    ->withInput($request->only('email', 'name', 'phone', 'document', 'trade_name', 'cnpj', 'ref'))
                    ->withErrors([
                        'email' => $this->tooManyAttemptsMessage($headers),
                    ]),
        ));

        /*
         * Cadastro em etapas (/cadastro). Dois baldes, porque as etapas são ataques diferentes:
         * a etapa 1 diz se um e-mail tem conta (enumeração, teto por aparelho) e a etapa 2 recebe
         * tentativas da senha de uma conta que já existe (adivinhação, teto por e-mail e aparelho).
         * O e-mail vem da sessão do fluxo: o formulário da senha não o reenvia.
         *
         * Balde próprio e não o `auth-web`: ali a chave cai em 'login:<e-mail>|<ip>' fora dos
         * caminhos conhecidos, e um cadastro passaria a gastar a cota de login daquele e-mail.
         */
        RateLimiter::for('signup', function (Request $request): array {
            $limits = [Limit::perMinute(5)->by('signup-ip|'.$request->ip())];

            if ($request->routeIs('signup.password.store')) {
                $email = Str::lower((string) ($request->session()->get('signup')['email'] ?? ''));

                $limits[] = Limit::perMinute(5)->by('signup-password|'.$email.'|'.$request->ip());
            }

            return $limits;
        });

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)->by(
            (string) ($request->user()?->id ?: $request->ip()),
        ));

        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(20)->by(
            'search|'.$request->ip(),
        ));

        // Mesmos limites do pedido de link pelo portal (PasswordResetController): por e-mail e
        // aparelho a cada 15 minutos, mais um teto por aparelho para qualquer e-mail.
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perMinutes(15, 5)->by(
                'password-forgot|'.Str::lower((string) $request->input('email', '')).'|'.$request->ip(),
            ),
            Limit::perHour(20)->by('password-forgot-ip|'.$request->ip()),
        ]);

        // Link de criar senha pedido em "Minha conta": vai sempre para o e-mail da própria conta,
        // então a chave é ela. O broker ainda segura 1 minuto entre dois envios.
        RateLimiter::for('account-password-link', fn (Request $request) => [
            Limit::perMinutes(15, 5)->by('account-password-link|'.($request->user()?->id ?: $request->ip())),
        ]);

        // Claiming a vehicle is guarded by plate + RENAVAM, so cap the guesses per account.
        RateLimiter::for('vehicle-link', fn (Request $request) => Limit::perMinute(10)->by(
            'vehicle-link|'.($request->user()?->id ?: $request->ip()),
        ));

        // Consulta por chassi da oficina: limitada para não virar sondagem de carros alheios.
        RateLimiter::for('workshop-chassis-lookup', fn (Request $request) => Limit::perMinute(20)->by(
            'workshop-chassis|'.($request->user()?->id ?: $request->ip()),
        ));

        // Busca de veículo por identificador em tela que exige login (`?identifier=` do
        // /buscar-veiculo, `?license_plate=` e `?chassis=` da etapa 1 da OS): é oráculo de
        // enumeração como as buscas abertas, mas o balde `search` é só por IP, e ali a cota de quem
        // tem conta era gasta por estranhos — dois funcionários atrás do mesmo NAT se atrapalhavam, e
        // qualquer pessoa na mesma rede usando /verificar ou /v/{code} esgotava a cota da tela que
        // registra serviço. A chave é a conta: quem sonda responde por ela, que é o que o visitante
        // não tem. O IP fica só de reserva, para o caso de a rota perder o `auth`.
        RateLimiter::for('account-vehicle-search', function (Request $request) {
            // Formulário abrindo vazio não acha veículo nenhum: só gasta ficha quem manda
            // identificador. (Depois de um erro de validação o old input repete um identificador que
            // a própria conta já enviou, então isso não abre caminho de sondagem.)
            if (! $request->anyFilled(['identifier', 'license_plate', 'chassis'])) {
                return Limit::none();
            }

            return Limit::perMinute(20)->by(
                'account-vehicle-search|'.($request->user()?->id ?: $request->ip()),
            );
        });

        RateLimiter::for('workshop-invites', fn (Request $request) => Limit::perMinute(20)->by(
            'workshop-invites|'.($request->user()?->id ?: $request->ip()),
        ));

        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by(
            'uploads|'.($request->user()?->id ?: $request->ip()),
        ));

        // The challenge payload carries challenge_token (not email): 5 guesses per
        // challenge, plus a per-IP cap across challenges.
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('2fa|'.hash('sha256', (string) $request->input('challenge_token', '')).'|'.$request->ip()),
            Limit::perMinute(10)->by('2fa-ip|'.$request->ip()),
        ]);

        // O /contato só manda para o suporte: o e-mail digitado vira Reply-To, nunca destinatário,
        // então não há como usar o formulário para encher a caixa de outra pessoa. Teto por IP basta.
        RateLimiter::for('contact', fn (Request $request) => Limit::perMinute(5)->by(
            'contact|'.$request->ip(),
        ));

        // O /excluir-conta manda o link de exclusão para o endereço que foi digitado, então um teto
        // só por IP não protege o destinatário: trocar de IP libera quantos e-mails o atacante
        // quiser para a mesma caixa. Daí o balde por destinatário, que soma todos os IPs. A chave é
        // o e-mail digitado e não a conta encontrada, para o 429 não revelar quem tem cadastro —
        // mesma regra da resposta única do AccountDeletionController e do PasswordResetController.
        // O preço conhecido é poder gastar a cota de alguém; quem precisa excluir a conta ainda tem
        // o caminho pelo app e o e-mail do suporte, os dois citados na própria página.
        RateLimiter::for('account-deletion', fn (Request $request) => [
            Limit::perMinute(5)->by('account-deletion-ip|'.$request->ip()),
            Limit::perHour(20)->by('account-deletion-ip-hourly|'.$request->ip()),
            Limit::perDay(5)->by('account-deletion-email|'.hash('sha256', Str::lower((string) $request->input('email', '')))),
        ]);

        // Comentário do blog: quem responde pelo texto é a conta, não o IP (NAT, rede da oficina).
        // 5 por minuto contra rajada e 30 por dia contra quem espalha spam devagar.
        RateLimiter::for('blog-comments', fn (Request $request) => [
            Limit::perMinute(5)->by('blog-comments|'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(30)->by('blog-comments-daily|'.($request->user()?->id ?: $request->ip())),
        ]);

        /*
         * Contestar um registro de oficina (OS ou laudo de vistoria) dispara e-mail para a caixa da
         * oficina, e a rota não tinha teto nenhum: cada POST regravava o motivo e mandava **outro**
         * e-mail, então o dono atual de um veículo podia encher a caixa da oficina com um formulário
         * de 500 caracteres livres. É o caso que .ai/rules/abuse-guards.md cobre ("rota que dispara
         * e-mail tem balde próprio"), e o balde é só destas rotas — nunca dividido com as de busca
         * ou de upload.
         *
         * A chave é a conta, não o IP: as quatro rotas exigem login, e num balde por IP a cota de
         * quem tem conta é gasta por estranhos atrás do mesmo NAT (o defeito que levou
         * /oficina/manutencoes/nova para `account-vehicle-search`). O IP fica de reserva, para o caso
         * de a rota perder o `auth`.
         *
         * Um balde para as duas áreas de propósito, como em `account-vehicle-search`: é a mesma
         * política — a resposta do proprietário a um registro de oficina —, e contestar por duas
         * telas não dá duas cotas. Retirar entra junto porque retirar e contestar de novo é
         * exatamente a sequência que repete o e-mail.
         *
         * Os limites são os do comentário do blog, que é o outro texto livre de conta logada: 5 por
         * minuto contra rajada e 30 por dia contra quem insiste devagar. Uma contestação de verdade
         * é um punhado na vida da conta; 30 por dia não alcança ninguém de boa-fé.
         */
        RateLimiter::for('owner-disputes', fn (Request $request) => [
            Limit::perMinute(5)->by('owner-disputes|'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(30)->by('owner-disputes-daily|'.($request->user()?->id ?: $request->ip())),
        ]);

        // Relatório de CSP: o navegador manda um por recurso bloqueado, sem sessão, então o balde
        // é largo de propósito — o teto existe para o log não virar alvo, não para frear a página.
        RateLimiter::for('csp-report', fn (Request $request) => Limit::perMinute(120)->by(
            'csp-report|'.$request->ip(),
        ));

        if ($this->app->runningInConsole()) {
            $this->describeAbuseGuards();
        }

        Gate::policy(Vehicle::class, VehiclePolicy::class);
        Gate::policy(Maintenance::class, MaintenancePolicy::class);
        Gate::policy(MaintenancePhoto::class, MaintenancePhotoPolicy::class);
        Gate::policy(Workshop::class, WorkshopPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(VehicleInspection::class, VehicleInspectionPolicy::class);
        Gate::policy(BlogComment::class, BlogCommentPolicy::class);

        Storage::extend('s3', fn ($app, array $config) => $app['filesystem']->createS3Driver(
            StorageEndpointResolver::apply($config)
        ));
    }

    /**
     * `php artisan about` responde se o captcha do /contato está de pé, porque a chave vem do
     * ambiente e some sem avisar. Em produção o formulário recusa tudo sem ela
     * (App\Http\Requests\Web\StoreContactRequest), então vale poder conferir sem abrir o .env.
     *
     * Só no console: AboutCommand::add guarda o resolvedor num estático, e registrar a cada
     * requisição só empilharia cópias de algo que apenas o comando lê.
     */
    private function describeAbuseGuards(): void
    {
        AboutCommand::add('RevisaLog', fn () => [
            'Captcha do /contato (Turnstile)' => filled(config('services.turnstile.secret_key'))
                ? '<fg=green;options=bold>configurado</>'
                : '<fg=red;options=bold>SEM CHAVE</>',
        ]);
    }

    /**
     * Carbon's package provider already follows app.locale; setting it here keeps
     * diffForHumans()/translatedFormat() and Number helpers in pt_BR even if that
     * provider stops being discovered.
     */
    private function configureLocale(): void
    {
        $locale = $this->app->getLocale();

        Carbon::setLocale($locale);
        Number::useLocale($locale);
    }

    /**
     * Mesma resposta para a API e para um cliente JSON na rota web: envelope com a mensagem em
     * pt-BR e os cabeçalhos do limiter, Retry-After incluído.
     *
     * @param  array<string, mixed>  $headers  Rate limiter headers, including Retry-After.
     */
    private function tooManyAttemptsJson(array $headers): JsonResponse
    {
        return ApiResponse::error($this->tooManyAttemptsMessage($headers), 429)->withHeaders($headers);
    }

    /**
     * @param  array<string, mixed>  $headers  Rate limiter headers, including Retry-After.
     */
    private function tooManyAttemptsMessage(array $headers): string
    {
        $seconds = max(1, (int) ($headers['Retry-After'] ?? 60));

        return trans_choice('auth.too_many_attempts', $seconds, ['seconds' => $seconds]);
    }

    /**
     * Login is keyed on email+IP, so it also gets a per-IP cap to stop one IP
     * spraying many emails. Register and OAuth buckets are already per-IP.
     *
     * @return list<Limit>
     */
    private function buildAuthRateLimit(Request $request, callable $response): array
    {
        $limits = [
            Limit::perMinute(5)
                ->by($this->authRateLimitKey($request))
                ->response($response),
        ];

        if ($this->isLoginRequest($request)) {
            $limits[] = Limit::perMinute(self::AUTH_PER_IP_PER_MINUTE)
                ->by('login-ip|'.$request->ip())
                ->response($response);
        }

        return $limits;
    }

    private function isLoginRequest(Request $request): bool
    {
        return ! $request->is('api/v1/register', 'register', 'para-oficinas/cadastro', 'api/v1/auth/*/callback', 'api/v1/auth/apple');
    }

    private function authRateLimitKey(Request $request): string
    {
        if ($request->is('api/v1/register', 'register', 'para-oficinas/cadastro')) {
            return 'register|'.$request->ip();
        }

        if ($request->is('api/v1/auth/apple')) {
            return 'oauth:apple|'.$request->ip();
        }

        // Login web por Google/Apple: não há e-mail digitado, então o balde é do provedor e do
        // aparelho, separado da cota de senha.
        if ($request->routeIs('login.google', 'login.apple')) {
            return 'oauth-web:'.$request->route()->getName().'|'.$request->ip();
        }

        if ($request->is('api/v1/auth/*/callback')) {
            $provider = (string) $request->route('provider', 'unknown');

            return 'oauth:'.$provider.'|'.$request->ip();
        }

        $email = strtolower((string) $request->input('email', ''));

        return 'login:'.$email.'|'.$request->ip();
    }

    private function requestIsHttps(): bool
    {
        $request = request();

        if ($request->isSecure()) {
            return true;
        }

        $forwardedProto = $request->header('X-Forwarded-Proto', '');

        return str_contains(strtolower((string) $forwardedProto), 'https');
    }
}
