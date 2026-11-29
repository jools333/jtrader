<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Trading\DTO\EntrySignal;
use App\Trading\Enums\Direction;
use App\Trading\Enums\SignalType;
use App\Trading\Execution\BingX\BingXTradeExecutor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class BingXTradeExecutorTest extends TestCase
{
    public function test_open_position_formats_brackets_and_quantities_with_exact_symbol_precision(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/trade/allOpenOrders*' => Http::response(['code' => 0, 'data' => []]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'orderId' => 123456790,
                            'symbol' => 'ADA-USDT',
                            'positionSide' => 'SHORT',
                            'type' => 'STOP_MARKET',
                            'stopPrice' => 0.2555,
                        ],
                        [
                            'orderId' => 123456791,
                            'symbol' => 'ADA-USDT',
                            'positionSide' => 'SHORT',
                            'type' => 'TAKE_PROFIT_MARKET',
                            'stopPrice' => 0.2519,
                        ],
                    ],
                ],
            ]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 0,
                'data' => ['order' => ['orderId' => 123456789]],
            ]),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'entry_order_type' => 'MARKET',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        $signal = new EntrySignal(
            type: SignalType::Bounce,
            direction: Direction::Short,
            entryPrice: 0.2543,
            stop: 0.255502475,
            target1: 0.251896321,
            target2: 0.249492100,
            rrRatio: 2.0,
        );

        $res = $executor->openPosition($signal, 'ADA-USDT', 11529.85);
        $this->assertTrue($res->ok);
        $this->assertSame('123456789', $res->orderId);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/openApi/swap/v2/trade/order')) {
                return false;
            }

            $data = $request->data();

            // Quantity must be floored to 0 decimals for ADA-USDT
            $this->assertSame(11529.0, (float) $data['quantity']);

            // Brackets must be rounded to exactly 4 decimals
            $sl = json_decode($data['stopLoss'], true);
            $this->assertSame(0.2555, $sl['stopPrice']);

            $tp = json_decode($data['takeProfit'], true);
            $this->assertSame(0.2519, $tp['stopPrice']);

            return true;
        });
    }

    public function test_move_stop_rounds_to_symbol_contract_precision(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response(['code' => 0, 'data' => []]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 0,
                'data' => ['order' => ['orderId' => 987654321]],
            ]),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        $res = $executor->moveStop('SOL-USDT', Direction::Long, 120.208765, 15.6789);
        $this->assertTrue($res->ok);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/openApi/swap/v2/trade/order') || $request->method() !== 'POST') {
                return false;
            }

            $data = $request->data();
            // SOL has 3 decimals for price and 2 decimals for quantity
            $this->assertSame(120.209, (float) $data['stopPrice']);
            $this->assertSame(15.68, (float) $data['quantity']);

            return true;
        });
    }

    public function test_move_stop_queries_held_position_quantity_when_not_provided(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/user/positions*' => Http::response([
                'code' => 0,
                'data' => [
                    ['positionSide' => 'LONG', 'positionAmt' => '25.5432'],
                ],
            ]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response(['code' => 0, 'data' => []]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 0,
                'data' => ['order' => ['orderId' => 987654321]],
            ]),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        $res = $executor->moveStop('SOL-USDT', Direction::Long, 120.208765);
        $this->assertTrue($res->ok);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/openApi/swap/v2/trade/order') || $request->method() !== 'POST') {
                return false;
            }

            $data = $request->data();
            $this->assertSame(25.54, (float) $data['quantity']);

            return true;
        });
    }

    public function test_move_stop_cancels_old_stop_orders_on_success(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'orderId' => 111222333,
                            'positionSide' => 'LONG',
                            'type' => 'STOP_MARKET',
                        ],
                    ],
                ],
            ]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 0,
                'data' => ['order' => ['orderId' => 987654321]],
            ]),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        $res = $executor->moveStop('SOL-USDT', Direction::Long, 120.208765, 10.0);
        $this->assertTrue($res->ok);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/openApi/swap/v2/trade/order')
                && str_contains($request->url(), 'orderId=111222333');
        });
    }

    public function test_move_stop_preserves_old_stop_orders_if_new_stop_placement_fails(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'orderId' => 111222333,
                            'positionSide' => 'LONG',
                            'type' => 'STOP_MARKET',
                        ],
                    ],
                ],
            ]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 100001,
                'msg' => 'insufficient margin',
            ], 400),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        $res = $executor->moveStop('SOL-USDT', Direction::Long, 120.208765, 10.0);
        $this->assertFalse($res->ok);

        // Crucial: Old stop must NOT be deleted if new stop placement fails
        Http::assertNotSent(function (Request $request) {
            return $request->method() === 'DELETE';
        });
    }

    public function test_open_position_places_dedicated_stop_if_bracket_stop_missing_on_exchange(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/trade/allOpenOrders*' => Http::response(['code' => 0, 'data' => []]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response(['code' => 0, 'data' => ['orders' => []]]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 0,
                'data' => ['order' => ['orderId' => 123456789]],
            ]),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'entry_order_type' => 'MARKET',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        $signal = new EntrySignal(
            type: SignalType::Bounce,
            direction: Direction::Short,
            entryPrice: 0.2543,
            stop: 0.255502475,
            target1: 0.251896321,
            target2: 0.249492100,
            rrRatio: 2.0,
        );

        $res = $executor->openPosition($signal, 'ADA-USDT', 11529.85);
        $this->assertTrue($res->ok);

        // A second order request must have been sent specifically for the STOP_MARKET fallback
        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/openApi/swap/v2/trade/order')) {
                return false;
            }
            $data = $request->data();

            return ($data['type'] ?? '') === 'STOP_MARKET' && (float) ($data['stopPrice'] ?? 0) === 0.2555;
        });

        // And a dedicated TAKE_PROFIT_MARKET fallback must also have been sent
        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), '/openApi/swap/v2/trade/order')) {
                return false;
            }
            $data = $request->data();

            return ($data['type'] ?? '') === 'TAKE_PROFIT_MARKET'
                && (float) ($data['stopPrice'] ?? 0) === 0.2519
                && ($data['side'] ?? '') === 'BUY'
                && ($data['positionSide'] ?? '') === 'SHORT';
        });
    }

    public function test_open_position_does_not_place_take_profit_fallback_when_target1_is_zero(): void
    {
        Http::fake([
            'https://open-api.bingx.com/openApi/swap/v2/trade/allOpenOrders*' => Http::response(['code' => 0, 'data' => []]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/openOrders*' => Http::response(['code' => 0, 'data' => ['orders' => []]]),
            'https://open-api.bingx.com/openApi/swap/v2/trade/order*' => Http::response([
                'code' => 0,
                'data' => ['order' => ['orderId' => 123456789]],
            ]),
        ]);

        $executor = new BingXTradeExecutor(
            http: $this->app->make(\Illuminate\Http\Client\Factory::class),
            config: [
                'api_key' => 'fake-key',
                'api_secret' => 'fake-secret',
                'entry_order_type' => 'MARKET',
                'base_url' => 'https://open-api.bingx.com',
            ],
        );

        // SqueezeBreakout has target1 = 0.0 (Chandelier trailing stop, no fixed TP)
        $signal = new EntrySignal(
            type: SignalType::SqueezeBreakout,
            direction: Direction::Long,
            entryPrice: 100.0,
            stop: 96.0,
            target1: 0.0,
            target2: 0.0,
            rrRatio: 3.0,
        );

        $res = $executor->openPosition($signal, 'SOL-USDT', 10.0);
        $this->assertTrue($res->ok);

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), '/openApi/swap/v2/trade/order')
                && ($request->data()['type'] ?? '') === 'STOP_MARKET';
        });

        Http::assertNotSent(function (Request $request) {
            return str_contains($request->url(), '/openApi/swap/v2/trade/order')
                && in_array($request->data()['type'] ?? '', ['TAKE_PROFIT_MARKET', 'TAKE_PROFIT'], true);
        });
    }
}
