<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('maintenance_request_id')->constrained('maintenance_requests')->cascadeOnDelete();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('description');
            $table->timestamps();
        });

        Schema::create('maintenance_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('maintenance_request_id')->constrained('maintenance_requests')->cascadeOnDelete();
            $table->string('path');
            $table->timestamps();
        });

        Schema::create('inspection_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('property_inspection_id')->constrained('property_inspections')->cascadeOnDelete();
            $table->string('path');
            $table->timestamps();
        });

        Schema::table('property_inspections', function (Blueprint $table) {
            $table->string('tenant_response', 20)->nullable();
            $table->text('tenant_response_note')->nullable();
            $table->timestamp('tenant_responded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('property_inspections', function (Blueprint $table) {
            $table->dropColumn(['tenant_response', 'tenant_response_note', 'tenant_responded_at']);
        });
        Schema::dropIfExists('inspection_photos');
        Schema::dropIfExists('maintenance_photos');
        Schema::dropIfExists('maintenance_events');
    }
};
