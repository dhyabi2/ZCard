<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentChannel;
use App\Models\Product;
use App\Models\User;
use App\Payment\Contracts\Payable;
use App\Payment\Drivers\NanoDriver;
use App\Support\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Nano(XNO)直收驱动:唯一 raw 金额、nano: 二维码、链上核对(block_info)、
 * payments:check-nano 到账确认与 send 块哈希去重。RPC 全部用 Http::fake,不访问网络。
 */
class NanoPaymentTest extends TestCase
{
    use RefreshDatabase;

    /** 创世账户地址(公开地址),仅作测试用收款地址 */
    private const WALLET = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';

    private const PAYER = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';

    private const RPC = 'https://rpc.test/proxy';

    private function config(array $extra = []): array
    {
        return array_merge([
            'wallet_address' => self::WALLET,
            'xno_price' => '1.6',
            'rpc_url' => self::RPC,
            'expire_minutes' => 30,
        ], $extra);
    }

    private function hash(string $seed): string
    {
        return strtoupper(hash('sha256', $seed));
    }

    private function payable(string $no, int $fen): Payable
    {
        return new class($no, $fen) implements Payable
        {
            public function __construct(private string $no, private int $fen) {}

            public function getPayableKey(): string
            {
                return $this->no;
            }

            public function getPayableAmount(): int
            {
                return $this->fen;
            }

            public function getPayableType(): string
            {
                return 'order';
            }
        };
    }

    private function makeChannel(array $config = []): PaymentChannel
    {
        return PaymentChannel::create([
            'name' => 'Nano',
            'code' => 'nano',
            'driver' => NanoDriver::class,
            'enabled' => true,
            'config' => $this->config($config),
        ]);
    }

    private function makeOrder(string $orderNo, int $amountFen): Order
    {
        $merchant = Merchant::firstOrCreate(
            ['slug' => 't'],
            ['user_id' => User::factory()->create()->id, 'name' => 'T', 'status' => 1, 'commission_rate' => 0],
        );
        $product = Product::create([
            'merchant_id' => $merchant->id,
            'name' => '测试商品',
            'slug' => 'test-product-'.bin2hex(random_bytes(4)),
            'price' => $amountFen,
            'factory_price' => 0,
            'status' => 1,
        ]);
        $order = Order::create([
            'order_no' => $orderNo,
            'merchant_id' => $merchant->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'amount' => $amountFen,
            'cost' => 0,
            'status' => 'pending',
            'delivery_status' => 'pending',
            'fulfillment_type_snapshot' => 'manual',
        ]);
        Payment::create([
            'order_id' => $order->id,
            'channel' => 'nano',
            'amount' => $amountFen,
            'charged_amount' => $amountFen,
            'charged_currency' => 'XNO',
            'status' => 'pending',
        ]);

        return $order;
    }

    /** 伪造节点:receivable / account_history / block_info 按 action 分发 */
    private function fakeNode(array $receivable = [], array $history = [], array $blocks = []): void
    {
        Http::fake([
            self::RPC => function ($request) use ($receivable, $history, $blocks) {
                $body = $request->data();

                return match ($body['action'] ?? '') {
                    'receivable' => Http::response(['blocks' => $receivable ?: '']),
                    'account_history' => Http::response(['account' => self::WALLET, 'history' => $history]),
                    'block_info' => isset($blocks[$body['hash']])
                        ? Http::response($blocks[$body['hash']])
                        : Http::response(['error' => 'Block not found']),
                    default => Http::response(['error' => 'unknown action'], 400),
                };
            },
        ]);
    }

    private function sendBlock(string $amountRaw, string $to = self::WALLET, string $confirmed = 'true'): array
    {
        return [
            'block_account' => self::PAYER,
            'amount' => $amountRaw,
            'confirmed' => $confirmed,
            'subtype' => 'send',
            'contents' => ['type' => 'state', 'link_as_account' => $to],
        ];
    }

    public function test_address_format_is_validated(): void
    {
        $this->assertTrue(NanoDriver::isValidAddress(self::WALLET));
        $this->assertTrue(NanoDriver::isValidAddress(self::PAYER));
        $this->assertFalse(NanoDriver::isValidAddress('nano_123'));
        // Nano base32 不含 0/2/l/v
        $this->assertFalse(NanoDriver::isValidAddress(substr(self::WALLET, 0, -1).'0'));
        $this->assertFalse(NanoDriver::isValidAddress('0x52908400098527886E0F7030069857D2E4169EE7'));
    }

    public function test_expected_raw_is_unique_per_order_and_keeps_six_decimals(): void
    {
        $driver = new NanoDriver;
        // 16.00 元 / 1.6 = 10 XNO
        $a = $driver->expectedRaw('ORD-A', 1600, '1.6');
        $b = $driver->expectedRaw('ORD-B', 1600, '1.6');

        $this->assertNotSame($a, $b);
        $this->assertSame('10', bcdiv($a, NanoDriver::RAW_PER_XNO, 0));
        $tag = bcmod($a, '1000000000000000000000000');
        $this->assertSame(1, bccomp($tag, '0'));
        $this->assertSame(-1, bccomp($tag, '1000000'));
        // 同一订单两次计算结果一致(下单与核对共用)
        $this->assertSame($a, $driver->expectedRaw('ORD-A', 1600, '1.6'));
    }

    public function test_invalid_price_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        (new NanoDriver)->expectedRaw('ORD-A', 1600, '1e3');
    }

    public function test_pay_returns_nano_uri_qrcode(): void
    {
        $driver = new NanoDriver;
        $result = $driver->pay($this->payable('ORD-QR', 800), $this->config());
        $raw = $driver->expectedRaw('ORD-QR', 800, '1.6');

        $this->assertSame('qrcode', $result->type);
        $this->assertSame('nano:'.self::WALLET.'?amount='.$raw, $result->qrcodeContent);
    }

    public function test_pay_refuses_bad_wallet_address(): void
    {
        $this->expectException(\RuntimeException::class);
        (new NanoDriver)->pay($this->payable('ORD-QR', 800), $this->config(['wallet_address' => 'nano_123']));
    }

    public function test_find_incoming_checks_receivable_then_history_and_skips_used_blocks(): void
    {
        $driver = new NanoDriver;
        $raw = $driver->expectedRaw('ORD-F', 1600, '1.6');
        $pending = $this->hash('pending');
        $received = $this->hash('received');

        $this->fakeNode(
            receivable: [$this->hash('other') => ['amount' => '1000', 'source' => self::PAYER], $pending => ['amount' => $raw, 'source' => self::PAYER]],
            history: [['type' => 'state', 'subtype' => 'receive', 'amount' => $raw, 'link' => $received, 'hash' => $this->hash('recv-block')]],
        );

        $this->assertSame($pending, $driver->findIncoming($this->config(), $raw));
        $this->assertSame($received, $driver->findIncoming($this->config(), $raw, [$pending]));
        $this->assertNull($driver->findIncoming($this->config(), $raw, [$pending, $received]));
        $this->assertNull($driver->findIncoming($this->config(), bcadd($raw, '1')));
    }

    public function test_check_command_confirms_order_and_records_block(): void
    {
        $this->makeChannel();
        $order = $this->makeOrder('ORD-NANO-1', 1600);
        $raw = (new NanoDriver)->expectedRaw('ORD-NANO-1', 1600, '1.6');
        $send = $this->hash('send-1');

        $this->fakeNode(receivable: [$send => ['amount' => $raw, 'source' => self::PAYER]], blocks: [$send => $this->sendBlock($raw)]);

        $this->artisan('payments:check-nano')->assertSuccessful();

        $this->assertSame('paid', $order->fresh()->status);
        $payment = Payment::where('order_id', $order->id)->first();
        $this->assertSame('success', $payment->status);
        $this->assertSame($send, $payment->channel_order_no);
    }

    public function test_one_transfer_cannot_confirm_two_orders(): void
    {
        $this->makeChannel();
        $order = $this->makeOrder('ORD-NANO-3', 1600);
        $raw = (new NanoDriver)->expectedRaw('ORD-NANO-3', 1600, '1.6');
        $send = $this->hash('send-3');
        $this->fakeNode(blocks: [$send => $this->sendBlock($raw)]);

        // 该 send 块已确认过另一笔流水 → 再次使用即失败
        $used = Payment::create([
            'channel' => 'nano', 'amount' => 1600, 'charged_amount' => 1600, 'charged_currency' => 'XNO',
            'status' => 'success', 'channel_order_no' => $send,
        ]);
        $callback = ['out_trade_no' => 'ORD-NANO-3', 'amount' => 1600, 'block' => $send];
        $this->post('/api/payments/callback/nano', $callback)->assertOk()->assertSee('fail');
        $this->assertSame('pending', $order->fresh()->status);

        // 对照:块哈希未被占用时同一回调可确认(链上核对通过)
        $used->delete();
        $this->post('/api/payments/callback/nano', $callback)->assertOk()->assertSee('success');
        $this->assertSame('paid', $order->fresh()->status);
        // 回调路径同样记录块哈希,之后同一转账不能再确认其他流水
        $this->assertSame($send, Payment::where('order_id', $order->id)->value('channel_order_no'));
    }

    public function test_command_skips_pending_payments_with_identical_amounts(): void
    {
        $driver = new NanoDriver;
        // 找两个订单号:同价时订单标记碰撞 → 应付 raw 完全相同
        $seen = [];
        for ($i = 0; ; $i++) {
            $raw = $driver->expectedRaw('ORD-C-'.$i, 1600, '1.6');
            if (isset($seen[$raw])) {
                [$a, $b] = [$seen[$raw], 'ORD-C-'.$i];
                break;
            }
            $seen[$raw] = 'ORD-C-'.$i;
        }

        $this->makeChannel();
        $first = $this->makeOrder($a, 1600);
        $second = $this->makeOrder($b, 1600);
        $send = $this->hash('send-collide');
        $this->fakeNode(receivable: [$send => ['amount' => $raw, 'source' => self::PAYER]], blocks: [$send => $this->sendBlock($raw)]);

        $this->artisan('payments:check-nano')->assertSuccessful();

        $this->assertSame('pending', $first->fresh()->status);
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_command_ignores_payments_older_than_the_window(): void
    {
        $this->makeChannel(['expire_minutes' => 30]);
        $order = $this->makeOrder('ORD-NANO-5', 1600);
        Payment::where('order_id', $order->id)->update(['created_at' => now()->subMinutes(31)]);
        $raw = (new NanoDriver)->expectedRaw('ORD-NANO-5', 1600, '1.6');
        $send = $this->hash('send-5');
        $this->fakeNode(receivable: [$send => ['amount' => $raw, 'source' => self::PAYER]], blocks: [$send => $this->sendBlock($raw)]);

        $this->artisan('payments:check-nano')->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_forged_callbacks_fail_closed(): void
    {
        $this->makeChannel();
        $order = $this->makeOrder('ORD-NANO-4', 1600);
        $raw = (new NanoDriver)->expectedRaw('ORD-NANO-4', 1600, '1.6');
        $other = 'nano_3qbyt454tuybjt54t13ten5t8yqegmf78b5bqippp3f7xugriweddy39ehmm';

        $this->fakeNode(blocks: [
            $this->hash('short') => $this->sendBlock(bcsub($raw, '1')),
            $this->hash('unconfirmed') => $this->sendBlock($raw, confirmed: 'false'),
            $this->hash('elsewhere') => $this->sendBlock($raw, to: $other),
            $this->hash('receive') => ['amount' => $raw, 'confirmed' => 'true', 'subtype' => 'receive', 'contents' => ['type' => 'state', 'link_as_account' => self::WALLET]],
        ]);

        foreach (['short', 'unconfirmed', 'elsewhere', 'receive', 'missing'] as $case) {
            $this->post('/api/payments/callback/nano', ['out_trade_no' => 'ORD-NANO-4', 'amount' => 1600, 'block' => $this->hash($case)])
                ->assertOk()->assertSee('fail');
        }
        // 声称更低金额:链上金额对不上(且与流水金额不符)
        $this->post('/api/payments/callback/nano', ['out_trade_no' => 'ORD-NANO-4', 'amount' => 1, 'block' => $this->hash('short')])
            ->assertOk()->assertSee('fail');

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_driver_is_discovered_for_admin_channel_list(): void
    {
        $codes = array_column(app(PaymentService::class)->discoverDrivers(), 'code');
        $this->assertContains('nano', $codes);
    }
}
