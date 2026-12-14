<?php

namespace App\Support\Workshop;

use App\Models\User;
use App\Models\Workshop;
use Illuminate\Http\Request;

/**
 * Quem pode ler a situação da análise de uma oficina (`workshops.status`,
 * App\Enums\WorkshopStatus) nas respostas da API: a conta dona da oficina e o admin. Mais ninguém.
 *
 * O campo existe para o app esconder as ações de escrita da oficina em análise **antes** de a
 * pessoa preencher a OS — hoje ela só descobre a espera no 403 do
 * App\Http\Middleware\EnsureWorkshopApproved, depois do formulário inteiro. Mas é a resposta da
 * equipe sobre o cadastro daquela empresa, não dado de diretório: `GET /api/v1/workshops` e
 * `/workshops/{id}` são abertos (ficam fora do `auth:sanctum`, ver routes/api.php) e o
 * WorkshopResource ainda viaja aninhado como autor e como selador de uma OS
 * (MaintenanceResource), onde quem lê é o proprietário do veículo. Por isso a régua mora num lugar
 * só e os dois resources perguntam a ela, em vez de cada um repetir a condição.
 */
final class WorkshopStatusVisibility
{
    /**
     * Quem está vendo: o token do app ou a sessão da web. O diretório de oficinas não passa pelo
     * `auth:sanctum`, então lá o token é lido direto no guard, como em
     * App\Support\Vehicle\VehicleIdentifierVisibility::viewerOf.
     */
    public static function viewerOf(Request $request): ?User
    {
        $viewer = $request->user() ?? $request->user('sanctum');

        return $viewer instanceof User ? $viewer : null;
    }

    /**
     * A conta de oficina olhando para si mesma, ou o admin.
     */
    public static function showsAccountTo(?User $viewer, User $account): bool
    {
        if ($viewer === null) {
            return false;
        }

        return (bool) $viewer->is_admin || $viewer->is($account);
    }

    /**
     * A mesma régua a partir da linha de `workshops`: a conta dona dela (`workshops.user_id`) ou o
     * admin. A comparação é por `user_id`, e não por `tenant_id` como na WorkshopPolicy, porque
     * dois nulos ficariam iguais — oficina sem tenant apareceria para qualquer conta sem tenant.
     */
    public static function showsWorkshopTo(?User $viewer, Workshop $workshop): bool
    {
        if ($viewer === null) {
            return false;
        }

        if ((bool) $viewer->is_admin) {
            return true;
        }

        return $workshop->user_id !== null && (int) $workshop->user_id === (int) $viewer->id;
    }
}
