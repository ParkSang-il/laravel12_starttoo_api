<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 기기 테스트용 더미 데이터(starttoo:seed-test, 2026-12-16 사용자 결정: 운영 서버에 넣고 테스트 뒤 삭제).
 * - 고객 A · 승인 작가 B 는 사용자의 실제 테스트 계정. 상대역은 로그인 없는 더미 회원(닉네임 「테스트_」)을 만든다.
 * - 푸시 · 알림 · 외부 API 없이 DB 에 상태를 바로 만든다. 만든 행은 전부 starttoo_test_seeds 에 적는다.
 * - 공개 노출: 더미 작가는 프로필 미완료(발견 · 작가 검색에서 빠짐) · 작품 없음(피드 · 홈에 없음),
 *   더미 고객 요청과 A 이름으로 만든 테스트 요청은 이 실행의 작가 B 에게만 보이고, 더미 작가는 지역 작가 수 · 새 요청 알림에서 빠진다
 *   (OpenRequests::hideTestSeeds).
 * - purge: 추적 표의 행 + 그 행에서 테스트 중 생긴 행(메시지 · 확인 건 · 리뷰 · 사진 · 알림 · 푸시 작업 · 신고 · 팔로우 · 차단 ·
 *   실행 뒤 A · B 에 생긴 제한 · 작가 취소 제재)만 지운다. 지운 노출 제한이 건 회원 숨김은 남은 적용 제한이 없으면 푼다.
 *   A · B 계정과 실행 전부터 있던 A · B 데이터는 건드리지 않는다.
 */
class TestSeeds
{
    private int $run = 0;
    /** @var list<array{0:string,1:string,2:string}> 요약표 [항목, 번호, 용도] */
    private array $made = [];
    private int $n = 0;
    private string $region = '';
    /** @var array<string,int> "고객-작가" → 상담방 */
    private array $rooms = [];
    /** @var array<int,int> 상담방 → 마지막 견적 버전 */
    private array $versions = [];
    /** @var array<int,array{0:int,1:int}> 예약 → [고객, 작가] */
    private array $pairs = [];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /**
     * 추적 표가 있는가(OpenRequests 가 더미를 가릴 때). 000097 전에 코드가 올라가거나 롤백해도 500 이 나지 않게.
     * 캐시 1분 + 프로세스 안 1분 기억(요청마다 information_schema 를 보지 않게).
     */
    public static function enabled(): bool
    {
        static $memo = [false, 0];
        if (time() - $memo[1] > 60) {
            $memo = [(bool) Cache::remember('starttoo:test-seeds-table', 60, fn () => Schema::connection(app(ProjectDatabase::class)->connectionName())
                ->hasTable('starttoo_test_seeds') ? 1 : 0), time()];
        }
        return $memo[0];
    }

    public function liveRuns(): Collection
    {
        return $this->db()->table('starttoo_test_seed_runs')->whereNull('purged_at')->orderBy('id')->get();
    }

    /** 시작 전 확인. 문제가 있으면 문구, 없으면 null */
    public function check(int $a, int $b): ?string
    {
        if ($a === $b) return '고객 A 와 작가 B 는 다른 계정이어야 해요.';
        $users = $this->db()->table('starttoo_users')->whereIn('id', [$a, $b])->get(['id', 'status', 'artist_status'])->keyBy('id');
        if (($users[$a]->status ?? null) !== 'active') return "고객 A(U-{$a})가 없거나 활동 중이 아니에요.";
        if (($users[$b]->status ?? null) !== 'active' || $users[$b]->artist_status !== 'approved') return "작가 B(U-{$b})가 없거나 승인된 작가가 아니에요.";
        if (!$this->db()->table('starttoo_shops')->where('user_id', $b)->exists()) return "작가 B(U-{$b})에게 상점이 없어요.";
        if ($this->db()->table('starttoo_test_seeds')->where('table_name', 'starttoo_users')->whereIn('row_id', [$a, $b])->exists()) {
            return 'A · B 는 더미가 아닌 실제 테스트 계정이어야 해요.';
        }
        return null;
    }

    /** @return list<array{0:string,1:string,2:string}> 요약표 */
    public function seed(int $a, int $b): array
    {
        // 표가 없다고 기억된 캐시를 비운다(마이그레이션 직후 실행해도 더미가 바로 가려지게)
        Cache::forget('starttoo:test-seeds-table');
        return $this->db()->transaction(function () use ($a, $b) {
            $now = now()->startOfMinute();
            $this->run = (int) $this->db()->table('starttoo_test_seed_runs')->insertGetId(['customer_id' => $a, 'artist_id' => $b, 'created_at' => now(), 'updated_at' => now()]);
            $this->made = [];
            $this->region = (string) $this->db()->table('starttoo_shops')->where('user_id', $b)->value('region');
            $rules = app(RuleValues::class);
            $claimDays = $rules->int('direct.done_claim_days');
            $appealDays = $rules->int('direct.noshow_appeal_days');
            $admin = $this->db()->table('starttoo_admins')->whereNull('disabled_at')->orderBy('id')->value('id');

            $c = array_map(fn () => $this->user(false), range(1, 6));
            [$d1, $d2, $d3, $d4, $d5] = array_map(fn () => $this->user(true), range(1, 5));
            $this->note('더미 고객', $this->us($c), '상대역(로그인 없음)');
            $this->note('더미 작가', $this->us([$d1, $d2, $d3, $d4, $d5]), "①노쇼 상대 ②~④오픈견적 견적 ⑤노출 제한 겹침");

            // 1. 예약 제한 후보(A): 인정 노쇼 ①(더미 작가) + 3번의 「노쇼 인정」(B) = 2회 → 30일 후보. 인정 직전 1건 → sweep 뒤 3회 → 90일
            $x = $this->booking($a, $d1, $now->copy()->subDays(40), 'no_show', '테스트 · 노쇼 인정 ①');
            $this->bcase($x, 'noshow', 'accepted', $d1, ['due_at' => $now->copy()->subDays(33), 'decided_at' => $now->copy()->subDays(30),
                'decision_memo' => '소명 기한 안에 소명하지 않아 인정']);
            $this->note('1 예약 제한 후보', "B-{$x}", '노쇼 인정 ①(더미 작가). 3번 「노쇼 인정」과 합쳐 2회 → 「예약 제한 후보」 30일');
            $x = $this->booking($a, $d1, $now->copy()->subDays(4), 'confirmed', '테스트 · 노쇼 인정 직전');
            $this->bcase($x, 'noshow', 'appeal', $d1, ['due_at' => $now->copy()->subMinute()]);
            $this->note('1 예약 제한 후보', "B-{$x}", '노쇼 소명 기한 1분 지남 → starttoo:bookings-sweep 뒤 인정 3회 → 90일 후보');

            // 2. 작가 취소 누적(B): 최근 90일 확정 후 작가 취소 5건(+3번 1건 = 6건)
            $ids = [];
            foreach (range(0, 4) as $i) {
                $ids[] = $this->booking($c[$i], $b, $now->copy()->addDays(10 + $i)->setTime(12, 0), 'cancelled', '테스트 · 작가 취소 누적', [
                    'cancelled_by' => 'artist', 'cancel_reason' => 'artist', 'cancel_note' => '테스트: 개인 사정으로 취소해요',
                    'created_at' => $now->copy()->subDays(7 * $i + 6), 'confirmed_at' => $now->copy()->subDays(7 * $i + 5), 'cancelled_at' => $now->copy()->subDays(7 * $i + 2)]);
            }
            $this->note('2 작가 취소 누적', $this->bs($ids), '작가 B 확정 후 취소 5건(+3번 1건) → 「작가 취소 누적」 노출 제한 대상');

            // 3. 직접 거래 상태별 예약(A–B)
            $ab = fn (Carbon $at, string $status, string $what, array $extra = []) => $this->booking($a, $b, $at, $status, "테스트 · {$what}", $extra);
            $x = $ab($now->copy()->addDays(5)->setTime(14, 0), 'pending', '확정 대기');
            $this->note('3 상태별 예약', "B-{$x}", '확정 대기(작가 확정 · 거절)');
            $x = $ab($now->copy()->addDays(7)->setTime(15, 0), 'confirmed', '시술 전 확정');
            $this->note('3 상태별 예약', "B-{$x}", '시술 전 확정(탈퇴 차단)');
            // 제목은 저장되는 글이라 상대 시각(「3시간 지남」)을 쓰지 않는다: 시드 시각 기준이라 나중에 보면 틀린 말이 된다
            $x = $ab($now->copy()->subHours(3), 'confirmed', '시술 시각 지남 · 시술 완료용');
            $this->note('3 상태별 예약', "B-{$x}", '시술 3시간 지난 확정(고객 「시술 받았어요」 · 작가 「시술 완료」)');
            $x = $ab($now->copy()->subMinutes(40), 'confirmed', '시술 직후 · 노쇼 신고용');
            $this->note('3 상태별 예약', "B-{$x}", '시술 40분 지난 확정(작가 노쇼 신고 · 증빙 사진)');
            // 고객 변경 · 취소는 예약 확정 뒤 시술 24시간(규칙 direct.customer_change_cutoff_hours) 전부터 막힌다 → 20시간 뒤 예약
            $x = $ab($now->copy()->addHours(20), 'confirmed', '24시간 안 · 변경 · 취소 비활성용');
            $this->note('3 상태별 예약', "B-{$x}", '시술 20시간 뒤 예약 확정(고객 「변경 · 취소」 꺼짐 · 채팅 안내, 시드 뒤 20시간 동안 확인 가능)');
            $x = $ab($now->copy()->subDay(), 'confirmed', '시술 받았어요 대기');
            // 기한 = 요청 시각 + 규칙 일수(앱이 「요청 시각 · 기한」을 같이 보여 줘서 둘이 맞아야 한다)
            $at = $now->copy()->subHours(2);
            $this->bcase($x, 'done_claim', 'waiting', $a, ['note' => '테스트: 시술 잘 받았어요', 'created_at' => $at, 'due_at' => $at->copy()->addDays($claimDays)]);
            $this->note('3 상태별 예약', "B-{$x}", '「시술 받았어요」 작가 확인 대기(작가: 시술 완료 · 분쟁 접수)');
            $x = $ab($now->copy()->subDays(2), 'confirmed', '분쟁 접수');
            $this->bcase($x, 'done_claim', 'escalated', $a, ['note' => '테스트: 시술 잘 받았어요', 'due_at' => $now->copy()->addDays($claimDays - 1),
                'reply_note' => '테스트: 시술하지 않았어요', 'replied_at' => $now->copy()->subDay(), 'evidence' => '[]']);
            $this->note('3 상태별 예약', "B-{$x}", '분쟁 접수(콘솔 예약 확인 건 · 시술 완료 확인 「판정 대기」)');
            $x = $ab($now->copy()->subDay(), 'confirmed', '노쇼 소명 대기');
            // 신고 시각(created_at) + 소명 일수 = 소명 기한(실제 신고와 같은 계산)
            $at = $now->copy()->subHours(2);
            $this->bcase($x, 'noshow', 'appeal', $b, ['note' => '테스트: 연락 없이 오지 않았어요', 'evidence' => '[]', 'created_at' => $at,
                'due_at' => $at->copy()->addDays($appealDays)]);
            $this->note('3 상태별 예약', "B-{$x}", '노쇼 신고 받음 · 고객 소명 대기(소명하기)');
            $x = $ab($now->copy()->subDays(20), 'no_show', '노쇼 인정');
            $this->bcase($x, 'noshow', 'accepted', $b, ['note' => '테스트: 연락 없이 오지 않았어요', 'evidence' => '[]',
                'due_at' => $now->copy()->subDays(17), 'decided_at' => $now->copy()->subDays(5), 'decision_memo' => '소명 기한 안에 소명하지 않아 인정']);
            $this->note('3 상태별 예약', "B-{$x}", '노쇼 인정(1번과 합쳐 A 노쇼 2회)');
            $x = $ab($now->copy()->addDays(3)->setTime(16, 0), 'cancelled', '작가 확정 후 취소', ['cancelled_by' => 'artist', 'cancel_reason' => 'artist',
                // 요청(시술 5일 전 = 이틀 전) → 확정(하루 반 전) → 취소(하루 전) 순서가 맞아야 상세 진행 단계가 바르게 보인다
                'cancel_note' => '테스트: 작가 사정으로 취소해요', 'confirmed_at' => $now->copy()->subHours(36), 'cancelled_at' => $now->copy()->subDay()]);
            $this->note('3 상태별 예약', "B-{$x}", '작가 확정 후 취소(사유 표시 · 작가 취소 누적 6건째)');
            $x = $ab($now->copy()->subDays(3)->setTime(13, 0), 'completed', '완료');
            $this->note('3 상태별 예약', "B-{$x}", '완료 · 리뷰 쓰기 가능');

            // 4 · 7. 작가 B 목록 스크롤 · 캘린더: 더미 고객과 25건을 이번 달 · 다음 달에 나눠서
            $from = $now->copy()->startOfMonth();
            $span = (int) $from->diffInDays($now->copy()->addMonthNoOverflow()->endOfMonth());
            $ids = [];
            foreach (range(0, 24) as $i) {
                $at = $from->copy()->addDays(intdiv($i * $span, 25))->setTime([11, 13, 15, 17, 19][$i % 5], 0);
                $past = $at->lt($now);
                $status = $past ? ($i % 3 === 0 ? 'cancelled' : 'completed') : ['confirmed', 'confirmed', 'pending'][$i % 3];
                $ids[] = $this->booking($c[$i % 6], $b, $at, $status, '테스트 · 목록 '.($i + 1),
                    $status === 'cancelled' ? ['cancelled_by' => 'customer', 'cancel_reason' => 'schedule', 'cancelled_at' => $at->copy()->subDay()] : []);
            }
            $this->note('4 · 7 목록 · 캘린더', $this->bs([reset($ids), end($ids)], ' ~ '), '작가 B 예약 25건(이번 달 · 다음 달, 확정 · 대기 · 완료 · 고객 취소)');

            // 5. 오픈견적
            $req = $this->request($a, $this->region, 'blackwork', ['memo' => '테스트: 팔뚝에 블랙워크 작업 원해요']);
            $q1 = $this->openQuote($req, $a, $d2, 250000);
            $q2 = $this->openQuote($req, $a, $d3, 320000, ['valid_days' => 3, 'valid_until' => $now->copy()->subDay()->endOfDay(), 'sent_at' => $now->copy()->subDays(4)]);
            $q3 = $this->openQuote($req, $a, $d4, 400000, ['version' => 2, 'sent_at' => $now->copy()->subDays(2), 'updated_at' => $now->copy()->subHour()]);
            // 도착순(Q2 → Q3 → Q1)과 낮은 금액순(Q1 → Q2 → Q3)이 달라야 정렬을 확인할 수 있다
            $this->note('5 오픈견적(A)', "OQ-{$req}", "A 의 열린 요청 · 견적 3건: Q-{$q1} 25만 원 · Q-{$q2} 32만 원(유효기간 지남) · Q-{$q3} 40만 원(v2)");
            $x = $this->request($a, $this->region, 'fine_line', ['status' => 'closed', 'close_reason' => 'self', 'closed_at' => $now->copy()->subDay(),
                'closes_at' => $now->copy()->subDay(), 'created_at' => $now->copy()->subDays(6)]);
            $this->note('5 오픈견적(A)', "OQ-{$x}", 'A 의 마감된 요청');
            $x = $this->request($c[0], $this->region, null);
            $this->note('5 오픈견적(B 피드)', "OQ-{$x}", '「잘 모르겠어요」 스타일(모든 스타일 필터에 보임)');
            $ids = array_map(fn ($i) => $this->request($c[$i], 'busan', 'irezumi'), [1, 2, 3]);
            $this->note('5 오픈견적(B 피드)', $this->oqs($ids), '부산 요청 3건(지역 필터 바꿔 보기)');
            $x = $this->request($c[4], $this->region, 'lettering', ['created_at' => $now->copy()->subDays(2)]);
            $this->report($d2, $x, $c[4], 'privacy', $now->copy()->subHours(25));
            $this->note('5 오픈견적(B 피드)', "OQ-{$x}", '긴급 신고(개인정보) 25시간 전 → starttoo:open-requests-sweep 뒤 자동 숨김');
            $ids = [];
            foreach (range(0, 24) as $i) {
                $ids[] = $this->request($c[$i % 6], $this->region, ['blackwork', 'fine_line', 'lettering', 'irezumi'][$i % 4],
                    ['kind' => $i % 5 === 4 ? 'cover' : 'new', 'created_at' => $now->copy()->subHours($i * 3 + 1)]);
            }
            $this->report($d3, $ids[0], $c[0], 'spam', $now->copy()->subHours(2));
            $this->note('5 오픈견적(B 피드)', "OQ-{$ids[0]}", '일반 신고(스팸) 달린 요청');
            $this->note('4 오픈견적 스크롤', $this->oqs([reset($ids), end($ids)], ' ~ '), '작가 B 지역 더미 요청 25건(새 타투 · 커버업 섞음)');

            // 6. 노출 제한 겹침: 더미 작가 ⑤ 작가 취소 5건 + 노출 제한 예정 2건(소명 기한 지남 → 확정 가능)
            $ids = [];
            foreach (range(0, 4) as $i) {
                $ids[] = $this->booking($c[$i], $d5, $now->copy()->addDays(20 + $i)->setTime(12, 0), 'cancelled', '테스트 · 겹침 작가 취소', [
                    'cancelled_by' => 'artist', 'cancel_reason' => 'artist', 'cancel_note' => '테스트: 개인 사정으로 취소해요',
                    'created_at' => $now->copy()->subDays(5 * $i + 13), 'confirmed_at' => $now->copy()->subDays(5 * $i + 12), 'cancelled_at' => $now->copy()->subDays(5 * $i + 10)]);
            }
            $r = array_map(fn ($h) => $this->track('starttoo_booking_restrictions', (int) $this->db()->table('starttoo_booking_restrictions')->insertGetId([
                'customer_id' => $d5, 'kind' => 'exposure', 'status' => 'planned', 'days' => 0, 'noshow_count' => 5, 'until' => null,
                'appeal_until' => $now->copy()->subHours($h), 'reason' => '테스트: 작가 취소 누적 노출 제한', 'applied_by' => $admin,
                'created_at' => $now->copy()->subDays(8), 'updated_at' => $now->copy()->subDays(8)])), [1, 2]);
            $this->note('6 노출 제한 겹침', "U-{$d5} · 예정 #{$r[0]}, #{$r[1]}", '노출 제한 예정 2건(소명 기한 지남) → 둘 다 확정 · 하나 해제해 숨김 유지 확인. 예약 '.$this->bs($ids, ' · '));

            // 새로 만든 더미 상담방의 현재 건 = 마지막 건(앱 대화방 머리 예약 카드)
            foreach ($this->rooms as $room) {
                if (!in_array($room, $this->seeded('starttoo_consultations'), true)) continue;
                $last = $this->db()->table('starttoo_consultation_cases')->where('consultation_id', $room)->max('id');
                $this->db()->table('starttoo_consultations')->where('id', $room)->update(['current_case_id' => $last]);
            }
            return $this->made;
        }, 3);
    }

    // ── 지우기 ─────────────────────────────────────

    /** @return list<array{0:string,1:\Illuminate\Database\Query\Builder}> [이름, 지울 행] (지우는 순서) */
    public function purgePlan(Collection $runs): array
    {
        $db = $this->db();
        $seeds = $db->table('starttoo_test_seeds')->whereIn('run_id', $runs->pluck('id'))->get(['table_name', 'row_id'])
            ->groupBy('table_name')->map(fn ($g) => $g->pluck('row_id')->map(fn ($v) => (int) $v)->all());
        $s = fn (string $t) => $seeds[$t] ?? [];
        $ids = fn ($q) => $q->pluck('id')->map(fn ($v) => (int) $v)->all();
        $uniq = fn (array ...$lists) => array_values(array_unique(array_merge(...$lists)));
        $dummies = $s('starttoo_users');
        // 실행이 만든 행 + 테스트 중 더미와 생긴 행(더미가 낀 상담방 · 건 · 예약 · 오픈견적)
        $rooms = $uniq($s('starttoo_consultations'), $ids($db->table('starttoo_consultations')->whereIn('customer_id', $dummies)->orWhereIn('artist_id', $dummies)));
        $cases = $uniq($s('starttoo_consultation_cases'), $ids($db->table('starttoo_consultation_cases')->whereIn('consultation_id', $rooms)));
        $bookings = $uniq($s('starttoo_bookings'), $ids($db->table('starttoo_bookings')->whereIn('case_id', $cases)
            ->orWhereIn('customer_id', $dummies)->orWhereIn('artist_id', $dummies)));
        $requests = $uniq($s('starttoo_open_requests'), $ids($db->table('starttoo_open_requests')->whereIn('customer_id', $dummies)));
        $quotes = $uniq($s('starttoo_open_quotes'), $ids($db->table('starttoo_open_quotes')->whereIn('request_id', $requests)->orWhereIn('artist_id', $dummies)));
        // A–B 처럼 원래 있던 상담방: 방은 두고 테스트 예약에서 생긴 메시지만
        $kept = $db->table('starttoo_bookings')->whereIn('id', $bookings)->whereNotIn('consultation_id', $rooms)->distinct()->pluck('consultation_id')->map(fn ($v) => (int) $v)->all();
        $str = fn (array $v) => array_map('strval', $v);
        $t = fn (string $table) => $db->table($table);
        // 실행 뒤 A · B 에게 생긴 제한 · 작가 취소 제재(테스트로 만든 것)
        $afterRun = function ($q, string $col) use ($runs) {
            foreach ($runs as $r) $q->orWhere(fn ($w) => $w->whereIn($col, [(int) $r->customer_id, (int) $r->artist_id])->where('created_at', '>=', $r->created_at));
        };
        $notifications = fn () => $t('starttoo_notifications')->whereIn('user_id', $dummies)->orWhereIn('actor_id', $dummies)
            ->orWhere(fn ($w) => $w->where('target_type', 'booking')->whereIn('target_id', $str($bookings)))
            ->orWhere(fn ($w) => $w->where('target_type', 'open_request')->whereIn('target_id', $str($requests)))
            ->orWhere(fn ($w) => $w->where('target_type', 'open_quote')->whereIn('target_id', $str($quotes)));
        $outbox = fn () => $t('starttoo_push_outbox')->whereIn('notification_id', $notifications()->select('id'));
        return [
            ['푸시 기기별 발송', $t('starttoo_push_deliveries')->whereIn('outbox_id', $outbox()->select('id'))],
            ['푸시 발송 작업', $outbox()],
            ['리뷰 도움돼요', $t('starttoo_review_helpfuls')->whereIn('review_id', fn ($q) => $q->select('id')->from('starttoo_reviews')->whereIn('booking_id', $bookings))
                ->orWhereIn('user_id', $dummies)],
            ['리뷰', $t('starttoo_reviews')->whereIn('booking_id', $bookings)->orWhereIn('customer_id', $dummies)->orWhereIn('artist_id', $dummies)],
            ['예약 확인 건', $t('starttoo_booking_cases')->whereIn('booking_id', $bookings)],
            ['알림', $notifications()],
            ['채팅 메시지', $t('starttoo_messages')->whereIn('consultation_id', $rooms)
                ->orWhere(fn ($w) => $w->whereIn('consultation_id', $kept)->whereIn($db->raw('CAST(JSON_EXTRACT(payload, \'$.booking_id\') AS UNSIGNED)'), $bookings))],
            ['상담 요청서', $t('starttoo_consultation_requests')->whereIn('case_id', $cases)->orWhereIn('consultation_id', $rooms)],
            ['견적', $t('starttoo_quotes')->whereIn('case_id', $cases)->orWhereIn('consultation_id', $rooms)],
            ['예약', $t('starttoo_bookings')->whereIn('id', $bookings)],
            ['상담 건', $t('starttoo_consultation_cases')->whereIn('id', $cases)],
            ['상담방', $t('starttoo_consultations')->whereIn('id', $rooms)],
            ['오픈견적 열람', $t('starttoo_open_request_views')->whereIn('request_id', $requests)],
            ['신고', $t('starttoo_reports')->whereIn('reporter_id', $dummies)->orWhereIn('subject_user_id', $dummies)
                ->orWhere(fn ($w) => $w->where('target_type', 'open_request')->whereIn('target_id', $str($requests)))
                ->orWhere(fn ($w) => $w->where('target_type', 'open_quote')->whereIn('target_id', $str($quotes)))],
            ['신고 감사 기록', $t('starttoo_safety_audits')->whereIn('actor_user_id', $dummies)
                ->orWhere(fn ($w) => $w->where('target_type', 'open_request')->whereIn('target_id', $str($requests)))
                ->orWhere(fn ($w) => $w->where('target_type', 'open_quote')->whereIn('target_id', $str($quotes)))],
            ['오픈견적 견적', $t('starttoo_open_quotes')->whereIn('id', $quotes)],
            ['오픈견적 요청', $t('starttoo_open_requests')->whereIn('id', $requests)],
            ['예약 · 노출 제한', $t('starttoo_booking_restrictions')->where(function ($w) use ($s, $dummies, $afterRun) {
                $w->whereIn('id', $s('starttoo_booking_restrictions'))->orWhereIn('customer_id', $dummies);
                $afterRun($w, 'customer_id');
            })],
            ['제재 기록', $t('starttoo_user_sanctions')->where(function ($w) use ($dummies, $runs) {
                $w->whereIn('user_id', $dummies);
                foreach ($runs as $r) $w->orWhere(fn ($x) => $x->where('user_id', (int) $r->artist_id)->where('created_at', '>=', $r->created_at)
                    ->where('reason', 'like', '[작가 취소 누적%'));
            })],
            ['팔로우', $t('starttoo_follows')->whereIn('user_id', $dummies)->orWhereIn('target_user_id', $dummies)],
            ['차단', $t('starttoo_user_blocks')->whereIn('user_id', $dummies)->orWhereIn('blocked_user_id', $dummies)],
            ['상점', $t('starttoo_shops')->whereIn('user_id', $dummies)],
            ['로그인 세션', $t('starttoo_auth_sessions')->whereIn('user_id', $dummies)],
            ['로그인 연결', $t('starttoo_auth_identities')->whereIn('user_id', $dummies)],
            ['더미 회원', $t('starttoo_users')->whereIn('id', $dummies)],
            // 원래 있던 상담방의 마지막 메시지 · 현재 건을 다시 맞추려고 넘긴다(지우지 않음)
            ['@kept', $t('starttoo_consultations')->whereIn('id', $kept)],
        ];
    }

    /** purgePlan 을 지운다. @return array<string,int> 이름 → 지운 수 */
    public function purge(Collection $runs): array
    {
        $files = [];
        $done = $this->db()->transaction(function () use ($runs, &$files) {
            $done = [];
            $kept = [];
            $unhide = [];
            $paths = fn ($rows) => $rows->flatMap(fn ($v) => json_decode((string) $v, true) ?: [])->filter(fn ($p) => is_string($p))->all();
            foreach ($this->purgePlan($runs) as [$name, $q]) {
                if ($name === '@kept') { $kept = $q->pluck('id')->all(); continue; }
                // 테스트 중 올린 사진(리뷰 · 노쇼 증빙 · 소명 증빙): 행을 지우기 전에 경로를 모은다
                if ($name === '리뷰') $files = [...$files, ...$paths((clone $q)->pluck('images'))];
                if ($name === '예약 확인 건') $files = [...$files, ...$paths((clone $q)->pluck('evidence')), ...$paths((clone $q)->pluck('appeal_evidence'))];
                // 지우는 노출 제한이 회원 숨김을 걸었으면(set_hidden) 되돌릴 후보
                if ($name === '예약 · 노출 제한') $unhide = (clone $q)->where('kind', 'exposure')->where('set_hidden', true)->distinct()->pluck('customer_id')->all();
                $done[$name] = $q->delete();
            }
            // 남은 적용 중 노출 제한이 없을 때만 숨김을 푼다(liftNoShowRestriction 과 같은 규칙). 더미는 위에서 이미 지워졌다
            foreach ($unhide as $user) {
                $still = $this->db()->table('starttoo_booking_restrictions')->where('customer_id', $user)->where('kind', 'exposure')->where('status', 'active')->exists();
                if (!$still) $done['회원 숨김 해제'] = ($done['회원 숨김 해제'] ?? 0) + $this->db()->table('starttoo_users')->where('id', $user)->update(['moderation_hidden' => false]);
            }
            app(ArtworkUploads::class)->forget($files);
            foreach ($kept as $room) {
                $last = $this->db()->table('starttoo_messages')->where('consultation_id', $room)->orderByDesc('id')->first(['id', 'created_at']);
                $case = $this->db()->table('starttoo_consultation_cases')->where('consultation_id', $room)->max('id');
                $this->db()->table('starttoo_consultations')->where('id', $room)->update(['last_message_id' => $last?->id, 'last_message_at' => $last?->created_at,
                    'current_case_id' => $case]);
            }
            $this->db()->table('starttoo_test_seeds')->whereIn('run_id', $runs->pluck('id'))->delete();
            $this->db()->table('starttoo_test_seed_runs')->whereIn('id', $runs->pluck('id'))->update(['purged_at' => now(), 'updated_at' => now()]);
            return $done;
        }, 3);
        // 저장소 파일은 DB 를 확정한 뒤에 지운다(되돌려지면 파일만 사라지는 일이 없게)
        app(ArtworkPhotos::class)->delete($files);
        if ($files) $done['저장소 사진'] = count($files);
        return $done;
    }

    // ── 만들기 도우미 ─────────────────────────────────────

    private function track(string $table, int $id): int
    {
        $this->db()->table('starttoo_test_seeds')->insert(['run_id' => $this->run, 'table_name' => $table, 'row_id' => $id]);
        return $id;
    }

    private function seeded(string $table): array
    {
        return $this->db()->table('starttoo_test_seeds')->where('run_id', $this->run)->where('table_name', $table)->pluck('row_id')->map(fn ($v) => (int) $v)->all();
    }

    private function note(string $item, string $no, string $purpose): void
    {
        $this->made[] = [$item, $no, $purpose];
    }

    private function us(array $ids): string { return implode(', ', array_map(fn ($id) => "U-{$id}", $ids)); }
    private function bs(array $ids, string $sep = ', '): string { return implode($sep, array_map(fn ($id) => "B-{$id}", $ids)); }
    private function oqs(array $ids, string $sep = ', '): string { return implode($sep, array_map(fn ($id) => "OQ-{$id}", $ids)); }

    /** 더미 회원(로그인 연결 없음). 프로필 미완료라 발견 · 작가 검색에 안 나온다. 작가면 B 와 같은 지역 상점 */
    private function user(bool $artist): int
    {
        $name = '테스트_'.($artist ? '작가' : '고객').$this->run.'_'.(++$this->n);
        $id = $this->track('starttoo_users', (int) $this->db()->table('starttoo_users')->insertGetId([
            'status' => 'active', 'nickname' => $name, 'display_name' => $name, 'terms_version' => config('starttoo.terms_version'),
            'artist_status' => $artist ? 'approved' : null, 'artist_approved_at' => $artist ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]));
        if ($artist) {
            $this->db()->table('starttoo_shops')->insert(['user_id' => $id, 'activity_name' => $name, 'region' => $this->region,
                'bio' => '기기 테스트용 더미 작가예요.', 'consult_status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
            $this->track('starttoo_shops', $id);
        }
        return $id;
    }

    /** 고객–작가 상담방: 원래 있으면 그대로 쓰고(건드리지 않음) 없으면 만든다 */
    private function room(int $customer, int $artist): int
    {
        $key = "{$customer}-{$artist}";
        if (isset($this->rooms[$key])) return $this->rooms[$key];
        $id = $this->db()->table('starttoo_consultations')->where('customer_id', $customer)->where('artist_id', $artist)->value('id');
        if (!$id) {
            $id = $this->track('starttoo_consultations', (int) $this->db()->table('starttoo_consultations')->insertGetId([
                'customer_id' => $customer, 'artist_id' => $artist, 'status' => 'booked', 'created_at' => now(), 'updated_at' => now()]));
        }
        $this->versions[(int) $id] = (int) $this->db()->table('starttoo_quotes')->where('consultation_id', $id)->max('version');
        return $this->rooms[$key] = (int) $id;
    }

    /** 예약 한 건 = 상담 건 + 요청서 + 견적 + 예약 */
    private function booking(int $customer, int $artist, Carbon $at, string $status, string $subject, array $extra = []): int
    {
        $room = $this->room($customer, $artist);
        $created = min($at->copy()->subDays(5), now());
        $caseStatus = match ($status) { 'pending' => 'quoted', 'confirmed' => 'booked', 'completed' => 'completed', default => 'closed' };
        $case = $this->track('starttoo_consultation_cases', (int) $this->db()->table('starttoo_consultation_cases')->insertGetId([
            'consultation_id' => $room, 'customer_id' => $customer, 'artist_id' => $artist, 'status' => $caseStatus,
            'closed_from' => $caseStatus === 'closed' ? 'booked' : null, 'closed_at' => $caseStatus === 'closed' ? now() : null,
            'created_at' => $created, 'updated_at' => now()]));
        $this->track('starttoo_consultation_requests', (int) $this->db()->table('starttoo_consultation_requests')->insertGetId([
            'consultation_id' => $room, 'case_id' => $case, 'body_part' => 'forearm', 'size' => 'M', 'budget' => '20~30만 원',
            'preferred_time' => '평일 오후', 'memo' => '기기 테스트용 상담 요청이에요.', 'created_at' => $created]));
        $total = 300000;
        $deposit = 30000;
        $quote = $this->track('starttoo_quotes', (int) $this->db()->table('starttoo_quotes')->insertGetId([
            'consultation_id' => $room, 'case_id' => $case, 'artist_id' => $artist, 'customer_id' => $customer, 'version' => ++$this->versions[$room],
            'subject' => $subject, 'items' => json_encode([['label' => '작업비', 'amount' => $total]], JSON_UNESCAPED_UNICODE),
            'total' => $total, 'deposit' => $deposit, 'deposit_method' => 'transfer', 'duration' => '2시간',
            'cancel_terms' => '시술 3일 전까지 예약금 전액 환불, 그 뒤에는 환불 없어요.', 'valid_until' => $created->copy()->addDays(7), 'created_at' => $created]));
        $confirmed = in_array($status, ['confirmed', 'completed', 'no_show'], true) ? min($created->copy()->addDay(), now()) : null;
        // $extra 가 기본값을 덮어쓴다(array_replace. 배열 + 는 왼쪽 값이 남아 덮어쓰지 못한다)
        $id = $this->track('starttoo_bookings', (int) $this->db()->table('starttoo_bookings')->insertGetId(array_replace([
            'consultation_id' => $room, 'case_id' => $case, 'quote_id' => $quote, 'customer_id' => $customer, 'artist_id' => $artist,
            'client_id' => (string) Str::uuid(), 'starts_at' => $at, 'status' => $status, 'subject' => $subject, 'total' => $total, 'deposit' => $deposit,
            'duration' => '2시간', 'free_days' => 3, 'max_changes' => 1, 'age_check' => 'identity', 'age_checked_at' => $created,
            'confirmed_at' => $confirmed, 'completed_at' => $status === 'completed' ? $at->copy()->addHours(2) : null,
            'created_at' => $created, 'updated_at' => now(),
        ], $extra)));
        $this->pairs[$id] = [$customer, $artist];
        return $id;
    }

    private function bcase(int $booking, string $kind, string $status, int $opener, array $extra = []): int
    {
        [$customer, $artist] = $this->pairs[$booking];
        return $this->track('starttoo_booking_cases', (int) $this->db()->table('starttoo_booking_cases')->insertGetId(array_replace([
            'booking_id' => $booking, 'kind' => $kind, 'status' => $status, 'opened_by' => $opener, 'customer_id' => $customer, 'artist_id' => $artist,
            'created_at' => now()->subDays(1), 'updated_at' => now(),
        ], $extra)));
    }

    private function request(int $customer, string $region, ?string $style, array $extra = []): int
    {
        $now = now();
        return $this->track('starttoo_open_requests', (int) $this->db()->table('starttoo_open_requests')->insertGetId(array_replace([
            'customer_id' => $customer, 'kind' => 'new', 'body_part' => 'forearm', 'size' => 'M', 'style' => $style, 'region' => $region,
            'budget_min' => 150000, 'budget_max' => 300000, 'timing' => 'this_month', 'memo' => '기기 테스트용 요청이에요.',
            'status' => 'open', 'closes_at' => $now->copy()->addDays(app(RuleValues::class)->int('openq.close_days')),
            'consent' => json_encode(['agreed_at' => $now->toIso8601String(), 'test_seed' => $this->run]),
            'age_check' => 'identity', 'age_checked_at' => $now, 'client_id' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
        ], $extra)));
    }

    private function openQuote(int $request, int $customer, int $artist, int $total, array $extra = []): int
    {
        $now = now();
        return $this->track('starttoo_open_quotes', (int) $this->db()->table('starttoo_open_quotes')->insertGetId(array_replace([
            'request_id' => $request, 'artist_id' => $artist, 'customer_id' => $customer, 'version' => 1, 'status' => 'sent',
            'subject' => '팔뚝 블랙워크(테스트 견적)', 'items' => json_encode([['label' => '작업비', 'amount' => $total]], JSON_UNESCAPED_UNICODE),
            'total' => $total, 'deposit' => intdiv($total, 10), 'duration' => '2시간', 'cancel_terms' => '시술 3일 전까지 예약금 전액 환불, 그 뒤에는 환불 없어요.',
            'deposit_method' => 'transfer', 'valid_days' => 7, 'valid_until' => $now->copy()->addDays(7), 'message' => '기기 테스트용 견적이에요.',
            'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ], $extra)));
    }

    private function report(int $reporter, int $request, int $subject, string $reason, Carbon $at): int
    {
        return $this->track('starttoo_reports', (int) $this->db()->table('starttoo_reports')->insertGetId([
            'reporter_id' => $reporter, 'target_type' => 'open_request', 'target_id' => (string) $request, 'subject_user_id' => $subject,
            'reason' => $reason, 'details' => '기기 테스트용 신고예요.', 'snapshot' => json_encode(['id' => $request, 'author_id' => $subject]),
            'status' => 'pending', 'open_key' => hash('sha256', "{$reporter}:open_request:{$request}"), 'created_at' => $at, 'updated_at' => $at,
        ]));
    }
}
