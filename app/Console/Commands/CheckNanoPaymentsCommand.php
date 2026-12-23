<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentChannel;
use App\Models\Recharge;
use App\Payment\Drivers\NanoDriver;
use App\Support\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Nano(XNO)到账检查:扫描 Nano 通道的待支付流水,在链上找到金额一致的转入后
 * 走统一回调流程(PaymentService::handleCallback),并记录 send 块哈希防止重复确认。
 */
class CheckNanoPaymentsCommand extends Command
{
    protected $signature = 'payments:check-nano';

    protected $description = '检查 Nano (XNO) 通道待支付流水的链上到账';

    public function handle(PaymentService $payments): int
    {
        $driver = new NanoDriver;
        $confirmed = 0;

        $channels = PaymentChannel::where('enabled', true)->where('driver', NanoDriver::class)->get();
        foreach ($channels as $channel) {
            $config = $channel->config ?? [];
            $minutes = max(1, (int) ($config['expire_minutes'] ?? 30));

            $pending = Payment::where('channel', $channel->code)
                ->where('status', 'pending')
                ->where('created_at', '>=', now()->subMinutes($minutes))
                ->orderBy('id')
                ->get();

            // 先算出每笔待支付流水的应付 raw;订单标记(1~999999 raw)可能碰撞,
            // 两笔流水应付 raw 相同时无法区分付款归属 → 都跳过并告警,交由人工处理。
            $expected = [];
            foreach ($pending as $payment) {
                $bizNo = $payment->order_id
                    ? Order::whereKey($payment->order_id)->value('order_no')
                    : Recharge::whereKey($payment->recharge_id)->value('recharge_no');
                if (! $bizNo) {
                    continue;
                }
                try {
                    $raw = $driver->expectedRaw($bizNo, (int) $payment->charged_amount, (string) ($config['xno_price'] ?? ''));
                } catch (\RuntimeException $e) {
                    $this->warn("{$bizNo}: {$e->getMessage()}");

                    continue;
                }
                $expected[$bizNo] = ['payment' => $payment, 'raw' => $raw];
            }
            $counts = array_count_values(array_column($expected, 'raw'));

            foreach ($expected as $bizNo => ['payment' => $payment, 'raw' => $raw]) {
                if ($counts[$raw] > 1) {
                    $this->warn("{$bizNo}: 应付金额 {$raw} raw 与其他待支付流水相同,跳过自动确认");

                    continue;
                }

                try {
                    $used = Payment::whereNotNull('channel_order_no')->where('channel', $channel->code)
                        ->pluck('channel_order_no')->all();
                    $hash = $driver->findIncoming($config, $raw, $used);
                } catch (\RuntimeException $e) {
                    $this->warn("{$bizNo}: {$e->getMessage()}");

                    continue;
                }
                if (! $hash) {
                    continue;
                }

                // 统一回调流程:驱动按 block_info 链上核对,PaymentService 核对金额、发货,并记录 channel_order_no
                $request = Request::create('/', 'POST', [
                    'out_trade_no' => $bizNo,
                    'amount' => (int) $payment->charged_amount,
                    'block' => $hash,
                ]);
                if ($payments->handleCallback($channel->code, $request) === 'success') {
                    $confirmed++;
                    $this->info("{$bizNo}: 已确认 {$hash}");
                }
            }
        }

        $this->info("Nano 到账确认 {$confirmed} 笔");

        return self::SUCCESS;
    }
}
