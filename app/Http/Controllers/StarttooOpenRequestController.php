<?php

namespace App\Http\Controllers;

use App\Services\Starttoo\Artworks;
use App\Services\Starttoo\AuthSessions;
use App\Services\Starttoo\OpenRequests;
use Illuminate\Http\Request;

/** F17 오픈견적: 고객(C-REQ-01~03) · 작가(A-REQ-01~03). 가입을 마친 회원만 이용한다. */
class StarttooOpenRequestController extends Controller
{
    // ── 고객 ──
    public function form(Request $r, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->form($this->viewer($r, $s, $a))); }
    public function create(Request $r, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->create($this->viewer($r, $s, $a), $r->all())); }
    public function mine(Request $r, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->mine($this->viewer($r, $s, $a), $r->query())); }
    public function show(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->showMine($this->viewer($r, $s, $a), $request, $r->query())); }
    public function extend(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->extend($this->viewer($r, $s, $a), $request)); }
    public function close(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->close($this->viewer($r, $s, $a), $request)); }
    public function reopen(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->reopen($this->viewer($r, $s, $a), $request)); }
    public function bookingInfo(Request $r, int $quote, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->bookingInfo($this->viewer($r, $s, $a), $quote)); }
    public function react(Request $r, int $quote, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->react($this->viewer($r, $s, $a), $quote, $r->all())); }

    // ── 작가 ──
    public function feed(Request $r, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->feed($this->viewer($r, $s, $a), $r->query())); }
    public function forArtist(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->forArtist($this->viewer($r, $s, $a), $request)); }
    public function sendQuote(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->sendQuote($this->viewer($r, $s, $a), $request, $r->all())); }
    public function withdraw(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->withdraw($this->viewer($r, $s, $a), $request)); }
    public function homeCard(Request $r, OpenRequests $o, AuthSessions $s, Artworks $a) { return $this->json($o->homeCard($this->viewer($r, $s, $a))); }
    public function hideCard(Request $r, int $request, OpenRequests $o, AuthSessions $s, Artworks $a)
    {
        return $this->json($o->hideCard($this->viewer($r, $s, $a), $request, $r->boolean('hidden', true)));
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
