<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 3 상담·채팅(3-01~3-03, 3-06, 3-07).
 * - 고객-작가 한 쌍당 상담방 하나. 종료 없이 이어서 대화한다.
 * - 이미 방이 있으면 새 상담을 만들지 않고, 요청서를 그 방에 이어서 올린다(append).
 * - 일반 1:1 채팅은 없다. 방은 상담 요청으로만 생긴다(이후 예약도 같은 방).
 * - 서버 설정(consultation_enabled)이 꺼지면 상담 시작·메시지 전송을 막는다. 조회는 허용.
 */
class Consultations
{
    public const SIZES = ['S', 'M', 'L'];
    /** 아티스트가 종료할 수 있는(진행 중) 상태 */
    public const OPEN = ['requested', 'consulting', 'quoted'];
    /** 새 요청서를 막는(아직 끝나지 않은) 상태. 예약 이후는 Phase 4에서 완료·취소로 닫힌다. */
    public const ACTIVE = ['requested', 'consulting', 'quoted', 'booked'];
    public const CLOSE_REASONS = [
        'schedule' => '일정이 맞지 않아요',
        'budget' => '예산이 맞지 않아요',
        'other_artist' => '다른 아티스트와 진행해요',
        'inquiry_done' => '문의만 하고 마쳤어요',
        'other' => '기타',
    ];
    private const PAGE = 30;
    private const UNREAD_CAP = 99;

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function enabled(): bool
    {
        return (bool) config('starttoo.consultation_enabled', true);
    }

    // ── 시작 ─────────────────────────────────────

    /** 3-01 진입 전 확인: 상담 가능 여부와 기존 방. */
    public function availability(int $viewer, int $artist): array
    {
        $reason = $this->blockReason($viewer, $artist);
        $room = $this->db()->table('starttoo_consultations')->where('customer_id', $viewer)->where('artist_id', $artist)->first();
        // consultation_id: 대화방(있으면 채팅 이어가기) · active_case: 진행 중인 건이 있어 새 요청서는 그 건에 덧붙는다
        return ['enabled' => $this->enabled(), 'can_request' => $reason === null, 'reason' => $reason,
            'consultation_id' => $room ? (int) $room->id : null, 'active_case' => $room && $this->activeCase($room) !== null];
    }

    /** 새 요청을 받을 수 없는 이유 코드. 없으면 null. */
    private function blockReason(int $viewer, int $artist): ?string
    {
        if (!$this->enabled()) return 'CONSULTATION_DISABLED';
        if ($viewer === $artist) return 'CONSULTATION_SELF';
        $owner = $this->db()->table('starttoo_users')->where('id', $artist)->first(['status', 'artist_status', 'moderation_hidden']);
        if (!$owner || $owner->status !== 'active' || $owner->artist_status !== 'approved' || $owner->moderation_hidden) return 'ARTIST_UNAVAILABLE';
        if (app(Blocks::class)->between($viewer, $artist)) return 'ARTIST_UNAVAILABLE';
        $status = $this->db()->table('starttoo_shops')->where('user_id', $artist)->value('consult_status');
        if ($status !== 'open') return 'CONSULT_CLOSED';
        return null;
    }

    /**
     * 3-01 상담 요청서 보내기. 방이 있으면 append=true일 때만 그 방에 이어서 올린다.
     * client_id가 같으면 다시 보내도 같은 결과를 돌려준다.
     */
    public function start(int $viewer, array $input): array
    {
        $parts = array_column(app(Artworks::class)->options()['body_parts'], 'id');
        $v = Validator::make($input, [
            'artist_id' => ['required', 'integer', 'min:1'],
            'client_id' => ['required', 'uuid'],
            'artwork_id' => ['nullable', 'uuid'],
            // 필수: 부위·크기·참고(작품 또는 이미지 1장 이상)
            'body_part' => ['required', Rule::in($parts)],
            'size' => ['required', Rule::in(self::SIZES)],
            'budget' => ['nullable', 'string', 'max:40'],
            'preferred_time' => ['nullable', 'string', 'max:40'],
            'memo' => ['nullable', 'string', 'max:1000'],
            'media_ids' => ['sometimes', 'array', 'max:5'],
            'media_ids.*' => ['uuid', 'distinct'],
            // 가상 피팅 결과 첨부(FIT-07 「상담에 첨부」). 참고 이미지 1장으로 센다.
            'fit_result_id' => ['nullable', 'uuid'],
            'append' => ['sometimes', 'boolean'],
        ]);
        if ($v->fails()) $this->fail(422, 'INVALID_CONSULTATION', '상담 요청 내용을 확인해주세요.');
        $in = $v->validated();
        $artist = (int) $in['artist_id'];
        if (empty($in['artwork_id']) && empty($in['media_ids']) && empty($in['fit_result_id'])) {
            $this->fail(422, 'INVALID_CONSULTATION', '참고 작품이나 참고 이미지를 1장 이상 넣어주세요.');
        }
        // 같은 전송 키로 이미 만든 요청이면 그대로 돌려준다(응답 유실 후 재시도).
        $room = $this->db()->table('starttoo_consultations')->where('customer_id', $viewer)->where('artist_id', $artist)->first();
        if ($room) {
            $done = $this->db()->table('starttoo_messages')->where('consultation_id', $room->id)->where('sender_id', $viewer)
                ->where('client_id', $in['client_id'])->first();
            if ($done) return ['consultation' => $this->summary($viewer, (int) $room->id), 'message' => $this->format($done, $viewer)];
        }
        if ($reason = $this->blockReason($viewer, $artist)) $this->fail(403, $reason, $this->reasonMessage($reason));
        $this->limit('start', $viewer);
        // 진행 중인 상담 건이 있으면 새 건을 만들지 않고, 그 건에 요청서를 덧붙일지 묻는다.
        // 종료·완료된 건만 있으면 같은 대화방에 새 건을 연다.
        if ($room && empty($in['append']) && $this->activeCase($room)) $this->caseExists($room);
        if (!empty($in['artwork_id']) && !$this->visibleArtwork($viewer, $in['artwork_id'])) {
            $this->fail(422, 'INVALID_CONSULTATION', '참고 작품을 확인할 수 없어요. 다시 선택해주세요.');
        }
        // 도안 상담: 예산 · 희망 시기 · 요청 내용 · 참고 이미지까지 모두 필수
        if (!empty($in['artwork_id']) && $this->db()->table('starttoo_artworks')->where('id', $in['artwork_id'])->value('kind') === 'design') {
            foreach (['budget' => '예산을', 'preferred_time' => '희망 시기를', 'memo' => '요청 내용을'] as $field => $label) {
                if (trim((string) ($in[$field] ?? '')) === '') $this->fail(422, 'INVALID_CONSULTATION', "도안 상담은 {$label} 꼭 적어주세요.");
            }
            if (empty($in['media_ids']) && empty($in['fit_result_id'])) $this->fail(422, 'INVALID_CONSULTATION', '도안 상담은 참고 이미지를 1장 이상 넣어주세요.');
        }
        $id = $this->db()->transaction(function () use ($viewer, $artist, $in) {
            $now = now();
            $this->db()->table('starttoo_consultations')->insertOrIgnore([
                'customer_id' => $viewer, 'artist_id' => $artist, 'status' => 'requested', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $room = $this->db()->table('starttoo_consultations')->where('customer_id', $viewer)->where('artist_id', $artist)->lockForUpdate()->first();
            // 동시에 두 번 눌러도 append가 아니면 진행 중인 건은 하나만 생긴다.
            $case = $this->activeCase($room, true);
            if ($case && empty($in['append'])) $this->caseExists($room);
            if (!$case) {
                $caseId = $this->db()->table('starttoo_consultation_cases')->insertGetId([
                    'consultation_id' => $room->id, 'customer_id' => $room->customer_id, 'artist_id' => $room->artist_id,
                    'status' => 'requested', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->db()->table('starttoo_consultations')->where('id', $room->id)->update(['current_case_id' => $caseId, 'status' => 'requested']);
                $room->current_case_id = $caseId;
                $room->status = 'requested';
                // 7일 안에 이 작가 광고를 누르고 들어온 상담이면 광고 성과(상담 요청)로 센다
                try { app(ArtistAds::class)->lead((int) $room->customer_id, (int) $room->artist_id, (int) $caseId); }
                catch (\Throwable $e) { report($e); }
            } else {
                $caseId = (int) $case->id;
            }
            $paths = app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'] ?? []));
            if (!empty($in['fit_result_id'])) array_unshift($paths, app(Fittings::class)->claimForConsult($viewer, $in['fit_result_id']));
            $requestId = $this->db()->table('starttoo_consultation_requests')->insertGetId([
                'consultation_id' => $room->id, 'case_id' => $caseId, 'artwork_id' => $in['artwork_id'] ?? null, 'body_part' => $in['body_part'] ?? null,
                'size' => $in['size'] ?? null, 'budget' => ($in['budget'] ?? '') ?: null, 'preferred_time' => ($in['preferred_time'] ?? '') ?: null,
                'memo' => ($in['memo'] ?? '') ?: null, 'created_at' => $now,
            ]);
            $messageId = $this->insertMessage($room, $viewer, $in['client_id'], 'request', null,
                ['request_id' => $requestId, 'case_id' => $caseId, 'images' => array_values($paths)]);
            return [$room->id, $messageId];
        }, 3);
        [$roomId, $messageId] = $id;
        return ['consultation' => $this->summary($viewer, (int) $roomId),
            'message' => $this->format($this->db()->table('starttoo_messages')->where('id', $messageId)->first(), $viewer)];
    }

    /**
     * F17 오픈견적 반응(「이 견적으로 예약」 · 「문의하기」): 그 작가와의 대화방을 열고(있으면 그 방) 요청서와 견적을 붙인다.
     * 견적은 방의 최신 견적이 되고, 방에 있던 이전 유효 견적은 대체(superseded) 처리한다(Q6).
     * 진행 중인 건이 상담 단계(OPEN)면 그 건에 붙이고, 예약 중이면 막는다. 호출부 트랜잭션 안에서 부른다.
     * $req: open_request_id · body_part · size · budget · preferred_time · memo · images
     * $q: subject · items · total · deposit · duration · cancel_terms · deposit_method · deposit_method_note · valid_until · memo
     * @return array{consultation_id:int, case_id:int, quote_id:int}
     */
    public function attachOpenQuote(int $customer, int $artist, array $req, array $q): array
    {
        // 작가가 먼저 견적을 보냈으므로 상담 접수 상태(consult_status)는 보지 않는다
        $reason = $this->blockReason($customer, $artist);
        if ($reason !== null && $reason !== 'CONSULT_CLOSED') $this->fail(403, $reason, $this->reasonMessage($reason));
        $now = now();
        $this->db()->table('starttoo_consultations')->insertOrIgnore([
            'customer_id' => $customer, 'artist_id' => $artist, 'status' => 'requested', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $room = $this->db()->table('starttoo_consultations')->where('customer_id', $customer)->where('artist_id', $artist)->lockForUpdate()->first();
        $case = $this->activeCase($room, true);
        if ($case && !in_array($case->status, self::OPEN, true)) {
            throw new HttpResponseException(response()->json(['code' => 'OPEN_QUOTE_ROOM_BUSY',
                'message' => '이 작가와 진행 중인 예약이 있어요. 채팅에서 이어가 주세요.', 'consultation_id' => (int) $room->id], 409));
        }
        if ($this->db()->table('starttoo_quotes as q')->join('starttoo_rsv_reservations as r', 'r.id', '=', 'q.reservation_id')
            ->where('q.consultation_id', $room->id)->whereNull('q.superseded_at')
            ->whereNotIn('r.status', ReservationStates::TERMINAL)->exists()) {
            $this->fail(409, 'QUOTE_RESERVED', '이 작가와 결제가 진행 중인 견적이 있어요. 채팅에서 이어가 주세요.');
        }
        if (!$case) {
            $caseId = $this->db()->table('starttoo_consultation_cases')->insertGetId([
                'consultation_id' => $room->id, 'customer_id' => $customer, 'artist_id' => $artist,
                'status' => 'requested', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db()->table('starttoo_consultations')->where('id', $room->id)->update(['current_case_id' => $caseId, 'status' => 'requested']);
            $room->current_case_id = $caseId;
            $room->status = 'requested';
        } else {
            $caseId = (int) $case->id;
        }
        $requestId = $this->db()->table('starttoo_consultation_requests')->insertGetId([
            'consultation_id' => $room->id, 'case_id' => $caseId, 'open_request_id' => $req['open_request_id'],
            'body_part' => $req['body_part'], 'size' => $req['size'], 'budget' => $req['budget'] ?: null,
            'preferred_time' => $req['preferred_time'] ?: null, 'memo' => $req['memo'] ?: null, 'created_at' => $now,
        ]);
        $this->insertMessage($room, $customer, null, 'request', null,
            ['request_id' => $requestId, 'case_id' => $caseId, 'images' => array_values($req['images']), 'open_request_id' => $req['open_request_id']]);
        $version = (int) $this->db()->table('starttoo_quotes')->where('consultation_id', $room->id)->max('version') + 1;
        $this->db()->table('starttoo_quotes')->where('consultation_id', $room->id)->whereNull('superseded_at')->update(['superseded_at' => $now]);
        $quoteId = $this->db()->table('starttoo_quotes')->insertGetId([
            'consultation_id' => $room->id, 'case_id' => $caseId, 'version' => $version, 'subject' => $q['subject'],
            'items' => $q['items'], 'total' => $q['total'], 'deposit' => $q['deposit'], 'duration' => $q['duration'] ?: null,
            'includes' => null, 'memo' => $q['memo'] ?: null, 'cancel_terms' => $q['cancel_terms'],
            'deposit_method' => $q['deposit_method'], 'deposit_method_note' => $q['deposit_method_note'],
            'valid_until' => $q['valid_until'], 'created_at' => $now,
        ]);
        $this->insertMessage($room, $artist, null, 'quote', null, ['quote_id' => $quoteId, 'case_id' => $caseId, 'open_request_id' => $req['open_request_id']]);
        $this->setCaseStatus($room, 'quoted');
        return ['consultation_id' => (int) $room->id, 'case_id' => $caseId, 'quote_id' => (int) $quoteId];
    }

    // ── 메시지 ───────────────────────────────────

    /** 3-03 메시지 보내기. client_id가 같으면 한 건만 저장하고 같은 메시지를 돌려준다. */
    public function send(int $viewer, int $id, array $input): array
    {
        $v = Validator::make($input, [
            'client_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['text', 'image', 'artwork'])],
            'body' => ['nullable', 'string', 'max:2000'],
            'media_ids' => ['sometimes', 'array', 'max:5'],
            'media_ids.*' => ['uuid', 'distinct'],
            'artwork_id' => ['nullable', 'uuid'],
            // 견적 수정 요청 등: 이 방의 견적을 메시지에 첨부
            'quote_id' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($v->fails()) $this->fail(422, 'INVALID_MESSAGE', '메시지를 확인해주세요.');
        // 검색 · 태그 관리: 금칙어가 든 메시지는 보내지 않는다
        app(SearchWords::class)->assertClean(['메시지' => $input['body'] ?? null]);
        $in = $v->validated();
        $room = $this->room($viewer, $id);
        $done = $this->db()->table('starttoo_messages')->where('consultation_id', $room->id)->where('sender_id', $viewer)
            ->where('client_id', $in['client_id'])->first();
        if ($done) return $this->format($done, $viewer);
        $this->assertCanSend($viewer, $room);
        $this->limit('message', $viewer);
        $body = trim((string) ($in['body'] ?? ''));
        if ($in['kind'] === 'text' && $body === '') $this->fail(422, 'INVALID_MESSAGE', '메시지를 입력해주세요.');
        if ($in['kind'] === 'image' && empty($in['media_ids'])) $this->fail(422, 'INVALID_MESSAGE', '보낼 사진을 선택해주세요.');
        if ($in['kind'] === 'artwork' && (empty($in['artwork_id']) || !$this->visibleArtwork($viewer, $in['artwork_id']))) {
            $this->fail(422, 'INVALID_MESSAGE', '보낼 작품을 확인할 수 없어요.');
        }
        if (!empty($in['quote_id']) && !$this->db()->table('starttoo_quotes')->where('id', $in['quote_id'])->where('consultation_id', $room->id)->exists()) {
            $this->fail(422, 'INVALID_MESSAGE', '첨부한 견적을 찾을 수 없어요.');
        }
        $messageId = $this->db()->transaction(function () use ($viewer, $room, $in, $body) {
            $locked = $this->db()->table('starttoo_consultations')->where('id', $room->id)->lockForUpdate()->first();
            $payload = match ($in['kind']) {
                'image' => ['images' => array_values(app(ArtworkUploads::class)->claim($viewer, array_values($in['media_ids'])))],
                'artwork' => ['artwork_id' => $in['artwork_id']],
                default => null,
            };
            if (!empty($in['quote_id'])) $payload = [...($payload ?? []), 'quote_id' => (int) $in['quote_id']];
            $messageId = $this->insertMessage($locked, $viewer, $in['client_id'], $in['kind'], $body ?: null, $payload);
            // 연락처 · 계좌 · 외부 메신저 감지(F08): 메시지는 그대로 보내고 양쪽에 안내 · 감지 기록 · 3회면 운영 큐
            if ($body !== '') app(ChatContactGuard::class)->inspect($locked, $messageId, $viewer, $body);
            // 작가가 처음 답하면 현재 건이 「상담 중」
            if ((int) $locked->artist_id === $viewer && $locked->status === 'requested') $this->setCaseStatus($locked, 'consulting');
            return $messageId;
        }, 3);
        return $this->format($this->db()->table('starttoo_messages')->where('id', $messageId)->first(), $viewer);
    }

    /**
     * 3-03 메시지 페이지. before: 과거(위로 스크롤), after: 놓친 메시지 복구(소켓 재연결).
     * 결과는 항상 오래된 순.
     */
    public function messages(int $viewer, int $id, array $input): array
    {
        if (Validator::make($input, ['before' => ['nullable', 'integer', 'min:1'], 'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100']])->fails()) $this->fail(422, 'INVALID_MESSAGE_QUERY', '메시지를 다시 불러와주세요.');
        $room = $this->room($viewer, $id);
        $limit = (int) ($input['limit'] ?? self::PAGE);
        $q = $this->db()->table('starttoo_messages')->where('consultation_id', $room->id);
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
        $mine = (int) $room->customer_id === $viewer;
        return ['items' => $this->formatMany($rows, $viewer), 'has_more' => $more,
            // 상대가 읽은 위치: 내 메시지 「읽음」 표시
            'other_last_read_id' => (int) ($mine ? $room->artist_last_read_id : $room->customer_last_read_id),
            'consultation' => $this->summary($viewer, (int) $room->id)];
    }

    /** 읽음 위치는 앞으로만 이동한다. */
    public function read(int $viewer, int $id, array $input): array
    {
        if (Validator::make($input, ['message_id' => ['required', 'integer', 'min:1']])->fails()) {
            $this->fail(422, 'INVALID_MESSAGE_QUERY', '읽음 위치를 확인해주세요.');
        }
        $room = $this->room($viewer, $id);
        $column = (int) $room->customer_id === $viewer ? 'customer_last_read_id' : 'artist_last_read_id';
        $target = min((int) $input['message_id'], (int) ($room->last_message_id ?? 0));
        $moved = $this->db()->table('starttoo_consultations')->where('id', $room->id)->where($column, '<', $target)->update([$column => $target]);
        // 상대의 「읽음」 표시와 내 다른 기기의 배지를 맞춘다.
        if ($moved) {
            try { event(new \App\Events\StarttooConsultationChanged([(int) $room->customer_id, (int) $room->artist_id], (int) $room->id, 'read', $target, $viewer)); }
            catch (\Throwable $e) { report($e); }
        }
        return ['last_read_id' => (int) $this->db()->table('starttoo_consultations')->where('id', $room->id)->value($column),
            'unread_total' => $this->unreadTotal($viewer)];
    }

    // ── 목록 ─────────────────────────────────────

    /**
     * 3-02 채팅 목록 · 3-06 회원 상담 관리 · 3-07 스튜디오 상담 관리.
     * role: all(내가 고객이거나 작가) · customer · artist / status 필터 / 최신 메시지 순 커서.
     */
    public function list(int $viewer, array $input): array
    {
        if (Validator::make($input, ['role' => ['nullable', Rule::in(['all', 'customer', 'artist'])],
            'status' => ['nullable', Rule::in(['all', 'requested', 'consulting', 'quoted', 'booked', 'unread', 'ongoing', 'ended'])],
            'cursor' => ['nullable', 'string', 'max:200']])->fails()) $this->fail(422, 'INVALID_MESSAGE_QUERY', '목록 조건을 확인해주세요.');
        $role = $input['role'] ?? 'all';
        $q = $this->baseList($viewer, $role);
        $status = $input['status'] ?? 'all';
        $this->applyStatus($q, $viewer, $status);
        if (!empty($input['cursor'])) {
            [$at, $cid] = array_pad(explode('|', base64_decode($input['cursor'], true) ?: ''), 2, null);
            if (!$at || !ctype_digit((string) $cid)) $this->fail(422, 'INVALID_MESSAGE_QUERY', '목록을 다시 불러와주세요.');
            $q->where(fn ($w) => $w->where('c.last_message_at', '<', $at)->orWhere(fn ($s) => $s->where('c.last_message_at', $at)->where('c.id', '<', (int) $cid)));
        }
        $rows = $q->orderByDesc('c.last_message_at')->orderByDesc('c.id')->limit(21)->get(['c.*']);
        $page = $rows->take(20);
        $last = $page->last();
        // 방 태그: 방 대표 예약(채팅방 상단 바와 같은 기준), 페이지 묶음으로 한 번에
        $pinned = app(Bookings::class)->pinnedForRooms($viewer, $page->pluck('id')->map(fn ($v) => (int) $v)->all());
        return ['items' => $page->map(fn ($r) => $this->summaryRow($viewer, $r) + ['booking' => $pinned[(int) $r->id] ?? null])->values()->all(),
            'next_cursor' => $rows->count() > 20 ? base64_encode($last->last_message_at.'|'.$last->id) : null,
            'unread_total' => $this->unreadTotal($viewer)];
    }

    /** 내가 참여한 방(role) 중 차단 관계가 아닌 방. */
    private function baseList(int $viewer, string $role)
    {
        $q = $this->db()->table('starttoo_consultations as c');
        $q->where(function ($w) use ($viewer, $role) {
            if ($role !== 'artist') $w->orWhere('c.customer_id', $viewer);
            if ($role !== 'customer') $w->orWhere('c.artist_id', $viewer);
        });
        // 차단한·차단당한 상대와의 방은 목록에서 숨긴다.
        $q->whereNotExists(fn ($b) => $b->selectRaw('1')->from('starttoo_user_blocks as sb')->where(function ($w) use ($viewer) {
            $w->where(fn ($x) => $x->where('sb.user_id', $viewer)->whereRaw('sb.blocked_user_id = CASE WHEN c.customer_id = ? THEN c.artist_id ELSE c.customer_id END', [$viewer]))
                ->orWhere(fn ($x) => $x->where('sb.blocked_user_id', $viewer)->whereRaw('sb.user_id = CASE WHEN c.customer_id = ? THEN c.artist_id ELSE c.customer_id END', [$viewer]));
        }));
        return $q;
    }

    private function applyStatus($q, int $viewer, string $status): void
    {
        if ($status === 'unread') {
            $q->whereRaw('c.last_message_id > CASE WHEN c.customer_id = ? THEN c.customer_last_read_id ELSE c.artist_last_read_id END', [$viewer]);
            return;
        }
        if ($status === 'all') return;
        $otherActive = fn ($b) => $b->selectRaw('1')->from('starttoo_users as ou')->where('ou.status', 'active')
            ->whereRaw('ou.id = CASE WHEN c.customer_id = ? THEN c.artist_id ELSE c.customer_id END', [$viewer]);
        if ($status === 'ended') {
            $q->whereNotExists($otherActive);
            return;
        }
        $q->whereExists($otherActive);
        if ($status === 'ongoing') $q->whereIn('c.status', ['requested', 'consulting', 'quoted']);
        else $q->where('c.status', $status);
    }

    public function detail(int $viewer, int $id): array
    {
        $room = $this->room($viewer, $id);
        return $this->summary($viewer, (int) $room->id);
    }

    /** 하단 채팅 탭 배지: 안 읽은 메시지 수(최대 999). 내가 보낸 것은 세지 않는다. */
    public function unreadTotal(int $viewer): int
    {
        $count = $this->db()->table('starttoo_messages as m')->join('starttoo_consultations as c', 'c.id', '=', 'm.consultation_id')
            ->where(fn ($w) => $w->where(fn ($x) => $x->where('c.customer_id', $viewer)->whereColumn('m.id', '>', 'c.customer_last_read_id'))
                ->orWhere(fn ($x) => $x->where('c.artist_id', $viewer)->whereColumn('m.id', '>', 'c.artist_last_read_id')))
            ->where(fn ($w) => $w->whereNull('m.sender_id')->orWhere('m.sender_id', '<>', $viewer))
            ->whereNotExists(fn ($b) => $b->selectRaw('1')->from('starttoo_user_blocks as sb')
                ->where(fn ($w) => $w->where(fn ($x) => $x->where('sb.user_id', $viewer)->whereIn('sb.blocked_user_id', [$this->db()->raw('c.customer_id'), $this->db()->raw('c.artist_id')]))
                    ->orWhere(fn ($x) => $x->where('sb.blocked_user_id', $viewer)->whereIn('sb.user_id', [$this->db()->raw('c.customer_id'), $this->db()->raw('c.artist_id')]))))
            ->limit(1000)->count();
        return min($count, 999);
    }

    // ── 내부 ─────────────────────────────────────

    /** 참여자만 방을 볼 수 있다. 아니면 404(방 존재 여부를 드러내지 않는다). */
    public function room(int $viewer, int $id): object
    {
        $room = $this->db()->table('starttoo_consultations')->where('id', $id)
            ->where(fn ($w) => $w->where('customer_id', $viewer)->orWhere('artist_id', $viewer))->first();
        if (!$room) $this->fail(404, 'CONSULTATION_NOT_FOUND', '대화를 찾을 수 없어요.');
        return $room;
    }

    public function assertCanSend(int $viewer, object $room): void
    {
        if (!$this->enabled()) $this->fail(403, 'CONSULTATION_DISABLED', $this->reasonMessage('CONSULTATION_DISABLED'));
        $other = (int) $room->customer_id === $viewer ? (int) $room->artist_id : (int) $room->customer_id;
        if (app(Blocks::class)->between($viewer, $other)) $this->fail(403, 'CONVERSATION_BLOCKED', '차단한 회원과는 메시지를 주고받을 수 없어요.');
        $status = $this->db()->table('starttoo_users')->where('id', $other)->value('status');
        if ($status !== 'active') $this->fail(403, 'CONVERSATION_UNAVAILABLE', '대화 상대가 메시지를 받을 수 없는 상태예요.');
        // 종료·완료된 상담: 고객이 새 요청서를 보내 새 건이 열릴 때까지 양쪽 모두 보낼 수 없다.
        if ($room->status === 'closed') $this->fail(403, 'CONSULTATION_CLOSED', '종료된 상담이에요. 새 상담 요청서를 보내면 다시 대화할 수 있어요.');
        if ($room->status === 'completed') $this->fail(403, 'CONSULTATION_COMPLETED', '완료된 상담이에요. 새 상담 요청서를 보내면 다시 대화할 수 있어요.');
    }

    private function insertMessage(object $room, ?int $sender, ?string $clientId, string $kind, ?string $body, ?array $payload): int
    {
        $now = now();
        $id = $this->db()->table('starttoo_messages')->insertGetId([
            'consultation_id' => $room->id, 'sender_id' => $sender, 'client_id' => $clientId, 'kind' => $kind,
            'body' => $body, 'payload' => $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $update = ['last_message_id' => $id, 'last_message_at' => $now, 'updated_at' => $now];
        // 보낸 사람은 자기 메시지까지 읽은 것으로 본다.
        if ($sender !== null) $update[(int) $room->customer_id === $sender ? 'customer_last_read_id' : 'artist_last_read_id'] = $id;
        $this->db()->table('starttoo_consultations')->where('id', $room->id)->update($update);
        // 진행 중인 건은 대화가 오갈 때마다 관리 목록 위로 올라간다.
        if (!empty($room->current_case_id)) {
            $this->db()->table('starttoo_consultation_cases')->where('id', $room->current_case_id)->whereIn('status', self::ACTIVE)->update(['updated_at' => $now]);
        }
        $this->notify($room, $id, $sender);
        return $id;
    }

    /**
     * 커밋 후: 두 참여자 개인 채널에 변경 알림, 받는 사람에게 푸시(채팅 설정·읽음 여부는 발송 직전에 다시 확인).
     * 실시간·푸시 실패가 메시지 저장을 실패시키지 않는다.
     */
    private function notify(object $room, int $messageId, ?int $sender): void
    {
        $users = [(int) $room->customer_id, (int) $room->artist_id];
        $roomId = (int) $room->id;
        $this->db()->afterCommit(function () use ($users, $roomId, $messageId) {
            try { event(new \App\Events\StarttooConsultationChanged($users, $roomId, 'message', $messageId)); }
            catch (\Throwable $e) { report($e); }
        });
        if (!config('starttoo.push_enabled') || $sender === null) return;
        $this->db()->table('starttoo_push_outbox')->insertOrIgnore(['message_id' => $messageId, 'created_at' => now()]);
        $outboxId = (int) $this->db()->table('starttoo_push_outbox')->where('message_id', $messageId)->value('id');
        $this->db()->afterCommit(function () use ($outboxId) {
            try { \App\Jobs\QueueStarttooPush::dispatch($outboxId); }
            catch (\Throwable $e) { report($e); }
        });
    }

    // ── 견적 (P3-4) ──────────────────────────────

    public const QUOTE_DAYS = [3, 7, 14];

    /** 기존 방식 견적의 예약금 받는 방법(other 는 작가가 적은 문구를 그대로 보여 준다) */
    public const DEPOSIT_METHODS = ['transfer' => '계좌이체(작가 본인 명의)', 'onsite' => '현장 결제', 'other' => '기타'];

    public static function depositMethodLabel(?string $method, ?string $note): ?string
    {
        if (!$method) return null;
        return $method === 'other' ? ($note ?: self::DEPOSIT_METHODS['other']) : (self::DEPOSIT_METHODS[$method] ?? null);
    }

    /**
     * 작가가 견적을 보낸다. 새 버전을 내면 이전 버전은 대체된다. 채팅에 견적 카드 메시지로 올라간다.
     * client_id가 같으면 다시 보내도 한 건만 만든다.
     */
    public function quote(int $viewer, int $id, array $input): array
    {
        $v = Validator::make($input, [
            'client_id' => ['required', 'uuid'],
            'subject' => ['required', 'string', 'min:1', 'max:100'],
            // 결제 예약 견적은 금액 항목을 서버가 결제 방식별로 만든다(정찰 총액 · 박스 작품 금액 · 타임제 단가 × 시간 · 리터치 금액)
            'items' => ['required_without:pay_type', 'array', 'min:1', 'max:10'],
            'items.*.label' => ['required', 'string', 'min:1', 'max:30'],
            'items.*.amount' => ['required', 'integer', 'min:0', 'max:100000000'],
            // 결제 예약 견적(기획안 F02, 2026-12-10~): pay_type 이 있으면 작가가 일시를 정하고, 예약금은 비율로 계산한다.
            'pay_type' => ['nullable', Rule::in(Reservations::QUOTE_PAY_TYPES)],
            'amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'deposit_pct' => ['required_with:pay_type', 'integer', 'min:0', 'max:100'],
            'starts_at' => ['required_with:pay_type', 'date'],
            'duration_minutes' => ['required_with:pay_type', 'integer', 'min:10', 'max:720'],
            // Phase 3: 박스페이 예상 회차 · 타임제 시간당 단가 · 리터치 원래 시술
            'planned_sessions' => ['nullable', 'integer', 'min:1', 'max:50'],
            'hourly_rate' => ['nullable', 'integer', 'min:1000', 'max:10000000'],
            'parent_reservation_id' => ['nullable', 'integer', 'min:1'],
            'deposit' => ['required_without:pay_type', 'integer', 'min:0'],
            'valid_days' => ['required_without:pay_type', 'integer', Rule::in(self::QUOTE_DAYS)],
            'duration' => ['nullable', 'string', 'max:40'],
            'includes' => ['nullable', 'string', 'max:300'],
            'memo' => ['nullable', 'string', 'max:500'],
            // 기존 방식(직접 거래) 견적은 취소 · 환불 기준이 필수(서비스 약관 제19조의5). 결제 예약 견적은 규칙값 표를 쓴다
            'cancel_terms' => ['nullable', 'string', 'max:500'],
            // 기존 방식 견적은 예약금 받는 방법도 필수(서비스 약관 제19조의3 제2항 · 작가 약관 제2조의2 제4항)
            'deposit_method' => ['nullable', Rule::in(array_keys(self::DEPOSIT_METHODS))],
            'deposit_method_note' => ['nullable', 'string', 'max:100'],
        ]);
        if ($v->fails()) $this->fail(422, 'INVALID_QUOTE', '견적 내용을 확인해주세요.');
        $in = $v->validated();
        $in['cancel_terms'] = trim((string) ($in['cancel_terms'] ?? '')) ?: null;
        $in['deposit_method_note'] = trim((string) ($in['deposit_method_note'] ?? '')) ?: null;
        if (empty($in['pay_type']) && $in['cancel_terms'] === null) {
            $this->fail(422, 'QUOTE_CANCEL_TERMS_REQUIRED', '취소 · 환불 기준을 적어주세요. 앱을 최신 버전으로 업데이트해 주세요.');
        }
        if (empty($in['pay_type']) && (empty($in['deposit_method']) || ($in['deposit_method'] === 'other' && $in['deposit_method_note'] === null))) {
            $this->fail(422, 'QUOTE_DEPOSIT_METHOD_REQUIRED', '예약금 받는 방법을 골라주세요. 앱을 최신 버전으로 업데이트해 주세요.');
        }
        if (($in['deposit_method'] ?? null) !== 'other') $in['deposit_method_note'] = null;
        $room = $this->room($viewer, $id);
        if ((int) $room->artist_id !== $viewer) $this->fail(403, 'QUOTE_ARTIST_ONLY', '상담 받은 아티스트만 견적을 보낼 수 있어요.');
        $done = $this->db()->table('starttoo_messages')->where('consultation_id', $room->id)->where('sender_id', $viewer)
            ->where('client_id', $in['client_id'])->first();
        if ($done) return $this->format($done, $viewer);
        $this->assertCanSend($viewer, $room);
        // 자격 철회 소명 기간에는 어떤 견적도 새로 보낼 수 없다(작가 약관 제23조 제2항). 상담 채팅은 그대로 쓸 수 있다
        if (app(ArtistApplications::class)->revokePending($viewer)) {
            $this->fail(409, 'ARTIST_REVOKE_PENDING', '자격 철회 소명 기간에는 새 견적을 보낼 수 없어요. MY › 1:1 문의로 소명해 주세요.');
        }
        $this->limit('quote', $viewer);
        // 앱 결제를 끈 동안에는 결제 예약 견적을 받지 않는다(기존 방식 견적만, Reservations::paymentsEnabled)
        if (!empty($in['pay_type'])) app(Reservations::class)->assertPaymentsEnabled();
        // 결제 예약 견적이면 결제 방식별 금액 · 예약금 · 시간대 · 유효기간(24시간)을 규칙값으로 계산한다
        $plan = !empty($in['pay_type']) ? app(Reservations::class)->planQuote($viewer, (int) $room->customer_id, $in) : null;
        $items = $plan ? $plan['items'] : array_map(fn ($i) => ['label' => trim($i['label']), 'amount' => (int) $i['amount']], $in['items']);
        $total = $plan ? $plan['total'] : array_sum(array_column($items, 'amount'));
        if ($total > 100000000) $this->fail(422, 'INVALID_QUOTE', '견적 총액이 너무 커요.');
        if (!$plan && $total < 1) $this->fail(422, 'INVALID_QUOTE', '견적 금액을 확인해주세요.');
        if ($plan) $in['deposit'] = $plan['deposit'];
        if ((int) $in['deposit'] > $total) $this->fail(422, 'INVALID_QUOTE_DEPOSIT', '예약금은 총액보다 클 수 없어요.');
        $messageId = $this->db()->transaction(function () use ($viewer, $room, $in, $items, $total, $plan) {
            $locked = $this->db()->table('starttoo_consultations')->where('id', $room->id)->lockForUpdate()->first();
            // 견적은 진행 중인 상담 건에만 보낼 수 있다.
            $case = $this->activeCase($locked, true);
            if (!$case || !in_array($case->status, self::OPEN, true)) {
                $this->fail(409, 'NO_OPEN_CONSULTATION', '진행 중인 상담이 없어요. 고객이 새 요청서를 보내면 견적을 보낼 수 있어요.');
            }
            $now = now();
            // 결제(가상계좌 입금 대기 포함)가 걸린 견적이 있으면 새 견적으로 바꿀 수 없다
            // (끝난 예약의 견적은 막지 않는다 — 완료 뒤 리터치 · 다음 작업 견적)
            if ($this->db()->table('starttoo_quotes as q')->join('starttoo_rsv_reservations as r', 'r.id', '=', 'q.reservation_id')
                ->where('q.consultation_id', $locked->id)->whereNull('q.superseded_at')
                ->whereNotIn('r.status', ReservationStates::TERMINAL)->exists()) {
                $this->fail(409, 'QUOTE_RESERVED', '결제가 진행 중인 견적이 있어 새 견적을 보낼 수 없어요.');
            }
            if ($plan) {
                // 같은 작가의 시간대 겹침은 작가 단위 잠금 안에서 확인한다(동시에 두 견적이 같은 시간을 잡지 못하게)
                $reservations = app(Reservations::class);
                $reservations->lockArtist($viewer);
                $current = $this->db()->table('starttoo_quotes')->where('consultation_id', $locked->id)->whereNull('superseded_at')->value('id');
                $reservations->assertSlotFree($viewer, $plan['starts_at'], $plan['ends_at'], $current ? (int) $current : null);
            }
            $version = (int) $this->db()->table('starttoo_quotes')->where('consultation_id', $locked->id)->max('version') + 1;
            // 이전 버전은 대체 처리(이력은 남긴다)
            $this->db()->table('starttoo_quotes')->where('consultation_id', $locked->id)->whereNull('superseded_at')->update(['superseded_at' => $now]);
            $quoteId = $this->db()->table('starttoo_quotes')->insertGetId([
                'consultation_id' => $locked->id, 'case_id' => $case->id, 'version' => $version, 'subject' => trim($in['subject']),
                'items' => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'total' => $total,
                'deposit' => (int) $in['deposit'], 'duration' => ($in['duration'] ?? '') ?: null,
                'includes' => ($in['includes'] ?? '') ?: null, 'memo' => ($in['memo'] ?? '') ?: null,
                'cancel_terms' => $plan ? null : $in['cancel_terms'],
                'deposit_method' => $plan ? null : $in['deposit_method'], 'deposit_method_note' => $plan ? null : $in['deposit_method_note'],
                // 기존 견적: 마지막 날 자정까지 유효. 결제 예약 견적: 보낸 뒤 24시간(규칙값)
                'valid_until' => $plan ? $plan['valid_until'] : $now->copy()->addDays((int) $in['valid_days'])->endOfDay(), 'created_at' => $now,
            ] + ($plan ? [
                'artist_id' => $viewer, 'customer_id' => (int) $locked->customer_id, 'pay_type' => $in['pay_type'],
                'deposit_pct' => $plan['deposit_pct'], 'starts_at' => $plan['starts_at'], 'ends_at' => $plan['ends_at'],
                'duration_minutes' => (int) $in['duration_minutes'],
            ] + $plan['extra'] : []));
            if ($plan) app(Timers::class)->schedule('quote_expire', 'quote', $quoteId, $plan['valid_until']);
            if ($plan && $in['pay_type'] === 'box') app(Reservations::class)->flagBoxOverlap($viewer, (int) $locked->customer_id, (int) $quoteId);
            // 마지막으로 보낸 취소 · 환불 기준 · 예약금 받는 방법을 상점 기본값으로(다음 견적 작성 때 불러온다)
            if (!$plan) app(Bookings::class)->rememberQuoteDefaults($viewer, [
                'cancel_terms' => $in['cancel_terms'], 'deposit_method' => $in['deposit_method'], 'deposit_method_note' => $in['deposit_method_note'],
            ]);
            $messageId = $this->insertMessage($locked, $viewer, $in['client_id'], 'quote', null, ['quote_id' => $quoteId, 'case_id' => (int) $case->id]);
            $this->setCaseStatus($locked, 'quoted');
            return $messageId;
        }, 3);
        return $this->format($this->db()->table('starttoo_messages')->where('id', $messageId)->first(), $viewer);
    }

    /** 3-05 견적 상세: 해당 버전 + 같은 방의 모든 버전 요약(최신 먼저). */
    public function quoteDetail(int $viewer, int $id, int $quoteId): array
    {
        $room = $this->room($viewer, $id);
        $quote = $this->db()->table('starttoo_quotes')->where('consultation_id', $room->id)->where('id', $quoteId)->first();
        if (!$quote) $this->fail(404, 'QUOTE_NOT_FOUND', '견적을 찾을 수 없어요.');
        $versions = $this->db()->table('starttoo_quotes')->where('consultation_id', $room->id)->orderByDesc('version')
            ->get(['id', 'version', 'total', 'created_at', 'superseded_at', 'valid_until']);
        return ['quote' => $this->quoteView($quote), 'consultation' => $this->summary($viewer, (int) $room->id),
            // 기존 방식 견적: 판매자(작가) 법정 표시와, 고객의 예약 요청 가능 여부
            // age_state: null 통과 · identity_required(앱이 본인인증을 연다) · underage. identity_provider 는 본인인증 창 종류
            'seller' => app(Reservations::class)->seller((int) $room->artist_id),
            'age_state' => (int) $room->customer_id === $viewer ? app(Bookings::class)->ageState($viewer) : null,
            'identity_provider' => app(IdentityVerifications::class)->provider(),
            // 예약 요청 때 받는 제3자 제공 동의 문구(처리방침 제4조 제2항)
            'privacy_provide' => app(Bookings::class)->privacyProvide(),
            'versions' => $versions->map(fn ($q) => ['id' => (int) $q->id, 'version' => (int) $q->version, 'total' => (int) $q->total,
                'state' => $this->quoteState($q), 'created_at' => $this->time($q->created_at)])->all()];
    }

    /** 가장 최근 견적(작가가 수정할 때 불러오기). 없으면 null. */
    public function latestQuote(int $viewer, int $id): ?array
    {
        $room = $this->room($viewer, $id);
        $quote = $this->db()->table('starttoo_quotes')->where('consultation_id', $room->id)->orderByDesc('version')->first();
        return $quote ? $this->quoteView($quote) : null;
    }

    /** active 유효 · expired 기간 지남 · superseded 새 버전으로 대체 */
    public function quoteState(object $q): string
    {
        // 결제 예약 견적: reserved 결제로 확정 · pending_deposit 가상계좌 입금 대기 · cancelled 작가 취소
        if (!empty($q->pay_type)) {
            if (!empty($q->reservation_id)) {
                $status = $this->db()->table('starttoo_rsv_reservations')->where('id', $q->reservation_id)->value('status');
                if (in_array($status, ReservationStates::CANCELLED, true)) return 'reservation_cancelled';
                return $status === 'awaiting_deposit' ? 'pending_deposit' : 'reserved';
            }
            if (!empty($q->cancelled_at)) return 'cancelled';
        }
        if ($q->superseded_at) return 'superseded';
        // 종료된 상담 건의 견적으로는 예약할 수 없다.
        if (!empty($q->case_id) && $this->db()->table('starttoo_consultation_cases')->where('id', $q->case_id)->value('status') === 'closed') return 'closed';
        return now()->greaterThan($q->valid_until) ? 'expired' : 'active';
    }

    private function quoteView(object $q): array
    {
        $latest = (int) $this->db()->table('starttoo_quotes')->where('consultation_id', $q->consultation_id)->max('id');
        return ['id' => (int) $q->id, 'version' => (int) $q->version, 'subject' => $q->subject,
            'items' => json_decode($q->items, true, 512, JSON_THROW_ON_ERROR), 'total' => (int) $q->total,
            'deposit' => (int) $q->deposit, 'balance' => (int) $q->total - (int) $q->deposit,
            'duration' => $q->duration, 'includes' => $q->includes, 'memo' => $q->memo,
            'cancel_terms' => $q->cancel_terms ?? null,
            'deposit_method' => $q->deposit_method ?? null, 'deposit_method_note' => $q->deposit_method_note ?? null,
            'deposit_method_label' => self::depositMethodLabel($q->deposit_method ?? null, $q->deposit_method_note ?? null),
            'valid_until' => $this->time($q->valid_until), 'state' => $this->quoteState($q),
            'latest_id' => $latest, 'created_at' => $this->time($q->created_at),
            // 결제 예약 견적(없으면 null — 기존 견적)
            'pay_type' => $q->pay_type ?? null, 'deposit_pct' => isset($q->deposit_pct) ? (int) $q->deposit_pct : null,
            'starts_at' => !empty($q->starts_at) ? $this->time($q->starts_at) : null,
            'ends_at' => !empty($q->ends_at) ? $this->time($q->ends_at) : null,
            'duration_minutes' => isset($q->duration_minutes) ? (int) $q->duration_minutes : null,
            // Phase 3: 결제 방식별 입력
            'planned_sessions' => !empty($q->planned_sessions) ? (int) $q->planned_sessions : null,
            'hourly_rate' => !empty($q->hourly_rate) ? (int) $q->hourly_rate : null,
            'est_minutes' => !empty($q->est_minutes) ? (int) $q->est_minutes : null,
            'parent_reservation_id' => !empty($q->parent_reservation_id) ? (int) $q->parent_reservation_id : null,
            'retouch_free_fee' => !empty($q->retouch_free_fee),
            'reservation_id' => !empty($q->reservation_id) ? (int) $q->reservation_id : null];
    }

    // ── 실시간 ───────────────────────────────────

    /** 앱이 접속할 Reverb 정보. 키가 없거나 방송이 꺼져 있으면 enabled=false(앱은 HTTP 조회로만 동작). */
    public function realtime(int $viewer, ?string $requestHost = null): array
    {
        $key = config('broadcasting.connections.reverb.key');
        $host = config('starttoo.realtime_host');
        // 컨테이너 내부 이름(chat-reverb처럼 점이 없음)은 휴대폰에서 찾을 수 없다.
        // 그 경우 앱이 API를 호출한 공개 도메인을 쓴다(같은 nginx 443의 /app/ 경로로 Reverb 연결).
        if ((!$host || !str_contains($host, '.')) && $requestHost && str_contains($requestHost, '.')) $host = $requestHost;
        $on = config('broadcasting.default') === 'reverb' && $key && $host && str_contains($host, '.');
        return ['enabled' => (bool) $on, 'key' => $on ? $key : null, 'host' => $on ? $host : null,
            'port' => (int) config('starttoo.realtime_port'), 'scheme' => config('starttoo.realtime_scheme'),
            'channel' => "private-starttoo.user.{$viewer}"];
    }

    /** 개인 채널 구독 서명(Pusher 프로토콜). 본인 채널만 서명한다. */
    public function authorizeChannel(int $viewer, array $input): array
    {
        if (Validator::make($input, ['socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/', 'max:64'],
            'channel_name' => ['required', 'string', 'max:100']])->fails()) $this->fail(422, 'INVALID_REALTIME', '실시간 연결 정보를 확인해주세요.');
        if ($input['channel_name'] !== "private-starttoo.user.{$viewer}") $this->fail(403, 'REALTIME_FORBIDDEN', '구독할 수 없는 채널이에요.');
        $key = config('broadcasting.connections.reverb.key');
        $secret = config('broadcasting.connections.reverb.secret');
        if (!$key || !$secret) $this->fail(503, 'REALTIME_UNAVAILABLE', '실시간 연결을 준비하고 있어요.');
        return ['auth' => $key.':'.hash_hmac('sha256', $input['socket_id'].':'.$input['channel_name'], $secret)];
    }

    private function visibleArtwork(int $viewer, string $artworkId): bool
    {
        return app(Artworks::class)->feedQuery($viewer, 'public')->where('a.id', $artworkId)->exists()
            || $this->db()->table('starttoo_artworks')->where('id', $artworkId)->where('user_id', $viewer)->exists();
    }

    private function reasonMessage(string $code): string
    {
        return match ($code) {
            'CONSULTATION_DISABLED' => '지금은 상담을 이용할 수 없어요. 잠시 후 다시 시도해주세요.',
            'CONSULTATION_SELF' => '본인에게는 상담을 요청할 수 없어요.',
            'CONSULT_CLOSED' => '이 아티스트는 지금 새 상담을 받지 않아요.',
            default => '상담을 요청할 수 없는 아티스트예요.',
        };
    }

    public function summary(int $viewer, int $id): array
    {
        return $this->summaryRow($viewer, $this->db()->table('starttoo_consultations')->where('id', $id)->first());
    }

    private function summaryRow(int $viewer, object $r): array
    {
        $asCustomer = (int) $r->customer_id === $viewer;
        $otherId = $asCustomer ? (int) $r->artist_id : (int) $r->customer_id;
        $other = $this->db()->table('starttoo_users')->where('id', $otherId)->first(['id', 'nickname', 'avatar_path', 'status']);
        $shop = $this->db()->table('starttoo_shops')->where('user_id', $r->artist_id)->first(['studio_name', 'consult_status']);
        $myRead = (int) ($asCustomer ? $r->customer_last_read_id : $r->artist_last_read_id);
        $unread = $this->db()->table('starttoo_messages')->where('consultation_id', $r->id)->where('id', '>', $myRead)
            ->where(fn ($w) => $w->whereNull('sender_id')->orWhere('sender_id', '<>', $viewer))->limit(self::UNREAD_CAP + 1)->count();
        $last = $r->last_message_id ? $this->db()->table('starttoo_messages')->where('id', $r->last_message_id)->first() : null;
        // 채팅방 상단: 현재 상담 건의 요청서
        $request = $r->current_case_id
            ? $this->db()->table('starttoo_consultation_requests')->where('case_id', $r->current_case_id)->orderByDesc('id')->first()
            : $this->db()->table('starttoo_consultation_requests')->where('consultation_id', $r->id)->orderByDesc('id')->first();
        $case = $r->current_case_id ? $this->db()->table('starttoo_consultation_cases')->where('id', $r->current_case_id)->first() : null;
        $withdrawn = ($other->status ?? null) === 'withdrawn';
        return [
            'id' => (int) $r->id, 'role' => $asCustomer ? 'customer' : 'artist', 'status' => $r->status,
            'other' => ['id' => $otherId, 'nickname' => $withdrawn ? '탈퇴한 회원' : ($other->nickname ?? ''),
                'avatar_url' => $withdrawn ? null : app(MediaUrls::class)->url($other->avatar_path ?? null, 300),
                'studio_name' => $asCustomer ? ($shop->studio_name ?? null) : null, 'withdrawn' => $withdrawn],
            'artist_consult_status' => $shop->consult_status ?? null,
            'unread' => min($unread, self::UNREAD_CAP),
            'last_message' => $last ? ['id' => (int) $last->id, 'mine' => (int) ($last->sender_id ?? 0) === $viewer,
                'preview' => $this->preview($last), 'created_at' => $this->time($last->created_at)] : null,
            'last_message_at' => $this->time($r->last_message_at),
            'request' => $request ? $this->requestView($request, $viewer) : null,
            'can_send' => ($sendBlock = $this->sendBlock($viewer, $otherId, $other->status ?? null, $r->status)) === null,
            // 보낼 수 없는 이유: disabled · withdrawn · unavailable · blocked_by_me · blocked (상대가 차단했는지는 따로 알리지 않는다)
            'send_block' => $sendBlock,
            'ended' => ($other->status ?? null) !== 'active',
            'case' => $case ? $this->caseBrief($case, !$asCustomer) : null,
            'last_sender' => $r->last_message_id ? $this->lastSenderRole($r) : null,
        ];
    }

    private function caseReservationCancelled(int $caseId): bool
    {
        $q = $this->db()->table('starttoo_quotes')->where('case_id', $caseId)->whereNotNull('pay_type')->orderByDesc('id')->first(['reservation_id']);
        if (!$q || !$q->reservation_id) return false;
        $status = $this->db()->table('starttoo_rsv_reservations')->where('id', $q->reservation_id)->value('status');
        return in_array($status, ReservationStates::CANCELLED, true);
    }

    /** 종료 사유는 아티스트에게만 보낸다. */
    private function caseBrief(object $k, bool $asArtist): array
    {
        $reason = $asArtist ? $k->close_reason : null;
        return ['id' => (int) $k->id, 'status' => $k->status, 'open' => in_array($k->status, self::OPEN, true),
            'closed_from' => $k->closed_from ?? null,
            // 이 건의 가장 최근 결제 견적으로 만든 예약이 시술 전에 취소됐는지(채팅 위쪽 「예약 취소됨」)
            'reservation_cancelled' => $this->caseReservationCancelled((int) $k->id),
            'close_reason' => $reason, 'close_reason_label' => $reason ? (self::CLOSE_REASONS[$reason] ?? null) : null,
            'closed_at' => $this->time($k->closed_at), 'created_at' => $this->time($k->created_at)];
    }

    // ── 상담 건 ──────────────────────────────────

    /** 현재 건이 아직 끝나지 않았으면(ACTIVE) 그 건. */
    private function activeCase(object $room, bool $lock = false): ?object
    {
        if (empty($room->current_case_id)) return null;
        $q = $this->db()->table('starttoo_consultation_cases')->where('id', $room->current_case_id)->whereIn('status', self::ACTIVE);
        return ($lock ? $q->lockForUpdate() : $q)->first();
    }

    private function caseExists(object $room): never
    {
        throw new HttpResponseException(response()->json(['code' => 'CONSULTATION_EXISTS',
            'message' => '이 아티스트와 진행 중인 상담이 있어요. 요청서를 이어서 보낼까요?', 'consultation_id' => (int) $room->id], 409));
    }

    /**
     * Phase 4 예약 등에서 대화방에 안내(system) 메시지를 남기고, 필요하면 상담 건 상태를 바꾼다.
     * 보내는 사람 = 행동한 회원(상대에게 푸시). 종료·완료 대화방에도 남는다(일반 메시지 제한과 무관).
     */
    /**
     * 채팅 감지 안내(ChatContactGuard). 양쪽 채팅창에 보이는 시스템 메시지.
     * 푸시는 보내지 않고, 채팅 목록 미리보기(마지막 메시지)도 바꾸지 않는다. 보낸 사람에게는 읽은 것으로 둔다.
     */
    public function contactNotice(object $room, array $kinds): void
    {
        $now = now();
        $id = $this->db()->table('starttoo_messages')->insertGetId([
            'consultation_id' => $room->id, 'sender_id' => null, 'client_id' => null, 'kind' => 'system',
            'body' => ChatContactGuard::NOTICE,
            'payload' => json_encode(['event' => 'contact_warning', 'kinds' => array_values($kinds)], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
        ]);
        $fresh = $this->db()->table('starttoo_consultations')->where('id', $room->id)->first(['customer_last_read_id', 'artist_last_read_id', 'last_message_id']);
        // 이미 마지막 메시지까지 읽은 쪽만 안내까지 읽은 것으로 옮긴다(받는 사람은 원래 메시지와 함께 읽게 된다)
        $update = [];
        if ((int) $fresh->customer_last_read_id >= (int) $fresh->last_message_id) $update['customer_last_read_id'] = $id;
        if ((int) $fresh->artist_last_read_id >= (int) $fresh->last_message_id) $update['artist_last_read_id'] = $id;
        if ($update) $this->db()->table('starttoo_consultations')->where('id', $room->id)->update($update);
        $users = [(int) $room->customer_id, (int) $room->artist_id];
        $roomId = (int) $room->id;
        $this->db()->afterCommit(function () use ($users, $roomId, $id) {
            try { event(new \App\Events\StarttooConsultationChanged($users, $roomId, 'message', $id)); }
            catch (\Throwable $e) { report($e); }
        });
    }

    public function systemMessage(int $roomId, int $actor, string $body, array $payload, ?int $caseId = null, ?string $caseStatus = null): void
    {
        $room = $this->db()->table('starttoo_consultations')->where('id', $roomId)->lockForUpdate()->first();
        if (!$room) return;
        if ($caseId && $caseStatus) {
            $this->db()->table('starttoo_consultation_cases')->where('id', $caseId)->update(['status' => $caseStatus, 'updated_at' => now()]);
            if ((int) $room->current_case_id === $caseId) {
                $this->db()->table('starttoo_consultations')->where('id', $room->id)->update(['status' => $caseStatus]);
                $room->status = $caseStatus;
            }
        }
        $this->insertMessage($room, $actor, null, 'system', $body, $payload);
    }

    /** 현재 건과 대화방 상태를 함께 바꾼다(대화방 status = 현재 건 상태). */
    private function setCaseStatus(object $room, string $status): void
    {
        if (!empty($room->current_case_id)) {
            $this->db()->table('starttoo_consultation_cases')->where('id', $room->current_case_id)->update(['status' => $status, 'updated_at' => now()]);
        }
        $this->db()->table('starttoo_consultations')->where('id', $room->id)->update(['status' => $status]);
    }

    /**
     * 운영 콘솔 아티스트 자격 철회: 이 작가의 진행 중인 상담 건(요청 · 상담 · 견적 · 예약)을 모두 종료한다.
     * 예약은 Bookings::cancelForRevokedArtist 로 먼저 정리한다. 고객에게는 채팅방 안내 메시지가 남는다.
     * @return int 종료한 상담 수
     */
    public function closeForRevokedArtist(int $artist): int
    {
        $count = 0;
        foreach ($this->db()->table('starttoo_consultations')->where('artist_id', $artist)->whereNotNull('current_case_id')->pluck('id') as $id) {
            $this->db()->transaction(function () use ($id, $artist, &$count) {
                $locked = $this->db()->table('starttoo_consultations')->where('id', $id)->lockForUpdate()->first();
                $case = $locked ? $this->activeCase($locked, true) : null;
                if (!$case) return;
                $now = now();
                $this->db()->table('starttoo_consultation_cases')->where('id', $case->id)
                    ->update(['status' => 'closed', 'close_reason' => null, 'closed_from' => $case->status, 'closed_at' => $now, 'updated_at' => $now]);
                $this->db()->table('starttoo_consultations')->where('id', $locked->id)->update(['status' => 'closed']);
                $locked->status = 'closed';
                $this->insertMessage($locked, $artist, null, 'system', '작가 활동이 중단되어 상담이 종료됐어요', ['case_id' => (int) $case->id, 'event' => 'closed']);
                $count++;
            }, 3);
        }
        return $count;
    }

    /**
     * 아티스트가 진행 중인 상담 건을 종료한다(사유 선택, 고객에게는 미노출).
     * 종료되면 양쪽 모두 메시지를 보낼 수 없고, 고객이 새 요청서를 보내면 같은 대화방에 새 건이 열려 다시 대화한다.
     * 이 건의 견적은 「종료」가 된다.
     */
    public function close(int $viewer, int $id, array $input): array
    {
        if (Validator::make($input, ['reason' => ['nullable', Rule::in(array_keys(self::CLOSE_REASONS))]])->fails()) {
            $this->fail(422, 'INVALID_CLOSE', '종료 사유를 확인해주세요.');
        }
        $room = $this->room($viewer, $id);
        if ((int) $room->artist_id !== $viewer) $this->fail(403, 'CLOSE_ARTIST_ONLY', '상담을 받은 아티스트만 종료할 수 있어요.');
        $reason = $input['reason'] ?? null;
        $this->db()->transaction(function () use ($viewer, $room, $reason) {
            $locked = $this->db()->table('starttoo_consultations')->where('id', $room->id)->lockForUpdate()->first();
            $case = $this->activeCase($locked, true);
            if (!$case || !in_array($case->status, self::OPEN, true)) {
                $this->fail(409, 'NO_OPEN_CONSULTATION', '진행 중인 상담이 없어요.');
            }
            $now = now();
            $this->db()->table('starttoo_consultation_cases')->where('id', $case->id)
                ->update(['status' => 'closed', 'close_reason' => $reason, 'closed_from' => $case->status, 'closed_at' => $now, 'updated_at' => $now]);
            $this->db()->table('starttoo_consultations')->where('id', $locked->id)->update(['status' => 'closed']);
            $locked->status = 'closed';
            // 아직 확정 전인 예약 요청은 함께 정리한다(확정된 예약이 있는 건은 OPEN이 아니라 여기까지 오지 않는다).
            $this->db()->table('starttoo_bookings')->where('case_id', $case->id)->where('status', 'pending')
                ->update(['status' => 'rejected', 'reject_reason' => 'closed', 'cancelled_at' => $now, 'updated_at' => $now]);
            // 종료 사유는 고객에게 보여주지 않는다(아티스트 기록용).
            $body = '아티스트가 상담을 종료했어요';
            $this->insertMessage($locked, $viewer, null, 'system', $body, ['case_id' => (int) $case->id, 'event' => 'closed']);
        }, 3);
        return $this->summary($viewer, (int) $room->id);
    }

    /**
     * 3-06 회원 · 3-07 스튜디오 상담 관리: 상담 건마다 한 줄(같은 상대와 여러 건이면 여러 줄).
     * status: 3-06 ongoing(진행 중) · converted(예약 전환: 예약·완료) · ended(종료: 종료 건 또는 상대 탈퇴·정지) · all
     *         3-07 requested · consulting · quoted · all
     */
    public function cases(int $viewer, array $input): array
    {
        if (Validator::make($input, ['role' => ['required', Rule::in(['customer', 'artist'])],
            'status' => ['nullable', Rule::in(['all', 'requested', 'consulting', 'quoted', 'booked', 'ongoing', 'converted', 'ended'])],
            'with_counts' => ['sometimes', 'boolean'], 'cursor' => ['nullable', 'string', 'max:200']])->fails()) {
            $this->fail(422, 'INVALID_MESSAGE_QUERY', '목록 조건을 확인해주세요.');
        }
        $role = $input['role'];
        $q = $this->baseCases($viewer, $role);
        $this->applyCaseStatus($q, $viewer, $input['status'] ?? 'all');
        if (!empty($input['cursor'])) {
            [$at, $cid] = array_pad(explode('|', base64_decode($input['cursor'], true) ?: ''), 2, null);
            if (!$at || !ctype_digit((string) $cid)) $this->fail(422, 'INVALID_MESSAGE_QUERY', '목록을 다시 불러와주세요.');
            $q->where(fn ($w) => $w->where('k.updated_at', '<', $at)->orWhere(fn ($s) => $s->where('k.updated_at', $at)->where('k.id', '<', (int) $cid)));
        }
        $rows = $q->orderByDesc('k.updated_at')->orderByDesc('k.id')->limit(21)->get(['k.*']);
        $page = $rows->take(20);
        $last = $page->last();
        $out = ['items' => $page->map(fn ($k) => $this->caseRow($viewer, $k))->values()->all(),
            'next_cursor' => $rows->count() > 20 ? base64_encode($last->updated_at.'|'.$last->id) : null];
        if (filter_var($input['with_counts'] ?? false, FILTER_VALIDATE_BOOLEAN) && empty($input['cursor'])) {
            $out['counts'] = $this->caseCounts($viewer, $role);
        }
        return $out;
    }

    public function caseCounts(int $viewer, string $role): array
    {
        $out = [];
        foreach (['all', 'requested', 'consulting', 'quoted', 'booked', 'ongoing', 'converted', 'ended'] as $status) {
            $q = $this->baseCases($viewer, $role);
            $this->applyCaseStatus($q, $viewer, $status);
            $out[$status] = $q->count();
        }
        return $out;
    }

    /** 스튜디오 대시보드 「새 상담」: 아직 답하지 않은 상담 건 수. */
    public function newRequestCount(int $artist): int
    {
        $q = $this->baseCases($artist, 'artist');
        $this->applyCaseStatus($q, $artist, 'requested');
        return $q->count();
    }

    private function baseCases(int $viewer, string $role)
    {
        $q = $this->db()->table('starttoo_consultation_cases as k')->where($role === 'artist' ? 'k.artist_id' : 'k.customer_id', $viewer);
        $other = $role === 'artist' ? 'k.customer_id' : 'k.artist_id';
        // 차단한·차단당한 상대와의 건은 숨긴다.
        return $q->whereNotExists(fn ($b) => $b->selectRaw('1')->from('starttoo_user_blocks as sb')
            ->where(fn ($w) => $w->where(fn ($x) => $x->where('sb.user_id', $viewer)->whereColumn('sb.blocked_user_id', $other))
                ->orWhere(fn ($x) => $x->where('sb.blocked_user_id', $viewer)->whereColumn('sb.user_id', $other))));
    }

    private function applyCaseStatus($q, int $viewer, string $status): void
    {
        if ($status === 'all') return;
        $otherActive = fn ($b) => $b->selectRaw('1')->from('starttoo_users as ou')->where('ou.status', 'active')
            ->whereRaw('ou.id = CASE WHEN k.customer_id = ? THEN k.artist_id ELSE k.customer_id END', [$viewer]);
        if ($status === 'ended') {
            $q->where(fn ($w) => $w->where('k.status', 'closed')->orWhereNotExists($otherActive));
            return;
        }
        $q->whereExists($otherActive);
        match ($status) {
            'ongoing' => $q->whereIn('k.status', self::OPEN),
            'converted' => $q->whereIn('k.status', ['booked', 'completed']),
            default => $q->where('k.status', $status),
        };
    }

    /** 관리 목록 한 줄: 대화방 요약(상대·안 읽음·보낼 수 있는지) + 이 건의 요청서·견적·종료 정보. */
    private function caseRow(int $viewer, object $k): array
    {
        $room = $this->db()->table('starttoo_consultations')->where('id', $k->consultation_id)->first();
        $row = $this->summaryRow($viewer, $room);
        $current = (int) $room->current_case_id === (int) $k->id;
        $request = $this->db()->table('starttoo_consultation_requests')->where('case_id', $k->id)->orderBy('id')->first();
        $quote = $this->db()->table('starttoo_quotes')->where('case_id', $k->id)->orderByDesc('version')->first();
        $quoteMessage = $quote ? (int) $this->db()->table('starttoo_messages')->where('consultation_id', $room->id)->where('kind', 'quote')
            ->where('payload->quote_id', (int) $quote->id)->value('id') : 0;
        $requestMessage = $request ? $this->db()->table('starttoo_messages')->where('consultation_id', $room->id)->where('kind', 'request')
            ->where('payload->request_id', (int) $request->id)->first(['payload']) : null;
        $images = $requestMessage && $requestMessage->payload ? (json_decode($requestMessage->payload, true)['images'] ?? []) : [];
        return array_merge($row, [
            'case_id' => (int) $k->id, 'status' => $k->status, 'case' => $this->caseBrief($k, (int) $k->artist_id === $viewer), 'current' => $current,
            'case_updated_at' => $this->time($k->updated_at),
            // 지난 건에는 안 읽은 수를 붙이지 않는다(대화방 하나를 함께 쓰므로 현재 건에만).
            'unread' => $current ? $row['unread'] : 0,
            'request' => $request ? $this->requestView($request, $viewer) : null,
            'latest_quote' => $quote ? ['id' => (int) $quote->id, 'version' => (int) $quote->version, 'subject' => $quote->subject,
                'total' => (int) $quote->total, 'state' => $this->quoteState($quote), 'valid_until' => $this->time($quote->valid_until),
                // 견적은 작가가 보내므로 고객이 그 메시지까지 읽었는지
                'seen' => $quoteMessage > 0 && (int) $room->customer_last_read_id >= $quoteMessage] : null,
            'request_image_count' => count($images),
            'request_image_url' => $images ? app(MediaUrls::class)->url($images[0], 300) : null,
            // 이 건의 가장 최근 예약(3-06 「예약 전환」 카드 → 4-02)
            'booking_id' => ($bid = $this->db()->table('starttoo_bookings')->where('case_id', $k->id)->orderByDesc('id')->value('id')) ? (int) $bid : null,
        ]);
    }


    private function sendBlock(int $viewer, int $other, ?string $otherStatus, ?string $roomStatus = null): ?string
    {
        if (!$this->enabled()) return 'disabled';
        if ($otherStatus === 'withdrawn') return 'withdrawn';
        if ($otherStatus !== 'active') return 'unavailable';
        if (!app(Blocks::class)->between($viewer, $other)) return match ($roomStatus) { 'closed' => 'closed', 'completed' => 'completed', default => null };
        $mine = $this->db()->table('starttoo_user_blocks')->where('user_id', $viewer)->where('blocked_user_id', $other)->exists();
        return $mine ? 'blocked_by_me' : 'blocked';
    }

    /**
     * 회원별 횟수 제한(IP 제한과 별도). 넘으면 429 TOO_MANY_REQUESTS.
     * start: 하루 20건 · message: 1분 40건 · quote: 1시간 30건
     */
    private function limit(string $action, int $viewer): void
    {
        [$max, $decay, $message] = match ($action) {
            'start' => [20, 86400, '오늘은 상담 요청을 더 보낼 수 없어요. 내일 다시 시도해주세요.'],
            'quote' => [30, 3600, '견적을 너무 자주 보내고 있어요. 잠시 후 다시 시도해주세요.'],
            default => [40, 60, '메시지를 너무 빠르게 보내고 있어요. 잠시 후 다시 보내주세요.'],
        };
        $key = 'starttoo:consult:'.$action.':'.$viewer;
        if (RateLimiter::tooManyAttempts($key, $max)) $this->fail(429, 'TOO_MANY_REQUESTS', $message);
        RateLimiter::hit($key, $decay);
    }

    /** 마지막 메시지를 보낸 쪽: customer · artist · system */
    private function lastSenderRole(object $r): string
    {
        $sender = $this->db()->table('starttoo_messages')->where('id', $r->last_message_id)->value('sender_id');
        if ($sender === null) return 'system';
        return (int) $sender === (int) $r->customer_id ? 'customer' : 'artist';
    }

    private function preview(object $m): string
    {
        if (!empty($m->moderation_hidden)) return '운영 정책에 따라 가려진 메시지예요';
        return match ($m->kind) {
            'text' => mb_substr((string) $m->body, 0, 80),
            'image' => '사진을 보냈어요',
            'artwork' => '작품을 보냈어요',
            'request' => '상담 요청서를 보냈어요',
            'quote' => '견적을 보냈어요',
            default => mb_substr((string) $m->body, 0, 80),
        };
    }

    private function requestView(object $req, int $viewer): array
    {
        $parts = collect(app(Artworks::class)->options()['body_parts'])->pluck('label', 'id');
        return ['id' => (int) $req->id, 'body_part' => $req->body_part, 'body_part_label' => $req->body_part ? ($parts[$req->body_part] ?? null) : null,
            'size' => $req->size, 'budget' => $req->budget, 'preferred_time' => $req->preferred_time, 'memo' => $req->memo,
            'artwork' => $req->artwork_id ? $this->artworkCard($req->artwork_id, $viewer) : null];
    }

    /** 참고 작품 카드. 지금 볼 수 없는 작품(삭제·비공개)은 unavailable로 둔다. */
    private function artworkCard(string $artworkId, int $viewer): array
    {
        $row = $this->db()->table('starttoo_artworks as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.id', $artworkId)->first(['a.id', 'a.kind', 'a.title', 'a.description', 'a.price', 'a.design_status', 'a.user_id', 'a.visibility', 'a.moderation_hidden', 'u.nickname']);
        $visible = $row && ((int) $row->user_id === $viewer || ($row->visibility === 'public' && !$row->moderation_hidden))
            && !app(Blocks::class)->between($viewer, (int) $row->user_id);
        if (!$visible) return ['id' => $artworkId, 'unavailable' => true];
        $image = $this->db()->table('starttoo_artwork_images')->where('artwork_id', $artworkId)->orderBy('position')->value('path');
        $title = trim((string) $row->title) !== '' ? $row->title : mb_substr(trim(strtok((string) $row->description, "\n") ?: ''), 0, 40);
        return ['id' => $row->id, 'kind' => $row->kind, 'title' => $title, 'author' => $row->nickname,
            'price' => $row->price === null ? null : (int) $row->price,
            'design_status' => $row->kind === 'design' ? $row->design_status : null,
            'image_url' => app(MediaUrls::class)->url($image, 500), 'unavailable' => false];
    }

    /** 결제 예약 안내 → 카드 종류 */
    private const RESERVATION_CARDS = [
        'reservation_confirmed' => 'confirmed', 'rsv_performed' => 'balance_requested',
        'rsv_completed' => 'completed', 'rsv_reservation_cancelled' => 'cancelled',
    ];

    /** 디자인이 있는 운영 판정 카드(이의 종류.판정). 그 밖의 판정은 안내 줄 그대로 */
    private const APPEAL_DECISION_CARDS = [
        'noshow.accept_refund', 'noshow.accept_reschedule', 'noshow.reject', 'artist_absent.accept_refund', 'artist_absent.reject',
        'balance_dispute.accept_customer', 'box_session.accept_refund', 'service_complaint.reject',
    ];

    /** 디자인이 있는 이의 · 신고 접수 카드 */
    private const APPEAL_RECEIVED_CARDS = ['noshow', 'artist_absent', 'service_complaint'];

    /**
     * 채팅방 알림 카드(3-03C · 3-03D) 정보: event · when(「12.13 (일) 14:00」) · summary(작업 요약) · status(지금 상태) ·
     * 종류별 금액(잔금 · 기한 · 환불 · 위약금 · 작품 금액). 카드가 없는 안내(일정 변경 · 2회차 이후 회차 등)는 null(기존 안내 줄)
     */
    private function reservationCard(string $event, int $reservationId, ?string $body, array $payload = [], ?string $at = null): ?array
    {
        $type = self::RESERVATION_CARDS[$event] ?? null;
        // 박스페이: 1회차 결제 완료(rsv_box_session 중 1회차) · 작품 해지도 카드로. 2회차 이후 회차 안내는 안내 줄 그대로
        // 이의 · 신고 접수(rsv_appeal) · 운영 판정(rsv_appeal_decided)도 디자인이 있는 종류만 카드로
        if (!$type && !in_array($event, ['rsv_box_session', 'rsv_box_terminated', 'rsv_appeal', 'rsv_appeal_decided'], true)) return null;
        $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $reservationId)->first();
        if (!$r) return null;
        $appeal = null;
        if ($event === 'rsv_appeal' || $event === 'rsv_appeal_decided') {
            // 이의 번호가 없는 예전 메시지는 메시지 시각 전에 접수(판정)된 가장 최근 건
            $q = $this->db()->table('starttoo_rsv_appeals')->where('reservation_id', $r->id);
            $appeal = !empty($payload['appeal_id']) ? $q->where('id', (int) $payload['appeal_id'])->first()
                : ($event === 'rsv_appeal'
                    ? $q->when($at, fn ($w) => $w->where('created_at', '<=', $at))->orderByDesc('id')->first()
                    : $q->whereNotNull('decided_at')->when($at, fn ($w) => $w->where('decided_at', '<=', $at))->orderByDesc('decided_at')->first());
            if (!$appeal) return null;
            if ($event === 'rsv_appeal' && !in_array($appeal->kind, self::APPEAL_RECEIVED_CARDS, true)) return null;
            if ($event === 'rsv_appeal_decided' && !in_array($appeal->kind . '.' . $appeal->decision, self::APPEAL_DECISION_CARDS, true)) return null;
            $type = $event === 'rsv_appeal' ? 'appeal_received' : 'appeal_decided';
        }
        if ($event === 'rsv_box_session') {
            if ((int) $r->session_no !== 1) return null;
            $type = 'box_paid';
        }
        if ($event === 'rsv_box_terminated') $type = 'box_terminated';
        $fmt = function ($t, bool $space = true): ?string {
            if (!$t) return null;
            $at = \Illuminate\Support\Carbon::parse($t)->timezone('Asia/Seoul');
            return $at->format('n.j') . ($space ? ' (' : '(') . ['일', '월', '화', '수', '목', '금', '토'][$at->dayOfWeek] . ') ' . $at->format('H:i');
        };
        $subject = $r->quote_id ? $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('subject') : null;
        $work = implode(' · ', array_filter([
            is_string($subject) ? trim($subject) : null,
            $r->session_no ? "{$r->session_no}회차" : null,
        ], fn ($v) => $v !== null && $v !== ''));
        // 3-03C · 3-03D 카드: 상태(status)는 지금 값이라 버튼은 아직 할 수 있을 때만 앱이 보여준다
        $card = ['event' => $type, 'when' => $fmt($r->starts_at), 'pay_type' => $r->pay_type, 'status' => $r->status,
            'session_no' => $r->session_no ? (int) $r->session_no : null, 'project_id' => $r->project_id ? (int) $r->project_id : null,
            'summary' => $work !== '' ? $work : null, 'total' => (int) $r->total, 'deposit' => (int) $r->deposit];
        $refunds = fn (int $id) => (int) $this->db()->table('starttoo_pay_refunds')->where('reservation_id', $id)->sum('amount');
        switch ($type) {
            case 'balance_requested':
                $snap = json_decode((string) $r->rules_snapshot, true) ?: [];
                $card += ['balance' => (int) $r->balance, 'balance_due' => $fmt($r->balance_due_at, false),
                    'earn_pct' => array_key_exists('points.earn_pct', $snap) ? (int) $snap['points.earn_pct'] : app(RuleValues::class)->int('points.earn_pct')];
                break;
            case 'cancelled':
                // 누가 취소했는지: 상태 + 원인(신분증 확인 실패 · 작가 자격 철회)
                $cause = (string) $this->db()->table('starttoo_rsv_events')->where('reservation_id', $r->id)->where('to_status', $r->status)->orderByDesc('id')->value('cause');
                $by = match (true) {
                    $cause === 'artist.id_check_failed' => 'id_check',
                    $cause === 'admin.artist_revoked' => 'revoked',
                    $r->status === 'cancelled_customer' => 'customer',
                    $r->status === 'cancelled_artist' => 'artist',
                    default => 'admin',
                };
                $paid = (int) $this->db()->table('starttoo_pay_payments')->where('reservation_id', $r->id)->whereNotNull('paid_at')->sum('amount');
                $refund = $refunds((int) $r->id);
                $card += ['cancelled_by' => $by, 'refund' => $refund, 'penalty' => max(0, $paid - $refund), 'cancel_tier' => $r->cancel_tier,
                    'refund_days' => app(RuleValues::class)->int('refund.due_service_days')];
                break;
            case 'box_paid':
                $p = $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->first(['total', 'status']);
                $card += ['project_total' => (int) ($p->total ?? $r->total), 'session_amount' => (int) ($r->session_amount ?? 0),
                    'project_status' => $p->status ?? null];
                break;
            case 'box_terminated':
                $p = $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->first(['terminate_reason']);
                $first = $this->db()->table('starttoo_rsv_reservations')->where('project_id', $r->project_id)->where('session_no', 1)->value('id');
                $penalty = (int) $this->db()->table('starttoo_stl_entries as e')->join('starttoo_rsv_reservations as x', 'x.id', '=', 'e.reservation_id')
                    ->where('x.project_id', $r->project_id)->where('e.type', 'box_terminate')->sum('e.gross');
                $card += ['terminated_by' => explode(':', (string) ($p->terminate_reason ?? ''))[0] ?: null,
                    'penalty' => $penalty, 'refund' => $first ? $refunds((int) $first) : 0,
                    'refund_days' => app(RuleValues::class)->int('refund.due_service_days')];
                break;
            case 'appeal_received':
            case 'appeal_decided':
                $card += ['appeal_id' => (int) $appeal->id, 'appeal_kind' => $appeal->kind, 'appeal_status' => $appeal->status,
                    'decision' => $appeal->decision, 'decision_memo' => $appeal->decision_memo, 'decide_by' => $fmt($appeal->decide_by, false),
                    'refund' => $refunds((int) $r->id), 'balance' => (int) $r->balance,
                    'from' => isset($payload['from']) ? (int) $payload['from'] : null, 'to' => isset($payload['to']) ? (int) $payload['to'] : null,
                    'refund_days' => app(RuleValues::class)->int('refund.due_service_days')];
                break;
        }
        return $card;
    }

    private function formatMany($rows, int $viewer): array
    {
        return $rows->map(fn ($m) => $this->format($m, $viewer))->values()->all();
    }

    public function format(object $m, int $viewer): array
    {
        $payload = $m->payload ? json_decode($m->payload, true, 512, JSON_THROW_ON_ERROR) : [];
        $mine = (int) ($m->sender_id ?? 0) === $viewer;
        $item = ['id' => (int) $m->id, 'client_id' => $mine ? $m->client_id : null, 'sender_id' => $m->sender_id === null ? null : (int) $m->sender_id,
            'mine' => $mine, 'kind' => $m->kind, 'body' => $m->body, 'created_at' => $this->time($m->created_at)];
        // 운영자가 가린 메시지: 내용·첨부 없이 표시만 남긴다.
        if (!empty($m->moderation_hidden)) return ['kind' => 'hidden', 'body' => null] + $item;
        // 시스템 안내 종류: contact_warning(연락처 · 계좌 감지 안내) · reservation_confirmed(결제 예약 확정) 등
        if ($m->kind === 'system' && !empty($payload['event'])) $item['event'] = (string) $payload['event'];
        if ($m->kind === 'system' && !empty($payload['reservation_id'])) {
            $item['reservation_id'] = (int) $payload['reservation_id'];
            // 3-03B 예약 상태 카드(예전 예약과 같은 디자인): 확정 · 잔금 요청 · 결제 완료 · 취소
            if ($card = $this->reservationCard((string) ($payload['event'] ?? ''), (int) $payload['reservation_id'], $m->body, $payload, $m->created_at)) {
                $item['reservation_event'] = $card;
            }
        }
        if (!empty($payload['images'])) $item['images'] = array_map(fn ($p) => app(MediaUrls::class)->url($p, 1080), $payload['images']);
        if (!empty($payload['artwork_id'])) $item['artwork'] = $this->artworkCard($payload['artwork_id'], $viewer);
        // 예약 안내 메시지: 누르면 예약 상세로
        if (!empty($payload['booking_id'])) {
            $item['booking_id'] = (int) $payload['booking_id'];
            // 3-03B 예약 상태 카드: 이벤트 · 일정(「11.26 (목) 14:00」) · 이전 일정 · 작업 요약
            $item['booking_event'] = array_filter([
                'event' => $payload['event'] ?? null,
                'when' => $payload['when'] ?? null,
                'previous_when' => $payload['previous_when'] ?? null,
                'summary' => $payload['summary'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        }
        if (!empty($payload['quote_id'])) {
            $quote = $this->db()->table('starttoo_quotes')->where('id', $payload['quote_id'])->first();
            if ($quote) $item['quote'] = $this->quoteView($quote);
        }
        if (!empty($payload['request_id'])) {
            $req = $this->db()->table('starttoo_consultation_requests')->where('id', $payload['request_id'])->first();
            if ($req) $item['request'] = $this->requestView($req, $viewer);
        }
        return $item;
    }

    private function time($value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->toIso8601String() : null;
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
