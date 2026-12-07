<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddMultipliersToChannelCosts extends Migration
{
    protected $connection = 'alerts';

    public function up()
    {
        Schema::connection($this->connection)->create('channel_cost_multipliers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('channel_id')->unique();
            $table->decimal('upstream_multiplier', 10, 4)->default(1);
            $table->timestamps();
        });

        Schema::connection($this->connection)->table('channel_cost_records', function (Blueprint $table) {
            $table->decimal('local_multiplier', 10, 4)->default(1);
            $table->decimal('upstream_raw_cost', 14, 4)->nullable();
            $table->decimal('upstream_multiplier', 10, 4)->default(1);
        });
    }

    public function down()
    {
        Schema::connection($this->connection)->table('channel_cost_records', function (Blueprint $table) {
            $table->dropColumn([
                'local_multiplier',
                'upstream_raw_cost',
                'upstream_multiplier',
            ]);
        });

        Schema::connection($this->connection)->dropIfExists('channel_cost_multipliers');
    }
}
