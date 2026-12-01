<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mix_match_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('scope', 20);
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('approval_status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('suspension_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['seller_id', 'approval_status']);
            $table->index('category_id');
        });

        Schema::create('mix_match_offer_tiers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained('mix_match_offers')->cascadeOnDelete();
            $table->unsignedInteger('min_quantity');
            $table->decimal('discount_percent', 5, 2);
            $table->timestamps();

            $table->unique(['offer_id', 'min_quantity']);
        });

        Schema::create('mix_match_offer_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained('mix_match_offers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('mode', 10);
            $table->timestamps();

            $table->unique(['offer_id', 'product_id']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('mix_match_offer_id')->nullable()->constrained('mix_match_offers')->nullOnDelete();
            $table->decimal('mix_match_percent', 5, 2)->nullable();
        });

        Schema::table('return_request_items', function (Blueprint $table): void {
            $table->decimal('offer_adjustment', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('return_request_items', function (Blueprint $table): void {
            $table->dropColumn('offer_adjustment');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mix_match_offer_id');
            $table->dropColumn('mix_match_percent');
        });

        Schema::dropIfExists('mix_match_offer_products');
        Schema::dropIfExists('mix_match_offer_tiers');
        Schema::dropIfExists('mix_match_offers');
    }
};
