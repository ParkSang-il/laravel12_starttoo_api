<?php

namespace App\Services\Starttoo;

use Illuminate\Support\Carbon;

/**
 * 지급 어댑터(개발 플랜 리스크 「지급 주체 변경」 → 지급을 어댑터로 분리).
 * - portone: 작가별 수기 정산건을 포트원 파트너 정산에 등록 → 운영이 콘솔에서 일괄 이체 → 상태를 다시 읽어 반영.
 *   실패한 지급은 콘솔에서 다시 이체한다(같은 정산건을 다시 만들면 이중 지급이 되므로 우리 쪽에서 재등록하지 않는다).
 * - manual: 결제대행 지급 계약 전. 운영이 직접 이체하고 관리자에서 완료 · 실패를 누른다(실패하면 다음 배치에 다시 들어간다).
 */
class PayoutProviders
{
    private function db() { return app(\App\Services\ProjectDatabase::class)->database(); }

    public function name(): string
    {
        $p = (string) config('starttoo.portone.payout_provider', 'portone');
        return $p === 'portone' && app(PortonePlatform::class)->configured() ? 'portone' : 'manual';
    }

    /** 실패 때 줄을 다음 배치로 다시 넣는가(manual) · 콘솔에서 재이체하는가(portone) */
    public function requeueOnFailure(): bool { return $this->name() === 'manual'; }

    public static function partnerId(int $artist): string { return 'artist_'.$artist; }

    /** 반환: ['status' => requested|paid, 'ref' => 정산건 ID, 'provider_status' => ...] */
    public function payout(object $p, iterable $entries): array
    {
        if ($this->name() === 'manual') return ['status' => 'requested', 'ref' => null, 'provider_status' => 'MANUAL'];
        $seller = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $p->artist_id)->first();
        if (!$seller || !$seller->provider_seller_id) throw new \RuntimeException('지급대행 셀러 등록이 안 된 작가예요.');
        $batchDay = (string) $this->db()->table('starttoo_stl_batches')->where('id', $p->batch_id)->value('run_on');
        // 정산일은 배치일(오늘). 포트원이 원천징수를 지급 단계에서 계산 · 차감한다(deductWht)
        $t = app(PortonePlatform::class)->manualTransfer(
            'stp_'.$p->id, $seller->provider_seller_id, (int) $p->entries_net, $batchDay,
            'STARTTOO 지급 #'.$p->id.' · 정산 줄 '.collect($entries)->count().'건',
        );
        return ['status' => 'requested', 'ref' => (string) ($t['id'] ?? 'stp_'.$p->id), 'provider_status' => $t['status'] ?? null];
    }

    /** 결제대행사 상태 다시 읽기. 반환: ['status' => paid|failed|requested, 'reason', 'provider_status', 'income_tax'?, 'local_tax'?, 'amount'?] */
    public function status(object $p): ?array
    {
        if ($this->name() === 'manual' || !$p->provider_ref) return null;
        $platform = app(PortonePlatform::class);
        $t = $platform->transfer($p->provider_ref);
        if (!$t) return ['status' => 'failed', 'reason' => '결제대행사에 정산건이 없어요(삭제됨).', 'provider_status' => 'NOT_FOUND'];
        $status = (string) ($t['status'] ?? '');
        if ($status === 'PAID_OUT') {
            $out = ['status' => 'paid', 'provider_status' => $status];
            // 원천징수액은 지급 내역의 incomeTaxAmount · localIncomeTaxAmount
            $partner = (string) ($t['partner']['id'] ?? PayoutProviders::partnerId((int) $p->artist_id));
            $from = Carbon::parse($p->requested_at ?? now()->subDays(3))->subDay()->toIso8601String();
            foreach ($platform->payouts($partner, $from, now()->addDay()->toIso8601String()) as $po) {
                if (($po['status'] ?? '') !== 'SUCCEEDED') continue;
                $out += ['income_tax' => (int) ($po['incomeTaxAmount'] ?? 0), 'local_tax' => (int) ($po['localIncomeTaxAmount'] ?? 0), 'amount' => (int) ($po['amount'] ?? 0)];
                break;
            }
            return $out;
        }
        // 지급 실패는 정산내역 상태로 알 수 있다
        if (in_array($status, ['SETTLED', 'PAYOUT_CONFIRMED', 'IN_PAYOUT'], true) && !empty($t['settlementDate'])) {
            $partner = (string) ($t['partner']['id'] ?? PayoutProviders::partnerId((int) $p->artist_id));
            foreach ($platform->partnerSettlements($partner, (string) $t['settlementDate']) as $s) {
                if (($s['status'] ?? '') === 'PAYOUT_FAILED') return ['status' => 'failed', 'reason' => '결제대행사 지급 실패(콘솔에서 사유 확인 후 재이체)', 'provider_status' => 'PAYOUT_FAILED'];
            }
        }
        return ['status' => 'requested', 'provider_status' => $status];
    }

    /** 지급 요청 전 취소(배치 취소 · 작가 제외). 이미 지급 중이면 false */
    public function cancel(object $p): bool
    {
        if ($this->name() === 'manual' || !$p->provider_ref) return true;
        return app(PortonePlatform::class)->deleteTransfer($p->provider_ref);
    }
}
