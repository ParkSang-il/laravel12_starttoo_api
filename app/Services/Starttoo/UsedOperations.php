<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 중고거래 운영 관리(기획안 「추가 운영 관리 포인트」 우선 높음 · 보통, 2026-12-08 결정).
 * - 이용 정지 · 해제: 정지 동안 판매자 글을 숨기고(ban_hidden), 정지가 끝나면 자동으로 풀고 다시 보이며 알림을 보낸다
 * - 검토 필요: 금지 품목 감지 단어 · 중복 글을 표시만 한다(자동 숨김 아님)
 * - 도배 방지: 하루에 올릴 수 있는 글 수
 * - 오래된 판매 중 글: 90일 넘으면 상태 확인 알림, 14일 뒤에도 그대로면 판매자 숨김
 * - 사기 의심 신호 목록 · 거래 채팅 연락처 가리기
 */
class UsedOperations
{
    public const DAILY_LIMIT = 10;
    public const STALE_DAYS = 90;
    public const STALE_GRACE_DAYS = 14;
    /** 사기 의심: 30일 안 사기 신고 2건 이상 · 승인 30일 안 작가의 50만 원 이상 글 · 선입금 · 계좌 문구 3번 이상 */
    public const FRAUD_REPORTS = 2;
    public const NEW_ARTIST_DAYS = 30;
    public const HIGH_PRICE = 500000;
    public const PAYMENT_HINTS = 3;
    /** 계좌번호(숫자 10~16자리, - 허용) · 휴대폰 번호 */
    private const ACCOUNT_RE = '/(?<!\d)\d{2,6}[- ]?\d{2,6}[- ]?\d{2,8}(?!\d)/u';
    private const PHONE_RE = '/01[016789][- ]?\d{3,4}[- ]?\d{4}/u';
    private const PREPAY_RE = '/(선입금|입금\s*(먼저|부터)|계좌|송금|이체)/u';

    private function db() { return app(ProjectDatabase::class)->database(); }

    // ── 이용 정지 ────────────────────────────────

    /** 정지(days > 0) · 해제(days = 0). 정지하면 판매자 글을 숨기고, 해제하면 다시 보인다. 회원에게 안내 알림. */
    public function ban(int $userId, int $days, string $reason, ?int $adminId): ?Carbon
    {
        $db = $this->db();
        $until = $days > 0 ? now()->addDays($days) : null;
        $itemIds = [];
        $db->transaction(function () use ($db, $userId, $days, $until, $reason, $adminId, &$itemIds) {
            $db->table('starttoo_users')->where('id', $userId)->lockForUpdate()->first();
            $db->table('starttoo_users')->where('id', $userId)->update(['used_banned_until' => $until, 'used_ban_lifted_at' => $until ? null : now()]);
            $itemIds = $db->table('starttoo_used_items')->where('user_id', $userId)->where('ban_hidden', !$until)->pluck('id')->all();
            $db->table('starttoo_used_items')->where('user_id', $userId)->update(['ban_hidden' => (bool) $until]);
            $sanctionId = $db->table('starttoo_user_sanctions')->insertGetId([
                'user_id' => $userId, 'kind' => $until ? 'used_ban' : 'used_lift', 'days' => $until ? $days : null, 'until' => $until,
                'reason' => mb_substr($reason, 0, 1000), 'admin_id' => $adminId, 'created_at' => now(),
            ]);
            app(Notifications::class)->notice($userId, 'sanction', 'sanction', (string) $sanctionId, $until ? 'used_ban' : 'used_lift');
        }, 3);
        // 숨기거나 다시 보인 글의 거래 채팅방(읽기 전용 · 상단 카드)을 바로 맞춘다
        foreach ($itemIds as $id) {
            try { app(UsedChats::class)->itemChanged((int) $id); } catch (\Throwable $e) { report($e); }
        }
        return $until;
    }

    /** 정지가 끝난 회원을 풀고(글 다시 보이기 · 「제한이 풀렸어요」 알림). 스케줄러가 매분 부른다. */
    public function liftExpired(): int
    {
        $ids = $this->db()->table('starttoo_users')->whereNotNull('used_banned_until')->where('used_banned_until', '<=', now())
            ->limit(200)->pluck('id');
        foreach ($ids as $id) {
            try { $this->ban((int) $id, 0, '정지 기간 종료', null); } catch (\Throwable $e) { report($e); }
        }
        return count($ids);
    }

    // ── 글 올릴 때 ───────────────────────────────

    /** 하루에 올릴 수 있는 글 수(도배 방지). 넘으면 429. */
    public function assertDailyLimit(int $userId): void
    {
        $n = $this->db()->table('starttoo_used_items')->where('user_id', $userId)->where('created_at', '>=', now()->startOfDay())->count();
        if ($n >= self::DAILY_LIMIT) {
            throw new HttpResponseException(response()->json(['code' => 'USED_DAILY_LIMIT',
                'message' => '판매 글은 하루에 '.self::DAILY_LIMIT.'개까지 올릴 수 있어요.'], 429));
        }
    }

    /** 검토 필요 표시: 금지 품목 감지 단어 · 같은 판매자의 같은 제목(7일 안). 표시만 하고 숨기지 않는다. */
    public function flag(int $itemId): void
    {
        $db = $this->db();
        $item = $db->table('starttoo_used_items')->where('id', $itemId)->first(['id', 'user_id', 'title', 'content', 'review_flag']);
        if (!$item) return;
        $text = mb_strtolower($item->title.' '.($item->content ?? ''));
        $hits = [];
        foreach ($db->table('starttoo_used_watch_words')->pluck('word') as $word) {
            if ($word !== '' && mb_strpos($text, mb_strtolower($word)) !== false) $hits[] = $word;
        }
        $flag = null;
        $note = null;
        if ($hits) {
            $flag = 'banned_word';
            $note = '감지: '.implode(', ', array_slice($hits, 0, 8));
        } else {
            $dup = $db->table('starttoo_used_items')->where('user_id', $item->user_id)->where('id', '<>', $itemId)
                ->where('title', $item->title)->where('created_at', '>=', now()->subDays(7))->orderByDesc('id')->value('id');
            if ($dup) {
                $flag = 'duplicate';
                $note = '같은 제목 글 #'.$dup;
            }
        }
        // 운영자가 「문제없음」으로 넘긴 글(reviewed)은 내용이 바뀌어 새로 걸릴 때만 다시 표시한다
        if ($flag === null && $item->review_flag === 'reviewed') return;
        $db->table('starttoo_used_items')->where('id', $itemId)->update(['review_flag' => $flag, 'review_note' => $note]);
    }

    // ── 오래된 판매 중 글 ─────────────────────────

    /** 90일 넘게 판매 중이면 상태 확인 알림, 그 뒤 14일 동안 끌어올리기 · 수정 · 상태 변경이 없으면 판매자 숨김. 매일 부른다. */
    public function sweepStale(): array
    {
        $db = $this->db();
        $visible = fn ($q) => $q->where('status', 'selling')->where('owner_hidden', false)->where('moderation_hidden', false)->where('ban_hidden', false);
        $notify = $visible($db->table('starttoo_used_items'))->whereNull('stale_notified_at')
            ->where('bumped_at', '<', now()->subDays(self::STALE_DAYS))->where('updated_at', '<', now()->subDays(self::STALE_DAYS))
            ->limit(500)->get(['id', 'user_id']);
        foreach ($notify as $item) {
            $db->table('starttoo_used_items')->where('id', $item->id)->update(['stale_notified_at' => now()]);
            try { app(Notifications::class)->notice((int) $item->user_id, 'used_stale', 'used', (string) $item->id, 'remind'); }
            catch (\Throwable $e) { report($e); }
        }
        $hide = $visible($db->table('starttoo_used_items'))->whereNotNull('stale_notified_at')
            ->where('stale_notified_at', '<', now()->subDays(self::STALE_GRACE_DAYS))->limit(500)->pluck('id');
        foreach ($hide as $id) {
            $db->table('starttoo_used_items')->where('id', $id)->update(['owner_hidden' => true]);
            try { app(UsedChats::class)->itemChanged((int) $id); } catch (\Throwable $e) { report($e); }
        }
        return ['notified' => count($notify), 'hidden' => count($hide)];
    }

    // ── 사기 의심 신호 ───────────────────────────

    /** 콘솔 「사기 의심」: 판매자별로 걸린 신호를 모은다(최근 순 100명) */
    public function fraudSignals(): array
    {
        $db = $this->db();
        $signals = [];
        $add = function (int $userId, string $text) use (&$signals) {
            $signals[$userId][] = $text;
        };
        // 1) 30일 안 사기 신고 2건 이상(신고한 사람 기준)
        $db->table('starttoo_reports')->whereIn('target_type', ['used', 'used_message'])->where('reason', 'fraud')
            ->where('created_at', '>=', now()->subDays(30))->groupBy('subject_user_id')
            ->havingRaw('count(distinct reporter_id) >= ?', [self::FRAUD_REPORTS])
            ->selectRaw('subject_user_id, count(distinct reporter_id) as n')->get()
            ->each(fn ($r) => $add((int) $r->subject_user_id, "30일 안 사기 신고 {$r->n}명"));
        // 2) 승인 30일 안 작가의 고가 글
        $db->table('starttoo_used_items as i')->join('starttoo_users as u', 'u.id', '=', 'i.user_id')
            ->where('u.artist_approved_at', '>=', now()->subDays(self::NEW_ARTIST_DAYS))->where('i.price', '>=', self::HIGH_PRICE)
            ->where('i.moderation_hidden', false)->select('i.user_id', 'i.id', 'i.price')->get()
            ->each(fn ($r) => $add((int) $r->user_id, '신규 작가 고가 글 #'.$r->id.' · '.number_format((int) $r->price).'원'));
        // 3) 거래 채팅에서 선입금 · 계좌 문구를 여러 번 보낸 회원(최근 30일)
        $db->table('starttoo_used_messages')->whereNotNull('sender_id')->where('kind', 'text')->where('created_at', '>=', now()->subDays(30))
            ->where(fn ($w) => $w->where('body', 'like', '%선입금%')->orWhere('body', 'like', '%계좌%')->orWhere('body', 'like', '%입금%')->orWhere('body', 'like', '%송금%'))
            ->groupBy('sender_id')->havingRaw('count(*) >= ?', [self::PAYMENT_HINTS])
            ->selectRaw('sender_id, count(*) as n')->get()
            ->each(fn ($r) => $add((int) $r->sender_id, "거래 채팅 선입금 · 계좌 문구 {$r->n}번"));
        if (!$signals) return [];
        $users = $db->table('starttoo_users')->whereIn('id', array_keys($signals))->get(['id', 'nickname', 'used_banned_until'])->keyBy('id');
        $out = [];
        foreach ($signals as $uid => $list) {
            $u = $users[$uid] ?? null;
            $out[] = ['user_id' => $uid, 'nickname' => $u->nickname ?? '-', 'signals' => array_values(array_unique($list)),
                'banned' => $u && $u->used_banned_until && Carbon::parse($u->used_banned_until)->isFuture()];
        }
        usort($out, fn ($a, $b) => count($b['signals']) <=> count($a['signals']));
        return array_slice($out, 0, 100);
    }

    /** 거래 채팅 열람용: 계좌번호 · 휴대폰 번호를 가린다(앞 3자리만) */
    public static function maskContacts(string $text): string
    {
        $mask = fn ($m) => mb_substr($m[0], 0, 3).str_repeat('•', max(3, mb_strlen($m[0]) - 3));
        $text = preg_replace_callback(self::PHONE_RE, $mask, $text) ?? $text;
        return preg_replace_callback(self::ACCOUNT_RE, fn ($m) => strlen(preg_replace('/\D/', '', $m[0])) >= 10 ? $mask($m) : $m[0], $text) ?? $text;
    }

    public static function mentionsPrepay(string $text): bool
    {
        return (bool) preg_match(self::PREPAY_RE, $text);
    }
}
