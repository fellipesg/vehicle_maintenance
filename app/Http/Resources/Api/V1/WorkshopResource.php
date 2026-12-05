<?php

namespace App\Http\Resources\Api\V1;

use App\Support\Workshop\WorkshopStatusVisibility;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Workshop */
class WorkshopResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            // Situação da análise do cadastro ('pending' | 'approved' | 'rejected', o mesmo
            // vocabulário de App\Enums\WorkshopStatus e do admin). A chave só existe para a conta
            // dona da oficina e para o admin: este resource é também o diretório público
            // (GET /api/v1/workshops, sem autenticação) e o autor/selador aninhado de uma OS, que
            // o proprietário do veículo lê. A régua é a de
            // App\Support\Workshop\WorkshopStatusVisibility.
            'status' => $this->when(
                WorkshopStatusVisibility::showsWorkshopTo(
                    WorkshopStatusVisibility::viewerOf($request),
                    $this->resource,
                ),
                fn (): ?string => $this->status?->value,
            ),
            'phone' => $this->phone,
            'whatsapp' => $this->whatsapp,
            'email' => $this->email,
            'facebook' => $this->facebook,
            'instagram' => $this->instagram,
            'cep' => $this->cep,
            'formatted_cep' => $this->formatted_cep,
            'street' => $this->street,
            'number' => $this->number,
            'complement' => $this->complement,
            'neighborhood' => $this->neighborhood,
            'city' => $this->city,
            'state' => $this->state,
            'full_address' => $this->full_address,
            'logo_url' => $this->logoUrl(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
