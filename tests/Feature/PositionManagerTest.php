<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Market\DTO\Candle;
use App\Models\Position;
use App\Trading\Agent\TradingAgent;
use App\Trading\Execution\PaperTradeExecutor;
use App\Trading\Execution\PositionManager;
use App\Trading\Strategies\Entry\BounceStrategy;
use App\Trading\Strategies\Exit\EarlyReversalStrategy;
use App\Trading\Strategies\Exit\StopLossStrategy;
use App\Trading\Strategies\Exit\Target1Strategy;
use App\Trading\Strategies\Exit\Target2Strategy;
use App\Trading\Support\ContractPrecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PositionManagerTest extends TestCase
{
    use RefreshDatabase;

    private int $t = 1_700_000_000_000;

    private function candle(float $o, float $h, float $l, float $c, float $vol = 1.0): Candle
    {
        $candle = new Candle($this->t, $o, $h, $l, $c, $vol, $this->t + 3_599_999);
        $this->t += 3_600_000;

        return $candle;
    }

    /** @return array<int, Candle> A bounce-short setup at resistance = 100. */
    private function bounceShortCandles(): array
    {
        $candles = [];
        for ($i = 0; $i < 48; $i++) {
            $c = 110.0 - (10.0 / 47.0) * $i;
            $candles[] = $this->candle($c - 0.1, $c + 0.5, $c - 0.5, $c);
        }
        // Prior impulse down through 100 to 93.5
        $candles[] = $this->candle(100.0, 100.2, 93.8, 94.0);
        $candles[] = $this->candle(94.0, 94.5, 93.0, 93.5);
        // Pullback into zone with compression
        $candles[] = $this->candle(94.0, 97.5, 93.8, 97.0);
        $candles[] = $this->candle(97.0, 99.8, 96.8, 99.5);
        $candles[] = $this->candle(99.5, 100.5, 99.0, 99.8);
        // Trigger candle rejecting level
        $candles[] = $this->candle(99.8, 100.5, 94.5, 95.5, 2000.0);

        return $candles;
    }

    /**
     * Агент для тестов менеджера позиций.
     *
     * По умолчанию агент торгует стратегией LEVEL_RETEST, а фикстуры этого
     * файла построены на легаси-сетапе BOUNCE, поэтому стратегии подключаются
     * явно — это фиксирует проверяемое поведение (размер позиции, защита,
     * кулдауны) и не зависит от текущего набора стратегий по умолчанию.
     */
    private function agent(): TradingAgent
    {
        $config = array_merge((array) config('trading.agent'), [
            'alt_htf_filter_enabled' => false,
            'btc_filter_enabled' => false,
        ]);

        return new TradingAgent(
            config: $config,
            entryStrategies: [
                new BounceStrategy(
                    minEntryScore: (float) ($config['min_entry_score'] ?? 75.0),
                    symbolMinEntryScores: (array) ($config['symbol_min_entry_score'] ?? []),
                ),
            ],
            exitStrategies: [
                new StopLossStrategy,
                new Target2Strategy,
                new Target1Strategy,
                new EarlyReversalStrategy($config),
            ],
        );
    }

    private function manager(float $paperBalance = 1_000.0, float $riskPct = 1.0): PositionManager
    {
        return new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), $paperBalance),
            config: array_merge((array) config('trading'), [
                'risk_percent' => $riskPct,
                'paper_balance' => $paperBalance,
                'max_position_pct' => 0.0,
            ]),
        );
    }

    public function test_entry_signal_is_logged_as_an_open_position(): void
    {
        $result = $this->manager()->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);

        $this->assertNotNull($result->entrySignal);
        $this->assertDatabaseCount('positions', 1);

        $position = Position::first();
        $this->assertSame('SHORT', $position->direction);
        $this->assertSame('BOUNCE', $position->signal_type);
        $this->assertSame(Position::STATUS_OPEN, $position->status);
        // Entry rationale (signal + indicators) is persisted for audit.
        $this->assertArrayHasKey('signal', $position->entry_context);
        $this->assertArrayHasKey('indicators', $position->entry_context);
    }

    public function test_quantity_is_calculated_from_risk_percent(): void
    {
        // ATR=10, stop_atr=0.5 → stop buffer = 5.
        // Level=100 (resistance), SHORT: stop = 100 + 5 = 105, entry ≈ 98.2.
        // risk_per_unit ≈ 105 - 98.2 = 6.8.
        // balance=1000, risk_pct=1% → risk_amount = 10 USDT.
        // expected qty = 10 / 6.8 ≈ 1.4706, rounded to 4dp.
        $result = $this->manager(paperBalance: 1_000.0, riskPct: 1.0)
            ->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);

        $this->assertNotNull($result->entrySignal);
        $position = Position::first();
        $this->assertNotNull($position);

        $signal = $result->entrySignal;
        $riskPerUnit = abs($signal->entryPrice - $signal->stop);
        $expected = ContractPrecision::roundQuantity((1_000.0 * 1.0 / 100.0) / $riskPerUnit, 'ETH-USDT');

        $this->assertEqualsWithDelta($expected, $position->quantity, 0.0001);
    }

    public function test_quantity_uses_symbol_risk_pct_override(): void
    {
        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'risk_percent' => 1.0,
                'symbol_risk_pct' => ['ADA-USDT' => 0.75],
                'excluded_symbols' => [],
                'paper_balance' => 1_000.0,
                'max_position_pct' => 0.0,
            ]),
        );

        $result = $manager->process('ADA-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);

        $this->assertNotNull($result->entrySignal);
        $position = Position::where('symbol', 'ADA-USDT')->first();
        $this->assertNotNull($position);

        $signal = $result->entrySignal;
        $riskPerUnit = abs($signal->entryPrice - $signal->stop);
        $expected = ContractPrecision::roundQuantity((1_000.0 * 0.75 / 100.0) / $riskPerUnit, 'ADA-USDT');

        $this->assertEqualsWithDelta($expected, $position->quantity, 0.0001);
    }

    public function test_quantity_uses_symbol_max_position_pct_override(): void
    {
        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 10_000.0),
            config: array_merge((array) config('trading'), [
                'risk_percent' => 5.0,
                'paper_balance' => 10_000.0,
                'max_position_pct' => 10.0,
                'symbol_max_position_pct' => ['DOGE-USDT' => 2.5],
            ]),
        );

        $result = $manager->process('DOGE-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);

        $this->assertNotNull($result->entrySignal);
        $position = Position::where('symbol', 'DOGE-USDT')->first();
        $this->assertNotNull($position);

        // Notional max at 2.5% of 10000 = $250.
        // At price ~100, max quantity is 250 / 100 = 2.5 -> floored to 2 for integer contracts
        $signal = $result->entrySignal;
        $expectedMaxQty = ContractPrecision::roundQuantity(10_000.0 * 2.5 / 100.0 / $signal->entryPrice, 'DOGE-USDT');

        $this->assertEqualsWithDelta($expectedMaxQty, $position->quantity, 0.0001);
    }

    public function test_open_position_is_closed_on_target(): void
    {
        $manager = $this->manager();
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $position = Position::first();

        // Price drops to the target (Target1).
        $target = $position->target2;
        $candles = $this->bounceShortCandles();
        $candles[] = $this->candle($target + 1, $target + 2, $target - 1, $target);

        $manager->process('ETH-USDT', '1h', $candles, 100.0, 10.0);

        $position->refresh();
        $this->assertSame(Position::STATUS_CLOSED, $position->status);
        // It could be Target2 or Target1 depending on evaluation order, both are equal.
        $this->assertContains($position->exit_type, ['TARGET2']);
        $this->assertNotNull($position->closed_at);
    }

    public function test_cooldown_prevents_new_entry(): void
    {
        // Position was recently closed (5 minutes ago)
        Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_CLOSED,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(10),
            'closed_at' => now()->subMinutes(5),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'entry_cooldown_minutes' => 30,
            ]),
        );

        // Even with a valid bounce setup, entry is blocked during cooldown
        $result = $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);

        $this->assertNull($result->entrySignal);
        $this->assertDatabaseCount('positions', 1);
    }

    public function test_excluded_symbol_is_not_opened(): void
    {
        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'excluded_symbols' => ['BTC-USDT'],
            ]),
        );

        // Even with a valid signal, excluded symbol BTC-USDT does not create a position
        $result = $manager->process('BTC-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);

        $this->assertNotNull($result->entrySignal);
        $this->assertDatabaseCount('positions', 0);
    }

    public function test_max_open_positions_blocks_new_entries(): void
    {
        // Create 3 open positions on different symbols
        foreach (['ADA-USDT', 'SOL-USDT', 'LINK-USDT'] as $sym) {
            Position::create([
                'symbol' => $sym,
                'interval' => '1h',
                'direction' => 'SHORT',
                'signal_type' => 'BOUNCE',
                'status' => Position::STATUS_OPEN,
                'entry_price' => 100.0,
                'stop_price' => 105.0,
                'target1' => 95.0,
                'target2' => 90.0,
                'quantity' => 1.0,
                'size' => 1.0,
                'opened_at' => now()->subMinutes(15),
            ]);
        }

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'max_open_positions' => 3,
                'max_positions_per_direction' => 0,
                'min_entry_interval_minutes' => 0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        // When 3 positions are open, 4th entry is blocked
        $result = $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 3);

        // Close 1 position so only 2 remain open
        Position::where('symbol', 'ADA-USDT')->update([
            'status' => Position::STATUS_CLOSED,
            'closed_at' => now()->subHours(2),
        ]);

        // Now entry is allowed
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 4);
        $this->assertTrue(Position::where('symbol', 'ETH-USDT')->where('status', Position::STATUS_OPEN)->exists());
    }

    public function test_stop_loss_extended_cooldown(): void
    {
        // Position was closed via Stop Loss 45 minutes ago
        Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_CLOSED,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'exit_type' => 'STOP_LOSS',
            'exit_reason' => 'stop_loss_hit',
            'opened_at' => now()->subMinutes(60),
            'closed_at' => now()->subMinutes(45),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'entry_cooldown_minutes' => 30,
                'stop_loss_cooldown_minutes' => 60,
            ]),
        );

        // Standard 30m cooldown would have expired, but 60m SL cooldown blocks entry
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        // Advance closed_at to 65 minutes ago, opened_at to 6 hours ago
        Position::where('symbol', 'ETH-USDT')->update([
            'closed_at' => now()->subMinutes(65),
            'opened_at' => now()->subHours(6),
        ]);

        // Now entry is allowed
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 2);
    }

    public function test_daily_loss_limit_circuit_breaker(): void
    {
        // Closed position today with net loss -165 USDT
        Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_CLOSED,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'exit_type' => 'STOP_LOSS',
            'realized_pnl' => -160.0,
            'commission' => 5.0,
            'opened_at' => now()->subHours(2),
            'closed_at' => now()->subHour(),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'daily_loss_limit' => 150.0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        // Entry blocked because daily loss (-165 USDT) exceeds limit (150 USDT)
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        // When circuit breaker is disabled (0), entry proceeds
        $managerDisabled = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'daily_loss_limit' => 0.0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        $managerDisabled->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 2);
    }

    public function test_dynamic_break_even_moves_stop_when_profit_threshold_reached(): void
    {
        // Open LONG position at 100.0 with stop 98.0
        $pos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'LONG',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 98.0,
            'target1' => 101.0,
            'target2' => 102.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(10),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => [
                    'break_even_enabled' => true,
                    'break_even_trigger_pct' => 0.25,
                    'break_even_buffer_pct' => 0.05,
                    'trailing_stop_enabled' => false,
                ],
            ]),
        );

        // At 100.15 (+0.15% profit), BE trigger (0.25%) is not met
        $newStop = $manager->manageDynamicProtection($pos, 100.15);
        $this->assertNull($newStop);
        $pos->refresh();
        $this->assertEquals(98.0, $pos->stop_price);

        // At 100.30 (+0.30% profit), BE trigger (0.25%) is met -> move stop to 100.05
        $newStop = $manager->manageDynamicProtection($pos, 100.30);
        $this->assertNotNull($newStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(100.05, $pos->stop_price, 0.01);
        $this->assertSame('break_even', $pos->exit_context['protection']['reason']);
    }

    public function test_dynamic_trailing_stop_locks_profit(): void
    {
        // Open SHORT position at 10.0 with stop already at break-even (9.995)
        $pos = Position::create([
            'symbol' => 'LINK-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 10.0,
            'stop_price' => 9.995,
            'target1' => 9.5,
            'target2' => 9.0,
            'quantity' => 10.0,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(30),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => [
                    'trailing_stop_enabled' => true,
                    'trailing_trigger_pct' => 0.40,
                    'trailing_distance_pct' => 0.20,
                ],
            ]),
        );

        // Price drops to 9.90 (+1.00% profit for SHORT)
        // Trailing stop candidate = 9.90 * (1 + 0.0020) = 9.9198
        $newStop = $manager->manageDynamicProtection($pos, 9.90);
        $this->assertNotNull($newStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(9.9198, $pos->stop_price, 0.001);
        $this->assertSame('trailing_stop', $pos->exit_context['protection']['reason']);

        // Price retraces up slightly to 9.91: trailing stop does NOT move backwards
        $retraceStop = $manager->manageDynamicProtection($pos, 9.91);
        $this->assertNull($retraceStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(9.9198, $pos->stop_price, 0.001);
    }

    public function test_level_retest_smart_break_even_at_1r(): void
    {
        // Open LONG position under LEVEL_RETEST: entry 100.0, stop 98.0 (1.0R = 2.0), target 104.0 (2.0R)
        $pos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'LONG',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 98.0,
            'target1' => 104.0,
            'target2' => 104.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(30),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => [
                    'level_retest_be_enabled' => true,
                    'level_retest_be_trigger_r' => 1.0,
                    'level_retest_be_trigger_pct' => 2.5,
                    'level_retest_be_buffer_pct' => 0.12,
                    'level_retest_lock_profit_enabled' => true,
                    'level_retest_lock_trigger_r' => 1.4,
                    'level_retest_lock_stop_r' => 0.70,
                ],
            ]),
        );

        // At 101.5 (+0.75R), 1.0R trigger is not met -> no change
        $newStop = $manager->manageDynamicProtection($pos, 101.5);
        $this->assertNull($newStop);
        $pos->refresh();
        $this->assertEquals(98.0, $pos->stop_price);
        $this->assertNull($pos->exit_context['protection']['breakeven_set'] ?? null);

        // At 102.05 (+1.025R), 1.0R trigger is met -> stop moves to entry * (1 + 0.12%) = 100.12
        $newStop = $manager->manageDynamicProtection($pos, 102.05);
        $this->assertNotNull($newStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(100.12, $pos->stop_price, 0.01);
        $this->assertTrue((bool) ($pos->exit_context['protection']['breakeven_set'] ?? false));
        $this->assertSame('break_even', $pos->exit_context['protection']['reason']);

        // 3. LEVEL_RETEST protection also triggers on percentage threshold (e.g. >= 0.55% move on wide 1h stops)
        $widePos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'LONG',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 2285.83,
            'stop_price' => 2257.16, // 1.25% stop
            'target1' => 2351.73,
            'target2' => 2351.73,
            'quantity' => 1.37,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(30),
        ]);

        $managerWide = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => array_merge((array) config('trading.agent'), [
                    'level_retest_be_enabled' => true,
                    'level_retest_be_trigger_pct' => 0.55,
                ]),
            ]),
        );

        // At 2299.34 (+0.59% move, which is ~0.47R < 0.70R), percentage trigger (0.55%) moves stop to BE
        $wideStop = $managerWide->manageDynamicProtection($widePos, 2299.34);
        $this->assertNotNull($wideStop);
        $widePos->refresh();
        $this->assertEqualsWithDelta(2285.83 * 1.0012, $widePos->stop_price, 0.05);
        $this->assertSame('break_even', $widePos->exit_context['protection']['reason']);
    }

    public function test_process_uses_intra_candle_favorable_extremes_for_dynamic_protection(): void
    {
        $pos = Position::create([
            'symbol' => 'BNB-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 704.83,
            'stop_price' => 708.64,
            'target1' => 695.69,
            'target2' => 695.69,
            'quantity' => 4.37,
            'size' => 1.0,
            'entry_context' => [
                'entry_open_time' => 1_700_000_000_000,
                'signal' => ['stop' => 708.64],
            ],
            'opened_at' => \Carbon\Carbon::createFromTimestampMs(1_700_003_610_000),
        ]);

        $noExitAgent = new class implements \App\Trading\Contracts\TradingAgentInterface {
            public function evaluate(
                array $candles,
                float $level,
                ?float $atr = null,
                ?\App\Trading\DTO\PositionState $position = null,
                array $recentSignalTypes = [],
                ?string $symbol = null,
                ?string $interval = null,
                ?array $btcCandles = null,
                ?array $btcHtfCandles = null,
                ?array $symbolHtfCandles = null,
            ): \App\Trading\DTO\AgentResult {
                return new \App\Trading\DTO\AgentResult(
                    entrySignal: null,
                    exitSignal: null,
                    indicators: new \App\Trading\DTO\IndicatorSnapshot(704.0, 705.0, 706.0, -0.5, -0.3, -0.2, 3.0),
                );
            }
        };

        $manager = new PositionManager(
            agent: $noExitAgent,
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => array_merge((array) config('trading.agent'), ['level_retest_be_enabled' => true]),
            ]),
        );

        // 1. Setup candle (1_700_000_000_000, closed BEFORE position opened at 1_700_003_610_000) had low=700.00.
        // Live candle (1_700_003_600_000) is still at close=704.50, low=704.10.
        // Pre-entry setup candle's low MUST be ignored!
        $preEntryCandles = [
            new Candle(1_700_000_000_000, 704.32, 706.06, 700.00, 704.32, 100.0, 1_700_003_599_999),
            new Candle(1_700_003_600_000, 704.32, 705.00, 704.10, 704.50, 100.0, 1_700_007_199_999),
        ];
        $manager->process('BNB-USDT', '1h', $preEntryCandles, 706.59, 3.24);
        $pos->refresh();
        $this->assertEqualsWithDelta(708.64, $pos->stop_price, 0.01);

        // 2. Now live candle (1_700_003_600_000) spikes down to low=700.50 (+1.14R) and retraces to close=703.50 (< 703.98 BE stop).
        // Intra-candle low=700.50 triggers Break-Even!
        $candles = [
            new Candle(1_700_000_000_000, 704.32, 706.06, 704.00, 704.32, 100.0, 1_700_003_599_999),
            new Candle(1_700_003_600_000, 704.32, 706.06, 700.50, 703.50, 100.0, 1_700_007_199_999),
        ];

        $manager->process('BNB-USDT', '1h', $candles, 706.59, 3.24);

        $pos->refresh();
        $this->assertEqualsWithDelta(704.83 * (1.0 - 0.0012), $pos->stop_price, 0.02);
        $this->assertSame('break_even', $pos->exit_context['protection']['reason'] ?? null);

        // 3. If live price already crossed the candidate stop (e.g. LONG entry=100, peak=102, but livePrice=99.5 < BE 100.12),
        // relocation is skipped so DB stop_price is never set past current market price.
        $longPos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'LONG',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 98.0,
            'target1' => 104.0,
            'target2' => 104.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(30),
        ]);
        $skipped = $manager->manageDynamicProtection($longPos, 102.0, 99.5);
        $this->assertNull($skipped);
        $longPos->refresh();
        $this->assertEquals(98.0, $longPos->stop_price);
    }

    public function test_level_retest_lock_profit_at_1_4r(): void
    {
        $pos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'LONG',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 100.12, // already at BE
            'target1' => 104.0,
            'target2' => 104.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'entry_context' => [
                'signal' => [
                    'stop' => 98.0, // initial 1.0R = 2.0
                ],
            ],
            'opened_at' => now()->subMinutes(60),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => [
                    'level_retest_be_enabled' => true,
                    'level_retest_lock_profit_enabled' => true,
                    'level_retest_lock_trigger_r' => 1.4,
                    'level_retest_lock_stop_r' => 0.70,
                ],
            ]),
        );

        // At 102.9 (+1.45R >= 1.4R) -> stop moves to entry + 0.70 * 2.0 = 101.40
        $newStop = $manager->manageDynamicProtection($pos, 102.9);
        $this->assertNotNull($newStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(101.40, $pos->stop_price, 0.01);
        $this->assertSame('lock_profit', $pos->exit_context['protection']['reason']);

        // Retracement does not worsen the locked stop
        $retraceStop = $manager->manageDynamicProtection($pos, 102.0);
        $this->assertNull($retraceStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(101.40, $pos->stop_price, 0.01);
    }

    public function test_level_retest_short_protection(): void
    {
        // SHORT: entry 100.0, stop 102.0 (1.0R = 2.0)
        $pos = Position::create([
            'symbol' => 'XRP-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 102.0,
            'target1' => 96.0,
            'target2' => 96.0,
            'quantity' => 10.0,
            'size' => 10.0,
            'opened_at' => now()->subMinutes(40),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => [
                    'level_retest_be_enabled' => true,
                    'level_retest_be_trigger_r' => 1.0,
                    'level_retest_be_trigger_pct' => 2.5,
                    'level_retest_be_buffer_pct' => 0.12,
                    'level_retest_lock_profit_enabled' => true,
                    'level_retest_lock_trigger_r' => 1.4,
                    'level_retest_lock_stop_r' => 0.70,
                ],
            ]),
        );

        // At 97.9 (+1.05R): BE triggers -> stop = 100.0 * (1 - 0.0012) = 99.88
        $newStop = $manager->manageDynamicProtection($pos, 97.9);
        $this->assertNotNull($newStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(99.88, $pos->stop_price, 0.01);
        $this->assertSame('break_even', $pos->exit_context['protection']['reason']);

        // At 97.0 (+1.50R >= 1.4R): Lock profit triggers -> stop = 100.0 - 0.70 * 2.0 = 98.60
        $newStop2 = $manager->manageDynamicProtection($pos, 97.0);
        $this->assertNotNull($newStop2);
        $pos->refresh();
        $this->assertEqualsWithDelta(98.60, $pos->stop_price, 0.01);
        $this->assertSame('lock_profit', $pos->exit_context['protection']['reason']);
    }

    public function test_max_positions_per_direction_blocks_duplicate_directional_entries(): void
    {
        // 1 open SHORT on SOL-USDT
        Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => now()->subHours(1),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'max_open_positions' => 5,
                'max_positions_per_direction' => 1,
                'min_entry_interval_minutes' => 0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        // A second SHORT entry on ETH-USDT is blocked
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        // When max_positions_per_direction is relaxed to 2, second SHORT is allowed
        $managerMulti = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'max_open_positions' => 5,
                'max_positions_per_direction' => 2,
                'min_entry_interval_minutes' => 0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        $managerMulti->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 2);
    }

    public function test_min_entry_interval_minutes_staggers_entries(): void
    {
        // A position was opened 5 minutes ago on SOL-USDT
        Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_CLOSED,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => now()->subMinutes(5),
            'closed_at' => now()->subMinutes(2),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'max_open_positions' => 5,
                'max_positions_per_direction' => 0,
                'min_entry_interval_minutes' => 10,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        // Entry on ETH-USDT is blocked because a trade was opened 5m ago (< 10m limit)
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        // Advance the opened_at to 15 minutes ago
        Position::where('symbol', 'SOL-USDT')->update([
            'opened_at' => now()->subMinutes(15),
        ]);

        // Now entry is allowed
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 2);
    }

    public function test_daily_loss_limit_rolling_lockout_blocks_entries(): void
    {
        \Carbon\Carbon::setTestNow('2026-09-17 12:00:00');

        // Position was closed 3 hours ago with net loss -160 USDT (before midnight)
        Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_CLOSED,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'exit_type' => 'STOP_LOSS',
            'realized_pnl' => -155.0,
            'commission' => 5.0,
            'opened_at' => now()->subHours(4),
            'closed_at' => now()->subHours(3),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'daily_loss_limit' => 150.0,
                'daily_loss_lockout_hours' => 8,
                'min_entry_interval_minutes' => 0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        // Entry is blocked by the 8-hour rolling lockout window
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        // If closed_at was 25 hours ago (outside the 8-hour lockout window AND not today)
        Position::where('symbol', 'SOL-USDT')->update([
            'closed_at' => now()->subHours(25),
        ]);

        // When lockout window has passed and no loss today, entry is allowed
        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 2);

        \Carbon\Carbon::setTestNow();
    }

    public function test_position_chart_is_not_dispatched_when_positions_enabled_is_false(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'chart' => [
                    'enabled' => true,
                    'positions_enabled' => false,
                    'queue' => true,
                ],
            ]),
            chart: new \App\Trading\Charting\ChartRenderer(['enabled' => true, 'positions_enabled' => false]),
        );

        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\RenderPositionChartJob::class);
    }

    public function test_position_chart_is_dispatched_when_positions_enabled_is_true(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'chart' => [
                    'enabled' => true,
                    'positions_enabled' => true,
                    'queue' => true,
                ],
            ]),
            chart: new \App\Trading\Charting\ChartRenderer(['enabled' => true, 'positions_enabled' => true]),
        );

        $manager->process('ETH-USDT', '1h', $this->bounceShortCandles(), 100.0, 10.0);
        $this->assertDatabaseCount('positions', 1);

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RenderPositionChartJob::class);
    }

    public function test_chart_renderer_returns_null_when_positions_enabled_is_false(): void
    {
        $position = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'BOUNCE',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 105.0,
            'target1' => 95.0,
            'target2' => 90.0,
            'quantity' => 1.0,
            'opened_at' => now(),
        ]);

        $renderer = new \App\Trading\Charting\ChartRenderer(['enabled' => true, 'positions_enabled' => false]);
        $path = $renderer->render($position, $this->bounceShortCandles());

        $this->assertNull($path);
    }

    public function test_apply_exit_preserves_dynamic_protection_history_in_exit_context(): void
    {
        $position = Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '1h',
            'direction' => 'SHORT',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 104.69,
            'stop_price' => 105.68,
            'target1' => 102.71,
            'target2' => 102.71,
            'quantity' => 30.0,
            'size' => 1.0,
            'entry_context' => ['signal' => ['stop' => 105.68]],
            'opened_at' => now()->subHours(16),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => array_merge((array) config('trading.agent'), ['level_retest_be_enabled' => true]),
            ]),
        );

        // 1. Trigger Smart Break-Even (+1.0R)
        $newStop = $manager->manageDynamicProtection($position, 103.65);
        $this->assertNotNull($newStop);

        $position->refresh();
        $this->assertSame('break_even', $position->exit_context['protection']['reason'] ?? null);

        // 2. Apply TimeStop exit and verify protection history is preserved
        $exitSignal = new \App\Trading\DTO\ExitSignal(
            type: \App\Trading\Enums\ExitType::TimeStop,
            closePercent: 100,
        );
        $manager->applyExit($position, $exitSignal, 103.58);

        $position->refresh();
        $this->assertSame(Position::STATUS_CLOSED, $position->status);
        $this->assertSame('break_even', $position->exit_context['protection']['reason'] ?? null);
        $this->assertSame('TIME_STOP', $position->exit_context['exit']['exit_type'] ?? null);
    }

    public function test_level_retest_entry_is_skipped_when_live_rr_degrades_below_minimum(): void
    {
        $fixedSignal = new \App\Trading\DTO\EntrySignal(
            type: \App\Trading\Enums\SignalType::LevelRetest,
            direction: \App\Trading\Enums\Direction::Long,
            entryPrice: 100.0,
            stop: 99.0,
            target1: 102.0,
            target2: 102.0,
            rrRatio: 2.0,
            confluence: true,
        );

        $fakeAgent = new class($fixedSignal) implements \App\Trading\Contracts\TradingAgentInterface {
            public function __construct(private readonly \App\Trading\DTO\EntrySignal $signal) {}

            public function evaluate(
                array $candles,
                float $level,
                ?float $atr = null,
                ?\App\Trading\DTO\PositionState $position = null,
                array $recentSignalTypes = [],
                ?string $symbol = null,
                ?string $interval = null,
                ?array $btcCandles = null,
                ?array $btcHtfCandles = null,
                ?array $symbolHtfCandles = null,
            ): \App\Trading\DTO\AgentResult {
                return new \App\Trading\DTO\AgentResult(
                    entrySignal: $this->signal,
                    exitSignal: null,
                    indicators: new \App\Trading\DTO\IndicatorSnapshot(100.0, 99.5, 99.0, 0.1, 0.05, 0.05, 1.0),
                );
            }
        };

        $manager = new PositionManager(
            agent: $fakeAgent,
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'min_entry_interval_minutes' => 0,
                'entry_cooldown_minutes' => 0,
            ]),
        );

        // Chased price 101.0 -> liveRisk = 2.0, liveReward = 1.0 -> live R:R = 0.50 (< 1.5) -> blocked!
        $chasedCandles = [new \App\Market\DTO\Candle(1_700_000_000_000, 100.0, 101.2, 99.9, 101.0, 100.0, 1_700_003_599_999)];
        $manager->process('ETH-USDT', '1h', $chasedCandles, 100.0, 1.0);
        $this->assertDatabaseCount('positions', 0);

        // Fresh price 100.1 -> liveRisk = 1.1, liveReward = 1.9 -> live R:R = 1.73 (>= 1.5) -> allowed!
        $freshCandles = [new \App\Market\DTO\Candle(1_700_000_000_000, 100.0, 100.2, 99.9, 100.1, 100.0, 1_700_003_599_999)];
        $manager->process('ETH-USDT', '1h', $freshCandles, 100.0, 1.0);
        $this->assertDatabaseCount('positions', 1);
    }

    public function test_level_retest_default_protection_moves_to_be_strictly_at_1r_without_lock_profit(): void
    {
        $pos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '1h',
            'direction' => 'LONG',
            'signal_type' => 'LEVEL_RETEST',
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 98.0, // 1.0R = 2.0 (2.0%)
            'target1' => 104.0,
            'target2' => 104.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'entry_context' => ['signal' => ['stop' => 98.0]],
            'opened_at' => now()->subMinutes(30),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: (array) config('trading'),
        );

        // 1. At +0.80R (+1.60% > old 0.55% pct threshold), BE must NOT trigger yet.
        $this->assertNull($manager->manageDynamicProtection($pos, 101.6, 101.6));
        $pos->refresh();
        $this->assertEquals(98.0, $pos->stop_price);

        // 2. At +1.00R, BE triggers and moves stop to entry + 0.12% buffer.
        $beStop = $manager->manageDynamicProtection($pos, 102.0, 102.0);
        $this->assertNotNull($beStop);
        $pos->refresh();
        $this->assertEqualsWithDelta(100.12, $pos->stop_price, 0.01);
        $this->assertSame('break_even', $pos->exit_context['protection']['reason'] ?? null);

        // 3. At +1.50R, lock-profit is disabled by default so stop stays at BE (holds for 2R target).
        $this->assertNull($manager->manageDynamicProtection($pos, 103.0, 103.0));
        $pos->refresh();
        $this->assertEqualsWithDelta(100.12, $pos->stop_price, 0.01);
    }

    public function test_chandelier_trailing_moves_stop_on_closed_4h_bars_and_respects_live_price(): void
    {
        $barMs = 14_400_000;
        // Start 30 closed 4h bars in the past so all setup bars are strictly closed.
        $baseOpenMs = (int) (floor((now()->subHours(130)->getTimestamp() * 1000) / $barMs) * $barMs);

        $candles = [];
        for ($i = 0; $i < 20; $i++) {
            $openMs = $baseOpenMs + $i * $barMs;
            $candles[] = new \App\Market\DTO\Candle($openMs, 100.0, 101.0, 99.0, 100.0, 100.0, $openMs + $barMs - 1);
        }

        // Position opened at bar 20 (entry 100.0, initial stop 96.0, ATR ~ 2.0, 3.5 * ATR ~ 7.0).
        $entryBarOpenMs = $baseOpenMs + 20 * $barMs;
        $pos = Position::create([
            'symbol' => 'ETH-USDT',
            'interval' => '4h',
            'direction' => 'LONG',
            'signal_type' => \App\Trading\Enums\SignalType::SqueezeBreakout->value,
            'status' => Position::STATUS_OPEN,
            'entry_price' => 100.0,
            'stop_price' => 96.0,
            'target1' => 0.0,
            'target2' => 0.0,
            'quantity' => 1.0,
            'size' => 1.0,
            'opened_at' => \Illuminate\Support\Carbon::createFromTimestampMs($entryBarOpenMs + 15_000),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: array_merge((array) config('trading'), [
                'agent' => array_merge((array) config('trading.agent'), [
                    'squeeze_trail_atr' => 3.5,
                    'squeeze_r_lock_enabled' => false,
                    'protection_min_shift_pct' => 0.03,
                ]),
            ]),
        );

        // 1. Before any post-entry 4h bar closes (only current in-progress bar exists) -> no stop move when R-Lock is off.
        $inProgressBar = new \App\Market\DTO\Candle(
            $entryBarOpenMs,
            100.0,
            115.0,
            99.5,
            114.0,
            150.0,
            now()->addHour()->getTimestamp() * 1000,
        );
        $this->assertNull($manager->manageChandelierTrailing($pos, array_merge($candles, [$inProgressBar])));
        $pos->refresh();
        $this->assertEquals(96.0, $pos->stop_price);

        // 2. Closed 4h bar reaches high=112.0, close=111.0 (ATR ~ 2.7 -> 3.5*ATR ~ 9.5 -> stop ~ 102.5 > entry 100).
        $closedBar1 = new \App\Market\DTO\Candle(
            $entryBarOpenMs,
            100.0,
            112.0,
            100.0,
            111.0,
            200.0,
            $entryBarOpenMs + $barMs - 1,
        );
        $candlesWithClosed = array_merge($candles, [$closedBar1]);
        $movedStop = $manager->manageChandelierTrailing($pos, $candlesWithClosed);

        $this->assertNotNull($movedStop);
        $this->assertGreaterThan(100.0, $movedStop);
        $this->assertLessThan(111.0, $movedStop);

        $pos->refresh();
        $this->assertEquals($movedStop, $pos->stop_price);
        $this->assertSame('chandelier_trail', $pos->exit_context['protection']['reason'] ?? null);
        $this->assertEquals(112.0, $pos->exit_context['protection']['best_price'] ?? null);
        $this->assertTrue($pos->exit_context['protection']['breakeven_set'] ?? false);

        // 3. Subsequent pullback bar must NEVER widen (lower) the stop.
        $closedBar2 = new \App\Market\DTO\Candle(
            $entryBarOpenMs + $barMs,
            111.0,
            111.2,
            104.0,
            105.0,
            120.0,
            $entryBarOpenMs + 2 * $barMs - 1,
        );
        $this->assertNull($manager->manageChandelierTrailing($pos, array_merge($candlesWithClosed, [$closedBar2])));
        $pos->refresh();
        $this->assertEquals($movedStop, $pos->stop_price);
    }

    public function test_squeeze_breakout_intra_bar_staircase_r_lock_and_chandelier_handoff(): void
    {
        $barMs = 14_400_000;
        $baseOpenMs = (int) (floor((now()->subHours(130)->getTimestamp() * 1000) / $barMs) * $barMs);

        $candles = [];
        for ($i = 0; $i < 20; $i++) {
            $openMs = $baseOpenMs + $i * $barMs;
            $candles[] = new \App\Market\DTO\Candle($openMs, 68.0, 69.0, 67.0, 68.0, 100.0, $openMs + $barMs - 1);
        }

        // Reproduces Dec 3 SOL SHORT: entry 66.943, initial stop 70.385 (1R = 3.442).
        $entryBarOpenMs = $baseOpenMs + 20 * $barMs;
        $pos = Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '4h',
            'direction' => 'SHORT',
            'signal_type' => \App\Trading\Enums\SignalType::SqueezeBreakout->value,
            'status' => Position::STATUS_OPEN,
            'entry_price' => 66.943,
            'stop_price' => 70.385,
            'target1' => 0.0,
            'target2' => 0.0,
            'quantity' => 13.33,
            'size' => 1.0,
            'entry_context' => [
                'entry_open_time' => $entryBarOpenMs,
                'signal' => ['stop' => 70.385],
            ],
            'opened_at' => \Illuminate\Support\Carbon::createFromTimestampMs($entryBarOpenMs + 30_000),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: (array) config('trading'),
        );

        // 1. Live in-progress bar drops to 63.40 (+1.03R) -> Lock1 immediately moves stop to entry - 0.20R (66.255).
        $liveBar1 = new \App\Market\DTO\Candle(
            $entryBarOpenMs,
            66.943,
            67.200,
            63.400,
            64.000,
            500.0,
            now()->addHour()->getTimestamp() * 1000,
        );
        $stop1 = $manager->manageChandelierTrailing($pos, array_merge($candles, [$liveBar1]));
        $this->assertNotNull($stop1);
        $pos->refresh();
        $this->assertEqualsWithDelta(66.943 - 0.20 * 3.442, $pos->stop_price, 0.002);
        $this->assertSame('squeeze_r_lock_1', $pos->exit_context['protection']['reason'] ?? null);
        $this->assertTrue($pos->exit_context['protection']['breakeven_set'] ?? false);

        // 2. Same in-progress bar capitulates to 62.111 (+1.404R) -> Lock2 immediately moves stop to entry - 0.50R (65.222).
        $liveBar2 = new \App\Market\DTO\Candle(
            $entryBarOpenMs,
            66.943,
            67.200,
            62.111,
            63.334,
            900.0,
            now()->addHour()->getTimestamp() * 1000,
        );
        $stop2 = $manager->manageChandelierTrailing($pos, array_merge($candles, [$liveBar2]));
        $this->assertNotNull($stop2);
        $pos->refresh();
        $this->assertEqualsWithDelta(66.943 - 0.50 * 3.442, $pos->stop_price, 0.002);
        $this->assertSame('squeeze_r_lock_2', $pos->exit_context['protection']['reason'] ?? null);

        // 3. When a real trend continues down on closed 4h bars (e.g. to 50.0 -> +4.9R), Chandelier 3.5*ATR
        //    surpasses Lock2 (65.222) and takes over seamlessly without capping upside.
        $closedBar1 = new \App\Market\DTO\Candle(
            $entryBarOpenMs,
            66.943,
            67.200,
            62.111,
            62.500,
            900.0,
            $entryBarOpenMs + $barMs - 1,
        );
        $closedBar2 = new \App\Market\DTO\Candle(
            $entryBarOpenMs + $barMs,
            62.500,
            62.800,
            50.000,
            51.000,
            1200.0,
            $entryBarOpenMs + 2 * $barMs - 1,
        );
        $stop3 = $manager->manageChandelierTrailing($pos, array_merge($candles, [$closedBar1, $closedBar2]));
        $this->assertNotNull($stop3);
        $pos->refresh();
        $this->assertLessThan(65.222, $pos->stop_price);
        $this->assertGreaterThan(51.000, $pos->stop_price);
        $this->assertSame('chandelier_trail', $pos->exit_context['protection']['reason'] ?? null);
    }

    public function test_squeeze_breakout_r_lock_falls_back_to_lock1_when_live_price_crossed_lock2(): void
    {
        $barMs = 14_400_000;
        $baseOpenMs = (int) (floor((now()->subHours(130)->getTimestamp() * 1000) / $barMs) * $barMs);

        $candles = [];
        for ($i = 0; $i < 20; $i++) {
            $openMs = $baseOpenMs + $i * $barMs;
            $candles[] = new \App\Market\DTO\Candle($openMs, 68.0, 69.0, 67.0, 68.0, 100.0, $openMs + $barMs - 1);
        }

        $entryBarOpenMs = $baseOpenMs + 20 * $barMs;
        $pos = Position::create([
            'symbol' => 'SOL-USDT',
            'interval' => '4h',
            'direction' => 'SHORT',
            'signal_type' => \App\Trading\Enums\SignalType::SqueezeBreakout->value,
            'status' => Position::STATUS_OPEN,
            'entry_price' => 66.943,
            'stop_price' => 70.385, // 1R = 3.442 -> Lock2 = 65.222, Lock1 = 66.255
            'target1' => 0.0,
            'target2' => 0.0,
            'quantity' => 13.33,
            'size' => 1.0,
            'entry_context' => [
                'entry_open_time' => $entryBarOpenMs,
                'signal' => ['stop' => 70.385],
            ],
            'opened_at' => \Illuminate\Support\Carbon::createFromTimestampMs($entryBarOpenMs + 30_000),
        ]);

        $manager = new PositionManager(
            agent: $this->agent(),
            executor: new PaperTradeExecutor(Log::getLogger(), 1_000.0),
            config: (array) config('trading'),
        );

        // Bar spiked to 62.111 (+1.40R), then bounced to live close 65.600 (already above Lock2=65.222,
        // but still below Lock1=66.255). Must skip Lock2 and still lock Lock1 instead of leaving stop at 70.385!
        $spikedBar = new \App\Market\DTO\Candle(
            $entryBarOpenMs,
            66.943,
            67.200,
            62.111,
            65.600,
            900.0,
            now()->addHour()->getTimestamp() * 1000,
        );

        $stop = $manager->manageChandelierTrailing($pos, array_merge($candles, [$spikedBar]));
        $this->assertNotNull($stop);
        $pos->refresh();
        $this->assertEqualsWithDelta(66.943 - 0.20 * 3.442, $pos->stop_price, 0.002);
        $this->assertSame('squeeze_r_lock_1', $pos->exit_context['protection']['reason'] ?? null);
    }
}
