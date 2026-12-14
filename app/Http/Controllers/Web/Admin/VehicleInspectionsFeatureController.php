<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Admin\UpdateVehicleInspectionsFeatureRequest;
use App\Models\User;
use App\Models\Workshop;
use App\Support\Inspection\InspectionAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/**
 * Liga a vistoria cautelar (App\Features\VehicleInspections, Pennant) em uma conta de oficina ou na
 * oficina dela. Desligada é o padrão, e até esta tela existir a liberação era por `tinker`: a
 * funcionalidade estava no ar e apagada, sem caminho de produto para acender a primeira oficina.
 *
 * Irmão de MaintenancePhotosFeatureController, com **dois** escopos e não três: loja não entra. O
 * lojista é quem lê o laudo na hora de comprar, e deixá-lo atestar o carro que ele mesmo vende é o
 * conflito de interesse que o laudo existe para resolver (App\Support\Inspection\InspectionAccess).
 *
 * Desligar não apaga laudo nenhum: os emitidos continuam no histórico, na ficha e em
 * `/laudo/{código}`. O que sai é a emissão de novos.
 */
class VehicleInspectionsFeatureController extends Controller
{
    /**
     * Mensagem da recusa quando o alvo não é conta de oficina. O escopo do usuário existe
     * (InspectionAccess::scopesOf soma a conta e a oficina dela), mas ligá-lo numa conta de
     * proprietário ou de lojista não libera nada — VehicleInspectionPolicy::create exige oficina
     * aprovada — e deixaria uma permissão latente, pronta para valer no dia em que a conta virasse
     * oficina, sem ninguém lembrar de onde veio.
     */
    public const NOT_A_WORKSHOP_MESSAGE = 'A vistoria cautelar só liga em conta de oficina: quem emite laudo é oficina aprovada, não proprietário nem lojista.';

    public function user(UpdateVehicleInspectionsFeatureRequest $request, User $user): RedirectResponse
    {
        if (! $user->isWorkshop()) {
            return back()->withErrors(['enabled' => self::NOT_A_WORKSHOP_MESSAGE]);
        }

        return $this->toggle($request, $user, 'a conta de '.$user->name);
    }

    public function workshop(UpdateVehicleInspectionsFeatureRequest $request, Workshop $workshop): RedirectResponse
    {
        return $this->toggle($request, $workshop, 'a oficina '.$workshop->name);
    }

    /**
     * Grava o valor e registra quem mudou (admin, alvo e novo valor) no log da aplicação; a tabela
     * features do Pennant guarda só o estado atual e a data.
     */
    private function toggle(UpdateVehicleInspectionsFeatureRequest $request, Model $scope, string $subject): RedirectResponse
    {
        $enabled = $request->boolean('enabled');
        $changed = InspectionAccess::isActiveFor($scope) !== $enabled;

        InspectionAccess::set($scope, $enabled);

        if ($changed) {
            Log::info('Vistoria cautelar '.($enabled ? 'ligada' : 'desligada').' por um admin.', [
                'admin_id' => $request->user()->id,
                'scope_type' => $scope->getMorphClass(),
                'scope_id' => $scope->getKey(),
                'enabled' => $enabled,
            ]);
        }

        return back()->with('success', 'Vistoria cautelar '.($enabled ? 'ligada' : 'desligada').' para '.$subject.'.');
    }
}
