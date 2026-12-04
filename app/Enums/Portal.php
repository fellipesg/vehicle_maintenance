<?php

namespace App\Enums;

use App\Models\User;
use App\Support\Inspection\InspectionAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Área da conta (portal): fonte única do rótulo do perfil, da rota de Início, dos destinos do menu
 * e da ação principal de cada área. O shell (topbar, menu mobile, menu de conta), o <title> e as
 * notificações leem daqui; nenhuma view decide o portal por conta própria.
 *
 * Os valores são os de users.user_type ('user', 'garage', 'workshop'), mais 'admin', que é uma área
 * extra das contas com is_admin (a conta continua tendo o user_type dela).
 */
enum Portal: string
{
    case Owner = 'user';
    case Dealer = 'garage';
    case Workshop = 'workshop';
    case Admin = 'admin';

    /**
     * Portal da conta pelo user_type. Valor desconhecido ou vazio cai no Proprietário.
     */
    public static function forUserType(?string $userType): self
    {
        return match ($userType) {
            self::Dealer->value => self::Dealer,
            self::Workshop->value => self::Workshop,
            default => self::Owner,
        };
    }

    /**
     * Área em que a pessoa está agora: o Admin nas rotas admin.* (só para quem é admin) e, fora
     * delas, o portal do user_type. Visitante não tem área.
     */
    public static function current(?User $user, ?Request $request = null): ?self
    {
        if ($user === null) {
            return null;
        }

        $request ??= request();

        if ($user->isAdmin() && $request->routeIs('admin.*')) {
            return self::Admin;
        }

        return $user->portal();
    }

    /**
     * Área de entrada da conta, fora de qualquer rota: o Admin para quem é admin, o portal do
     * user_type para os demais. É para onde o login, o 403 de área errada e o "Voltar ao Início" da
     * página de erro levam (App\Support\PortalAccess).
     */
    public static function homeFor(User $user): self
    {
        return $user->isAdmin() ? self::Admin : $user->portal();
    }

    /**
     * Áreas que a conta pode abrir, na ordem do menu "Trocar de área": o portal do user_type e,
     * para admin, o Painel admin.
     *
     * @return list<self>
     */
    public static function accessibleBy(User $user): array
    {
        return $user->isAdmin() ? [$user->portal(), self::Admin] : [$user->portal()];
    }

    /**
     * Nome do perfil (chip do menu de conta e do menu mobile).
     */
    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Proprietário',
            self::Dealer => 'Lojista',
            self::Workshop => 'Oficina',
            self::Admin => 'Administrador',
        };
    }

    /**
     * Área no <title> ("Início · Proprietário · RevisaLog"). O admin usa a forma curta "Admin".
     */
    public function titleLabel(): string
    {
        return $this === self::Admin ? 'Admin' : $this->label();
    }

    /**
     * Rótulo do item que leva a esta área no menu "Trocar de área".
     */
    public function switchLabel(): string
    {
        return $this === self::Admin
            ? 'Painel admin'
            : 'Minha área de '.mb_strtolower($this->label());
    }

    /**
     * Rota do Início para esta conta. A loja — ou a oficina — em análise cai no próprio cadastro,
     * que é a única tela que ela abre: sem isto o login a mandaria para um dashboard que o
     * App\Http\Middleware\EnsureGarageApproved (ou EnsureWorkshopApproved) devolve, em círculo.
     */
    public function dashboardRouteFor(User $user): string
    {
        return self::awaitingApproval($user)
            ? (self::profileRouteFor($user) ?? $this->dashboardRoute())
            : $this->dashboardRoute();
    }

    /**
     * Conta de garagem cuja loja ainda não foi aprovada (ou foi recusada).
     */
    public static function dealerAwaitingApproval(?User $user): bool
    {
        if ($user === null || ! $user->isGarage()) {
            return false;
        }

        $garage = self::relationOf($user, 'garage');

        return ! ($garage?->isApproved() ?? false);
    }

    /**
     * Conta de oficina cujo cadastro já existe e ainda não foi aprovado (ou foi recusado). Conta
     * sem oficina cadastrada fica de fora: ela segue no onboarding, como o
     * App\Http\Middleware\EnsureWorkshopApproved também deixa.
     */
    public static function workshopAwaitingApproval(?User $user): bool
    {
        if ($user === null || ! $user->isWorkshop()) {
            return false;
        }

        $workshop = self::relationOf($user, 'workshop');

        return $workshop !== null && ! $workshop->isApproved();
    }

    /**
     * Conta presa ao próprio cadastro enquanto a equipe não confere (loja ou oficina).
     */
    public static function awaitingApproval(?User $user): bool
    {
        return self::dealerAwaitingApproval($user) || self::workshopAwaitingApproval($user);
    }

    /**
     * Loja ou oficina da conta, com `loadMissing` e não `$user->garage`: o
     * Model::preventLazyLoading está ligado fora de produção e isto roda no login, antes de
     * qualquer tela carregar o cadastro — ali uma violação viraria 500 em vez de resposta.
     *
     * Relação já anexada em memória vale como está (é como alguns testes montam a conta), e conta
     * ainda não gravada não tem o que consultar: sem chave, o eager load iria ao banco com `id 0`,
     * que o lazy load evitava sozinho.
     */
    private static function relationOf(User $user, string $relation): ?Model
    {
        if ($user->relationLoaded($relation)) {
            $loaded = $user->getRelation($relation);

            return $loaded instanceof Model ? $loaded : null;
        }

        if ($user->getKey() === null) {
            return null;
        }

        $value = $user->loadMissing($relation)->getRelation($relation);

        return $value instanceof Model ? $value : null;
    }

    /**
     * A tela de cadastro que a conta em análise continua abrindo.
     */
    private static function profileRouteFor(?User $user): ?string
    {
        return match (true) {
            self::dealerAwaitingApproval($user) => 'garage.profile.show',
            self::workshopAwaitingApproval($user) => 'workshop.profile.show',
            default => null,
        };
    }

    /**
     * Nome da área no mundo externo: o segmento das telas de entrada (`/login/usuario`) e o valor
     * que o app manda em `portal` no POST /api/v1/login. São a mesma palavra de propósito — a
     * escolha do hub do app vira o parâmetro da API e o caminho da tela web sem tradução no meio.
     *
     * Note que não é `$this->value`: ali ficam os valores de `users.user_type` ('user', 'garage',
     * 'workshop'), que são de banco, não de interface.
     */
    public function slug(): string
    {
        return match ($this) {
            self::Owner => 'usuario',
            self::Dealer => 'lojista',
            self::Workshop => 'oficina',
            self::Admin => 'admin',
        };
    }

    /**
     * Todos os slugs, para quem precisa validar a palavra que chegou (a regra `in:` do
     * `Api\V1\LoginRequest`). Derivar daqui é o que faz um `case` novo ser aceito nas duas pontas
     * sem ninguém lembrar de uma segunda lista.
     *
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_map(fn (self $portal): string => $portal->slug(), self::cases());
    }

    /**
     * O portal por slug, ou null quando a palavra não é de nenhum. Null em vez de exceção porque
     * quem chama é a borda (o `portal` que o app manda), e palavra desconhecida tem de virar recusa
     * — nunca um 500.
     */
    public static function fromSlug(?string $slug): ?self
    {
        foreach (self::cases() as $portal) {
            if ($portal->slug() === $slug) {
                return $portal;
            }
        }

        return null;
    }

    /**
     * Esta conta atende esta área? O Admin é a flag `is_admin`, e os outros são o `user_type`.
     *
     * O `match` é exaustivo de propósito, sem `default`: `case` novo no enum quebra aqui, que é o
     * lugar certo para lembrar de decidir o que o papel novo compara. Quem recebe slug do mundo
     * externo passa por `fromSlug` e já tratou o desconhecido antes de chegar aqui.
     */
    public function matches(User $user): bool
    {
        return match ($this) {
            self::Owner => $user->isUser(),
            self::Dealer => $user->isGarage(),
            self::Workshop => $user->isWorkshop(),
            self::Admin => $user->isAdmin(),
        };
    }

    /**
     * Rota do Início da área (destino do logo e de "Trocar de área").
     */
    public function dashboardRoute(): string
    {
        return match ($this) {
            self::Owner => 'user.dashboard',
            self::Dealer => 'garage.dashboard',
            self::Workshop => 'workshop.dashboard',
            self::Admin => 'admin.dashboard',
        };
    }

    /**
     * Tela de entrada do portal (/login/usuario, /login/lojista, /login/oficina, /login/admin).
     */
    public function loginRoute(): string
    {
        return match ($this) {
            self::Owner => 'login.usuario',
            self::Dealer => 'login.lojista',
            self::Workshop => 'login.oficina',
            self::Admin => 'login.admin',
        };
    }

    /**
     * Ficha do veículo nesta área, ou null quando a área não tem ficha (a oficina abre o veículo
     * pela OS).
     */
    public function vehicleRoute(): ?string
    {
        return match ($this) {
            self::Owner => 'user.vehicles.show',
            self::Dealer => 'garage.vehicles.show',
            self::Workshop => null,
            self::Admin => 'admin.vehicles.show',
        };
    }

    /**
     * Destinos do menu principal, na ordem Início, objeto principal, registros e perfil. O Admin
     * agrupa os itens (sidebar).
     *
     * O teto dos portais é de **largura**, não de gosto: a topbar é uma linha só (logo · destinos ·
     * ação principal · busca · sino · conta) com `flex-nowrap`, e em 1024px (o lg, onde ela aparece)
     * sobram 557px para os destinos. Medido: os cinco itens antigos da oficina ocupavam 590px —
     * "Minha oficina" já passava por cima da área do botão —, e com "Ordens de serviço" encurtado
     * para "OS" (a palavra que o produto usa: "Nova OS", "OS registrada") os seis itens ocupam
     * 574px. Antes de somar item, meça; rótulo longo custa mais que item.
     *
     * $user decide os itens que dependem da conta: Vistorias só aparece para quem pode emitir laudo
     * (App\Support\Inspection\InspectionAccess), porque menu que leva a um 403 é oferta falsa
     * (.ai/rules/features.md).
     *
     * @return list<array{label: string, route: string, icon: string, activePatterns: list<string>, fragment?: string}|array{label: string, items: list<array{label: string, route: string, icon: string, activePatterns: list<string>, fragment?: string}>}>
     */
    public function navigation(?User $user = null): array
    {
        return match ($this) {
            self::Owner => [
                self::item('Início', 'user.dashboard', 'home', ['user.dashboard']),
                self::item('Meus veículos', 'user.vehicles.index', 'truck', ['user.vehicles.*']),
                self::item('Manutenções', 'user.maintenances.index', 'wrench-screwdriver', ['user.maintenances.*']),
                self::item('Oficinas', 'user.workshops.index', 'building-storefront', ['user.workshops.*']),
            ],
            self::Dealer => [
                self::item('Início', 'garage.dashboard', 'home', ['garage.dashboard']),
                self::item('Estoque', 'garage.vehicles.index', 'truck', ['garage.vehicles.*']),
                self::item('Manutenções', 'garage.maintenances.index', 'wrench-screwdriver', ['garage.maintenances.*']),
                self::item('Minha loja', 'garage.profile.show', 'building-storefront', ['garage.profile.*']),
            ],
            self::Workshop => array_values(array_filter([
                self::item('Início', 'workshop.dashboard', 'home', ['workshop.dashboard']),
                self::item('OS', 'workshop.maintenances.index', 'clipboard-document', ['workshop.maintenances.*']),
                InspectionAccess::allowsIssuing($user)
                    ? self::item('Vistorias', 'workshop.inspections.index', 'document-text', ['workshop.inspections.*'])
                    : null,
                self::item('Validações', 'workshop.reviews.index', 'check-circle', ['workshop.reviews.*']),
                self::item('Modelos de garantia', 'workshop.warranty-templates.index', 'shield-check', ['workshop.warranty-templates.*']),
                self::item('Minha oficina', 'workshop.profile.show', 'building-storefront', ['workshop.profile.*']),
            ])),
            self::Admin => [
                self::item('Visão geral', 'admin.dashboard', 'chart-bar', ['admin.dashboard']),
                // Mapa é outra forma de ver um cadastro, não um destino do menu: a troca Lista | Mapa
                // fica na própria página, e cada mapa ativa o item da lista dele.
                ['label' => 'Cadastros', 'items' => [
                    self::item('Usuários', 'admin.users.index', 'users', ['admin.users.*', 'admin.maps.users']),
                    self::item('Lojas', 'admin.garages.index', 'building-office-2', ['admin.garages.*']),
                    self::item('Oficinas', 'admin.workshops.index', 'building-storefront', ['admin.workshops.*', 'admin.maps.workshops']),
                    self::item('Prospecção', 'admin.outreach.index', 'envelope', ['admin.outreach.*']),
                ]],
                ['label' => 'Frota', 'items' => [
                    self::item('Veículos', 'admin.vehicles.index', 'truck', ['admin.vehicles.*']),
                    self::item('Manutenções', 'admin.maintenances.index', 'wrench-screwdriver', ['admin.maintenances.*']),
                    self::item('Vistorias', 'admin.inspections.index', 'clipboard-document', ['admin.inspections.*']),
                ]],
                ['label' => 'Conteúdo', 'items' => [
                    self::item('Artigos do blog', 'admin.blog.index', 'newspaper', ['admin.blog.index', 'admin.blog.create', 'admin.blog.edit']),
                    self::item('Categorias do blog', 'admin.blog.categories.index', 'tag', ['admin.blog.categories.*']),
                    self::item('Comentários do blog', 'admin.blog.comments.index', 'chat-bubble-left-right', ['admin.blog.comments.*']),
                ]],
                ['label' => 'Catálogo', 'items' => [
                    self::item('Marcas e modelos', 'admin.brands.index', 'squares-2x2', ['admin.brands.*']),
                ]],
            ],
        };
    }

    /**
     * Ação principal da área (botão primário da topbar e do topo do menu mobile), ou null.
     *
     * @return array{label: string, route: string, icon: string}|null
     */
    /**
     * Ação principal para esta conta: a loja em análise não tem nenhuma, porque não pode mexer no
     * estoque.
     *
     * @return array{label: string, route: string, icon: string}|null
     */
    public function primaryActionFor(?User $user): ?array
    {
        return self::awaitingApproval($user) ? null : $this->primaryAction();
    }

    public function primaryAction(): ?array
    {
        return match ($this) {
            self::Owner => ['label' => 'Adicionar veículo', 'route' => 'user.vehicles.create', 'icon' => 'plus'],
            self::Dealer => ['label' => 'Adicionar ao estoque', 'route' => 'garage.vehicles.create', 'icon' => 'plus'],
            self::Workshop => ['label' => 'Nova OS', 'route' => 'workshop.maintenances.create', 'icon' => 'plus'],
            self::Admin => null,
        };
    }

    /**
     * navigation() pronta para <x-ui.nav :items>: href resolvido, active pelo nome da rota atual e
     * grupos preservados. Rotas que não existem ficam de fora (o menu não quebra se uma for
     * renomeada), assim como grupos que ficarem vazios.
     *
     * @return list<array{label: string, href: string, active: bool, icon: string}|array{label: string, items: list<array{label: string, href: string, active: bool, icon: string}>}>
     */
    public function navigationItems(?Request $request = null): array
    {
        $request ??= request();
        $entries = [];

        if (self::awaitingApproval($request->user())) {
            $profile = self::resolveItem(
                self::dealerAwaitingApproval($request->user())
                    ? self::item('Minha loja', 'garage.profile.show', 'building-storefront', ['garage.profile.*'])
                    : self::item('Minha oficina', 'workshop.profile.show', 'building-storefront', ['workshop.profile.*']),
                $request,
            );

            return $profile === null ? [] : [$profile];
        }

        foreach ($this->navigation($request->user()) as $entry) {
            if (isset($entry['items'])) {
                $groupItems = array_values(array_filter(array_map(
                    fn (array $item): ?array => self::resolveItem($item, $request),
                    $entry['items'],
                )));

                if ($groupItems !== []) {
                    $entries[] = ['label' => $entry['label'], 'items' => $groupItems];
                }

                continue;
            }

            $resolvedItem = self::resolveItem($entry, $request);

            if ($resolvedItem !== null) {
                $entries[] = $resolvedItem;
            }
        }

        return $entries;
    }

    /**
     * @param  list<string>  $activePatterns
     * @return array{label: string, route: string, icon: string, activePatterns: list<string>, fragment?: string}
     */
    private static function item(string $label, string $route, string $icon, array $activePatterns, ?string $fragment = null): array
    {
        $item = ['label' => $label, 'route' => $route, 'icon' => $icon, 'activePatterns' => $activePatterns];

        if ($fragment !== null) {
            $item['fragment'] = $fragment;
        }

        return $item;
    }

    /**
     * @param  array{label: string, route: string, icon: string, activePatterns: list<string>, fragment?: string}  $item
     * @return array{label: string, href: string, active: bool, icon: string}|null
     */
    private static function resolveItem(array $item, Request $request): ?array
    {
        if (! Route::has($item['route'])) {
            return null;
        }

        $href = route($item['route']);

        if (isset($item['fragment'])) {
            $href .= '#'.$item['fragment'];
        }

        return [
            'label' => $item['label'],
            'href' => $href,
            'active' => $request->routeIs(...$item['activePatterns']),
            'icon' => $item['icon'],
        ];
    }
}
