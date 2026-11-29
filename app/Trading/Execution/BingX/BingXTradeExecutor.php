<?php

declare(strict_types=1);

namespace App\Trading\Execution\BingX;

use App\Trading\Contracts\TradeExecutorInterface;
use App\Trading\DTO\EntrySignal;
use App\Trading\Enums\Direction;
use App\Trading\Execution\OrderResult;
use App\Trading\Support\ContractPrecision;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BingX USDT-M perpetual order routing (signed private endpoints).
 *
 * Opens a MARKET position with attached TAKE_PROFIT (target1) and STOP_LOSS,
 * and supports partial closes / stop relocation. All BingX-specific request
 * shaping and HMAC-SHA256 signing is contained here, behind
 * {@see TradeExecutorInterface}.
 *
 * NOTE: requires real API credentials and outbound network access. In this dev
 * sandbox the containers cannot reach BingX, so {@see PaperTradeExecutor} is
 * the configured default; this class is exercised against the live venue only.
 */
final class BingXTradeExecutor implements TradeExecutorInterface
{
    /** @param array<string, mixed> $config the `exchange.drivers.bingx` block */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {}

    public function name(): string
    {
        return $this->isDemo() ? 'BingX (VST demo)' : 'BingX';
    }

    /** Whether orders route to the BingX demo (virtual USDT / VST) environment. */
    private function isDemo(): bool
    {
        return (bool) ($this->config['demo'] ?? false);
    }

    /** Order-routing host — the VST demo host when demo mode is on. */
    private function baseUrl(): string
    {
        $url = $this->isDemo()
            ? ($this->config['base_url_demo'] ?? 'https://open-api-vst.bingx.com')
            : ($this->config['base_url'] ?? '');

        return rtrim((string) $url, '/');
    }

    /** Configured HTTP client for signed BingX endpoints with guaranteed IPv4 resolution. */
    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        $key = (string) ($this->config['api_key'] ?? '');

        return $this->http
            ->baseUrl($this->baseUrl())
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->withHeaders(['X-BX-APIKEY' => $key])
            ->withOptions(['force_ip_resolve' => 'v4']);
    }

    public function openPosition(EntrySignal $signal, string $symbol, float $quantity): OrderResult
    {
        // Cancel any lingering open/limit orders for this symbol before placing a new one.
        $this->cancelAllOrders($symbol);

        $side = $signal->direction === Direction::Long ? 'BUY' : 'SELL';
        $positionSide = $signal->direction === Direction::Long ? 'LONG' : 'SHORT';
        $tpType = (string) ($this->config['tp_order_type'] ?? config('trading.agent.tp_order_type', 'TAKE_PROFIT'));

        $entryType = strtoupper((string) ($this->config['entry_order_type'] ?? config('trading.agent.entry_order_type', 'LIMIT')));
        $postOnly = (bool) ($this->config['entry_post_only'] ?? config('trading.agent.entry_post_only', false));
        $offsetPct = (float) ($this->config['entry_limit_offset_pct'] ?? config('trading.agent.entry_limit_offset_pct', 0.02)) / 100.0;

        $entryPrice = $signal->entryPrice;
        if ($postOnly && $offsetPct > 0.0) {
            // Для LONG ставим чуть ниже рынка (в Bid), для SHORT чуть выше рынка (в Ask)
            $entryPrice = $signal->direction === Direction::Long
                ? $entryPrice * (1.0 - $offsetPct)
                : $entryPrice * (1.0 + $offsetPct);
        }
        $entryPrice = ContractPrecision::roundPrice($entryPrice, $symbol);

        $priceDecimals = ContractPrecision::priceDecimals($symbol, $signal->entryPrice);
        $minTick = 10 ** (-$priceDecimals);

        // Ensure rounded stop & TP do not collapse into entry price
        $stopPrice = ContractPrecision::roundPrice($signal->stop, $symbol);
        $hasTakeProfit = $signal->target1 > 0.0;
        $target1 = $hasTakeProfit ? ContractPrecision::roundPrice($signal->target1, $symbol) : 0.0;

        if ($signal->direction === Direction::Long) {
            if ($stopPrice >= $entryPrice) {
                $stopPrice = round($entryPrice - $minTick, $priceDecimals);
            }
            if ($hasTakeProfit && $target1 <= $entryPrice) {
                $target1 = round($entryPrice + $minTick, $priceDecimals);
            }
        } else {
            if ($stopPrice <= $entryPrice) {
                $stopPrice = round($entryPrice + $minTick, $priceDecimals);
            }
            if ($hasTakeProfit && $target1 >= $entryPrice) {
                $target1 = round($entryPrice - $minTick, $priceDecimals);
            }
        }

        $tpPrice = $tpType === 'TAKE_PROFIT' ? $target1 : null;
        $orderQuantity = ContractPrecision::roundQuantity($quantity, $symbol);

        $params = [
            'symbol' => $symbol,
            'side' => $side,
            'positionSide' => $positionSide,
            'type' => $entryType,
            'quantity' => $orderQuantity,
            // Server-side protective stop so the position is covered even if
            // the agent process dies between bars.
            'stopLoss' => $this->bracket('STOP_MARKET', $stopPrice),
        ];

        if ($hasTakeProfit) {
            $params['takeProfit'] = $this->bracket($tpType, $target1, $tpPrice);
        }

        if ($entryType === 'LIMIT') {
            $params['price'] = $entryPrice;
            if ($postOnly) {
                $params['timeInForce'] = 'PostOnly';
            }
        }

        $result = $this->send('/openApi/swap/v2/trade/order', $params);

        if ($result->ok && $entryType === 'MARKET') {
            // Give BingX a brief moment to materialize attached bracket sub-orders
            // before inspecting openOrders, preventing unnecessary duplicate fallbacks.
            if (! app()->runningUnitTests()) {
                usleep(500_000);
            }

            // Verify that protective stop and take-profit orders exist on the exchange.
            // If BingX dropped the inline bracket parameters, place dedicated orders
            // immediately so the position is never left naked or missing its 2R target.
            if (! $this->hasOpenStopOrder($symbol, $positionSide)) {
                Log::warning("[trade_executor] Bracket stop not detected on BingX for {$symbol} {$positionSide}. Placing dedicated STOP_MARKET order at {$stopPrice}.");
                $this->moveStop($symbol, $signal->direction, $stopPrice, $orderQuantity);
            }

            if ($hasTakeProfit && ! $this->hasOpenTakeProfitOrder($symbol, $positionSide)) {
                Log::warning("[trade_executor] Bracket take-profit not detected on BingX for {$symbol} {$positionSide}. Placing dedicated {$tpType} order at {$target1}.");
                $this->placeTakeProfit($symbol, $signal->direction, $target1, $orderQuantity, $tpType);
            }
        }

        return $result;
    }

    public function closePosition(string $symbol, Direction $direction, int $percent): OrderResult
    {
        // BingX hedge mode: close via one-click flat (100%) or a plain market
        // order on the opposite side (partial). reduceOnly is not allowed in
        // hedge mode — positionSide alone identifies which leg to reduce.
        if ($percent >= 100) {
            $result = $this->send('/openApi/swap/v2/trade/closeAllPositions', [
                'symbol' => $symbol,
            ]);
            // Clean up any pending limit entries or stops for this symbol.
            $this->cancelAllOrders($symbol);

            return $result;
        }

        $positionSide = $direction === Direction::Long ? 'LONG' : 'SHORT';
        $qty = $this->queryPositionQty($symbol, $positionSide);
        if ($qty <= 0.0) {
            return OrderResult::failure("No open {$positionSide} position found for {$symbol}.");
        }

        $closeQty = ContractPrecision::roundQuantity($qty * $percent / 100.0, $symbol);
        $side = $direction === Direction::Long ? 'SELL' : 'BUY';

        return $this->send('/openApi/swap/v2/trade/order', [
            'symbol' => $symbol,
            'side' => $side,
            'positionSide' => $positionSide,
            'type' => 'MARKET',
            'quantity' => $closeQty,
        ]);
    }

    public function moveStop(string $symbol, Direction $direction, float $newStop, ?float $quantity = null): OrderResult
    {
        $positionSide = $direction === Direction::Long ? 'LONG' : 'SHORT';
        $side = $direction === Direction::Long ? 'SELL' : 'BUY';

        $qty = ($quantity !== null && $quantity > 0.0) ? $quantity : $this->queryPositionQty($symbol, $positionSide);
        if ($qty <= 0.0) {
            Log::warning("[trade_executor] Cannot relocate stop for {$symbol} {$positionSide}: no open position quantity found.");

            return OrderResult::failure("Cannot relocate stop for {$symbol} {$positionSide}: no open position quantity found.");
        }

        $orderQuantity = ContractPrecision::roundQuantity($qty, $symbol);
        $roundedStop = ContractPrecision::roundPrice($newStop, $symbol);

        // Find existing stop order IDs before placing the new one, so if placement
        // fails the trade is never left unprotected.
        $oldStopOrderIds = $this->getOpenStopOrderIds($symbol, $positionSide);

        $result = $this->send('/openApi/swap/v2/trade/order', [
            'symbol' => $symbol,
            'side' => $side,
            'positionSide' => $positionSide,
            'type' => 'STOP_MARKET',
            'stopPrice' => $roundedStop,
            'quantity' => $orderQuantity,
        ]);

        if ($result->ok) {
            // Cancel older stop orders now that the new one is confirmed on the exchange
            foreach ($oldStopOrderIds as $oldOrderId) {
                $this->cancelOrder($symbol, $oldOrderId);
            }
        } else {
            Log::error("[trade_executor] Failed to relocate stop for {$symbol} {$positionSide} to {$roundedStop}: {$result->error}");
        }

        return $result;
    }

    public function balance(): float
    {
        $key = (string) ($this->config['api_key'] ?? '');
        $secret = (string) ($this->config['api_secret'] ?? '');
        if ($key === '' || $secret === '') {
            return 0.0;
        }

        $params = ['timestamp' => (int) (microtime(true) * 1000)];
        $query = http_build_query($params);
        $signature = hash_hmac('sha256', $query, $secret);

        try {
            $response = $this->http
                ->baseUrl($this->baseUrl())
                ->timeout((int) ($this->config['timeout'] ?? 15))
                ->withHeaders(['X-BX-APIKEY' => $key])
                ->get('/openApi/swap/v2/user/balance', $params + ['signature' => $signature]);

            $payload = (array) $response->json();
        } catch (Throwable) {
            return 0.0;
        }

        if (($payload['code'] ?? -1) !== 0) {
            return 0.0;
        }

        $b = (array) ($payload['data']['balance'] ?? []);

        return (float) ($b['availableMargin'] ?? $b['equity'] ?? 0.0);
    }

    /** @return string JSON for a BingX bracket (TP/SL) sub-order. */
    private function bracket(string $type, float $stopPrice, ?float $price = null): string
    {
        $payload = ['type' => $type, 'stopPrice' => $stopPrice];
        if ($price !== null && $type === 'TAKE_PROFIT') {
            $payload['price'] = $price;
        }

        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /** Current held quantity for a given positionSide; 0.0 if not found or error. */
    private function queryPositionQty(string $symbol, string $positionSide): float
    {
        $key = (string) ($this->config['api_key'] ?? '');
        $secret = (string) ($this->config['api_secret'] ?? '');

        $params = ['symbol' => $symbol, 'timestamp' => (int) (microtime(true) * 1000)];
        ksort($params);
        $query = http_build_query($params);
        $signature = hash_hmac('sha256', $query, $secret);

        try {
            $response = $this->client()
                ->get('/openApi/swap/v2/user/positions', $params + ['signature' => $signature]);

            $payload = (array) $response->json();
        } catch (Throwable) {
            return 0.0;
        }

        if (($payload['code'] ?? -1) !== 0) {
            return 0.0;
        }

        foreach ((array) ($payload['data'] ?? []) as $pos) {
            if (($pos['positionSide'] ?? '') === $positionSide) {
                return abs((float) ($pos['positionAmt'] ?? 0.0));
            }
        }

        return 0.0;
    }

    /**
     * Fetch all open orders on `symbol` for account.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchOpenOrders(string $symbol): array
    {
        $key = (string) ($this->config['api_key'] ?? '');
        $secret = (string) ($this->config['api_secret'] ?? '');
        if ($key === '' || $secret === '') {
            return [];
        }

        $params = ['symbol' => $symbol, 'timestamp' => (int) (microtime(true) * 1000)];
        ksort($params);
        $query = http_build_query($params);
        $signature = hash_hmac('sha256', $query, $secret);

        try {
            $response = $this->client()
                ->get('/openApi/swap/v2/trade/openOrders', $params + ['signature' => $signature]);

            $payload = (array) $response->json();
        } catch (Throwable) {
            return [];
        }

        if (($payload['code'] ?? -1) !== 0) {
            return [];
        }

        return (array) ($payload['data']['orders'] ?? []);
    }

    /**
     * Get IDs of all open protective stop orders on `symbol` for `positionSide`.
     *
     * @return list<string>
     */
    private function getOpenStopOrderIds(string $symbol, string $positionSide): array
    {
        $ids = [];
        foreach ($this->fetchOpenOrders($symbol) as $order) {
            if (
                ($order['positionSide'] ?? '') === $positionSide
                && in_array($order['type'] ?? '', ['STOP_MARKET', 'STOP'], true)
                && isset($order['orderId'])
            ) {
                $ids[] = (string) $order['orderId'];
            }
        }

        return $ids;
    }

    /**
     * Whether an open protective stop order (STOP_MARKET or STOP) exists on `symbol` for `positionSide`.
     */
    public function hasOpenStopOrder(string $symbol, string $positionSide): bool
    {
        return ! empty($this->getOpenStopOrderIds($symbol, $positionSide));
    }

    /**
     * Whether an open take-profit order (TAKE_PROFIT_MARKET or TAKE_PROFIT) exists on `symbol` for `positionSide`.
     */
    public function hasOpenTakeProfitOrder(string $symbol, string $positionSide): bool
    {
        foreach ($this->fetchOpenOrders($symbol) as $order) {
            if (
                ($order['positionSide'] ?? '') === $positionSide
                && in_array($order['type'] ?? '', ['TAKE_PROFIT_MARKET', 'TAKE_PROFIT'], true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Place a dedicated take-profit order on BingX when the inline bracket was dropped.
     */
    public function placeTakeProfit(
        string $symbol,
        Direction $direction,
        float $targetPrice,
        ?float $quantity = null,
        string $tpType = 'TAKE_PROFIT_MARKET',
    ): OrderResult {
        $positionSide = $direction === Direction::Long ? 'LONG' : 'SHORT';
        $side = $direction === Direction::Long ? 'SELL' : 'BUY';

        $qty = ($quantity !== null && $quantity > 0.0) ? $quantity : $this->queryPositionQty($symbol, $positionSide);
        if ($qty <= 0.0) {
            Log::warning("[trade_executor] Cannot place take-profit for {$symbol} {$positionSide}: no open position quantity found.");

            return OrderResult::failure("Cannot place take-profit for {$symbol} {$positionSide}: no open position quantity found.");
        }

        $orderQuantity = ContractPrecision::roundQuantity($qty, $symbol);
        $roundedTarget = ContractPrecision::roundPrice($targetPrice, $symbol);
        $orderType = in_array($tpType, ['TAKE_PROFIT', 'TAKE_PROFIT_MARKET'], true) ? $tpType : 'TAKE_PROFIT_MARKET';

        $params = [
            'symbol' => $symbol,
            'side' => $side,
            'positionSide' => $positionSide,
            'type' => $orderType,
            'stopPrice' => $roundedTarget,
            'quantity' => $orderQuantity,
        ];

        if ($orderType === 'TAKE_PROFIT') {
            $params['price'] = $roundedTarget;
        }

        $result = $this->send('/openApi/swap/v2/trade/order', $params);

        if (! $result->ok) {
            Log::error("[trade_executor] Failed to place dedicated {$orderType} for {$symbol} {$positionSide} at {$roundedTarget}: {$result->error}");
        }

        return $result;
    }

    /**
     * Cancel all open STOP_MARKET orders on `symbol` for `positionSide`.
     * Best-effort: failures are silently ignored so moveStop can still place
     * the new order.
     */
    private function cancelStopOrders(string $symbol, string $positionSide): void
    {
        foreach ($this->getOpenStopOrderIds($symbol, $positionSide) as $orderId) {
            $this->cancelOrder($symbol, $orderId);
        }
    }

    /** Cancel a single order by ID; failures are silently swallowed. */
    private function cancelOrder(string $symbol, string $orderId): void
    {
        $key = (string) ($this->config['api_key'] ?? '');
        $secret = (string) ($this->config['api_secret'] ?? '');

        $params = ['symbol' => $symbol, 'orderId' => $orderId, 'timestamp' => (int) (microtime(true) * 1000)];
        ksort($params);
        $query = http_build_query($params);
        $signature = hash_hmac('sha256', $query, $secret);

        try {
            $this->client()
                ->delete('/openApi/swap/v2/trade/order?'.$query.'&signature='.$signature);
        } catch (Throwable) {
            // best-effort
        }
    }

    /** Cancel all open orders for `symbol`; failures are silently swallowed. */
    private function cancelAllOrders(string $symbol): void
    {
        $key = (string) ($this->config['api_key'] ?? '');
        $secret = (string) ($this->config['api_secret'] ?? '');
        if ($key === '' || $secret === '') {
            return;
        }

        $params = ['symbol' => $symbol, 'timestamp' => (int) (microtime(true) * 1000)];
        ksort($params);
        $query = http_build_query($params);
        $signature = hash_hmac('sha256', $query, $secret);

        try {
            $this->client()
                ->delete('/openApi/swap/v2/trade/allOpenOrders?'.$query.'&signature='.$signature);
        } catch (Throwable) {
            // best-effort
        }
    }

    /**
     * Sign and POST a request to BingX; normalise the response to an OrderResult.
     *
     * @param  array<string, mixed>  $params
     */
    private function send(string $path, array $params): OrderResult
    {
        $key = (string) ($this->config['api_key'] ?? '');
        $secret = (string) ($this->config['api_secret'] ?? '');
        if ($key === '' || $secret === '') {
            return OrderResult::failure('BingX API credentials are not configured.');
        }

        $params['timestamp'] = (int) (microtime(true) * 1000);
        ksort($params);
        $query = http_build_query($params);
        $signature = hash_hmac('sha256', $query, $secret);

        try {
            $response = $this->client()
                ->asForm()
                ->post($path.'?signature='.$signature, $params);

            $payload = (array) $response->json();
        } catch (Throwable $e) {
            return OrderResult::failure($e->getMessage());
        }

        if (($payload['code'] ?? -1) !== 0) {
            return OrderResult::failure((string) ($payload['msg'] ?? 'unknown error'), $payload);
        }

        $orderId = $payload['data']['order']['orderId'] ?? $payload['data']['orderId'] ?? null;

        return OrderResult::success($orderId === null ? null : (string) $orderId, $payload);
    }
}
