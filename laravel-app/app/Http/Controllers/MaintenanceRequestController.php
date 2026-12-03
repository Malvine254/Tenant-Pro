<?php

namespace App\Http\Controllers;

use App\Models\MaintenanceRequest;
use App\Services\MaintenanceWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MaintenanceRequestController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $role = $user?->role?->name;
        abort_unless(in_array($role, ['TENANT', 'CARETAKER', 'LANDLORD', 'ADMIN', 'SUPER_ADMIN'], true), 403);
        $query = MaintenanceRequest::with(['unit.property', 'reportedBy', 'assignedTo', 'events', 'photos'])
            ->when($this->isTenant($user), fn($q) => $q->where('tenant_id', $user->id))
            ->when($role === 'CARETAKER', fn($q) => $q->where('assigned_to_id', $user->id))
            ->when($role === 'LANDLORD', fn($q) => $q->whereHas('unit.property', fn($property) => $property->where('landlord_id', $user->landlordAccountId())))
            ->when($request->unit_id, fn($q) => $q->where('unit_id', $request->unit_id))
            ->when($request->status, fn($q) => $q->where('status', $request->status))
            ->when($request->priority, fn($q) => $q->where('priority', $request->priority));
        return response()->json($query->latest()->get());
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $tenant = $this->isTenant($user)
            ? $user->tenancies()->where('is_active', true)->when($request->input('unit_id'), fn($q, $unitId) => $q->where('unit_id', $unitId))->with('unit')->first()
            : null;

        $request->merge([
            'tenant_id' => $request->input('tenant_id', $user?->id),
            'unit_id' => $request->input('unit_id', $tenant?->unit_id),
            'reported_by_id' => $request->input('reported_by_id', $user?->id),
            'client_request_id' => $request->input('client_request_id', $request->input('clientRequestId')),
        ]);

        $data = $request->validate([
            'tenant_id' => 'required|uuid|exists:users,id',
            'unit_id' => 'required|uuid|exists:units,id',
            'reported_by_id' => 'required|uuid|exists:users,id',
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'priority' => 'in:LOW,MEDIUM,HIGH,URGENT',
            'client_request_id' => 'nullable|uuid',
        ]);
        abort_if($this->isTenant($user) && ($data['tenant_id'] !== $user->id || $data['reported_by_id'] !== $user->id), 403);
        abort_if($this->isTenant($user) && !$this->hasActiveTenancy($user->id, $data['unit_id']), 403);
        if (!$this->isTenant($user)) $this->requireUnitManager($user, \App\Models\Unit::findOrFail($data['unit_id']));

        $data['status'] = 'OPEN';
        $maintenanceRequest = DB::transaction(function () use ($data, $user) {
            $item = filled($data['client_request_id'] ?? null)
                ? MaintenanceRequest::firstOrCreate([
                    'tenant_id' => $data['tenant_id'],
                    'client_request_id' => $data['client_request_id'],
                ], $data)
                : MaintenanceRequest::create($data);
            if ($item->wasRecentlyCreated) {
                $item->events()->create(['actor_id' => $user->id, 'description' => 'Request submitted.']);
            }
            return $item;
        });

        return response()->json($maintenanceRequest->load(['unit', 'reportedBy', 'events', 'photos']), 201);
    }

    public function show(MaintenanceRequest $maintenanceRequest)
    {
        $user = request()->user();
        if ($this->isTenant($user)) {
            abort_unless($maintenanceRequest->tenant_id === $user->id, 403);
        } elseif ($user?->role?->name === 'CARETAKER') {
            abort_unless($maintenanceRequest->assigned_to_id === $user->id, 403);
        } else {
            $this->requireUnitManager($user, $maintenanceRequest->unit);
        }

        return response()->json($maintenanceRequest->load(['unit.property', 'tenant', 'reportedBy', 'assignedTo', 'events', 'photos']));
    }

    public function update(Request $request, MaintenanceRequest $maintenanceRequest, MaintenanceWorkflowService $workflow)
    {
        $this->requireUnitManager($request->user(), $maintenanceRequest->unit);
        $data = $request->validate([
            'status' => 'sometimes|in:OPEN,IN_PROGRESS,RESOLVED,CLOSED',
            'priority' => 'sometimes|in:LOW,MEDIUM,HIGH,URGENT',
            'assigned_to_id' => 'nullable|uuid|exists:users,id',
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'resolved_at' => 'nullable|date',
        ]);
        if (isset($data['status']) && $data['status'] === 'RESOLVED' && empty($data['resolved_at'])) {
            $data['resolved_at'] = now();
        }
        return response()->json($workflow->update($maintenanceRequest, $data, $request->user()));
    }

    public function uploadPhoto(Request $request, MaintenanceRequest $maintenanceRequest)
    {
        $this->authorizePhoto($request, $maintenanceRequest);
        $data = $request->validate(['file' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120']);
        $path = null;
        try {
            $photo = DB::transaction(function () use ($maintenanceRequest, $data, &$path) {
                $item = MaintenanceRequest::whereKey($maintenanceRequest->id)->lockForUpdate()->firstOrFail();
                abort_if($item->photos()->count() >= 10, 422, 'A request can have at most 10 photos.');
                $path = $data['file']->store('maintenance-photos', 'local');
                abort_unless($path, 500, 'Could not save the photo.');
                return $item->photos()->create(['path' => $path]);
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return response()->json($photo, 201);
    }

    public function photo(Request $request, MaintenanceRequest $maintenanceRequest, \App\Models\MaintenancePhoto $photo)
    {
        $this->authorizePhoto($request, $maintenanceRequest, allowCaretaker: true);
        abort_unless($photo->maintenance_request_id === $maintenanceRequest->id, 404);
        abort_unless(Storage::disk('local')->exists($photo->path), 404);
        return Storage::disk('local')->response($photo->path, null, ['Cache-Control' => 'private, no-store']);
    }

    private function authorizePhoto(Request $request, MaintenanceRequest $maintenanceRequest, bool $allowCaretaker = false): void
    {
        $user = $request->user();
        if ($this->isTenant($user)) {
            abort_unless($maintenanceRequest->tenant_id === $user->id, 403);
        } elseif ($allowCaretaker && $user?->role?->name === 'CARETAKER') {
            abort_unless($maintenanceRequest->assigned_to_id === $user->id, 403);
        } else {
            $this->requireUnitManager($user, $maintenanceRequest->unit);
        }
    }

    public function destroy(MaintenanceRequest $maintenanceRequest)
    {
        $this->requireUnitManager(request()->user(), $maintenanceRequest->unit);
        $photoPaths = $maintenanceRequest->photos()->pluck('path')->all();
        $maintenanceRequest->delete();
        if ($photoPaths && ! Storage::disk('local')->delete($photoPaths)) {
            throw new \RuntimeException('Request deleted, but its photos could not be removed.');
        }
        return response()->json(null, 204);
    }

    private function isTenant($user): bool
    {
        return $user?->role?->name === 'TENANT';
    }

    private function hasActiveTenancy(string $userId, string $unitId): bool
    {
        return \App\Models\Tenant::where('user_id', $userId)
            ->where('unit_id', $unitId)
            ->where('is_active', true)
            ->exists();
    }
}
