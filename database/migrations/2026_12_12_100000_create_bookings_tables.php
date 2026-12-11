<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service bookings made by signed-in customers in the mobile app.
 * A booking holds its units for a while, collects documents and a
 * signature (which creates the estimate, contract and invoice), and
 * becomes active once the invoice is paid.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('bookings')) {
            Schema::create('bookings', function (Blueprint $table) {
                $table->id();
                $table->string('reference', 30)->nullable()->unique();
                $table->unsignedBigInteger('customer_id');
                $table->unsignedBigInteger('contact_id');
                $table->unsignedBigInteger('warehouse_id');
                $table->string('type', 10);
                $table->decimal('space_needed_sqft', 10, 2)->nullable();
                $table->date('start_date');
                $table->unsignedInteger('billing_months');
                $table->unsignedBigInteger('term_length_id')->nullable();
                $table->json('extras')->nullable();
                $table->json('quote');
                $table->string('status', 30)->index();
                $table->timestamp('hold_expires_at')->nullable()->index();
                $table->string('idempotency_key', 100)->nullable();
                $table->unsignedBigInteger('estimate_id')->nullable();
                $table->unsignedBigInteger('contract_id')->nullable();
                $table->unsignedBigInteger('invoice_id')->nullable();
                $table->string('terms_version', 50)->nullable();
                $table->timestamp('terms_accepted_at')->nullable();
                $table->timestamp('open_ended_accepted_at')->nullable();
                $table->string('signature_image')->nullable();
                $table->timestamp('signed_at')->nullable();
                $table->string('payment_method', 20)->nullable();
                $table->timestamp('payment_started_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();

                $table->index('customer_id');
                $table->unique(['customer_id', 'idempotency_key']);
                $table->foreign('customer_id')->references('id')->on('customers');
            });
        }

        if (!Schema::hasTable('booking_units')) {
            Schema::create('booking_units', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('booking_id');
                $table->unsignedBigInteger('storage_unit_id');
                $table->decimal('monthly_price', 12, 2);
                $table->decimal('size_sqft', 10, 2)->nullable();
                $table->timestamp('released_at')->nullable();
                $table->timestamps();

                $table->index(['storage_unit_id', 'released_at']);
                $table->foreign('booking_id')->references('id')->on('bookings')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('booking_documents')) {
            Schema::create('booking_documents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('booking_id');
                $table->unsignedBigInteger('customer_id');
                $table->string('type', 30);
                $table->string('path');
                $table->string('file_name');
                $table->string('mime', 100)->nullable();
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->timestamps();

                $table->unique(['booking_id', 'type']);
                $table->index(['customer_id', 'type']);
                $table->foreign('booking_id')->references('id')->on('bookings')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('booking_documents');
        Schema::dropIfExists('booking_units');
        Schema::dropIfExists('bookings');
    }
};
