<?php

namespace App\Services\Vehicle;

use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * Quando a posse de um veículo acaba para uma conta (ela o removeu, outra conta o assumiu pelo
 * CRLV-e, a equipe encerrou o vínculo), os avisos do sino que citam esse veículo perdem o destino:
 * a ficha dá 403 e o texto fala de um carro que não é mais dela. Aqui eles saem do banco.
 *
 * Só as notificações do canal `database` têm linha para apagar; o e-mail de aviso da perda
 * (VehicleClaimedByAnotherAccountNotification, VehicleOwnershipEndedByTeamNotification) não é
 * gravado. Mesmo assim, quem chama apaga **antes** de enviar o aviso da perda, para que ele nunca
 * seja alvo desta limpeza se um dia ganhar o canal `database`.
 */
class VehicleNotificationPurger
{
    /**
     * Apaga as notificações de banco destas contas que citam o veículo (`data.vehicle_id`).
     * Devolve quantas linhas saíram. As de outras contas e as de outros veículos não são tocadas.
     *
     * @param  iterable<int, User|int>  $users
     */
    public function forget(Vehicle $vehicle, iterable $users): int
    {
        $userIds = Collection::make($users)
            ->map(fn (User|int $user): int => $user instanceof User ? $user->id : $user)
            ->unique()
            ->values();

        if ($userIds->isEmpty()) {
            return 0;
        }

        $query = DatabaseNotification::query()
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $userIds->all());

        // `data` é coluna text: no Postgres precisa do cast para jsonb (mesmo caminho de
        // VehicleMaintenanceReminderDispatcher::alreadyNotified). Comparar como texto cobre o id
        // gravado como número ou como string.
        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $query->whereRaw("(data::jsonb->>'vehicle_id') = ?", [(string) $vehicle->id]);
        } else {
            $query->whereRaw("CAST(json_extract(data, '$.vehicle_id') AS TEXT) = ?", [(string) $vehicle->id]);
        }

        return $query->delete();
    }
}
