<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sub_orders', function (Blueprint $table): void {
            $table->timestamp('recall_requested_at')->nullable();
            $table->foreignId('recall_requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recall_reason', 255)->nullable();
            $table->timestamp('recall_closed_at')->nullable();
            $table->string('recall_outcome', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sub_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('recall_requested_by_user_id');
            $table->dropColumn(['recall_requested_at', 'recall_reason', 'recall_closed_at', 'recall_outcome']);
        });
    }
};
