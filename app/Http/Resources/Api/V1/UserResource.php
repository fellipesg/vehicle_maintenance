<?php

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use App\Models\Vehicle;
use App\Support\Maintenance\MaintenancePhotoAccess;
use App\Support\Vehicle\VehicleIdentifierVisibility;
use App\Support\Workshop\WorkshopStatusVisibility;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin \App\Models\User */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'user_type' => $this->user_type,
            // `loadMissing`, e não `$this->workshop`: o Model::preventLazyLoading está ligado fora
            // de produção e a conta chega aqui direto do login, sem a oficina carregada — ali uma
            // violação viraria 500 no lugar da resposta. O campo continua no contrato (não é
            // `whenLoaded`): a oficina é carregada, não omitida.
            'workshop_id' => $this->when(
                $this->isWorkshop(),
                fn () => $this->resource->loadMissing('workshop')->getRelation('workshop')?->id,
            ),
            // Situação da análise do cadastro da oficina ('pending' | 'approved' | 'rejected', o
            // mesmo vocabulário de App\Enums\WorkshopStatus e do admin), para o app esconder as
            // ações de escrita antes do formulário em vez de esperar o 403 do
            // EnsureWorkshopApproved. null = conta de oficina que ainda não cadastrou a oficina,
            // caso em que o portão também deixa passar (não há o que conferir). Só a própria conta
            // e o admin leem: ver App\Support\Workshop\WorkshopStatusVisibility.
            'workshop_status' => $this->when(
                $this->isWorkshop() && $this->seesWorkshopStatus($request),
                fn (): ?string => $this->resource->loadMissing('workshop')->getRelation('workshop')?->status?->value,
            ),
            'tenant_id' => $this->tenant_id,
            'is_admin' => (bool) $this->is_admin,
            'phone' => $this->phone,
            'postal_code' => $this->postal_code,
            'street' => $this->street,
            'number' => $this->number,
            'complement' => $this->complement,
            'city' => $this->city,
            'state' => $this->state,
            'country' => $this->country,
            'avatar' => $this->avatar,
            'avatar_url' => $this->avatar_url,
            'subscription_active' => (bool) $this->subscription_active,
            // null = o proprietário ainda não respondeu se o PDF do histórico leva fotos das OS.
            'export_include_photos' => $this->export_include_photos,
            // Funcionalidades ligadas pelo admin nesta conta (Pennant). O app esconde a interface
            // quando false; a API também nega. Só na própria conta (/me, login, cadastro), nunca no
            // autor de uma OS aninhada. Quando entrar outra funcionalidade, ela ganha a chave aqui.
            'features' => $this->when($this->isOwnAccount($request), fn (): array => [
                'maintenance_photos' => MaintenancePhotoAccess::allows($this->resource),
            ]),
            // false = nasceu pelo Google ou pela Apple e ainda não criou senha: o app oferece "Criar
            // senha" (POST /password/forgot) no lugar de pedir a atual. Só na própria conta.
            'has_password' => $this->when($this->isOwnAccount($request), fn (): bool => $this->hasChosenPassword()),
            'has_two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'vehicles' => $this->whenLoaded('currentVehicles', fn (): Collection => $this->currentVehiclesFor($request)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A conta que o resource mostra é a de quem pediu; no login e no cadastro (requisição ainda sem
     * usuário) é a que acabou de entrar.
     */
    private function isOwnAccount(Request $request): bool
    {
        $viewer = $request->user();

        return $viewer === null || $viewer->is($this->resource);
    }

    /**
     * A situação da análise da oficina é da conta dela e do admin. `isOwnAccount` cobre o login e o
     * cadastro, onde a requisição ainda não tem usuário.
     */
    private function seesWorkshopStatus(Request $request): bool
    {
        return $this->isOwnAccount($request)
            || WorkshopStatusVisibility::showsAccountTo(WorkshopStatusVisibility::viewerOf($request), $this->resource);
    }

    /**
     * Os veículos de que a conta é dona atual. Quem os vê é o usuário da requisição ou, no login e
     * no cadastro (requisição ainda sem usuário), a própria conta que acabou de entrar: para ela
     * chassi e RENAVAM saem inteiros.
     *
     * @return Collection<int, VehicleResource>
     */
    private function currentVehiclesFor(Request $request): Collection
    {
        /** @var User $viewer */
        $viewer = VehicleIdentifierVisibility::viewerOf($request) ?? $this->resource;

        return $this->currentVehicles->map(
            fn (Vehicle $vehicle): VehicleResource => (new VehicleResource($vehicle))->viewedBy($viewer),
        );
    }
}
