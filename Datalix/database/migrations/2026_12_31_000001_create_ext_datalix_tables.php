<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_datalix_machines', function (Blueprint $table): void {
            $table->id();
            // Stays when a service is deleted: something is still rented at Datalix then.
            $table->unsignedBigInteger('service_id')->index();
            $table->unsignedInteger('attempt');
            $table->string('kind', 20);
            $table->string('path', 160);
            $table->json('what');
            $table->string('external_id', 80)->unique();
            $table->string('datalix_id', 64)->nullable()->unique();
            $table->string('state', 20)->index();
            $table->string('note', 60)->nullable();
            $table->unsignedInteger('tries')->default(0);
            $table->boolean('held')->default(false);
            $table->boolean('wake')->default(false);
            $table->timestamp('seen_until')->nullable();
            $table->timestamp('sent_until')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['service_id', 'attempt']);
        });
        Schema::create('ext_datalix_kept', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->string('value', 80);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_datalix_machines');
        Schema::dropIfExists('ext_datalix_kept');
    }
};
