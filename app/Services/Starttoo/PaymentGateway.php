<?php

namespace App\Services\Starttoo;

use Illuminate\Support\Facades\Http;

/**
 * 결제대행 어댑터(개발 플랜 리스크 「포트원 경유 시 지급 주체 변경」 → 결제 · 지급을 어댑터로 분리).
 * 지금은 포트원 V2 REST API 를 쓴다. 약관 · 화면에는 「결제대행사」로만 적고 업체명은 여기와 처리방침 위탁 표에서만 다룬다.
 *
 * 비밀값(API Secret)은 서버 .env(STARTTOO_PORTONE_API_SECRET)에만 둔다. 앱에는 storeId · channelKey 만 내려준다.
 * 결제 ID(order_id)는 우리 쪽에서 만든다(예약 · 결제 회차별로 고유 → 중복 승인 방지).
 */
class PaymentGateway
{
    private function config(string $key): string { return (string) config("starttoo.portone.{$key}"); }

    public function configured(): bool
    {
        return $this->config('store_id') !== '' && $this->config('api_secret') !== '';
    }

    private function http()
    {
        if (!$this->configured()) throw new \RuntimeException('결제대행 키가 설정되지 않았어요(STARTTOO_PORTONE_*).');
        return Http::baseUrl(rtrim($this->config('base_url'), '/'))
            ->withHeaders(['Authorization' => 'PortOne '.$this->config('api_secret')])
            ->acceptJson()->timeout(15)->retry(2, 300, throw: false);
    }

    /** 앱 결제창에 내려줄 공개 값(비밀값 없음) */
    public function clientConfig(): array
    {
        return [
            'store_id' => $this->config('store_id'),
            'channels' => array_filter([
                'card' => $this->config('channel_card'), 'easy_pay' => $this->config('channel_easy_pay'),
                'virtual_account' => $this->config('channel_virtual_account'), 'transfer' => $this->config('channel_transfer'),
            ]),
            'test_mode' => (bool) config('starttoo.portone.test_mode'),
        ];
    }

    /** 결제 단건 조회. 없으면 null */
    public function find(string $orderId): ?array
    {
        $res = $this->http()->get('/payments/'.rawurlencode($orderId), ['storeId' => $this->config('store_id')]);
        if ($res->status() === 404) return null;
        if (!$res->successful()) throw new \RuntimeException('결제 조회 실패: '.$this->error($res->json(), $res->status()));
        return $res->json();
    }

    /**
     * 결제 취소. $amount 가 null 이면 전액, 숫자면 부분 취소.
     * 가상계좌 · 계좌이체 환불은 $refundAccount(bank, number, holderName)가 필요하다.
     */
    public function cancel(string $orderId, ?int $amount, string $reason, ?array $refundAccount = null): array
    {
        $body = ['storeId' => $this->config('store_id'), 'reason' => mb_substr($reason, 0, 100)];
        if ($amount !== null) $body['amount'] = $amount;
        if ($refundAccount) $body['refundAccount'] = $refundAccount;
        $res = $this->http()->post('/payments/'.rawurlencode($orderId).'/cancel', $body);
        if (!$res->successful()) throw new \RuntimeException('결제 취소 실패: '.$this->error($res->json(), $res->status()));
        return $res->json();
    }

    /** 입금 전 가상계좌 발급 취소 */
    public function cancelVirtualAccount(string $orderId): array
    {
        $res = $this->http()->post('/payments/'.rawurlencode($orderId).'/virtual-account/cancel', ['storeId' => $this->config('store_id')]);
        if (!$res->successful()) throw new \RuntimeException('가상계좌 발급 취소 실패: '.$this->error($res->json(), $res->status()));
        return $res->json() ?? [];
    }

    /**
     * 웹훅 서명 확인(Standard Webhooks: webhook-id · webhook-timestamp · webhook-signature).
     * 서명 = base64(HMAC-SHA256(시크릿, "{id}.{timestamp}.{본문}")), 5분 넘은 요청은 거절.
     * 웹훅 내용은 「이 결제를 다시 조회하라」는 신호로만 쓰고, 결과는 항상 결제 조회로 정한다.
     */
    public function verifyWebhook(string $body, ?string $id, ?string $timestamp, ?string $signatures): bool
    {
        $secret = $this->config('webhook_secret');
        if ($secret === '') return !app()->environment('production');
        if (!$id || !$timestamp || !$signatures || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) return false;
        $raw = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
        $key = base64_decode($raw, true);
        if ($key === false) $key = $raw;
        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
        foreach (preg_split('/\s+/', trim($signatures)) as $part) {
            [$version, $sig] = array_pad(explode(',', $part, 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $sig)) return true;
        }
        return false;
    }

    /** 키가 맞는지 확인(없는 결제 ID 조회 → 404 면 인증 성공) */
    public function ping(): array
    {
        $res = $this->http()->get('/payments/'.rawurlencode('starttoo-ping-'.now()->format('YmdHis')), ['storeId' => $this->config('store_id')]);
        return ['status' => $res->status(), 'ok' => in_array($res->status(), [200, 404], true),
            'error' => $res->successful() || $res->status() === 404 ? null : $this->error($res->json(), $res->status())];
    }

    /** 결제 ID 만들기: rsv-{예약}-{dep|bal}-{회차}-{랜덤} (최대 64자) */
    public function newOrderId(string $kind, int $reservationId, int $attempt = 1): string
    {
        $tag = $kind === 'deposit' ? 'dep' : 'bal';
        return sprintf('rsv-%d-%s-%d-%s', $reservationId, $tag, $attempt, bin2hex(random_bytes(4)));
    }

    private function error(?array $json, int $status): string
    {
        return ($json['type'] ?? 'HTTP_'.$status).($json['message'] ?? '' ? ' — '.$json['message'] : '');
    }
}
