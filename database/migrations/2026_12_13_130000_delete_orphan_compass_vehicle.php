<?php

use App\Models\Vehicle;
use App\Models\VehicleConsignment;
use App\Models\VehiclePdfExport;
use App\Services\Vehicle\VehicleCoverService;
use App\Support\AppStorage;
use App\Support\VehiclePlateSearch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Apaga da produção o Jeep Compass 2018 de placa KZM7J89, um cadastro órfão com RENAVAM errado que
 * impede o dono (Dair) de cadastrar o carro de novo com o CRLV-e: o chassi e o RENAVAM corretos
 * esbarram nas travas de unicidade e na checagem de "veículo já existe". Sem o registro velho, ele
 * cadastra do zero.
 *
 * O veículo é achado só pela placa (não consultamos a produção, então não há id), normalizada como o
 * app faz (VehiclePlateSearch::normalize) e comparada com a placa atual em `vehicles.license_plate`
 * sem pontuação nem caixa. Nenhuma linha: não faz nada. Mais de uma, ou outro veículo que já teve essa
 * placa no histórico (`vehicle_plates`): aborta sem adivinhar.
 *
 * Trava que aborta tudo, antes de apagar qualquer coisa, se o veículo tiver história de verdade:
 * dono atual (`user_vehicles.is_current_owner`), manutenções, vistorias, consignações (ativas ou
 * encerradas), concessões de acesso (procuração) e mensagens de oficina enviadas a clientes. Isso
 * garante também que a migration não leva a OS de ninguém: as manutenções de teste dele saem na
 * migration anterior (remove_demo_and_test_workshops, de 2026_12_13_120000), que roda antes desta pela
 * ordem do timestamp; se aquela não tiver sido implantada, a trava de manutenções aborta aqui.
 *
 * Apaga como o app (Api\VehicleController::destroy chama $vehicle->delete() quando não há OS): as FKs
 * levam em cascata os vínculos antigos (`user_vehicles` com is_current_owner falso), o histórico de
 * placas, as leituras de odômetro e as exportações de PDF, mas apagamos tudo isso à mão antes, e
 * também as notificações de banco que guardam o `vehicle_id` no payload, que a FK não alcança. O
 * banco muda numa transação só; os arquivos (capas paisagem, retrato e miniatura, e os PDFs
 * exportados) saem depois do commit, e falha ali vira aviso no log e arquivo órfão, nunca linha sem
 * arquivo.
 */
return new class extends Migration
{
    private const PLATE = 'KZM7J89';

    public function up(): void
    {
        $plate = VehiclePlateSearch::normalize(self::PLATE);

        $vehicles = Vehicle::query()
            ->whereRaw("upper(replace(replace(license_plate, '-', ''), ' ', '')) = ?", [$plate])
            ->get();

        if ($vehicles->count() > 1) {
            throw new RuntimeException("Mais de um veículo com a placa {$plate} ({$vehicles->pluck('id')->implode(', ')}); nada foi apagado.");
        }

        $vehicle = $vehicles->first();

        if ($vehicle === null) {
            return;
        }

        $this->assertNoOtherVehicleHadPlate($plate, $vehicle);
        $this->assertNoHistory($vehicle);

        $coverPaths = array_values(array_filter([
            $vehicle->cover_photo_path,
            $vehicle->cover_photo_portrait_path,
            $vehicle->cover_photo_thumb_path,
        ], fn ($path): bool => is_string($path) && $path !== ''));

        $exportPaths = VehiclePdfExport::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereNotNull('file_path')
            ->pluck('file_path')
            ->filter(fn ($path): bool => is_string($path) && $path !== '')
            ->all();

        DB::transaction(function () use ($vehicle): void {
            $this->deleteNotifications($vehicle->id);

            foreach (['user_vehicles', 'vehicle_plates', 'vehicle_odometer_readings', 'vehicle_pdf_exports'] as $table) {
                DB::table($table)->where('vehicle_id', $vehicle->id)->delete();
            }

            $vehicle->delete();
        });

        $this->deleteStoredFiles($coverPaths, $exportPaths);
    }

    /**
     * Dado removido não volta: o rollback não recria o veículo.
     */
    public function down(): void
    {
        //
    }

    private function assertNoOtherVehicleHadPlate(string $plate, Vehicle $vehicle): void
    {
        $others = DB::table('vehicle_plates')
            ->where('plate', $plate)
            ->where('vehicle_id', '!=', $vehicle->id)
            ->pluck('vehicle_id');

        if ($others->isNotEmpty()) {
            throw new RuntimeException("Outro veículo já teve a placa {$plate} no histórico ({$others->unique()->implode(', ')}); nada foi apagado. Decida à mão.");
        }
    }

    private function assertNoHistory(Vehicle $vehicle): void
    {
        $found = array_filter([
            'dono atual (user_vehicles)' => DB::table('user_vehicles')
                ->where('vehicle_id', $vehicle->id)
                ->whereRaw('is_current_owner = true')
                ->count(),
            'manutenções' => DB::table('maintenances')->where('vehicle_id', $vehicle->id)->count(),
            'vistorias (vehicle_inspections)' => DB::table('vehicle_inspections')->where('vehicle_id', $vehicle->id)->count(),
            'consignações ativas' => DB::table('vehicle_consignments')
                ->where('vehicle_id', $vehicle->id)
                ->where('status', VehicleConsignment::STATUS_ACTIVE)
                ->count(),
            'consignações encerradas' => DB::table('vehicle_consignments')
                ->where('vehicle_id', $vehicle->id)
                ->where('status', '!=', VehicleConsignment::STATUS_ACTIVE)
                ->count(),
            'concessões de acesso (vehicle_access_grants)' => DB::table('vehicle_access_grants')->where('vehicle_id', $vehicle->id)->count(),
            'mensagens de oficina (workshop_message_dispatches)' => DB::table('workshop_message_dispatches')->where('vehicle_id', $vehicle->id)->count(),
        ]);

        if ($found !== []) {
            $detail = collect($found)->map(fn (int $count, string $label): string => "{$label}: {$count}")->implode(', ');

            throw new RuntimeException("O veículo {$vehicle->id} ({$vehicle->license_plate}) tem história ({$detail}); nada foi apagado. Decida à mão.");
        }
    }

    /**
     * O `data` é texto, não JSON, no Postgres: o LIKE só reduz o universo e o payload é conferido aqui,
     * para o id 12 não levar a notificação do 123.
     */
    private function deleteNotifications(int $vehicleId): void
    {
        $matching = DB::table('notifications')
            ->where('data', 'like', '%"vehicle_id"%')
            ->where('data', 'like', "%{$vehicleId}%")
            ->get(['id', 'data'])
            ->filter(function (object $notification) use ($vehicleId): bool {
                $payload = json_decode((string) $notification->data, true);

                return is_array($payload) && isset($payload['vehicle_id']) && (int) $payload['vehicle_id'] === $vehicleId;
            })
            ->pluck('id')
            ->all();

        if ($matching !== []) {
            DB::table('notifications')->whereIn('id', $matching)->delete();
        }
    }

    /**
     * @param  list<string>  $coverPaths
     * @param  list<string>  $exportPaths
     */
    private function deleteStoredFiles(array $coverPaths, array $exportPaths): void
    {
        try {
            $covers = app(VehicleCoverService::class);

            foreach ($coverPaths as $path) {
                $covers->deleteStored($path);
            }

            foreach ($exportPaths as $path) {
                $disk = AppStorage::diskForPath($path);

                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Veículo removido, mas a limpeza de arquivos falhou.', ['error' => $e->getMessage()]);
        }
    }
};
