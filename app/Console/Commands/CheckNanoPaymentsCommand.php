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

            foreach ($pending as $payment) {
                $bizNo = $payment->order_id
                    ? Order::whereKey($payment->order_id)->value('order_no')
                    : Recharge::whereKey($payment->recharge_id)->value('recharge_no');
                if (! $bizNo) {
                    continue;
                }

                try {
                    $expected = $driver->expectedRaw($bizNo, (int) $payment->charged_amount, (string) ($config['xno_price'] ?? ''));
                    $used = Payment::whereNotNull('channel_order_no')->where('channel', $channel->code)
                        ->pluck('channel_order_no')->all();
                    $hash = $driver->findIncoming($config, $expected, $used);
                } catch (\RuntimeException $e) {
                    $this->warn("{$bizNo}: {$e->getMessage()}");

                    continue;
                }
                if (! $hash) {
                    continue;
                }

                $request = Request::create('/', 'POST', [
                    'out_trade_no' => $bizNo,
                    'amount' => (int) $payment->charged_amount,
                    'block' => $hash,
                ]);
                if ($payments->handleCallback($channel->code, $request) === 'success') {
                    Payment::whereKey($payment->id)->update(['channel_order_no' => $hash]);
                    $confirmed++;
                    $this->info("{$bizNo}: 已确认 {$hash}");
                }
            }
        }

        $this->info("Nano 到账确认 {$confirmed} 笔");

        return self::SUCCESS;
    }
}
