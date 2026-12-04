<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\Chassis;
use App\Rules\UniqueRenavam;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreVehicleRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', \App\Models\Vehicle::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('chassis') && is_string($this->chassis)) {
            $this->merge([
                'chassis' => \App\Models\Vehicle::normalizeChassis($this->chassis),
            ]);
        }
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $year = (int) $this->input('year', date('Y'));
        $chassisUnique = Rule::unique('vehicles', 'chassis');

        if ($this->unclaimedWorkshopVehicle() !== null) {
            $chassisUnique->ignore($this->unclaimedWorkshopVehicle()->id);
        }

        return [
            'license_plate' => 'required|string|max:10|unique:vehicles,license_plate',
            'renavam' => ['required', 'string', 'max:20', new UniqueRenavam],
            'brand' => 'required|string|max:100',
            'model' => 'required|string|max:100',
            'year' => 'required|integer|min:1900|max:'.(date('Y') + 1),
            'color' => 'nullable|string|max:50',
            'chassis' => ['required', 'string', 'max:50', $chassisUnique, new Chassis($year)],
            'motorization' => 'nullable|string|max:100',
            'engine' => 'nullable|string|max:50',
            'current_kilometers' => 'required|integer|min:0|max:9999999',
            'terms_accepted' => 'required|accepted',
            'purchase_date' => 'nullable|date',
            'crlv_verification_token' => 'nullable|string|max:64',
        ];
    }

    /**
     * Veículo que uma oficina criou só pelo chassi (sem dono, placa nem RENAVAM): o chassi igual
     * não é duplicidade, é a chegada do proprietário (VehicleOwnershipService::claimUnclaimedWorkshopVehicle).
     */
    public function unclaimedWorkshopVehicle(): ?\App\Models\Vehicle
    {
        $chassis = $this->input('chassis');

        if (! is_string($chassis) || $chassis === '') {
            return null;
        }

        $vehicle = \App\Models\Vehicle::findByChassis($chassis);

        return $vehicle !== null && $vehicle->isUnclaimedWorkshopVehicle() ? $vehicle : null;
    }

    /**
     * Placa ou chassi de um veículo que já está na RevisaLog: o caminho de quem o comprou é o CRLV-e
     * (VehicleOwnershipService::claimExisting), que funciona tenha o veículo outro dono ou não. Placa e
     * RENAVAM em "Vincular veículo" só servem quando ninguém é dono atual, e respondem 403 nos outros casos.
     */
    public const ALREADY_REGISTERED_HINT = 'Se o veículo é seu, envie o CRLV-e no seu nome: ele traz o veículo para a sua conta com o histórico.';

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'license_plate.unique' => 'Esta placa já está cadastrada. '.self::ALREADY_REGISTERED_HINT,
            'chassis.unique' => 'Já existe um veículo com este chassi. '.self::ALREADY_REGISTERED_HINT,
        ];
    }
}
