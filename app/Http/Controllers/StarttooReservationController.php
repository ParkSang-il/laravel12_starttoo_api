<?php

namespace App\Http\Controllers;

use App\Services\Starttoo\Artworks;
use App\Services\Starttoo\AuthSessions;
use App\Services\Starttoo\PaymentGateway;
use App\Services\Starttoo\AccountClosure;
use App\Services\Starttoo\Payouts;
use App\Services\Starttoo\ReservationActions;
use App\Services\Starttoo\Sellers;
use App\Services\Starttoo\ReservationProjects;
use App\Services\Starttoo\Reservations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** 결제 예약(기획안 F02 · 개발 플랜 Phase 1): 견적 확인 · 결제 준비 · 결제 완료 · 예약 조회 · 결제대행사 웹훅 */
class StarttooReservationController extends Controller
{
    public function quoteForm(Request $r, int $consultation, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->quoteForm($this->viewer($r, $a, $w), $consultation)); }
    public function checkout(Request $r, int $quote, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->checkout($this->viewer($r, $a, $w), $quote)); }
    public function prepare(Request $r, int $quote, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->prepare($this->viewer($r, $a, $w), $quote, $r->all())); }
    public function cancelQuote(Request $r, int $quote, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->cancelQuote($this->viewer($r, $a, $w), $quote)); }
    public function complete(Request $r, string $payment, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->complete($this->viewer($r, $a, $w), $payment)); }
    public function list(Request $r, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->list($this->viewer($r, $a, $w), $r->query())); }

    // ── Phase 2: 취소 · 일정 변경 · 시술 당일 · 잔금 · 노쇼 · 이의 ──
    public function cancelPreview(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->cancelPreview($this->viewer($r, $a, $w), $reservation)); }
    public function cancel(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->cancel($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function artistCancelPreview(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->artistCancelPreview($this->viewer($r, $a, $w), $reservation)); }
    public function artistCancel(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->artistCancel($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function slots(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->changeSlots($this->viewer($r, $a, $w), $reservation)); }
    public function requestChange(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->requestChange($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function proposeChange(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->proposeChange($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function answerChange(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->answerChange($this->viewer($r, $a, $w), $reservation, filter_var($r->input('accept'), FILTER_VALIDATE_BOOLEAN))); }
    public function idCheck(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->idCheck($this->viewer($r, $a, $w), $reservation, filter_var($r->input('ok'), FILTER_VALIDATE_BOOLEAN))); }
    public function completeSession(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->complete($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function noShowPreview(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->noShowPreview($this->viewer($r, $a, $w), $reservation)); }
    public function noShow(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->noShow($this->viewer($r, $a, $w), $reservation)); }
    public function appeal(Request $r, int $reservation, ReservationActions $s, AuthSessions $a, Artworks $w) { return $this->json($s->appeal($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function prepareBalance(Request $r, int $reservation, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->prepareBalance($this->viewer($r, $a, $w), $reservation, $r->all())); }
    public function show(Request $r, int $reservation, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->detail($this->viewer($r, $a, $w), $reservation)); }

    // ── Phase 3: 무료 리터치 승인 · 박스페이 작품 · 타임제 시간 이의 ──
    public function approveFree(Request $r, int $quote, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->approveFree($this->viewer($r, $a, $w), $quote, $r->all())); }
    public function project(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->detail($this->viewer($r, $a, $w), $project)); }
    public function projectSlots(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->sessionSlots($this->viewer($r, $a, $w), $project)); }
    public function bookSession(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->bookSession($this->viewer($r, $a, $w), $project, $r->all())); }
    public function changePlan(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->changePlan($this->viewer($r, $a, $w), $project, (int) $r->input('planned_sessions'))); }
    public function answerPlan(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->answerPlan($this->viewer($r, $a, $w), $project, filter_var($r->input('accept'), FILTER_VALIDATE_BOOLEAN))); }
    public function finish(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->finish($this->viewer($r, $a, $w), $project)); }
    public function answerFinish(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->answerFinish($this->viewer($r, $a, $w), $project, filter_var($r->input('accept'), FILTER_VALIDATE_BOOLEAN), (string) $r->input('details', ''))); }
    public function stopProject(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w)
    {
        $by = $r->input('by') === 'artist' ? 'artist' : 'customer';
        return $this->json($s->stop($project, $by, $this->viewer($r, $a, $w), mb_substr((string) $r->input('reason', ''), 0, 30),
            $r->only(['expected_refund', 'account'])));
    }
    /** 작품 중단 미리보기(BoxStop): 청약철회 여부 · 위약금 · 환불액 · 확인 대기 회차 · 결제 수단 · 환불 계좌 필요 여부 */
    public function stopPreview(Request $r, int $project, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->stopPreview($this->viewer($r, $a, $w), $project)); }
    public function answerSession(Request $r, int $reservation, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->answerSession($this->viewer($r, $a, $w), $reservation, filter_var($r->input('accept'), FILTER_VALIDATE_BOOLEAN), (string) $r->input('details', ''))); }
    public function timeDispute(Request $r, int $reservation, ReservationProjects $s, AuthSessions $a, Artworks $w) { return $this->json($s->timeDispute($this->viewer($r, $a, $w), $reservation, (string) $r->input('details', ''))); }

    // ── Phase 4: 정산 내역(A-SET-10) · 정산 계좌(A-SET-01) · 탈퇴 미리보기(C-OUT-01) · 활동 종료(A-OUT-01) ──
    public function settlements(Request $r, Payouts $s, AuthSessions $a, Artworks $w)
    {
        $tab = in_array($r->query('tab'), ['scheduled', 'held', 'paid'], true) ? (string) $r->query('tab') : 'all';
        return $this->json($s->artistSummary($this->viewer($r, $a, $w), $tab));
    }
    public function seller(Request $r, Sellers $s, AuthSessions $a, Artworks $w) { return $this->json($s->view($this->viewer($r, $a, $w))); }
    public function saveSeller(Request $r, Sellers $s, AuthSessions $a, Artworks $w) { return $this->json($s->save($this->viewer($r, $a, $w), $r->all())); }
    public function withdrawPreview(Request $r, AccountClosure $s, AuthSessions $a, Artworks $w) { return $this->json($s->withdrawPreview($this->viewer($r, $a, $w))); }
    public function leave(Request $r, AccountClosure $s, AuthSessions $a, Artworks $w) { return $this->json($s->leaveView($this->viewer($r, $a, $w))); }
    public function requestLeave(Request $r, AccountClosure $s, AuthSessions $a, Artworks $w) { return $this->json($s->requestLeave($this->viewer($r, $a, $w))); }
    public function cancelLeave(Request $r, AccountClosure $s, AuthSessions $a, Artworks $w) { return $this->json($s->cancelLeave($this->viewer($r, $a, $w))); }

    /**
     * 결제대행사 웹훅. 서명을 확인한 뒤 결제 ID 만 꺼내 다시 조회한다(본문 내용은 믿지 않는다).
     * 처리 중 오류가 나면 500 → 결제대행사가 다시 보낸다(sync 는 멱등).
     */
    public function webhook(Request $r, Reservations $s, PaymentGateway $g)
    {
        $body = $r->getContent();
        if (!$g->verifyWebhook($body, $r->header('webhook-id'), $r->header('webhook-timestamp'), $r->header('webhook-signature'))) {
            Log::warning('starttoo webhook signature rejected', ['ip' => $r->ip()]);
            return response()->json(['code' => 'INVALID_SIGNATURE'], 401);
        }
        $payload = json_decode($body, true) ?: [];
        $paymentId = $payload['data']['paymentId'] ?? null;
        // 결제와 상관없는 웹훅(빌링키 등)이나 다른 상점 것은 무시
        if (!is_string($paymentId) || ($payload['data']['storeId'] ?? config('starttoo.portone.store_id')) !== config('starttoo.portone.store_id')) {
            return response()->json(['ok' => true]);
        }
        $s->sync($paymentId);
        return response()->json(['ok' => true]);
    }

    private function viewer(Request $request, AuthSessions $sessions, Artworks $artworks): int
    {
        return (int) $artworks->ready((string) $request->bearerToken(), $sessions)['account']['id'];
    }

    private function json(array $data)
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
