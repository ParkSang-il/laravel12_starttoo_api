<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * 탈퇴 · 활동 종료(기획안 F10, 디자인 Withdraw · ArtistLeave).
 * - 고객 탈퇴(C-OUT-01): 확정 뒤 완료 · 취소되지 않은 예약(진행 중 박스페이 포함)이 있으면 막는다. 남은 적립금은 소멸.
 * - 작가 활동 종료(A-OUT-01): 신청하면 artist_status = leaving → 새 견적 · 노출이 바로 멈춘다(노출 조회는 approved 만 본다).
 *   남은 예약 · 미지급 정산 · 보류가 모두 끝나면 자동 탈퇴하고 알린다. 그 전에는 철회할 수 있다.
 */
class AccountClosure
{
    private const OPEN_RSV = ['awaiting_deposit', 'confirmed', 'no_show_pending', 'performed'];
    private const OPEN_STL = ['waiting', 'held', 'batched', 'requested', 'carried'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** 고객으로서 남은 예약 · 박스페이 작품 */
    public function customerBlockers(int $userId): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $rsv = $this->db()->table('starttoo_rsv_reservations as r')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'r.artist_id')
            ->leftJoin('starttoo_quotes as q', 'q.id', '=', 'r.quote_id')
            ->where('r.customer_id', $userId)->whereIn('r.status', self::OPEN_RSV)->orderBy('r.starts_at')
            ->get(['r.id', 'r.status', 'r.starts_at', 'r.project_id', 's.studio_name', 's.activity_name', 'q.subject'])
            ->map(fn ($r) => ['kind' => 'reservation', 'id' => (int) $r->id, 'starts_at' => $iso($r->starts_at),
                'studio' => $r->studio_name ?: $r->activity_name, 'subject' => $r->subject,
                'status' => $r->status, 'status_label' => app(ReservationStates::class)->label($r->status)])->all();
        $projects = $this->db()->table('starttoo_rsv_projects as p')->leftJoin('starttoo_shops as s', 's.user_id', '=', 'p.artist_id')
            ->where('p.customer_id', $userId)->where('p.status', 'active')
            // 진행 회차는 한 번에(작품마다 따로 세지 않는다)
            ->selectSub(fn ($q) => $q->from('starttoo_rsv_reservations as pr')->selectRaw('count(*)')->whereColumn('pr.project_id', 'p.id')->where('pr.session_status', 'confirmed'), 'done')
            ->addSelect(['p.id', 'p.subject', 'p.planned_sessions', 's.studio_name', 's.activity_name'])->get()
            ->map(fn ($p) => ['kind' => 'project', 'id' => (int) $p->id, 'subject' => $p->subject, 'studio' => $p->studio_name ?: $p->activity_name,
                'progress' => (int) $p->done.'/'.(int) $p->planned_sessions])->all();
        return array_merge($rsv, $this->upcomingBookings('customer_id', $userId), $projects);
    }

    /**
     * 직접 거래 예약(결제를 끈 동안, D1): 시술 시각 전인 확정 예약이 있으면 고객 · 작가 모두 탈퇴를 막는다.
     * 시술 시각이 지난 미완료 예약(완료 대기)은 막지 않는다.
     */
    private function upcomingBookings(string $column, int $userId): array
    {
        $other = $column === 'customer_id' ? 'artist_id' : 'customer_id';
        return $this->db()->table('starttoo_bookings as b')->leftJoin('starttoo_users as u', 'u.id', '=', 'b.'.$other)
            ->leftJoin('starttoo_shops as s', 's.user_id', '=', 'b.artist_id')
            ->where('b.'.$column, $userId)->whereIn('b.status', Bookings::HOLDING)->where('b.starts_at', '>', now())->orderBy('b.starts_at')
            ->get(['b.id', 'b.starts_at', 'b.subject', 'u.nickname', 's.studio_name', 's.activity_name'])
            ->map(fn ($b) => ['kind' => 'booking', 'id' => (int) $b->id, 'starts_at' => Carbon::parse($b->starts_at)->toIso8601String(),
                'studio' => $b->studio_name ?: $b->activity_name, 'customer' => $b->nickname, 'subject' => $b->subject,
                'status' => 'confirmed', 'status_label' => '예약 확정'])->all();
    }

    /** 작가로서 남은 예약 · 미지급 정산 · 보류 */
    public function artistBlockers(int $artist): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $rsv = $this->db()->table('starttoo_rsv_reservations as r')->leftJoin('starttoo_users as u', 'u.id', '=', 'r.customer_id')
            ->where('r.artist_id', $artist)->whereIn('r.status', self::OPEN_RSV)->orderBy('r.starts_at')->get(['r.id', 'r.status', 'r.starts_at', 'u.nickname']);
        $projects = $this->db()->table('starttoo_rsv_projects')->where('artist_id', $artist)->where('status', 'active')->count();
        $stl = $this->db()->table('starttoo_stl_entries')->where('artist_id', $artist)->whereIn('status', array_diff(self::OPEN_STL, ['held']));
        $held = $this->db()->table('starttoo_stl_entries')->where('artist_id', $artist)->where('status', 'held');
        $next = $this->db()->table('starttoo_stl_payouts as p')->join('starttoo_stl_batches as b', 'b.id', '=', 'p.batch_id')
            ->where('p.artist_id', $artist)->whereIn('p.status', ['draft', 'requested'])->orderBy('b.run_on')->value('b.run_on');
        $bookings = $this->upcomingBookings('artist_id', $artist);
        return [
            'reservations' => ['count' => $rsv->count() + $projects + count($bookings),
                'items' => [...$rsv->map(fn ($r) => ['id' => (int) $r->id, 'kind' => 'reservation', 'starts_at' => $iso($r->starts_at), 'customer' => $r->nickname,
                        'status_label' => app(ReservationStates::class)->label($r->status)])->all(),
                    ...array_map(fn ($b) => ['id' => $b['id'], 'kind' => 'booking', 'starts_at' => $b['starts_at'], 'customer' => $b['customer'],
                        'subject' => $b['subject'], 'status_label' => '예약 확정'], $bookings)],
                'projects' => $projects],
            'unpaid' => ['count' => (clone $stl)->count(), 'amount' => (int) (clone $stl)->sum('net'), 'next_date' => $next],
            'held' => ['count' => (clone $held)->count(), 'amount' => (int) (clone $held)->sum('net'),
                'reason' => (clone $held)->orderBy('id')->value('hold_reason')],
        ];
    }

    private function artistClear(array $b): bool
    {
        return $b['reservations']['count'] === 0 && $b['unpaid']['count'] === 0 && $b['held']['count'] === 0;
    }

    // ── 고객 탈퇴(C-OUT-01) ─────────────────────────────

    public function withdrawPreview(int $userId): array
    {
        $blockers = $this->customerBlockers($userId);
        $user = $this->db()->table('starttoo_users')->where('id', $userId)->first(['artist_status']);
        $artist = in_array($user->artist_status ?? null, ['approved', 'leaving', 'revoked'], true) ? $this->artistBlockers($userId) : null;
        return [
            'allowed' => !$blockers && (!$artist || $this->artistClear($artist)),
            'blockers' => $blockers, 'artist' => $artist,
            'points' => app(Points::class)->available($userId),
        ];
    }

    /** Withdrawals::withdraw 가 트랜잭션 안에서 부른다 */
    public function assertCanWithdraw(int $userId): void
    {
        $p = $this->withdrawPreview($userId);
        if (!$p['allowed']) $this->fail(409, 'WITHDRAW_BLOCKED', '끝나지 않은 예약이나 정산이 있어 지금은 탈퇴할 수 없어요.', ['preview' => $p]);
    }

    // ── 작가 활동 종료(A-OUT-01) ─────────────────────────────

    public function leaveView(int $artist): array
    {
        $u = $this->db()->table('starttoo_users')->where('id', $artist)->first(['artist_status', 'artist_leave_requested_at']);
        return [
            'requested' => ($u->artist_status ?? null) === 'leaving',
            'requested_at' => $u?->artist_leave_requested_at ? Carbon::parse($u->artist_leave_requested_at)->toIso8601String() : null,
            'blockers' => $this->artistBlockers($artist),
        ];
    }

    public function requestLeave(int $artist): array
    {
        $this->db()->transaction(function () use ($artist) {
            $u = $this->db()->table('starttoo_users')->where('id', $artist)->lockForUpdate()->first(['artist_status']);
            if (($u->artist_status ?? null) === 'leaving') return;
            if (($u->artist_status ?? null) !== 'approved') $this->fail(409, 'NOT_ARTIST', '활동 중인 작가만 신청할 수 있어요.');
            $this->db()->table('starttoo_users')->where('id', $artist)->update(['artist_status' => 'leaving', 'artist_leave_requested_at' => now(), 'updated_at' => now()]);
            // 답을 기다리는 결제 예약 견적은 취소(시간대를 놓아 준다)
            $this->db()->table('starttoo_quotes')->where('artist_id', $artist)->whereNotNull('pay_type')->whereNull('reservation_id')
                ->whereNull('cancelled_at')->whereNull('superseded_at')->where('valid_until', '>', now())->update(['cancelled_at' => now()]);
        });
        $this->finalizeOne($artist);
        return $this->leaveView($artist);
    }

    public function cancelLeave(int $artist): array
    {
        $this->db()->transaction(function () use ($artist) {
            $u = $this->db()->table('starttoo_users')->where('id', $artist)->lockForUpdate()->first(['artist_status', 'status']);
            if (($u->artist_status ?? null) !== 'leaving' || $u->status !== 'active') $this->fail(409, 'NOT_LEAVING', '철회할 신청이 없어요.');
            $this->db()->table('starttoo_users')->where('id', $artist)->update(['artist_status' => 'approved', 'artist_leave_requested_at' => null, 'updated_at' => now()]);
        });
        return $this->leaveView($artist);
    }

    /** 남은 일이 끝난 활동 종료 작가를 탈퇴 처리(스케줄러) */
    public function finalizeLeaves(): int
    {
        $n = 0;
        foreach ($this->db()->table('starttoo_users')->where('artist_status', 'leaving')->where('status', 'active')->pluck('id') as $id) {
            if ($this->finalizeOne((int) $id)) $n++;
        }
        return $n;
    }

    private function finalizeOne(int $artist): bool
    {
        if (!$this->artistClear($this->artistBlockers($artist)) || $this->customerBlockers($artist)) return false;
        app(ReservationNotifier::class)->send($artist, 'artist_leave_done', ['push'], ['body' => '남은 예약 · 정산이 모두 끝나 활동 종료와 탈퇴가 완료됐어요.'], null);
        app(Withdrawals::class)->close($artist, 'other', '작가 활동 종료 신청');
        return true;
    }

    private function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message] + $extra, $status));
    }
}
