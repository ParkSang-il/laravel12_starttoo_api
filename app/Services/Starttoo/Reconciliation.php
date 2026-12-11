<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * 대사(기획안 F12 「대사」): 매일 새벽 어제 치 결제 · 취소를 결제대행사 내역과 맞춘다.
 * 불일치를 대사 큐(starttoo_stl_recon)에 올린다: 우리에만 있음 · 결제대행사에만 있음(고아 결제) · 금액 다름.
 * 지급은 Payouts::syncRequested 가 정산건 상태로 맞춘다.
 */
class Reconciliation
{
    private function db() { return app(ProjectDatabase::class)->database(); }

    /** 하루 치 대사. 반환: 새로 올린 건수 */
    public function run(?Carbon $day = null): int
    {
        $day = ($day ?? now('Asia/Seoul')->subDay())->copy()->timezone('Asia/Seoul')->startOfDay();
        $from = $day->copy();
        $until = $day->copy()->endOfDay();
        $remote = $this->remotePayments($from, $until);
        if ($remote === null) return 0;
        $byId = [];
        foreach ($remote as $p) $byId[(string) ($p['id'] ?? '')] = $p;
        $n = 0;

        // 우리 쪽 결제(승인 · 취소된 것)
        $ours = $this->db()->table('starttoo_pay_payments')->whereBetween('created_at', [$from->copy()->utc(), $until->copy()->utc()])
            ->whereIn('status', ['paid', 'cancelled', 'partial_cancelled', 'va_issued'])->get();
        foreach ($ours as $p) {
            $r = $byId[$p->order_id] ?? null;
            unset($byId[$p->order_id]);
            if (!$r) {
                $n += $this->flag($day, 'payment', 'ours_only', (int) $p->id, $p->order_id, (int) $p->amount, null);
                continue;
            }
            $paid = (int) ($r['amount']['paid'] ?? 0);
            $cancelled = (int) ($r['amount']['cancelled'] ?? 0);
            // 결제대행사로 같이 보낸 지연배상금(delay_via_pg)도 취소 금액에 들어간다
            $oursNet = (int) $p->amount - (int) $this->db()->table('starttoo_pay_refunds')->where('payment_id', $p->id)->where('status', 'done')
                ->selectRaw('COALESCE(SUM(amount + delay_via_pg), 0) AS n')->value('n');
            $pgNet = $paid - $cancelled;
            if (($r['status'] ?? '') === 'VIRTUAL_ACCOUNT_ISSUED') continue;
            if ($oursNet !== $pgNet) $n += $this->flag($day, 'payment', 'amount_diff', (int) $p->id, $p->order_id, $oursNet, $pgNet);
        }
        // 결제대행사에만 있는 승인 건(고아 결제): 결제창 뒤 우리 서버가 확정하지 못한 경우 등
        foreach ($byId as $id => $r) {
            if ($id === '' || !in_array($r['status'] ?? '', ['PAID', 'PARTIAL_CANCELLED'], true)) continue;
            $n += $this->flag($day, 'payment', 'pg_only', null, $id, null, (int) ($r['amount']['paid'] ?? 0));
        }
        return $n;
    }

    /** 결제대행사 결제 목록(하루). 키가 없거나 실패하면 null */
    private function remotePayments(Carbon $from, Carbon $until): ?array
    {
        $secret = (string) config('starttoo.portone.api_secret');
        $store = (string) config('starttoo.portone.store_id');
        if ($secret === '' || $store === '') return null;
        $items = [];
        for ($page = 0; $page < 50; $page++) {
            $res = Http::baseUrl(rtrim((string) config('starttoo.portone.base_url'), '/'))
                ->withHeaders(['Authorization' => 'PortOne '.$secret])->acceptJson()->timeout(30)
                ->get('/payments', ['requestBody' => json_encode([
                    'page' => ['number' => $page, 'size' => 100],
                    'filter' => ['storeId' => $store, 'timestampType' => 'STATUS_CHANGED_AT', 'from' => $from->toIso8601String(), 'until' => $until->toIso8601String(),
                        'isTest' => (bool) config('starttoo.portone.test_mode')],
                ])]);
            if (!$res->successful()) return $page === 0 ? null : $items;
            $chunk = (array) ($res->json('items') ?? []);
            array_push($items, ...$chunk);
            if (count($chunk) < 100) break;
        }
        return $items;
    }

    private function flag(Carbon $day, string $source, string $kind, ?int $refId, ?string $providerRef, ?int $ours, ?int $pg): int
    {
        return $this->db()->table('starttoo_stl_recon')->insertOrIgnore([
            'recon_on' => $day->toDateString(), 'source' => $source, 'kind' => $kind, 'ref_id' => $refId, 'provider_ref' => $providerRef,
            'ours_amount' => $ours, 'pg_amount' => $pg, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 운영 처리: linked(예약에 연결) · cancelled(결제 취소) · adjusted(조정 등록) · ignored(사유) */
    public function resolve(int $id, string $status, string $memo, ?int $actionId = null): void
    {
        if (!in_array($status, ['linked', 'cancelled', 'adjusted', 'ignored'], true)) throw new \InvalidArgumentException('처리 방식을 골라 주세요.');
        if (mb_strlen(trim($memo)) < 2) throw new \InvalidArgumentException('처리 사유를 적어 주세요.');
        $this->db()->table('starttoo_stl_recon')->where('id', $id)->where('status', 'open')->update([
            'status' => $status, 'memo' => mb_substr(trim($memo), 0, 300), 'action_id' => $actionId, 'resolved_at' => now(), 'updated_at' => now(),
        ]);
    }
}
