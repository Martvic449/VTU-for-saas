<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('integration_test_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('provider_id')->constrained()->cascadeOnDelete();
            $table->string('environment', 16);
            $table->string('test_type', 48);
            $table->string('resource', 100)->nullable();
            $table->string('outcome', 16)->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('item_count')->default(0);
            $table->string('message', 500)->nullable();
            $table->timestamps();
            $table->index(['provider_id', 'environment', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_test_runs');
    }
};
