<?php

use App\Models\Maintenance;
use App\Models\MaintenancePhoto;
use App\Models\Vehicle;
use App\Models\Workshop;
use App\Notifications\ConsignmentMaintenanceRegisteredNotification;
use App\Notifications\MaintenanceDisputedNotification;
use App\Notifications\VehicleInspectionDisputedNotification;
use App\Notifications\VehicleInspectionIssuedNotification;
use App\Notifications\WorkshopFollowUpNotification;
use App\Notifications\WorkshopRecordRegisteredNotification;
use App\Notifications\WorkshopReviewDecidedNotification;
use App\Notifications\WorkshopReviewRequestedNotification;
use App\Services\Vehicle\VehicleMileageService;
use App\Services\Workshop\WorkshopLogoService;
use App\Support\AppStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Remove da produção oficinas de teste e de demonstração e tudo que elas registraram, achadas só por
 * chave de negócio (não consultamos a produção, então não há ids):
 *
 *  - "Oficina Teste", do e-mail de teste da equipe;
 *  - "Mercedes-Benz DIVESA Londrina", "Oficina Exemplo RevisaLog" e "Premium Motors Centro", cadastros
 *    de demonstração de Londrina/PR com o endereço provisório que o TenantService grava (Rua
 *    Demonstração, 100, Centro) e sem CNPJ. Esse endereço sozinho não identifica a demo (todo
 *    cadastro de oficina pela API nasce com ele), por isso o nome entra no critério.
 *
 * Também sai a OS selada de teste de código RVL-RDSL-W7. Cada nome: nenhuma linha, pula; mais de uma,
 * aborta sem adivinhar.
 *
 * Saem as OS ligadas às oficinas (workshop_id, verified_workshop_id ou rejected_workshop_id) como na
 * exclusão pelo app (Web\User\MaintenanceController::destroy): filhos em cascata de FK, arquivos de
 * fotos e notas, notificações de banco que guardam o id da OS, e o km corrente de cada veículo
 * afetado é recalculado. Saem também os laudos de vistoria (com o PDF), as leituras de odômetro e os
 * convites delas, e o que só existe para a oficina (perfil, logotipo, modelos de mensagem e de
 * garantia, itens, serviços, escolha de recursos do Pennant).
 *
 * Nenhuma conta de usuário e nenhum veículo é apagado ou alterado (fora o km corrente). A conta de
 * oficina sem linha em `workshops` é tratada pelo app (EnsureWorkshopApproved deixa passar e as telas
 * pedem "Cadastre sua oficina"); trocar o tipo poderia colidir com o unique (identity_id, user_type).
 *
 * Trava que aborta tudo, antes de apagar qualquer coisa: envios (workshop_message_dispatches) e
 * descadastros (workshop_message_opt_outs) ligados às oficinas, porque são mensagens e consentimento de
 * clientes. O banco muda numa transação só; os arquivos saem depois do commit, e falha ali vira aviso
 * no log e arquivo órfão, nunca linha sem arquivo.
 */
return new class extends Migration
{
    private const MAINTENANCE_VERIFICATION_CODE = 'RVL-RDSL-W7';

    private const TEST_WORKSHOP_NAME = 'oficina teste';

    private const TEST_WORKSHOP_EMAIL = 'rilliansf@gmail.com';

    /**
     * @var list<string>
     */
    private const DEMO_WORKSHOP_NAMES = [
        'mercedes-benz divesa londrina',
        'oficina exemplo revisalog',
        'premium motors centro',
    ];

    /**
     * Notificações de banco que guardam o id da OS no payload, e a chave onde ele fica.
     *
     * @var array<class-string, string>
     */
    private const MAINTENANCE_NOTIFICATION_KEYS = [
        ConsignmentMaintenanceRegisteredNotification::class => 'maintenance_id',
        MaintenanceDisputedNotification::class => 'maintenance_id',
        WorkshopRecordRegisteredNotification::class => 'maintenance_id',
        WorkshopReviewDecidedNotification::class => 'maintenance_id',
        WorkshopReviewRequestedNotification::class => 'maintenance_id',
        WorkshopFollowUpNotification::class => 'source_maintenance_id',
    ];

    /**
     * @var array<class-string, string>
     */
    private const INSPECTION_NOTIFICATION_KEYS = [
        VehicleInspectionIssuedNotification::class => 'inspection_id',
        VehicleInspectionDisputedNotification::class => 'inspection_id',
    ];

    public function up(): void
    {
        $workshops = $this->findWorkshops();
        $workshopIds = $workshops->pluck('id')->all();

        $this->assertNoCustomerMessages($workshopIds);

        $maintenanceIds = $this->maintenanceIds($workshopIds);
        $inspectionIds = $workshopIds === []
            ? []
            : DB::table('vehicle_inspections')->whereIn('workshop_id', $workshopIds)->pluck('id')->all();

        if ($workshopIds === [] && $maintenanceIds === []) {
            return;
        }

        $maintenances = Maintenance::query()->whereIn('id', $maintenanceIds)->with(['photos', 'invoices'])->get();
        $inspections = DB::table('vehicle_inspections')->whereIn('id', $inspectionIds)->get(['id', 'vehicle_id', 'report_path']);

        $vehicleIds = $maintenances->pluck('vehicle_id')
            ->merge($inspections->pluck('vehicle_id'))
            ->unique()
            ->values()
            ->all();

        $photos = $maintenances->flatMap->photos->all();
        $filePaths = $maintenances->flatMap->invoices->pluck('file_path')
            ->merge($inspections->pluck('report_path'))
            ->filter()
            ->all();
        $logoPaths = $workshops->pluck('logo_path')->filter()->all();

        DB::transaction(function () use ($maintenanceIds, $inspectionIds, $workshops, $workshopIds, $vehicleIds): void {
            $this->deleteNotifications(self::MAINTENANCE_NOTIFICATION_KEYS, $maintenanceIds);
            $this->deleteNotifications(self::INSPECTION_NOTIFICATION_KEYS, $inspectionIds);

            // Uma a uma: o delete do model dispara os ganchos, e as FKs levam os filhos em cascata.
            Maintenance::query()->whereIn('id', $maintenanceIds)->get()->each->delete();

            if ($inspectionIds !== []) {
                DB::table('vehicle_inspections')->whereIn('id', $inspectionIds)->delete();
            }

            if ($workshopIds !== []) {
                DB::table('vehicle_odometer_readings')->whereIn('workshop_id', $workshopIds)->delete();
                DB::table('maintenance_invites')->whereIn('workshop_id', $workshopIds)->delete();

                foreach ($workshops as $workshop) {
                    DB::table('features')->where('scope', Workshop::class.'|'.$workshop->id)->delete();
                    $workshop->delete();
                }
            }

            $mileage = app(VehicleMileageService::class);

            Vehicle::query()->whereIn('id', $vehicleIds)->get()->each(
                fn (Vehicle $vehicle) => $mileage->refreshCurrentKilometers($vehicle),
            );
        });

        $this->deleteStoredFiles($photos, $filePaths, $logoPaths);
    }

    /**
     * Dado removido não volta: o rollback não recria oficina, OS nem laudo.
     */
    public function down(): void
    {
        //
    }

    /**
     * @return \Illuminate\Support\Collection<int, Workshop>
     */
    private function findWorkshops(): \Illuminate\Support\Collection
    {
        $found = collect();

        $test = Workshop::query()
            ->whereRaw('lower(trim(name)) = ?', [self::TEST_WORKSHOP_NAME])
            ->whereRaw('lower(trim(email)) = ?', [self::TEST_WORKSHOP_EMAIL])
            ->get();
        $found = $found->merge($this->atMostOne($test, self::TEST_WORKSHOP_NAME));

        foreach (self::DEMO_WORKSHOP_NAMES as $name) {
            $demo = Workshop::query()
                ->whereRaw('lower(trim(name)) = ?', [$name])
                ->whereRaw('lower(trim(city)) = ?', ['londrina'])
                ->whereRaw('lower(trim(state)) = ?', ['pr'])
                ->whereRaw('lower(trim(street)) = ?', [mb_strtolower('Rua Demonstração')])
                ->whereRaw('trim(number) = ?', ['100'])
                ->where(fn ($query) => $query->whereNull('cnpj')->orWhereRaw("trim(cnpj) = ''"))
                ->get();

            $found = $found->merge($this->atMostOne($demo, $name));
        }

        return $found->values();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Workshop>  $matches
     * @return \Illuminate\Support\Collection<int, Workshop>
     */
    private function atMostOne(\Illuminate\Support\Collection $matches, string $name): \Illuminate\Support\Collection
    {
        if ($matches->count() > 1) {
            throw new RuntimeException("Mais de uma oficina casa com \"{$name}\" ({$matches->pluck('id')->implode(', ')}); nada foi apagado.");
        }

        return $matches;
    }

    /**
     * @param  list<int>  $workshopIds
     */
    private function assertNoCustomerMessages(array $workshopIds): void
    {
        if ($workshopIds === []) {
            return;
        }

        $found = array_filter([
            'workshop_message_dispatches' => DB::table('workshop_message_dispatches')->whereIn('workshop_id', $workshopIds)->count(),
            'workshop_message_opt_outs' => DB::table('workshop_message_opt_outs')->whereIn('workshop_id', $workshopIds)->count(),
        ]);

        if ($found !== []) {
            $detail = collect($found)->map(fn (int $count, string $table): string => "{$table}: {$count}")->implode(', ');

            throw new RuntimeException("As oficinas a apagar têm mensagens ou consentimento de clientes ({$detail}); nada foi apagado. Decida à mão.");
        }
    }

    /**
     * @param  list<int>  $workshopIds
     * @return list<int>
     */
    private function maintenanceIds(array $workshopIds): array
    {
        $byCode = Maintenance::query()->where('verification_code', self::MAINTENANCE_VERIFICATION_CODE)->pluck('id');

        if ($byCode->count() > 1) {
            throw new RuntimeException('Mais de uma OS com o código '.self::MAINTENANCE_VERIFICATION_CODE.'; nada foi apagado.');
        }

        $byWorkshop = $workshopIds === [] ? collect() : Maintenance::query()
            ->where(fn ($query) => $query
                ->whereIn('workshop_id', $workshopIds)
                ->orWhereIn('verified_workshop_id', $workshopIds)
                ->orWhereIn('rejected_workshop_id', $workshopIds))
            ->pluck('id');

        return $byCode->merge($byWorkshop)->unique()->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * O `data` é texto, não JSON, no Postgres: filtra o tipo no banco e confere o payload aqui.
     *
     * @param  array<class-string, string>  $keysByType
     * @param  list<int>  $ids
     */
    private function deleteNotifications(array $keysByType, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $matching = DB::table('notifications')
            ->whereIn('type', array_keys($keysByType))
            ->get(['id', 'type', 'data'])
            ->filter(function (object $notification) use ($keysByType, $ids): bool {
                $payload = json_decode((string) $notification->data, true);
                $key = $keysByType[$notification->type];

                return is_array($payload) && isset($payload[$key]) && in_array((int) $payload[$key], $ids, true);
            })
            ->pluck('id')
            ->all();

        if ($matching !== []) {
            DB::table('notifications')->whereIn('id', $matching)->delete();
        }
    }

    /**
     * @param  list<MaintenancePhoto>  $photos
     * @param  list<string>  $filePaths
     * @param  list<string>  $logoPaths
     */
    private function deleteStoredFiles(array $photos, array $filePaths, array $logoPaths): void
    {
        try {
            foreach ($photos as $photo) {
                $photo->deleteStoredFiles();
            }

            foreach ($filePaths as $path) {
                $disk = AppStorage::diskForPath($path);

                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }

            foreach ($logoPaths as $logoPath) {
                app(WorkshopLogoService::class)->deleteStored($logoPath);
            }
        } catch (Throwable $e) {
            Log::warning('Registros removidos, mas a limpeza de arquivos falhou.', ['error' => $e->getMessage()]);
        }
    }
};
