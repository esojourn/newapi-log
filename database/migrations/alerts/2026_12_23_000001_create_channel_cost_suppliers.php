<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateChannelCostSuppliers extends Migration
{
    protected $connection = 'alerts';

    public function up()
    {
        $schema = Schema::connection($this->connection);
        $schema->create('channel_cost_suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('prefix')->unique();
            $table->json('included_ids');
            $table->json('excluded_ids');
            $table->json('mappings')->nullable();
            $table->timestamps();
        });

        $schema->create('channel_cost_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('channel_cost_suppliers');
            $table->timestamp('window_start_at');
            $table->timestamp('window_end_at');
            $table->string('file_name');
            $table->json('unassigned');
            $table->timestamps();
            $table->unique(['supplier_id', 'window_start_at', 'window_end_at'], 'cost_supplier_window');
        });

        $schema->table('channel_cost_records', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_bill_id')->nullable()->index();
        });
    }

    public function down()
    {
        $schema = Schema::connection($this->connection);
        $schema->table('channel_cost_records', function (Blueprint $table) {
            $table->dropIndex(['supplier_bill_id']);
        });
        // Laravel 8 的 SQLite dropColumn 依赖未安装的 doctrine/dbal。
        DB::connection($this->connection)->statement('ALTER TABLE channel_cost_records DROP COLUMN supplier_bill_id');
        $schema->dropIfExists('channel_cost_bills');
        $schema->dropIfExists('channel_cost_suppliers');
    }
}
