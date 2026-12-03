<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantAppNotificationService;
use App\Services\TenantBillingService;
use App\Services\TenantEmailService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class TenantAdminController extends Controller
{
    private function ensureUnitAssignable(Unit $unit, string $propertyId, User $admin): void
    {
        if ($unit->property_id !== $propertyId) {
            throw ValidationException::withMessages(['unit_id' => 'The selected unit does not belong to this property.']);
        }
        abort_if($this->isLandlord($admin) && $unit->property?->landlord_id !== $admin->landlordAccountId(), 403);
        if ($unit->tenant()->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['unit_id' => 'This unit already has an active tenant. Pick a vacant unit or end the current tenancy first.']);
        }
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $tenantUsers = User::query()
            ->with([
                'role',
                'tenancies' => function ($tenancyQuery) use ($user) {
                    $tenancyQuery->where('is_active', true)
                        ->with(['unit.property'])
                        ->when(
                            $this->isLandlord($user),
                            fn ($query) => $query->whereHas('unit.property', fn ($property) => $property->where('landlord_id', $user->landlordAccountId()))
                        )
                        ->orderByDesc('move_in_date');
                },
            ])
            ->whereHas('role', fn ($role) => $role->where('name', 'TENANT'))
            ->whereHas('tenancies', function ($tenancyQuery) use ($user) {
                $tenancyQuery->where('is_active', true)
                    ->when(
                        $this->isLandlord($user),
                        fn ($query) => $query->whereHas('unit.property', fn ($property) => $property->where('landlord_id', $user->landlordAccountId()))
                    );
            })
            ->when($request->search, fn ($query) => $query->where(function ($userQuery) use ($request) {
                $userQuery->where('name', 'like', "%{$request->search}%")
                    ->orWhere('email', 'like', "%{$request->search}%")
                    ->orWhere('phone_number', 'like', "%{$request->search}%");
            }))
            ->orderBy('name')
            ->paginate(15);

        $unassignedTenantUsers = $this->unassignedTenantUsers($request)
            ->paginate(15, ['*'], 'unassigned_page')
            ->withQueryString();

        return view('admin.tenants.index', compact('tenantUsers', 'unassignedTenantUsers'));
    }

    public function create(Request $request)
    {
        $units = $this->availableUnits($request);
        $properties = $this->assignableProperties($request);

        return view('admin.tenants.create', compact('units', 'properties'));
    }

    public function store(Request $request)
    {
        $admin = $request->user();
        $data = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'phone_number' => 'nullable|string|unique:users,phone_number',
            'password' => 'required|string|min:8|confirmed',
            'property_id' => 'required|uuid|exists:properties,id',
            'unit_id' => 'required|uuid|exists:units,id',
            'move_in_date' => 'required|date',
            'move_out_date' => 'nullable|date|after:move_in_date',
        ]);

        $unit = Unit::with('property')->findOrFail($data['unit_id']);
        $this->ensureUnitAssignable($unit, $data['property_id'], $admin);

        $role = Role::firstOrCreate(
            ['name' => 'TENANT'],
            ['description' => 'Tenant user']
        );

        $tenantUser = User::create([
            'name' => trim($data['first_name'].' '.$data['last_name']),
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'],
            'phone_number' => $data['phone_number'] ?? null,
            'password' => Hash::make($data['password']),
            'role_id' => $role->id,
            'is_active' => true,
            'tenant_owner_landlord_id' => $this->isLandlord($admin) ? $admin->landlordAccountId() : null,
        ]);

        $tenant = DB::transaction(function () use ($tenantUser, $unit, $data) {
            $tenant = Tenant::updateOrCreate(
                ['user_id' => $tenantUser->id],
                [
                    'unit_id' => $unit->id,
                    'move_in_date' => $data['move_in_date'],
                    'move_out_date' => $data['move_out_date'] ?? null,
                    'is_active' => true,
                ]
            );
            $unit->update(['status' => 'OCCUPIED']);

            return $tenant;
        });

        $tenant = $tenant->fresh(['user', 'unit.property']);
        $moveInInvoices = [];
        $invoice = app(TenantEmailService::class)->captureInvoiceEmails(function () use ($tenant) {
            $invoice = app(TenantBillingService::class)->createInitialRentInvoice($tenant);
            if ($invoice->wasRecentlyCreated) {
                app(TenantEmailService::class)->invoiceCreated($invoice);
            }

            return $invoice;
        }, $moveInInvoices);
        app(TenantAppNotificationService::class)->tenantAssigned($tenant);
        if ($invoice->wasRecentlyCreated) {
            app(TenantAppNotificationService::class)->invoiceCreated($invoice);
        }

        return redirect()
            ->route('admin.tenants.show', $tenant)
            ->with(
                'success',
                app(TenantEmailService::class)->tenantAccountCreated($tenant, $moveInInvoices)
                    ? 'Tenant created, assigned to unit, invoice generated, and onboarding email sent.'
                    : 'Tenant created, assigned to unit, and invoice generated. Onboarding email could not be sent; check mail logs.'
            );
    }

    public function assign(Request $request)
    {
        $tenantUsers = $this->tenantUsersForAssignment($request)->get();
        $units = $this->availableUnits($request);
        $properties = $this->assignableProperties($request);

        return view('admin.tenants.assign', compact('tenantUsers', 'units', 'properties'));
    }

    public function assignStore(Request $request)
    {
        $admin = $request->user();
        $data = $request->validate([
            'user_id' => 'required|uuid|exists:users,id',
            'property_id' => 'required|uuid|exists:properties,id',
            'unit_id' => 'required|uuid|exists:units,id',
            'move_in_date' => 'required|date',
            'move_out_date' => 'nullable|date|after:move_in_date',
        ]);

        $tenantUser = User::where('id', $data['user_id'])
            ->whereHas('role', fn ($role) => $role->where('name', 'TENANT'))
            ->when($this->isLandlord($admin), fn ($query) => $query->where(
                'tenant_owner_landlord_id',
                $admin->landlordAccountId()
            ))
            ->firstOrFail();

        $unit = Unit::with('property')->findOrFail($data['unit_id']);
        $this->ensureUnitAssignable($unit, $data['property_id'], $admin);

        $tenant = DB::transaction(function () use ($tenantUser, $unit, $data) {
            $existingTenancy = Tenant::where('user_id', $tenantUser->id)
                ->where('unit_id', $unit->id)
                ->first();

            if ($existingTenancy?->is_active) {
                throw ValidationException::withMessages(['user_id' => 'This tenant already has an active assignment for the selected unit.']);
            }

            $tenant = Tenant::updateOrCreate(
                ['user_id' => $tenantUser->id, 'unit_id' => $unit->id],
                [
                    'move_in_date' => $data['move_in_date'],
                    'move_out_date' => $data['move_out_date'] ?? null,
                    'is_active' => true,
                ]
            );

            $unit->update(['status' => 'OCCUPIED']);

            return $tenant;
        });

        $tenant = $tenant->fresh(['user', 'unit.property']);
        $moveInInvoices = [];
        $invoice = app(TenantEmailService::class)->captureInvoiceEmails(function () use ($tenant) {
            $invoice = app(TenantBillingService::class)->createInitialRentInvoice($tenant);
            if ($invoice->wasRecentlyCreated) {
                app(TenantEmailService::class)->invoiceCreated($invoice);
            }

            return $invoice;
        }, $moveInInvoices);
        app(TenantAppNotificationService::class)->tenantAssigned($tenant);
        if ($invoice->wasRecentlyCreated) {
            app(TenantAppNotificationService::class)->invoiceCreated($invoice);
        }

        return redirect()
            ->route('admin.tenants.show', $tenant)
            ->with(
                'success',
                app(TenantEmailService::class)->tenantAssigned($tenant, $moveInInvoices)
                    ? 'Existing tenant account assigned to unit, invoice generated, and notified by email.'
                    : 'Existing tenant account assigned to unit and invoice generated. Email notification could not be sent; check mail logs.'
            );
    }

    public function show(Tenant $tenant)
    {
        $user = request()->user();
        abort_if($this->isLandlord($user) && $tenant->unit?->property?->landlord_id !== $user->landlordAccountId(), 403);

        $tenant->load(['user', 'unit.property', 'unit.invoices', 'unit.maintenanceRequests']);
        $allTenancies = Tenant::with(['unit.property'])
            ->where('user_id', $tenant->user_id)
            ->where('is_active', true)
            ->when(
                $this->isLandlord($user),
                fn ($q) => $q->whereHas('unit.property', fn ($property) => $property->where('landlord_id', $user->landlordAccountId()))
            )
            ->orderByDesc('move_in_date')
            ->get();

        $trustData = app(\App\Services\TenantTrustScoreService::class)->calculateScore($tenant->user);

        return view('admin.tenants.show', compact('tenant', 'allTenancies', 'trustData'));
    }

    public function trustCertificate(Tenant $tenant)
    {
        $user = request()->user();
        abort_if($this->isLandlord($user) && $tenant->unit?->property?->landlord_id !== $user->landlordAccountId(), 403);

        $trustData = app(\App\Services\TenantTrustScoreService::class)->calculateScore($tenant->user);
        return app(\App\Services\PdfService::class)->generateTrustScoreCertificate($tenant->user, $trustData);
    }

    public function leasePdf(Tenant $tenant)
    {
        $user = request()->user();
        abort_if($this->isLandlord($user) && $tenant->unit?->property?->landlord_id !== $user->landlordAccountId(), 403);

        return app(\App\Services\PdfService::class)->generateLeaseAgreement($tenant);
    }

    public function unassign(Request $request, Tenant $tenant)
    {
        $tenant->load('unit.property');
        abort_if(
            $this->isLandlord($request->user()) && $tenant->unit?->property?->landlord_id !== $request->user()->landlordAccountId(),
            403
        );

        if (! $tenant->is_active) {
            return back()->with('error', 'This tenant is already unassigned.');
        }

        $data = $request->validate([
            'move_out_date' => 'required|date',
            'reason' => 'nullable|string|max:500',
        ]);

        DB::transaction(function () use ($tenant, $data) {
            $tenant->update([
                'is_active' => false,
                'move_out_date' => $data['move_out_date'],
            ]);
            $tenant->unit()->update(['status' => 'AVAILABLE']);
        });

        $emailSent = app(TenantEmailService::class)->tenancyClosed($tenant->fresh(['user', 'unit.property']));

        return redirect()
            ->route('admin.tenants.index')
            ->with(
                'success',
                'Tenancy closed on '.Carbon::parse($data['move_out_date'])->format('d M Y').' and the unit was marked available.'
                .($emailSent ? ' Tenant was notified by email.' : ' Email notification could not be sent; check mail logs.')
            );
    }

    private function isLandlord(?User $user): bool
    {
        return $user?->role?->name === 'LANDLORD';
    }

    private function availableUnits(Request $request)
    {
        $user = $request->user();

        return Unit::with('property')
            ->whereDoesntHave('tenant', fn ($tenant) => $tenant->where('is_active', true))
            ->when($this->isLandlord($user), fn ($q) => $q->whereHas('property', fn ($property) => $property->where('landlord_id', $user->landlordAccountId())))
            ->orderBy('unit_number')
            ->get()
            ->sortBy(fn ($unit) => ($unit->property?->name ?? '').' '.$unit->unit_number);
    }

    private function assignableProperties(Request $request)
    {
        $user = $request->user();

        return Property::query()
            ->when($this->isLandlord($user), fn ($query) => $query->where('landlord_id', $user->landlordAccountId()))
            ->whereHas('units', fn ($units) => $units->whereDoesntHave(
                'tenant',
                fn ($tenant) => $tenant->where('is_active', true)
            ))
            ->orderBy('name')
            ->get();
    }

    private function unassignedTenantUsers(Request $request)
    {
        $user = $request->user();

        return User::with('role')
            ->whereHas('role', fn ($role) => $role->where('name', 'TENANT'))
            ->whereDoesntHave('tenancies', fn ($tenant) => $tenant->where('is_active', true))
            ->when($this->isLandlord($user), fn ($query) => $query->where(
                'tenant_owner_landlord_id',
                $user->landlordAccountId()
            ))
            ->when($request->search, fn ($query) => $query->where(function ($userQuery) use ($request) {
                $userQuery->where('name', 'like', "%{$request->search}%")
                    ->orWhere('email', 'like', "%{$request->search}%")
                    ->orWhere('phone_number', 'like', "%{$request->search}%");
            }))
            ->orderBy('name');
    }

    private function tenantUsersForAssignment(Request $request)
    {
        $user = $request->user();

        return User::with('role')
            ->whereHas('role', fn ($role) => $role->where('name', 'TENANT'))
            ->whereDoesntHave('tenancies', fn ($tenant) => $tenant->where('is_active', true))
            ->when($this->isLandlord($user), fn ($query) => $query->where(
                'tenant_owner_landlord_id',
                $user->landlordAccountId()
            ))
            ->when($request->search, fn ($query) => $query->where(function ($userQuery) use ($request) {
                $userQuery->where('name', 'like', "%{$request->search}%")
                    ->orWhere('email', 'like', "%{$request->search}%")
                    ->orWhere('phone_number', 'like', "%{$request->search}%");
            }))
            ->orderBy('name');
    }
}
