<?php

namespace App\Services;

use App\Models\MaintenanceRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MaintenanceWorkflowService
{
    public function __construct(private readonly TenantAppNotificationService $notifications) {}

    public function update(MaintenanceRequest $request, array $data, User $actor): MaintenanceRequest
    {
        $messages = DB::transaction(function () use ($request, $data, $actor) {
            $current = MaintenanceRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $oldStatus = $current->status;
            $oldAssignee = $current->assigned_to_id;
            $current->update($data);
            $messages = [];

            if ($current->status !== $oldStatus) {
                $messages[] = 'Status changed to '.strtolower(str_replace('_', ' ', $current->status)).'.';
            }
            if ($current->assigned_to_id !== $oldAssignee) {
                $messages[] = $current->assigned_to_id ? 'A caretaker was assigned.' : 'Caretaker assignment was cleared.';
            }
            foreach ($messages as $message) {
                $current->events()->create(['actor_id' => $actor->id, 'description' => $message]);
            }

            return $messages;
        });

        $request->refresh()->load(['unit.property', 'tenant', 'reportedBy', 'assignedTo', 'events', 'photos']);
        foreach ($messages as $message) {
            $this->notifications->notify($request->tenant, 'MAINTENANCE', 'Maintenance update', $message, [
                'maintenance_request_id' => $request->id,
            ]);
        }

        return $request;
    }
}
