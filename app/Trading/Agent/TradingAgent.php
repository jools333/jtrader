<?php

declare(strict_types=1);

namespace App\Trading\Agent;

// Импорт математических утилит для расчета EMA/MACD/ATR
use App\Market\Analysis\Support\SeriesMath;
// Импорт DTO свечи
use App\Market\DTO\Candle;
// Импорт интерфейса стратегии входа
use App\Trading\Contracts\EntryStrategyInterface;
// Импорт интерфейса стратегии выхода
use App\Trading\Contracts\ExitStrategyInterface;
// Импорт основного интерфейса торгового агента
use App\Trading\Contracts\StrategyLoggerInterface;
// Импорт DTO общего результата работы агента
use App\Trading\Contracts\TradingAgentInterface;
// Импорт DTO сигнала на вход
use App\Trading\DTO\AgentResult;
// Импорт DTO сигнала на выход
use App\Trading\DTO\EntrySignal;
// Импорт DTO снимка индикаторов
use App\Trading\DTO\ExitSignal;
// Импорт DTO состояния открытой позиции
use App\Trading\DTO\IndicatorSnapshot;
// Импорт состояния открытой позиции
use App\Trading\DTO\PositionState;
// Импорт активной стратегии входа №1 (пробой диапазона + ретест уровня, 1h)
use App\Trading\Strategies\Entry\LevelRetestStrategy;
// Импорт активной стратегии входа №2 (пробой сжатия волатильности, 4h)
use App\Trading\Strategies\Entry\SqueezeBreakoutStrategy;
// Импорт стратегии BTC Lead-Lag (отключена по умолчанию)
use App\Trading\Strategies\Entry\BtcLeadLagStrategy;
// Импорт Enums
use App\Trading\Enums\SignalType;
// Импорт стратегии раннего разворота (отключена по умолчанию)
use App\Trading\Strategies\Exit\EarlyReversalStrategy;
// Импорт стратегии стоп-лосса
use App\Trading\Strategies\Exit\StopLossStrategy;
// Импорт стратегии удержания до цели + тайм-стоп
use App\Trading\Strategies\Exit\LevelHoldExitStrategy;

/**
 * Торговый агент — оркестратор процесса анализа и принятия решений.
 */
final class TradingAgent implements TradingAgentInterface
{
    // Сервис расчета параметров ордера (стоп, тейки)
    private readonly TradePlanner $planner;

    // Сервис глобальных фильтров рынка
    private readonly EntryGuard $guard;

    /** @var list<EntryStrategyInterface> Список активных стратегий входа */
    private readonly array $entryStrategies;

    /** @var list<ExitStrategyInterface> Список активных стратегий выхода */
    private readonly array $exitStrategies;

    /**
     * @param  array<string, mixed>  $config
     * @param  list<EntryStrategyInterface>|null  $entryStrategies
     * @param  list<ExitStrategyInterface>|null  $exitStrategies
     */
    public function __construct(
        private readonly array $config = [],
        ?TradePlanner $planner = null,
        ?EntryGuard $guard = null,
        ?array $entryStrategies = null,
        ?array $exitStrategies = null,
        ?StrategyLoggerInterface $logger = null,
    ) {
        // Инициализация планировщика сделок
        $this->planner = $planner ?? new TradePlanner($this->config);
        // Инициализация фильтров защиты
        $this->guard = $guard ?? new EntryGuard($this->config);

        // Регистрация набора стратегий входа по умолчанию.
        // Параллельно работают 2 стратегии на разных таймфреймах:
        //   1) LEVEL_RETEST (1h) — «Пробой диапазона + ретест уровня» (с доработанными фильтрами: stop >= 1.0%, 4H EMA50).
        //   2) SQUEEZE_BREAKOUT (4h) — «Пробой сжатия волатильности» со скользящим Chandelier ATR стопом.
        $leadLagEnabled = (bool) ($this->config['lead_lag_enabled'] ?? false);
        $levelRetestEnabled = (bool) ($this->config['level_retest_enabled'] ?? true);
        $squeezeBreakoutEnabled = (bool) ($this->config['squeeze_breakout_enabled'] ?? true);
        $defaultStrategies = [];

        if ($levelRetestEnabled) {
            $defaultStrategies[] = new LevelRetestStrategy(
                logger: $logger,
                lookback: (int) ($this->config['level_retest_lookback'] ?? 12),
                retestWindow: (int) ($this->config['level_retest_retest_window'] ?? 4),
                minWidthAtr: (float) ($this->config['level_retest_min_width_atr'] ?? 1.5),
                maxWidthAtr: (float) ($this->config['level_retest_max_width_atr'] ?? 4.5),
                maxExtensionAtr: (float) ($this->config['level_retest_max_extension_atr'] ?? 0.8),
                emaFast: (int) ($this->config['level_retest_ema_fast'] ?? 8),
                emaSlow: (int) ($this->config['level_retest_ema_slow'] ?? 21),
                retestZoneAtr: (float) ($this->config['level_retest_retest_zone_atr'] ?? 0.25),
                retestMaxExtensionAtr: (float) ($this->config['level_retest_retest_max_extension_atr'] ?? 1.0),
                retestBodyAtr: (float) ($this->config['level_retest_retest_body_atr'] ?? 0.05),
                failAtr: (float) ($this->config['level_retest_fail_atr'] ?? 0.35),
                stopBufferAtr: (float) ($this->config['level_retest_stop_buffer_atr'] ?? 0.15),
                minStopPercent: (float) ($this->config['level_retest_min_stop_pct'] ?? 1.00),
                maxStopPercent: (float) ($this->config['level_retest_max_stop_pct'] ?? 1.80),
                targetR: (float) ($this->config['level_retest_target_r'] ?? 2.0),
                minEntryScore: 100.0,
                requiredInterval: (string) ($this->config['level_retest_interval'] ?? '1h'),
                maxSignalAgeMinutes: (int) ($this->config['level_retest_max_signal_age_minutes'] ?? 15),
            );
        }

        if ($squeezeBreakoutEnabled) {
            $defaultStrategies[] = new SqueezeBreakoutStrategy(
                logger: $logger,
                bbPeriod: (int) ($this->config['squeeze_bb_period'] ?? 20),
                bbStdMult: (float) ($this->config['squeeze_bb_std_mult'] ?? 2.0),
                squeezeLookback: (int) ($this->config['squeeze_lookback'] ?? 50),
                squeezePercentile: (float) ($this->config['squeeze_percentile'] ?? 0.35),
                squeezeWindow: (int) ($this->config['squeeze_window'] ?? 3),
                volumeMultiplier: (float) ($this->config['squeeze_volume_mult'] ?? 1.3),
                volumePeriod: (int) ($this->config['squeeze_volume_period'] ?? 20),
                emaTrendPeriod: (int) ($this->config['squeeze_ema_trend_period'] ?? 50),
                initStopAtr: (float) ($this->config['squeeze_init_stop_atr'] ?? 2.0),
                minStopPercent: (float) ($this->config['squeeze_min_stop_pct'] ?? 0.40),
                maxStopPercent: (float) ($this->config['squeeze_max_stop_pct'] ?? 10.0),
                minEntryScore: 100.0,
                requiredInterval: (string) ($this->config['squeeze_interval'] ?? '4h'),
                maxSignalAgeMinutes: (int) ($this->config['squeeze_max_signal_age_minutes'] ?? 30),
            );
        }

        if ($leadLagEnabled) {
            $defaultStrategies[] = new BtcLeadLagStrategy(
                logger: $logger,
                minEntryScore: (float) ($this->config['lead_lag_min_score'] ?? 71.4),
                btcImpulsePct: (float) ($this->config['lead_lag_btc_impulse_pct'] ?? 0.40),
                minGapPct: (float) ($this->config['lead_lag_min_gap_pct'] ?? 0.25),
            );
        }

        $this->entryStrategies = $entryStrategies ?? $defaultStrategies;

        // Регистрация набора стратегий выхода в порядке строгого приоритета.
        // 1) Стоп-лосс (биржа + агент), 2) полная фиксация цели/тайм-стоп,
        // 3) досрочный разворот (отключён флагом early_reversal_enabled).
        $this->exitStrategies = $exitStrategies ?? [
            new StopLossStrategy,
            new LevelHoldExitStrategy(
                maxHoldHours: (int) ($this->config['level_retest_max_hold_hours'] ?? 16),
                timeStopHoursBySignal: [
                    SignalType::LevelRetest->value => (int) ($this->config['level_retest_max_hold_hours'] ?? 16),
                    SignalType::SqueezeBreakout->value => (int) ($this->config['squeeze_max_hold_hours'] ?? 480),
                ],
            ),
            new EarlyReversalStrategy($this->config),
        ];
    }

    /**
     * Основной метод оценки одного барового состояния.
     */
    public function evaluate(
        array $candles,
        float $level,
        ?float $atr = null,
        ?PositionState $position = null,
        array $recentSignalTypes = [],
        ?string $symbol = null,
        ?string $interval = null,
        ?array $btcCandles = null,
        ?array $btcHtfCandles = null,
        ?array $symbolHtfCandles = null,
    ): AgentResult {
        // Сбрасываем ключи массива свечей
        $candles = array_values($candles);
        // Количество свечей в истории
        $n = count($candles);

        // Рассчитываем ATR (SMA 14 периодов), если он не был передан извне
        $atr = $atr ?? SeriesMath::atrSma($candles, 14);
        // Извлекаем цены закрытия
        $closes = array_map(static fn (Candle $c) => $c->close, $candles);

        // Вычисляем индикаторы
        $ema8 = SeriesMath::ema($closes, 8);
        $ema21 = SeriesMath::ema($closes, 21);
        $ema50 = SeriesMath::ema($closes, 50);
        $macd = SeriesMath::macd($closes, 12, 26, 9);

        // Вычисляем индикаторы BTC, если свечи переданы.
        // Для 4h/1d стратегий отбрасываем незакрытую текущую свечу BTC, чтобы фильтр
        // BTC EMA50 совпадал с закрытием сигнального бара (как в бэктесте).
        $btcEma8 = null;
        $btcEma21 = null;
        $btcEma50 = null;
        if (! empty($btcCandles) && count($btcCandles) >= 8) {
            $btcCandles = array_values($btcCandles);
            if (in_array($interval, ['4h', '1d'], true)) {
                $nowSec = \Illuminate\Support\Carbon::now()->timestamp;
                while ($btcCandles !== [] && intdiv((int) end($btcCandles)->closeTime, 1000) >= $nowSec) {
                    array_pop($btcCandles);
                }
            }
            if (count($btcCandles) >= 8) {
                $btcCloses = array_map(static fn (Candle $c) => $c->close, $btcCandles);
                $btcEma8 = SeriesMath::ema($btcCloses, 8);
                $btcEma21 = SeriesMath::ema($btcCloses, 21);
                $btcEma50 = SeriesMath::ema($btcCloses, 50);
            }
        }

        // Вычисляем индикаторы BTC HTF, если свечи переданы
        $btcHtfEma8 = null;
        $btcHtfEma21 = null;
        $btcHtfEma50 = null;
        if (! empty($btcHtfCandles) && count($btcHtfCandles) >= 8) {
            $btcHtfCandles = array_values($btcHtfCandles);
            $btcHtfCloses = array_map(static fn (Candle $c) => $c->close, $btcHtfCandles);
            $btcHtfEma8 = SeriesMath::ema($btcHtfCloses, 8);
            $btcHtfEma21 = SeriesMath::ema($btcHtfCloses, 21);
            $btcHtfEma50 = SeriesMath::ema($btcHtfCloses, 50);
        }

        // Вычисляем EMA50 старшего таймфрейма самого актива (4h), если переданы
        $symbolHtfEma50 = null;
        if (! empty($symbolHtfCandles) && count($symbolHtfCandles) >= 50) {
            $symbolHtfCandles = array_values($symbolHtfCandles);
            $nowSec = \Illuminate\Support\Carbon::now()->timestamp;
            while ($symbolHtfCandles !== [] && intdiv((int) end($symbolHtfCandles)->closeTime, 1000) >= $nowSec) {
                array_pop($symbolHtfCandles);
            }
            if (count($symbolHtfCandles) >= 50) {
                $symHtfCloses = array_map(static fn (Candle $c) => $c->close, $symbolHtfCandles);
                $symbolHtfEma50 = SeriesMath::ema($symHtfCloses, 50);
            }
        }

        // Создаем снимок текущих значений индикаторов
        $indicators = $this->createIndicatorSnapshot($candles, $atr, $ema8, $ema21, $ema50, $macd);
        // Создаем объект контекста правил со всеми данными
        $ctx = new RuleContext(
            $candles,
            $level,
            $atr,
            $ema8,
            $ema21,
            $ema50,
            $macd,
            $symbol,
            $interval,
            $btcCandles,
            $btcEma8,
            $btcEma21,
            $btcEma50,
            $btcHtfCandles,
            $btcHtfEma8,
            $btcHtfEma21,
            $btcHtfEma50,
            $symbolHtfCandles,
            $symbolHtfEma50,
        );

        // Если есть открытая позиция — проверяем стратегии выхода
        $exit = $position !== null ? $this->evaluateExit($ctx, $position) : null;

        // Если позиции нет, свечей >= 50 и ATR > 0 — проверяем стратегии входа
        $entry = ($position === null && $n >= 50 && $atr > 0.0)
            ? $this->evaluateEntry($ctx, $recentSignalTypes)
            : null;

        // Возвращаем итоговый DTO результат
        return new AgentResult($entry, $exit, $indicators);
    }

    /**
     * Формирование снимка индикаторов на последнем баре.
     *
     * @param  array<int, Candle>  $candles
     * @param  array<int, float>  $ema8
     * @param  array<int, float>  $ema21
     * @param  array{line: array<int, float>, signal: array<int, float>, histogram: array<int, float>}  $macd
     */
    private function createIndicatorSnapshot(
        array $candles,
        float $atr,
        array $ema8,
        array $ema21,
        array $ema50,
        array $macd,
    ): IndicatorSnapshot {
        // Индекс последнего закрытого бара
        $i = count($candles) - 1;

        // Сохраняем значения индикаторов в неизменяемый DTO
        return new IndicatorSnapshot(
            ema8: $ema8[$i] ?? 0.0,
            ema21: $ema21[$i] ?? 0.0,
            ema50: $ema50[$i] ?? 0.0,
            macdLine: $macd['line'][$i] ?? 0.0,
            macdSignal: $macd['signal'][$i] ?? 0.0,
            macdHist: $macd['histogram'][$i] ?? 0.0,
            atr: $atr,
        );
    }

    /**
     * Последовательная проверка всех стратегий входа.
     *
     * @param  list<string>  $recentSignalTypes
     */
    private function evaluateEntry(RuleContext $ctx, array $recentSignalTypes): ?EntrySignal
    {
        // 1. Проверяем глобальные защитные фильтры режима рынка
        if (! $this->guard->allowsMarket($ctx)) {
            return null;
        }

        // Минимальное соотношение прибыль/риск (по умолчанию 2.0)
        $minRr = (float) ($this->config['min_rr'] ?? 2.0);

        // 2. Итерируемся по всем зарегистрированным стратегиям входа
        foreach ($this->entryStrategies as $strategy) {
            // Вызываем стратегию для поиска сетапа
            $signal = $strategy->evaluate($ctx, $this->planner);
            // Если стратегия не нашла сигнал — переходим к следующей
            if ($signal === null) {
                continue;
            }

            // Фильтр дубликатов: пропускаем, если такой же тип сигнала уже открывался недавно
            if (in_array($signal->type->value, $recentSignalTypes, true)) {
                continue;
            }

            // Фильтр R:R: отбрасываем сделки с соотношением прибыль/риск меньше порога
            $tpMode = (string) ($this->config['tp_mode'] ?? 'quick');
            if ($tpMode !== 'quick' && $signal->rrRatio < $minRr) {
                continue;
            }

            // Направленный фильтр (включая межрыночный фильтр BTC и проверку уровней)
            if (! $this->guard->allows($ctx, $signal->direction, $signal->type)) {
                continue;
            }

            // Возвращаем первый валидный сигнал
            return $signal;
        }

        // Ни одна стратегия не дала сигнала
        return null;
    }

    /**
     * Последовательная проверка стратегий выхода по приоритету.
     */
    private function evaluateExit(RuleContext $ctx, PositionState $position): ?ExitSignal
    {
        // Итерируемся по стратегиям выхода (StopLoss -> Target2 -> Target1 -> EarlyReversal)
        foreach ($this->exitStrategies as $strategy) {
            // Оцениваем условия выхода
            $exit = $strategy->evaluate($ctx, $position);
            // Если условие сработало — немедленно возвращаем сигнал на закрытие/частичное закрытие
            if ($exit !== null) {
                return $exit;
            }
        }

        // Условий для выхода нет
        return null;
    }
}
