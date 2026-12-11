<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 지급 배치(기획안 F12 「지급 배치 절차」, 작가 제12조).
 * 1) 매 영업일 배치 시각: 작가별 이번 지급액을 계산해 초안(draft). 이상치 표시.
 * 2) 정산 담당 검토: 작가별 빼기(다음 배치로) · 줄 단위 보류.
 * 3) 정산 승인자 승인 → 결제대행사에 지급 요청.
 * 4) 결과 수신 → 완료 · 실패. 실패는 다음 배치에 다시 들어간다.
 *
 * 지급 게이트(작가 제12조 제7항): 사유 확정 + 이의 대기 시간이 지났고, 그 예약에 열린 신고 · 이의가 없어야 한다.
 * 열린 신고 · 이의가 있으면 그 줄을 자동 보류하고 사유를 작가 화면에 보인다. 판정이 끝나면 풀린다.
 * 차감 이월: 작가 합계가 음수면 이번에는 지급하지 않고(carried) 다음 배치에서 상계. 기한까지 상계되지 않으면 청구 대상.
 * 원천징수: 개인 판매자(원천징수 대상)는 지급액 × 3%(소득세) + 그 10%(지방소득세), 10원 미만 버림.
 */
class Payouts
{
    private function db() { return app(ProjectDatabase::class)->database(); }
    private function rules(): RuleValues { return app(RuleValues::class); }

    // ================================================================ 게이트 · 보류

    /** 이 줄을 지금 지급해도 되는지. 아니면 [false, 보류 사유|null(아직 기다림), ref] */
    public function gate(object $e): array
    {
        if ($e->reservation_id) {
            $appeal = $this->db()->table('starttoo_rsv_appeals')->where('reservation_id', $e->reservation_id)->where('status', 'pending')
                ->orderBy('id')->first(['id', 'kind']);
            if ($appeal) return [false, '이의 · 분쟁 판정 중(' . (ReservationActions::APPEAL_KINDS[$appeal->kind] ?? $appeal->kind) . ') · 판정 전까지 지급하지 않아요', 'appeal:' . $appeal->id];
            $report = $this->db()->table('starttoo_reports')->where('target_type', 'reservation')->where('target_id', (string) $e->reservation_id)
                ->where('status', 'pending')->orderBy('id')->value('id');
            if ($report) return [false, '고객 신고(RP-' . $report . ') 판정 중 · 판정 전까지 지급하지 않아요', 'report:' . $report];
        }
        $wait = $this->rules()->int('settle.gate_wait_hours');
        if ($e->settled_at && Carbon::parse($e->settled_at)->addHours($wait)->isFuture()) return [false, null, null];
        $delay = $this->rules()->int('settle.new_artist_delay_days');
        if ($delay > 0) {
            $first = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $e->artist_id)->value('approved_at');
            if (!$first || Carbon::parse($first)->addDays($delay)->isFuture()) return [false, null, null];
        }
        return [true, null, null];
    }

    /** 운영 보류(줄 단위). 지급 요청 전 줄만 */
    public function hold(array $entryIds, string $reason, string $ref = 'manual'): int
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 2) $this->fail('HOLD_REASON', '보류 사유를 적어 주세요.');
        return $this->db()->table('starttoo_stl_entries')->whereIn('id', $entryIds)->whereIn('status', ['waiting', 'batched'])
            ->update(['status' => 'held', 'hold_reason' => mb_substr($reason, 0, 200), 'hold_ref' => mb_substr($ref, 0, 40), 'held_at' => now(), 'payout_id' => null]);
    }

    public function release(array $entryIds): int
    {
        return $this->db()->table('starttoo_stl_entries')->whereIn('id', $entryIds)->where('status', 'held')
            ->update(['status' => 'waiting', 'hold_reason' => null, 'hold_ref' => null, 'held_at' => null]);
    }

    /** 자동 보류가 걸린 줄 중 신고 · 이의가 끝난 것은 푼다 */
    public function releaseResolved(): int
    {
        $n = 0;
        foreach ($this->db()->table('starttoo_stl_entries')->where('status', 'held')->where(function ($q) {
            $q->where('hold_ref', 'like', 'appeal:%')->orWhere('hold_ref', 'like', 'report:%');
        })->get(['id', 'hold_ref']) as $e) {
            [$kind, $id] = explode(':', $e->hold_ref) + [1 => 0];
            $open = $kind === 'appeal'
                ? $this->db()->table('starttoo_rsv_appeals')->where('id', $id)->where('status', 'pending')->exists()
                : $this->db()->table('starttoo_reports')->where('id', $id)->where('status', 'pending')->exists();
            if (!$open) $n += $this->release([(int) $e->id]);
        }
        return $n;
    }

    // ================================================================ 초안

    /** 오늘 배치 초안. 이미 있으면 draft 인 동안 다시 계산 */
    public function draft(?Carbon $day = null): object
    {
        $day = ($day ?? now())->copy()->timezone('Asia/Seoul')->startOfDay();
        $this->releaseResolved();
        return $this->db()->transaction(function () use ($day) {
            $batch = $this->db()->table('starttoo_stl_batches')->where('run_on', $day->toDateString())->lockForUpdate()->first();
            if ($batch && $batch->status !== 'draft') return $batch;
            if (!$batch) {
                $id = $this->db()->table('starttoo_stl_batches')->insertGetId(['run_on' => $day->toDateString(), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
                $batch = $this->db()->table('starttoo_stl_batches')->where('id', $id)->first();
            }
            // 초안 다시 계산: 이 배치에 묶였던 줄을 풀고(제외한 작가는 그대로 둠) 처음부터
            $excluded = $this->db()->table('starttoo_stl_payouts')->where('batch_id', $batch->id)->where('status', 'excluded')->pluck('artist_id')->all();
            $this->db()->table('starttoo_stl_entries')->where('status', 'batched')
                ->whereIn('payout_id', $this->db()->table('starttoo_stl_payouts')->where('batch_id', $batch->id)->select('id'))
                ->update(['status' => 'waiting', 'payout_id' => null]);
            $this->db()->table('starttoo_stl_payouts')->where('batch_id', $batch->id)->where('status', 'draft')->delete();

            $byArtist = [];
            foreach ($this->db()->table('starttoo_stl_entries')->whereIn('status', ['waiting', 'carried'])->orderBy('id')->get() as $e) {
                if (in_array((int) $e->artist_id, $excluded, true)) continue;
                if ($e->status === 'waiting') {
                    [$ok, $reason, $ref] = $this->gate($e);
                    if (!$ok) {
                        if ($reason) $this->hold([(int) $e->id], $reason, (string) $ref);
                        continue;
                    }
                }
                $byArtist[(int) $e->artist_id][] = $e;
            }
            $count = 0;
            $total = 0;
            foreach ($byArtist as $artist => $entries) {
                $p = $this->compose($batch, $artist, $entries);
                if ($p === null) continue;
                $count++;
                $total += $p['amount'];
            }
            $this->db()->table('starttoo_stl_batches')->where('id', $batch->id)->update(['artist_count' => $count, 'total_amount' => $total, 'updated_at' => now()]);
            return $this->db()->table('starttoo_stl_batches')->where('id', $batch->id)->first();
        }, 3);
    }

    /** 작가 한 명의 지급 건. 음수면 이월, 최소 지급액 미만이면 다음으로 미룬다(지급 기한이 임박하면 그대로 지급) */
    private function compose(object $batch, int $artist, array $entries): ?array
    {
        $seller = $this->db()->table('starttoo_seller_accounts')->where('artist_id', $artist)->first();
        $net = array_sum(array_map(fn ($e) => (int) $e->net, $entries));
        $ids = array_map(fn ($e) => (int) $e->id, $entries);
        if ($net < 0) {
            // 차감 이월: 지급하지 않고 다음 배치에서 상계. 처음 이월된 줄에 청구 기한을 단다
            $claim = now()->addDays($this->rules()->int('settle.carry_claim_days'));
            $this->db()->table('starttoo_stl_entries')->whereIn('id', $ids)->update(['status' => 'carried']);
            $this->db()->table('starttoo_stl_entries')->whereIn('id', $ids)->whereNull('reclaim_due_at')->where('net', '<', 0)->update(['reclaim_due_at' => $claim]);
            return null;
        }
        $urgent = collect($entries)->contains(fn ($e) => $e->pay_by && Carbon::parse($e->pay_by)->lte(now()->addDay()));
        if ($net < $this->rules()->int('settle.min_payout') && !$urgent) return null;
        [$income, $local] = $this->withholding($seller, $net);
        $amount = $net - $income - $local;
        $id = $this->db()->table('starttoo_stl_payouts')->insertGetId([
            'batch_id' => $batch->id, 'artist_id' => $artist, 'entries_net' => $net, 'income_tax' => $income, 'local_tax' => $local,
            'amount' => $amount, 'status' => 'draft', 'flags' => json_encode($this->flags($artist, $amount, $seller), JSON_UNESCAPED_UNICODE) ?: null,
            'provider' => app(PayoutProviders::class)->name(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->db()->table('starttoo_stl_entries')->whereIn('id', $ids)->update(['status' => 'batched', 'payout_id' => $id]);
        return ['id' => $id, 'amount' => $amount];
    }

    /** 원천징수(개인 판매자): 소득세 = 지급 전 금액 × 3%, 지방소득세 = 소득세 × 10%, 각각 10원 미만 버림 */
    public function withholding(?object $seller, int $net): array
    {
        if (!$seller || $net <= 0 || ($seller->partner_type ?? null) !== 'WHT_PAYER') return [0, 0];
        $income = intdiv(intdiv($net * $this->rules()->int('settle.wht_income_pct'), 100), 10) * 10;
        $local = intdiv(intdiv($income * $this->rules()->int('settle.wht_local_pct'), 100), 10) * 10;
        return [$income, $local];
    }

    /** 이상치: 첫 지급 · 지난 4주 평균의 N배 이상 · 계좌 변경 후 7일 안 · 개인 판매자 주간 누적 확인 기준 근접 */
    private function flags(int $artist, int $amount, ?object $seller): array
    {
        $flags = [];
        $paid = $this->db()->table('starttoo_stl_payouts')->where('artist_id', $artist)->where('status', 'paid');
        if (!(clone $paid)->exists()) $flags[] = 'first';
        $recent = (clone $paid)->where('paid_at', '>=', now()->subWeeks(4))->sum('amount');
        if ($recent > 0 && $amount >= intdiv((int) $recent, 4) * $this->rules()->int('settle.spike_multiple')) $flags[] = 'spike';
        if ($seller && $seller->account_changed_at && Carbon::parse($seller->account_changed_at)->addDays(7)->isFuture()) $flags[] = 'account_changed';
        if ($seller && $seller->seller_type === 'individual') {
            $week = (clone $paid)->where('paid_at', '>=', now()->subDays(7))->sum('amount') + $amount;
            if ($week >= $this->rules()->int('settle.weekly_kyc_amount')) $flags[] = 'weekly_limit';
        }
        if (!$seller || !$seller->provider_seller_id || $seller->status !== 'approved') $flags[] = 'seller_not_ready';
        return $flags;
    }

    // ================================================================ 검토 · 승인 · 요청

    /** 이번 배치에서 작가 빼기(그 줄은 다음 배치로) */
    public function exclude(int $payoutId, bool $excluded = true): void
    {
        $runOn = $this->db()->transaction(function () use ($payoutId, $excluded) {
            $p = $this->lockPayout($payoutId);
            $batch = $this->db()->table('starttoo_stl_batches')->where('id', $p->batch_id)->first();
            if ($batch->status !== 'draft') $this->fail('BATCH_LOCKED', '승인한 배치는 바꿀 수 없어요.');
            if ($excluded) {
                $this->db()->table('starttoo_stl_entries')->where('payout_id', $p->id)->update(['status' => 'waiting', 'payout_id' => null]);
                $this->db()->table('starttoo_stl_payouts')->where('id', $p->id)->update(['status' => 'excluded', 'updated_at' => now()]);
            } else {
                // 다시 넣기: 제외 표시를 지우고 초안을 다시 계산
                $this->db()->table('starttoo_stl_payouts')->where('id', $p->id)->where('status', 'excluded')->delete();
            }
            return $batch->run_on;
        });
        if (!$excluded) $this->draft(Carbon::parse($runOn, 'Asia/Seoul'));
        $this->retotal();
    }

    private function retotal(): void
    {
        foreach ($this->db()->table('starttoo_stl_batches')->where('status', 'draft')->pluck('id') as $id) {
            $q = $this->db()->table('starttoo_stl_payouts')->where('batch_id', $id)->where('status', 'draft');
            $this->db()->table('starttoo_stl_batches')->where('id', $id)->update(['artist_count' => (clone $q)->count(), 'total_amount' => (int) (clone $q)->sum('amount'), 'updated_at' => now()]);
        }
    }

    /** 정산 담당 검토 완료 표시(승인 전 단계) */
    public function review(int $batchId, int $adminId): void
    {
        $this->db()->table('starttoo_stl_batches')->where('id', $batchId)->where('status', 'draft')->update(['reviewed_by' => $adminId, 'reviewed_at' => now(), 'updated_at' => now()]);
    }

    /** 정산 승인자: 승인 → 결제대행사 지급 요청. 2인 승인을 켜면 검토자와 승인자가 달라야 한다 */
    public function approve(int $batchId, int $adminId): array
    {
        $batch = $this->db()->transaction(function () use ($batchId, $adminId) {
            $b = $this->db()->table('starttoo_stl_batches')->where('id', $batchId)->lockForUpdate()->first();
            if (!$b || $b->status !== 'draft') $this->fail('BATCH_LOCKED', '이미 승인한 배치예요.');
            if (!$b->reviewed_by) $this->fail('BATCH_NOT_REVIEWED', '정산 담당 검토가 먼저 필요해요.');
            if ($this->rules()->get('ops.two_person_approval') && (int) $b->reviewed_by === $adminId) $this->fail('TWO_PERSON', '검토한 사람과 다른 승인자가 승인해야 해요.');
            $this->db()->table('starttoo_stl_batches')->where('id', $b->id)->update(['status' => 'approved', 'approved_by' => $adminId, 'approved_at' => now(), 'updated_at' => now()]);
            return $this->db()->table('starttoo_stl_batches')->where('id', $b->id)->first();
        });
        return $this->request((int) $batch->id);
    }

    /** 승인된 배치의 지급 건을 결제대행사에 요청. 다시 불러도 이미 요청한 건은 건너뛴다 */
    public function request(int $batchId): array
    {
        $provider = app(PayoutProviders::class);
        $ok = 0;
        $failed = 0;
        foreach ($this->db()->table('starttoo_stl_payouts')->where('batch_id', $batchId)->whereIn('status', ['draft', 'failed'])->where('amount', '>', 0)->pluck('id') as $id) {
            $p = $this->db()->table('starttoo_stl_payouts')->where('id', $id)->first();
            $entries = $this->db()->table('starttoo_stl_entries')->where('payout_id', $id)->get();
            try {
                $res = $provider->payout($p, $entries);
                $this->db()->table('starttoo_stl_payouts')->where('id', $id)->update([
                    'status' => $res['status'] ?? 'requested', 'provider' => $provider->name(), 'provider_ref' => $res['ref'] ?? null,
                    'provider_status' => $res['provider_status'] ?? null, 'failure_reason' => null, 'attempts' => (int) $p->attempts + 1,
                    'requested_at' => now(), 'paid_at' => ($res['status'] ?? null) === 'paid' ? now() : null, 'updated_at' => now(),
                ]);
                $this->db()->table('starttoo_stl_entries')->where('payout_id', $id)->update(['status' => ($res['status'] ?? null) === 'paid' ? 'paid' : 'requested',
                    'paid_at' => ($res['status'] ?? null) === 'paid' ? now() : null]);
                $ok++;
            } catch (\Throwable $e) {
                Log::warning('starttoo payout request failed', ['payout' => $id, 'error' => $e->getMessage()]);
                $this->markFailed($id, $e->getMessage());
                $failed++;
            }
        }
        $this->finishBatch($batchId);
        return ['requested' => $ok, 'failed' => $failed];
    }

    /** 결제대행사 결과 반영(웹훅 · 조회). 지급 완료면 작가에게 알림 */
    public function applyResult(int $payoutId, string $status, ?string $reason = null, ?string $providerStatus = null, array $tax = []): void
    {
        $this->db()->transaction(function () use ($payoutId, $status, $reason, $providerStatus, $tax) {
            $p = $this->lockPayout($payoutId);
            if (in_array($p->status, ['paid', 'excluded', 'carried'], true)) return;
            if ($status === 'paid') {
                // 결제대행사가 계산한 원천징수 · 실제 지급액이 있으면 그 값으로 덮어쓴다
                $fix = isset($tax['income_tax']) ? ['income_tax' => $tax['income_tax'], 'local_tax' => (int) ($tax['local_tax'] ?? 0),
                    'amount' => (int) ($tax['amount'] ?? ((int) $p->entries_net - $tax['income_tax'] - (int) ($tax['local_tax'] ?? 0)))] : [];
                $this->db()->table('starttoo_stl_payouts')->where('id', $p->id)->update($fix + ['status' => 'paid', 'paid_at' => now(), 'provider_status' => $providerStatus, 'failure_reason' => null, 'updated_at' => now()]);
                $p = $this->db()->table('starttoo_stl_payouts')->where('id', $p->id)->first();
                $this->db()->table('starttoo_stl_entries')->where('payout_id', $p->id)->update(['status' => 'paid', 'paid_at' => now(), 'reclaim_due_at' => null]);
                $this->company($p, 'withholding_payable', (int) $p->income_tax + (int) $p->local_tax);
                app(ReservationNotifier::class)->send((int) $p->artist_id, 'payout_paid', ['push'], ['amount' => (int) $p->amount], null);
            } elseif ($status === 'failed') {
                $this->markFailed((int) $p->id, $reason ?? '지급 실패', $providerStatus);
            } else {
                $this->db()->table('starttoo_stl_payouts')->where('id', $p->id)->update(['provider_status' => $providerStatus, 'updated_at' => now()]);
            }
        });
        $batch = $this->db()->table('starttoo_stl_payouts')->where('id', $payoutId)->value('batch_id');
        if ($batch) $this->finishBatch((int) $batch);
    }

    /** 실패: 줄을 대기로 되돌려 다음 배치에 다시 넣는다(재지급) */
    private function markFailed(int $payoutId, string $reason, ?string $providerStatus = null): void
    {
        $p = $this->db()->table('starttoo_stl_payouts')->where('id', $payoutId)->first();
        $this->db()->table('starttoo_stl_payouts')->where('id', $payoutId)->update([
            'status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 300), 'provider_status' => $providerStatus, 'updated_at' => now(),
        ]);
        // 등록 자체가 안 됐거나(정산건 없음) 수동 지급이면 줄을 다음 배치로 돌린다.
        // 포트원에 등록된 정산건의 지급 실패는 콘솔에서 재이체하므로 줄은 그대로 둔다(이중 지급 방지).
        if (!$p?->provider_ref || app(PayoutProviders::class)->requeueOnFailure() || $providerStatus === 'NOT_FOUND') {
            $this->db()->table('starttoo_stl_entries')->where('payout_id', $payoutId)->whereIn('status', ['batched', 'requested'])
                ->update(['status' => 'waiting', 'payout_id' => null]);
            $this->db()->table('starttoo_stl_payouts')->where('id', $payoutId)->update(['provider_ref' => null]);
        }
    }

    /** 수동 지급(manual) 결과 입력 · 콘솔 재이체 뒤 다시 확인 */
    public function markManual(int $payoutId, bool $paid, string $memo = ''): void
    {
        $this->applyResult($payoutId, $paid ? 'paid' : 'failed', $paid ? null : ($memo !== '' ? $memo : '운영 확인: 지급 실패'), $paid ? 'MANUAL_PAID' : 'MANUAL_FAILED');
    }

    private function finishBatch(int $batchId): void
    {
        $b = $this->db()->table('starttoo_stl_batches')->where('id', $batchId)->first();
        if (!$b || in_array($b->status, ['draft', 'cancelled'], true)) return;
        $q = $this->db()->table('starttoo_stl_payouts')->where('batch_id', $batchId)->whereNotIn('status', ['excluded']);
        $open = (clone $q)->whereIn('status', ['draft', 'requested'])->count();
        $failed = (clone $q)->where('status', 'failed')->count();
        $status = $open > 0 ? 'requested' : ($failed > 0 ? 'partial' : 'done');
        $this->db()->table('starttoo_stl_batches')->where('id', $batchId)->update(['status' => $status, 'requested_at' => $b->requested_at ?? now(), 'updated_at' => now()]);
    }

    /** 요청 중인 지급의 상태를 결제대행사에서 다시 읽는다(스케줄러) */
    public function syncRequested(): int
    {
        $provider = app(PayoutProviders::class);
        $n = 0;
        // 실패한 건도 다시 본다(콘솔에서 재이체하면 PAID_OUT 으로 바뀐다)
        foreach ($this->db()->table('starttoo_stl_payouts')->whereIn('status', ['requested', 'failed'])->whereNotNull('provider_ref')->limit(200)->get() as $p) {
            try {
                $res = $provider->status($p);
                if (!$res) continue;
                if ($p->status === 'failed' && $res['status'] !== 'paid') continue;
                if ($p->status === 'failed') {
                    $this->db()->table('starttoo_stl_payouts')->where('id', $p->id)->update(['status' => 'requested']);
                }
                $this->applyResult((int) $p->id, $res['status'], $res['reason'] ?? null, $res['provider_status'] ?? null,
                    array_intersect_key($res, array_flip(['income_tax', 'local_tax', 'amount'])));
                $n++;
            } catch (\Throwable $e) {
                Log::warning('starttoo payout sync failed', ['payout' => $p->id, 'error' => $e->getMessage()]);
            }
        }
        return $n;
    }

    // ================================================================ 지급 후 환불 · 상계 · 청구

    /**
     * 이미 지급했거나 지급 요청한 예약에서 돈을 돌려줘야 할 때(작가 제12조 제6항): 고객에게는 먼저 환불하고(회사 부담),
     * 작가 원장에 음수 줄(reclaim)을 넣어 다음 정산에서 상계한다. 기한까지 상계되지 않으면 반환 청구 대상.
     */
    public function reclaim(object $r, int $amount, string $why, ?int $actionId = null): int
    {
        if ($amount <= 0) return 0;
        $id = app(SettlementLedger::class)->add($r, 'reclaim', -$amount, 0, [], ['reason' => $why], $actionId);
        $this->db()->table('starttoo_stl_entries')->where('id', $id)->update(['reclaim_due_at' => now()->addDays($this->rules()->int('settle.reclaim_days'))]);
        $this->db()->table('starttoo_stl_company_entries')->insert([
            'action_id' => $actionId, 'reservation_id' => $r->id, 'kind' => 'company_refund', 'amount' => $amount,
            'meta' => json_encode(['reason' => $why, 'reclaim_entry' => $id], JSON_UNESCAPED_UNICODE), 'created_at' => now(),
        ]);
        return $id;
    }

    /** 지급 전 줄이면 지급 요청을 막고(보류 · 취소), 이미 지급했으면 reclaim. 반환: 처리 방식 */
    public function settleRefund(object $r, int $amount, string $why, ?int $actionId = null): string
    {
        $pending = $this->db()->table('starttoo_stl_entries')->where('reservation_id', $r->id)->whereIn('status', ['waiting', 'held', 'batched', 'carried'])
            ->where('net', '>', 0)->orderByDesc('id')->get();
        $left = $amount;
        foreach ($pending as $e) {
            if ($left <= 0) break;
            // 지급 전: 반대 부호 줄로 상쇄(원 줄은 고치지 않는다)
            $part = min($left, (int) $e->gross);
            app(SettlementLedger::class)->add($r, 'reversal', -$part, 0, [], ['origin' => (int) $e->id, 'reason' => $why], $actionId);
            $this->db()->table('starttoo_stl_entries')->where('type', 'reversal')->where('reservation_id', $r->id)->orderByDesc('id')->limit(1)->update(['origin_id' => $e->id]);
            $left -= $part;
        }
        if ($left > 0) {
            $this->reclaim($r, $left, $why, $actionId);
            return $left === $amount ? 'reclaim' : 'partial';
        }
        return 'reversed';
    }

    /** 청구 기한이 지난 음수 줄(대시보드 「오늘 처리할 일」) */
    public function overdueClaims(): array
    {
        return $this->db()->table('starttoo_stl_entries')->where('net', '<', 0)->whereIn('status', ['waiting', 'carried'])
            ->whereNotNull('reclaim_due_at')->where('reclaim_due_at', '<', now())->orderBy('reclaim_due_at')->limit(200)->get()->all();
    }

    // ================================================================ 경보(대시보드)

    public function alerts(): array
    {
        $soon = now()->addDay();
        return [
            // 지급 기한 1일 전인데 배치에 안 들어간 줄
            'due_soon' => $this->db()->table('starttoo_stl_entries')->where('status', 'waiting')->where('net', '>', 0)->where('pay_by', '<=', $soon)->count(),
            'held_long' => $this->db()->table('starttoo_stl_entries')->where('status', 'held')->where('held_at', '<', now()->subDays($this->rules()->int('settle.hold_alert_days')))->count(),
            'failed' => $this->db()->table('starttoo_stl_payouts')->where('status', 'failed')->count(),
            'claims' => count($this->overdueClaims()),
            'recon_open' => $this->db()->table('starttoo_stl_recon')->where('status', 'open')->count(),
        ];
    }

    // ================================================================ 작가 화면(A-SET-10)

    public function artistSummary(int $artist, string $tab = 'all'): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $q = $this->db()->table('starttoo_stl_entries as e')->leftJoin('starttoo_rsv_reservations as r', 'r.id', '=', 'e.reservation_id')
            ->leftJoin('starttoo_users as u', 'u.id', '=', 'r.customer_id')->leftJoin('starttoo_stl_payouts as p', 'p.id', '=', 'e.payout_id')
            ->where('e.artist_id', $artist);
        $q = match ($tab) {
            'scheduled' => $q->whereIn('e.status', ['waiting', 'batched', 'requested', 'carried']),
            'held' => $q->where('e.status', 'held'),
            'paid' => $q->where('e.status', 'paid'),
            default => $q,
        };
        $rows = $q->orderByDesc('e.id')->limit(100)->get(['e.*', 'u.nickname as customer_name', 'r.completed_at', 'r.cancelled_at', 'p.paid_at as payout_paid_at', 'p.requested_at as payout_requested_at'])
            ->map(fn ($e) => [
                'id' => (int) $e->id, 'type' => $e->type, 'type_label' => self::TYPE_LABELS[$e->type] ?? $e->type,
                'reservation_id' => $e->reservation_id ? (int) $e->reservation_id : null, 'customer_name' => $e->customer_name,
                'gross' => (int) $e->gross, 'points_covered' => (int) $e->points_covered, 'fee_rate' => (float) $e->fee_rate,
                'fee' => (int) $e->fee, 'fee_vat' => (int) $e->fee_vat, 'pg_fee' => (int) $e->pg_fee, 'net' => (int) $e->net,
                'status' => $e->status, 'hold_reason' => $e->hold_reason, 'settled_at' => $iso($e->settled_at), 'pay_by' => $iso($e->pay_by),
                'paid_at' => $iso($e->paid_at), 'basis' => json_decode((string) $e->basis, true) ?: [],
            ])->all();
        $open = $this->db()->table('starttoo_stl_entries')->where('artist_id', $artist);
        $next = $this->db()->table('starttoo_stl_payouts')->where('artist_id', $artist)->whereIn('status', ['draft', 'requested'])->orderBy('id')->first();
        return [
            'next' => [
                'amount' => (int) ($next->amount ?? (clone $open)->whereIn('status', ['waiting', 'batched', 'requested'])->sum('net')),
                'date' => $next ? $this->db()->table('starttoo_stl_batches')->where('id', $next->batch_id)->value('run_on') : null,
                'scheduled_count' => (clone $open)->whereIn('status', ['waiting', 'batched', 'requested'])->count(),
                'held_count' => (clone $open)->where('status', 'held')->count(), 'held_amount' => (int) (clone $open)->where('status', 'held')->sum('net'),
                'carried' => (int) (clone $open)->where('status', 'carried')->sum('net'),
            ],
            'items' => $rows,
        ];
    }

    public const TYPE_LABELS = [
        'service' => '시술 대금', 'cancel_fee' => '고객 취소 위약금', 'noshow' => '노쇼 예약금', 'unpaid' => '잔금 미결제 예약금',
        'box_session' => '박스페이 회차분', 'box_terminate' => '박스페이 해지 위약금', 'deduct' => '차감', 'reclaim' => '재정산 청구',
        'manual' => '수동 조정', 'reversal' => '역분개',
    ];

    // ================================================================ 공통

    private function company(object $p, string $kind, int $amount): void
    {
        if ($amount === 0) return;
        $this->db()->table('starttoo_stl_company_entries')->insert([
            'kind' => $kind, 'amount' => $amount, 'meta' => json_encode(['payout' => (int) $p->id, 'artist' => (int) $p->artist_id]), 'created_at' => now(),
        ]);
    }

    private function lockPayout(int $id): object
    {
        $p = $this->db()->table('starttoo_stl_payouts')->where('id', $id)->lockForUpdate()->first();
        if (!$p) $this->fail('PAYOUT_NOT_FOUND', '지급 건을 찾을 수 없어요.');
        return $p;
    }

    private function fail(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], 422));
    }
}
