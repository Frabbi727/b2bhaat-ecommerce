<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Mix & Match tier ladder the buyer bought under, so returns re-tier against it even after the seller edits
     * the offer's tiers.
     */
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->json('mix_match_tiers')->nullable()->after('mix_match_percent');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('mix_match_tiers');
        });
    }
};
