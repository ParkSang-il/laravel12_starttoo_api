<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Reports
{
    public function submit(string $token, array $input, AuthSessions $sessions, Artworks $artworks): array
    {
        $viewer = (int) $artworks->ready($token, $sessions)['account']['id'];
        if (is_string($input['details'] ?? null)) $input['details'] = trim($input['details']);
        $validator = Validator::make($input, [
            // reservation: 결제 예약 신고(C-RPT-01 시술 불만 등). 판정 전까지 그 예약의 정산 지급이 보류된다(Payouts::gate)
            'target_type' => ['required', Rule::in(['user', 'artwork', 'post', 'comment', 'post_comment', 'message', 'consultation', 'review', 'community', 'community_comment', 'used', 'used_message', 'reservation', 'open_request', 'open_quote'])], 'target_id' => ['required', 'string', 'max:36'],
            // child: 아동 · 청소년 안전(미성년자 성적 콘텐츠 · 착취 · 미성년자 시술 등) — Google Play 아동 안전 표준(CSAE)
            // banned_item: 중고거래 금지 품목(중고거래 글에서만). 사기 · 미입금 · 미발송은 fraud 로 받는다.
            'reason' => ['required', Rule::in(['spam', 'harassment', 'sexual', 'child', 'violence', 'illegal', 'rights', 'fraud', 'privacy', 'other', 'banned_item', 'deposit_unreturned'])],
            'details' => ['required_if:reason,other', 'nullable', 'string', 'max:1000'], 'request_key' => ['required', 'uuid'],
        ]);
        if ($validator->fails()) $this->fail(422, 'INVALID_REPORT', '신고 대상·사유와 내용을 확인해주세요.');
        $input = $validator->validated();
        $type = $input['target_type'];
        $numeric = ['user', 'comment', 'post_comment', 'message', 'consultation', 'review', 'community', 'community_comment', 'used', 'used_message', 'reservation',
            'open_request', 'open_quote'];
        if ($input['reason'] === 'banned_item' && $type !== 'used') $this->fail(422, 'INVALID_REPORT', '신고 사유를 확인해주세요.');
        if ((in_array($type, $numeric, true) && (!ctype_digit($input['target_id']) || (int) $input['target_id'] < 1))
            || (in_array($type, ['artwork', 'post'], true) && Validator::make(['id' => $input['target_id']], ['id' => ['uuid']])->fails())) {
            $this->fail(422, 'INVALID_REPORT', '신고 대상을 확인해주세요.');
        }
        if (in_array($type, $numeric, true)) $input['target_id'] = (string) (int) $input['target_id'];
        $db = app(ProjectDatabase::class)->database();
        // 상담 메시지·대화: 참여자만 신고할 수 있고, 대상은 메시지를 보낸 회원 · 대화 상대.
        $room = null;
        if ($type === 'message') {
            $message = $db->table('starttoo_messages')->where('id', $input['target_id'])->first();
            if (!$message || $message->sender_id === null) $this->fail(404, 'MESSAGE_NOT_FOUND', '메시지를 찾을 수 없어요.');
            $room = app(Consultations::class)->room($viewer, (int) $message->consultation_id);
        } elseif ($type === 'consultation') {
            $room = app(Consultations::class)->room($viewer, (int) $input['target_id']);
        } elseif ($type === 'used_message') {
            // 거래 채팅 메시지: 참여자만 신고할 수 있다
            $message = $db->table('starttoo_used_messages')->where('id', $input['target_id'])->first();
            if (!$message || $message->sender_id === null) $this->fail(404, 'MESSAGE_NOT_FOUND', '메시지를 찾을 수 없어요.');
            app(UsedChats::class)->room($viewer, (int) $message->room_id);
        } elseif ($type === 'used') {
            // 중고거래 글: 볼 수 있는 승인 작가만
            app(UsedTrades::class)->assertArtist($viewer);
            app(UsedTrades::class)->visible($viewer, (int) $input['target_id']);
        }
        $rsv = null;
        if ($type === 'reservation') {
            // 결제 예약: 그 예약의 고객 · 작가만 신고할 수 있고, 대상은 상대방
            $rsv = $db->table('starttoo_rsv_reservations')->where('id', $input['target_id'])->first();
            if (!$rsv || ((int) $rsv->customer_id !== $viewer && (int) $rsv->artist_id !== $viewer)) $this->fail(404, 'RESERVATION_NOT_FOUND', '예약을 찾을 수 없어요.');
        }
        $subject = match ($type) {
            // F17 오픈견적: 요청은 볼 수 있는 작가가(대상 = 고객) · 견적은 그 요청의 고객이(대상 = 작가) 신고한다
            'open_request', 'open_quote' => app(OpenRequests::class)->reportSubject($viewer, $type, (int) $input['target_id']),
            'reservation' => (int) $rsv->customer_id === $viewer ? (int) $rsv->artist_id : (int) $rsv->customer_id,
            'message', 'used_message' => $message->sender_id,
            'used' => $db->table('starttoo_used_items')->where('id', $input['target_id'])->where('moderation_hidden', false)->value('user_id'),
            'consultation' => (int) $room->customer_id === $viewer ? (int) $room->artist_id : (int) $room->customer_id,
            'user' => (int) $input['target_id'],
            // 리뷰: 대상은 리뷰를 쓴 회원(작가도 자기 상점 리뷰를 신고할 수 있다)
            'review' => $db->table('starttoo_reviews')->where('id', $input['target_id'])->where('moderation_hidden', false)->value('customer_id'),
            // 커뮤니티 글 · 댓글
            'community' => $db->table('starttoo_community_posts')->where('id', $input['target_id'])->where('moderation_hidden', false)->value('user_id'),
            'community_comment' => $db->table('starttoo_community_comments')->where('id', $input['target_id'])->where('moderation_hidden', false)->value('user_id'),
            'comment' => $db->table('starttoo_artwork_comments')->where('id', $input['target_id'])->value('user_id'),
            'post_comment' => $db->table('starttoo_post_comments')->where('id', $input['target_id'])->value('user_id'),
            'post' => $db->table('starttoo_posts')->where('id', $input['target_id'])->value('user_id'),
            default => $db->table('starttoo_artworks')->where('id', $input['target_id'])->value('user_id'),
        };
        if ($subject === null) $this->fail(404, 'ARTWORK_NOT_FOUND', '작품을 찾을 수 없어요.');
        $subject = (int) $subject;
        if ($subject === $viewer) $this->fail(422, 'CANNOT_REPORT_SELF', '본인이나 본인의 작품은 신고할 수 없어요.');
        // 「예약금을 돌려주지 않아요」: 대상이 작가이고, 신고자가 그 작가와 직접 거래 예약을 한 고객일 때만
        if ($input['reason'] === 'deposit_unreturned' && !$db->table('starttoo_bookings')->where('customer_id', $viewer)->where('artist_id', $subject)->exists()) {
            $this->fail(422, 'INVALID_REPORT', '예약금 미반환은 그 작가와 예약한 고객만 신고할 수 있어요.');
        }
        $hash =hash('sha256', json_encode(['report', $type, $input['target_id'], $input['reason'], $input['details'] ?? ''], JSON_THROW_ON_ERROR));
        return $db->transaction(function () use ($db, $token, $sessions, $artworks, $viewer, $subject, $input, $type, $hash, $room, $rsv) {
            $db->table('starttoo_users')->whereIn('id', [$viewer, $subject])->orderBy('id')->lockForUpdate()->get();
            $artworks->ready($token, $sessions);
            $requests = app(Blocks::class);
            if ($result = $requests->retry($viewer, $input['request_key'], $hash)) return $result;
            if ($type === 'message') {
                $m = $db->table('starttoo_messages')->where('id', $input['target_id'])->first();
                $snapshot = ['id' => (int) $m->id, 'consultation_id' => (int) $m->consultation_id, 'kind' => $m->kind,
                    'body' => $m->body, 'payload' => $m->payload, 'created_at' => (string) $m->created_at, 'author_id' => $subject];
            } elseif ($type === 'consultation') {
                // 검토용: 접수 시점의 최근 메시지 30건(텍스트·종류만)
                $recent = $db->table('starttoo_messages')->where('consultation_id', $room->id)->orderByDesc('id')->limit(30)
                    ->get(['id', 'sender_id', 'kind', 'body', 'created_at'])->reverse()->values();
                $snapshot = ['id' => (int) $room->id, 'customer_id' => (int) $room->customer_id, 'artist_id' => (int) $room->artist_id,
                    'messages' => $recent->map(fn ($r) => ['id' => (int) $r->id, 'sender_id' => $r->sender_id === null ? null : (int) $r->sender_id,
                        'kind' => $r->kind, 'body' => $r->body, 'created_at' => (string) $r->created_at])->all(), 'author_id' => $subject];
            } elseif ($type === 'reservation') {
                $snapshot = ['id' => (int) $rsv->id, 'status' => $rsv->status, 'pay_type' => $rsv->pay_type, 'total' => (int) $rsv->total,
                    'starts_at' => (string) $rsv->starts_at, 'customer_id' => (int) $rsv->customer_id, 'artist_id' => (int) $rsv->artist_id,
                    'by' => (int) $rsv->customer_id === $viewer ? 'customer' : 'artist', 'author_id' => $subject];
            } elseif ($type === 'open_request') {
                $req = $db->table('starttoo_open_requests')->where('id', $input['target_id'])->first();
                $snapshot = ['id' => (int) $req->id, 'kind' => $req->kind, 'region' => $req->region, 'memo' => $req->memo,
                    'ref_images' => $req->ref_images, 'body_images' => $req->body_images, 'author_id' => $subject];
            } elseif ($type === 'open_quote') {
                $oq = $db->table('starttoo_open_quotes')->where('id', $input['target_id'])->first();
                $snapshot = ['id' => (int) $oq->id, 'request_id' => (int) $oq->request_id, 'version' => (int) $oq->version, 'total' => (int) $oq->total,
                    'deposit' => (int) $oq->deposit, 'message' => $oq->message, 'cancel_terms' => $oq->cancel_terms, 'author_id' => $subject];
            } elseif ($type === 'review') {
                $review = $db->table('starttoo_reviews')->where('id', $input['target_id'])->lockForUpdate()->first();
                if (!$review || $review->moderation_hidden) $this->fail(404, 'REVIEW_NOT_FOUND', '리뷰를 찾을 수 없어요.');
                $snapshot = ['id' => (int) $review->id, 'artist_id' => (int) $review->artist_id, 'rating' => (int) $review->rating,
                    'content' => $review->content, 'reply' => $review->reply, 'author_id' => $subject];
            } elseif ($type === 'community') {
                $post = $db->table('starttoo_community_posts')->where('id', $input['target_id'])->lockForUpdate()->first();
                if (!$post || $post->moderation_hidden) $this->fail(404, 'COMMUNITY_NOT_FOUND', '글을 찾을 수 없어요.');
                $snapshot = ['id' => (int) $post->id, 'category' => $post->category, 'title' => $post->title,
                    'content' => $post->content, 'author_id' => $subject];
            } elseif ($type === 'community_comment') {
                $comment = $db->table('starttoo_community_comments')->where('id', $input['target_id'])->lockForUpdate()->first();
                if (!$comment || $comment->moderation_hidden) $this->fail(404, 'COMMENT_NOT_FOUND', '댓글을 찾을 수 없어요.');
                $snapshot = ['id' => (int) $comment->id, 'post_id' => (int) $comment->post_id, 'content' => $comment->content, 'author_id' => $subject];
            } elseif ($type === 'used') {
                $item = $db->table('starttoo_used_items')->where('id', $input['target_id'])->lockForUpdate()->first();
                if (!$item || $item->moderation_hidden) $this->fail(404, 'USED_NOT_FOUND', '글을 찾을 수 없어요.');
                $snapshot = ['id' => (int) $item->id, 'title' => $item->title, 'content' => $item->content, 'item_category' => $item->item_category,
                    'price' => (int) $item->price, 'images' => json_decode((string) $item->images, true), 'author_id' => $subject];
            } elseif ($type === 'used_message') {
                // 검토용: 메시지와 그 방의 최근 거래 채팅 30건(텍스트 · 종류만)
                $m = $db->table('starttoo_used_messages')->where('id', $input['target_id'])->first();
                $recent = $db->table('starttoo_used_messages')->where('room_id', $m->room_id)->orderByDesc('id')->limit(30)
                    ->get(['id', 'sender_id', 'kind', 'body', 'created_at'])->reverse()->values();
                $snapshot = ['id' => (int) $m->id, 'room_id' => (int) $m->room_id, 'kind' => $m->kind, 'body' => $m->body, 'payload' => $m->payload,
                    'created_at' => (string) $m->created_at, 'author_id' => $subject,
                    'messages' => $recent->map(fn ($r) => ['id' => (int) $r->id, 'sender_id' => $r->sender_id === null ? null : (int) $r->sender_id,
                        'kind' => $r->kind, 'body' => $r->body, 'created_at' => (string) $r->created_at])->all()];
            } elseif ($type === 'user') {
                $user = app(PublicProfiles::class)->user($subject, $viewer);
                $snapshot = ['id' => $subject, 'nickname' => $user->nickname, 'bio' => $user->bio ?? ''];
            } elseif (in_array($type, ['comment', 'post_comment'], true)) {
                $postComment = $type === 'post_comment';
                $commentTable = $postComment ? 'starttoo_post_comments' : 'starttoo_artwork_comments';
                $contentId = $postComment ? 'post_id' : 'artwork_id';
                $comment = $db->table($commentTable)->where('id', $input['target_id'])->whereNull('deleted_at')->where('moderation_hidden', false)->lockForUpdate()->first();
                if (!$comment) $this->fail(404, 'COMMENT_NOT_FOUND', '댓글을 찾을 수 없어요.');
                $detail = $postComment ? app(Posts::class)->detail($comment->post_id, $viewer) + ['visibility' => 'public'] : $artworks->detail($comment->artwork_id, $viewer);
                app(PublicProfiles::class)->user($subject, $viewer);
                if ($detail['visibility'] !== 'public' || $detail['moderation_hidden']) $this->fail(404, 'COMMENT_NOT_FOUND', '댓글을 찾을 수 없어요.');
                if ($comment->parent_id !== null) {
                    $parent = $db->table($commentTable)->where('id', $comment->parent_id)->where('moderation_hidden', false)->first();
                    if (!$parent) $this->fail(404, 'COMMENT_NOT_FOUND', '댓글을 찾을 수 없어요.');
                    app(PublicProfiles::class)->user((int) $parent->user_id, $viewer);
                }
                $snapshot = ['id' => (int) $comment->id, $contentId => $comment->{$contentId}, 'content' => $comment->content, 'author_id' => $subject];
            } elseif ($type === 'post') {
                $db->table('starttoo_posts')->where('id', $input['target_id'])->lockForUpdate()->first();
                $detail = app(Posts::class)->detail($input['target_id'], $viewer);
                if ($detail['moderation_hidden']) $this->fail(404, 'POST_NOT_FOUND', '게시물을 찾을 수 없어요.');
                $snapshot = ['id' => $detail['id'], 'content' => $detail['content'], 'version' => $detail['version'], 'author_id' => $subject];
            } else {
                // 상세 조회와 같은 접근 제한을 적용한 뒤 접수 시점의 텍스트만 보관한다.
                $detail = $artworks->detail($input['target_id'], $viewer);
                if ($detail['visibility'] !== 'public' || $detail['moderation_hidden']) $this->fail(404, 'ARTWORK_NOT_FOUND', '작품을 찾을 수 없어요.');
                $snapshot = ['id' => $detail['id'], 'title' => $detail['title'], 'description' => $detail['description'],
                    'version' => $detail['version'], 'author_id' => $subject];
            }
            $openKey = hash('sha256', $viewer.':'.$type.':'.$input['target_id']);
            // 중복 신고 금지: 같은 회원이 같은 대상을 한 번만 신고할 수 있다(처리 · 기각된 뒤에도).
            // 같은 요청의 재전송(request_key 동일)은 위 retry에서 이미 성공으로 돌려준다.
            if ($db->table('starttoo_reports')->where('reporter_id', $viewer)->where('target_type', $type)->where('target_id', $input['target_id'])->exists()) {
                $this->fail(409, 'ALREADY_REPORTED', '이미 신고한 대상이에요. 운영팀이 확인하고 있어요.');
            }
            $existing = $db->table('starttoo_reports')->where('open_key', $openKey)->first();
            $id = $existing?->id;
            if (!$existing) {
                $id = $db->table('starttoo_reports')->insertGetId(['reporter_id' => $viewer, 'target_type' => $type,
                    'target_id' => $input['target_id'], 'subject_user_id' => $subject, 'reason' => $input['reason'],
                    'details' => $input['details'] ?? '', 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'status' => 'pending', 'open_key' => $openKey, 'created_at' => now(), 'updated_at' => now()]);
                $db->table('starttoo_safety_audits')->insert(['actor_type' => 'member', 'actor_user_id' => $viewer,
                    'report_id' => $id, 'target_type' => $type, 'target_id' => $input['target_id'], 'action' => 'report', 'reason' => $input['reason']]);
                $this->autoHide($type, (string) $input['target_id']);
            }
            $result = ['report_id' => (int) $id, 'status' => 'pending', 'duplicate' => $existing !== null];
            $requests->remember($viewer, $input['request_key'], $hash, $result);
            $sessions->authenticate($token, true);
            return $result;
        }, 3);
    }

    /**
     * 내가 신고한 내역(최신 순). 상태: pending 검토 중 · resolved 처리 완료 · dismissed 조치 없이 종료.
     * 대상 미리보기는 접수할 때 남긴 내용에서 가져온다(대상이 지워져도 보인다). 운영자 메모는 주지 않는다.
     */
    public function mine(string $token, array $input, AuthSessions $sessions, Artworks $artworks): array
    {
        $viewer = (int) $artworks->ready($token, $sessions)['account']['id'];
        $page = max(1, min(100000, (int) ($input['page'] ?? 1)));
        $db = app(ProjectDatabase::class)->database();
        $rows = $db->table('starttoo_reports as r')->leftJoin('starttoo_users as u', 'u.id', '=', 'r.subject_user_id')
            ->where('r.reporter_id', $viewer)->orderByDesc('r.id')->offset(($page - 1) * 20)->limit(21)
            ->get(['r.id', 'r.target_type', 'r.reason', 'r.status', 'r.snapshot', 'r.created_at', 'r.updated_at', 'u.nickname', 'u.status as user_status']);
        return [
            'total' => $db->table('starttoo_reports')->where('reporter_id', $viewer)->count(),
            'page' => $page, 'has_more' => $rows->count() > 20,
            'items' => $rows->take(20)->map(function ($r) {
                $snapshot = json_decode((string) $r->snapshot, true) ?: [];
                $preview = '';
                foreach (['title', 'content', 'body', 'nickname'] as $key) {
                    if (is_string($snapshot[$key] ?? null) && trim($snapshot[$key]) !== '') { $preview = trim($snapshot[$key]); break; }
                }
                return [
                    'id' => (int) $r->id, 'target_type' => $r->target_type, 'reason' => $r->reason, 'status' => $r->status,
                    'subject_name' => $r->user_status === 'active' ? ($r->nickname ?? '회원') : '이용할 수 없는 회원',
                    'preview' => mb_substr(preg_replace('/\s+/u', ' ', $preview) ?? '', 0, 80),
                    'created_at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
                    // 처리 · 종료된 시각(검토 중이면 null)
                    'closed_at' => $r->status === 'pending' ? null : \Illuminate\Support\Carbon::parse($r->updated_at)->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * 공개 HTTP 엔드포인트 없이 서버 운영 명령 · 운영 콘솔에서만 호출한다.
     * $notify = false 면 신고자 결과 알림(report_result)을 보내지 않는다(콘솔 신고함 「신고자에게 결과 알림」 끔). 문구는 그대로.
     */
    public function moderate(int $id, string $action, string $operator, string $reason, bool $notify = true): array
    {
        if (Validator::make(compact('id', 'action', 'operator', 'reason'), [
            'id' => ['required', 'integer', 'min:1'], 'action' => ['required', Rule::in(['hide', 'release', 'dismiss'])],
            'operator' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{N}_.@-]+$/u'], 'reason' => ['required', 'string', 'max:1000'],
        ])->fails() || trim($reason) === '') throw new \InvalidArgumentException('처리 동작, 작업자 식별자와 사유를 확인해주세요.');
        $db = app(ProjectDatabase::class)->database();
        return $db->transaction(function () use ($db, $id, $action, $operator, $reason, $notify) {
            $record = $db->table('starttoo_reports')->where('id', $id)->first();
            if (!$record) throw new \InvalidArgumentException('신고를 찾을 수 없습니다.');
            // 앱 변경 작업과 회원 -> 작품 -> 신고 순서로 잠금을 맞춘다.
            $db->table('starttoo_users')->where('id', $record->subject_user_id)->lockForUpdate()->first();
            $table = self::table($record->target_type);
            // 대화 전체 신고는 가릴 대상이 없다: 처리(resolved)·기각만 기록하고, 조치는 메시지·회원 단위로 한다.
            // 결제 예약 신고도 같다(판정은 예약 · 정산 쪽 조치로, 신고는 처리 · 기각만 기록 → 정산 보류가 풀린다)
            // 오픈견적 요청 · 견적은 moderation_hidden 칸이 없다: 숨김은 OpenRequests::moderate(hidden_at · 알림)가 하고 여기서는 신고만 기록한다
            $conversation = in_array($record->target_type, ['consultation', 'reservation', 'open_request', 'open_quote'], true);
            $target = $db->table($table)->where('id', $record->target_id)->lockForUpdate()->first();
            $report = $db->table('starttoo_reports')->where('id', $id)->lockForUpdate()->first();
            if (!$target) throw new \InvalidArgumentException('대상을 찾을 수 없습니다.');
            if ($action === 'dismiss' && $report->status !== 'pending') throw new \InvalidArgumentException('처리 대기 신고만 기각할 수 있습니다.');
            $before = (bool) ($target->moderation_hidden ?? false);
            $hidden = $action === 'dismiss' || $conversation ? $before : $action === 'hide';
            if ($action !== 'dismiss' && !$conversation) {
                $values = ['moderation_hidden' => $hidden];
                // 채팅 메시지 등 수정 시각 칸이 없는 표가 있다(있는 표만 바꾼다)
                if (property_exists($target, 'updated_at')) $values['updated_at'] = now();
                if (in_array($record->target_type, ['artwork', 'post'], true)) $values['version'] = $target->version + 1;
                $db->table($table)->where('id', $record->target_id)->update($values);
                // 커뮤니티 글의 댓글 수는 저장된 칸이라 숨김이 바뀌면 다시 센다
                if ($record->target_type === 'community_comment') Moderation::recountCommunity((int) $target->post_id);
            }
            $status = $action === 'dismiss' ? 'dismissed' : 'resolved';
            $db->table('starttoo_reports')->where('id', $id)->update(['status' => $status, 'open_key' => null, 'updated_at' => now()]);
            $db->table('starttoo_safety_audits')->insert(['actor_type' => 'operator', 'operator' => $operator, 'report_id' => $id,
                'target_type' => $record->target_type, 'target_id' => $record->target_id, 'action' => $action, 'reason' => trim($reason),
                'changes' => json_encode(['moderation_hidden' => [$before, $hidden], 'status' => [$report->status, $status]], JSON_THROW_ON_ERROR)]);
            // 신고한 회원에게 처리 결과 알림(검토 중 → 처리 완료 · 검토 완료로 처음 바뀔 때 한 번). 상대 정보는 담지 않는다.
            if ($report->status === 'pending' && $notify) {
                app(Notifications::class)->notice((int) $report->reporter_id, 'report_result', 'report', (string) $id, $status);
            }
            return ['report_id' => $id, 'status' => $status, 'moderation_hidden' => $hidden];
        }, 3);
    }

    public static function table(string $type): string
    {
        return match ($type) { 'user' => 'starttoo_users', 'post' => 'starttoo_posts', 'comment' => 'starttoo_artwork_comments',
            'post_comment' => 'starttoo_post_comments', 'message' => 'starttoo_messages', 'consultation' => 'starttoo_consultations',
            'review' => 'starttoo_reviews', 'community' => 'starttoo_community_posts',
            'community_comment' => 'starttoo_community_comments', 'used' => 'starttoo_used_items',
            'used_message' => 'starttoo_used_messages', 'reservation' => 'starttoo_rsv_reservations',
            'open_request' => 'starttoo_open_requests', 'open_quote' => 'starttoo_open_quotes', default => 'starttoo_artworks' };
    }

    /**
     * 운영 콘솔 「신고 누적 자동 숨김」: 서로 다른 회원의 미처리 신고가 기준 이상이면 검토 전까지 숨긴다.
     * 회원 자체 · 대화 전체 신고는 자동으로 가리지 않는다(운영자가 판단).
     */
    private function autoHide(string $type, string $targetId): void
    {
        // 오픈견적 요청 · 견적: 신고로 바로 숨기지 않는다(결정 S2). M-OQ-01 「신고 있음」에서 운영이 판단해 숨긴다.
        // 미성년자 · 사진 · 개인정보 신고만 24시간 안에 처리되지 않으면 OpenRequests::sweep 이 자동 숨김(작가 쪽만)
        if (in_array($type, ['user', 'consultation', 'reservation', 'open_request', 'open_quote'], true)) return;
        // 무빙(동영상) 게시물은 콘솔 설정과 관계없이 기준(기본 3건)에 닿으면 검토 중(held)으로 숨긴다(기획서 「검수 · 정책」)
        $video = app(Videos::class)->isVideoTarget($type, $targetId);
        if (!$video && !app(Settings::class)->bool('report_auto_hide')) return;
        $db = app(ProjectDatabase::class)->database();
        $reporters = $db->table('starttoo_reports')->where('target_type', $type)->where('target_id', $targetId)
            ->where('status', 'pending')->distinct()->count('reporter_id');
        if ($reporters < ($video ? max(1, (int) config('starttoo.video_auto_hold_reports')) : Settings::AUTO_HIDE_REPORTS)) return;
        $table = self::table($type);
        $target = $db->table($table)->where('id', $targetId)->lockForUpdate()->first();
        if (!$target || ($target->moderation_hidden ?? true)) return;
        $values = ['moderation_hidden' => true];
        if (in_array($type, ['artwork', 'post'], true)) $values['version'] = $target->version + 1;
        $db->table($table)->where('id', $targetId)->update($values);
        $db->table('starttoo_safety_audits')->insert(['actor_type' => 'system', 'target_type' => $type, 'target_id' => $targetId,
            'action' => 'auto_hide', 'reason' => "미처리 신고 {$reporters}건 누적",
            'changes' => json_encode(['moderation_hidden' => [false, true]], JSON_THROW_ON_ERROR)]);
        if ($video) app(Videos::class)->heldByReports($type, $targetId);
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
