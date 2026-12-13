<?php

use App\Models\Maintenance;
use App\Models\Workshop;
use App\Notifications\ConsignmentMaintenanceRegisteredNotification;
use App\Notifications\MaintenanceDisputedNotification;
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
 * Remove da produção dois registros de teste criados à mão, sem id conhecido (não consultamos a
 * produção): a OS com selo de oficina de código RVL-RDSL-W7 e a oficina "Oficina Teste" do
 * e-mail rilliansf@gmail.com. Os dois são achados só por chave de negócio.
 *
 * A OS some do mesmo jeito que na exclusão pelo app (Web\User\MaintenanceController::destroy): fotos
 * e notas fiscais saem do armazenamento, as linhas filhas saem em cascata (itens, garantias, fotos,
 * notas, checklists, convite, eventos de supressão e leitura de odômetro), e o km corrente do
 * veículo é recalculado. As notificações de banco geradas por ela saem junto, as que guardam o id
 * da OS no payload; lembretes de km e resumos de pendências não guardam e ficam.
 *
 * A oficina some com o perfil, o logotipo e o que só existe para ela (modelos de mensagem, itens e
 * serviços do catálogo, modelos de garantia, escolha de recursos do Pennant). A conta de usuário do
 * dono NÃO é apagada nem alterada: `users.user_type` continua 'workshop', e o app já trata essa conta
 * sem linha em `workshops` (o middleware EnsureWorkshopApproved deixa passar e as telas pedem
 * "Cadastre sua oficina"). Trocar o tipo poderia colidir com a conta de proprietário da mesma
 * identidade (unique identity_id + user_type).
 *
 * Travas: nada casa, nada acontece; mais de uma linha casa, aborta sem adivinhar; a oficina com
 * qualquer histórico (OS autora, selada, citada ou recusada, laudos, leituras de odômetro, convites,
 * envios e descadastros de mensagem) aborta, porque apagar isso levaria dado de terceiros junto. A
 * checagem de tudo vem antes de qualquer exclusão, e o banco muda numa transação só. Os arquivos saem
 * depois do commit: falha ali vira aviso no log e deixa arquivo órfão, nunca linha sem arquivo.
 */
return new class extends Migration
{
    private const MAINTENANCE_VERIFICATION_CODE = 'RVL-RDSL-W7';

    private const WORKSHOP_NAME = 'oficina teste';

    private const WORKSHOP_EMAIL = 'rilliansf@gmail.com';

    /**
     * Notificações de banco que guardam o id da OS no payload, e a chave onde ele fica.
     *
     * @var array<class-string, string>
     */
    private const NOTIFICATION_MAINTENANCE_KEYS = [
        ConsignmentMaintenanceRegisteredNotification::class => 'maintenance_id',
        MaintenanceDisputedNotification::class => 'maintenance_id',
        WorkshopRecordRegisteredNotification::class => 'maintenance_id',
        WorkshopReviewDecidedNotification::class => 'maintenance_id',
        WorkshopReviewRequestedNotification::class => 'maintenance_id',
        WorkshopFollowUpNotification::class => 'source_maintenance_id',
    ];

    public function up(): void
    {
        $maintenance = $this->findTestMaintenance();
        $workshop = $this->findTestWorkshop();

        if ($workshop !== null) {
            $this->assertWorkshopHasNoHistory($workshop, $maintenance);
        }

        if ($maintenance === null && $workshop === null) {
            return;
        }

        $maintenance?->load(['photos', 'invoices', 'vehicle']);

        $photos = $maintenance?->photos ?? collect();
        $invoicePaths = $maintenance?->invoices->pluck('file_path')->filter()->all() ?? [];
        $logoPath = $workshop?->logo_path;

        DB::transaction(function () use ($maintenance, $workshop): void {
            if ($maintenance !== null) {
                $this->deleteMaintenance($maintenance);
            }

            if ($workshop !== null) {
                $this->deleteWorkshop($workshop);
            }
        });

        $this->deleteStoredFiles($photos->all(), $invoicePaths, $logoPath);
    }

    /**
     * Dado removido não volta: o rollback não recria uma OS nem uma oficina de teste.
     */
    public function down(): void
    {
        //
    }

    private function findTestMaintenance(): ?Maintenance
    {
        $matches = Maintenance::query()
            ->where('verification_code', self::MAINTENANCE_VERIFICATION_CODE)
            ->get();

        if ($matches->count() > 1) {
            throw new RuntimeException('Mais de uma OS com o código '.self::MAINTENANCE_VERIFICATION_CODE.'; nada foi apagado.');
        }

        return $matches->first();
    }

    private function findTestWorkshop(): ?Workshop
    {
        $matches = Workshop::query()
            ->whereRaw('lower(trim(name)) = ?', [self::WORKSHOP_NAME])
            ->whereRaw('lower(trim(email)) = ?', [self::WORKSHOP_EMAIL])
            ->get();

        if ($matches->count() > 1) {
            throw new RuntimeException('Mais de uma oficina "Oficina Teste" com o e-mail '.self::WORKSHOP_EMAIL.'; nada foi apagado.');
        }

        return $matches->first();
    }

    /**
     * A OS de teste que sai junto não conta como histórico da oficina.
     */
    private function assertWorkshopHasNoHistory(Workshop $workshop, ?Maintenance $testMaintenance): void
    {
        $testMaintenanceId = $testMaintenance?->id;

        $notTheTestMaintenance = fn ($query, string $column = 'id') => $testMaintenanceId === null
            ? $query
            : $query->where($column, '!=', $testMaintenanceId);

        $history = [
            'maintenances (autora ou citada)' => $notTheTestMaintenance(DB::table('maintenances')->where('workshop_id', $workshop->id))->count(),
            'maintenances (selo)' => $notTheTestMaintenance(DB::table('maintenances')->where('verified_workshop_id', $workshop->id))->count(),
            'maintenances (recusada)' => $notTheTestMaintenance(DB::table('maintenances')->where('rejected_workshop_id', $workshop->id))->count(),
            'vehicle_inspections' => DB::table('vehicle_inspections')->where('workshop_id', $workshop->id)->count(),
            'vehicle_odometer_readings' => $notTheTestMaintenance(
                DB::table('vehicle_odometer_readings')->where('workshop_id', $workshop->id),
                'maintenance_id',
            )->count(),
            'maintenance_invites' => DB::table('maintenance_invites')->where('workshop_id', $workshop->id)->count(),
            'workshop_message_dispatches' => DB::table('workshop_message_dispatches')->where('workshop_id', $workshop->id)->count(),
            'workshop_message_opt_outs' => DB::table('workshop_message_opt_outs')->where('workshop_id', $workshop->id)->count(),
        ];

        $found = array_filter($history);

        if ($found !== []) {
            $detail = collect($found)->map(fn (int $count, string $table): string => "{$table}: {$count}")->implode(', ');

            throw new RuntimeException("A oficina de teste (id {$workshop->id}) tem histórico e não foi apagada ({$detail}). Decida à mão o que fazer com esses registros.");
        }
    }

    private function deleteMaintenance(Maintenance $maintenance): void
    {
        $this->deleteNotificationsOf($maintenance);

        $vehicle = $maintenance->vehicle;

        $maintenance->delete();

        if ($vehicle !== null) {
            app(VehicleMileageService::class)->refreshCurrentKilometers($vehicle->fresh());
        }
    }

    /**
     * O `data` é texto, não JSON, no Postgres: filtrar por tipo no banco e conferir o payload aqui.
     */
    private function deleteNotificationsOf(Maintenance $maintenance): void
    {
        $ids = DB::table('notifications')
            ->whereIn('type', array_keys(self::NOTIFICATION_MAINTENANCE_KEYS))
            ->get(['id', 'type', 'data'])
            ->filter(function (object $notification) use ($maintenance): bool {
                $payload = json_decode((string) $notification->data, true);
                $key = self::NOTIFICATION_MAINTENANCE_KEYS[$notification->type];

                return is_array($payload) && isset($payload[$key]) && (int) $payload[$key] === $maintenance->id;
            })
            ->pluck('id')
            ->all();

        if ($ids !== []) {
            DB::table('notifications')->whereIn('id', $ids)->delete();
        }
    }

    private function deleteWorkshop(Workshop $workshop): void
    {
        DB::table('features')->where('scope', Workshop::class.'|'.$workshop->id)->delete();

        // Modelos de mensagem, itens, serviços e modelos de garantia caem em cascata (FK); leads e
        // prospecções perdem só o vínculo (nullOnDelete).
        $workshop->delete();
    }

    /**
     * @param  list<\App\Models\MaintenancePhoto>  $photos
     * @param  list<string>  $invoicePaths
     */
    private function deleteStoredFiles(array $photos, array $invoicePaths, ?string $logoPath): void
    {
        try {
            foreach ($photos as $photo) {
                $photo->deleteStoredFiles();
            }

            foreach ($invoicePaths as $path) {
                if (AppStorage::disk()->exists($path)) {
                    AppStorage::disk()->delete($path);
                }
            }

            app(WorkshopLogoService::class)->deleteStored($logoPath);
        } catch (Throwable $e) {
            Log::warning('Registros de teste removidos, mas a limpeza de arquivos falhou.', ['error' => $e->getMessage()]);
        }
    }
};
