<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateChannelCostRecordsTable extends Migration
{
    protected $connection = 'alerts';

    public function up()
    {
        Schema::connection($this->connection)->create('channel_cost_records', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('channel_id');
            $table->string('channel_name');
            $table->string('model_name');
            $table->timestamp('queried_at');
            $table->unsignedSmallInteger('window_days')->default(7);
            $table->timestamp('window_start_at');
            $table->timestamp('window_end_at');
            $table->decimal('upstream_cost', 14, 4);
            $table->string('source', 20)->default('manual');
            $table->unsignedInteger('upstream_request_count')->nullable();
            $table->unsignedBigInteger('upstream_tokens')->nullable();
            $table->unsignedBigInteger('local_quota')->default(0);
            $table->decimal('local_cost', 14, 4)->default(0);
            $table->unsignedInteger('request_count')->default(0);
            $table->unsignedBigInteger('total_tokens')->default(0);
            $table->unsignedBigInteger('cache_tokens')->default(0);
            $table->unsignedBigInteger('total_input_tokens')->default(0);
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['channel_id', 'model_name', 'queried_at'], 'ccr_channel_model_queried_idx');
            $table->index(['model_name', 'queried_at'], 'ccr_model_queried_idx');
            $table->index('queried_at', 'ccr_queried_at_idx');
        });
    }

    public function down()
    {
        Schema::connection($this->connection)->dropIfExists('channel_cost_records');
    }
}
