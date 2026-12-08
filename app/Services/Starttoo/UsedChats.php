<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * 중고거래 거래 채팅(작가 전용). 상담 채팅(Consultations)과 따로 둔다.
 * - 방: 판매 글 하나 × 문의한 작가 한 명당 하나. 같은 두 사람이라도 글이 다르면 따로.
 * - 텍스트 · 사진만(견적 · 예약 · 요청서 없음). 금칙어는 상담 채팅과 같다.
 * - 첫 메시지 앞에 거래 안내(선입금 주의 · 직거래 권장 · 송장번호 확인)를 시스템 메시지로 넣는다.
 * - 읽기 전용: 글이 숨겨졌거나(판매자 · 운영자), 판매자나 문의한 작가가 승인 작가가 아니거나, 차단 관계일 때.
 * - 실시간은 상담과 같은 개인 채널(private-starttoo.user.{id})에 used_chat.changed 로 보낸다.
 */
class UsedChats
{
    private const PAGE = 30;
    private const UNREAD_CAP = 99;
    public const SAFETY = '선입금 요구는 조심하세요 · 가능하면 직거래 · 택배는 송장번호를 꼭 확인하세요. 스타투는 거래 당사자가 아니며 물품 · 결제 · 배송을 보증하지 않아요.';

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** 상세의 「채팅으로 문의」: 내 방이 있으면 그 방, 없으면 새로 연다. */
    public function start(int $viewer, int $itemId): array
    {
        $trades = app(UsedTrades::class);
        $trades->assertArtist($viewer, true);
        $item = $trades->visible($viewer, $itemId);
        if ((int) $item->user_id === $viewer) $this->fail(422, 'USED_CHAT_SELF', '내 글에는 문의할 수 없어요.');
        $db = $this->db();
        $room = $db->table('starttoo_used_rooms')->where('item_id', $itemId)->where('buyer_id', $viewer)->first();
        if ($room) return $this->summary($viewer, (int) $room->id);
        if ($item->status === 'sold') $this->fail(422, 'USED_SOLD', '거래가 끝난 글이에요.');
        if (app(Blocks::class)->between($viewer, (int) $item->user_id)) $this->fail(404, 'USED_NOT_FOUND', '글을 찾을 수 없어요.');
        $this->limit('room', $viewer, 30);
        try {
            $id = $db->transaction(function () use ($db, $viewer, $item) {
                $db->table('starttoo_used_items')->where('id', $item->id)->lockForUpdate()->first();
                $now = now();
                $id = $db->table('starttoo_used_rooms')->insertGetId([
                    'item_id' => $item->id, 'seller_id' => $item->user_id, 'buyer_id' => $viewer, 'created_at' => $now, 'updated_at' => $now,
                ]);
                // 거래 안내(시스템 메시지). 알림은 보내지 않는다(문의자가 첫 메시지를 보내면 그때 간다).
                $mid = $db->table('starttoo_used_messages')->insertGetId([
                    'room_id' => $id, 'sender_id' => null, 'kind' => 'system', 'body' => self::SAFETY,
                    'payload' => json_encode(['type' => 'safety']), 'created_at' => $now,
                ]);
                $db->table('starttoo_used_rooms')->where('id', $id)->update(['last_message_id' => $mid, 'last_message_at' => $now, 'buyer_last_read_id' => $mid]);
                $db->table('starttoo_used_items')->where('id', $item->id)->update([
                    'chat_count' => $db->table('starttoo_used_rooms')->where('item_id', $item->id)->count(),
                ]);
                return $id;
            }, 3);
        } catch (QueryException $e) {
            $room = $db->table('starttoo_used_rooms')->where('item_id', $itemId)->where('buyer_id', $viewer)->first();
            if (!$room) throw $e;
            $id = (int) $room->id;
        }
        return $this->summary($viewer, (int) $id);
    }

    public function send(int $viewer, int $id, array $input): array
    {
        $v = Validator::make($input, [
            'client_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['text', 'image'])],
            'body' => ['nullable', 'string', 'max:2000'],
            'media_ids' => ['sometimes', 'array', 'max:5'],
            'media_ids.*' => ['uuid', 'distinct'],
        ]);
        if ($v->fails()) $this->fail(422, 'INVALID_MESSAGE', '메시지를 확인해주세요.');
        app(SearchWords::class)->assertClean(['메시지' => $input['body'] ?? null]);
        $in = $v->validated();
        $room = $this->room($viewer, $id);
        $db = $this->db();
        $done = $db->table('starttoo_used_messages')->where('room_id', $room->id)->where('sender_id', $viewer)->where('client_id', $in['client_id'])->first();
        if ($done) return $this->format($done, $viewer);
        if ($reason = $this->readOnlyReason($room, $viewer)) $this->fail(409, 'USED_CHAT_READ_ONLY', $reason);
        if ($db->table('starttoo_users')->where('id', $viewer)->value('used_banned_until') > now()->toDateTimeString()) {
            $this->fail(403, 'USED_BANNED', '중고거래 이용이 제한된 동안에는 메시지를 보낼 수 없어요.');
        }
        $this->limit('message', $viewer, 60);
        $body = trim((string) ($in['body'] ?? ''));
        if ($in['kind'] === 'text' && $body === '') $this->fail(422, 'INVALID_MESSAGE', '메시지를 입력해주세요.');
        if ($in['kind'] === 'image' && empty($in['media_ids'])) $this->fail(422, 'INVALID_MESSAGE', '보낼 사진을 선택해주세요.');
        $messageId = $db->transaction(function () use ($db, $viewer, $room, $in, $body) {
            $locked = $db->table('starttoo_used_rooms')->where('id', $room->id)->lockForUpdate()->first();
            $payload = $in['kind'] === 'image'
                ? ['images' => array_values(app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'])))] : null;
            $now = now();
            $mid = $db->table('starttoo_used_messages')->insertGetId([
                'room_id' => $locked->id, 'sender_id' => $viewer, 'client_id' => $in['client_id'], 'kind' => $in['kind'],
                'body' => $body ?: null, 'payload' => $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);
            $column = (int) $locked->seller_id === $viewer ? 'seller_last_read_id' : 'buyer_last_read_id';
            $db->table('starttoo_used_rooms')->where('id', $locked->id)->update(['last_message_id' => $mid, 'last_message_at' => $now, $column => $mid, 'updated_at' => $now]);
            $this->notify($locked, $mid);
            return $mid;
        }, 3);
        return $this->format($db->table('starttoo_used_messages')->where('id', $messageId)->first(), $viewer);
    }

    /** 메시지 페이지. before: 과거, after: 놓친 메시지 복구. 항상 오래된 순. */
    public function messages(int $viewer, int $id, array $input): array
    {
        if (Validator::make($input, ['before' => ['nullable', 'integer', 'min:1'], 'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100']])->fails()) $this->fail(422, 'INVALID_MESSAGE_QUERY', '메시지를 다시 불러와주세요.');
        $room = $this->room($viewer, $id);
        $limit = (int) ($input['limit'] ?? self::PAGE);
        $q = $this->db()->table('starttoo_used_messages')->where('room_id', $room->id);
        if (isset($input['after'])) {
            $rows = $q->where('id', '>', (int) $input['after'])->orderBy('id')->limit($limit + 1)->get();
            $more = $rows->count() > $limit;
            $rows = $rows->take($limit);
        } else {
            if (isset($input['before'])) $q->where('id', '<', (int) $input['before']);
            $rows = $q->orderByDesc('id')->limit($limit + 1)->get();
            $more = $rows->count() > $limit;
            $rows = $rows->take($limit)->reverse()->values();
        }
        $seller = (int) $room->seller_id === $viewer;
        return ['items' => $rows->map(fn ($m) => $this->format($m, $viewer))->all(), 'has_more' => $more,
            'other_last_read_id' => (int) ($seller ? $room->buyer_last_read_id : $room->seller_last_read_id),
            'room' => $this->summary($viewer, (int) $room->id)];
    }

    /** 읽음 위치는 앞으로만 */
    public function read(int $viewer, int $id, array $input): array
    {
        if (Validator::make($input, ['message_id' => ['required', 'integer', 'min:1']])->fails()) $this->fail(422, 'INVALID_MESSAGE_QUERY', '읽음 위치를 확인해주세요.');
        $room = $this->room($viewer, $id);
        $column = (int) $room->seller_id === $viewer ? 'seller_last_read_id' : 'buyer_last_read_id';
        $target = min((int) $input['message_id'], (int) ($room->last_message_id ?? 0));
        $moved = $this->db()->table('starttoo_used_rooms')->where('id', $room->id)->where($column, '<', $target)->update([$column => $target]);
        if ($moved) $this->broadcast($room, 'read', $target, $viewer);
        return ['last_read_id' => (int) $this->db()->table('starttoo_used_rooms')->where('id', $room->id)->value($column),
            'unread_total' => $this->unreadTotal($viewer)];
    }

    /** 채팅 탭 「거래」 목록(최신 메시지 순). item_id 를 주면 그 글의 방만(판매자의 「거래 채팅 N」). */
    public function list(int $viewer, array $input): array
    {
        app(UsedTrades::class)->assertArtist($viewer);
        $page = max(1, (int) ($input['page'] ?? 1));
        $q = $this->db()->table('starttoo_used_rooms as r')
            ->where(fn ($w) => $w->where('r.seller_id', $viewer)->orWhere('r.buyer_id', $viewer))
            // 문의자가 아직 아무 말도 하지 않은 방(안내만 있는 방)은 판매자에게 보이지 않는다
            ->where(fn ($w) => $w->where('r.buyer_id', $viewer)->orWhereExists(fn ($m) => $m->selectRaw('1')->from('starttoo_used_messages as m')
                ->whereColumn('m.room_id', 'r.id')->whereNotNull('m.sender_id')));
        if (!empty($input['item_id'])) $q->where('r.item_id', (int) $input['item_id']);
        $rows = $q->orderByDesc('r.last_message_at')->orderByDesc('r.id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)->get(['r.id']);
        return ['items' => $rows->take(self::PAGE)->map(fn ($r) => $this->summary($viewer, (int) $r->id))->all(),
            'has_more' => $rows->count() > self::PAGE, 'unread_total' => $this->unreadTotal($viewer)];
    }

    public function unreadTotal(int $viewer): int
    {
        $db = $this->db();
        $n = $db->table('starttoo_used_messages as m')->join('starttoo_used_rooms as r', 'r.id', '=', 'm.room_id')
            ->where(fn ($w) => $w->where(fn ($s) => $s->where('r.seller_id', $viewer)->whereColumn('m.id', '>', 'r.seller_last_read_id'))
                ->orWhere(fn ($b) => $b->where('r.buyer_id', $viewer)->whereColumn('m.id', '>', 'r.buyer_last_read_id')))
            ->whereNotNull('m.sender_id')->where('m.sender_id', '<>', $viewer)->limit(self::UNREAD_CAP + 1)->count();
        return min($n, self::UNREAD_CAP + 1);
    }

    /** 방 요약: 상대 · 글 카드 · 마지막 메시지 · 안 읽은 수 · 읽기 전용 사유 */
    public function summary(int $viewer, int $id): array
    {
        $db = $this->db();
        $room = $this->room($viewer, $id);
        $seller = (int) $room->seller_id === $viewer;
        $otherId = $seller ? (int) $room->buyer_id : (int) $room->seller_id;
        $other = $db->table('starttoo_users')->where('id', $otherId)->first(['nickname', 'avatar_path', 'status']);
        $otherShop = $db->table('starttoo_shops')->where('user_id', $otherId)->first(['studio_name', 'region']);
        $regionLabels = array_column(app(Profiles::class)->options()['regions'], 'label', 'id');
        $item = $db->table('starttoo_used_items')->where('id', $room->item_id)->first();
        $last = $room->last_message_id ? $db->table('starttoo_used_messages')->where('id', $room->last_message_id)->first() : null;
        $readId = (int) ($seller ? $room->seller_last_read_id : $room->buyer_last_read_id);
        $unread = $db->table('starttoo_used_messages')->where('room_id', $room->id)->where('id', '>', $readId)
            ->whereNotNull('sender_id')->where('sender_id', '<>', $viewer)->limit(self::UNREAD_CAP + 1)->count();
        $urls = app(MediaUrls::class);
        $images = json_decode((string) ($item->images ?? '[]'), true) ?: [];
        $readOnly = $this->readOnlyReason($room, $viewer);
        return [
            'id' => (int) $room->id, 'role' => $seller ? 'seller' : 'buyer',
            'other' => ['id' => $otherId, 'nickname' => ($other->status ?? null) === 'active' ? $other->nickname : '탈퇴한 회원',
                'avatar_url' => ($other->status ?? null) === 'active' ? $urls->url($other->avatar_path ?? null, 300) : null,
                // 채팅방 머리 「소윤타투 · 서울 성수」
                'studio_name' => $otherShop->studio_name ?? null,
                'region_label' => ($otherShop->region ?? null) ? ($regionLabels[$otherShop->region] ?? null) : null],
            'item' => $item ? ['id' => (int) $item->id, 'title' => $item->title, 'price' => (int) $item->price, 'status' => $item->status,
                'thumb' => isset($images[0]) ? $urls->url($images[0], 300) : null] : null,
            'last_message' => $last ? ['id' => (int) $last->id, 'kind' => $last->kind, 'mine' => $last->sender_id !== null && (int) $last->sender_id === $viewer,
                'preview' => $this->preview($last), 'created_at' => Carbon::parse($last->created_at)->toIso8601String()] : null,
            'unread' => min($unread, self::UNREAD_CAP + 1),
            'read_only' => $readOnly !== null, 'read_only_reason' => $readOnly,
            'last_message_at' => $room->last_message_at ? Carbon::parse($room->last_message_at)->toIso8601String() : null,
        ];
    }

    /**
     * 판매자가 거래 상태를 바꾸면 그 글의 거래 채팅방마다 안내 메시지를 남긴다(푸시는 보내지 않는다).
     * 판매자 쪽은 읽은 것으로 두고, 문의한 작가 쪽은 안 읽은 수에 넣지 않는다(시스템 메시지).
     */
    public function statusChanged(int $itemId, string $status): void
    {
        $body = [
            'selling' => '판매자가 거래 상태를 「판매 중」으로 바꿨어요.',
            'reserved' => '판매자가 거래 상태를 「예약 중」으로 바꿨어요.',
            'sold' => '판매자가 거래 상태를 「거래 완료」로 바꿨어요.',
        ][$status] ?? '판매자가 거래 상태를 바꿨어요.';
        $db = $this->db();
        foreach ($db->table('starttoo_used_rooms')->where('item_id', $itemId)->get() as $room) {
            $db->transaction(function () use ($db, $room, $status, $body) {
                $locked = $db->table('starttoo_used_rooms')->where('id', $room->id)->lockForUpdate()->first();
                $now = now();
                $mid = $db->table('starttoo_used_messages')->insertGetId([
                    'room_id' => $locked->id, 'sender_id' => null, 'kind' => 'system', 'body' => $body,
                    'payload' => json_encode(['type' => 'status', 'status' => $status]), 'created_at' => $now,
                ]);
                $db->table('starttoo_used_rooms')->where('id', $locked->id)->update([
                    'last_message_id' => $mid, 'last_message_at' => $now, 'seller_last_read_id' => $mid, 'updated_at' => $now,
                ]);
                $this->broadcast($locked, 'message', $mid, null);
            }, 3);
        }
    }

    /** 판매 글이 바뀌면(상태 · 숨김) 참여자들에게 알려 상단 카드를 다시 불러오게 한다. */
    public function itemChanged(int $itemId): void
    {
        foreach ($this->db()->table('starttoo_used_rooms')->where('item_id', $itemId)->get() as $room) {
            $this->broadcast($room, 'item', 0, null);
        }
    }

    /** 참여자만 */
    public function room(int $viewer, int $id): object
    {
        $room = $this->db()->table('starttoo_used_rooms')->where('id', $id)->first();
        if (!$room || ((int) $room->seller_id !== $viewer && (int) $room->buyer_id !== $viewer)) {
            $this->fail(404, 'USED_CHAT_NOT_FOUND', '거래 채팅을 찾을 수 없어요.');
        }
        return $room;
    }

    public function readOnlyReason(object $room, int $viewer): ?string
    {
        $db = $this->db();
        $item = $db->table('starttoo_used_items')->where('id', $room->item_id)->first(['owner_hidden', 'moderation_hidden', 'ban_hidden']);
        if (!$item || $item->owner_hidden || $item->moderation_hidden || $item->ban_hidden) return '판매 글이 내려가서 메시지를 보낼 수 없어요.';
        $users = $db->table('starttoo_users')->whereIn('id', [$room->seller_id, $room->buyer_id])->get(['id', 'status', 'artist_status', 'moderation_hidden'])->keyBy('id');
        foreach ([(int) $room->seller_id, (int) $room->buyer_id] as $uid) {
            $u = $users[$uid] ?? null;
            if (!$u || $u->status !== 'active' || $u->moderation_hidden || $u->artist_status !== 'approved') return '대화 상대가 지금 중고거래를 이용할 수 없어요.';
        }
        if (app(Blocks::class)->between((int) $room->seller_id, (int) $room->buyer_id)) return '차단한 상대와는 메시지를 주고받을 수 없어요.';
        return null;
    }

    public function format(object $m, int $viewer): array
    {
        $payload = json_decode((string) ($m->payload ?? 'null'), true) ?: [];
        $urls = app(MediaUrls::class);
        $hidden = (bool) ($m->moderation_hidden ?? false);
        return [
            'id' => (int) $m->id, 'kind' => $m->kind, 'client_id' => $m->client_id,
            'sender_id' => $m->sender_id === null ? null : (int) $m->sender_id,
            'mine' => $m->sender_id !== null && (int) $m->sender_id === $viewer,
            'body' => $hidden ? '운영 정책에 따라 가려진 메시지예요.' : $m->body,
            'images' => $hidden ? [] : array_map(fn ($p) => $urls->url($p, 1200), $payload['images'] ?? []),
            'thumbs' => $hidden ? [] : array_map(fn ($p) => $urls->url($p, 600), $payload['images'] ?? []),
            'system' => $payload['type'] ?? null,
            'created_at' => Carbon::parse($m->created_at)->toIso8601String(),
        ];
    }

    private function preview(object $m): string
    {
        if ($m->moderation_hidden ?? false) return '가려진 메시지';
        return match ($m->kind) {
            'text' => mb_substr((string) $m->body, 0, 80),
            'image' => '사진',
            // 거래 상태 안내는 문구 그대로, 첫 거래 안내는 「거래 안내」
            default => (json_decode((string) ($m->payload ?? 'null'), true)['type'] ?? null) === 'status'
                ? mb_substr((string) $m->body, 0, 80) : '거래 안내',
        };
    }

    /** 커밋 후: 두 참여자 개인 채널에 변경 알림, 받는 사람에게 푸시(거래 채팅 설정은 발송 직전에 다시 확인). */
    private function notify(object $room, int $messageId): void
    {
        $this->broadcast($room, 'message', $messageId, null);
        if (!config('starttoo.push_enabled')) return;
        $db = $this->db();
        $db->table('starttoo_push_outbox')->insertOrIgnore(['used_message_id' => $messageId, 'created_at' => now()]);
        $outboxId = (int) $db->table('starttoo_push_outbox')->where('used_message_id', $messageId)->value('id');
        $db->afterCommit(function () use ($outboxId) {
            try { \App\Jobs\QueueStarttooPush::dispatch($outboxId); }
            catch (\Throwable $e) { report($e); }
        });
    }

    private function broadcast(object $room, string $type, int $messageId, ?int $reader): void
    {
        $users = [(int) $room->seller_id, (int) $room->buyer_id];
        $roomId = (int) $room->id;
        $this->db()->afterCommit(function () use ($users, $roomId, $type, $messageId, $reader) {
            try { event(new \App\Events\StarttooUsedChatChanged($users, $roomId, $type, $messageId, $reader)); }
            catch (\Throwable $e) { report($e); }
        });
    }

    private function limit(string $what, int $viewer, int $perMinute): void
    {
        $key = "starttoo-used-{$what}:{$viewer}";
        if (RateLimiter::tooManyAttempts($key, $perMinute)) $this->fail(429, 'USED_CHAT_RATE_LIMITED', '잠시 후 다시 시도해주세요.');
        RateLimiter::hit($key, 60);
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
