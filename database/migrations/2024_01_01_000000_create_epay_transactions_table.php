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
            $table->string('merchant', 64)->nullable()->index(); // whose account is paid; null is the application's own
            $table->string('provider', 32)->index();        // implementation, e.g. "cybersource"
            $table->string('mode', 16)->nullable();         // sandbox | live
            $table->string('reference', 64)->unique();      // one per payment attempt
            $table->string('provider_reference', 128)->nullable()->index();
            $table->string('settlement_transaction_id', 128)->nullable()->index();
            $table->unsignedBigInteger('amount');           // paisa
            $table->unsignedBigInteger('fee')->nullable();
            $table->unsignedBigInteger('net_amount')->nullable(); // paid out to you, from the settlement file
            $table->unsignedBigInteger('refunded_amount')->default(0); // running total, paisa
            $table->char('currency', 3)->default('NPR');
            $table->string('instrument', 64)->nullable();
            $table->string('status', 32);
            $table->text('description')->nullable();
            $table->json('customer')->nullable();
            $table->json('meta')->nullable();
            $table->json('request_payload')->nullable();
            $table->json('callback_payload')->nullable();
            $table->json('verify_payload')->nullable();
            $table->text('failure_reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_recheck_at')->nullable();
            $table->timestamp('expires_at')->nullable();    // payment link / QR expiry
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->ulid('payment_link_id')->nullable()->index();
            $this->payable($table);
            $table->timestamps();

            $table->index(['status', 'next_recheck_at']);
        });

        Schema::create('epay_payment_links', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 32)->unique();
            $table->unsignedBigInteger('amount');           // paisa
            $table->char('currency', 3)->default('NPR');
            $table->text('description')->nullable();
            $table->string('merchant', 64)->nullable();
            $this->payable($table);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create(config('epay.persistence.refunds_table', 'epay_refunds'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('transaction_id')
                ->constrained(config('epay.persistence.table', 'epay_transactions'))
                ->restrictOnDelete();
            $table->string('provider_reference', 128)->nullable()->index(); // refund id issued by the provider
            $table->unsignedBigInteger('amount');           // paisa
            $table->char('currency', 3)->default('NPR');
            $table->string('status', 32)->default('pending')->index(); // pending | completed | failed
            $table->text('reason')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });

        $transactions = config('epay.persistence.table', 'epay_transactions');

        Schema::create('epay_status_history', function (Blueprint $table) use ($transactions) {
            $table->ulid('id')->primary();
            $table->foreignUlid('transaction_id')->constrained($transactions)->cascadeOnDelete();
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->string('source', 32);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['transaction_id', 'created_at']);
        });

        Schema::create('epay_webhooks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('dedup_key', 64)->unique();
            $table->string('driver', 32);
            $table->string('reference', 64)->nullable();
            $table->text('raw_body');
            $table->json('headers')->nullable();
            $table->string('status', 32)->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('epay_payment_links');
        Schema::dropIfExists('epay_webhooks');
        Schema::dropIfExists('epay_status_history');
        Schema::dropIfExists(config('epay.persistence.refunds_table', 'epay_refunds'));
        Schema::dropIfExists(config('epay.persistence.table', 'epay_transactions'));
    }

    private function payable(Blueprint $table): void
    {
        match (config('epay.persistence.payable_key_type')) {
            'int' => $table->nullableNumericMorphs('payable'),
            'uuid' => $table->nullableUuidMorphs('payable'),
            'ulid' => $table->nullableUlidMorphs('payable'),
            default => $table->nullableMorphs('payable'), // follows Schema::defaultMorphKeyType()
        };
    }
};
