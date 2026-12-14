<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class UserVehicle extends Pivot
{
    protected $table = 'user_vehicles';

    public $incrementing = true;

    /**
     * Colunas do fim de uma posse, zeradas quando a mesma conta volta a ser dona e o vínculo antigo é
     * reaproveitado: sem isso, um dono atual continuaria marcado como vendido ou como encerrado pela
     * equipe (VehicleOwnershipEndingService). O encerramento fica registrado no log.
     *
     * @var array{sale_date: null, ownership_ended_by_user_id: null, ownership_ended_reason: null}
     */
    public const REOPENED_OWNERSHIP = [
        'sale_date' => null,
        'ownership_ended_by_user_id' => null,
        'ownership_ended_reason' => null,
    ];

    protected $fillable = [
        'user_id',
        'vehicle_id',
        'purchase_date',
        'sale_date',
        'is_current_owner',
        'ownership_ended_by_user_id',
        'ownership_ended_reason',
        'tenant_id',
        'ownership_verified_at',
        'crlv_exercise_year',
        'owner_document',
        'ownership_type',
        'terms_accepted_at',
        'terms_version',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date',
            'sale_date' => 'date',
            'is_current_owner' => 'boolean',
            'ownership_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'owner_document' => 'encrypted',
            'crlv_exercise_year' => 'integer',
        ];
    }
}
