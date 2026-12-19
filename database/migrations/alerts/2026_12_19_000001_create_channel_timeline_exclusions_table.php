<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateChannelTimelineExclusionsTable extends Migration
{
    protected $connection = 'alerts';

    public function up()
    {
        Schema::connection($this->connection)->create('channel_timeline_exclusions', function (Blueprint $table) {
            $table->unsignedBigInteger('channel_id')->primary();
        });
    }

    public function down()
    {
        Schema::connection($this->connection)->dropIfExists('channel_timeline_exclusions');
    }
}
