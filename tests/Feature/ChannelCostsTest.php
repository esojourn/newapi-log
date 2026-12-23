<?php

namespace Tests\Feature;

use App\Models\ChannelCostBill;
use App\Models\ChannelCostMultiplier;
use App\Models\ChannelCostRecord;
use App\Models\ChannelCostSupplier;
use App\Support\Quota;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChannelCostsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 独立内存连接模拟外部只读 NewAPI 库，绝不触碰真实配置连接。
        config([
            'database.connections.cost_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'app.timezone' => 'Asia/Shanghai',
        ]);
        DB::setDefaultConnection('cost_test');
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:30:00', 'Asia/Shanghai'));

        $pdo = DB::connection('cost_test')->getPdo();
        $pdo->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));
        $pdo->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value, 1);

        Schema::connection('cost_test')->create('logs', function (Blueprint $table) {
            $table->increments('id');
            $table->bigInteger('created_at');
            $table->string('token_name')->default('tester');
            $table->string('model_name');
            $table->integer('channel_id')->default(0);
            $table->integer('prompt_tokens')->default(0);
            $table->integer('completion_tokens')->default(0);
            $table->bigInteger('quota')->default(0);
            $table->text('other')->nullable();
        });

        Schema::connection('cost_test')->create('channels', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('name');
            $table->bigInteger('priority')->nullable()->default(0);
            $table->integer('weight')->nullable()->default(0);
            $table->string('key')->default('sk-upstream-super-secret');
        });

        Artisan::call('migrate', [
            '--database' => 'alerts',
            '--path' => 'database/migrations/alerts',
            '--force' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('cost_test');
        DB::purge('alerts');

        parent::tearDown();
    }

    public function test_guests_and_api_key_users_cannot_access_channel_costs(): void
    {
        config(['app.admin_password' => 'top-secret-admin-pass']);
        DB::table('channels')->insert(['id' => 1, 'name' => 'AlphaRelay']);

        // 预先写入一条记录，用于验证未鉴权用户既无法操作已存在记录，也无法通过 404/302 差异探测记录 ID
        $existing = ChannelCostRecord::create([
            'channel_id' => 1,
            'channel_name' => 'AlphaRelay',
            'model_name' => 'claude-sonnet-4',
            'queried_at' => Carbon::parse('2026-12-07 10:00:00', 'Asia/Shanghai'),
            'window_days' => 7,
            'window_start_at' => Carbon::parse('2026-11-30 10:00:00', 'Asia/Shanghai'),
            'window_end_at' => Carbon::parse('2026-12-07 10:00:00', 'Asia/Shanghai'),
            'upstream_cost' => 10.5,
        ]);

        // 1. 路由表守护：ChannelCostController 的全部路由必须挂在 admin 中间件下
        $controllerRoutes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains((string) $route->getActionName(), 'ChannelCostController@'));
        $this->assertGreaterThanOrEqual(10, $controllerRoutes->count());
        foreach ($controllerRoutes as $route) {
            $this->assertContains('admin', $route->gatherMiddleware(), '路由缺少 admin 中间件: ' . $route->uri());
        }

        $assertAllBlocked = function () use ($existing): void {
            $this->get('/admin/channel-costs')->assertRedirect('/admin/login');
            $this->getJson('/admin/channel-costs/preview?channel_id=1&queried_at=2026-12-07')->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs', [
                'channel_id' => 1,
                'queried_at' => '2026-12-07',
                'model_name' => 'claude-sonnet-4',
                'upstream_cost' => '10.5',
            ])->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/csv-preview', ['channel_id' => 1])->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/suppliers')->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/suppliers/1/preview')->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/suppliers/1/import')->assertRedirect('/admin/login');
            $this->delete('/admin/channel-costs/bills/1')->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/batch-preview', ['channel_id' => 1])->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/import', ['channel_id' => 1])->assertRedirect('/admin/login');
            $this->postJson('/admin/channel-costs/channel-multiplier', [
                'channel_id' => 1,
                'upstream_multiplier' => '0.5',
            ])->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/channel-multipliers', [
                'multipliers' => [1 => '0.5'],
            ])->assertRedirect('/admin/login');
            $this->post("/admin/channel-costs/{$existing->id}/recalculate")->assertRedirect('/admin/login');
            $this->post('/admin/channel-costs/999999/recalculate')->assertRedirect('/admin/login');
            $this->delete("/admin/channel-costs/{$existing->id}")->assertRedirect('/admin/login');
            $this->delete('/admin/channel-costs/999999')->assertRedirect('/admin/login');
        };

        // 2. 未登录游客：全部接口拦截到 /admin/login
        $assertAllBlocked();

        // 3. 普通 API Key 登录用户：全部接口拦截到 /admin/login
        $this->withSession(['user_api_key' => 'sk-user-token', 'user_token_name' => 'normal-user']);
        $assertAllBlocked();

        // 4. 伪造 admin_remember cookie：同样拦截到 /admin/login
        $this->flushSession();
        $this->withCookie('admin_remember', 'forged-invalid-hmac-token')
            ->get('/admin/channel-costs')
            ->assertRedirect('/admin/login');

        // 5. 面向普通用户的页面绝不暴露渠道成本入口
        $this->get('/')
            ->assertOk()
            ->assertDontSee('/admin/channel-costs')
            ->assertDontSee('渠道成本');
        $this->get('/admin/login')
            ->assertOk()
            ->assertDontSee('/admin/channel-costs')
            ->assertDontSee('渠道成本');

        // 未被修改或删除
        $this->assertSame(1, ChannelCostRecord::count());
        $this->assertEquals(10.5, $existing->fresh()->upstream_cost);
    }

    public function test_date_only_query_covers_seven_full_calendar_days(): void
    {
        DB::table('channels')->insert(['id' => 1, 'name' => 'Relay-A']);

        // 2026-12-07 对应 7 个完整自然日：[2026-12-01 00:00:00, 2026-12-08 00:00:00)
        $this->insertLog('2026-11-30 23:59:59', 1, 'gpt-5', 500000, 1000, 100); // 窗口前，排除
        $this->insertLog('2026-12-01 00:00:00', 1, 'gpt-5', 2500000, 400000, 100000); // $5.00
        $this->insertLog('2026-12-07 12:00:00', 1, 'gpt-5', 2500000, 400000, 100000); // $5.00
        $this->insertLog('2026-12-08 00:00:00', 1, 'gpt-5', 500000, 1000, 100); // 右边界不含，排除

        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 1,
                'queried_at' => '2026-12-07',
                'model_name' => 'gpt-5',
                'upstream_cost' => '7.50',
                'note' => '自然日 7 天账单',
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $record = ChannelCostRecord::firstOrFail();
        $this->assertSame('2026-12-01 00:00:00', $record->window_start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 00:00:00', $record->window_end_at->format('Y-m-d H:i:s'));
        $this->assertSame(7, $record->window_days);
        $this->assertSame(2, $record->request_count);
        // 原始 quota 合计 5,000,000（基础 $10.00）按 ×3 折算为 $30.00，全局 Quota::toAmount 不受影响
        $this->assertEquals(10.0, Quota::toAmount(5000000));
        $this->assertEquals(3.0, $record->local_multiplier);
        $this->assertEquals(30.0, $record->local_cost);
        $this->assertEquals(7.5, $record->upstream_raw_cost);
        $this->assertEquals(1.0, $record->upstream_multiplier);
        $this->assertEquals(7.5, $record->upstream_cost);
        $this->assertSame(1000000, $record->total_tokens);

        $metrics = $record->metrics();
        $this->assertEquals(22.5, $metrics['profit']);
        $this->assertEquals(75.0, $metrics['profit_rate']);
        $this->assertEquals(25.0, $metrics['cost_ratio']);
        $this->assertEquals(30.0, $metrics['local_unit_cost']);
        $this->assertEquals(7.5, $metrics['upstream_unit_cost']);
    }

    public function test_datetime_query_covers_exact_rolling_seven_days_and_excludes_other_channels_models(): void
    {
        DB::table('channels')->insert([
            ['id' => 1, 'name' => 'Relay-A', 'priority' => 10, 'weight' => 5],
            ['id' => 2, 'name' => 'Relay-B', 'priority' => 5, 'weight' => 1],
        ]);

        // 2026-12-07T12:00 对应 [2026-11-30 12:00:00, 2026-12-07 12:00:00)
        $this->insertLog('2026-11-30 11:59:59', 1, 'model-x', 500000, 1000, 100); // 早 1 秒，排除
        $this->insertLog('2026-11-30 12:00:00', 1, 'model-x', 5000000, 1000000, 200000, [
            'cache_tokens' => 600000,
            'cache_creation_tokens' => 100000,
            'cache_ratio' => 0.1,
            'model_ratio' => 1,
        ]); // $10.00，OpenAI 语义：prompt 含缓存 => 总输入 1,000,000，总 token 1,200,000
        $this->insertLog('2026-12-07 11:59:59', 1, 'model-x', 5000000, 600000, 200000, [
            'cache_tokens' => 200000,
            'cache_ratio' => 0.1,
            'model_ratio' => 1,
        ]); // $10.00，总输入 600,000，总 token 800,000
        $this->insertLog('2026-12-07 12:00:00', 1, 'model-x', 500000, 1000, 100); // 右边界不含，排除
        $this->insertLog('2026-12-05 10:00:00', 2, 'model-x', 9000000, 100000, 10000); // 其他渠道，排除
        $this->insertLog('2026-12-05 10:00:00', 1, 'model-y', 9000000, 100000, 10000); // 其他模型，排除

        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 1,
                'queried_at' => '2026-12-07T12:00',
                'model_name' => 'model-x',
                'upstream_cost' => '12.00',
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $record = ChannelCostRecord::firstOrFail();
        $this->assertSame('2026-11-30 12:00:00', $record->window_start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 12:00:00', $record->window_end_at->format('Y-m-d H:i:s'));
        $this->assertSame(2, $record->request_count);
        $this->assertEquals(60.0, $record->local_cost);
        $this->assertSame(2000000, $record->total_tokens);
        $this->assertSame(800000, $record->cache_tokens);
        $this->assertSame(1600000, $record->total_input_tokens);

        $metrics = $record->metrics();
        $this->assertEquals(48.0, $metrics['profit']);
        $this->assertEquals(80.0, $metrics['profit_rate']);
        $this->assertEquals(20.0, $metrics['cost_ratio']);
        $this->assertEquals(30.0, $metrics['local_unit_cost']);
        $this->assertEquals(6.0, $metrics['upstream_unit_cost']);
        $this->assertEquals(50.0, $metrics['cache_hit_rate']);
    }

    public function test_comparison_board_ranks_channels_by_latest_unit_cost_and_hides_channel_keys(): void
    {
        DB::table('channels')->insert([
            ['id' => 1, 'name' => '贵渠道', 'priority' => 20, 'weight' => 1, 'key' => 'sk-secret-alpha'],
            ['id' => 2, 'name' => '省钱渠道', 'priority' => 10, 'weight' => 1, 'key' => 'sk-secret-beta'],
        ]);

        // 渠道 1 两条历史记录（旧的成本低、新的成本高，横向对比应只取最新的）
        ChannelCostRecord::create([
            'channel_id' => 1,
            'channel_name' => '贵渠道',
            'model_name' => 'claude-sonnet',
            'queried_at' => '2026-11-30 10:00:00',
            'window_days' => 7,
            'window_start_at' => '2026-11-23 10:00:00',
            'window_end_at' => '2026-11-30 10:00:00',
            'upstream_cost' => 4.0,
            'local_quota' => 5000000,
            'local_cost' => 10.0,
            'request_count' => 10,
            'total_tokens' => 1000000,
        ]);
        ChannelCostRecord::create([
            'channel_id' => 1,
            'channel_name' => '贵渠道',
            'model_name' => 'claude-sonnet',
            'queried_at' => '2026-12-07 10:00:00',
            'window_days' => 7,
            'window_start_at' => '2026-11-30 10:00:00',
            'window_end_at' => '2026-12-07 10:00:00',
            'upstream_cost' => 9.0,
            'local_quota' => 5000000,
            'local_cost' => 10.0,
            'request_count' => 12,
            'total_tokens' => 1000000,
        ]);
        // 渠道 2 最新记录：上游单位成本 $5/1M、利润率 50%
        ChannelCostRecord::create([
            'channel_id' => 2,
            'channel_name' => '省钱渠道',
            'model_name' => 'claude-sonnet',
            'queried_at' => '2026-12-07 10:00:00',
            'window_days' => 7,
            'window_start_at' => '2026-11-30 10:00:00',
            'window_end_at' => '2026-12-07 10:00:00',
            'upstream_cost' => 5.0,
            'local_quota' => 5000000,
            'local_cost' => 10.0,
            'request_count' => 15,
            'total_tokens' => 1000000,
        ]);

        $response = $this->withSession(['admin_authenticated' => true])
            ->get('/admin/channel-costs?model_name=claude-sonnet');

        $response->assertOk()
            ->assertSee('省钱渠道')
            ->assertSee('贵渠道')
            ->assertDontSee('sk-secret-alpha', false)
            ->assertDontSee('sk-secret-beta', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $rows = $response->viewData('comparisonRows');
        $this->assertCount(2, $rows);
        $this->assertSame(2, $rows[0]['channel_id']);
        $this->assertTrue($rows[0]['is_lowest_unit_cost']);
        $this->assertTrue($rows[0]['is_highest_profit_rate']);
        $this->assertSame(1, $rows[1]['channel_id']);
        $this->assertFalse($rows[1]['is_lowest_unit_cost']);
        $this->assertEquals(9.0, $rows[1]['upstream_cost']);

        $summary = $response->viewData('summary');
        $this->assertSame(2, $summary['pair_count']);
        $this->assertSame(3, $summary['record_count']);
        $this->assertEquals(20.0, $summary['total_local_cost']);
        $this->assertEquals(14.0, $summary['total_upstream_cost']);
        $this->assertEquals(30.0, $summary['profit_rate']);

        $trend = $response->viewData('trend');
        $this->assertSame(['2026-11-30 10:00', '2026-12-07 10:00'], $trend['labels']);
        $this->assertCount(2, $trend['series']);
    }

    public function test_preview_returns_channel_models_and_live_metrics(): void
    {
        DB::table('channels')->insert(['id' => 3, 'name' => 'Relay-C']);
        $this->insertLog('2026-12-06 08:00:00', 3, 'model-big', 5000000, 800000, 200000); // $10
        $this->insertLog('2026-12-06 09:00:00', 3, 'model-small', 1000000, 100000, 50000); // $2

        $response = $this->withSession(['admin_authenticated' => true])
            ->getJson('/admin/channel-costs/preview?channel_id=3&queried_at=2026-12-07T12:00&model_name=model-big&upstream_cost=6');

        $response->assertOk()
            ->assertJsonPath('channel_models.0.model_name', 'model-big')
            ->assertJsonPath('channel_models.0.local_cost', 30)
            ->assertJsonPath('channel_models.1.model_name', 'model-small')
            ->assertJsonPath('channel_models.1.local_cost', 6)
            ->assertJsonPath('local_multiplier', 3)
            ->assertJsonPath('channel_multiplier', 1)
            ->assertJsonPath('usage.local_cost', 30)
            ->assertJsonPath('usage.total_tokens', 1000000)
            ->assertJsonPath('metrics.profit', 24)
            ->assertJsonPath('metrics.profit_rate', 80)
            ->assertJsonPath('metrics.upstream_unit_cost', 6);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // 非法日期返回 422
        $this->withSession(['admin_authenticated' => true])
            ->getJson('/admin/channel-costs/preview?channel_id=3&queried_at=2026-02-31')
            ->assertStatus(422);
    }

    public function test_recalculate_and_destroy_work_as_expected(): void
    {
        DB::table('channels')->insert(['id' => 4, 'name' => 'Relay-D']);
        $this->insertLog('2026-12-05 10:00:00', 4, 'model-z', 2500000, 400000, 100000); // $5

        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 4,
                'queried_at' => '2026-12-07T12:00',
                'model_name' => 'model-z',
                'upstream_cost' => '8.00',
            ])->assertRedirect('/admin/channel-costs');

        $record = ChannelCostRecord::firstOrFail();
        $this->assertEquals(15.0, $record->local_cost);

        // 补入日志后重算
        $this->insertLog('2026-12-06 10:00:00', 4, 'model-z', 2500000, 400000, 100000); // 基础 +$5 => ×3 共 $30
        $this->withSession(['admin_authenticated' => true])
            ->post("/admin/channel-costs/{$record->id}/recalculate")
            ->assertRedirect('/admin/channel-costs');

        $record->refresh();
        $this->assertEquals(30.0, $record->local_cost);
        $this->assertSame(2, $record->request_count);
        $this->assertEquals(73.33, $record->metrics()['profit_rate']);

        // 删除
        $this->withSession(['admin_authenticated' => true])
            ->delete("/admin/channel-costs/{$record->id}")
            ->assertRedirect('/admin/channel-costs');

        $this->assertSame(0, ChannelCostRecord::count());
    }

    public function test_validation_and_zero_local_spend_edge_cases(): void
    {
        DB::table('channels')->insert(['id' => 5, 'name' => 'Relay-E']);

        // 不存在的渠道、负数金额、未来日期均应校验失败
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 999,
                'queried_at' => '2026-12-09',
                'model_name' => 'model-e',
                'upstream_cost' => '-5',
            ])
            ->assertSessionHasErrors(['channel_id', 'queried_at', 'upstream_cost']);

        // 我方同期 0 消耗时不出现除零错误
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 5,
                'queried_at' => '2026-12-07T10:00',
                'model_name' => 'model-empty',
                'upstream_cost' => '12.34',
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $record = ChannelCostRecord::firstOrFail();
        $metrics = $record->metrics();
        $this->assertEquals(0.0, $record->local_cost);
        $this->assertEquals(-12.34, $metrics['profit']);
        $this->assertNull($metrics['profit_rate']);
        $this->assertNull($metrics['cost_ratio']);
        $this->assertNull($metrics['upstream_unit_cost']);
    }

    public function test_csv_preview_parses_bom_multi_api_key_and_matches_local_usage(): void
    {
        DB::table('channels')->insert(['id' => 10, 'name' => 'Relay-CSV']);

        $this->insertLog('2026-12-01 10:00:00', 10, 'claude-opus-5-5', 5000000, 100000, 50000, [
            'usage_semantic' => 'anthropic',
            'cache_tokens' => 800000,
            'cache_creation_tokens' => 50000,
        ]); // $10.00, total_tokens = 1,000,000
        $this->insertLog('2026-12-07 11:30:00', 10, 'gemini-4-neon', 2500000, 300000, 200000); // $5.00

        $csvContent = "\xEF\xBB\xBF" . implode("\n", [
            'Time,API Key Name,Model,Reasoning Effort,Inbound Endpoint,IP Address,Type,Billing Mode,Input Tokens,Output Tokens,Cache Read Tokens,Cache Creation Tokens,Rate Multiplier,Billed Cost,Original Cost,First Token (ms),Duration (ms)',
            '2026-12-01T09:40:30.384554+08:00,pik-default,claude-opus-5-5,,/v1/messages,1.1.1.1,normal,balance,1000,500,8000,200,0.65,3.250000,5.000000,500,2000',
            '2026-12-03T12:15:00+08:00,pik-default,claude-opus-5-5,,/v1/messages,1.1.1.1,normal,balance,2000,500,4000,300,0.65,4.750000,7.307692,400,1500',
            '2026-12-07T11:59:19.899395+08:00,gemini,gemini-4-neon,,/v1/chat,2.2.2.2,normal,balance,5000,1000,0,0,1.0,2.100000,2.100000,300,1000',
        ]);

        $file = UploadedFile::fake()->createWithContent('usage_2026-12-01_to_2026-12-07.csv', $csvContent);

        $response = $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/csv-preview', [
                'channel_id' => 10,
                'csv_file' => $file,
            ], ['Accept' => 'application/json']);

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $payload = $response->json();
        $this->assertSame('usage_2026-12-01_to_2026-12-07.csv', $payload['parsed']['file_name']);
        $this->assertSame(3, $payload['parsed']['row_count']);
        $this->assertSame(0, $payload['parsed']['skipped_rows']);
        $this->assertEquals(10.1, $payload['parsed']['total_billed_cost']);
        $this->assertTrue($payload['parsed']['has_original_cost']);
        $this->assertSame('2026-12-01 09:40:00', $payload['parsed']['suggested_window']['start']);
        $this->assertSame('2026-12-07 12:00:00', $payload['parsed']['suggested_window']['end']);
        $this->assertSame('csv_rows', $payload['parsed']['suggested_window']['source']);
        $this->assertCount(2, $payload['parsed']['api_keys']);
        $this->assertSame('pik-default', $payload['parsed']['api_keys'][0]['name']);
        $this->assertEquals(8.0, $payload['parsed']['api_keys'][0]['billed_cost']);

        $this->assertEquals(30.0, $payload['local_usage_by_model']['claude-opus-5-5']['local_cost']);
        $this->assertSame(1000000, $payload['local_usage_by_model']['claude-opus-5-5']['total_tokens']);
        $this->assertEquals(15.0, $payload['local_usage_by_model']['gemini-4-neon']['local_cost']);
        $this->assertEquals(3.0, $payload['local_multiplier']);
        $this->assertEquals(1.0, $payload['channel_multiplier']);
    }

    public function test_csv_preview_rejects_invalid_headers_and_non_csv_files(): void
    {
        DB::table('channels')->insert(['id' => 11, 'name' => 'Relay-Invalid']);

        $badHeaderCsv = UploadedFile::fake()->createWithContent('bad.csv', "Foo,Bar\n1,2\n");
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/csv-preview', [
                'channel_id' => 11,
                'csv_file' => $badHeaderCsv,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['csv_file']);

        $wrongExt = UploadedFile::fake()->createWithContent('malware.exe', "Model,Billed Cost\ngpt-5,1.0\n");
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/csv-preview', [
                'channel_id' => 11,
                'csv_file' => $wrongExt,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['csv_file']);
    }

    public function test_batch_preview_refreshes_local_usage_and_existing_flags(): void
    {
        DB::table('channels')->insert(['id' => 12, 'name' => 'Relay-Batch']);
        $this->insertLog('2026-12-02 10:00:00', 12, 'claude-sonnet-5-5', 4000000, 200000, 50000); // $8.00

        ChannelCostRecord::create([
            'channel_id' => 12,
            'channel_name' => 'Relay-Batch',
            'model_name' => 'claude-sonnet-5-5',
            'queried_at' => Carbon::parse('2026-12-07 12:00:00', 'Asia/Shanghai'),
            'window_days' => 7,
            'window_start_at' => Carbon::parse('2026-12-01 09:00:00', 'Asia/Shanghai'),
            'window_end_at' => Carbon::parse('2026-12-07 12:00:00', 'Asia/Shanghai'),
            'upstream_cost' => 5.0,
            'source' => ChannelCostRecord::SOURCE_CSV,
        ]);

        $response = $this->withSession(['admin_authenticated' => true])
            ->postJson('/admin/channel-costs/batch-preview', [
                'channel_id' => 12,
                'window_start_at' => '2026-12-01T09:00',
                'window_end_at' => '2026-12-07T12:00',
                'model_names' => ['claude-sonnet-5-5', 'unmatched-model'],
            ]);

        $response->assertOk();
        $data = $response->json();
        $this->assertEquals(24.0, $data['local_usage_by_model']['claude-sonnet-5-5']['local_cost']);
        $this->assertEquals(0.0, $data['local_usage_by_model']['unmatched-model']['local_cost']);
        $this->assertArrayHasKey('claude-sonnet-5-5', $data['existing_models']);
        $this->assertArrayNotHasKey('unmatched-model', $data['existing_models']);
    }

    public function test_csv_import_merges_same_target_model_recomputes_local_and_handles_duplicate_modes(): void
    {
        DB::table('channels')->insert(['id' => 13, 'name' => 'Relay-Import']);

        $this->insertLog('2026-12-02 15:00:00', 13, 'claude-opus-5-5', 10000000, 200000, 100000, [
            'usage_semantic' => 'anthropic',
            'cache_tokens' => 600000,
            'cache_creation_tokens' => 100000,
        ]); // $20.00, 1,000,000 tokens
        $this->insertLog('2026-12-04 18:00:00', 13, 'gemini-4-neon', 5000000, 400000, 100000); // $10.00

        // 1. 首次导入：两条条目映射到同一我方模型 claude-opus-5-5，应自动合并；我方消费由服务端重算
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/import', [
                'channel_id' => 13,
                'window_start_at' => '2026-12-01T09:40',
                'window_end_at' => '2026-12-07T12:00',
                'duplicate_mode' => 'update',
                'note' => 'CSV 导入：usage_2026-12-01_to_2026-12-07.csv',
                'items' => [
                    [
                        'model_name' => 'claude-opus-5-5',
                        'upstream_cost' => '8.2500',
                        'upstream_request_count' => 120,
                        'upstream_tokens' => 450000,
                    ],
                    [
                        'model_name' => 'claude-opus-5-5',
                        'upstream_cost' => '3.7500',
                        'upstream_request_count' => 80,
                        'upstream_tokens' => 300000,
                    ],
                    [
                        'model_name' => 'gemini-4-neon',
                        'upstream_cost' => '6.0000',
                        'upstream_request_count' => 50,
                        'upstream_tokens' => 500000,
                    ],
                ],
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $this->assertSame(2, ChannelCostRecord::count());

        $opus = ChannelCostRecord::where('model_name', 'claude-opus-5-5')->firstOrFail();
        $this->assertSame(ChannelCostRecord::SOURCE_CSV, $opus->source);
        $this->assertEquals(12.0, $opus->upstream_cost);
        $this->assertSame(200, $opus->upstream_request_count);
        $this->assertSame(750000, $opus->upstream_tokens);
        $this->assertEquals(60.0, $opus->local_cost);
        $this->assertEquals(3.0, $opus->local_multiplier);
        $this->assertSame(1000000, $opus->total_tokens);
        $this->assertEquals(80.0, $opus->metrics()['profit_rate']);

        // 2. duplicate_mode = skip：同窗口已有记录保持原值不变
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/import', [
                'channel_id' => 13,
                'window_start_at' => '2026-12-01T09:40',
                'window_end_at' => '2026-12-07T12:00',
                'duplicate_mode' => 'skip',
                'items' => [
                    ['model_name' => 'claude-opus-5-5', 'upstream_cost' => '99.0000'],
                ],
            ])
            ->assertRedirect('/admin/channel-costs');

        $this->assertSame(2, ChannelCostRecord::count());
        $this->assertEquals(12.0, $opus->fresh()->upstream_cost);

        // 3. duplicate_mode = update：覆盖同窗口已有记录，不重复建行
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/import', [
                'channel_id' => 13,
                'window_start_at' => '2026-12-01T09:40',
                'window_end_at' => '2026-12-07T12:00',
                'duplicate_mode' => 'update',
                'items' => [
                    ['model_name' => 'claude-opus-5-5', 'upstream_cost' => '14.0000', 'upstream_request_count' => 210],
                ],
            ])
            ->assertRedirect('/admin/channel-costs');

        $this->assertSame(2, ChannelCostRecord::count());
        $this->assertEquals(14.0, $opus->fresh()->upstream_cost);
        $this->assertSame(210, $opus->fresh()->upstream_request_count);

        // 4. duplicate_mode = create：保留历史并新增一行
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/import', [
                'channel_id' => 13,
                'window_start_at' => '2026-12-01T09:40',
                'window_end_at' => '2026-12-07T12:00',
                'duplicate_mode' => 'create',
                'items' => [
                    ['model_name' => 'claude-opus-5-5', 'upstream_cost' => '15.0000'],
                ],
            ])
            ->assertRedirect('/admin/channel-costs');

        $this->assertSame(3, ChannelCostRecord::count());

        // 页面渲染包含 CSV 标记且不泄露上游密钥
        $page = $this->withSession(['admin_authenticated' => true])->get('/admin/channel-costs');
        $page->assertOk()
            ->assertSee('CSV')
            ->assertSee('Relay-Import')
            ->assertDontSee('sk-upstream-super-secret');
    }

    public function test_channel_multipliers_persist_independently_and_apply_to_manual_and_csv_flows(): void
    {
        DB::table('channels')->insert([
            ['id' => 21, 'name' => 'Relay-Half'],
            ['id' => 22, 'name' => 'Relay-Double'],
        ]);
        $this->insertLog('2026-12-06 10:00:00', 21, 'gpt-5', 5000000, 400000, 100000); // 基础 $10 => ×3 $30
        $this->insertLog('2026-12-06 11:00:00', 22, 'gpt-5', 5000000, 400000, 100000); // 基础 $10 => ×3 $30

        // 1. 单独保存渠道 21 的倍率为 0.5（JSON 接口）
        $this->withSession(['admin_authenticated' => true])
            ->postJson('/admin/channel-costs/channel-multiplier', [
                'channel_id' => 21,
                'upstream_multiplier' => 0.5,
            ])
            ->assertOk()
            ->assertJsonPath('channel_id', 21)
            ->assertJsonPath('upstream_multiplier', 0.5);

        $this->assertEquals(0.5, ChannelCostMultiplier::where('channel_id', 21)->value('upstream_multiplier'));

        // 2. 批量保存多个渠道不同倍率（渠道 21=0.6，渠道 22=1.5）
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/channel-multipliers', [
                'multipliers' => [
                    21 => '0.6',
                    22 => '1.5',
                ],
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $this->assertEquals(0.6, ChannelCostMultiplier::where('channel_id', 21)->value('upstream_multiplier'));
        $this->assertEquals(1.5, ChannelCostMultiplier::where('channel_id', 22)->value('upstream_multiplier'));

        // 3. 首页与预览接口自动带出各渠道持久化的倍率
        $page = $this->withSession(['admin_authenticated' => true])->get('/admin/channel-costs');
        $page->assertOk();
        $multiplierMap = $page->viewData('channelMultiplierMap');
        $this->assertEquals(0.6, $multiplierMap[21]);
        $this->assertEquals(1.5, $multiplierMap[22]);

        $this->withSession(['admin_authenticated' => true])
            ->getJson('/admin/channel-costs/preview?channel_id=21&queried_at=2026-12-07T12:00&model_name=gpt-5&upstream_cost=20')
            ->assertOk()
            ->assertJsonPath('channel_multiplier', 0.6)
            ->assertJsonPath('effective_upstream_cost', 12)
            ->assertJsonPath('usage.local_cost', 30)
            ->assertJsonPath('metrics.profit', 18)
            ->assertJsonPath('metrics.profit_rate', 60);

        // 4. 手工录入不传 upstream_multiplier 时自动沿用数据库保存的 0.6
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 21,
                'queried_at' => '2026-12-07T12:00',
                'model_name' => 'gpt-5',
                'upstream_cost' => '20.00',
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $rec21 = ChannelCostRecord::where('channel_id', 21)->firstOrFail();
        $this->assertEquals(20.0, $rec21->upstream_raw_cost);
        $this->assertEquals(0.6, $rec21->upstream_multiplier);
        $this->assertEquals(12.0, $rec21->upstream_cost);
        $this->assertEquals(30.0, $rec21->local_cost);

        // 5. 手工录入传入新倍率 1.25 时覆盖并持久化渠道 22 的倍率
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs', [
                'channel_id' => 22,
                'queried_at' => '2026-12-07T12:00',
                'model_name' => 'gpt-5',
                'upstream_cost' => '10.00',
                'upstream_multiplier' => '1.25',
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $rec22 = ChannelCostRecord::where('channel_id', 22)->firstOrFail();
        $this->assertEquals(10.0, $rec22->upstream_raw_cost);
        $this->assertEquals(1.25, $rec22->upstream_multiplier);
        $this->assertEquals(12.5, $rec22->upstream_cost);
        $this->assertEquals(1.25, ChannelCostMultiplier::where('channel_id', 22)->value('upstream_multiplier'));

        // 6. CSV 批量导入使用 upstream_raw_cost + upstream_multiplier，由服务端折算并持久化倍率（不重复相乘）
        $this->withSession(['admin_authenticated' => true])
            ->post('/admin/channel-costs/import', [
                'channel_id' => 21,
                'window_start_at' => '2026-12-01T00:00',
                'window_end_at' => '2026-12-07T12:00',
                'upstream_multiplier' => '0.4',
                'duplicate_mode' => 'create',
                'items' => [
                    [
                        'model_name' => 'gpt-5',
                        'upstream_raw_cost' => '15.0000',
                    ],
                    [
                        'model_name' => 'gpt-5',
                        'upstream_raw_cost' => '5.0000',
                    ],
                ],
            ])
            ->assertRedirect('/admin/channel-costs')
            ->assertSessionHasNoErrors();

        $csvRec = ChannelCostRecord::where('channel_id', 21)
            ->where('source', ChannelCostRecord::SOURCE_CSV)
            ->firstOrFail();
        $this->assertEquals(20.0, $csvRec->upstream_raw_cost);
        $this->assertEquals(0.4, $csvRec->upstream_multiplier);
        $this->assertEquals(8.0, $csvRec->upstream_cost);
        $this->assertEquals(30.0, $csvRec->local_cost);
        $this->assertEquals(0.4, ChannelCostMultiplier::where('channel_id', 21)->value('upstream_multiplier'));
    }

    public function test_recalculate_upgrades_legacy_local_multiplier_and_reapplies_channel_multiplier_idempotently(): void
    {
        DB::table('channels')->insert(['id' => 25, 'name' => 'Relay-Legacy']);
        $this->insertLog('2026-12-05 10:00:00', 25, 'claude-sonnet', 5000000, 400000, 100000); // 基础 $10 => ×3 $30

        // 模拟升级前按 ×1 录入且无 upstream_raw_cost 的旧记录
        $legacy = ChannelCostRecord::create([
            'channel_id' => 25,
            'channel_name' => 'Relay-Legacy',
            'model_name' => 'claude-sonnet',
            'queried_at' => Carbon::parse('2026-12-07 12:00:00', 'Asia/Shanghai'),
            'window_days' => 7,
            'window_start_at' => Carbon::parse('2026-11-30 12:00:00', 'Asia/Shanghai'),
            'window_end_at' => Carbon::parse('2026-12-07 12:00:00', 'Asia/Shanghai'),
            'upstream_cost' => 20.0,
            'local_quota' => 5000000,
            'local_multiplier' => 1.0,
            'local_cost' => 10.0,
            'request_count' => 1,
            'total_tokens' => 500000,
        ]);

        // 配置渠道 25 的倍率为 0.75
        ChannelCostMultiplier::create([
            'channel_id' => 25,
            'upstream_multiplier' => 0.75,
        ]);

        // 第一次重算：我方升级为 ×3 ($30)，上游基于原值 20 × 0.75 = $15，并记录 upstream_raw_cost = 20
        $this->withSession(['admin_authenticated' => true])
            ->post("/admin/channel-costs/{$legacy->id}/recalculate")
            ->assertRedirect('/admin/channel-costs');

        $legacy->refresh();
        $this->assertEquals(3.0, $legacy->local_multiplier);
        $this->assertEquals(30.0, $legacy->local_cost);
        $this->assertEquals(20.0, $legacy->upstream_raw_cost);
        $this->assertEquals(0.75, $legacy->upstream_multiplier);
        $this->assertEquals(15.0, $legacy->upstream_cost);

        // 第二次重算：幂等，不会再次乘以 0.75 变成 11.25
        $this->withSession(['admin_authenticated' => true])
            ->post("/admin/channel-costs/{$legacy->id}/recalculate")
            ->assertRedirect('/admin/channel-costs');

        $legacy->refresh();
        $this->assertEquals(20.0, $legacy->upstream_raw_cost);
        $this->assertEquals(15.0, $legacy->upstream_cost);
        $this->assertEquals(30.0, $legacy->local_cost);
    }

    public function test_csv_preview_supports_modelproxy_daily_utc_summary_format_and_clamps_today_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 17:30:00', 'Asia/Shanghai'));

        try {
            DB::table('channels')->insert(['id' => 30, 'name' => 'Relay-ModelProxy']);

            // 属于 UTC 2026-11-30 23:59:59，不应计入 2026-12-01(UTC) 起算的窗口
            $this->insertLog('2026-12-01 07:59:59', 30, 'claude-opus-5-5', 5000000, 10000, 5000);
            // 属于 UTC 2026-12-01 00:00:00，应计入：基础 $10 => ×3 $30
            $this->insertLog('2026-12-01 08:00:00', 30, 'claude-opus-5-5', 5000000, 100000, 50000);
            // 属于 UTC 2026-12-07 09:00:00，应计入：基础 $5 => ×3 $15
            $this->insertLog('2026-12-07 17:00:00', 30, 'claude-opus-5', 2500000, 40000, 10000);

            $csvContent = implode("\n", [
                'date_utc,model,requests,input_tokens,cache_read_tokens,cache_write_tokens,output_tokens,cost_usd',
                '2026-12-07,claude-opus-5,18,36,1746064,320651,10730,0.526792',
                '2026-12-07,claude-opus-5-5,59,30370,4238698,1594787,84318,1.434939',
                '2026-12-04,claude-opus-5,255,46406,19643136,2036946,422767,5.272918',
                '2026-12-03,claude-opus-5-5,1458,1265395,118273127,8914458,2071529,15.501761',
                '2026-12-01,claude-opus-5-5,74,35710,0,0,30562,0.056606',
            ]);

            $file = UploadedFile::fake()->createWithContent('modelproxy-usage-personal-30d.csv', $csvContent);

            $response = $this->withSession(['admin_authenticated' => true])
                ->post('/admin/channel-costs/csv-preview', [
                    'channel_id' => 30,
                    'csv_file' => $file,
                ], ['Accept' => 'application/json']);

            $response->assertOk();
            $payload = $response->json();
            $parsed = $payload['parsed'];

            $this->assertSame('modelproxy-usage-personal-30d.csv', $parsed['file_name']);
            $this->assertSame(5, $parsed['row_count']);
            $this->assertSame(1864, $parsed['request_count']);
            $this->assertTrue($parsed['has_request_count']);
            $this->assertFalse($parsed['has_original_cost']);
            $this->assertSame([], $parsed['api_keys']);
            $this->assertSame([
                'min' => '2026-12-01',
                'max' => '2026-12-07',
                'timezone' => 'UTC',
            ], $parsed['date_range']);
            $this->assertSame('csv_dates_utc', $parsed['suggested_window']['source']);
            $this->assertSame('2026-12-01 08:00:00', $parsed['suggested_window']['start']);
            $this->assertSame('2026-12-07 17:31:00', $parsed['suggested_window']['end']);

            $groupsByModel = [];
            foreach ($parsed['groups'] as $g) {
                $groupsByModel[$g['csv_model']] = $g;
            }
            $this->assertSame(3, $groupsByModel['claude-opus-5-5']['row_count']);
            $this->assertSame(1591, $groupsByModel['claude-opus-5-5']['request_count']);
            $this->assertEquals(16.993306, $groupsByModel['claude-opus-5-5']['billed_cost']);
            $this->assertSame(136538954, $groupsByModel['claude-opus-5-5']['upstream_tokens']);
            $this->assertSame(2, $groupsByModel['claude-opus-5']['row_count']);
            $this->assertSame(273, $groupsByModel['claude-opus-5']['request_count']);
            $this->assertEquals(5.79971, $groupsByModel['claude-opus-5']['billed_cost']);

            // 我方同期消费只计入 08:00:00 起算的日志，未包含 07:59:59
            $this->assertEquals(30.0, $payload['local_usage_by_model']['claude-opus-5-5']['local_cost']);
            $this->assertEquals(15.0, $payload['local_usage_by_model']['claude-opus-5']['local_cost']);

            // 用推荐窗口直接提交批量导入，验证不触发「晚于今日末尾」且 upstream_request_count 为真实请求数
            $this->withSession(['admin_authenticated' => true])
                ->post('/admin/channel-costs/import', [
                    'channel_id' => 30,
                    'window_start_at' => $parsed['suggested_window']['start_input'],
                    'window_end_at' => $parsed['suggested_window']['end_input'],
                    'upstream_multiplier' => '1',
                    'duplicate_mode' => 'update',
                    'note' => 'CSV 导入：modelproxy-usage-personal-30d.csv',
                    'items' => [
                        [
                            'model_name' => 'claude-opus-5-5',
                            'upstream_raw_cost' => '16.993306',
                            'upstream_request_count' => 1591,
                            'upstream_tokens' => 136538954,
                        ],
                    ],
                ])
                ->assertRedirect('/admin/channel-costs')
                ->assertSessionHasNoErrors();

            $rec = ChannelCostRecord::where('channel_id', 30)
                ->where('model_name', 'claude-opus-5-5')
                ->firstOrFail();
            $this->assertSame(1591, $rec->upstream_request_count);
            $this->assertSame(136538954, $rec->upstream_tokens);
            $this->assertEquals(16.9933, $rec->upstream_cost);
            $this->assertEquals(30.0, $rec->local_cost);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_csv_preview_uses_full_utc_day_end_for_past_daily_summary_dates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Shanghai'));

        try {
            DB::table('channels')->insert(['id' => 31, 'name' => 'Relay-ModelProxy-Past']);

            // UTC 2026-12-04 23:30:00 (= Asia/Shanghai 2026-12-05 07:30:00)，应计入
            $this->insertLog('2026-12-05 07:30:00', 31, 'claude-sonnet-5-5', 1000000, 10000, 2000); // 基础 $2 => ×3 $6
            // UTC 2026-12-05 00:00:00 (= Asia/Shanghai 2026-12-05 08:00:00)，刚好落在窗口右边界外，不计入
            $this->insertLog('2026-12-05 08:00:00', 31, 'claude-sonnet-5-5', 2000000, 20000, 4000);

            $csvContent = implode("\n", [
                'date_utc,model,requests,input_tokens,cache_read_tokens,cache_write_tokens,output_tokens,cost_usd',
                '2026-12-04,claude-sonnet-5-5,38,778584,67603,67654,313117,0.411009',
                '2026-12-01,claude-sonnet-5-5,10,100000,0,0,20000,0.100000',
            ]);

            $file = UploadedFile::fake()->createWithContent('modelproxy-past.csv', $csvContent);

            $response = $this->withSession(['admin_authenticated' => true])
                ->post('/admin/channel-costs/csv-preview', [
                    'channel_id' => 31,
                    'csv_file' => $file,
                ], ['Accept' => 'application/json']);

            $response->assertOk();
            $payload = $response->json();

            $this->assertSame('2026-12-01 08:00:00', $payload['parsed']['suggested_window']['start']);
            $this->assertSame('2026-12-05 08:00:00', $payload['parsed']['suggested_window']['end']);
            $this->assertSame(4, $payload['parsed']['suggested_window']['days']);
            $this->assertEquals(6.0, $payload['local_usage_by_model']['claude-sonnet-5-5']['local_cost']);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function supplierFixture(): string
    {
        DB::table('channels')->insert([
            ['id' => 1, 'name' => 'pik-default'],
            ['id' => 2, 'name' => 'pik-op5'],
            ['id' => 3, 'name' => 'pik-excluded'],
            ['id' => 4, 'name' => 'extra'],
            ['id' => 5, 'name' => 'WW-other'],
        ]);
        $response = $this->withSession(['admin_authenticated' => true])
            ->postJson('/admin/channel-costs/suppliers', [
                'name' => 'PIK', 'prefix' => 'PIK-', 'channel_ids' => [1, 2, 4],
            ])->assertOk()->assertDontSee('mappings');

        return '/admin/channel-costs/suppliers/' . $response->json('supplier.id');
    }

    private function supplierPost(string $path, string $rows, ?array $choices = null, array $extra = [])
    {
        $csv = "Time,API Key Name,Model,Billed Cost,Rate Multiplier,Original Cost\n" . $rows;
        $input = ['csv_file' => UploadedFile::fake()->createWithContent('bill.csv', $csv)];
        if ($choices !== null) {
            $input += [
                'choices' => json_encode($choices),
                'window_start_at' => '2026-12-01T00:00',
                'window_end_at' => '2026-12-07T12:00',
                'remember' => '1',
            ];
        }

        return $this->post($path . ($choices === null ? '/preview' : '/import'), $extra + $input, ['Accept' => 'application/json']);
    }

    public function test_supplier_preview_limits_candidates_and_recommends_without_assigning(): void
    {
        $path = $this->supplierFixture();
        DB::table('channels')->insert(['id' => 6, 'name' => 'PiK-new']);
        $this->insertLog('2026-12-02 12:00', 1, 'shared', 1000, 1, 1);
        $this->insertLog('2026-12-02 12:00', 2, 'shared', 1000, 1, 1);
        $this->insertLog('2026-12-02 12:00', 3, 'only', 1000, 1, 1);
        $this->insertLog('2026-12-02 12:00', 4, 'only', 1000, 1, 1);
        $rows = implode("\n", [
            '2026-12-01T00:00,pik-default,shared,4',
            '2026-12-02T10:00,unknown,shared,3',
            '2026-12-03T10:00,alt,only,2',
            '2026-12-03T10:00,,none,1',
        ]);
        $response = $this->supplierPost($path, $rows)->assertOk()
            ->assertJsonPath('parsed.groups.0.channel_id', 1)
            ->assertJsonPath('parsed.groups.1.channel_id', null)
            ->assertJsonPath('parsed.groups.1.suggested_id', null)
            ->assertJsonPath('parsed.groups.2.suggested_id', 4)
            ->assertJsonPath('parsed.groups.2.channel_id', null)
            ->assertJsonPath('parsed.groups.3.channel_id', null)
            ->assertDontSee('sk-upstream-super-secret');
        $this->assertSame([1, 2, 4, 6], array_column($response->json('channels'), 'id'));
        $this->assertCount(3, $response->json('usage'));
        $this->assertSame(0, ChannelCostBill::count());
        $this->postJson('/admin/channel-costs/suppliers', [
            'name' => 'WW', 'prefix' => 'ww-', 'channel_ids' => [4, 5],
        ])->assertStatus(422);
        $this->supplierPost($path, '2026-12-01,sk-test-should-not-persist,m,1')
            ->assertStatus(422)->assertDontSee('sk-test-should-not-persist');
    }

    public function test_supplier_bill_separates_same_model_merges_aliases_and_remembers_mappings(): void
    {
        $path = $this->supplierFixture();
        ChannelCostMultiplier::create(['channel_id' => 1, 'upstream_multiplier' => 0.5]);
        ChannelCostMultiplier::create(['channel_id' => 2, 'upstream_multiplier' => 1.2]);
        $this->insertLog('2026-12-01 00:00', 1, 'local', 1000000, 3, 5);
        $this->insertLog('2026-12-02 09:00', 2, 'local', 2000000, 10, 20);
        $this->insertLog('2026-12-07 12:00', 2, 'local', 9000000, 1, 1);
        $rows = implode("\n", [
            '2026-12-02,pik-default,shared,5,1.5,3.33',
            '2026-12-02,alias,shared,3,1.1,2.73',
            '2026-12-02,alias,other,1,1,1',
        ]);
        $choices = [
            ['key' => 'pik-default', 'model' => 'shared', 'channel_id' => 2, 'target_model' => 'local'],
            ['key' => 'alias', 'model' => 'shared', 'channel_id' => 1, 'key_channel_id' => 1, 'target_model' => 'local'],
            ['key' => 'alias', 'model' => 'other', 'channel_id' => 2, 'key_channel_id' => 1, 'target_model' => 'local'],
        ];
        $billId = $this->supplierPost($path, $rows, $choices, ['upstream_multiplier' => 9, 'local_cost' => 999])
            ->assertOk()->json('bill_id');
        $records = ChannelCostRecord::all()->keyBy('channel_id');
        $this->assertCount(2, $records);
        $this->assertEquals(1.5, $records[1]->upstream_cost);
        $this->assertEquals(7.2, $records[2]->upstream_cost);
        $this->assertEquals(12, $records[2]->local_cost);
        $this->assertSame(1, $records[2]->request_count);
        $this->assertSame(2, $records[2]->upstream_request_count);
        $this->assertEquals($billId, $records[2]->supplier_bill_id);
        $this->supplierPost($path, $rows . "\n2026-12-02,alias,new,0.5")
            ->assertOk()->assertJsonPath('parsed.groups.0.channel_id', 2)
            ->assertJsonPath('parsed.groups.0.target_model', 'local')
            ->assertJsonPath('parsed.groups.2.channel_id', 2)
            ->assertJsonPath('parsed.groups.3.channel_id', 1);
        $reports = $this->get('/admin/channel-costs')->assertOk()->assertSee('供应商利润汇总')
            ->assertSee('查看整单')->assertDontSee('sk-upstream-super-secret')->viewData('supplierReports');
        $this->assertEquals(9.3, $reports[1]['totals']['profit']);
        $this->assertEquals(51.67, $reports[1]['totals']['profit_rate']);

        $this->postJson('/admin/channel-costs/suppliers', [
            'id' => 1, 'name' => 'PIK', 'prefix' => 'pik-', 'channel_ids' => [1, 4],
        ])->assertOk();
        $this->supplierPost($path, $rows)->assertOk()->assertJsonPath('parsed.groups.0.channel_id', null)
            ->assertJsonPath('parsed.groups.0.match', '原渠道已失效');
    }

    public function test_supplier_unassigned_costs_and_confirmed_replacement_do_not_touch_other_records(): void
    {
        $path = $this->supplierFixture();
        $rows = "2026-12-02,pik-default,model,3\n2026-12-02,unmatched,other,1.5";
        $choices = [
            ['key' => 'pik-default', 'model' => 'model', 'channel_id' => 1, 'target_model' => 'model'],
            ['key' => 'unmatched', 'model' => 'other', 'channel_id' => null, 'target_model' => 'other'],
        ];
        $id = $this->supplierPost($path, $rows, $choices)->assertOk()->json('bill_id');
        $this->assertCount(1, ChannelCostRecord::all());
        $this->delete('/admin/channel-costs/' . ChannelCostRecord::first()->id)->assertSessionHasErrors('bill');
        $this->assertSame(1, ChannelCostRecord::count());
        $reports = $this->get('/admin/channel-costs')->assertOk()->assertSee('unmatched')->viewData('supplierReports');
        $this->assertNull($reports[1]['totals']['profit']);
        $this->assertEquals(4.5, $reports[1]['totals']['upstream']);

        $this->post('/admin/channel-costs/import', [
            'channel_id' => 1, 'window_start_at' => '2026-12-01T00:00', 'window_end_at' => '2026-12-07T12:00',
            'items' => [['model_name' => 'model', 'upstream_raw_cost' => 9]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, ChannelCostRecord::count());
        $this->supplierPost($path, $rows, null, [
            'window_start_at' => '2026-12-01T00:00', 'window_end_at' => '2026-12-07T12:00',
        ])->assertJsonPath('existing_bill_id', $id);
        $choices[0]['channel_id'] = 2;
        $choices[1]['channel_id'] = 4;
        $this->supplierPost($path, $rows, $choices)->assertStatus(422);
        $newId = $this->supplierPost($path, $rows, $choices, ['replace_bill_id' => $id])->assertOk()->json('bill_id');
        $this->assertNotEquals($newId, $id);
        $this->assertCount(1, ChannelCostBill::all());
        $this->assertSame([], ChannelCostBill::first()->unassigned);
        $this->assertSame(3, ChannelCostRecord::count());
        $this->assertSame(0, ChannelCostRecord::where('supplier_bill_id', $id)->count());
        $this->delete('/admin/channel-costs/bills/' . $newId)->assertRedirect('/admin/channel-costs');
        $this->assertSame(1, ChannelCostRecord::count());
        $this->assertEquals(9, ChannelCostRecord::first()->upstream_cost);
    }

    public function test_supplier_import_validates_full_scope_and_preserves_bill_precision(): void
    {
        $path = $this->supplierFixture();
        $rows = "2026-12-02,shared,a,0.12345678\n2026-12-02,shared,b,0.12345678";
        $choices = [
            ['key' => 'shared', 'model' => 'a', 'channel_id' => 1, 'target_model' => 'a'],
            ['key' => 'shared', 'model' => 'b', 'channel_id' => 5, 'target_model' => 'b'],
        ];
        $this->supplierPost($path, $rows, $choices)->assertStatus(422);
        $this->supplierPost($path, $rows, [$choices[0]])->assertStatus(422);
        $this->assertSame(0, ChannelCostBill::count());
        $this->assertSame(0, ChannelCostRecord::count());
        $this->assertNull(ChannelCostSupplier::first()->mappings);

        $choices[1]['channel_id'] = 2;
        $choices[1]['multiplier'] = 2;
        $this->supplierPost($path, $rows, $choices)->assertStatus(422);
        $choices[1]['multiplier'] = 1;
        $this->supplierPost($path, $rows, $choices, ['remember' => '0'])->assertOk();
        $this->assertNull(ChannelCostSupplier::first()->mappings);
        $record = ChannelCostRecord::first();
        $this->post('/admin/channel-costs/' . $record->id . '/recalculate')->assertSessionHasNoErrors();
        $this->assertEquals(0.12345678, $record->fresh()->upstream_cost);
        $report = $this->get('/admin/channel-costs')->assertOk()->viewData('supplierReports')[1];
        $this->assertEquals(0.2469, $report['totals']['upstream']);
    }

    public function test_supplier_bills_are_scoped_by_supplier_and_window_even_when_all_rows_are_unassigned(): void
    {
        $path = $this->supplierFixture();
        $secondId = $this->postJson('/admin/channel-costs/suppliers', [
            'name' => 'WW', 'prefix' => 'ww-', 'channel_ids' => [5],
        ])->assertOk()->json('supplier.id');
        $second = '/admin/channel-costs/suppliers/' . $secondId;
        $rows = '2026-12-02,shared,model,3';
        $choices = [
            ['key' => 'shared', 'model' => 'model', 'channel_id' => 1, 'target_model' => 'model'],
        ];
        $this->supplierPost($path, $rows, $choices)->assertOk();
        $this->supplierPost($second, $rows)->assertOk()->assertJsonPath('parsed.groups.0.channel_id', null);
        $choices[0]['channel_id'] = null;
        $this->supplierPost($second, $rows, $choices)->assertOk();
        $older = $this->supplierPost($second, '2026-11-29,shared,model,5', $choices, [
            'window_start_at' => '2026-11-29T00:00', 'window_end_at' => '2026-12-01T00:00',
        ])->assertOk()->json('bill_id');
        $latest = $this->get('/admin/channel-costs')->assertOk()->viewData('supplierReports');
        $this->assertCount(2, $latest);
        $this->assertEquals(3, $latest[1]['totals']['upstream']);
        $this->assertEquals(3, $latest[$secondId]['totals']['pending']);
        $this->assertCount(0, $latest[$secondId]['channels']);
        $this->assertCount(1, ChannelCostRecord::all());
        $historical = $this->get('/admin/channel-costs?bill_id=' . $older)->assertOk()->viewData('supplierReports');
        $this->assertEquals(5, $historical[$secondId]['totals']['upstream']);
        $this->assertEquals(3, $historical[1]['totals']['upstream']);
    }

    private function insertLog(
        string $time,
        int $channelId,
        string $model,
        int $quota,
        int $promptTokens,
        int $completionTokens,
        ?array $other = null
    ): void {
        DB::connection('cost_test')->table('logs')->insert([
            'created_at' => Carbon::parse($time, 'Asia/Shanghai')->timestamp,
            'token_name' => 'tester',
            'model_name' => $model,
            'channel_id' => $channelId,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'quota' => $quota,
            'other' => $other !== null ? json_encode($other) : null,
        ]);
    }
}
