<?php

namespace App\Payment\Drivers;

use App\Models\Payment;
use App\Payment\AbstractPaymentDriver;
use App\Payment\Contracts\Payable;
use App\Payment\PaymentResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Nano(XNO)链上直收驱动(无第三方网关,无需 API Key)。
 *
 * - 下单:按「1 XNO = ? 基础货币」把应付金额换算成 raw(1 XNO = 10^30 raw),保留 6 位小数后
 *   在最低位叠加由订单号派生的 1~999999 raw 标记,使每笔订单的应付 raw 唯一;
 *   收银台展示 nano: 收款二维码(amount 以 raw 计,钱包扫码自动填入金额)。
 * - 确认:`payments:check-nano` 每分钟通过公共节点 RPC(receivable / account_history)
 *   查找金额完全一致的转入块,再走统一回调流程;verifyCallback 不信任请求里的「已支付」声明,
 *   只按 block_info 在链上核对:send 块、已确认、收款地址与金额一致、块哈希未被其他流水使用。
 */
class NanoDriver extends AbstractPaymentDriver
{
    /** 1 XNO = 10^30 raw */
    public const RAW_PER_XNO = '1000000000000000000000000000000';

    /** 换算结果保留到 10^-6 XNO,其下的 raw 位留给订单标记 */
    private const PRECISION_RAW = '1000000000000000000000000';

    public const DEFAULT_RPC = 'https://node.somenano.com/proxy';

    private const ADDRESS_PATTERN = '/^(nano|xrb)_[13][13456789abcdefghijkmnopqrstuwxyz]{59}$/';

    /**
     * 订单应付的 raw 金额(字符串整数)。下单与链上核对共用,保证两端一致。
     *
     * @param  int  $fen  应付金额(基础货币分)
     * @param  string  $xnoPrice  1 XNO = ? 基础货币(元)
     */
    public function expectedRaw(string $payableKey, int $fen, string $xnoPrice): string
    {
        $xnoPrice = trim($xnoPrice);
        if ($fen <= 0 || ! preg_match('/^\d+(\.\d+)?$/', $xnoPrice) || bccomp($xnoPrice, '0', 12) <= 0) {
            throw new \RuntimeException('Nano 通道金额或 XNO 价格配置无效');
        }

        // fen / 100 / price * 10^30 = fen * 10^28 / price
        $raw = bcdiv(bcmul((string) $fen, '10000000000000000000000000000', 0), $xnoPrice, 0);
        $raw = bcmul(bcdiv($raw, self::PRECISION_RAW, 0), self::PRECISION_RAW, 0);
        if (bccomp($raw, '0', 0) <= 0) {
            throw new \RuntimeException('Nano 应付金额过小');
        }

        $tag = (crc32($payableKey) % 999999) + 1;

        return bcadd($raw, (string) $tag, 0);
    }

    /** raw → 便于阅读的 XNO 数值字符串(去掉末尾 0) */
    public static function rawToXno(string $raw): string
    {
        $xno = bcdiv($raw, self::RAW_PER_XNO, 30);

        return rtrim(rtrim($xno, '0'), '.');
    }

    /** 地址格式校验(nano_/xrb_ 前缀 + 60 位 Nano base32) */
    public static function isValidAddress(string $address): bool
    {
        return (bool) preg_match(self::ADDRESS_PATTERN, $address);
    }

    private static function normalize(string $address): string
    {
        return preg_replace('/^xrb_/', 'nano_', strtolower(trim($address)));
    }

    private function wallet(array $config): string
    {
        $wallet = self::normalize((string) ($config['wallet_address'] ?? ''));
        if (! self::isValidAddress($wallet)) {
            throw new \RuntimeException('Nano 收款地址无效');
        }

        return $wallet;
    }

    private function rpc(array $config, array $body): array
    {
        $url = trim((string) ($config['rpc_url'] ?? '')) ?: self::DEFAULT_RPC;
        $resp = Http::acceptJson()->timeout(15)->post($url, $body);
        $data = $resp->json();
        if (! $resp->successful() || ! is_array($data) || isset($data['error'])) {
            throw new \RuntimeException('Nano RPC 请求失败: '.($data['error'] ?? $resp->status()));
        }

        return $data;
    }

    public function pay(Payable $order, array $config): PaymentResult
    {
        $wallet = $this->wallet($config);
        $raw = $this->expectedRaw(
            $order->getPayableKey(),
            (int) $order->getPayableAmount(),
            (string) ($config['xno_price'] ?? '')
        );

        return PaymentResult::qrcode('nano:'.$wallet.'?amount='.$raw);
    }

    /**
     * 在收款地址上查找金额等于 $expectedRaw 的转入,返回对应 send 块哈希。
     * 同时看待接收(receivable)与已接收(account_history),跳过已被其他流水占用的块。
     *
     * @param  array<int, string>  $usedHashes
     */
    public function findIncoming(array $config, string $expectedRaw, array $usedHashes = []): ?string
    {
        $wallet = $this->wallet($config);
        $used = array_map('strtoupper', $usedHashes);

        $receivable = $this->rpc($config, [
            'action' => 'receivable',
            'account' => $wallet,
            'count' => '200',
            'source' => 'true',
        ]);
        foreach ((is_array($receivable['blocks'] ?? null) ? $receivable['blocks'] : []) as $hash => $info) {
            $amount = is_array($info) ? (string) ($info['amount'] ?? '') : (string) $info;
            if ($amount === $expectedRaw && ! in_array(strtoupper((string) $hash), $used, true)) {
                return strtoupper((string) $hash);
            }
        }

        $history = $this->rpc($config, [
            'action' => 'account_history',
            'account' => $wallet,
            'count' => '200',
            'raw' => 'true',
        ]);
        foreach ((is_array($history['history'] ?? null) ? $history['history'] : []) as $entry) {
            $isReceive = in_array($entry['subtype'] ?? $entry['type'] ?? '', ['receive', 'open'], true);
            // 状态块的 link 即来源 send 块哈希;旧式 receive/open 块用 source
            $sendHash = strtoupper((string) ($entry['link'] ?? $entry['source'] ?? ''));
            if ($isReceive && (string) ($entry['amount'] ?? '') === $expectedRaw
                && preg_match('/^[0-9A-F]{64}$/', $sendHash) && ! in_array($sendHash, $used, true)) {
                return $sendHash;
            }
        }

        return null;
    }

    /**
     * 回调核对(由 payments:check-nano 发起,外部伪造请求同样只能通过链上核对)。
     * 请求需带 out_trade_no、amount(分)与 block(send 块哈希)。
     */
    public function verifyCallback(Request $request, array $config): ?array
    {
        $bizNo = (string) $request->input('out_trade_no', '');
        $fen = (int) $request->input('amount', 0);
        $hash = strtoupper((string) $request->input('block', ''));
        if ($bizNo === '' || $fen <= 0 || ! preg_match('/^[0-9A-F]{64}$/', $hash)) {
            return null;
        }

        // 同一笔链上转账只能确认一笔流水
        if (Payment::where('channel_order_no', $hash)->exists()) {
            return null;
        }

        try {
            $wallet = $this->wallet($config);
            $expected = $this->expectedRaw($bizNo, $fen, (string) ($config['xno_price'] ?? ''));
            $block = $this->rpc($config, ['action' => 'block_info', 'json_block' => 'true', 'hash' => $hash]);
        } catch (\RuntimeException) {
            return null;
        }

        $contents = is_array($block['contents'] ?? null) ? $block['contents'] : [];
        $isSend = ($block['subtype'] ?? '') === 'send' || ($contents['type'] ?? '') === 'send';
        $destination = self::normalize((string) ($contents['link_as_account'] ?? $contents['destination'] ?? ''));

        if (! $isSend
            || ($block['confirmed'] ?? '') !== 'true'
            || (string) ($block['amount'] ?? '') !== $expected
            || ! hash_equals($wallet, $destination)) {
            return null;
        }

        return [
            'channel_order_no' => $hash,
            'out_trade_no' => $bizNo,
            'amount' => $fen,
            'raw' => [
                'block' => $hash,
                'amount_raw' => $expected,
                'amount_xno' => self::rawToXno($expected),
                'from' => $block['block_account'] ?? null,
                'explorer' => 'https://nanexplorer.com/nano/blocks/'.$hash,
            ],
        ];
    }

    public function getConfigFields(): array
    {
        return [
            'wallet_address' => [
                'label' => 'Nano 收款地址',
                'type' => 'text',
                'required' => true,
                'help' => 'nano_ 开头的收款地址(如 Nault、Natrium 钱包)。只需地址,不要填写私钥或助记词。',
            ],
            'xno_price' => [
                'label' => 'XNO 价格(1 XNO = ? 基础货币)',
                'type' => 'number',
                'required' => true,
                'help' => '例如基础货币为人民币、1 XNO = 1.6 元则填 1.6。有未支付的 Nano 订单时请勿修改,否则这些订单无法按原金额核对。',
            ],
            'rpc_url' => [
                'label' => '节点 RPC 地址',
                'type' => 'text',
                'required' => false,
                'default' => self::DEFAULT_RPC,
                'help' => '用于查询到账的公共节点(免密钥),也可填写自建 nano_node 的 RPC 地址。',
            ],
            'expire_minutes' => [
                'label' => '到账检查时长(分钟)',
                'type' => 'number',
                'required' => false,
                'default' => 30,
                'help' => 'payments:check-nano 只检查此时长内创建的待支付流水。',
            ],
        ];
    }

    public function getInfo(): array
    {
        return [
            'name' => 'Nano (XNO)',
            'icon' => 'nano',
        ];
    }

    public function getPayTypes(array $config): array
    {
        return ['nano'];
    }

    public function getSupportedCurrencies(): array
    {
        return ['XNO'];
    }

    /** 无密钥驱动:收款地址即「已配置」的依据 */
    public function getCredentialKeys(): array
    {
        return ['wallet_address'];
    }
}
