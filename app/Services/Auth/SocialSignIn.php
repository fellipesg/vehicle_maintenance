<?php

namespace App\Services\Auth;

use App\Enums\Portal;
use App\Enums\RegistrationSource;
use App\Events\UserRegistered;
use App\Models\User;
use App\Services\TenantService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Entrada por Google ou Apple depois de o token ser conferido: acha ou cria a conta do portal pedido.
 *
 * É a mesma regra no app (`Api\AuthController::loginWithGoogle/loginWithApple`) e na web
 * (`Web\Auth\SocialLoginController`); cada um só decide o formato da resposta.
 *
 * - Vincula por `provider` + `provider_id` e, sem isso, pelo e-mail — a conta do portal pedido.
 * - **Não** cria papel novo: e-mail com conta que não atende o portal recebe porta errada.
 * - Cria proprietário e lojista; oficina e Painel admin nunca nascem por login social (a oficina se
 *   cadastra pelo formulário, com CNPJ e endereço).
 * - O Painel admin não entra por Google ou Apple em canal nenhum (`portal=admin`). Na web, onde o
 *   admin é a mesma linha da conta de proprietário, `$refuseAdminAccounts` também barra a conta
 *   `is_admin` em qualquer portal: o admin entra só com senha.
 */
class SocialSignIn
{
    public function __construct(private PortalAccounts $accounts) {}

    public function attempt(VerifiedSocialIdentity $identity, ?string $portal, bool $refuseAdminAccounts = false): SocialSignInResult
    {
        if ($portal === Portal::Admin->slug()) {
            return SocialSignInResult::adminRequiresPassword();
        }

        $caseInsensitive = $identity->matchEmailCaseInsensitively;

        $existing = $this->linkedAccount($identity);

        if ($existing === null && filled($identity->email)) {
            // Com contas irmãs, a do portal pedido; sem nenhuma do portal, a primeira do e-mail —
            // é ela que faz a checagem logo abaixo responder porta errada. Login social **não**
            // cria papel novo para um e-mail que já tem conta.
            $existing = $this->accounts->resolveForPortal($identity->email, $portal, $caseInsensitive)
                ?? $this->accounts->forEmail($identity->email, $caseInsensitive)->first();
        }

        if ($existing && $portal && ! $this->accounts->matchesPortal($existing, $portal)) {
            return SocialSignInResult::wrongPortal($existing->email, $caseInsensitive);
        }

        // E-mail sem conta nenhuma pedindo oficina: login social não cria esse papel. Sem área a
        // sugerir, o cliente responde a recusa pelada.
        if (! $existing && $portal === Portal::Workshop->slug()) {
            return SocialSignInResult::wrongPortal($identity->email, $caseInsensitive);
        }

        if (! $existing && ! filled($identity->email)) {
            return SocialSignInResult::missingEmail();
        }

        if ($refuseAdminAccounts && $existing?->isAdmin()) {
            return SocialSignInResult::adminRequiresPassword();
        }

        try {
            ['user' => $user, 'is_new' => $isNewUser] = $this->findOrCreate(
                $identity,
                userType: $portal === Portal::Dealer->slug() ? 'garage' : null,
            );
        } catch (UniqueConstraintViolationException) {
            return SocialSignInResult::conflict();
        }

        if ($identity->emailVerified && $user->email_verified_at === null) {
            $user->email_verified_at = now();
            $user->save();
        }

        if ($isNewUser) {
            UserRegistered::dispatch($user, RegistrationSource::Oauth);
        }

        return SocialSignInResult::signedIn($user, $isNewUser);
    }

    private function linkedAccount(VerifiedSocialIdentity $identity): ?User
    {
        return User::query()
            ->where('provider', $identity->provider)
            ->where('provider_id', $identity->subject)
            ->first();
    }

    /**
     * Acha a conta já vinculada, vincula a do e-mail ou cria uma. Público só para o fluxo antigo pelo
     * navegador (`Api\AuthController::handleProviderCallback`, desligado por padrão), que traz foto e
     * não passa pelas regras de portal.
     *
     * @return array{user: User, is_new: bool}
     */
    public function findOrCreate(VerifiedSocialIdentity $identity, ?string $userType = null, ?string $avatar = null): array
    {
        $user = $this->linkedAccount($identity);

        if ($user) {
            if ($avatar && $user->avatar !== $avatar) {
                $user->update(['avatar' => $avatar]);
            }

            return ['user' => $user, 'is_new' => false];
        }

        $email = $identity->email;

        if (filled($email)) {
            // Com identidade compartilhada o e-mail pode ter uma conta por papel: o vínculo do
            // provedor vai para a conta do papel pedido (userType), e não para a primeira linha que
            // o e-mail achar.
            $user = $this->accounts->resolveForPortal(
                $email,
                $userType === 'garage' ? Portal::Dealer->slug() : null,
            ) ?? $this->accounts->forEmail($email)->first();
        }

        if ($user) {
            // Sem foto nova, vincular não apaga a que a conta já tem.
            $user->update(array_filter([
                'provider' => $identity->provider,
                'provider_id' => $identity->subject,
                'avatar' => $avatar,
            ], fn (?string $value): bool => $value !== null));

            return ['user' => $user, 'is_new' => false];
        }

        if (! filled($email)) {
            throw new \InvalidArgumentException('OAuth provider did not return an email.');
        }

        $user = DB::transaction(function () use ($identity, $email, $userType, $avatar): User {
            $attributes = [
                'name' => filled($identity->name) ? $identity->name : 'Usuário',
                'email' => $email,
                'provider' => $identity->provider,
                'provider_id' => $identity->subject,
                'avatar' => $avatar,
                // Sem senha de propósito: App\Models\User::save grava uma aleatória, que ninguém
                // conhece, e marca a identidade. A pessoa entra pelo provedor ou cria a dela.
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
}
