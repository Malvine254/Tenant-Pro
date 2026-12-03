<?php

namespace App\Http\Controllers;

use App\Models\InspectionPhoto;
use App\Models\Notification;
use App\Models\PropertyInspection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class InspectionController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->role?->name === 'TENANT', 403);
        $inspections = PropertyInspection::where('tenant_id', $request->user()->id)
            ->with(['property', 'unit', 'photos'])->latest('inspection_date')->get();
        return response()->json($inspections->map(fn ($inspection) => $this->payload($inspection)));
    }

    public function respond(Request $request, PropertyInspection $inspection)
    {
        $this->authorizeTenant($request, $inspection);
        $data = $request->validate([
            'response' => ['required', Rule::in(['ACCEPTED', 'DISPUTED'])],
            'note' => ['nullable', 'string', 'max:2000', Rule::requiredIf($request->input('response') === 'DISPUTED')],
        ]);
        DB::transaction(function () use ($inspection, $data) {
            $current = PropertyInspection::whereKey($inspection->id)->lockForUpdate()->firstOrFail();
            abort_if($current->tenant_response !== null, 409, 'A response has already been recorded.');
            $current->update([
                'tenant_response' => $data['response'],
                'tenant_response_note' => $data['note'] ?? null,
                'tenant_responded_at' => now(),
            ]);
            $landlordId = $current->property?->landlord_id;
            if ($landlordId) {
                Notification::create([
                    'user_id' => $landlordId,
                    'type' => 'INSPECTION',
                    'title' => 'Inspection response received',
                    'body' => 'A tenant '.strtolower($data['response']).' an inspection record.',
                    'metadata' => ['inspection_id' => $current->id],
                ]);
            }
        });

        return response()->json($this->payload($inspection->fresh()->load(['property', 'unit', 'photos'])));
    }

    public function photo(Request $request, PropertyInspection $inspection, InspectionPhoto $photo)
    {
        if ($request->user()?->role?->name === 'TENANT') {
            $this->authorizeTenant($request, $inspection);
        } else {
            $this->requirePropertyManager($request->user(), $inspection->property);
        }
        abort_unless($photo->property_inspection_id === $inspection->id, 404);
        abort_unless(Storage::disk('local')->exists($photo->path), 404);
        return Storage::disk('local')->response($photo->path, null, ['Cache-Control' => 'private, no-store']);
    }

    private function authorizeTenant(Request $request, PropertyInspection $inspection): void
    {
        abort_unless($request->user()?->role?->name === 'TENANT' && $inspection->tenant_id === $request->user()->id, 403);
    }

    private function payload(PropertyInspection $inspection): array
    {
        return [
            'id' => $inspection->id,
            'type_label' => $inspection->type_label,
            'inspection_date' => $inspection->inspection_date?->format('Y-m-d'),
            'property_name' => $inspection->property?->name,
            'unit_number' => $inspection->unit?->unit_number,
            'inspector_name' => $inspection->inspector_name,
            'meter_reading_water' => $inspection->meter_reading_water,
            'meter_reading_electricity' => $inspection->meter_reading_electricity,
            'checklist_data' => $inspection->checklist_data,
            'general_notes' => $inspection->general_notes,
            'tenant_response' => $inspection->tenant_response,
            'tenant_response_note' => $inspection->tenant_response_note,
            'tenant_responded_at' => $inspection->tenant_responded_at,
            'photos' => $inspection->photos->map(fn ($photo) => ['id' => $photo->id]),
        ];
    }
}
