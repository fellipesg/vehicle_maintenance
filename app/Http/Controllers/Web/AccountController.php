<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Concerns\EndsDeletedAccountSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Account\DeleteAccountRequest;
use App\Http\Requests\Web\Account\UpdateAccountPasswordRequest;
use App\Http\Requests\Web\Account\UpdateAccountPreferencesRequest;
use App\Http\Requests\Web\Account\UpdateAccountRequest;
use App\Models\User;
use App\Notifications\AccountEmailChangedNotification;
use App\Services\User\DeleteUserAccount;
use App\Support\PortalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * "Minha conta" (/conta), comum aos 4 portais: dados pessoais, troca de senha e exclusão da conta.
 *
 * A exclusão anonimiza a conta (App\Services\User\DeleteUserAccount, regra .ai/rules/user.md): os
 * veículos e todas as manutenções do chassi continuam, só os dados pessoais e os vínculos saem.
 */
class AccountController extends Controller
{
    use EndsDeletedAccountSession;

    public function edit(Request $request): View
    {
        $user = $request->user();

        return view('account.edit', [
            'user' => $user,
            'hasPassword' => $user->hasChosenPassword(),
            'accountLabel' => PortalAccess::accountLabel($user),
            'homeUrl' => PortalAccess::homeUrl($user),
            'businessProfile' => $this->businessProfile($user),
        ]);
    }

    /**
     * Para conta de empresa, o aviso que leva ao cadastro dela. "Minha conta" é a mesma tela nos
     * quatro portais e guarda só o acesso; CNPJ, endereço e o contato que o cliente vê ficam na
     * área da loja ou da oficina, e é lá que se procura primeiro.
     *
     * @return array{title: string, description: string, action: string, url: string}|null
     */
    private function businessProfile(User $user): ?array
    {
        if ($user->isGarage() && Route::has('garage.profile.show')) {
            return [
                'title' => 'Dados da loja ficam em "Minha loja"',
                'description' => 'CNPJ, endereço e o contato que o proprietário de um veículo em consignação vê são da loja, não da sua conta. Eles começam iguais aos daqui e podem ser trocados lá.',
                'action' => 'Abrir Minha loja',
                'url' => route('garage.profile.show'),
            ];
        }

        if ($user->isWorkshop() && Route::has('workshop.profile.show')) {
            return [
                'title' => 'Dados da oficina ficam em "Minha oficina"',
                'description' => 'Nome, endereço e contato que aparecem no Selo da oficina e no diretório são da oficina, não da sua conta.',
                'action' => 'Abrir Minha oficina',
                'url' => route('workshop.profile.show'),
            ];
        }

        return null;
    }

    public function update(UpdateAccountRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $previousEmail = (string) $user->email;

        $user->fill([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
        ]);

        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        // O e-mail é da identidade; `users.email` é a cópia desnormalizada que o provider do guard
        // e as buscas por endereço leem. Trocar numa ponta só é como uma conta irmã deixa de
        // entrar — por isso a troca passa por Identity::changeEmailTo, que grava nas duas.
        if ($emailChanged) {
            $user->loadMissing('identity')->identity->changeEmailTo((string) $user->email);
        }

        // A troca pediu a senha atual (UpdateAccountRequest); o endereço antigo ainda é avisado.
        if ($emailChanged) {
            Notification::route('mail', $previousEmail)
                ->notify(new AccountEmailChangedNotification((string) $user->name, (string) $user->email));
        }

        return redirect()->route('account.edit')->with('success', 'Dados da conta atualizados.');
    }

    public function updatePreferences(UpdateAccountPreferencesRequest $request): RedirectResponse
    {
        $request->user()->update(['export_include_photos' => $request->boolean('export_include_photos')]);

        return redirect()->route('account.edit')->with('success', 'Preferência do PDF atualizada.');
    }

    public function updatePassword(UpdateAccountPasswordRequest $request): RedirectResponse
    {
        // A senha nova derruba a sessão dos outros aparelhos (App\Http\Middleware\AuthenticateWebSession)
        // e o novo remember_token desliga o "Lembrar de mim" deles; esta sessão continua. A senha é
        // da identidade, então a troca vale para as contas irmãs — todos os papéis deste e-mail.
        $request->user()->loadMissing('identity')->identity
            ->changePasswordTo((string) $request->validated('password'));

        $request->session()->regenerate();

        return redirect()->route('account.edit')->with('success', 'Senha alterada. Use a senha nova na próxima vez que entrar.');
    }

    /**
     * Manda o link de criar senha para o e-mail da própria conta. Quem nasceu pelo Google ou pela
     * Apple não tem senha atual para informar, e aceitar uma nova sem conferir nada faria de uma
     * sessão aberta o bastante para tomar a conta: a prova é abrir o e-mail.
     */
    public function sendPasswordLink(Request $request): RedirectResponse
    {
        $status = Password::sendResetLink(['email' => (string) $request->user()->email]);

        return redirect()->route('account.edit')->with(
            $status === Password::RESET_LINK_SENT ? 'success' : 'warning',
            match ($status) {
                Password::RESET_LINK_SENT => 'Enviamos o link para '.$request->user()->email.'. Se não chegar em alguns minutos, confira o spam.',
                Password::RESET_THROTTLED => 'Acabamos de enviar um link. Aguarde 1 minuto antes de pedir outro.',
                default => 'Não foi possível enviar o link agora. Tente de novo em alguns minutos.',
            },
        );
    }

    public function destroy(DeleteAccountRequest $request, DeleteUserAccount $deleteUserAccount): RedirectResponse
    {
        $user = $request->user();

        $deleteUserAccount->handle($user);
        $this->endWebSessionOf($request, $user);

        return redirect()->route('home')
            ->with('success', 'Sua conta foi excluída. O histórico de manutenções continua ligado ao chassi de cada veículo.');
    }
}
