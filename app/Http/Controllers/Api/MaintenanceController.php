<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesPagination;
use App\Http\Controllers\Concerns\SyncsMaintenanceItems;
use App\Http\Controllers\Concerns\SyncsMaintenanceWarranties;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreMaintenanceRequest;
use App\Http\Requests\Api\V1\UpdateMaintenanceRequest;
use App\Http\Resources\Api\V1\MaintenanceResource;
use App\Models\Checklist;
use App\Models\Maintenance;
use App\Models\MaintenanceItem;
use App\Models\Workshop;
use App\Services\Invoice\InvoiceUploadProcessor;
use App\Services\Maintenance\OwnerlessMaintenanceService;
use App\Services\Maintenance\WorkshopRecordsArrivalNotifier;
use App\Services\Maintenance\WorkshopReviewService;
use App\Services\Vehicle\VehicleMileageService;
use App\Support\ApiResponse;
use App\Support\AppStorage;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

#[Group('Maintenances', weight: 12)]
class MaintenanceController extends Controller
{
    use ResolvesPagination;
    use SyncsMaintenanceItems;
    use SyncsMaintenanceWarranties;

    #[QueryParameter('vehicle_id', 'Filter by vehicle ID.', type: 'integer')]
    #[QueryParameter('service_category', 'Filter by category: mechanical, electrical, suspension, painting, finishing, interior, other.')]
    #[QueryParameter('verified', 'Filter by workshop seal: 1 = verified only, 0 = declared only.', type: 'integer')]
    #[QueryParameter('page', 'Page number (default 1).', type: 'integer')]
    #[QueryParameter('per_page', 'Results per page (default 15, max 100).', type: 'integer')]
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Maintenance::class);

        $user = $request->user();
        // verifiedWorkshop entra porque MaintenanceResource expõe provenance_card_label, que o lê:
        // sem ele é lazy load (exceção fora de produção, uma consulta por registro em produção).
        $query = Maintenance::with(['vehicle', 'user.workshop', 'items.warranty', 'generalWarranty', 'invoices', 'checklists', 'workshop', 'verifiedWorkshop', 'photos', 'invite']);

        if ($user->isWorkshop() && $user->workshop) {
            $query->where('workshop_id', $user->workshop->id);
        } elseif ($user->isGarage() || $user->isWorkshop()) {
            $query->where('tenant_id', $user->tenant_id);
        } else {
            // Proprietário: só os veículos que ainda são dele (removido ou perdido sai da lista).
            $query->where('tenant_id', $user->tenant_id)->onVehiclesCurrentlyOwnedBy($user);
        }

        if ($request->vehicle_id) {
            $query->where('vehicle_id', $request->vehicle_id);
        }

        if ($request->service_category) {
            $query->where('service_category', $request->service_category);
        }

        if ($request->has('verified')) {
            $verified = filter_var($request->query('verified'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($verified === true) {
                $query->verified();
            } elseif ($verified === false) {
                $query->unverified();
            }
        }

        $maintenances = $query->orderBy('maintenance_date', 'desc')
            ->paginate($this->perPage($request));

        return ApiResponse::paginated($maintenances, MaintenanceResource::class);
    }

    /**
     * A workshop registers the order it performed on any vehicle. Every other account registers
     * only on a vehicle it currently owns (VehiclePolicy::addMaintenance, as in the web portals):
     * the record moves the odometer, so a dealer holding the car on consignment or an admin gets 403.
     */
    public function store(StoreMaintenanceRequest $request): JsonResponse
    {
        $user = $request->user();
        $userId = $user->id;

        $vehicle = \App\Models\Vehicle::findOrFail($request->vehicle_id);

        if (! ($user->isWorkshop() && $user->workshop)) {
            Gate::authorize('addMaintenance', $vehicle);
        }

        try {
            app(VehicleMileageService::class)->assertMaintenanceKilometers(
                $vehicle,
                (int) $request->integer('kilometers'),
                $request->input('maintenance_date'),
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ApiResponse::validation($e->errors());
        }

        $processor = app(InvoiceUploadProcessor::class);
        $uploads = $processor->storeUploads($request->file('invoices'));
        $storedInvoices = $uploads['stored'];

        // Um arquivo que o storage recusou não virava erro nenhum: a OS nascia sem a nota
        // e o cliente recebia 201. Aqui nada foi gravado ainda, então a requisição falha
        // inteira e o app pode repetir o envio.
        if ($uploads['failed'] !== []) {
            $processor->discardUploads($storedInvoices);
            Log::error('Error storing maintenance invoices', ['files' => $uploads['failed']]);

            return ApiResponse::error('Unable to store the invoice files. No maintenance was created.', 500);
        }

        try {
            DB::beginTransaction();

            $isManufacturerRequired = false;
            if ($request->has('is_manufacturer_required')) {
                $value = $request->is_manufacturer_required;
                if (is_string($value)) {
                    $isManufacturerRequired = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
                } elseif (is_int($value)) {
                    $isManufacturerRequired = $value === 1;
                } else {
                    $isManufacturerRequired = (bool) $value;
                }
            }

            $workshopName = $request->workshop_name;
            $workshopId = $request->workshop_id;
            $tenantId = $user->tenant_id;

            if ($user->isWorkshop() && $user->workshop) {
                $workshopId = $user->workshop->id;
                $workshopName = $user->workshop->name;
                // Sem proprietário atual a OS nasce sem tenant e à espera da decisão dele.
                $tenantId = app(OwnerlessMaintenanceService::class)->tenantIdFor($vehicle);
            } elseif ($request->workshop_id) {
                $workshop = Workshop::find($request->workshop_id);
                if ($workshop) {
                    $workshopName = $workshop->name;
                }
            }

            $maintenance = Maintenance::create([
                'vehicle_id' => $request->vehicle_id,
                'user_id' => $userId,
                'tenant_id' => $tenantId,
                'workshop_id' => $workshopId,
                'maintenance_type' => $request->maintenance_type,
                'description' => $request->description,
                'workshop_name' => $workshopName,
                'maintenance_date' => $request->maintenance_date,
                'kilometers' => (int) $request->integer('kilometers'),
                'service_category' => $request->service_category,
                'is_manufacturer_required' => $isManufacturerRequired,
            ]);

            $maintenance->setRelation('vehicle', $vehicle);
            $maintenance = app(\App\Services\Maintenance\MaintenanceVerificationStamper::class)->stamp($maintenance, $user);

            // Carro sem dono: o registro espera quem assumir o veículo.
            $ownerless = app(OwnerlessMaintenanceService::class);

            if ($user->isWorkshop() && $ownerless->isOwnerless($vehicle)) {
                $maintenance = $ownerless->markPending($maintenance)->fresh();
            }

            if ($request->has('items') && is_array($request->items)) {
                foreach ($request->items as $itemData) {
                    MaintenanceItem::create([
                        'maintenance_id' => $maintenance->id,
                        'name' => $itemData['name'],
                        'description' => $itemData['description'] ?? null,
                        'quantity' => $itemData['quantity'],
                        'unit_price' => $itemData['unit_price'] ?? null,
                        'total_price' => $itemData['total_price'] ?? null,
                        'part_number' => $itemData['part_number'] ?? null,
                    ]);
                }
            }

            // Garantia é promessa da oficina, então só o portal dela aplica modelo — mesma
            // regra do update. Resolver a oficina por `workshop_id` aqui emitia a garantia de
            // qualquer oficina citada: o proprietário ou o lojista declarava a OS citando a
            // oficina e mandava um `general_warranty_template_id` ativo dela, e a promessa
            // nascia em nome de quem nunca prometeu nada.
            $workshop = $user->isWorkshop() ? $user->workshop : null;

            if ($workshop !== null) {
                $this->syncMaintenanceWarranties($maintenance, $request, $workshop);
            }

            if ($request->has('checklists') && is_array($request->checklists)) {
                foreach ($request->checklists as $checklistData) {
                    Checklist::create([
                        'maintenance_id' => $maintenance->id,
                        'checklist_type' => $checklistData['checklist_type'],
                        'items' => $checklistData['items'],
                        'notes' => $checklistData['notes'] ?? null,
                    ]);
                }
            }

            $processor->createInvoiceRecords($maintenance, $storedInvoices);

            app(VehicleMileageService::class)->refreshCurrentKilometers($vehicle->fresh());

            DB::commit();

            if ($user->isWorkshop()) {
                app(WorkshopRecordsArrivalNotifier::class)->notifyOwnerOfWorkshopRecord($maintenance);
            }

            $uploadResult = $processor->parseStoredUploads($maintenance, $storedInvoices);

            $maintenance->load([
                'items.warranty',
                'generalWarranty',
                'invoices',
                'checklists',
                'vehicle',
                'user.workshop',
                'workshop',
                'verifiedWorkshop',
                'photos',
            ]);

            $extra = [];

            if ($uploadResult['items_created'] > 0) {
                $extra['parsed_items_count'] = $uploadResult['items_created'];
            }

            if ($uploadResult['warnings'] !== []) {
                $extra['parse_warnings'] = $uploadResult['warnings'];
            }

            $payload = array_merge(
                ['success' => true, 'data' => new MaintenanceResource($maintenance), 'message' => 'Maintenance created successfully'],
                $extra,
            );

            return response()->json($payload, 201);
        } catch (\Exception $e) {
            DB::rollBack();
            $processor->discardUploads($storedInvoices);
            Log::error('Error creating maintenance', ['exception' => $e->getMessage()]);

            return ApiResponse::error(
                app()->hasDebugModeEnabled()
                    ? 'Error creating maintenance: '.$e->getMessage()
                    : 'Unable to create maintenance.',
                500,
            );
        } catch (\Throwable $e) {
            // Um Error escapava deste bloco sem rollback e sem limpeza, deixando no S3/R2 o
            // arquivo da nota de uma OS que a transação desfez.
            DB::rollBack();
            $processor->discardUploads($storedInvoices);

            throw $e;
        }
    }

    public function show(string $id): JsonResponse
    {
        $maintenance = Maintenance::with([
            'vehicle',
            'user.workshop',
            'items.warranty',
            'generalWarranty',
            'warranties',
            'invoices',
            'checklists',
            'workshop',
            'verifiedWorkshop',
            'photos',
            'invite',
        ])->findOrFail($id);

        Gate::authorize('view', $maintenance);

        return ApiResponse::success(new MaintenanceResource($maintenance));
    }

    public function update(UpdateMaintenanceRequest $request, string $id): JsonResponse
    {
        $maintenance = Maintenance::findOrFail($id);

        $data = $request->validated();

        if ($request->user()->isWorkshop() && $request->user()->workshop) {
            $data['workshop_id'] = $request->user()->workshop->id;
            $data['workshop_name'] = $request->user()->workshop->name;
        } elseif (isset($data['workshop_id'])) {
            $workshop = Workshop::find($data['workshop_id']);
            if ($workshop) {
                $data['workshop_name'] = $workshop->name;
            }
        }

        if (isset($data['kilometers'])) {
            try {
                app(VehicleMileageService::class)->assertMaintenanceKilometers(
                    $maintenance->vehicle,
                    (int) $data['kilometers'],
                    $data['maintenance_date'] ?? $maintenance->maintenance_date,
                    $maintenance,
                );
            } catch (\Illuminate\Validation\ValidationException $e) {
                return ApiResponse::validation($e->errors());
            }
        }

        $previousWorkshopId = $maintenance->workshop_id;
        $previousDate = $maintenance->maintenance_date?->toDateString();

        // Relações, não colunas: sincronizadas abaixo. `invoices` entra pelo
        // InvoiceUploadProcessor, como no store.
        unset($data['items'], $data['general_warranty_template_id'], $data['invoices']);

        // Os arquivos sobem antes de qualquer gravação: aqui a OS ainda está intacta, então
        // a nota que o storage recusar falha a requisição inteira em vez de deixar a edição
        // pela metade — mesma escolha do store. Sem transação em volta: o insert da nota fica
        // fora dela de propósito (pooler do Neon, em .ai/rules/invoices.md).
        $processor = app(InvoiceUploadProcessor::class);
        $uploads = $processor->storeUploads($request->file('invoices'));

        if ($uploads['failed'] !== []) {
            $processor->discardUploads($uploads['stored']);
            Log::error('Error storing maintenance invoices', ['files' => $uploads['failed']]);

            return ApiResponse::error('Unable to store the invoice files. No maintenance was updated.', 500);
        }

        try {
            // OS, itens, garantias e recomputação das datas numa transação só, como no store.
            // O sync de garantias recusa com 422 quando o modelo pedido não resolve mais e há
            // garantia emitida para perder (MaintenanceWarrantyApplicator::refuseWhenIssued), e
            // fora da transação a data nova já estava gravada quando a recusa subia: a garantia
            // ficava com as datas calculadas da data antiga e salvar de novo não consertava,
            // porque $previousDate já era igual à data salva. As linhas das notas continuam fora
            // daqui (criadas depois do try, de propósito: .ai/rules/invoices.md), então a
            // transação não abraça I/O de storage nenhum.
            DB::transaction(function () use ($maintenance, $data, $request, $previousWorkshopId, $previousDate): void {
                $maintenance->update($data);

                if (! $request->user()->isWorkshop()) {
                    app(WorkshopReviewService::class)->syncAfterDeclaration($maintenance->fresh(), $previousWorkshopId);
                }

                if (isset($data['kilometers'])) {
                    app(VehicleMileageService::class)->refreshCurrentKilometers($maintenance->vehicle->fresh());
                }

                // Mesma ordem do portal web: itens primeiro, para que as garantias
                // casem com os itens que ficaram. Sem a chave `items` a lista fica como
                // está — um PUT parcial não deve zerar os itens da OS.
                if ($request->has('items')) {
                    $this->syncMaintenanceItems($maintenance, $request);

                    // Garantia é promessa da oficina, então só o portal dela aplica
                    // template. Item removido já leva a garantia junto: a FK
                    // maintenance_warranties.maintenance_item_id é cascadeOnDelete.
                    $workshop = $request->user()->isWorkshop() ? $request->user()->workshop : null;

                    if ($workshop !== null) {
                        $this->syncMaintenanceWarranties($maintenance, $request, $workshop);
                    }
                }

                if ($previousDate !== $maintenance->maintenance_date?->toDateString()) {
                    $this->recomputeMaintenanceWarrantyDates($maintenance->fresh(['warranties']));
                }
            });
        } catch (\Throwable $e) {
            // Nenhuma linha de nota existe ainda, então todos os arquivos podem ir embora:
            // sem isso um 422 do sync de garantias deixaria o objeto órfão no S3/R2.
            $processor->discardUploads($uploads['stored']);

            throw $e;
        }

        // Depois dos itens, como no portal da oficina: com a OS sem itens, os da NF-e a preenchem.
        $records = $processor->createInvoiceRecordsOrDiscard($maintenance, $uploads['stored']);
        $parsed = $processor->parseStoredUploads($maintenance, $uploads['stored']);

        $extra = [];

        if ($parsed['items_created'] > 0) {
            $extra['parsed_items_count'] = $parsed['items_created'];
        }

        if ($parsed['warnings'] !== []) {
            $extra['parse_warnings'] = $parsed['warnings'];
        }

        // A OS editada está commitada e não volta atrás (mesma razão do portal web): a nota que
        // não entrou é nomeada para o cliente reenviar só ela, em vez de repetir a edição.
        if ($records['failed'] !== []) {
            $extra['invoice_failures'] = $records['failed'];
        }

        $payload = array_merge(
            [
                'success' => true,
                'data' => new MaintenanceResource($maintenance->fresh([
                    'vehicle', 'user.workshop', 'items.warranty', 'generalWarranty', 'invoices', 'checklists', 'workshop', 'verifiedWorkshop',
                ])),
                'message' => $records['failed'] === []
                    ? 'Maintenance updated successfully'
                    : 'Maintenance updated, but some invoice files were not attached.',
            ],
            $extra,
        );

        return response()->json($payload);
    }

    public function destroy(string $id): JsonResponse
    {
        $maintenance = Maintenance::findOrFail($id);
        Gate::authorize('delete', $maintenance);

        // As fotos (e as variantes) saem do storage no evento deleting da própria OS.
        foreach ($maintenance->invoices as $invoice) {
            if (AppStorage::disk()->exists($invoice->file_path)) {
                AppStorage::disk()->delete($invoice->file_path);
            }
        }

        $vehicle = $maintenance->vehicle;
        $maintenance->delete();

        if ($vehicle !== null) {
            app(VehicleMileageService::class)->refreshCurrentKilometers($vehicle->fresh());
        }

        return ApiResponse::success(message: 'Maintenance deleted successfully');
    }
}
