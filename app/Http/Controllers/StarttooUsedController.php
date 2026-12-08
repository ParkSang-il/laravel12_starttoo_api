<?php

namespace App\Http\Controllers;

use App\Services\Starttoo\Artworks;
use App\Services\Starttoo\AuthSessions;
use App\Services\Starttoo\UsedChats;
use App\Services\Starttoo\UsedTrades;
use Illuminate\Http\Request;

/** 중고거래(작가 전용): 판매 글 · 관심 · 키워드 알림 · 거래 채팅. 권한은 서비스가 판단한다(승인 작가가 아니면 403). */
class StarttooUsedController extends Controller
{
    public function feed(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->feed($this->viewer($r, $s, $a), $r->query())); }
    public function show(Request $r, int $item, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->detail($this->viewer($r, $s, $a), $item)); }
    public function create(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->create($this->viewer($r, $s, $a), $r->all())); }
    public function update(Request $r, int $item, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->update($this->viewer($r, $s, $a), $item, $r->all())); }
    public function status(Request $r, int $item, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->setStatus($this->viewer($r, $s, $a), $item, $r->all())); }
    public function bump(Request $r, int $item, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->bump($this->viewer($r, $s, $a), $item)); }
    public function hide(Request $r, int $item, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->hide($this->viewer($r, $s, $a), $item, $r->all())); }
    public function like(Request $r, int $item, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->like($this->viewer($r, $s, $a), $item, $r->all())); }
    public function likes(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->likes($this->viewer($r, $s, $a), $r->query())); }
    public function mine(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->mine($this->viewer($r, $s, $a), $r->query())); }
    public function options(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a)
    {
        $viewer = $this->viewer($r, $s, $a);
        $u->assertArtist($viewer);
        return $this->json(['shop_region' => $u->shopRegion($viewer)]);
    }

    public function keywords(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->keywords($this->viewer($r, $s, $a))); }
    public function addKeyword(Request $r, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->addKeyword($this->viewer($r, $s, $a), $r->all())); }
    public function updateKeyword(Request $r, int $keyword, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->updateKeyword($this->viewer($r, $s, $a), $keyword, $r->all())); }
    public function deleteKeyword(Request $r, int $keyword, UsedTrades $u, AuthSessions $s, Artworks $a) { return $this->json($u->deleteKeyword($this->viewer($r, $s, $a), $keyword)); }

    public function startChat(Request $r, int $item, UsedChats $c, AuthSessions $s, Artworks $a) { return $this->json($c->start($this->viewer($r, $s, $a), $item)); }
    public function chats(Request $r, UsedChats $c, AuthSessions $s, Artworks $a) { return $this->json($c->list($this->viewer($r, $s, $a), $r->query())); }
    public function unread(Request $r, UsedChats $c, UsedTrades $u, AuthSessions $s, Artworks $a)
    {
        $viewer = $this->viewer($r, $s, $a);
        $u->assertArtist($viewer);
        return $this->json(['unread_total' => $c->unreadTotal($viewer)]);
    }
    public function chat(Request $r, int $room, UsedChats $c, AuthSessions $s, Artworks $a) { return $this->json($c->summary($this->viewer($r, $s, $a), $room)); }
    public function messages(Request $r, int $room, UsedChats $c, AuthSessions $s, Artworks $a) { return $this->json($c->messages($this->viewer($r, $s, $a), $room, $r->query())); }
    public function send(Request $r, int $room, UsedChats $c, AuthSessions $s, Artworks $a) { return $this->json($c->send($this->viewer($r, $s, $a), $room, $r->all())); }
    public function read(Request $r, int $room, UsedChats $c, AuthSessions $s, Artworks $a) { return $this->json($c->read($this->viewer($r, $s, $a), $room, $r->all())); }

    private function viewer(Request $request, AuthSessions $sessions, Artworks $artworks): int
    {
        return (int) $artworks->ready((string) $request->bearerToken(), $sessions)['account']['id'];
    }

    private function json(array $data)
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
