<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-delivery safeguards: how a self-delivered parcel was confirmed, the buyer reminder, an admin-extended
 * auto-confirm date, and one delivery request (buyer "didn't get it" / seller "buyer refused") waiting for admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sub_orders', function (Blueprint $table): void {
            $table->string('delivery_confirmed_by', 10)->nullable()->after('handover_confirmed_at');
            $table->timestamp('self_delivery_reminded_at')->nullable()->after('delivery_confirmed_by');
            $table->timestamp('auto_confirm_after')->nullable()->after('self_delivery_reminded_at');

            $table->string('delivery_request_type', 30)->nullable()->after('auto_confirm_after');
            $table->timestamp('delivery_request_at')->nullable()->after('delivery_request_type');
            $table->string('delivery_request_note', 500)->nullable()->after('delivery_request_at');
            $table->string('delivery_request_decision', 20)->nullable()->after('delivery_request_note');
            $table->timestamp('delivery_request_decided_at')->nullable()->after('delivery_request_decision');
            $table->foreignId('delivery_request_decided_by')->nullable()->after('delivery_request_decided_at')->constrained('users')->nullOnDelete();
            $table->string('delivery_request_decision_note', 500)->nullable()->after('delivery_request_decided_by');
        });
    }

    public function down(): void
    {
        Schema::table('sub_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('delivery_request_decided_by');
            $table->dropColumn([
                'delivery_confirmed_by',
                'self_delivery_reminded_at',
                'auto_confirm_after',
                'delivery_request_type',
                'delivery_request_at',
                'delivery_request_note',
                'delivery_request_decision',
                'delivery_request_decided_at',
                'delivery_request_decision_note',
            ]);
        });
    }
};
