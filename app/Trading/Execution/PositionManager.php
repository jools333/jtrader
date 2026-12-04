<?php

declare(strict_types=1);

namespace App\Trading\Execution;

use App\Jobs\RenderPositionChartJob;
use App\Market\DTO\Candle;
use App\Models\Position;
use App\Services\Telegram\TelegramService;
use App\Trading\Charting\ChartRenderer;
use App\Trading\Contracts\TradeExecutorInterface;
use App\Trading\Contracts\TradingAgentInterface;
use App\Trading\DTO\AgentResult;
use App\Trading\DTO\EntrySignal;
use App\Trading\DTO\ExitSignal;
use App\Trading\DTO\IndicatorSnapshot;
use App\Trading\DTO\PositionState;
use App\Trading\Enums\Direction;
use App\Trading\Enums\ExitType;
use App\Trading\Enums\SignalType;
use App\Trading\Services\DailyPositionReportService;
use App\Trading\Support\ContractPrecision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drives one agent evaluation for a (symbol, interval) and acts on the result:
 * routes orders through a {@see TradeExecutorInterface} and records every entry
 * and exit — with the triggering indicators/parameters — in the `positions`
 * table for audit.
 *
 * Only one open position per (symbol, interval) is managed at a time: while one
 * is open the agent evaluates exits; when flat it evaluates entries.
 */
final class PositionManager
{
    /** @param array<string, mixed> $config the `config/trading.php` block */
    public function __construct(
        private readonly TradingAgentInterface $agent,
        private readonly TradeExecutorInterface $executor,
        private readonly array $config = [],
        private readonly ?ChartRenderer $chart = null,
        private readonly ?TelegramService $telegram = null,
        private readonly ?DailyPositionReportService $reportService = null,
    ) {}

    /**
     * Evaluate and act for one bar. Returns the agent result so callers can log
     * or display it.
     *
     * @param  array<int, Candle>  $candles  oldest -> newest
     */
    public function process(
        string $symbol,
        string $interval,
        array $candles,
        float $level,
        ?float $atr = null,
        ?array $btcCandles = null,
        ?array $btcHtfCandles = null,
        ?array $symbolHtfCandles = null,
    ): AgentResult {
        $open = $this->openPosition($symbol, $interval);

        // If another strategy on a different timeframe already holds a position on this symbol,
        // do not manage it with mismatched candles and do not open a second leg on BingX.
        if ($open !== null && $open->interval !== null && $open->interval !== $interval) {
            return new AgentResult(
                entrySignal: null,
                exitSignal: null,
                indicators: new IndicatorSnapshot(0.0, 0.0, 0.0, 0.0, 0.0, 0.0, $atr ?? 0.0),
            );
        }

        $state = $open !== null ? $this->toState($open) : null;
        $recent = $open !== null ? [] : $this->recentSignalTypes($symbol, $interval);

        $result = $this->agent->evaluate($candles, $level, $atr, $state, $recent, $symbol, $interval, $btcCandles, $btcHtfCandles, $symbolHtfCandles);

        $excluded = (array) ($this->config['excluded_symbols'] ?? []);
        $isExcluded = in_array($symbol, $excluded, true);

        if ($open !== null && $result->exitSignal !== null) {
            $position = $this->applyExit($open, $result->exitSignal, $this->currentPrice($candles));
            $this->attachChart($position, $candles);
        } elseif ($open !== null) {
            if ($open->signal_type === SignalType::SqueezeBreakout->value) {
                $this->manageChandelierTrailing($open, $candles);
            } else {
                $livePrice = $this->currentPrice($candles);
                $this->manageDynamicProtection($open, $this->favorablePriceSinceOpen($open, $candles), $livePrice);
            }
        } elseif ($open === null
            && $result->entrySignal !== null
            && ! $isExcluded
            && $this->hasSufficientLiveRiskReward($result->entrySignal, $this->currentPrice($candles))
            && ! $this->hasReachedMaxOpenPositions($result->entrySignal->type->value)
            && ! $this->hasReachedMaxPositionsInDirection($result->entrySignal->direction->value, $result->entrySignal->type->value)
            && ! $this->hasRecentPortfolioEntry($result->entrySignal->type->value)
            && ! $this->isCoolingDown($symbol)
            && ! $this->isDailyLossLimitReached()
        ) {
            $entryOpenTime = $this->currentOpenTime($candles);
            $position = $this->openFromSignal($symbol, $interval, $result->entrySignal, $result->indicators, $level, $entryOpenTime);
            if ($position !== null) {
                $this->attachChart($position, $candles);
            }
        }

        return $result;
    }

    /**
     * Best-effort: render the position chart and store its path. Never lets a
     * charting failure interrupt trade management.
     *
     * @param  array<int, Candle>  $candles
     */
    private function attachChart(Position $position, array $candles): void
    {
        if ($this->chart === null) {
            return;
        }

        $positionsEnabled = (bool) ($this->config['chart']['positions_enabled'] ?? config('trading.chart.positions_enabled', false));
        $chartEnabled = (bool) ($this->config['chart']['enabled'] ?? config('trading.chart.enabled', false));
        if (! $positionsEnabled || ! $chartEnabled) {
            return;
        }

        if ((bool) config('trading.chart.queue', true)) {
            RenderPositionChartJob::dispatch($position->id, $candles);

            return;
        }

        $path = $this->chart->render($position, $candles);
        if ($path !== null) {
            $position->update(['chart_path' => $path]);
        }
    }

    /** The currently open position for the pair, if any (at most 1 active position per symbol). */
    public function openPosition(string $symbol, string $interval): ?Position
    {
        return Position::query()
            ->open()
            ->where('symbol', $symbol)
            ->latest('opened_at')
            ->first();
    }

    /**
     * Open a position from an entry signal: route the order and log the record
     * with the indicator snapshot and signal parameters that triggered it.
     */
    public function openFromSignal(
        string $symbol,
        string $interval,
        EntrySignal $signal,
        IndicatorSnapshot $indicators,
        ?float $level = null,
        ?int $entryOpenTime = null,
    ): ?Position {
        $quantity = $this->sizePosition($signal, $symbol);
        $order = $this->executor->openPosition($signal, $symbol, $quantity);

        if (! $order->ok) {
            Log::warning("[order_rejected] Failed to open position for {$symbol}: {$order->error}");

            return null;
        }

        return Position::create([
            'symbol' => $symbol,
            'interval' => $interval,
            'direction' => $signal->direction->value,
            'signal_type' => $signal->type->value,
            'confluence' => $signal->confluence,
            'status' => Position::STATUS_OPEN,
            'entry_price' => $order->filledPrice() ?? $signal->entryPrice,
            'stop_price' => $signal->stop,
            'target1' => $signal->target1,
            'target2' => $signal->target2,
            'rr_ratio' => $signal->rrRatio,
            'quantity' => $quantity,
            'size' => 1.0,
            'entry_order_id' => $order->orderId,
            'entry_context' => [
                'signal' => $signal->toArray(),
                'indicators' => $indicators->toArray(),
                'level' => $level ?? $signal->entryPrice,
                'entry_open_time' => $entryOpenTime,
                'order' => ['ok' => $order->ok, 'error' => $order->error],
            ],
            'opened_at' => Carbon::now(),
        ]);
    }

    /**
     * Apply an exit signal to an open position: route the close, update the
     * record, and log the reason. A partial take-profit (T1) keeps the position
     * open at reduced size with the stop moved to break-even.
     */
    public function applyExit(Position $position, ExitSignal $exit, float $price): Position
    {
        $closeOrder = $this->executor->closePosition($position->symbol, $position->direction(), $exit->closePercent);
        $filledAt = $closeOrder->filledPrice() ?? $price;

        $existingContext = (array) ($position->exit_context ?? []);
        $context = array_merge($existingContext, [
            'exit' => $exit->toArray(),
            'price' => round($filledAt, 8),
        ]);

        if ($exit->type === ExitType::Target1 && $exit->closePercent < 100) {
            // Partial: bank 50%, trail stop to break-even, stay open.
            $remainingQty = ($position->quantity && $position->quantity > 0.0)
                ? $position->quantity * (1.0 - ($exit->closePercent / 100.0))
                : null;
            $this->executor->moveStop($position->symbol, $position->direction(), $exit->moveStopTo ?? $position->entry_price, $remainingQty);
            $position->update([
                'size' => 0.5,
                'stop_price' => $exit->moveStopTo ?? $position->entry_price,
                'exit_context' => $context,
            ]);

            return $position;
        }

        // Full exit.
        $position->update([
            'status' => Position::STATUS_CLOSED,
            'exit_type' => $exit->type->value,
            'exit_reason' => $exit->reason?->value ?? match ($exit->type) {
                ExitType::StopLoss => 'stop_loss_hit',
                ExitType::Target2, ExitType::Target1 => 'take_profit_hit',
                ExitType::TimeStop => 'time_stop',
                default => null,
            },
            'exit_price' => $filledAt,
            'realized_pnl' => $this->pnl($position, $filledAt),
            'exit_context' => $context,
            'closed_at' => Carbon::now(),
        ]);

        return $position;
    }

    /**
     * Calculate position quantity from risk percent of available balance.
     *
     * quantity = (balance × risk_pct / 100) / risk_per_unit
     *
     * Falls back to min_quantity when the calculation is degenerate (zero stop
     * distance, zero balance, or risk_percent disabled).
     */
    private function sizePosition(EntrySignal $signal, ?string $symbol = null): float
    {
        $strategyRisk = isset($this->config['strategy_risk_pct'][$signal->type->value])
            ? (float) $this->config['strategy_risk_pct'][$signal->type->value]
            : null;
        $symbolRisk = ($symbol !== null && isset($this->config['symbol_risk_pct'][$symbol]))
            ? (float) $this->config['symbol_risk_pct'][$symbol]
            : null;
        $riskPct = $strategyRisk ?? $symbolRisk ?? (float) ($this->config['risk_percent'] ?? 1.0);
        $maxQty = (float) ($this->config['max_quantity'] ?? 0.0);

        $riskPerUnit = abs($signal->entryPrice - $signal->stop);

        if ($riskPct <= 0.0 || $riskPerUnit <= 0.0) {
            return 0.0;
        }

        $balance = $this->executor->balance();
        if ($balance <= 0.0) {
            return 0.0;
        }

        $quantity = ContractPrecision::roundQuantity(($balance * $riskPct / 100.0) / $riskPerUnit, $symbol);

        if ($maxQty > 0.0) {
            $quantity = min($quantity, $maxQty);
        }

        $symbolMaxPos = ($symbol !== null && isset($this->config['symbol_max_position_pct'][$symbol]))
            ? (float) $this->config['symbol_max_position_pct'][$symbol]
            : null;
        $maxPositionPct = $symbolMaxPos ?? (float) ($this->config['max_position_pct'] ?? 0.0);
        if ($maxPositionPct > 0.0 && $signal->entryPrice > 0.0) {
            $maxByNotional = ContractPrecision::roundQuantity($balance * $maxPositionPct / 100.0 / $signal->entryPrice, $symbol);
            $quantity = min($quantity, $maxByNotional);
        }

        return $quantity;
    }

    /** Realised PnL of the remaining size at `price`. */
    private function pnl(Position $position, float $price): float
    {
        $delta = ($price - $position->entry_price) * $position->direction()->sign();

        return $delta * $position->quantity * $position->size;
    }

    private function toState(Position $position): PositionState
    {
        return new PositionState(
            direction: $position->direction(),
            entryPrice: $position->entry_price,
            stopPrice: $position->stop_price,
            target1: $position->target1,
            target2: $position->target2,
            size: $position->size,
            // A reduced size means T1 already banked profit, or dynamic BE has been set.
            breakevenSet: $position->size < 1.0 || (bool) ($position->exit_context['protection']['breakeven_set'] ?? false),
            openedAt: $position->opened_at,
            signalType: $position->signal_type,
        );
    }

    /**
     * Whether the maximum number of concurrent open positions (global or per-strategy) has been reached.
     */
    public function hasReachedMaxOpenPositions(?string $signalType = null): bool
    {
        if ($signalType !== null && isset($this->config['strategy_max_open_positions'][$signalType])) {
            $strategyMax = (int) $this->config['strategy_max_open_positions'][$signalType];
            if ($strategyMax > 0) {
                $strategyOpen = Position::query()->open()->where('signal_type', $signalType)->count();
                if ($strategyOpen >= $strategyMax) {
                    Log::info("[risk_guard] Maximum open {$signalType} positions limit reached ({$strategyOpen}/{$strategyMax}). Skipping entry.");

                    return true;
                }
            }
        }

        $max = (int) ($this->config['max_open_positions'] ?? 0);
        if ($max <= 0) {
            return false;
        }

        $openCount = Position::query()->open()->count();
        if ($openCount >= $max) {
            Log::info("[risk_guard] Maximum open positions limit reached ({$openCount}/{$max}). Skipping entry.");

            return true;
        }

        return false;
    }

    /**
     * Whether the maximum number of open positions in the given direction has been reached.
     */
    public function hasReachedMaxPositionsInDirection(string $direction, ?string $signalType = null): bool
    {
        if ($signalType !== null && isset($this->config['strategy_max_positions_per_direction'][$signalType])) {
            $strategyMaxDir = (int) $this->config['strategy_max_positions_per_direction'][$signalType];
            if ($strategyMaxDir <= 0) {
                return false;
            }

            $count = Position::query()->open()
                ->where('signal_type', $signalType)
                ->where('direction', $direction)
                ->count();
            if ($count >= $strategyMaxDir) {
                Log::info("[risk_guard] Maximum open {$signalType} {$direction} positions limit reached ({$count}/{$strategyMaxDir}). Skipping entry.");

                return true;
            }

            return false;
        }

        $max = (int) ($this->config['max_positions_per_direction'] ?? 0);
        if ($max <= 0) {
            return false;
        }

        $count = Position::query()->open()->where('direction', $direction)->count();
        if ($count >= $max) {
            Log::info("[risk_guard] Maximum open {$direction} positions limit reached ({$count}/{$max}). Skipping entry.");

            return true;
        }

        return false;
    }

    /**
     * Whether any position across all symbols was opened within the stagger interval.
     */
    public function hasRecentPortfolioEntry(?string $signalType = null): bool
    {
        // 4h SqueezeBreakout strategies can legitimately break out on 2 pairs on the same 4h bar
        // (capped by strategy_max_open_positions).
        if ($signalType === SignalType::SqueezeBreakout->value) {
            return false;
        }

        $minutes = (int) ($this->config['min_entry_interval_minutes'] ?? 0);
        if ($minutes <= 0) {
            return false;
        }

        $since = Carbon::now()->subMinutes($minutes);
        $query = Position::query()->where('opened_at', '>=', $since);
        if ($signalType !== null) {
            $query->where('signal_type', $signalType);
        }

        if ($query->exists()) {
            Log::info("[risk_guard] A position was opened within the last {$minutes}m. Staggering entries to prevent clustering. Skipping entry.");

            return true;
        }

        return false;
    }

    /**
     * Whether this symbol has had an opened or closed position within the cooldown window.
     * If the most recent closed position was stopped out (STOP_LOSS), uses stop_loss_cooldown_minutes.
     */
    public function isCoolingDown(string $symbol): bool
    {
        $minutes = (int) ($this->config['entry_cooldown_minutes'] ?? 0);
        if ($minutes > 0) {
            $since = Carbon::now()->subMinutes($minutes);
            $hasRecent = Position::query()
                ->where('symbol', $symbol)
                ->where(function ($q) use ($since) {
                    $q->where('opened_at', '>=', $since)
                        ->orWhere('closed_at', '>=', $since);
                })
                ->exists();

            if ($hasRecent) {
                return true;
            }
        }

        $slMinutes = (int) ($this->config['stop_loss_cooldown_minutes'] ?? 0);
        if ($slMinutes > 0 && $slMinutes > $minutes) {
            $slSince = Carbon::now()->subMinutes($slMinutes);
            $hasRecentSl = Position::query()
                ->where('symbol', $symbol)
                ->where('closed_at', '>=', $slSince)
                ->where(function ($q) {
                    $q->where('exit_type', ExitType::StopLoss->value)
                        ->orWhere('exit_reason', 'stop_loss_hit');
                })
                ->exists();

            if ($hasRecentSl) {
                Log::info("[risk_guard] Symbol {$symbol} is in extended stop-loss cooldown ({$slMinutes}m). Skipping entry.");

                return true;
            }
        }

        return false;
    }

    /**
     * Whether the net closed PnL for the current calendar day or rolling lockout window has reached or exceeded the daily loss limit.
     */
    public function isDailyLossLimitReached(): bool
    {
        $limit = (float) ($this->config['daily_loss_limit'] ?? 0.0);
        if ($limit <= 0.0) {
            return false;
        }

        $maxAllowedLoss = -abs($limit);

        $tz = (string) config('services.telegram.report_timezone', config('app.timezone', 'UTC'));
        $now = Carbon::now($tz);
        $todayStart = $now->copy()->startOfDay()->utc();
        $todayEnd = $now->copy()->endOfDay()->utc();

        // 1. Current calendar day check
        $todayPositions = Position::query()
            ->where('status', Position::STATUS_CLOSED)
            ->whereBetween('closed_at', [$todayStart, $todayEnd])
            ->get();

        $todayNetPnl = $this->sumNetPnl($todayPositions);
        if ($todayNetPnl <= $maxAllowedLoss) {
            Log::warning(sprintf(
                '[circuit_breaker] Daily loss limit reached (today): Net PnL %.2f USDT <= %.2f USDT (limit: %.2f USDT). Pausing entries.',
                $todayNetPnl,
                $maxAllowedLoss,
                $limit
            ));

            $this->notifyDailyLossCircuitBreaker($todayNetPnl, $limit, $now->format('Y-m-d'));

            return true;
        }

        // 2. Rolling lockout window check (protects against midnight calendar reset unblocking right after a late evening drawdown)
        $lockoutHours = (int) ($this->config['daily_loss_lockout_hours'] ?? 0);
        if ($lockoutHours > 0) {
            $lockoutSince = Carbon::now()->subHours($lockoutHours);
            $lockoutPositions = Position::query()
                ->where('status', Position::STATUS_CLOSED)
                ->where('closed_at', '>=', $lockoutSince)
                ->get();

            $lockoutNetPnl = $this->sumNetPnl($lockoutPositions);
            if ($lockoutNetPnl <= $maxAllowedLoss) {
                Log::warning(sprintf(
                    '[circuit_breaker] Lockout active from recent losses (%dh window): Net PnL %.2f USDT <= %.2f USDT (limit: %.2f USDT). Pausing entries.',
                    $lockoutHours,
                    $lockoutNetPnl,
                    $maxAllowedLoss
                ));

                return true;
            }
        }

        return false;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, Position>  $positions
     */
    private function sumNetPnl(\Illuminate\Database\Eloquent\Collection $positions): float
    {
        if ($positions->isEmpty()) {
            return 0.0;
        }

        $reportService = $this->reportService ?? (app()->bound(DailyPositionReportService::class) ? app(DailyPositionReportService::class) : null);
        $dedup = $reportService ? $reportService->deduplicatePositions($positions) : $positions;

        $netPnl = 0.0;
        foreach ($dedup as $pos) {
            $netPnl += $pos->netPnl() ?? 0.0;
        }

        return $netPnl;
    }

    /**
     * Send a one-time Telegram alert when the daily loss circuit breaker triggers.
     */
    private function notifyDailyLossCircuitBreaker(float $netPnl, float $limit, string $dateStr): void
    {
        $cacheKey = "circuit_breaker_alert_{$dateStr}";
        if (Cache::has($cacheKey)) {
            return;
        }

        Cache::put($cacheKey, true, Carbon::now()->endOfDay());

        try {
            $telegram = $this->telegram ?? (app()->bound(TelegramService::class) ? app(TelegramService::class) : null);
            if ($telegram && $telegram->isConfigured()) {
                $pnlFormatted = number_format($netPnl, 2, '.', '');
                $limitFormatted = number_format($limit, 2, '.', '');
                $message = "🚨 <b>Сработал дневной стоп-лосс (Circuit Breaker)!</b>\n\n".
                    "Чистый убыток за сегодня достиг <code>{$pnlFormatted} USDT</code> при лимите <code>-{$limitFormatted} USDT</code>.\n".
                    'Открытие новых позиций временно приостановлено до конца суток для защиты депозита.';

                $telegram->sendMessage($message);
            }
        } catch (Throwable $e) {
            Log::error('[circuit_breaker] Failed to send Telegram alert: '.$e->getMessage());
        }
    }

    /**
     * Entry-signal types already opened within the last 5 bars — fed to the
     * agent so it won't duplicate a setup.
     *
     * @return list<string>
     */
    private function recentSignalTypes(string $symbol, string $interval): array
    {
        $seconds = (int) (config("exchange.timeframes.{$interval}") ?? 60);
        $since = Carbon::now()->subSeconds($seconds * 5);

        return Position::query()
            ->where('symbol', $symbol)
            ->where('interval', $interval)
            ->where('opened_at', '>=', $since)
            ->pluck('signal_type')
            ->unique()
            ->values()
            ->all();
    }

    /** @param array<int, Candle> $candles */
    private function currentPrice(array $candles): float
    {
        $last = end($candles);

        return $last ? $last->close : 0.0;
    }

    /**
     * Returns the most favorable price (highest high for LONG, lowest low for SHORT)
     * reached since the position was opened, falling back to the current close price.
     * Prevents missing intra-candle Break-Even / Lock-Profit peaks between 5-minute scans.
     *
     * @param  array<int, Candle>  $candles
     */
    private function favorablePriceSinceOpen(Position $position, array $candles): float
    {
        $current = $this->currentPrice($candles);
        if ($current <= 0.0) {
            return 0.0;
        }

        $entryOpenTime = isset($position->entry_context['entry_open_time'])
            ? (int) $position->entry_context['entry_open_time']
            : null;
        $openedAtMs = $position->opened_at !== null
            ? (int) ($position->opened_at->getTimestamp() * 1000)
            : null;

        // If the position was opened after the setup candle closed (e.g. LevelRetest opens
        // at 14:00:10 on the signal from the 13:00-14:00 candle), we must NOT include the
        // setup candle's pre-entry high/low. Only inspect candles that started at or after
        // the hour in which the trade was actually opened.
        $minOpenTime = $entryOpenTime;
        if ($openedAtMs !== null) {
            $intervalSec = (int) (config("exchange.timeframes.{$position->interval}") ?? 3600);
            $intervalMs = max(60_000, $intervalSec * 1000);
            $openedBucketOpenTime = (int) (floor($openedAtMs / $intervalMs) * $intervalMs);
            $minOpenTime = $minOpenTime !== null
                ? max($minOpenTime, $openedBucketOpenTime)
                : $openedBucketOpenTime;
        }

        $isLong = $position->direction() === Direction::Long;
        $best = $current;

        foreach ($candles as $candle) {
            if ($minOpenTime === null || $candle->openTime < $minOpenTime) {
                continue;
            }

            if ($isLong && $candle->high > $best) {
                $best = $candle->high;
            } elseif (! $isLong && $candle->low > 0.0 && $candle->low < $best) {
                $best = $candle->low;
            }
        }

        return $best;
    }

    /** @param array<int, Candle> $candles */
    private function currentOpenTime(array $candles): ?int
    {
        $last = end($candles);

        return $last ? $last->openTime : null;
    }

    /**
     * Checks that the live R:R at the current market price has not degraded
     * below the minimum threshold (e.g. when entering slightly after the 1h close).
     */
    private function hasSufficientLiveRiskReward(EntrySignal $signal, float $currentPrice): bool
    {
        if ($signal->type !== SignalType::LevelRetest || $currentPrice <= 0.0) {
            return true;
        }

        $agentConfig = (array) ($this->config['agent'] ?? []);
        $minLiveRr = (float) ($agentConfig['level_retest_min_live_rr'] ?? $this->config['level_retest_min_live_rr'] ?? 1.5);
        if ($minLiveRr <= 0.0) {
            return true;
        }

        $isLong = $signal->direction === Direction::Long;
        $liveRisk = $isLong
            ? ($currentPrice - $signal->stop)
            : ($signal->stop - $currentPrice);
        $liveReward = $isLong
            ? ($signal->target1 - $currentPrice)
            : ($currentPrice - $signal->target1);

        if ($liveRisk <= 0.0 || $liveReward <= 0.0) {
            return false;
        }

        $liveRr = $liveReward / $liveRisk;
        if ($liveRr + 1e-9 < $minLiveRr) {
            Log::info(sprintf(
                '[entry_skipped] Live R:R degraded to %.2f (min %.2f) at price %.6f (signal entry %.6f, stop %.6f, target %.6f)',
                $liveRr,
                $minLiveRr,
                $currentPrice,
                $signal->entryPrice,
                $signal->stop,
                $signal->target1
            ));

            return false;
        }

        return true;
    }

    /**
     * Manages Break-Even and Trailing Stop protection for an active open position.
     *
     * @param  float  $price  Favorable price reached since open (or current price)
     * @param  float|null  $currentMarketPrice  Live market price used to validate that the relocated stop does not cross the spread
     */
    public function manageDynamicProtection(Position $position, float $price, ?float $currentMarketPrice = null): ?float
    {
        if ($price <= 0.0 || $position->entry_price <= 0.0) {
            return null;
        }

        $livePrice = ($currentMarketPrice !== null && $currentMarketPrice > 0.0) ? $currentMarketPrice : $price;

        $agentConfig = (array) ($this->config['agent'] ?? []);
        $isLong = $position->direction() === Direction::Long;
        $entry = $position->entry_price;

        // Calculate current unrealized profit percentage
        $profitPct = $isLong
            ? (($price - $entry) / $entry) * 100.0
            : (($entry - $price) / $entry) * 100.0;

        $newStop = null;
        $reason = null;
        $initialStop = null;

        // 1. LEVEL_RETEST: защита по R-множителям (Smart Break-Even при >= 1.0R, Lock Profit при >= 1.4R)
        $isLevelRetest = $position->signal_type === SignalType::LevelRetest->value || $position->signal_type === 'LEVEL_RETEST';
        if ($isLevelRetest) {
            $beEnabled = (bool) ($agentConfig['level_retest_be_enabled'] ?? $this->config['level_retest_be_enabled'] ?? true);
            if (! $beEnabled) {
                return null;
            }

            // Исходная дистанция риска в R (1.0R = |entry - initial_stop|)
            $initialStop = (float) (
                $position->entry_context['signal']['stop']
                ?? $position->exit_context['protection']['initial_stop']
                ?? $position->stop_price
            );
            $riskUnit = abs($entry - $initialStop);
            if ($riskUnit <= 0.0 && (float) $position->target1 > 0.0) {
                $riskUnit = abs((float) $position->target1 - $entry) / 2.0;
            }
            if ($riskUnit <= 0.0) {
                return null;
            }

            $profitUnits = $isLong ? ($price - $entry) : ($entry - $price);
            $profitR = $profitUnits / $riskUnit;

            // 1a. Lock Profit при достижении lock_trigger_r (по умолчанию 1.30R -> стоп подтягивается на +0.70R)
            $lockEnabled = (bool) ($agentConfig['level_retest_lock_profit_enabled'] ?? $this->config['level_retest_lock_profit_enabled'] ?? true);
            $lockTriggerR = (float) ($agentConfig['level_retest_lock_trigger_r'] ?? $this->config['level_retest_lock_trigger_r'] ?? 1.30);
            $lockStopR = (float) ($agentConfig['level_retest_lock_stop_r'] ?? $this->config['level_retest_lock_stop_r'] ?? 0.70);

            if ($lockEnabled && $profitR >= $lockTriggerR) {
                $candidateStop = $isLong
                    ? $entry + $lockStopR * $riskUnit
                    : $entry - $lockStopR * $riskUnit;

                $isBetter = $isLong
                    ? ($candidateStop > $position->stop_price)
                    : ($candidateStop < $position->stop_price);

                if ($isBetter) {
                    $newStop = $candidateStop;
                    $reason = 'lock_profit';
                }
            }

            // 1b. Smart Break-Even при достижении be_trigger_r (по умолчанию 0.70R) ИЛИ be_trigger_pct (+0.55% хода цены для широких стопов) -> стоп на entry +- buffer
            $beTriggerR = (float) ($agentConfig['level_retest_be_trigger_r'] ?? $this->config['level_retest_be_trigger_r'] ?? 0.70);
            $beTriggerPct = (float) ($agentConfig['level_retest_be_trigger_pct'] ?? $this->config['level_retest_be_trigger_pct'] ?? 0.55);
            $beBufferPct = (float) ($agentConfig['level_retest_be_buffer_pct'] ?? $this->config['level_retest_be_buffer_pct'] ?? 0.12) / 100.0;

            $reachedBeR = $beTriggerR > 0.0 && $profitR >= $beTriggerR;
            $reachedBePct = $beTriggerPct > 0.0 && $profitPct >= $beTriggerPct;

            if ($newStop === null && ($reachedBeR || $reachedBePct)) {
                $candidateBeStop = $isLong
                    ? $entry * (1.0 + $beBufferPct)
                    : $entry * (1.0 - $beBufferPct);

                $isBetter = $isLong
                    ? ($candidateBeStop > $position->stop_price)
                    : ($candidateBeStop < $position->stop_price);

                if ($isBetter) {
                    $newStop = $candidateBeStop;
                    $reason = 'break_even';
                }
            }

            if ($newStop === null) {
                return null;
            }
        } else {
            // Для legacy сигналов: проверяем skip-лист
            $skipSignals = (array) ($agentConfig['dynamic_protection_skip_signals']
                ?? $this->config['dynamic_protection_skip_signals']
                ?? []);
            if ($skipSignals !== [] && in_array((string) $position->signal_type, $skipSignals, true)) {
                return null;
            }

            // 1. Trailing Stop Check (Highest Priority Protection when profit >= trailing_trigger_pct)
            $trailingEnabled = (bool) ($agentConfig['trailing_stop_enabled'] ?? $this->config['trailing_stop_enabled'] ?? true);
            $trailingTrigger = (float) ($agentConfig['trailing_trigger_pct'] ?? $this->config['trailing_trigger_pct'] ?? 0.40);
            $trailingDistance = (float) ($agentConfig['trailing_distance_pct'] ?? $this->config['trailing_distance_pct'] ?? 0.20) / 100.0;

            if ($trailingEnabled && $profitPct >= $trailingTrigger) {
                $candidateTrailingStop = $isLong
                    ? $price * (1.0 - $trailingDistance)
                    : $price * (1.0 + $trailingDistance);

                $isBetter = $isLong
                    ? ($candidateTrailingStop > $position->stop_price)
                    : ($candidateTrailingStop < $position->stop_price);

                if ($isBetter) {
                    $newStop = $candidateTrailingStop;
                    $reason = 'trailing_stop';
                }
            }

            // 2. Break-Even Check (if trailing didn't trigger, or trailing stop is worse than BE)
            $beEnabled = (bool) ($agentConfig['break_even_enabled'] ?? $this->config['break_even_enabled'] ?? true);
            $beTrigger = (float) ($agentConfig['break_even_trigger_pct'] ?? $this->config['break_even_trigger_pct'] ?? 0.25);
            $beBuffer = (float) ($agentConfig['break_even_buffer_pct'] ?? $this->config['break_even_buffer_pct'] ?? 0.11) / 100.0;

            if ($newStop === null && $beEnabled && $profitPct >= $beTrigger) {
                $candidateBeStop = $isLong
                    ? $entry * (1.0 + $beBuffer)
                    : $entry * (1.0 - $beBuffer);

                $isBetter = $isLong
                    ? ($candidateBeStop > $position->stop_price)
                    : ($candidateBeStop < $position->stop_price);

                if ($isBetter) {
                    $newStop = $candidateBeStop;
                    $reason = 'break_even';
                }
            }

            if ($newStop === null) {
                return null;
            }
        }

        // 3. Minimum shift threshold check (avoid spamming exchange API for micro-shifts)
        $minShiftPct = (float) ($agentConfig['protection_min_shift_pct'] ?? $this->config['protection_min_shift_pct'] ?? 0.03) / 100.0;
        $shiftPct = abs($newStop - $position->stop_price) / $position->entry_price;
        if ($shiftPct < $minShiftPct) {
            return null;
        }

        // Round stop price to appropriate decimals
        $newStop = ContractPrecision::roundPrice($newStop, $position->symbol);

        // 4. Validate against live market price: BingX rejects STOP_MARKET if stopPrice >= currentPrice for LONG
        // (or stopPrice <= currentPrice for SHORT). If price already retraced past the candidate stop, skip relocation.
        if (($isLong && $newStop >= $livePrice) || (! $isLong && $newStop <= $livePrice)) {
            Log::info(sprintf(
                '[dynamic_protection] Skipping stop relocation for %s %s to %.6f (%s): live price %.6f already crossed candidate stop',
                $position->symbol,
                $position->direction,
                $newStop,
                $reason,
                $livePrice
            ));

            return null;
        }

        Log::info(sprintf(
            '[dynamic_protection] Relocating stop for %s %s: %.6f -> %.6f (%s, profit: %.2f%%, price: %.6f)',
            $position->symbol,
            $position->direction,
            $position->stop_price,
            $newStop,
            $reason,
            $profitPct,
            $price
        ));

        // Relocate stop on exchange
        $qty = ($position->quantity && $position->quantity > 0.0)
            ? $position->quantity * ($position->size ?? 1.0)
            : null;
        $moveResult = $this->executor->moveStop($position->symbol, $position->direction(), $newStop, $qty);
        if (! $moveResult->ok) {
            Log::warning(sprintf(
                '[dynamic_protection] Exchange stop relocation rejected for %s %s to %.6f: %s',
                $position->symbol,
                $position->direction,
                $newStop,
                $moveResult->error
            ));

            return null;
        }

        // Update stop in database
        $exitContext = (array) ($position->exit_context ?? []);
        $protectionContext = [
            'reason' => $reason,
            'profit_pct' => round($profitPct, 3),
            'breakeven_set' => true,
            'updated_at' => Carbon::now()->toIso8601String(),
        ];
        if ($initialStop !== null && $initialStop > 0.0) {
            $protectionContext['initial_stop'] = $initialStop;
        } elseif (isset($exitContext['protection']['initial_stop'])) {
            $protectionContext['initial_stop'] = $exitContext['protection']['initial_stop'];
        }

        $exitContext['protection'] = $protectionContext;

        $position->update([
            'stop_price' => $newStop,
            'exit_context' => $exitContext,
        ]);

        return $newStop;
    }

    /**
     * Chandelier ATR trailing stop + intra-bar staircase R-Lock for SQUEEZE_BREAKOUT (4h) positions.
     *
     * Combines two protections (tightest valid stop wins):
     *   1) Intra-bar staircase R-Lock (evaluated every 5m scan using live extremes since open):
     *      closes the volatility-expansion blind spot of Chandelier 3.5×ATR (at >= 1.0R locks +0.20R,
     *      at >= 1.4R locks +0.50R), with automatic fallback to lower tier if live price crossed a higher tier.
     *   2) Chandelier ATR trail (strictly on closed 4h bars): trails stop by `squeeze_trail_atr * ATR(14)`
     *      behind closed-bar best extreme to ride large +3R..+10R trend moves without capping upside.
     *
     * @param  array<int, Candle>  $candles
     */
    public function manageChandelierTrailing(Position $position, array $candles): ?float
    {
        $livePrice = $this->currentPrice($candles);
        if ($livePrice <= 0.0 || $position->entry_price <= 0.0) {
            return null;
        }

        $allBars = array_values($candles);
        $closed = $allBars;
        $nowSec = Carbon::now()->timestamp;
        while ($closed !== [] && intdiv((int) end($closed)->closeTime, 1000) >= $nowSec) {
            array_pop($closed);
        }

        $atr = count($closed) >= 16 ? $this->wilderAtr($closed, 14) : 0.0;

        $agentConfig = (array) ($this->config['agent'] ?? []);
        $trailMult = (float) ($agentConfig['squeeze_trail_atr'] ?? $this->config['squeeze_trail_atr'] ?? 3.5);
        $rLockEnabled = (bool) ($agentConfig['squeeze_r_lock_enabled'] ?? $this->config['squeeze_r_lock_enabled'] ?? true);
        $lock1TriggerR = (float) ($agentConfig['squeeze_lock1_trigger_r'] ?? $this->config['squeeze_lock1_trigger_r'] ?? 1.00);
        $lock1StopR = (float) ($agentConfig['squeeze_lock1_stop_r'] ?? $this->config['squeeze_lock1_stop_r'] ?? 0.20);
        $lock2TriggerR = (float) ($agentConfig['squeeze_lock2_trigger_r'] ?? $this->config['squeeze_lock2_trigger_r'] ?? 1.40);
        $lock2StopR = (float) ($agentConfig['squeeze_lock2_stop_r'] ?? $this->config['squeeze_lock2_stop_r'] ?? 0.50);

        $isLong = $position->direction() === Direction::Long;
        $entry = (float) $position->entry_price;

        $entryOpenTime = isset($position->entry_context['entry_open_time'])
            ? (int) $position->entry_context['entry_open_time']
            : null;
        $openedAtMs = $position->opened_at !== null
            ? (int) ($position->opened_at->getTimestamp() * 1000)
            : null;

        $intervalSec = (int) (config("exchange.timeframes.{$position->interval}") ?? 14400);
        $intervalMs = max(60_000, $intervalSec * 1000);
        $minOpenTime = $entryOpenTime;
        if ($openedAtMs !== null) {
            $openedBucketOpenTime = (int) (floor($openedAtMs / $intervalMs) * $intervalMs);
            $minOpenTime = $minOpenTime !== null
                ? max($minOpenTime, $openedBucketOpenTime)
                : $openedBucketOpenTime;
        }

        $exitContext = (array) ($position->exit_context ?? []);
        $initialStop = (float) (
            $exitContext['protection']['initial_stop']
            ?? $position->entry_context['signal']['stop']
            ?? $position->stop_price
        );
        $riskUnit = abs($entry - $initialStop);

        // 1. Closed-bar best favorable extreme (used exclusively for Chandelier ATR trailing).
        $bestClosedPrice = isset($exitContext['protection']['best_price'])
            ? (float) $exitContext['protection']['best_price']
            : $entry;

        $seenClosedAfterOpen = false;
        foreach ($closed as $bar) {
            if ($minOpenTime !== null && $bar->openTime < $minOpenTime) {
                continue;
            }
            $seenClosedAfterOpen = true;
            if ($isLong && $bar->high > $bestClosedPrice) {
                $bestClosedPrice = $bar->high;
            } elseif (! $isLong && $bar->low > 0.0 && $bar->low < $bestClosedPrice) {
                $bestClosedPrice = $bar->low;
            }
        }

        // 2. Live intra-bar best favorable extreme (includes current in-progress 4h candle for R-Lock).
        $bestLivePrice = isset($exitContext['protection']['best_live_price'])
            ? (float) $exitContext['protection']['best_live_price']
            : $bestClosedPrice;
        if ($isLong && $bestClosedPrice > $bestLivePrice) {
            $bestLivePrice = $bestClosedPrice;
        } elseif (! $isLong && $bestClosedPrice > 0.0 && $bestClosedPrice < $bestLivePrice) {
            $bestLivePrice = $bestClosedPrice;
        }

        foreach ($allBars as $bar) {
            if ($minOpenTime !== null && $bar->openTime < $minOpenTime) {
                continue;
            }
            if ($isLong && $bar->high > $bestLivePrice) {
                $bestLivePrice = $bar->high;
            } elseif (! $isLong && $bar->low > 0.0 && $bar->low < $bestLivePrice) {
                $bestLivePrice = $bar->low;
            }
        }
        if ($isLong && $livePrice > $bestLivePrice) {
            $bestLivePrice = $livePrice;
        } elseif (! $isLong && $livePrice < $bestLivePrice) {
            $bestLivePrice = $livePrice;
        }

        $liveMfeR = $riskUnit > 0.0
            ? (($isLong ? ($bestLivePrice - $entry) : ($entry - $bestLivePrice)) / $riskUnit)
            : 0.0;

        // 3. Collect all triggered stop candidates (Chandelier + Staircase R-Lock).
        /** @var list<array{stop: float, reason: string}> $candidates */
        $candidates = [];

        if ($seenClosedAfterOpen && $atr > 0.0 && $trailMult > 0.0) {
            $chandelierStop = $isLong
                ? ($bestClosedPrice - $trailMult * $atr)
                : ($bestClosedPrice + $trailMult * $atr);
            $candidates[] = ['stop' => $chandelierStop, 'reason' => 'chandelier_trail'];
        }

        if ($rLockEnabled && $riskUnit > 0.0) {
            if ($lock2TriggerR > 0.0 && $liveMfeR >= $lock2TriggerR) {
                $lock2Stop = $isLong
                    ? ($entry + $lock2StopR * $riskUnit)
                    : ($entry - $lock2StopR * $riskUnit);
                $candidates[] = ['stop' => $lock2Stop, 'reason' => 'squeeze_r_lock_2'];
            }
            if ($lock1TriggerR > 0.0 && $liveMfeR >= $lock1TriggerR) {
                $lock1Stop = $isLong
                    ? ($entry + $lock1StopR * $riskUnit)
                    : ($entry - $lock1StopR * $riskUnit);
                $candidates[] = ['stop' => $lock1Stop, 'reason' => 'squeeze_r_lock_1'];
            }
        }

        if ($candidates === []) {
            return null;
        }

        // Order candidates from tightest (best protection) to widest.
        usort($candidates, static fn (array $a, array $b): int => $isLong
            ? ($b['stop'] <=> $a['stop'])
            : ($a['stop'] <=> $b['stop']));

        $minShiftPct = (float) ($agentConfig['protection_min_shift_pct'] ?? $this->config['protection_min_shift_pct'] ?? 0.03) / 100.0;
        $selectedStop = null;
        $selectedReason = null;

        foreach ($candidates as $cand) {
            $isBetter = $isLong
                ? ($cand['stop'] > $position->stop_price)
                : ($cand['stop'] < $position->stop_price);
            if (! $isBetter) {
                continue;
            }

            $shiftPct = abs($cand['stop'] - $position->stop_price) / $entry;
            if ($shiftPct < $minShiftPct) {
                continue;
            }

            $rounded = ContractPrecision::roundPrice($cand['stop'], $position->symbol);
            $stillBetter = $isLong
                ? ($rounded > $position->stop_price)
                : ($rounded < $position->stop_price);
            if (! $stillBetter) {
                continue;
            }

            // Validate against live market price before sending to BingX; if live price
            // already crossed a tighter tier (e.g. Lock2), fall through to try a wider tier (Lock1).
            if (($isLong && $rounded >= $livePrice) || (! $isLong && $rounded <= $livePrice)) {
                Log::info(sprintf(
                    '[dynamic_protection] Skipping %s for %s %s to %.6f: live price %.6f already crossed candidate stop',
                    $cand['reason'],
                    $position->symbol,
                    $position->direction,
                    $rounded,
                    $livePrice
                ));

                continue;
            }

            $selectedStop = $rounded;
            $selectedReason = $cand['reason'];
            break;
        }

        if ($selectedStop === null || $selectedReason === null) {
            return null;
        }

        $newStop = $selectedStop;
        $profitPct = $isLong
            ? (($livePrice - $entry) / $entry) * 100.0
            : (($entry - $livePrice) / $entry) * 100.0;

        Log::info(sprintf(
            '[dynamic_protection] Relocating stop for %s %s: %.6f -> %.6f (%s, best_closed: %.6f, best_live: %.6f, mfe_r: %.2fR, atr: %.6f, profit: %.2f%%)',
            $position->symbol,
            $position->direction,
            $position->stop_price,
            $newStop,
            $selectedReason,
            $bestClosedPrice,
            $bestLivePrice,
            $liveMfeR,
            $atr,
            $profitPct
        ));

        $qty = ($position->quantity && $position->quantity > 0.0)
            ? $position->quantity * ($position->size ?? 1.0)
            : null;
        $moveResult = $this->executor->moveStop($position->symbol, $position->direction(), $newStop, $qty);
        if (! $moveResult->ok) {
            Log::warning(sprintf(
                '[dynamic_protection] Exchange %s stop relocation rejected for %s %s to %.6f: %s',
                $selectedReason,
                $position->symbol,
                $position->direction,
                $newStop,
                $moveResult->error
            ));

            return null;
        }

        $exitContext['protection'] = [
            'reason' => $selectedReason,
            'best_price' => $bestClosedPrice,
            'best_live_price' => $bestLivePrice,
            'mfe_r' => round($liveMfeR, 3),
            'atr' => round($atr, 6),
            'profit_pct' => round($profitPct, 3),
            'breakeven_set' => $isLong ? ($newStop >= $entry) : ($newStop <= $entry),
            'initial_stop' => $initialStop,
            'updated_at' => Carbon::now()->toIso8601String(),
        ];

        $position->update([
            'stop_price' => $newStop,
            'exit_context' => $exitContext,
        ]);

        return $newStop;
    }

    /**
     * Wilder ATR(14) over closed candles.
     *
     * @param  array<int, Candle>  $candles
     */
    private function wilderAtr(array $candles, int $period = 14): float
    {
        $n = count($candles);
        if ($n <= $period) {
            return 0.0;
        }

        $tr = array_fill(0, $n, 0.0);
        $tr[0] = $candles[0]->high - $candles[0]->low;
        for ($i = 1; $i < $n; $i++) {
            $pc = $candles[$i - 1]->close;
            $tr[$i] = max(
                $candles[$i]->high - $candles[$i]->low,
                abs($candles[$i]->high - $pc),
                abs($candles[$i]->low - $pc),
            );
        }

        $atr = array_sum(array_slice($tr, 1, $period)) / $period;
        for ($i = $period + 1; $i < $n; $i++) {
            $atr = ($atr * ($period - 1) + $tr[$i]) / $period;
        }

        return $atr;
    }
}
