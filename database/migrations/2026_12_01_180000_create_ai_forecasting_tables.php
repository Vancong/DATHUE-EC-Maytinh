<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_demo_daily_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->date('sale_date');
            $table->unsignedInteger('quantity_sold')->default(0);
            $table->decimal('selling_price', 12, 2);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('discount_rate', 5, 4)->default(0);
            $table->boolean('is_promotion')->default(false);
            $table->string('data_source', 50)->default('demo_simulated');
            $table->timestamps();

            $table->unique(['product_id', 'sale_date']);
            $table->index('sale_date');
            $table->index('data_source');
        });

        Schema::create('ai_forecast_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('run_code', 50)->unique();
            $table->string('model_version', 64)->nullable();
            $table->string('model_algorithm', 50)->default('xgboost_regressor');
            $table->string('forecast_type', 30)->default('batch_forecast');
            $table->unsignedSmallInteger('forecast_days')->default(7);
            $table->string('training_data_source', 50)->default('demo_dataset');
            $table->date('data_start_date')->nullable();
            $table->date('data_end_date')->nullable();
            $table->unsignedInteger('total_records')->default(0);
            $table->unsignedInteger('total_products')->default(0);
            $table->string('status', 30)->default('pending');
            $table->json('metrics')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('training_started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['forecast_type', 'status', 'created_at']);
            $table->index('model_version');
        });

        Schema::create('ai_forecast_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('forecast_run_id')->constrained('ai_forecast_runs')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->date('forecast_date');
            $table->unsignedSmallInteger('horizon_day')->default(1);
            $table->decimal('predicted_quantity', 10, 2);
            $table->decimal('actual_quantity', 10, 2)->nullable();
            $table->decimal('lower_bound', 10, 2)->nullable();
            $table->decimal('upper_bound', 10, 2)->nullable();
            $table->string('confidence_note', 100)->nullable();
            $table->timestamps();

            $table->unique(['forecast_run_id', 'product_id', 'forecast_date'], 'ai_forecast_run_prod_date_uniq');
            $table->index(['product_id', 'forecast_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_forecast_results');
        Schema::dropIfExists('ai_forecast_runs');
        Schema::dropIfExists('ai_demo_daily_sales');
    }
};
