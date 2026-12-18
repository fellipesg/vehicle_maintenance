<?php

namespace App\Services\Auth;

use App\Enums\Portal;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * As contas de um e-mail vistas pelo portal que a pessoa escolheu.
 *
 * Com identidade compartilhada um e-mail pode ter uma conta por papel, e `where('email')->first()`
 * devolveria uma linha qualquer. Quem escolhe é o portal: no app ele chega em `portal` (`/login`,
 * `/auth/google`, `/auth/apple`) e na web vem da URL (`/login/{portal}`). Saiu do
 * `Api\AuthController` para o login social da web decidir com as mesmas regras.
 */
class PortalAccounts
{
    /**
     * A conta deste e-mail que atende o portal pedido.
     *
     * `portal` segue **opcional** por causa das versões já instaladas do app: sem ele a ordem é fixa e
     * documentada (proprietário, lojista, oficina). Com uma conta só, o caso de quase toda a base,
     * é sempre a mesma conta de sempre. Com contas irmãs e sem `portal`, a pessoa entra no papel
     * mais antigo dessa ordem sem ter escolhido — é o preço de não quebrar cliente antigo, e o
     * motivo de o campo não poder virar obrigatório sem forçar atualização do app.
     */
    public function resolveForPortal(string $email, ?string $portal, bool $caseInsensitive = false): ?User
    {
        $accounts = $this->forEmail($email, $caseInsensitive);

        if ($portal !== null) {
            return $accounts->first(fn (User $user): bool => $this->matchesPortal($user, $portal));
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
     * As áreas que este e-mail abre, na ordem do hub — a mesma de `Identity::accessiblePortals`.
     *
     * O `portal` é a palavra que o app devolve em `POST /api/v1/login` (`App\Enums\Portal::slug`) e
     * o `label` é o nome do perfil que o web já mostra, para o app não manter um segundo glossário.
     *
     * @return list<array{portal: string, label: string}>
     */
    public function portalsForEmail(?string $email, bool $caseInsensitive = false): array
    {
        if ($email === null || $email === '') {
            return [];
        }

        $accounts = $this->forEmail($email, $caseInsensitive);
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
    public function forEmail(string $email, bool $caseInsensitive = false): EloquentCollection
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
     * O `portal` chega como a palavra que o cliente mandou. Quem decide se a conta atende é o enum
     * (`App\Enums\Portal::matches`), para a comparação não existir escrita duas vezes; palavra que
     * não é de portal nenhum vira recusa, como antes.
     */
    public function matchesPortal(User $user, string $portal): bool
    {
        return Portal::fromSlug($portal)?->matches($user) ?? false;
    }
}
