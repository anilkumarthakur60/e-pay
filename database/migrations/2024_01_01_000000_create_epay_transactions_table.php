<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection()
    {
        return config('epay.persistence.connection');
    }

    public function up(): void
    {
        Schema::create(config('epay.persistence.table', 'epay_transactions'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('driver', 32)->index();          // instance name, e.g. "nicasia"
            $table->string('provider', 32)->index();        // implementation, e.g. "cybersource"
            $table->string('reference', 64)->unique();
            $table->string('provider_reference', 128)->nullable()->index();
            $table->unsignedBigInteger('amount');           // paisa
            $table->unsignedBigInteger('fee')->nullable();
            $table->char('currency', 3)->default('NPR');
            $table->string('status', 32)->index();
            $table->string('description')->nullable();
            $table->json('customer')->nullable();
            $table->json('meta')->nullable();
            $table->json('request_payload')->nullable();
            $table->json('callback_payload')->nullable();
            $table->json('verify_payload')->nullable();
            $table->string('failure_reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_recheck_at')->nullable()->index();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->nullableMorphs('payable');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('epay.persistence.table', 'epay_transactions'));
    }
};
