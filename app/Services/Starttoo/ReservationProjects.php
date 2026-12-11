<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * Phase 3: 박스페이 작품 · 회차(기획안 F05, 약관 제7조 · 제22조 제3항 · 제5항)와 타임제 시간 이의(약관 제7조 제2항).
 *
 * 박스페이
 * - 1회차: 예약금 결제 → 1회차 완료 처리 → 작품 금액의 나머지를 잔금으로 결제 → 1회차분 정산.
 * - 2회차부터: 고객이 결제 없이 예약 → 작가 회차 완료 → 고객 알림부터 72시간 안에 이의가 없으면 확정 → 회차분 정산.
 * - 회차분 = 아직 정산하지 않은 작품 금액 ÷ 남은 예상 회차 수(그 회차 포함). 마지막 예상 회차분은 작품 완성 확인 뒤 정산.
 *   예상 회차 수정은 작품당 3회(늘리기는 바로, 줄이기는 고객 동의). 수정을 다 쓴 뒤 추가 회차는 정산액 0원.
 * - 작품 완성: 작가 처리 → 고객 확인(72시간 안에 확인도 이의도 없으면 확인으로 봄) → 남은 금액 모두 정산.
 * - 끝나지 않고 끝남: 작가 사유는 정산하지 않은 금액 전액 환불. 고객 사유(90일 미예약 + 알린 뒤 14일 · 고객 중단)는
 *   min(다음 1회차분, 정산하지 않은 금액 × 30%)을 위약금으로 작가에게, 나머지를 3영업일 안 환불. 청약철회 기간이면 위약금 없음.
 */
class ReservationProjects
{
    private function db() { return app(ProjectDatabase::class)->database(); }
    private function rules(): RuleValues { return app(RuleValues::class); }

    // ================================================================ 회차분 계산

    private function confirmedCount(int $projectId): int
    {
        return $this->db()->table('starttoo_rsv_reservations')->where('project_id', $projectId)->where('session_status', 'confirmed')->count();
    }

    /** 다음에 확정될 회차의 정산액(남은 예상 회차가 1이면 작품 완성 때 정산하므로 0) */
    public function nextSessionAmount(object $p): int
    {
        $remaining = max(0, (int) $p->planned_sessions - $this->confirmedCount((int) $p->id));
        $unsettled = max(0, (int) $p->total - (int) $p->settled);
        return $remaining > 1 ? intdiv($unsettled, $remaining) : 0;
    }

    /** 회차 확정 → 회차분 정산 줄(box_session) */
    private function settleSession(object $r, object $p): int
    {
        $amount = $this->nextSessionAmount($p);
        $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)
            ->update(['session_status' => 'confirmed', 'session_amount' => $amount, 'session_confirm_due' => null, 'updated_at' => now()]);
        if ($amount > 0) {
            // 결제(예약금 · 잔금)는 1회차 예약에 붙어 있다: 2회차 이후 줄도 그 결제와 이어야 결제 수수료가 잡힌다(작가 약관 제11조 제1항)
            app(SettlementLedger::class)->add($r, 'box_session', $amount, 0, $this->projectPaymentIds($p),
                ['project' => (int) $p->id, 'session' => (int) $r->session_no, 'planned' => (int) $p->planned_sessions]);
            $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['settled' => (int) $p->settled + $amount, 'updated_at' => now()]);
        }
        app(Timers::class)->cancel('box_session_confirm', 'reservation', (int) $r->id);
        return $amount;
    }

    /** 회차가 끝났을 때(ReservationActions::afterCompleted 에서): 1회차는 바로 정산, 그 뒤는 72시간 확인 요청 */
    public function afterSessionCompleted(object $r): void
    {
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->lockForUpdate()->first();
        if (!$p) return;
        $paid = (int) $this->db()->table('starttoo_pay_payments as pay')->join('starttoo_rsv_reservations as r', 'r.id', '=', 'pay.reservation_id')
            ->where('r.project_id', $p->id)->where('pay.status', 'paid')->sum($this->db()->raw('pay.amount + pay.points_used'));
        $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['last_session_at' => now(), 'idle_notified_at' => null,
            'paid' => $paid, 'updated_at' => now()]);
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->first();
        if ((int) $r->session_no === 1) {
            $amount = $this->settleSession($r, $p);
            $this->chat($r, (int) $r->artist_id, '1회차가 끝나고 작품 금액 결제가 완료됐어요. 1회차분 ' . number_format($amount) . '원이 정산 대상이 됐어요. 다음 회차는 고객이 결제 없이 예약해요.', 'box_session');
        } else {
            $due = now()->addHours($this->rules()->int('box.session_confirm_hours'));
            $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)
                ->update(['session_status' => 'awaiting_confirm', 'session_amount' => $this->nextSessionAmount($p), 'session_confirm_due' => $due, 'updated_at' => now()]);
            app(Timers::class)->schedule('box_session_confirm', 'reservation', (int) $r->id, $due);
            $this->chat($r, (int) $r->artist_id, "{$r->session_no}회차를 마쳤다고 작가가 알렸어요. " . $this->when($due) . '까지 이의하지 않으면 회차가 확정돼요. 결제할 돈은 없어요.', 'box_session');
        }
        $this->scheduleIdle($p->id);
    }

    /** 고객 확인 · 72시간 경과 · 운영 판정으로 회차 확정 */
    public function confirmSession(int $reservationId, string $by): void
    {
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->lockForUpdate()->first();
        if (!$r || !in_array($r->session_status, ['awaiting_confirm', 'disputed'], true)) return;
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->lockForUpdate()->first();
        $amount = $this->settleSession($r, $p);
        app(ReservationFulfillment::class)->log((int) $r->id, 'box_session_confirmed', $by === 'customer' ? 'customer' : 'system', null, ['amount' => $amount]);
    }

    /** 고객: 회차 확인 · 이의 */
    public function answerSession(int $viewer, int $reservationId, bool $accept, string $details = ''): array
    {
        return $this->db()->transaction(function () use ($viewer, $reservationId, $accept, $details) {
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if (!$r || (int) $r->customer_id !== $viewer || $r->session_status !== 'awaiting_confirm') $this->fail(409, 'ALREADY_HANDLED', '확인할 회차가 없어요.');
            if ($accept) {
                $this->confirmSession((int) $r->id, 'customer');
                return ['session_status' => 'confirmed'];
            }
            if (mb_strlen(trim($details)) < 5) $this->fail(422, 'APPEAL_DETAILS', '이의 내용을 5자 이상 적어주세요.');
            $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->update(['session_status' => 'disputed', 'updated_at' => now()]);
            app(Timers::class)->cancel('box_session_confirm', 'reservation', (int) $r->id);
            $this->appeal($r, 'box_session', $viewer, 'session', $details);
            $this->chat($r, $viewer, "고객이 {$r->session_no}회차 완료에 이의를 냈어요. 운영팀이 확인해요.", 'appeal');
            return ['session_status' => 'disputed'];
        }, 3);
    }

    // ================================================================ 다음 회차 예약(C-BOX-01, 결제 없음)

    public function bookSession(int $viewer, int $projectId, array $input): array
    {
        try {
            $start = Carbon::parse((string) ($input['starts_at'] ?? ''), 'Asia/Seoul')->timezone(config('app.timezone'))->seconds(0);
        } catch (\Throwable) {
            $this->fail(422, 'INVALID_START', '회차 일시를 골라주세요.');
        }
        if ($start->lte(now())) $this->fail(422, 'INVALID_START', '지난 시간은 고를 수 없어요.');
        return $this->db()->transaction(function () use ($viewer, $projectId, $start) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->lockForUpdate()->first();
            if (!$p || (int) $p->customer_id !== $viewer) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
            if ($p->status !== 'active' || $p->finish_requested_at) $this->fail(409, 'PROJECT_CLOSED', '더 예약할 수 없는 작품이에요.');
            $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_no', 1)->first();
            if (!$first || $first->status !== 'completed') $this->fail(409, 'FIRST_SESSION_OPEN', '1회차가 끝나고 작품 금액 결제가 끝나야 다음 회차를 예약할 수 있어요.');
            $open = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)
                ->whereIn('status', ['confirmed', 'no_show_pending', 'performed'])->exists();
            if ($open) $this->fail(409, 'SESSION_OPEN', '이미 예약된 회차가 있어요.');
            $minutes = max(30, (int) ($p->session_minutes ?? 120));
            $reservations = app(Reservations::class);
            $reservations->lockArtist((int) $p->artist_id);
            $reservations->assertSlotFree((int) $p->artist_id, $start, $start->copy()->addMinutes($minutes));
            $no = (int) $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->max('session_no') + 1;
            $rsv = app(ReservationStates::class)->create([
                'quote_id' => $first->quote_id, 'artist_id' => $p->artist_id, 'customer_id' => $p->customer_id, 'project_id' => $p->id,
                'session_no' => $no, 'pay_type' => 'box', 'status' => 'confirmed', 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($minutes),
                'total' => 0, 'deposit' => 0, 'balance' => 0, 'fee_rate' => $first->fee_rate, 'fee_reason' => $first->fee_reason,
                'policy_versions' => $first->policy_versions, 'rules_snapshot' => $first->rules_snapshot, 'receipt_sent_at' => now(),
            ], 'customer.book_session', ['actor_type' => 'customer', 'actor_id' => $viewer]);
            app(Timers::class)->cancel('box_idle', 'project', (int) $p->id);
            $this->chat($first, $viewer, "고객이 {$no}회차를 예약했어요 · " . $this->when($start) . ' (결제 없음)', 'box_session_booked');
            return ['reservation_id' => (int) $rsv->id, 'session_no' => $no];
        }, 3);
    }

    /** 다음 회차로 고를 수 있는 작가 가용 시간 */
    public function sessionSlots(int $viewer, int $projectId): array
    {
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->first();
        if (!$p || (int) $p->customer_id !== $viewer) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
        return ['slots' => app(Reservations::class)->suggestSlots((int) $p->artist_id, now()->addHours(2), 12)];
    }

    // ================================================================ 예상 회차 수정(A-BOX-02)

    public function changePlan(int $viewer, int $projectId, int $sessions): array
    {
        return $this->db()->transaction(function () use ($viewer, $projectId, $sessions) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->lockForUpdate()->first();
            if (!$p || (int) $p->artist_id !== $viewer) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
            if ($p->status !== 'active') $this->fail(409, 'PROJECT_CLOSED', '진행 중인 작품만 고칠 수 있어요.');
            if ($p->pending_sessions !== null) $this->fail(409, 'PLAN_PENDING', '고객 동의를 기다리는 수정이 있어요.');
            $max = $this->rules()->int('box.plan_changes_max');
            if ((int) $p->plan_changes >= $max) $this->fail(409, 'PLAN_CHANGES_USED', "예상 회차 수정은 작품당 {$max}번까지예요.");
            $done = (int) $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->whereIn('session_status', ['confirmed', 'awaiting_confirm', 'disputed'])->count();
            if ($sessions <= $done) $this->fail(422, 'PLAN_TOO_SMALL', "이미 끝난 {$done}회보다 많아야 해요.");
            if ($sessions === (int) $p->planned_sessions) $this->fail(422, 'PLAN_SAME', '지금 예상 회차와 같아요.');
            $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_no', 1)->first();
            if ($sessions > (int) $p->planned_sessions) {
                $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['planned_sessions' => $sessions, 'plan_changes' => (int) $p->plan_changes + 1, 'updated_at' => now()]);
                $fresh = $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->first();
                $this->chat($first, $viewer, "작가가 예상 회차를 {$p->planned_sessions}회 → {$sessions}회로 늘렸어요. 다음 회차분은 " . number_format($this->nextSessionAmount($fresh)) . '원이에요. 결제 금액은 그대로예요.', 'box_plan');
                return ['planned_sessions' => $sessions, 'applied' => true];
            }
            $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['pending_sessions' => $sessions, 'updated_at' => now()]);
            $this->chat($first, $viewer, "작가가 예상 회차를 {$p->planned_sessions}회 → {$sessions}회로 줄이자고 해요. 고객이 동의해야 바뀌어요.", 'box_plan');
            return ['pending_sessions' => $sessions, 'applied' => false];
        }, 3);
    }

    public function answerPlan(int $viewer, int $projectId, bool $accept): array
    {
        return $this->db()->transaction(function () use ($viewer, $projectId, $accept) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->lockForUpdate()->first();
            if (!$p || (int) $p->customer_id !== $viewer || $p->pending_sessions === null) $this->fail(409, 'ALREADY_HANDLED', '답할 수정 요청이 없어요.');
            $update = ['pending_sessions' => null, 'updated_at' => now()];
            if ($accept) $update += ['planned_sessions' => (int) $p->pending_sessions, 'plan_changes' => (int) $p->plan_changes + 1];
            $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update($update);
            $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_no', 1)->first();
            $this->chat($first, $viewer, $accept ? "고객이 예상 회차를 {$p->pending_sessions}회로 줄이는 데 동의했어요." : '고객이 예상 회차 줄이기를 거절했어요. 그대로 진행돼요.', 'box_plan');
            return ['accepted' => $accept];
        }, 3);
    }

    // ================================================================ 작품 완성

    public function finish(int $viewer, int $projectId): array
    {
        return $this->db()->transaction(function () use ($viewer, $projectId) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->lockForUpdate()->first();
            if (!$p || (int) $p->artist_id !== $viewer) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
            if ($p->status !== 'active' || $p->finish_requested_at) $this->fail(409, 'ALREADY_HANDLED', '이미 처리한 작품이에요.');
            $open = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->whereIn('status', ['confirmed', 'no_show_pending', 'performed'])->exists();
            if ($open) $this->fail(409, 'SESSION_OPEN', '예약된 회차를 먼저 완료하거나 취소해주세요.');
            if (!$this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('status', 'completed')->exists()) {
                $this->fail(409, 'NO_SESSION', '끝난 회차가 없어요.');
            }
            $due = now()->addHours($this->rules()->int('box.session_confirm_hours'));
            $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['finish_requested_at' => now(), 'updated_at' => now()]);
            app(Timers::class)->schedule('box_finish_confirm', 'project', (int) $p->id, $due);
            app(Timers::class)->cancel('box_idle', 'project', (int) $p->id);
            $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_no', 1)->first();
            $this->chat($first, $viewer, '작가가 작품을 완성했다고 알렸어요. 확인하면 마지막 회차가 확정되고 리뷰를 쓸 수 있어요. ' . $this->when($due) . '까지 확인도 이의도 없으면 확인한 것으로 봐요.', 'box_finish');
            return ['finish_due' => $due->toIso8601String()];
        }, 3);
    }

    public function answerFinish(int $viewer, int $projectId, bool $accept, string $details = ''): array
    {
        return $this->db()->transaction(function () use ($viewer, $projectId, $accept, $details) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->lockForUpdate()->first();
            if (!$p || (int) $p->customer_id !== $viewer || !$p->finish_requested_at || $p->status !== 'active') $this->fail(409, 'ALREADY_HANDLED', '확인할 작품 완성이 없어요.');
            if ($accept) {
                $this->finalize($p, 'customer');
                return ['status' => 'finished'];
            }
            if (mb_strlen(trim($details)) < 5) $this->fail(422, 'APPEAL_DETAILS', '이의 내용을 5자 이상 적어주세요.');
            app(Timers::class)->cancel('box_finish_confirm', 'project', (int) $p->id);
            $last = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->orderByDesc('session_no')->first();
            $this->appeal($last, 'box_finish', $viewer, 'finish', $details);
            $this->chat($last, $viewer, '고객이 작품 완성에 이의를 냈어요. 운영팀이 확인해요.', 'appeal');
            return ['status' => 'disputed'];
        }, 3);
    }

    /** 작품 완성 확정: 확인 대기 회차를 확정하고 남은 금액을 모두 마지막 회차에 정산 */
    public function finalize(object $p, string $by): void
    {
        foreach ($this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->whereIn('session_status', ['awaiting_confirm'])->pluck('id') as $id) {
            $this->confirmSession((int) $id, $by);
        }
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->lockForUpdate()->first();
        $last = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('status', 'completed')->orderByDesc('session_no')->first();
        $rest = max(0, (int) $p->total - (int) $p->settled);
        if ($rest > 0 && $last) {
            app(SettlementLedger::class)->add($last, 'box_session', $rest, 0, $this->projectPaymentIds($p), ['project' => (int) $p->id, 'final' => true]);
            $this->db()->table('starttoo_rsv_reservations')->where('id', $last->id)->update(['session_amount' => (int) ($last->session_amount ?? 0) + $rest]);
        }
        $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['settled' => (int) $p->total, 'status' => 'finished', 'finished_at' => now(), 'updated_at' => now()]);
        app(Timers::class)->cancel('box_finish_confirm', 'project', (int) $p->id);
        app(Timers::class)->cancel('box_idle', 'project', (int) $p->id);
        if ($last) $this->chat($last, (int) $p->artist_id, '작품 완성이 확정됐어요. 이제 리뷰를 쓸 수 있어요.', 'box_finished');
        // 작품이 끝나면 상담 건 · 방도 「완료」(1회차 예약이 견적과 이어져 있다)
        if ($first = $this->firstSession((int) $p->id)) app(ReservationStates::class)->completeCase($first);
    }

    // ================================================================ 중단 · 해지(약관 제22조 제5항)

    /** 환불 계좌를 받아야 하는 결제 수단(카드 · 간편결제는 결제 취소로 돌아간다) */
    private const ACCOUNT_METHODS = ['virtual_account', 'transfer'];

    /**
     * 작품 중단 미리보기(GET reservations/projects/{id}/stop, 디자인 BoxStop). 보는 사람이 작가면 작가 사유, 고객이면 고객 사유.
     * stop()과 같은 계산: 확인 대기 회차를 먼저 확정한다고 보고(회차분은 작가 몫) 남은 금액에서 위약금 · 환불액을 낸다.
     */
    public function stopPreview(int $viewer, int $projectId): array
    {
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->first();
        if (!$p || ((int) $p->customer_id !== $viewer && (int) $p->artist_id !== $viewer)) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
        $by = (int) $p->artist_id === $viewer ? 'artist' : 'customer';
        if ($p->status !== 'active') $this->fail(409, 'ALREADY_HANDLED', '이미 끝난 작품이에요.');
        $first = $this->firstSession((int) $p->id);
        if (!$first || $first->status !== 'completed') $this->fail(409, 'USE_CANCEL', '1회차가 끝나기 전에는 예약 상세에서 예약을 취소해주세요.');
        return ['by' => $by] + $this->stopQuote($p, $first, $by);
    }

    /**
     * 중단 금액 계산(데이터는 바꾸지 않음). 반환:
     * withdrawal(청약철회 기간인지) · withdrawal_until · total · settled(확인 대기 회차 확정 뒤) · unsettled · penalty · refund
     * · penalty_basis(다음 1회차분 · 남은 금액의 N%) · awaiting_sessions(자동 확정될 회차: 번호 · 금액 · 확인 기한)
     * · cancel_sessions(함께 취소될 예약 회차) · pay_methods · needs_account(환불 계좌를 받아야 하는지)
     */
    private function stopQuote(object $p, object $first, string $by): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $total = (int) $p->total;
        $settled = (int) $p->settled;
        $confirmed = $this->confirmedCount((int) $p->id);
        // 확인 대기 회차는 중단 때 확정된다(settleSession 과 같은 순서 · 같은 식)
        $awaiting = [];
        foreach ($this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_status', 'awaiting_confirm')->orderBy('session_no')->get() as $s) {
            $remaining = max(0, (int) $p->planned_sessions - $confirmed);
            $amount = $remaining > 1 ? intdiv(max(0, $total - $settled), $remaining) : 0;
            $awaiting[] = ['reservation_id' => (int) $s->id, 'session_no' => (int) $s->session_no, 'amount' => $amount, 'confirm_due' => $iso($s->session_confirm_due)];
            $settled += $amount;
            $confirmed++;
        }
        $unsettled = max(0, $total - $settled);
        $withdrawalEnd = CancelPolicy::boxWithdrawalEnd(CancelPolicy::rules(json_decode((string) $first->rules_snapshot, true) ?: []),
            $first->receipt_sent_at ? Carbon::parse($first->receipt_sent_at) : null);
        $withdrawal = $by !== 'idle' && ($withdrawalEnd === null || now()->lt($withdrawalEnd));
        $remaining = max(0, (int) $p->planned_sessions - $confirmed);
        $next = $remaining > 1 ? intdiv($unsettled, $remaining) : 0;
        $pct = $this->snapRule($first, 'box.terminate_pct');
        $penalty = $by !== 'artist' && !$withdrawal ? min($next ?: $unsettled, intdiv($unsettled * $pct, 100)) : 0;
        $refund = $unsettled - $penalty;
        // 환불은 잔금 결제부터, 모자라면 예약금 결제에서(stop 과 같은 순서). 돈을 돌려받는 결제 중 계좌가 필요한 수단이 있으면 계좌를 받는다
        $methods = [];
        $needsAccount = false;
        $left = $refund;
        foreach ($this->db()->table('starttoo_pay_payments')->where('reservation_id', $first->id)->where('status', 'paid')->orderBy('kind')->get(['amount', 'method']) as $pay) {
            $methods[] = $pay->method;
            if ($left > 0 && in_array($pay->method, self::ACCOUNT_METHODS, true)) $needsAccount = true;
            $left -= min(max(0, $left), (int) $pay->amount);
        }
        $cancel = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('status', 'confirmed')->orderBy('session_no')->get()
            ->map(fn ($s) => ['reservation_id' => (int) $s->id, 'session_no' => (int) $s->session_no, 'starts_at' => $iso($s->starts_at)])->all();
        return [
            'withdrawal' => $withdrawal, 'withdrawal_until' => $iso($withdrawalEnd),
            'total' => $total, 'settled' => $settled, 'unsettled' => $unsettled, 'penalty' => $penalty, 'refund' => $refund,
            'penalty_basis' => ['next_session' => $next, 'pct' => $pct, 'pct_amount' => intdiv($unsettled * $pct, 100)],
            'planned_sessions' => (int) $p->planned_sessions, 'confirmed_sessions' => $confirmed,
            'awaiting_sessions' => $awaiting, 'cancel_sessions' => $cancel,
            'pay_methods' => array_values(array_unique($methods)), 'needs_account' => $needsAccount && $refund > 0,
        ];
    }

    /**
     * 작품 중단. by=artist(작가 사유: 전액 환불) · customer(고객 사유: 청약철회 기간이면 위약금 없음, 아니면 min(다음 1회차분, 30%))
     * · idle(90일 + 14일 미예약 → 고객 사유 해지)
     * $input: expected_refund(미리보기에서 본 환불액, 다르면 409 STOP_AMOUNT_CHANGED + 새 금액) · account(가상계좌 · 계좌이체 결제 환불 계좌)
     */
    public function stop(int $projectId, string $by, ?int $viewer = null, string $reason = '', array $input = []): array
    {
        $orders = [];
        $result = $this->db()->transaction(function () use ($projectId, $by, $viewer, $reason, $input, &$orders) {
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->lockForUpdate()->first();
            if (!$p) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
            if ($viewer !== null && (int) ($by === 'artist' ? $p->artist_id : $p->customer_id) !== $viewer) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
            if ($p->status !== 'active') $this->fail(409, 'ALREADY_HANDLED', '이미 끝난 작품이에요.');
            $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_no', 1)->first();
            // 1회차가 끝나기 전에는 일반 예약 취소로 처리한다
            if (!$first || $first->status !== 'completed') $this->fail(409, 'USE_CANCEL', '1회차가 끝나기 전에는 예약 상세에서 예약을 취소해주세요.');
            // 화면을 연 사이 금액이 바뀌었으면(청약철회 기간이 끝남 · 회차 확정 등) 새 금액을 돌려주고 다시 확인받는다
            $quote = $this->stopQuote($p, $first, $by);
            if (array_key_exists('expected_refund', $input) && (int) $input['expected_refund'] !== $quote['refund']) {
                $this->fail(409, 'STOP_AMOUNT_CHANGED', '중단 금액이 바뀌었어요. 다시 확인해주세요.', ['quote' => ['by' => $by] + $quote]);
            }
            // 가상계좌 · 계좌이체로 낸 돈은 계좌로 돌려준다: 사람이 중단할 때는 계좌를 받는다(자동 해지 · 자격 철회는 계좌 없이 만들고 운영이 받는다)
            $account = is_array($input['account'] ?? null) ? $input['account'] : null;
            if ($viewer !== null && $quote['needs_account'] && ($err = Refunds::validateAccount($account))) $this->fail(422, 'REFUND_ACCOUNT', $err);
            // 해 놓은 회차는 먼저 확정(실제로 시술한 회차는 고객 사유와 무관하게 작가 몫)
            foreach ($this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('session_status', 'awaiting_confirm')->pluck('id') as $id) {
                $this->confirmSession((int) $id, 'system');
            }
            // 예약돼 있던 다음 회차는 취소(돈은 움직이지 않음)
            foreach ($this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('status', 'confirmed')->get() as $s) {
                app(ReservationStates::class)->transition((int) $s->id, $by === 'artist' ? 'cancelled_artist' : 'cancelled_customer',
                    $by === 'artist' ? 'artist.cancel' : 'customer.cancel', ['actor_type' => $by === 'idle' ? 'system' : $by, 'actor_id' => $viewer]);
            }
            $p = $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->first();
            $unsettled = max(0, (int) $p->total - (int) $p->settled);
            // 청약철회(서비스 약관 제26조 제1항): 박스페이는 시작된 회차만 철회가 제한된다. 시작하지 않은 회차(= 정산하지 않은 금액)는
            // 확인서를 받은 뒤 7일까지 위약금 없이 철회할 수 있다. 1회차 시술 시각으로 자르지 않는다(CancelPolicy::boxWithdrawalEnd)
            $withdrawalEnd = CancelPolicy::boxWithdrawalEnd(CancelPolicy::rules(json_decode((string) $first->rules_snapshot, true) ?: []),
                $first->receipt_sent_at ? Carbon::parse($first->receipt_sent_at) : null);
            $withdrawal = $by !== 'idle' && ($withdrawalEnd === null || now()->lt($withdrawalEnd));
            $penalty = 0;
            if ($by !== 'artist' && !$withdrawal) {
                // 위약금 비율은 계약 때 저장한 값(rules_snapshot)
                $penalty = min($this->nextSessionAmount($p) ?: $unsettled, intdiv($unsettled * $this->snapRule($first, 'box.terminate_pct'), 100));
            }
            $refund = $unsettled - $penalty;
            $last = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->where('status', 'completed')->orderByDesc('session_no')->first() ?? $first;
            if ($penalty > 0) {
                // 위약금도 결제와 이어 결제 수수료를 차감한다(작가 약관 제11조 제1항)
                app(SettlementLedger::class)->add($last, 'box_terminate', $penalty, 0, $this->projectPaymentIds($p), ['project' => (int) $p->id, 'by' => $by, 'unsettled' => $unsettled]);
            }
            // 환불: 잔금 결제부터, 모자라면 예약금 결제에서
            $left = $refund;
            foreach ($this->db()->table('starttoo_pay_payments')->where('reservation_id', $first->id)->where('status', 'paid')->orderBy('kind')->get() as $pay) { // balance → deposit 순
                if ($left <= 0) break;
                $part = min($left, (int) $pay->amount);
                app(Refunds::class)->create($pay, $part, 0, 'box_' . $by, in_array($pay->method, self::ACCOUNT_METHODS, true) ? $account : null);
                // 작가 사유 중단(작가 취소 · 자격 박탈): 환불 결제 수수료는 작가 차감 줄(금액은 대사 후 확정)
                if ($by === 'artist' && $part > 0) {
                    app(SettlementLedger::class)->add($last, 'deduct', 0, 0, [(int) $pay->id],
                        ['why' => $reason === 'revoked' ? '자격 박탈 환불 결제 수수료' : '작가 중단 결제 수수료', 'reason' => $reason === 'revoked' ? 'artist_revoked' : 'artist_cancel', 'pg_fee' => '대사 후 확정']);
                }
                $left -= $part;
            }
            $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update([
                'status' => 'terminated', 'terminated_at' => now(), 'terminate_reason' => mb_substr($by . ($reason !== '' ? ':' . $reason : ''), 0, 40), 'updated_at' => now(),
            ]);
            app(Timers::class)->cancel('box_idle', 'project', (int) $p->id);
            app(Timers::class)->cancel('box_finish_confirm', 'project', (int) $p->id);
            $this->chat($first, $by === 'artist' ? (int) $p->artist_id : (int) $p->customer_id, match ($by) {
                'artist' => '작가 사정으로 작품이 중단됐어요. 정산하지 않은 ' . number_format($refund) . '원을 전액 돌려드려요.',
                'idle' => '오랫동안 다음 회차 예약이 없어 작품 계약이 끝났어요. 위약금 ' . number_format($penalty) . '원을 뺀 ' . number_format($refund) . '원을 돌려드려요.',
                default => '고객이 작품을 중단했어요. ' . ($penalty > 0 ? '위약금 ' . number_format($penalty) . '원을 뺀 ' : '') . number_format($refund) . '원을 돌려드려요.',
            }, 'box_terminated');
            // 작품이 해지되면 상담 건 · 방도 「완료」
            app(ReservationStates::class)->completeCase($first);
            return ['refund' => $refund, 'penalty' => $penalty, 'withdrawal' => $withdrawal];
        }, 3);
        return $result;
    }

    /** 계약 때 저장한 규칙값(1회차 rules_snapshot), 없으면 지금 값 */
    private function snapRule(?object $first, string $key): int
    {
        $snap = $first ? (json_decode((string) $first->rules_snapshot, true) ?: []) : [];
        return array_key_exists($key, $snap) ? (int) $snap[$key] : $this->rules()->int($key);
    }

    private function firstSession(int $projectId): ?object
    {
        return $this->db()->table('starttoo_rsv_reservations')->where('project_id', $projectId)->where('session_no', 1)->first();
    }

    /** 작품 결제 ID(1회차 예약의 예약금 · 잔금). 정산 줄에 이어 결제 수수료를 잡는다 */
    private function projectPaymentIds(object $p): array
    {
        $first = $this->firstSession((int) $p->id);
        return $first ? app(SettlementLedger::class)->paymentIds((int) $first->id) : [];
    }

    /** 미예약 타이머: 마지막 회차 + 80일(미리 알림) · 90일(알림) · 104일(해지). 일수는 계약 때 값 */
    /** 미예약 알림 · 해지 타이머를 $from(기본 지금 = 마지막 회차 끝) 기준으로 다시 건다. 관리자 기한 변경도 쓴다 */
    public function scheduleIdle(int $projectId, ?Carbon $from = null): void
    {
        $timers = app(Timers::class);
        $timers->cancel('box_idle', 'project', $projectId);
        $first = $this->firstSession($projectId);
        $idle = $this->snapRule($first, 'box.idle_days');
        $grace = $this->snapRule($first, 'box.idle_grace_days');
        $now = $from ?? now();
        foreach ([['pre', $idle - 10], ['notice', $idle], ['terminate', $idle + $grace]] as [$stage, $days]) {
            $timers->schedule('box_idle', 'project', $projectId, $now->copy()->addDays(max(1, $days)), ['stage' => $stage, 'from' => $now->timestamp], $stage . $now->timestamp);
        }
    }

    public function onIdle(int $projectId, string $stage): void
    {
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->first();
        if (!$p || $p->status !== 'active' || $p->finish_requested_at) return;
        $booked = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->whereIn('status', ['confirmed', 'no_show_pending', 'performed'])->exists();
        if ($booked) return;
        $first = $this->firstSession((int) $p->id);
        $grace = $this->snapRule($first, 'box.idle_grace_days');
        if ($stage === 'terminate') {
            // 해지는 「알림을 보낸 뒤 14일」을 확인한 다음에만. 알림이 안 나갔으면(타이머 실패 등) 지금 알리고 해지를 미룬다
            if (!$p->idle_notified_at) {
                $stage = 'notice';
            } elseif (Carbon::parse($p->idle_notified_at)->addDays($grace)->isFuture()) {
                app(Timers::class)->schedule('box_idle', 'project', (int) $p->id, Carbon::parse($p->idle_notified_at)->addDays($grace),
                    ['stage' => 'terminate'], 'terminate-late' . Carbon::parse($p->idle_notified_at)->timestamp);
                return;
            } else {
                $this->stop($projectId, 'idle');
                return;
            }
        }
        if ($stage === 'notice') {
            $this->db()->table('starttoo_rsv_projects')->where('id', $p->id)->update(['idle_notified_at' => now()]);
            app(Timers::class)->schedule('box_idle', 'project', (int) $p->id, now()->addDays($grace), ['stage' => 'terminate'], 'terminate-after-notice' . now()->timestamp);
        }
        $this->db()->transaction(fn () => $this->chat($first, (int) $p->artist_id, $stage === 'pre'
            ? '마지막 회차 뒤 다음 회차 예약이 없어요. 곧 예약하지 않으면 작품 계약이 끝날 수 있어요.'
            : $grace . '일 안에 다음 회차를 예약하지 않으면 작품 계약이 끝나고, 위약금을 뺀 나머지를 돌려드려요.', 'box_idle'));
    }

    // ================================================================ 타임제 시간 이의(약관 제7조 제2항)

    /** 고객 이의: 잔금 기한을 멈추고 운영 판정을 기다린다 */
    public function timeDispute(int $viewer, int $reservationId, string $details): array
    {
        return $this->db()->transaction(function () use ($viewer, $reservationId, $details) {
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->lockForUpdate()->first();
            if (!$r || (int) $r->customer_id !== $viewer || $r->pay_type !== 'hourly' || $r->status !== 'performed') $this->fail(409, 'ALREADY_HANDLED', '이의를 낼 수 있는 잔금이 없어요.');
            if ($r->balance_paused_at) $this->fail(409, 'APPEAL_PENDING', '이미 이의를 냈어요. 운영팀이 확인하고 있어요.');
            if (mb_strlen(trim($details)) < 5) $this->fail(422, 'APPEAL_DETAILS', '이의 내용을 5자 이상 적어주세요.');
            $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->update(['balance_paused_at' => now(), 'updated_at' => now()]);
            app(Timers::class)->cancel('balance_due', 'reservation', (int) $r->id);
            app(Timers::class)->cancel('balance_remind', 'reservation', (int) $r->id);
            $id = $this->appeal($r, 'time_dispute', $viewer, 'time', $details);
            $this->chat($r, $viewer, '고객이 작업 시간에 이의를 냈어요. 운영 판정까지 잔금 결제 기한이 멈춰요.', 'appeal');
            return ['appeal_id' => $id];
        }, 3);
    }

    /** 운영 판정 뒤: (인정 시간을 고쳤으면 잔금 다시 계산) 멈췄던 남은 기한을 다시 흐르게 */
    public function resumeBalance(object $r, ?int $minutes): void
    {
        $update = ['balance_paused_at' => null, 'updated_at' => now()];
        if ($minutes !== null && $r->hourly_rate) {
            $amount = intdiv((int) $r->hourly_rate * $minutes, 60);
            $update += ['actual_minutes' => $minutes, 'over_minutes' => null, 'balance_proposed' => null,
                'balance' => max(0, $amount - (int) $r->deposit), 'total' => max($amount, (int) $r->deposit)];
        }
        $left = $r->balance_due_at && $r->balance_paused_at
            ? max(3600, Carbon::parse($r->balance_paused_at)->diffInSeconds(Carbon::parse($r->balance_due_at), true)) : 3600 * 24;
        $due = now()->addSeconds((int) $left);
        $update['balance_due_at'] = $due;
        $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->update($update);
        app(Timers::class)->schedule('balance_due', 'reservation', (int) $r->id, $due, [], 'resume' . now()->timestamp);
    }

    // ================================================================ 조회(앱)

    /** C-BOX-01 · A-BOX-02: 작품 진행 */
    public function detail(int $viewer, int $projectId): array
    {
        $p = $this->db()->table('starttoo_rsv_projects')->where('id', $projectId)->first();
        if (!$p || ((int) $p->customer_id !== $viewer && (int) $p->artist_id !== $viewer)) $this->fail(404, 'PROJECT_NOT_FOUND', '작품을 찾을 수 없어요.');
        $asArtist = (int) $p->artist_id === $viewer;
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $sessions = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $p->id)->orderBy('session_no')->get()->map(fn ($s) => [
            'reservation_id' => (int) $s->id, 'session_no' => (int) $s->session_no, 'status' => $s->status,
            'status_label' => app(ReservationStates::class)->label($s->status), 'starts_at' => $iso($s->starts_at),
            'session_status' => $s->session_status, 'session_amount' => $s->session_amount !== null ? (int) $s->session_amount : null,
            'confirm_due' => $iso($s->session_confirm_due),
        ])->all();
        $open = collect($sessions)->contains(fn ($s) => in_array($s['status'], ['confirmed', 'no_show_pending', 'performed'], true));
        $first = collect($sessions)->firstWhere('session_no', 1);
        $active = $p->status === 'active';
        $pendingFinish = $active && $p->finish_requested_at !== null;
        $finishDue = $pendingFinish ? $this->db()->table('starttoo_timers')->where('kind', 'box_finish_confirm')->where('subject_type', 'project')
            ->where('subject_id', $p->id)->whereIn('status', ['pending', 'running'])->value('due_at') : null;
        return [
            'id' => (int) $p->id, 'subject' => $p->subject, 'status' => $p->status, 'role' => $asArtist ? 'artist' : 'customer',
            'total' => (int) $p->total, 'paid' => (int) $p->paid, 'settled' => (int) $p->settled,
            'planned_sessions' => (int) $p->planned_sessions, 'pending_sessions' => $p->pending_sessions !== null ? (int) $p->pending_sessions : null,
            'plan_changes' => (int) $p->plan_changes, 'plan_changes_max' => $this->rules()->int('box.plan_changes_max'),
            'session_minutes' => (int) ($p->session_minutes ?? 0), 'next_session_amount' => $this->nextSessionAmount($p),
            'finish_requested_at' => $iso($p->finish_requested_at), 'finish_due' => $iso($finishDue),
            'finished_at' => $iso($p->finished_at), 'terminated_at' => $iso($p->terminated_at),
            'idle_days' => $this->snapRule($firstRow = $this->firstSession((int) $p->id), 'box.idle_days'),
            'idle_grace_days' => $this->snapRule($firstRow, 'box.idle_grace_days'),
            'terminate_pct' => $this->snapRule($firstRow, 'box.terminate_pct'),
            'session_confirm_hours' => $this->snapRule($firstRow, 'box.session_confirm_hours'),
            'idle_notified_at' => $iso($p->idle_notified_at),
            // 시작하지 않은 회차의 청약철회 끝(확인서 + 7일, 약관 제26조 제1항). 확인서 전이면 null
            'withdrawal_until' => $iso($firstRow && $firstRow->receipt_sent_at
                ? CancelPolicy::boxWithdrawalEnd(CancelPolicy::rules(json_decode((string) $firstRow->rules_snapshot, true) ?: []), Carbon::parse($firstRow->receipt_sent_at))
                : null),
            // 해지 뒤 금액(작품 화면 「위약금 · 환불」): 위약금 = box_terminate 정산 줄, 환불 = 1회차 예약(작품 결제)의 환불 합계
            'terminate_penalty' => $p->status === 'terminated' ? (int) $this->db()->table('starttoo_stl_entries as e')
                ->join('starttoo_rsv_reservations as r', 'r.id', '=', 'e.reservation_id')->where('r.project_id', $p->id)->where('e.type', 'box_terminate')->sum('e.gross') : null,
            'terminate_refund' => $p->status === 'terminated' ? (int) $this->db()->table('starttoo_pay_refunds')
                ->where('reservation_id', $firstRow->id ?? 0)->sum('amount') : null,
            'terminate_refund_done' => $p->status === 'terminated' && !$this->db()->table('starttoo_pay_refunds')
                ->where('reservation_id', $firstRow->id ?? 0)->where('status', '!=', 'done')->exists(),
            'customer_name' => $asArtist ? $this->db()->table('starttoo_users')->where('id', $p->customer_id)->value('nickname') : null,
            'artist' => app(Reservations::class)->seller((int) $p->artist_id, true),
            'sessions' => $sessions,
            'can' => $asArtist ? [
                'change_plan' => $active && !$pendingFinish && $p->pending_sessions === null && (int) $p->plan_changes < $this->rules()->int('box.plan_changes_max'),
                'finish' => $active && !$pendingFinish && !$open && $first && $first['status'] === 'completed',
                'stop' => $active && $first && $first['status'] === 'completed',
            ] : [
                'book' => $active && !$pendingFinish && !$open && $first && $first['status'] === 'completed',
                'answer_plan' => $active && $p->pending_sessions !== null,
                'answer_finish' => $pendingFinish,
                'stop' => $active && $first && $first['status'] === 'completed',
            ],
        ];
    }

    // ================================================================ 공통

    private function appeal(object $r, string $kind, int $userId, string $reason, string $details): int
    {
        return (int) $this->db()->table('starttoo_rsv_appeals')->insertGetId([
            'reservation_id' => $r->id, 'kind' => $kind, 'user_id' => $userId, 'reason' => $reason, 'details' => mb_substr(trim($details), 0, 2000),
            'status' => 'pending', 'decide_by' => app(BusinessDays::class)->addServiceDays(now(), $this->rules()->int('ops.report_decide_days')),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function when(Carbon $t): string
    {
        $t = $t->copy()->timezone('Asia/Seoul');
        return $t->format('n.j') . '(' . ['일', '월', '화', '수', '목', '금', '토'][$t->dayOfWeek] . ') ' . $t->format('H:i');
    }

    private function chat(?object $r, int $actor, string $body, string $event): void
    {
        if (!$r) return;
        $room = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('consultation_id');
        if (!$room) return;
        app(Consultations::class)->systemMessage((int) $room, $actor, $body, ['event' => 'rsv_' . $event, 'reservation_id' => (int) $r->id]);
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
