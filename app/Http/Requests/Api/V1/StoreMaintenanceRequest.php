<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ServiceCategory;
use App\Models\Workshop;
use App\Rules\InvoiceFile;
use App\Rules\RequiresInvoiceWhenWorkshopAssigned;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreMaintenanceRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', \App\Models\Maintenance::class);
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'vehicle_id' => 'required|exists:vehicles,id',
            'workshop_id' => ['nullable', Workshop::offeredRule()],
            'maintenance_type' => 'required|string|max:100',
            'description' => 'nullable|string',
            'workshop_name' => 'nullable|string|max:255',
            'maintenance_date' => 'required|date|before_or_equal:today',
            'kilometers' => 'required|integer|min:0|max:9999999',
            'service_category' => ['required', Rule::in(ServiceCategory::values())],
            'is_manufacturer_required' => 'nullable|boolean',
            'items' => 'nullable|array',
            'items.*.name' => 'required_with:items|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.total_price' => 'nullable|numeric|min:0',
            'items.*.part_number' => 'nullable|string|max:100',
            'items.*.warranty_template_id' => 'nullable|integer|exists:warranty_templates,id',
            'general_warranty_template_id' => 'nullable|integer|exists:warranty_templates,id',
            'invoices' => [
                'required_with:workshop_id',
                'nullable',
                'array',
                'max:'.InvoiceFile::MAX_FILES_PER_REQUEST,
                new RequiresInvoiceWhenWorkshopAssigned(
                    workshopId: $this->filled('workshop_id') ? (int) $this->input('workshop_id') : null,
                    isWorkshopPortal: (bool) $this->user()?->isWorkshop(),
                ),
            ],
            'invoices.*' => ['bail', 'file', 'max:10240', new InvoiceFile],
            'checklists' => 'nullable|array',
            'checklists.*.checklist_type' => 'required_with:checklists|in:initial,final',
            'checklists.*.items' => 'required_with:checklists|array',
            'checklists.*.notes' => 'nullable|string',
        ];
    }
}
