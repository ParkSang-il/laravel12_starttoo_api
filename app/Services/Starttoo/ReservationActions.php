<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * 결제 예약 Phase 2(기획안 F03 · F04): 취소 · 환불 · 일정 변경 · 신분증 확인 · 시술 완료 · 잔금 · 노쇼 · 이의.
 * 모든 상태 변경은 ReservationStates 를 거치고, 돈이 움직이면 환불(Refunds) · 정산 원장(SettlementLedger)에 남긴다.
 * 규칙값은 예약 확정 때 저장한 rules_snapshot 을 먼저 쓴다(그 뒤 규칙이 바뀌어도 이 예약은 그대로).
 */
class ReservationActions
{
    // 문구는 디자인 CancelConfirm 과 같게
    public const CANCEL_REASONS = ['schedule' => '일정이 맞지 않아요', 'rethink' => '마음이 바뀌었어요', 'other_artist' => '다른 작가에게 받기로 했어요', 'other' => '기타'];
    public const APPEAL_KINDS = ['noshow' => '노쇼 이의', 'artist_absent' => '작가가 없어요', 'balance_dispute' => '잔금 증액 분쟁',
        // 시술 불만(서비스 약관 제30조 제2항 · 제39조, 기획 F04): 접수 즉시 정산 보류, 운영이 조정 의견을 낸다(구속력 없음)
        'service_complaint' => '시술 불만'];

    private function db() { return app(ProjectDatabase::class)->database(); }
    private function states(): ReservationStates { return app(ReservationStates::class); }

    /** 예약에 저장된 규칙값(없으면 지금 규칙값) */
    private function rule(object $r, string $key): int
    {
        $snap = json_decode((string) $r->rules_snapshot, true) ?: [];
        return array_key_exists($key, $snap) ? (int) $snap[$key] : app(RuleValues::class)->int($key);
    }

    private function find(int $viewer, int $id, string $role): object
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
        $col = $role === 'artist' ? 'artist_id' : 'customer_id';
        if (!$r || (int) $r->{$col} !== $viewer) $this->fail(404, 'RESERVATION_NOT_FOUND', '예약을 찾을 수 없어요.');
        return $r;
    }

    private function lock(int $id): object
    {
        return $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->lockForUpdate()->first();
    }

    private function depositPayment(int $reservationId): ?object
    {
        return $this->db()->table('starttoo_pay_payments')->where('reservation_id', $reservationId)->where('kind', 'deposit')
            ->whereIn('status', ['paid', 'partial_cancelled', 'va_issued'])->orderByDesc('id')->first();
    }

    // ================================================================ 고객 취소(C-CXL-01 · 02)

    /**
     * 지금 취소하면: 구간 · 위약금 · 환불액. 청약철회(확인서 7일)가 구간보다 우선,
     * 작가 제안 일정을 거절한 뒤의 취소는 언제든 전액 환불(서비스 제18조 제2항). 위약금은 적립금에서 먼저 뺀다.
     */
    public function cancelQuote(object $r, ?Carbon $at = null, bool $forceLate = false): array
    {
        $at ??= now();
        $start = Carbon::parse($r->starts_at);
        $p = $this->depositPayment((int) $r->id);
        $paid = $p && $p->status !== 'va_issued' ? (int) $p->amount : 0;
        $points = $p && $p->status !== 'va_issued' ? (int) $p->points_used : 0;
        $deposit = $paid + $points;
        // 구간은 취소 규정 표와 같은 함수(CancelPolicy)로 정한다. 확인서를 보내지 않았으면 청약철회 기간이 아직 시작되지 않은 것
        // → 기간 안으로 본다(전자상거래법 제17조 제2항 단서, 고객에게 유리하게)
        $rules = CancelPolicy::rules(json_decode((string) $r->rules_snapshot, true) ?: []);
        $receipt = $r->receipt_sent_at ? Carbon::parse($r->receipt_sent_at) : null;
        [$tier, $pct, $changesAt] = match (true) {
            $r->status === 'awaiting_deposit' => ['unpaid', 0, null],
            $r->proposal_rejected_at !== null => ['full', 0, null],
            default => CancelPolicy::tierAt($rules, $start, $receipt, $at),
        };
        // 노쇼 판정 등: 청약철회 기간이 아니면 늦은 구간으로
        if ($forceLate && in_array($tier, ['free', 'mid'], true)) [$tier, $pct, $changesAt] = ['late', $rules['cancel.penalty_late_pct'], null];
        $penalty = intdiv($deposit * $pct, 100);
        $pointsBurn = min($points, $penalty);
        $cashPenalty = $penalty - $pointsBurn;
        return [
            'tier' => $tier, 'tier_label' => ['unpaid' => '입금 전', 'full' => '작가 일정 제안 거절 후', 'withdrawal' => '청약철회 기간',
                'free' => '위약금 없는 기간', 'mid' => "위약금 {$pct}% 구간", 'late' => "위약금 {$pct}% 구간"][$tier],
            'penalty_pct' => $pct, 'deposit' => $deposit, 'penalty' => $penalty,
            'refund' => max(0, $paid - $cashPenalty), 'points_restore' => $points - $pointsBurn, 'points_burn' => $pointsBurn,
            'changes_at' => $changesAt?->toIso8601String(),
            'needs_account' => $p && $p->method === 'virtual_account' && $p->status !== 'va_issued' && max(0, $paid - $cashPenalty) > 0,
        ];
    }

    public function cancelPreview(int $viewer, int $id): array
    {
        $r = $this->find($viewer, $id, 'customer');
        $this->assertCustomerCancellable($r);
        return $this->cancelQuote($r) + ['reasons' => self::CANCEL_REASONS, 'banks' => Refunds::BANKS];
    }

    private function assertCustomerCancellable(object $r): void
    {
        if (!in_array($r->status, ['awaiting_deposit', 'confirmed'], true)) $this->fail(409, 'ALREADY_HANDLED', '취소할 수 없는 예약이에요.');
        if (now()->gte(Carbon::parse($r->starts_at))) $this->fail(409, 'CANCEL_STARTED', '시술이 시작된 뒤에는 앱에서 취소할 수 없어요. 문제가 있으면 신고해주세요.');
    }

    /** 취소 실행. 화면을 연 사이 금액이 바뀌었으면(구간 변경) 새 금액을 돌려주고 다시 확인받는다 */
    public function cancel(int $viewer, int $id, array $input): array
    {
        $r = $this->find($viewer, $id, 'customer');
        $reason = (string) ($input['reason'] ?? '');
        if (!isset(self::CANCEL_REASONS[$reason])) $this->fail(422, 'CANCEL_REASON', '취소 사유를 골라주세요.');
        $account = $input['account'] ?? null;
        $orderToCancel = null;
        $result = $this->db()->transaction(function () use ($id, $viewer, $reason, $input, $account, &$orderToCancel) {
            $r = $this->lock($id);
            $this->assertCustomerCancellable($r);
            $q = $this->cancelQuote($r);
            if (array_key_exists('expected_refund', $input) && (int) $input['expected_refund'] !== $q['refund']) {
                $this->fail(409, 'CANCEL_AMOUNT_CHANGED', '취소 구간이 바뀌어 환불 금액이 달라졌어요. 다시 확인해주세요.', ['quote' => $q]);
            }
            if ($q['needs_account'] && ($err = Refunds::validateAccount($account))) $this->fail(422, 'REFUND_ACCOUNT', $err);
            $this->states()->transition($id, 'cancelled_customer', 'customer.cancel', ['actor_type' => 'customer', 'actor_id' => $viewer],
                ['tier' => $q['tier'], 'refund' => $q['refund'], 'penalty' => $q['penalty']],
                function ($fresh) use ($q, $reason, $account, &$orderToCancel) {
                    $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)
                        ->update(['cancel_reason' => self::CANCEL_REASONS[$reason], 'cancel_tier' => $q['tier']]);
                    $this->settleCancel($fresh, $q, 'customer_cancel', $account, $orderToCancel);
                });
            $this->chat($r, (int) $r->customer_id, '고객이 예약을 취소했어요.' . ($q['refund'] > 0 ? ' 환불 ' . number_format($q['refund']) . '원' : ''), 'reservation_cancelled');
            return $q;
        }, 3);
        if ($orderToCancel) $this->cancelVirtualAccount($orderToCancel);
        $refund = $this->db()->table('starttoo_pay_refunds')->where('reservation_id', $id)->orderByDesc('id')->first();
        $method = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $id)->where('kind', 'deposit')->orderByDesc('id')->value('method');
        return ['status' => 'cancelled_customer', 'refund_due_at' => $refund ? Carbon::parse($refund->due_at)->toIso8601String() : null,
            'refund_method' => $method] + $result;
    }

    /** 취소 돈 처리: 환불 건 · 위약금 정산 줄 · 입금 전 가상계좌 취소 · 타이머 정리 */
    private function settleCancel(object $r, array $q, string $reason, ?array $account, ?string &$orderToCancel = null, ?int $actionId = null): void
    {
        $p = $this->depositPayment((int) $r->id);
        if ($p && $p->status === 'va_issued') {
            $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update(['status' => 'cancelled', 'cancel_reason' => 'customer_cancel', 'updated_at' => now()]);
            app(Points::class)->restore((int) $p->id, (int) $p->points_used);
            $orderToCancel = $p->order_id;
        } elseif ($p) {
            app(Refunds::class)->create($p, $q['refund'], $q['points_restore'], $reason, $account, $actionId);
            if ($q['penalty'] > 0) {
                app(SettlementLedger::class)->add($r, 'cancel_fee', $q['penalty'], $q['points_burn'], [(int) $p->id],
                    ['tier' => $q['tier'], 'pct' => $q['penalty_pct'], 'reason' => $reason], $actionId);
            }
        }
        foreach (['va_expire', 'reschedule_due', 'balance_due', 'balance_remind'] as $kind) app(Timers::class)->cancel($kind, 'reservation', (int) $r->id);
    }

    private function cancelVirtualAccount(string $orderId): void
    {
        try { app(PaymentGateway::class)->cancelVirtualAccount($orderId); }
        catch (\Throwable $e) { report($e); }
    }

    // ================================================================ 작가 취소 · 운영 취소(전액 환불)

    public function artistCancel(int $viewer, int $id, array $input): array
    {
        $this->find($viewer, $id, 'artist');
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 2) $this->fail(422, 'CANCEL_REASON', '취소 사유를 적어주세요.');
        $orderToCancel = null;
        $this->db()->transaction(function () use ($id, $viewer, $reason, &$orderToCancel) {
            $r = $this->lock($id);
            if (!in_array($r->status, ['awaiting_deposit', 'confirmed'], true)) $this->fail(409, 'ALREADY_HANDLED', '취소할 수 없는 예약이에요.');
            $target = $r->status === 'awaiting_deposit' ? null : 'cancelled_artist';
            if ($target === null) $this->fail(409, 'ARTIST_CANCEL_UNPAID', '입금 전 예약은 기한이 지나면 자동으로 취소돼요.');
            $this->states()->transition($id, 'cancelled_artist', 'artist.cancel', ['actor_type' => 'artist', 'actor_id' => $viewer], ['reason' => $reason],
                function ($fresh) use ($reason, &$orderToCancel) {
                    $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)->update(['cancel_reason' => mb_substr($reason, 0, 300), 'cancel_tier' => 'full']);
                    $this->refundAll($fresh, 'artist_cancel', $orderToCancel);
                });
            $this->chat($r, (int) $r->artist_id, '작가가 예약을 취소했어요. 예약금은 전액 환불돼요.', 'reservation_cancelled');
        }, 3);
        if ($orderToCancel) $this->cancelVirtualAccount($orderToCancel);
        return ['status' => 'cancelled_artist', 'recent_cancels' => $this->artistCancelCount($viewer)];
    }

    /** 작가 취소 확인 시트: 「고객에게 전액 환불 · 결제 수수료는 다음 정산에서 차감 · 최근 90일 취소 N건」 */
    public function artistCancelPreview(int $viewer, int $id): array
    {
        $r = $this->find($viewer, $id, 'artist');
        $p = $this->depositPayment((int) $r->id);
        return ['refund' => $p ? (int) $p->amount + (int) $p->points_used : 0, 'recent_cancels' => $this->artistCancelCount($viewer)];
    }

    private function artistCancelCount(int $artist): int
    {
        return $this->db()->table('starttoo_rsv_reservations')->where('artist_id', $artist)->where('status', 'cancelled_artist')
            ->where('closed_at', '>=', now()->subDays(90))->count();
    }

    /** 전액 환불(작가 취소 · 작가 부재 · 노쇼 이의 인용). 결제 수수료는 작가 차감 줄(금액은 대사 후 Phase 4) */
    public function refundAll(object $r, string $reason, ?string &$orderToCancel = null, ?int $actionId = null): void
    {
        $p = $this->depositPayment((int) $r->id);
        if ($p && $p->status === 'va_issued') {
            $this->db()->table('starttoo_pay_payments')->where('id', $p->id)->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'updated_at' => now()]);
            app(Points::class)->restore((int) $p->id, (int) $p->points_used);
            $orderToCancel = $p->order_id;
        } elseif ($p) {
            app(Refunds::class)->create($p, (int) $p->amount, (int) $p->points_used, $reason, null, $actionId);
            // 작가 사유 전액 환불(작가 취소 · 자격 박탈): 결제 수수료는 작가 차감 줄(금액은 대사 후 확정)
            if (in_array($reason, ['artist_cancel', 'artist_revoked'], true)) {
                $why = $reason === 'artist_revoked' ? '자격 박탈 환불 결제 수수료' : '작가 취소 결제 수수료';
                app(SettlementLedger::class)->add($r, 'deduct', 0, 0, [(int) $p->id], ['why' => $why, 'reason' => $reason, 'pg_fee' => '대사 후 확정'], $actionId);
            }
        }
        foreach (['va_expire', 'reschedule_due', 'balance_due', 'balance_remind', 'noshow_appeal'] as $kind) app(Timers::class)->cancel($kind, 'reservation', (int) $r->id);
    }

    // ================================================================ 아티스트 자격 철회(작가 약관 제24조 제2항)

    /**
     * 자격 철회 실행 때(ArtistApplications::executeRevoke): 시술하지 않은 결제 예약을 모두 끝내고 전액 환불, 정산은 보류.
     * - 박스페이 작품(1회차 완료 후): 작가 사유 중단 → 정산하지 않은 금액 전액 환불(ReservationProjects::stop)
     * - 입금 대기 · 예약 확정 · 노쇼 이의 대기: 운영 취소 + 예약금 전액 환불(가상계좌는 발급 취소)
     * - 결제 전 견적: 취소(결제 버튼이 닫힌다)
     * - 이미 시술한 예약(잔금 대기 · 완료)은 그대로 두고, 이 작가의 지급 전 정산 줄은 모두 보류
     * @return array{reservations:int, projects:int, quotes:int, held:int}
     */
    public function cancelForRevokedArtist(int $artist, int $adminId, string $reason): array
    {
        $actionId = (int) $this->db()->table('starttoo_admin_actions')->insertGetId([
            'admin_id' => $adminId, 'kind' => 'artist_revoke', 'reason_code' => 'artist.revoked',
            'memo' => mb_substr($reason, 0, 2000), 'before' => json_encode(['artist_id' => $artist]), 'after' => null, 'created_at' => now(),
        ]);
        $by = ['actor_type' => 'admin', 'actor_id' => $adminId, 'action_id' => $actionId];
        $projects = $reservations = 0;

        foreach ($this->db()->table('starttoo_rsv_projects')->where('artist_id', $artist)->where('status', 'active')->pluck('id') as $pid) {
            try {
                app(ReservationProjects::class)->stop((int) $pid, 'artist', null, 'revoked');
                $projects++;
            } catch (HttpResponseException) {
                // 1회차 전이면 아래 예약 취소로 함께 끝난다
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $ids = $this->db()->table('starttoo_rsv_reservations')->where('artist_id', $artist)
            ->whereIn('status', ['awaiting_deposit', 'confirmed', 'no_show_pending'])->pluck('id');
        foreach ($ids as $id) {
            $orderToCancel = null;
            try {
                $this->db()->transaction(function () use ($id, $by, $actionId, &$orderToCancel) {
                    $r = $this->lock((int) $id);
                    if (!in_array($r->status, ['awaiting_deposit', 'confirmed', 'no_show_pending'], true)) return;
                    $this->states()->transition((int) $id, 'cancelled_admin', 'admin.artist_revoked', $by, [],
                        function ($fresh) use ($actionId, &$orderToCancel) {
                            $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)
                                ->update(['cancel_reason' => '작가 자격 철회', 'cancel_tier' => 'full']);
                            $this->refundAll($fresh, 'artist_revoked', $orderToCancel, $actionId);
                        });
                    $this->chat($r, (int) $r->artist_id, '작가의 활동 자격이 철회되어 예약이 취소됐어요. 낸 금액은 전액 환불돼요.', 'reservation_cancelled');
                    $customer = (int) $r->customer_id;
                    $this->db()->afterCommit(fn () => app(ReservationNotifier::class)
                        ->send($customer, 'reservation_cancelled_customer', ['push'], [], (int) $r->id));
                }, 3);
                $reservations++;
            } catch (\Throwable $e) {
                report($e);
            }
            if ($orderToCancel) $this->cancelVirtualAccount($orderToCancel);
        }

        $quotes = $this->db()->table('starttoo_quotes')->where('artist_id', $artist)->whereNotNull('pay_type')
            ->whereNull('reservation_id')->whereNull('cancelled_at')->whereNull('superseded_at')->update(['cancelled_at' => now()]);
        $held = app(SettlementLedger::class)->holdArtist($artist);
        $this->db()->table('starttoo_admin_actions')->where('id', $actionId)
            ->update(['after' => json_encode(compact('reservations', 'projects', 'quotes', 'held'))]);
        return compact('reservations', 'projects', 'quotes', 'held');
    }

    // ================================================================ 일정 변경

    /** 고객 요청 · 작가 제안에 쓸 작가의 빈 시간(이 예약의 소요 시간 기준) */
    public function changeSlots(int $viewer, int $id): array
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
        if (!$r || ((int) $r->customer_id !== $viewer && (int) $r->artist_id !== $viewer)) $this->fail(404, 'RESERVATION_NOT_FOUND', '예약을 찾을 수 없어요.');
        return ['slots' => app(Reservations::class)->suggestSlots((int) $r->artist_id, now()->addHours(2), 12, (int) $r->id)];
    }

    /**
     * 운영이 노쇼 이의를 인정해 예약을 다시 확정(noshow.accept_reschedule)한 뒤 아직 새 일정으로 바꾸지 않았는지.
     * 이때는 시술 시각이 이미 지나 있으므로 일정 변경을 마감 · 횟수와 상관없이 한 번 할 수 있고, 고객 변경 횟수에 넣지 않는다.
     */
    public function freeReschedule(object $r): bool
    {
        if ($r->status !== 'confirmed') return false;
        $reopened = $this->db()->table('starttoo_rsv_events')->where('reservation_id', $r->id)->where('cause', 'admin.appeal')
            ->where('to_status', 'confirmed')->orderByDesc('id')->value('id');
        if (!$reopened) return false;
        return !$this->db()->table('starttoo_rsv_events')->where('reservation_id', $r->id)->where('cause', 'change.accepted')->where('id', '>', $reopened)->exists();
    }

    public function requestChange(int $viewer, int $id, array $input): array
    {
        $this->find($viewer, $id, 'customer');
        $new = $this->parseStart($input['starts_at'] ?? null);
        return $this->db()->transaction(function () use ($viewer, $id, $new) {
            $r = $this->lock($id);
            if ($r->status !== 'confirmed') $this->fail(409, 'ALREADY_HANDLED', '확정된 예약만 일정을 바꿀 수 있어요.');
            if ($r->change_starts_at) $this->fail(409, 'CHANGE_PENDING', '이미 답을 기다리는 일정 변경이 있어요.');
            $free = $this->freeReschedule($r);
            if (!$free && (int) $r->customer_changes >= $this->rule($r, 'reschedule.max')) $this->fail(409, 'CHANGE_USED', '일정 변경 요청은 한 번만 할 수 있어요.');
            $start = Carbon::parse($r->starts_at);
            if (!$free && now()->gt($start->copy()->subHours($this->rule($r, 'reschedule.before_hours')))) {
                $this->fail(409, 'CHANGE_TOO_LATE', '일정 변경은 시술 ' . $this->rule($r, 'reschedule.before_hours') . '시간 전까지만 요청할 수 있어요.');
            }
            $this->assertNewSlot($r, $new);
            $due = now()->addHours($this->rule($r, 'reschedule.reply_hours'));
            // 운영 재확정 뒤에는 원래 시술 시각이 이미 지났으므로 답 기한을 그 시각으로 자르지 않는다
            if (!$free && $due->gt($start)) $due = $start->copy();
            $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update([
                'change_starts_at' => $new, 'change_by' => 'customer', 'change_due_at' => $due, 'updated_at' => now(),
            ]);
            app(Timers::class)->schedule('reschedule_due', 'reservation', $id, $due, [], 'c' . now()->timestamp);
            $this->chat($r, $viewer, '고객이 일정 변경을 요청했어요 · ' . $this->when($start) . ' → ' . $this->when($new), 'change_requested');
            return ['change_starts_at' => $new->toIso8601String(), 'change_due_at' => $due->toIso8601String()];
        }, 3);
    }

    public function proposeChange(int $viewer, int $id, array $input): array
    {
        $this->find($viewer, $id, 'artist');
        $new = $this->parseStart($input['starts_at'] ?? null);
        return $this->db()->transaction(function () use ($viewer, $id, $new) {
            $r = $this->lock($id);
            if ($r->status !== 'confirmed') $this->fail(409, 'ALREADY_HANDLED', '확정된 예약만 일정을 바꿀 수 있어요.');
            if ($r->change_starts_at) $this->fail(409, 'CHANGE_PENDING', '이미 답을 기다리는 일정 변경이 있어요.');
            $free = $this->freeReschedule($r);
            if (!$free && now()->gte(Carbon::parse($r->starts_at))) $this->fail(409, 'CHANGE_TOO_LATE', '시술 시작 뒤에는 일정을 바꿀 수 없어요.');
            $this->assertNewSlot($r, $new);
            $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update([
                'change_starts_at' => $new, 'change_by' => 'artist',
                'change_due_at' => $free ? now()->addHours($this->rule($r, 'reschedule.reply_hours')) : Carbon::parse($r->starts_at), 'updated_at' => now(),
            ]);
            $this->chat($r, $viewer, '작가가 새 일정을 제안했어요 · ' . $this->when(Carbon::parse($r->starts_at)) . ' → ' . $this->when($new), 'change_proposed');
            return ['change_starts_at' => $new->toIso8601String()];
        }, 3);
    }

    /** 작가: 고객 요청에 답 / 고객: 작가 제안에 답 */
    public function answerChange(int $viewer, int $id, bool $accept): array
    {
        return $this->db()->transaction(function () use ($viewer, $id, $accept) {
            $r = $this->lock($id);
            if (!$r || $r->status !== 'confirmed' || !$r->change_starts_at) $this->fail(409, 'ALREADY_HANDLED', '답할 일정 변경이 없어요.');
            $responder = $r->change_by === 'customer' ? (int) $r->artist_id : (int) $r->customer_id;
            if ($responder !== $viewer) $this->fail(403, 'NOT_RESPONDER', '이 일정 변경에 답할 수 없어요.');
            $old = Carbon::parse($r->starts_at);
            $new = Carbon::parse($r->change_starts_at);
            $update = ['change_starts_at' => null, 'change_by' => null, 'change_due_at' => null, 'updated_at' => now()];
            if ($accept) {
                $this->assertNewSlot($r, $new);
                $duration = $r->ends_at ? Carbon::parse($r->starts_at)->diffInMinutes(Carbon::parse($r->ends_at), true) : 0;
                $update += ['starts_at' => $new, 'ends_at' => $duration ? $new->copy()->addMinutes((int) $duration) : null, 'rescheduled_at' => now()];
                // 운영 재확정 뒤 첫 변경은 고객 변경 횟수에 넣지 않는다(채팅 「예약을 다시 확정했어요」 카드 안내)
                if ($r->change_by === 'customer' && !$this->freeReschedule($r)) $update['customer_changes'] = (int) $r->customer_changes + 1;
                $this->db()->table('starttoo_rsv_events')->insert([
                    'reservation_id' => $id, 'from_status' => 'confirmed', 'to_status' => 'confirmed', 'cause' => 'change.accepted',
                    'actor_type' => $r->change_by === 'customer' ? 'artist' : 'customer', 'actor_id' => $viewer,
                    'meta' => json_encode(['from' => $old->toIso8601String(), 'to' => $new->toIso8601String()]), 'created_at' => now(),
                ]);
            } elseif ($r->change_by === 'artist') {
                // 작가 제안을 거절한 고객은 이후 언제 취소해도 전액 환불
                $update['proposal_rejected_at'] = now();
            }
            $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update($update);
            app(Timers::class)->cancel('reschedule_due', 'reservation', $id);
            $this->chat($r, $viewer, $accept ? '예약 일정이 변경됐어요 · ' . $this->when($old) . ' → ' . $this->when($new)
                : ($r->change_by === 'customer' ? '작가가 일정 변경 요청을 거절했어요. 원래 일정으로 진행돼요.' : '고객이 제안한 일정을 거절했어요.'),
                $accept ? 'change_accepted' : 'change_rejected');
            return ['accepted' => $accept, 'starts_at' => ($accept ? $new : $old)->toIso8601String()];
        }, 3);
    }

    /** 타이머: 응답 기한이 지나면 원래 일정 유지(고객 요청 횟수는 쓰지 않은 것으로) */
    public function onChangeExpired(int $id): void
    {
        $this->db()->transaction(function () use ($id) {
            $r = $this->lock($id);
            if (!$r || !$r->change_starts_at || $r->change_by !== 'customer' || Carbon::parse($r->change_due_at)->isFuture()) return;
            $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update(['change_starts_at' => null, 'change_by' => null, 'change_due_at' => null, 'updated_at' => now()]);
            $this->chat($r, (int) $r->artist_id, '작가가 기한 안에 답하지 않아 원래 일정으로 진행돼요. 일정 변경 요청은 다시 할 수 있어요.', 'change_expired');
        }, 3);
    }

    private function parseStart($value): Carbon
    {
        try {
            $at = Carbon::parse((string) $value, 'Asia/Seoul')->timezone(config('app.timezone'))->seconds(0);
        } catch (\Throwable) {
            $this->fail(422, 'INVALID_START', '새 일시를 골라주세요.');
        }
        if ($at->lte(now())) $this->fail(422, 'INVALID_START', '지난 시간은 고를 수 없어요.');
        return $at;
    }

    private function assertNewSlot(object $r, Carbon $new): void
    {
        $minutes = $r->ends_at ? (int) Carbon::parse($r->starts_at)->diffInMinutes(Carbon::parse($r->ends_at), true) : 60;
        app(Reservations::class)->lockArtist((int) $r->artist_id);
        app(Reservations::class)->assertSlotFree((int) $r->artist_id, $new, $new->copy()->addMinutes(max(30, $minutes)), null, (int) $r->id);
    }

    // ================================================================ 시술 당일(A-RSV-20 · 21)

    /** 신분증 확인: 확인됨 → 완료 처리 가능 / 확인 불가 → 고객 사유 취소(당일 위약금 100%, 청약철회 기간이면 0%) */
    public function idCheck(int $viewer, int $id, bool $ok): array
    {
        $this->find($viewer, $id, 'artist');
        if ($ok) {
            return $this->db()->transaction(function () use ($id) {
                $r = $this->lock($id);
                if ($r->status !== 'confirmed') $this->fail(409, 'ALREADY_HANDLED', '확정된 예약만 확인할 수 있어요.');
                if (now()->lt(Carbon::parse($r->starts_at)->subHours(2))) $this->fail(409, 'TOO_EARLY', '신분증 확인은 시술 당일(시작 2시간 전부터) 할 수 있어요.');
                $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update(['id_check' => 'ok', 'id_checked_at' => now(), 'updated_at' => now()]);
                app(ReservationFulfillment::class)->log($id, 'id_checked', 'artist', (int) $r->artist_id);
                return ['id_check' => 'ok'];
            }, 3);
        }
        $orderToCancel = null;
        $q = $this->db()->transaction(function () use ($id, $viewer, &$orderToCancel) {
            $r = $this->lock($id);
            if ($r->status !== 'confirmed') $this->fail(409, 'ALREADY_HANDLED', '확정된 예약만 처리할 수 있어요.');
            $q = $this->cancelQuote($r, null, true);
            $this->states()->transition($id, 'cancelled_customer', 'artist.id_check_failed', ['actor_type' => 'artist', 'actor_id' => $viewer], ['tier' => $q['tier']],
                function ($fresh) use ($q, &$orderToCancel) {
                    $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)
                        ->update(['id_check' => 'failed', 'id_checked_at' => now(), 'cancel_reason' => '신분증 확인 불가(만 19세 미확인)', 'cancel_tier' => $q['tier']]);
                    $this->settleCancel($fresh, $q, 'id_check_failed', null, $orderToCancel);
                });
            $this->chat($r, $viewer, '신분증 확인이 되지 않아 예약이 취소됐어요(고객 사유).', 'reservation_cancelled');
            return $q;
        }, 3);
        return ['id_check' => 'failed', 'refund' => $q['refund'], 'penalty' => $q['penalty']];
    }

    /**
     * 시술 완료 처리. 시작 시각 이후 · 신분증 확인 후. 잔금 수정은 사유 필수:
     * 감액은 바로 적용, 증액은 고객 동의 후(잔금 결제 화면). 잔금 0원이면 바로 「완료」.
     */
    public function complete(int $viewer, int $id, array $input): array
    {
        $this->find($viewer, $id, 'artist');
        return $this->db()->transaction(function () use ($viewer, $id, $input) {
            $r = $this->lock($id);
            if ($r->status !== 'confirmed') $this->fail(409, 'ALREADY_HANDLED', '확정된 예약만 완료 처리할 수 있어요.');
            if (now()->lt(Carbon::parse($r->starts_at))) $this->fail(409, 'TOO_EARLY', '시술 시작 시각 이후에 완료 처리할 수 있어요.');
            if ($r->id_check !== 'ok') $this->fail(409, 'ID_CHECK_REQUIRED', '먼저 신분증으로 만 19세를 확인해주세요.');
            $balance = (int) $r->balance;
            $update = ['updated_at' => now()];
            if ($r->pay_type === 'hourly') {
                // 타임제(약관 제7조 제2항 · 기획안 F05): 실제 작업 시간 × 단가 − 예약금. 예상의 120%까지는 바로, 넘는 부분은 고객 동의 후.
                // 예약금보다 적으면 잔금 0원으로 완료하고 차액은 돌려주지 않는다.
                $unit = max(1, $this->rule($r, 'hourly.unit_minutes'));
                $actual = (int) ($input['actual_minutes'] ?? 0);
                if ($actual < $unit || $actual % $unit !== 0) $this->fail(422, 'INVALID_MINUTES', "실제 작업 시간을 {$unit}분 단위로 넣어주세요.");
                $cap = intdiv((int) $r->est_minutes * $this->rule($r, 'hourly.cap_pct'), 100);
                $billable = min($actual, $cap);
                $over = max(0, $actual - $cap);
                $rate = (int) $r->hourly_rate;
                $balance = max(0, intdiv($rate * $billable, 60) - (int) $r->deposit);
                $update += ['actual_minutes' => $actual, 'over_minutes' => $over ?: null, 'balance' => $balance,
                    'total' => (int) $r->deposit + $balance, 'balance_original' => (int) $r->balance];
                if ($over > 0) {
                    $update['balance_proposed'] = max(0, intdiv($rate * $actual, 60) - (int) $r->deposit);
                    $update['balance_change_reason'] = '예상 시간의 ' . $this->rule($r, 'hourly.cap_pct') . '%를 넘은 ' . $over . '분(고객 동의 필요)';
                }
            } elseif ($r->pay_type === 'box') {
                // 박스페이: 1회차는 작품 금액의 나머지가 잔금(금액 수정 없음), 2회차부터는 결제 없음
            } elseif (array_key_exists('balance', $input) && $input['balance'] !== null && (int) $input['balance'] !== $balance) {
                $new = max(0, (int) $input['balance']);
                $why = trim((string) ($input['reason'] ?? ''));
                if (mb_strlen($why) < 2) $this->fail(422, 'BALANCE_REASON', '잔금을 바꾸는 사유를 적어주세요.');
                $update += ['balance_original' => $balance, 'balance_change_reason' => mb_substr($why, 0, 300)];
                if ($new < $balance) { $update['balance'] = $new; $balance = $new; }
                else $update['balance_proposed'] = $new;
            }
            $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->update($update);
            app(ReservationFulfillment::class)->log($id, 'performed', 'artist', $viewer, ['balance' => $balance, 'proposed' => $update['balance_proposed'] ?? null]);
            if ($balance === 0 && empty($update['balance_proposed'])) {
                $fresh = $this->states()->transition($id, 'completed', 'artist.perform_zero_balance', ['actor_type' => 'artist', 'actor_id' => $viewer]);
                $this->afterCompleted($fresh);
                $this->chat($r, $viewer, '시술이 완료됐어요. 잔금 없이 예약이 끝났어요.', 'completed');
                return ['status' => 'completed'];
            }
            $due = now()->addHours($this->rule($r, 'balance.due_hours'));
            $this->states()->transition($id, 'performed', 'artist.perform', ['actor_type' => 'artist', 'actor_id' => $viewer], [],
                function ($fresh) use ($due) {
                    $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)->update(['balance_due_at' => $due]);
                    $timers = app(Timers::class);
                    $timers->schedule('balance_due', 'reservation', (int) $fresh->id, $due);
                    // 잔금 알림: 요청 다음 날 · 그다음 날 · 기한 2시간 전
                    foreach ([now()->addDay(), now()->addDays(2), $due->copy()->subHours(2)] as $i => $at) {
                        if ($at->lt($due)) $timers->schedule('balance_remind', 'reservation', (int) $fresh->id, $at, ['n' => $i + 1], 'r' . ($i + 1));
                    }
                });
            // 기획안 F03(2026-12-11): 완료 처리 때 「시술이 완료되어 청약철회가 제한됩니다」 알림(푸시)을 잔금 요청과 함께
            // 박스페이는 시작된 회차만 철회가 제한된다(서비스 약관 제26조 제1항). 남은 회차는 확인서 + 7일 안이면 위약금 없이 철회
            $box = $r->pay_type === 'box';
            app(ReservationNotifier::class)->send((int) $r->customer_id, 'performed_withdrawal_limited', ['push'],
                ['body' => $box ? '1회차 시술이 완료됐어요. 시작된 회차만 청약철회가 제한됩니다.' : '시술이 완료되어 청약철회가 제한됩니다.'], $id);
            $this->chat($r, $viewer, ($box ? '1회차 시술이 완료됐어요. 시작된 회차만 철회가 제한돼요. ' : '시술이 완료되어 청약철회가 제한돼요. ')
                . '잔금 ' . number_format((int) ($update['balance_proposed'] ?? $balance)) . '원을 ' . $this->when($due) . '까지 결제해주세요.', 'performed');
            return ['status' => 'performed', 'balance' => $balance, 'balance_proposed' => $update['balance_proposed'] ?? null, 'balance_due_at' => $due->toIso8601String()];
        }, 3);
    }

    /** 완료(잔금 결제 · 잔금 0원): 시술 대금 정산 줄 · 적립금 1% */
    public function afterCompleted(object $r): void
    {
        if ($r->pay_type === 'box' && $r->project_id) {
            // 박스페이: 회차분으로 나눠 정산(1회차는 바로, 그 뒤는 72시간 확인 후)
            app(ReservationProjects::class)->afterSessionCompleted($r);
            if ((int) $r->session_no === 1) app(SettlementLedger::class)->earnPoints($r);
            foreach (['balance_due', 'balance_remind'] as $kind) app(Timers::class)->cancel($kind, 'reservation', (int) $r->id);
            return;
        }
        $ledger = app(SettlementLedger::class);
        $points = (int) $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->where('status', 'paid')->sum('points_used');
        $gross = (int) $r->deposit + (int) $r->balance;
        if ($gross > 0) $ledger->add($r, 'service', $gross, $points, $ledger->paymentIds((int) $r->id), ['deposit' => (int) $r->deposit, 'balance' => (int) $r->balance]);
        $ledger->earnPoints($r);
        foreach (['balance_due', 'balance_remind'] as $kind) app(Timers::class)->cancel($kind, 'reservation', (int) $r->id);
    }

    /** 타이머: 잔금 알림(푸시는 알림 모듈 기록, 채팅 안내로 함께) */
    public function onBalanceRemind(int $id, int $n): void
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $id)->first();
        if (!$r || $r->status !== 'performed') return;
        app(ReservationNotifier::class)->send((int) $r->customer_id, 'balance_remind_' . $n, ['push'], [], $id);
        $this->db()->transaction(fn () => $this->chat($r, (int) $r->artist_id,
            '잔금 결제 기한이 ' . $this->when(Carbon::parse($r->balance_due_at)) . '까지예요. 기한이 지나면 잔금 미결제로 처리돼요.', 'balance_remind'));
    }

    /** 타이머: 잔금 기한 지남 → 잔금 미결제(예약금은 작가 정산, 작가의 잔금 청구권은 남는다) */
    public function onBalanceDue(int $id): void
    {
        $this->db()->transaction(function () use ($id) {
            $r = $this->lock($id);
            if (!$r || $r->status !== 'performed') return;
            // 기한 전에 시작한 결제가 진행 중이면 조금 기다린다(F04 예외)
            $pending = $this->db()->table('starttoo_pay_payments')->where('reservation_id', $id)->where('kind', 'balance')
                ->whereIn('status', ['ready', 'va_issued'])->where('created_at', '<', $r->balance_due_at)->where('created_at', '>=', now()->subMinutes(30))->exists();
            if ($pending) {
                app(Timers::class)->schedule('balance_due', 'reservation', $id, now()->addMinutes(15), [], 'w' . now()->timestamp);
                return;
            }
            $this->states()->transition($id, 'balance_unpaid', 'timer.balance_due', ['actor_type' => 'system'], [], function ($fresh) {
                $p = $this->depositPayment((int) $fresh->id);
                if ($p) app(SettlementLedger::class)->add($fresh, 'unpaid', (int) $p->amount + (int) $p->points_used, (int) $p->points_used, [(int) $p->id], ['why' => '잔금 미결제 · 예약금 작가 정산']);
                app(Timers::class)->cancel('balance_remind', 'reservation', (int) $fresh->id);
            });
            $this->chat($r, (int) $r->artist_id, '잔금 결제 기한이 지나 「잔금 미결제」로 끝났어요. 예약금은 작가에게 정산되고, 작가의 잔금 청구권은 남아 있어요.', 'balance_unpaid');
        }, 3);
    }

    // ================================================================ 노쇼 · 이의

    public function noShow(int $viewer, int $id): array
    {
        $this->find($viewer, $id, 'artist');
        return $this->db()->transaction(function () use ($viewer, $id) {
            $r = $this->lock($id);
            if ($r->status !== 'confirmed') $this->fail(409, 'ALREADY_HANDLED', '확정된 예약만 노쇼 처리할 수 있어요.');
            // 운영이 다시 확정한 예약은 새 일정을 정하기 전까지 지난 시각으로 노쇼 처리하지 않는다
            if ($this->freeReschedule($r)) $this->fail(409, 'RESCHEDULE_FIRST', '운영이 다시 확정한 예약이에요. 먼저 새 일정을 정해주세요.');
            $open = Carbon::parse($r->starts_at)->addMinutes($this->rule($r, 'noshow.open_minutes'));
            if (now()->lt($open)) $this->fail(409, 'NOSHOW_TOO_EARLY', $this->when($open) . '부터 노쇼 처리할 수 있어요.');
            $due = now()->addHours($this->rule($r, 'noshow.appeal_hours'));
            $this->states()->transition($id, 'no_show_pending', 'artist.no_show', ['actor_type' => 'artist', 'actor_id' => $viewer], ['appeal_due' => $due->toIso8601String()],
                fn ($fresh) => app(Timers::class)->schedule('noshow_appeal', 'reservation', (int) $fresh->id, $due));
            $this->chat($r, $viewer, '작가가 노쇼로 처리했어요. ' . $this->when($due) . '까지 이의를 낼 수 있어요.', 'no_show');
            return ['status' => 'no_show_pending', 'appeal_due' => $due->toIso8601String()];
        }, 3);
    }

    /** 노쇼 확인 시트: 고객이 채팅으로 늦는다고 알렸는지(시작 2시간 전부터 고객이 보낸 메시지 수) */
    public function noShowPreview(int $viewer, int $id): array
    {
        $r = $this->find($viewer, $id, 'artist');
        $room = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('consultation_id');
        // 고객이 직접 쓴 텍스트 채팅만 센다(요청서 · 사진 · 시스템 안내 제외, 기기 확인 2026-12-11)
        $recent = $room ? $this->db()->table('starttoo_messages')->where('consultation_id', $room)->where('sender_id', $r->customer_id)
            ->where('kind', 'text')->where('created_at', '>=', Carbon::parse($r->starts_at)->subHours(2))->count() : 0;
        $p = $this->depositPayment((int) $r->id);
        return ['opens_at' => Carbon::parse($r->starts_at)->addMinutes($this->rule($r, 'noshow.open_minutes'))->toIso8601String(),
            'customer_messages_recent' => $recent, 'penalty' => $p ? (int) $p->amount + (int) $p->points_used : 0,
            'appeal_hours' => $this->rule($r, 'noshow.appeal_hours')];
    }

    /** 타이머: 이의 없이 기한 지남 → 노쇼 확정, 예약금 전액 위약금으로 작가 정산 */
    public function onNoShowFinal(int $id): void
    {
        $this->db()->transaction(function () use ($id) {
            $r = $this->lock($id);
            if (!$r || $r->status !== 'no_show_pending') return;
            // 이의가 들어와 있으면 운영 판정을 기다린다
            if ($this->db()->table('starttoo_rsv_appeals')->where('reservation_id', $id)->where('kind', 'noshow')->where('status', 'pending')->exists()) return;
            $this->states()->transition($id, 'no_show', 'timer.noshow_appeal', ['actor_type' => 'system'], [], fn ($fresh) => $this->settleNoShow($fresh));
        }, 3);
    }

    public function settleNoShow(object $r, ?int $actionId = null): void
    {
        $p = $this->depositPayment((int) $r->id);
        if ($p) app(SettlementLedger::class)->add($r, 'noshow', (int) $p->amount + (int) $p->points_used, (int) $p->points_used, [(int) $p->id], ['why' => '고객 노쇼'], $actionId);
    }

    /** C-NS-01 노쇼 이의 · 「작가가 없어요」 신고 · 잔금 증액 분쟁 */
    public function appeal(int $viewer, int $id, array $input): array
    {
        $r = $this->find($viewer, $id, 'customer');
        $kind = (string) ($input['kind'] ?? '');
        if (!isset(self::APPEAL_KINDS[$kind]) || $kind === 'balance_dispute') $this->fail(422, 'APPEAL_KIND', '이의 종류를 확인해주세요.');
        $details = trim((string) ($input['details'] ?? ''));
        if (mb_strlen($details) < 5) $this->fail(422, 'APPEAL_DETAILS', '상황을 5자 이상 적어주세요.');
        if ($kind === 'noshow' && $r->status !== 'no_show_pending') $this->fail(409, 'ALREADY_HANDLED', '이의를 낼 수 있는 노쇼가 아니에요.');
        if ($kind === 'artist_absent' && ($r->status !== 'confirmed' || now()->lt(Carbon::parse($r->starts_at)))) {
            $this->fail(409, 'ALREADY_HANDLED', '시술 시작 시각 이후에 신고할 수 있어요.');
        }
        // 운영이 다시 확정한 예약은 지난 시각 기준으로 신고하지 않는다(새 일정 뒤에 다시 열린다)
        if ($kind === 'artist_absent' && $this->freeReschedule($r)) $this->fail(409, 'RESCHEDULE_FIRST', '운영이 다시 확정한 예약이에요. 먼저 새 일정을 정해주세요.');
        // 시술 불만은 시술 완료 처리 뒤(잔금 대기 · 완료)에만. 잔금 결제 기한은 멈추지 않는다
        if ($kind === 'service_complaint' && !in_array($r->status, ['performed', 'completed'], true)) {
            $this->fail(409, 'ALREADY_HANDLED', '시술이 끝난 뒤에 신고할 수 있어요.');
        }
        if ($this->db()->table('starttoo_rsv_appeals')->where('reservation_id', $id)->where('kind', $kind)->where('status', 'pending')->exists()) {
            $this->fail(409, 'APPEAL_PENDING', '이미 접수된 건이 있어요. 운영팀이 확인하고 있어요.');
        }
        $images = array_values(array_slice(array_filter((array) ($input['media_ids'] ?? []), 'is_string'), 0, 5));
        $paths = $images ? app(ArtworkUploads::class)->claim($viewer, $images) : [];
        $decideBy = app(BusinessDays::class)->addServiceDays(now(), app(RuleValues::class)->int('ops.report_decide_days'));
        $appealId = $this->db()->table('starttoo_rsv_appeals')->insertGetId([
            'reservation_id' => $id, 'kind' => $kind, 'user_id' => $viewer, 'reason' => mb_substr((string) ($input['reason'] ?? ''), 0, 40) ?: null,
            'details' => mb_substr($details, 0, 2000), 'attachments' => $paths ? json_encode(array_values($paths)) : null,
            'status' => 'pending', 'decide_by' => $decideBy, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($kind === 'service_complaint') app(SettlementLedger::class)->holdForComplaint($r, (int) $appealId);
        $this->db()->transaction(fn () => $this->chat($r, $viewer, match ($kind) {
            'noshow' => '고객이 노쇼 처리에 이의를 냈어요. 운영팀이 확인해요.',
            'service_complaint' => '고객이 시술 불만을 신고했어요. 운영팀이 확인하는 동안 이 예약의 정산은 보류돼요.',
            default => '고객이 「작가가 없어요」를 신고했어요. 운영팀이 확인해요.',
        }, 'appeal', ['appeal_id' => (int) $appealId]));
        return ['appeal_id' => (int) $appealId, 'decide_by' => $decideBy->toIso8601String()];
    }

    // ================================================================ 공통

    private function when(Carbon $t): string
    {
        $t = $t->copy()->timezone('Asia/Seoul');
        return $t->format('n.j') . '(' . ['일', '월', '화', '수', '목', '금', '토'][$t->dayOfWeek] . ') ' . $t->format('H:i');
    }

    /** 상담 채팅방 안내(양쪽에 보이고 상대에게 푸시가 간다) */
    private function chat(object $r, int $actor, string $body, string $event, array $extra = []): void
    {
        $room = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('consultation_id');
        if (!$room) return;
        app(Consultations::class)->systemMessage((int) $room, $actor, $body, ['event' => 'rsv_' . $event, 'reservation_id' => (int) $r->id] + $extra);
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
