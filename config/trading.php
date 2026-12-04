<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Order executor
    |--------------------------------------------------------------------------
    | Which TradeExecutorInterface implementation routes orders. "paper" logs
    | and simulates fills (safe default — and the only option that works in the
    | network-restricted dev sandbox). "bingx" routes signed live orders.
    | Bound in App\Providers\TradingServiceProvider.
    */
    'executor' => env('TRADING_EXECUTOR', 'paper'),

    /*
    |--------------------------------------------------------------------------
    | Position sizing
    |--------------------------------------------------------------------------
    | risk_percent — % of available balance to risk per trade (e.g. 1.0 = 1%).
    |   Quantity = (balance × risk_percent / 100) / |entry − stop|
    | paper_balance — virtual balance used by the paper executor (USDT).
    | max_quantity — hard cap after the calculation (0 = no cap).
    |   Per-symbol minimum lot size is enforced by the exchange, not here.
    */
    'risk_percent'     => (float) env('TRADING_RISK_PCT', 1.0),
    // Per-strategy risk overrides (% of balance per 1R trade).
    // SQUEEZE_BREAKOUT (4h) uses 0.05% (~$45 on $90k) so 2 concurrent 4h trend trades
    // stay within ~$3,000 total notional and ~$90 combined risk.
    'strategy_risk_pct' => [
        'SQUEEZE_BREAKOUT' => (float) env('TRADING_SQUEEZE_RISK_PCT', 0.05),
    ],
    'symbol_risk_pct'  => [
        'ADA-USDT'  => (float) env('TRADING_RISK_PCT_ADA', 0.75),
        'DOGE-USDT' => (float) env('TRADING_RISK_PCT_DOGE', 0.75),
    ],
    'paper_balance'    => (float) env('TRADING_PAPER_BALANCE', 1_000.0),
    'max_quantity'     => (float) env('TRADING_MAX_QTY', 0.0),
    // Hard cap: notional position value ≤ X% of balance (0 = disabled).
    // Prevents oversized positions when the stop is very tight relative to price.
    'max_position_pct' => (float) env('TRADING_MAX_POSITION_PCT', 3.5),
    'symbol_max_position_pct' => [
        'DOGE-USDT' => (float) env('TRADING_MAX_POSITION_PCT_DOGE', 2.5),
    ],
    // Hard cap: maximum number of concurrent open positions across all strategies (0 = disabled).
    'max_open_positions' => (int) env('TRADING_MAX_OPEN_POSITIONS', 3),
    // Per-strategy concurrent open position caps (allows LEVEL_RETEST 1h and SQUEEZE_BREAKOUT 4h to run in parallel).
    'strategy_max_open_positions' => [
        'LEVEL_RETEST' => (int) env('TRADING_LEVEL_RETEST_MAX_OPEN', 1),
        'SQUEEZE_BREAKOUT' => (int) env('TRADING_SQUEEZE_MAX_OPEN', 2),
    ],
    // Maximum concurrent positions in the same direction across all symbols (0 = disabled).
    // Prevents correlated multi-asset basket liquidation when BTC suddenly reverses.
    'max_positions_per_direction' => (int) env('TRADING_MAX_POSITIONS_PER_DIRECTION', 1),
    // Per-strategy directional cap overrides.
    'strategy_max_positions_per_direction' => [
        'LEVEL_RETEST' => (int) env('TRADING_LEVEL_RETEST_MAX_PER_DIR', 1),
        'SQUEEZE_BREAKOUT' => (int) env('TRADING_SQUEEZE_MAX_PER_DIR', 2),
    ],
    // Minimum interval in minutes between opening ANY positions across all symbols (0 = disabled).
    // Staggers entries to prevent opening multiple pairs on the exact same 1-minute candle.
    'min_entry_interval_minutes' => (int) env('TRADING_MIN_ENTRY_INTERVAL_MINUTES', 10),
    // Minimum cooldown in minutes between positions on the same symbol (0 = disabled).
    'entry_cooldown_minutes' => (int) env('TRADING_ENTRY_COOLDOWN_MINUTES', 45),
    // Extended cooldown in minutes after a Stop Loss exit on the same symbol (0 = use entry_cooldown_minutes).
    'stop_loss_cooldown_minutes' => (int) env('TRADING_STOP_LOSS_COOLDOWN_MINUTES', 90),
    // Daily loss circuit breaker in USDT (0 = disabled).
    // If net closed PnL for the current calendar day reaches -X USDT, pause opening new positions.
    'daily_loss_limit' => (float) env('TRADING_DAILY_LOSS_LIMIT', 150.0),
    // Lockout duration in hours after daily loss limit is hit (0 = disabled).
    // Prevents midnight calendar reset (00:00 MSK) from prematurely unblocking trading after a late evening drawdown.
    'daily_loss_lockout_hours' => (int) env('TRADING_DAILY_LOSS_LOCKOUT_HOURS', 8),

    /*
    |--------------------------------------------------------------------------
    | Excluded symbols from trading
    |--------------------------------------------------------------------------
    | Symbols monitored for market regime / intermarket signals but excluded
    | from opening trades.
    */
    'excluded_symbols' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRADING_EXCLUDED_SYMBOLS', 'BTC-USDT,ADA-USDT,XRP-USDT'))))),

    /*
    |--------------------------------------------------------------------------
    | Strategy evaluation diagnostics & logging
    |--------------------------------------------------------------------------
    | Minimum criteria match percentage (0.0 to 100.0) required to log a setup.
    | 50.0 logs all setups reaching at least 50% criteria completion.
    | */
    'min_eval_log_score' => (float) env('TRADING_MIN_EVAL_LOG_SCORE', 50.0),

    /*
    |--------------------------------------------------------------------------
    | Agent rule parameters (all ATR-relative unless noted)
    |--------------------------------------------------------------------------
    */
    'agent' => [
        'min_entry_score' => (float) env('TRADING_MIN_ENTRY_SCORE', 75.0),
        'symbol_min_entry_score' => [
            'DOGE-USDT' => (float) env('TRADING_MIN_ENTRY_SCORE_DOGE', 75.0),
        ],
        'min_rr' => (float) env('TRADING_MIN_RR', 1.2),          // reject entries with reward:risk below this
        'max_atr_travel' => (float) env('TRADING_MAX_ATR_TRAVEL', 0.70), // skip if price ran > 70% of ATR off the level
        'min_flat_width' => 0.30, // skip if last 5 candles span < ATR*0.30 (dead flat)
        'stop_atr' => 1.0,        // stop sits ATR*1.0 beyond the level
        'target1_r' => (float) env('TRADING_TARGET1_R', 1.4),       // target 1 at 1.4R (scaled for intraday bounce)
        'target2_r' => (float) env('TRADING_TARGET2_R', 4.0),       // target 2 at 4.0R
        'tp_mode' => env('TRADING_TP_MODE', 'rr'), // 'rr' (соотношение R:R) или 'quick' (скальп-тейк)
        'quick_min_r' => (float) env('TRADING_QUICK_MIN_R', 1.0), // минимальный R:R для quick режима

        // BTC Anchor (межрыночный фильтр)
        'btc_filter_enabled' => (bool) env('TRADING_BTC_FILTER_ENABLED', true),
        'btc_htf_filter_enabled' => (bool) env('TRADING_BTC_HTF_FILTER_ENABLED', true), // фильтр старшего таймфрейма BTC (1h)
        'btc_htf_interval' => env('TRADING_BTC_HTF_INTERVAL', '1h'), // таймфрейм для анализа старшего тренда BTC (1h)
        'alt_htf_filter_enabled' => (bool) env('TRADING_ALT_HTF_FILTER_ENABLED', true), // фильтр старшего таймфрейма самого альткоина (1h)
        'btc_max_dump_percent' => (float) env('TRADING_BTC_MAX_DUMP_PCT', 0.30), // макс допустимый дамп BTC за 3 свечи для входа в LONG
        'btc_max_pump_percent' => (float) env('TRADING_BTC_MAX_PUMP_PCT', 0.30), // макс допустимый памп BTC за 3 свечи для входа в SHORT
        'btc_storm_filter_enabled' => (bool) env('TRADING_BTC_STORM_FILTER_ENABLED', true), // блокировка входов при высокой абсолютной волатильности BTC
        'btc_storm_threshold_pct' => (float) env('TRADING_BTC_STORM_THRESHOLD_PCT', 0.55), // порог ширины (спреда) BTC для определения "шторма"
        'btc_storm_lookback' => (int) env('TRADING_BTC_STORM_LOOKBACK_CANDLES', 15), // количество последних свечей для измерения шторма
        'early_reversal_enabled' => (bool) env('TRADING_EARLY_REVERSAL_ENABLED', false), // досрочный выход по развороту (отключен для предотвращения панических сливов)
        'btc_fast_exit_dump_percent' => (float) env('TRADING_BTC_FAST_EXIT_DUMP_PCT', 0.80), // импульсный дамп BTC для опережающего выхода из LONG
        'btc_fast_exit_pump_percent' => (float) env('TRADING_BTC_FAST_EXIT_PUMP_PCT', 0.80), // импульсный памп BTC для опережающего выхода из SHORT
        'min_hold_seconds' => (int) env('TRADING_MIN_HOLD_SECONDS', 180), // минимальное время удержания позиции (сек) перед досрочным выходом по рынку

        /*
        |----------------------------------------------------------------------
        | LevelRetestStrategy — единственная активная стратегия входа
        |----------------------------------------------------------------------
        | Сетап «пробой диапазона + ретест уровня» на 1h. Вход только после
        | подтверждённого закрепления за границей диапазона и возврата к ней.
        | Стоп ставится за экстремум структуры, цель — 2R.
        | Параметры откалиброваны на 28 днях истории BingX (обе половины
        | выборки прибыльные, PF ~1.7 при фильтре ширины диапазона 1.5–4.5 ATR).
        */
        'level_retest_enabled' => (bool) env('TRADING_LEVEL_RETEST_ENABLED', true),
        'level_retest_interval' => env('TRADING_LEVEL_RETEST_INTERVAL', '1h'), // рабочий таймфрейм
        'level_retest_lookback' => (int) env('TRADING_LEVEL_RETEST_LOOKBACK', 12), // свечей в диапазоне
        'level_retest_retest_window' => (int) env('TRADING_LEVEL_RETEST_WINDOW', 4), // окно ретеста (свечей)
        'level_retest_min_width_atr' => (float) env('TRADING_LEVEL_RETEST_MIN_WIDTH_ATR', 1.5), // мин. ширина диапазона в ATR
        'level_retest_max_width_atr' => (float) env('TRADING_LEVEL_RETEST_MAX_WIDTH_ATR', 4.5), // макс. ширина диапазона в ATR
        'level_retest_max_extension_atr' => (float) env('TRADING_LEVEL_RETEST_MAX_EXT_ATR', 0.8), // анти-погоня: макс. вынос за уровень
        'level_retest_ema_fast' => 8,   // быстрая EMA для подтверждения локального тренда
        'level_retest_ema_slow' => 21,  // медленная EMA
        'level_retest_retest_zone_atr' => (float) env('TRADING_LEVEL_RETEST_ZONE_ATR', 0.25), // зона подхода к уровню
        'level_retest_retest_max_extension_atr' => (float) env('TRADING_LEVEL_RETEST_RETEST_MAX_EXT_ATR', 1.0), // анти-погоня на свече ретеста: макс. отрыв close от уровня в ATR
        'level_retest_retest_body_atr' => (float) env('TRADING_LEVEL_RETEST_BODY_ATR', 0.05), // мин. тело свечи ретеста
        'level_retest_fail_atr' => (float) env('TRADING_LEVEL_RETEST_FAIL_ATR', 0.35), // потеря структуры до ретеста
        'level_retest_stop_buffer_atr' => (float) env('TRADING_LEVEL_RETEST_STOP_BUFFER_ATR', 0.15), // буфер стопа за экстремум
        'level_retest_min_stop_pct' => (float) env('TRADING_LEVEL_RETEST_MIN_STOP_PCT', 1.00), // мин. стоп (% цены): отсекаем микро-шум < 1.0% (диагностика 19.11.2026)
        'level_retest_max_stop_pct' => (float) env('TRADING_LEVEL_RETEST_MAX_STOP_PCT', 1.80), // макс. стоп (% цены) — шире не берём, риск неограничен
        'level_retest_htf_filter_enabled' => (bool) env('TRADING_LEVEL_RETEST_HTF_FILTER_ENABLED', true), // фильтр тренда 4H EMA50 (диагностика 19.11.2026)
        'level_retest_target_r' => (float) env('TRADING_LEVEL_RETEST_TARGET_R', 2.0), // цель в R
        'level_retest_max_hold_hours' => (int) env('TRADING_LEVEL_RETEST_MAX_HOLD_HOURS', 16), // тайм-стоп (часов)
        'level_retest_max_signal_age_minutes' => (int) env('TRADING_LEVEL_RETEST_MAX_SIGNAL_AGE_MINUTES', 15), // макс. возраст закрытой 1h-свечи ретеста (мин) для входа
        'level_retest_min_live_rr' => (float) env('TRADING_LEVEL_RETEST_MIN_LIVE_RR', 1.5), // мин. фактический R:R по текущей цене при открытии сделки

        /*
        |----------------------------------------------------------------------
        | SqueezeBreakoutStrategy — стратегия входа №2 (параллельная, 4H)
        |----------------------------------------------------------------------
        | Пробой сжатия волатильности BB(20, 2.0) + подтверждение объёмом (>= 1.3x)
        | и трендом 4H EMA50 (актив + BTC). Выход — скользящий Chandelier ATR
        | трейлинг-стоп (3.5 ATR) без потолка 2R. Проверена на 8.5 мес. 4H (PF 1.52,
        | 8/8 пар в плюсе, 3/3 периода) и 3 годах 1D (PF 1.59, 3/3 года).
        */
        'squeeze_breakout_enabled' => (bool) env('TRADING_SQUEEZE_BREAKOUT_ENABLED', true),
        'squeeze_interval' => env('TRADING_SQUEEZE_INTERVAL', '4h'),
        'squeeze_bb_period' => (int) env('TRADING_SQUEEZE_BB_PERIOD', 20),
        'squeeze_bb_std_mult' => (float) env('TRADING_SQUEEZE_BB_STD_MULT', 2.0),
        'squeeze_lookback' => (int) env('TRADING_SQUEEZE_LOOKBACK', 50),
        'squeeze_percentile' => (float) env('TRADING_SQUEEZE_PERCENTILE', 0.35),
        'squeeze_window' => (int) env('TRADING_SQUEEZE_WINDOW', 3),
        'squeeze_volume_mult' => (float) env('TRADING_SQUEEZE_VOLUME_MULT', 1.3),
        'squeeze_volume_period' => (int) env('TRADING_SQUEEZE_VOLUME_PERIOD', 20),
        'squeeze_ema_trend_period' => (int) env('TRADING_SQUEEZE_EMA_TREND_PERIOD', 50),
        'squeeze_init_stop_atr' => (float) env('TRADING_SQUEEZE_INIT_STOP_ATR', 2.0),
        'squeeze_trail_atr' => (float) env('TRADING_SQUEEZE_TRAIL_ATR', 3.5),
        // Внутрибаровая (5-мин) ступенчатая защита прибыли по R в «слепой зоне» Chandelier 3.5×ATR:
        // при пробое после сжатия ATR расширяется на +35..50%, из-за чего Chandelier не дотягивается
        // до безубытка вплоть до +2.4R. R-Lock закрывает эту зону (бэктест 10 мес.: +37.53R vs +33.00R,
        // PF 1.42 vs 1.33, DD -25%, 0 сливов с >= 1R), не мешая Chandelier вести тренды +3R..+10R.
        'squeeze_r_lock_enabled' => (bool) env('TRADING_SQUEEZE_R_LOCK_ENABLED', true),
        'squeeze_lock1_trigger_r' => (float) env('TRADING_SQUEEZE_LOCK1_TRIGGER_R', 1.00),
        'squeeze_lock1_stop_r' => (float) env('TRADING_SQUEEZE_LOCK1_STOP_R', 0.20),
        'squeeze_lock2_trigger_r' => (float) env('TRADING_SQUEEZE_LOCK2_TRIGGER_R', 1.40),
        'squeeze_lock2_stop_r' => (float) env('TRADING_SQUEEZE_LOCK2_STOP_R', 0.50),
        'squeeze_min_stop_pct' => (float) env('TRADING_SQUEEZE_MIN_STOP_PCT', 0.40),
        'squeeze_max_stop_pct' => (float) env('TRADING_SQUEEZE_MAX_STOP_PCT', 10.0),
        'squeeze_max_hold_hours' => (int) env('TRADING_SQUEEZE_MAX_HOLD_HOURS', 480), // 120 × 4h свечей = 20 дней
        'squeeze_max_signal_age_minutes' => (int) env('TRADING_SQUEEZE_MAX_SIGNAL_AGE_MINUTES', 30),
        // Динамическая защита для сетапов LevelRetest («пробой диапазона + ретест»):
        // Строго по R (бэктест 10 мес. с фильтром 4H EMA50 и min_stop 1.0%: BE @ 1.0R даёт
        // +5.66R / PF 1.08 против +0.63R / PF 1.01 без BE, сокращая сливы с >= 1R с 22 до 1).
        // Lock-profit и %-порог отключены, чтобы не душить тейки 2.0R на широких стопах.
        'level_retest_be_enabled' => (bool) env('TRADING_LEVEL_RETEST_BE_ENABLED', true),
        'level_retest_be_trigger_r' => (float) env('TRADING_LEVEL_RETEST_BE_TRIGGER_R', 1.00), // перенос в БУ при достижении 1.0R прибыли
        'level_retest_be_trigger_pct' => (float) env('TRADING_LEVEL_RETEST_BE_TRIGGER_PCT', 0.0), // отключено (триггер строго по R)
        'level_retest_be_buffer_pct' => (float) env('TRADING_LEVEL_RETEST_BE_BUFFER_PCT', 0.12), // отступ за точку входа для покрытия комиссий (%)
        'level_retest_lock_profit_enabled' => (bool) env('TRADING_LEVEL_RETEST_LOCK_PROFIT_ENABLED', false),
        'level_retest_lock_trigger_r' => (float) env('TRADING_LEVEL_RETEST_LOCK_TRIGGER_R', 1.30), // фиксация части прибыли при 1.30R (если включено)
        'level_retest_lock_stop_r' => (float) env('TRADING_LEVEL_RETEST_LOCK_STOP_R', 0.70), // уровень нового стопа при фиксации прибыли (+0.70R)
        'dynamic_protection_skip_signals' => [],

        /*
        |----------------------------------------------------------------------
        | Legacy: BounceStrategy (отключена, параметры сохранены для истории)
        |----------------------------------------------------------------------
        */
        'bounce_lookback_candles' => 10,  // Количество свечей для поиска локального минимума/максимума
        'bounce_level_approach_atr' => (float) env('TRADING_BOUNCE_LEVEL_APPROACH_ATR', 0.85), // Допустимая зона от уровня для теста (в ATR)
        'bounce_entry_zone_atr' => (float) env('TRADING_BOUNCE_ENTRY_ZONE_ATR', 0.65), // Допустимая зона для точки входа с учетом отскока (в ATR)
        'bounce_reversal_atr' => env('TRADING_BOUNCE_REVERSAL_ATR', 0.20),    // Требуемый отскок от экстремума (в ATR)
        'bounce_min_atr_percent' => 0.20, // Минимальный ATR в процентах от цены
        'bounce_stop_atr_buffer' => (float) env('TRADING_BOUNCE_STOP_ATR_BUFFER', 0.25), // Буфер стоп-лосса за уровнем/экстремумом (в ATR)
        'bounce_volume_multiplier' => (float) env('TRADING_BOUNCE_VOLUME_MULT', 0.90), // Мин. объем на триггерной свече отскока (0.90x от среднего)
        'bounce_climax_volume_mult' => (float) env('TRADING_BOUNCE_CLIMAX_MULT', 2.20), // Порог кульминации пробоя (падающий нож)
        
        // Настройки ордеров входа, тейк-профита, комиссий и защитного стопа
        'entry_order_type' => env('TRADING_ENTRY_ORDER_TYPE', 'MARKET'), // MARKET или LIMIT
        'entry_post_only' => (bool) env('TRADING_ENTRY_POST_ONLY', false), // вход как Post-Only (false предотвращает реджекты и adverse selection)
        'entry_limit_offset_pct' => (float) env('TRADING_ENTRY_LIMIT_OFFSET_PCT', 0.02), // отступ цены входа для гарантированной постановки в стакан (%)
        'entry_limit_timeout_minutes' => (int) env('TRADING_ENTRY_LIMIT_TIMEOUT_MINUTES', 5), // тайм-аут отмены неисполненного ордера входа (мин)
        'tp_order_type' => env('TRADING_TP_ORDER_TYPE', 'TAKE_PROFIT_MARKET'), // TAKE_PROFIT_MARKET (Taker 0.05%) или TAKE_PROFIT (Maker 0.02%)
        'tp_percent' => (float) env('TRADING_TP_PCT', 0.60),             // Профит Target 1 в процентах от цены
        'tp_multiplier' => 2.0,           // Во сколько раз Target 2 больше Target 1
        'min_stop_percent' => (float) env('TRADING_MIN_STOP_PCT', 0.40), // Минимальный порог стоп-лосса (% от цены входа, защита от микро-шума)
        'max_stop_percent' => (float) env('TRADING_MAX_STOP_PCT', 1.1), // Жесткий максимальный порог стоп-лосса (% от цены входа)
        'catastrophic_stop_percent' => 2.0, // Дальний защитный стоп-лосс на случай краха рынка
        'fee_maker_percent' => 0.02,      // Комиссия Maker (лимитный ордер)
        'fee_taker_percent' => 0.05,      // Комиссия Taker (рыночный ордер)

        // Настройки автоматического безубытка (Break-Even) и трейлинг-стопа
        'break_even_enabled' => (bool) env('TRADING_BE_ENABLED', true),
        'break_even_trigger_pct' => (float) env('TRADING_BE_TRIGGER_PCT', 0.38), // порог активации безубытка (+0.38% прибыли)
        'break_even_buffer_pct' => (float) env('TRADING_BE_BUFFER_PCT', 0.12),   // буфер комиссии (+0.12% от точки входа для гарантии чистой прибыли)
        'trailing_stop_enabled' => (bool) env('TRADING_TRAILING_ENABLED', true),
        'trailing_trigger_pct' => (float) env('TRADING_TRAILING_TRIGGER_PCT', 0.60), // порог активации трейлинга (+0.60% прибыли)
        'trailing_distance_pct' => (float) env('TRADING_TRAILING_DISTANCE_PCT', 0.25), // отступ трейлинга от пика (0.25%)
        'protection_min_shift_pct' => (float) env('TRADING_PROTECTION_MIN_SHIFT_PCT', 0.03), // мин. сдвиг для вызова moveStop (0.03%)

        // Настройки BtcLeadLagStrategy (опережающе-запаздывающий арбитраж за BTC)
        'lead_lag_enabled' => (bool) env('TRADING_LEAD_LAG_ENABLED', false),
        'lead_lag_btc_impulse_pct' => (float) env('TRADING_LEAD_LAG_BTC_IMPULSE_PCT', 0.40), // мин. импульс BTC (%) за 1-2 свечи
        'lead_lag_min_gap_pct' => (float) env('TRADING_LEAD_LAG_MIN_GAP_PCT', 0.25),         // мин. запаздывание альта относительно BTC (%)
        'lead_lag_cooldown_minutes' => (int) env('TRADING_LEAD_LAG_COOLDOWN_MINUTES', 5),    // кулдаун между импульсами (мин)
        'lead_lag_min_score' => (float) env('TRADING_LEAD_LAG_MIN_SCORE', 75.0),             // мин. скор для входа (%)
        'lead_lag_tp_percent' => (float) env('TRADING_LEAD_LAG_TP_PCT', 0.40),                // чистый профит Target 1 для импульса (%)
        'lead_lag_stop_atr' => (float) env('TRADING_LEAD_LAG_STOP_ATR', 1.0),                 // стоп-лосс в ATR от входа
    ],

    /*
    |--------------------------------------------------------------------------
    | Position and evaluation chart rendering
    |--------------------------------------------------------------------------
    | When enabled, each opened/closed position and evaluation gets a PNG chart.
    */
    'chart' => [
        'enabled' => (bool) env('TRADING_CHART', false),
        'positions_enabled' => (bool) env('TRADING_POSITION_CHART', false),
        'queue' => (bool) env('TRADING_CHART_QUEUE', true),
        'max_concurrent' => (int) env('TRADING_CHART_MAX_CONCURRENT', 1),
        'python_bin' => env('TRADING_CHART_PYTHON', 'python3'),
        'script' => env('TRADING_CHART_SCRIPT', base_path('scripts/render_position.py')),
        'window' => 60, // candles to plot
        'timeout' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Outcome chart rendering (post-evaluation follow-up)
    |--------------------------------------------------------------------------
    | Generates a follow-up chart after `after_candles` have closed since the setup.
    */
    'outcome_chart' => [
        'enabled' => (bool) env('TRADING_OUTCOME_CHART', true),
        'queue' => (bool) env('TRADING_OUTCOME_CHART_QUEUE', true),
        'limit' => (int) env('TRADING_OUTCOME_CHART_LIMIT', 5),
        'after_candles' => (int) env('TRADING_OUTCOME_AFTER_CANDLES', 30),
        'before_candles' => (int) env('TRADING_OUTCOME_BEFORE_CANDLES', 40),
    ],

    /*
    |--------------------------------------------------------------------------
    | Data & Charts Retention Cleanup
    |--------------------------------------------------------------------------
    | Number of days to keep strategy evaluation records, specs, and chart images.
    */
    'cleanup' => [
        'retention_days' => (int) env('TRADING_RETENTION_DAYS', 3),
    ],

];
