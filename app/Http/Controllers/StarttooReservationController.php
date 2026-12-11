<?php

namespace App\Http\Controllers;

use App\Services\Starttoo\Artworks;
use App\Services\Starttoo\AuthSessions;
use App\Services\Starttoo\PaymentGateway;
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
    public function show(Request $r, int $reservation, Reservations $s, AuthSessions $a, Artworks $w) { return $this->json($s->detail($this->viewer($r, $a, $w), $reservation)); }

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
