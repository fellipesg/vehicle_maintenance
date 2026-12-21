<?php

namespace App\Http\Middleware;

use App\Enums\WorkshopStatus;
use App\Models\Workshop;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enquanto a oficina não é aprovada, a conta de oficina não escreve nada: na web só abre "Minha
 * oficina", e na API só lê.
 *
 * É o mesmo portão do lojista (App\Http\Middleware\EnsureGarageApproved) e pelo mesmo motivo, só
 * que mais forte: a oficina escreve no histórico permanente de um chassi **com o Selo da oficina**,
 * que é o que o comprador confere em /v/{código}; move o hodômetro do veículo; e dispara convite
 * por e-mail e WhatsApp para terceiros (/manutencoes/{id}/convite). Nada disso pode sair de uma
 * oficina que ninguém conferiu — e um selo emitido não volta atrás.
 *
 * A web trabalha com lista de liberação e a API bloqueia por método: rota nova na área da oficina,
 * e endpoint novo de escrita, nascem fechados para a oficina pendente — o lado seguro de errar.
 *
 * O que é só da conta (logout, exclusão, senha, aparelho do push, sino) não passa por aqui: mora
 * num grupo próprio em routes/api.php, sem este middleware, e ApprovalGateExemptRoutesTest trava a
 * lista exata. A exceção é por rota, nunca por método.
 */
class EnsureWorkshopApproved
{
    /**
     * Rotas da web que a oficina em análise continua abrindo.
     *
     * @var list<string>
     */
    private const ALLOWED_WEB_ROUTES = [
        'workshop.profile.*',
    ];

    /**
     * Métodos que não mudam nada e seguem liberados na API, para o app poder mostrar a conta e
     * explicar a espera em vez de parecer quebrado.
     *
     * @var list<string>
     */
    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * $mode é 'api' no grupo da API (routes/api.php). Explícito de propósito: um cliente que não
     * manda Accept: application/json receberia o redirect da web em vez do 403.
     *
     * Não acrescente `|| $request->expectsJson()`: quem diz o modo é a rota, não o cabeçalho do
     * cliente. Com aquele `||` no lugar, bastava um Accept: application/json para a rota web entrar
     * no ramo da API, e aí o GET casava com READ_METHODS e **passava** — medido: a oficina em
     * análise abria /oficina/manutencoes com 200 em vez do redirect para "Minha oficina". No POST o
     * efeito era o envelope 403 da API no lugar do redirect. Nenhum cliente do repositório mandava
     * esse cabeçalho nessas rotas (o resources/js/api/client.js fala só com /api/v1), mas o portão
     * não pode depender disso.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $user = $request->user();

        // isWorkshop() antes de tocar a relação: ler $user->workshop aqui custaria uma consulta em
        // TODA requisição da API, inclusive de proprietário e de lojista (há teste de contagem de
        // queries em /my-vehicles que pega isso).
        if ($user === null || ! $user->isWorkshop()) {
            return $next($request);
        }

        $workshop = $user->workshop;

        // Conta sem oficina cadastrada passa: não há o que conferir ainda, e sem a linha de
        // workshops ela não registra OS nem emite selo (o store devolve "Cadastre sua oficina" e o
        // MaintenanceVerificationStamper exige $actor->workshop). As telas de onboarding seguem.
        if ($workshop === null || $workshop->isApproved()) {
            return $next($request);
        }

        if ($mode === 'api') {
            if (in_array($request->method(), self::READ_METHODS, true)) {
                return $next($request);
            }

            return $this->apiRefusal($workshop);
        }

        if ($request->routeIs(...self::ALLOWED_WEB_ROUTES)) {
            return $next($request);
        }

        return redirect()->route('workshop.profile.show')
            ->with('info', 'Sua oficina ainda está em análise. Enquanto isso, você pode completar o cadastro aqui.');
    }

    /**
     * O 403 da API diz **qual** situação barrou a escrita, em `error_code` (`WORKSHOP_PENDING` ou
     * `WORKSHOP_REJECTED`), no mesmo formato do `WRONG_PORTAL` de `Api\AuthController`.
     *
     * Antes, pendente e recusada recebiam a mesma frase de "em análise", e o app (que reconhece o
     * 403 por ela, em `lib/services/api_error.dart`) dizia à oficina recusada, para sempre, que ela
     * poderia registrar OS quando a equipe aprovasse. A mudança é aditiva:
     *
     * - pendente mantém a frase em inglês **idêntica** — app publicado compara por ela, e
     *   `.ai/rules/locale.md` só libera mexer em mensagem da API depois de confirmar isso;
     * - recusada ganha frase própria em pt-BR. Nenhum app compara essa frase, e o app antigo, que
     *   não conhece o `error_code`, mostra o `message` do corpo como está — então ela já sai pronta
     *   para a tela em vez de cair no "em análise" errado.
     */
    private function apiRefusal(Workshop $workshop): JsonResponse
    {
        [$message, $errorCode] = $workshop->status === WorkshopStatus::Rejected
            ? ['O cadastro da sua oficina foi recusado. Fale com a equipe pelo site para entender o motivo.', 'WORKSHOP_REJECTED']
            : ['Your workshop is still under review. You cannot create or change records yet.', 'WORKSHOP_PENDING'];

        $response = ApiResponse::error($message, 403);

        return $response->setData(array_merge((array) $response->getData(true), [
            'error_code' => $errorCode,
        ]));
    }
}
