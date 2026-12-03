<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyInspection;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RentalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_maintenance_activity_and_private_photo_access(): void
    {
        Storage::fake('local');
        [$landlord, $tenant, $unit] = $this->rental();
        $otherTenant = $this->user('TENANT');
        $otherLandlord = $this->user('LANDLORD');
        $caretaker = $this->user('CARETAKER');

        $created = $this->actingAs($tenant)->postJson('/api/web/maintenance', [
            'title' => 'Leaking sink', 'description' => 'The sink is leaking.', 'priority' => 'HIGH',
        ])->assertCreated()->json();
        $id = $created['id'];
        $this->assertSame('Request submitted.', $created['events'][0]['description']);

        $photo = $this->actingAs($tenant)->postJson("/api/web/maintenance/{$id}/photos", [
            'file' => UploadedFile::fake()->image('sink.jpg'),
        ])->assertCreated()->json();
        $photoPath = \App\Models\MaintenancePhoto::findOrFail($photo['id'])->path;
        $this->actingAs($otherTenant)->get("/api/web/maintenance/{$id}/photos/{$photo['id']}")->assertForbidden();
        $this->actingAs($otherLandlord)->get("/api/web/maintenance/{$id}/photos/{$photo['id']}")->assertForbidden();
        $this->actingAs($landlord)->get("/api/web/maintenance/{$id}/photos/{$photo['id']}")->assertOk();

        $this->actingAs($landlord)->patchJson("/api/web/maintenance/{$id}", ['status' => 'IN_PROGRESS'])->assertOk();
        $this->assertDatabaseHas('maintenance_events', ['maintenance_request_id' => $id, 'description' => 'Status changed to in progress.']);
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'MAINTENANCE']);
        $this->actingAs($tenant)->getJson('/api/web/maintenance')->assertJsonFragment(['description' => 'Status changed to in progress.']);
        $this->actingAs($caretaker)->getJson('/api/web/maintenance')->assertJsonCount(0);
        $this->actingAs($caretaker)->getJson("/api/web/maintenance/{$id}")->assertForbidden();
        $this->actingAs($landlord)->patchJson("/api/web/maintenance/{$id}", ['status' => 'IN_PROGRESS'])->assertOk();
        $this->assertSame(2, \App\Models\MaintenanceEvent::where('maintenance_request_id', $id)->count());
        $this->actingAs($landlord)->patchJson("/api/web/maintenance/{$id}", ['assigned_to_id' => $caretaker->id])->assertOk();
        $this->actingAs($caretaker)->getJson('/api/web/maintenance')->assertJsonCount(1);
        $this->actingAs($caretaker)->get("/api/web/maintenance/{$id}/photos/{$photo['id']}")->assertOk();
        $this->actingAs($landlord)->deleteJson("/api/web/maintenance/{$id}")->assertNoContent();
        Storage::disk('local')->assertMissing($photoPath);
    }

    public function test_tenant_can_dispute_only_their_own_inspection_once(): void
    {
        Storage::fake('local');
        [$landlord, $tenant, $unit] = $this->rental();
        $other = $this->user('TENANT');
        $inspection = PropertyInspection::create([
            'property_id' => $unit->property_id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'type' => 'MOVE_IN', 'status' => 'COMPLETED', 'inspection_date' => '2026-12-01',
            'inspector_name' => 'Manager', 'checklist_data' => [['item_name' => 'Walls', 'condition' => 'FAIR']],
        ]);
        Storage::disk('local')->put('inspection-photos/test.jpg', 'private image');
        $photo = $inspection->photos()->create(['path' => 'inspection-photos/test.jpg']);
        $uri = "/api/web/inspections/{$inspection->id}";

        $this->actingAs($other)->getJson('/api/web/inspections')->assertJsonCount(0);
        $this->actingAs($other)->postJson("{$uri}/response", ['response' => 'ACCEPTED'])->assertForbidden();
        $this->actingAs($other)->get("{$uri}/photos/{$photo->id}")->assertForbidden();
        $this->actingAs($tenant)->get("{$uri}/photos/{$photo->id}")->assertOk();
        $this->actingAs($tenant)->postJson("{$uri}/response", ['response' => 'DISPUTED'])->assertUnprocessable();
        $this->actingAs($tenant)->postJson("{$uri}/response", [
            'response' => 'DISPUTED', 'note' => 'The wall was already damaged.',
        ])->assertOk()->assertJsonPath('tenant_response', 'DISPUTED');
        $this->actingAs($tenant)->postJson("{$uri}/response", ['response' => 'ACCEPTED'])->assertStatus(409);
        $this->assertDatabaseHas('property_inspections', ['id' => $inspection->id, 'tenant_response' => 'DISPUTED']);
        $this->assertDatabaseHas('notifications', ['user_id' => $landlord->id, 'type' => 'INSPECTION']);

        $certificate = view('pdf.inspection-certificate', ['inspection' => $inspection->fresh()->load(['property.landlord', 'unit', 'tenant'])])->render();
        $this->assertStringContainsString('Disputed', $certificate);
        $this->assertStringNotContainsString('Tenant confirms key handover', $certificate);
    }

    public function test_inspection_creation_checks_property_and_persists_private_photos(): void
    {
        Storage::fake('local');
        [$landlord, $tenant, $unit] = $this->rental();
        $admin = $this->user('ADMIN');
        $admin->update(['first_name' => 'Ready', 'last_name' => 'Admin', 'phone_number' => '254712345678']);
        $otherProperty = Property::create([
            'landlord_id' => $landlord->id, 'name' => 'Other Apartments',
            'address_line' => 'Other Road', 'city' => 'Nairobi',
        ]);
        $data = [
            'property_id' => $otherProperty->id, 'unit_id' => $unit->id, 'type' => 'MOVE_IN',
            'inspection_date' => '2026-12-01', 'inspector_name' => 'Manager',
        ];
        $this->actingAs($admin)->post(route('admin.inspections.store'), $data)->assertStatus(422);
        $this->assertDatabaseCount('property_inspections', 0);

        $data['property_id'] = $unit->property_id;
        $data['photos'] = [UploadedFile::fake()->image('room.jpg')];
        $this->actingAs($admin)->post(route('admin.inspections.store'), $data)->assertRedirect();
        $inspection = PropertyInspection::with('photos')->firstOrFail();
        $this->assertSame($tenant->id, $inspection->tenant_id);
        $this->assertCount(1, $inspection->photos);
        Storage::disk('local')->assertExists($inspection->photos->first()->path);
        $this->actingAs($tenant)->getJson('/api/web/inspections')->assertJsonPath('0.photos.0.id', $inspection->photos->first()->id);
        $this->actingAs($tenant)->postJson("/api/web/inspections/{$inspection->id}/response", ['response' => 'ACCEPTED'])
            ->assertOk()->assertJsonPath('tenant_response', 'ACCEPTED');

        Tenant::where('unit_id', $unit->id)->update(['is_active' => false, 'move_out_date' => '2026-12-02']);
        $data['type'] = 'MOVE_OUT';
        $data['tenant_id'] = $tenant->id;
        unset($data['photos']);
        $this->actingAs($admin)->post(route('admin.inspections.store'), $data)->assertRedirect();
        $this->assertDatabaseHas('property_inspections', ['unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'type' => 'MOVE_OUT']);
    }

    private function rental(): array
    {
        $landlord = $this->user('LANDLORD');
        $tenant = $this->user('TENANT');
        $property = Property::create([
            'landlord_id' => $landlord->id, 'name' => 'Apartments',
            'address_line' => 'Test Road', 'city' => 'Nairobi',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'unit_number' => 'A1', 'rent_amount' => 10000, 'status' => 'OCCUPIED',
        ]);
        Tenant::create(['user_id' => $tenant->id, 'unit_id' => $unit->id, 'move_in_date' => '2026-01-01', 'is_active' => true]);
        return [$landlord, $tenant, $unit];
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => $role])->id,
            'is_active' => true,
        ]);
    }
}
