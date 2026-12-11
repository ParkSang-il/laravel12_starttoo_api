<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * 2-12·2-13 아티스트 전환 신청과 심사.
 * 상태: submitted 접수 → reviewing 심사 중 → approved 승인 / needs_changes 보완 요청 / rejected 반려.
 * 보완 요청·반려된 신청서는 회원이 고쳐 다시 제출한다(이력 보존).
 * 심사는 서버 명령(starttoo:artist-review)으로 처리한다. 관리자 웹은 이후 단계.
 */
class ArtistApplications
{
    public const STATUSES = ['submitted', 'reviewing', 'needs_changes', 'approved', 'rejected'];
    private const MIN_PHOTOS = 3;
    private const MAX_PHOTOS = 12;

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function show(int $userId): array
    {
        $row = $this->db()->table('starttoo_artist_applications')->where('user_id', $userId)->first();
        $user = $this->db()->table('starttoo_users')->where('id', $userId)->first(['nickname', 'artist_status']);
        return [
            'identity' => app(IdentityVerifications::class)->summary($userId),
            'license_required' => (bool) config('starttoo.artist_license_required'),
            'regions' => app(Profiles::class)->options()['regions'],
            'artist_status' => $user->artist_status ?? null,
            'nickname' => $user->nickname ?? '',
            'application' => $row ? $this->view($row) : null,
            'limits' => ['min_photos' => self::MIN_PHOTOS, 'max_photos' => self::MAX_PHOTOS],
        ];
    }

    /** 신청서 제출(처음 또는 보완·반려 후 다시 제출). */
    public function submit(int $userId, array $input): array
    {
        // 이전 앱이 보낸 별도 활동명은 사용하지 않는다. 사람의 표시 이름은 닉네임 하나다.
        $input['activity_name'] = $this->db()->table('starttoo_users')->where('id', $userId)->value('nickname');
        $regions = array_column(app(Profiles::class)->options()['regions'], 'id');
        foreach (['activity_name', 'bio', 'portfolio_link', 'license_number'] as $field) {
            if (is_string($input[$field] ?? null)) $input[$field] = trim($input[$field]);
        }
        $licenseRequired = (bool) config('starttoo.artist_license_required');
        $validator = Validator::make($input, [
            'activity_name' => ['required', 'string', 'min:2', 'max:20'],
            'region' => ['required', 'string', Rule::in($regions)],
            'bio' => ['required', 'string', 'min:10', 'max:300'],
            'portfolio_link' => ['nullable', 'string', 'max:300'],
            // 새로 올린 사진(media_id)과 이전 제출 사진(keep_paths)을 순서대로 합쳐 3~12장
            'media_ids' => ['present', 'array', 'max:'.self::MAX_PHOTOS], 'media_ids.*' => ['uuid', 'distinct'],
            'keep_paths' => ['sometimes', 'array', 'max:'.self::MAX_PHOTOS], 'keep_paths.*' => ['string', 'distinct'],
            'license_number' => [$licenseRequired ? 'required' : 'nullable', 'string', 'max:40'],
            'license_media_id' => [$licenseRequired ? 'required' : 'nullable', 'uuid'],
        ]);
        if ($validator->fails()) {
            $this->fail(422, 'INVALID_ARTIST_APPLICATION', '신청서 내용을 확인해주세요.');
        }
        $input = $validator->validated();
        if (!app(IdentityVerifications::class)->summary($userId)['verified']) {
            $this->fail(409, 'IDENTITY_REQUIRED', '휴대폰 본인인증을 먼저 진행해주세요.');
        }

        return $this->db()->transaction(function () use ($userId, $input) {
            $user = $this->db()->table('starttoo_users')->where('id', $userId)->lockForUpdate()->first();
            $input['activity_name'] = $user->nickname;
            if ($user->artist_status === 'approved') $this->fail(409, 'ALREADY_ARTIST', '이미 아티스트로 활동 중이에요.');
            $row = $this->db()->table('starttoo_artist_applications')->where('user_id', $userId)->lockForUpdate()->first();
            if ($row && in_array($row->status, ['submitted', 'reviewing'], true)) {
                $this->fail(409, 'ARTIST_APPLICATION_IN_REVIEW', '심사 중인 신청서가 있어요. 결과를 기다려주세요.');
            }
            // 이전 제출 사진 중 남길 것만 유지한다.
            $previous = $row ? json_decode($row->portfolio_paths, true, 512, JSON_THROW_ON_ERROR) : [];
            $keep = array_values(array_intersect($input['keep_paths'] ?? [], $previous));
            $claimed = app(ArtworkUploads::class)->claim($userId, $input['media_ids']);
            $paths = [...$keep, ...array_map(fn ($id) => $claimed[$id], $input['media_ids'])];
            if (count($paths) < self::MIN_PHOTOS || count($paths) > self::MAX_PHOTOS) {
                $this->fail(422, 'INVALID_ARTIST_APPLICATION', '포트폴리오 사진은 '.self::MIN_PHOTOS.'~'.self::MAX_PHOTOS.'장 올려주세요.');
            }
            $licensePath = $row?->license_path;
            if (!empty($input['license_media_id'])) {
                $licensePath = app(ArtworkUploads::class)->claim($userId, [$input['license_media_id']])[$input['license_media_id']];
            }
            $values = [
                'status' => 'submitted', 'activity_name' => $input['activity_name'], 'region' => $input['region'],
                'bio' => $input['bio'], 'portfolio_link' => $input['portfolio_link'] ?? null,
                'portfolio_paths' => json_encode($paths, JSON_THROW_ON_ERROR),
                'license_number_enc' => !empty($input['license_number']) ? Crypt::encryptString($input['license_number']) : $row?->license_number_enc,
                'license_path' => $licensePath, 'submitted_at' => now(), 'updated_at' => now(),
            ];
            if ($row) {
                $version = (int) $row->version + 1;
                $this->db()->table('starttoo_artist_applications')->where('id', $row->id)->update([...$values, 'version' => $version]);
                $id = (int) $row->id;
                // 빠진 이전 사진은 지운다.
                app(ArtworkPhotos::class)->delete(array_values(array_diff($previous, $keep)));
            } else {
                $version = 1;
                $id = $this->db()->table('starttoo_artist_applications')->insertGetId([...$values, 'user_id' => $userId, 'version' => 1, 'created_at' => now()]);
            }
            $this->event($id, 'submitted', $version > 1 ? '수정해 다시 제출' : null, 'member', $version);
            app(Notifications::class)->notice($userId, 'artist_review', 'artist_app', (string) $id, 'submitted');
            return $this->view($this->db()->table('starttoo_artist_applications')->where('id', $id)->first());
        });
    }

    /** 운영자 심사 결정. reviewing·needs_changes·rejected는 사유를 남긴다. */
    public function review(int $id, string $status, string $operator, ?string $note): array
    {
        if (!in_array($status, ['reviewing', 'needs_changes', 'approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('상태는 reviewing, needs_changes, approved, rejected 중 하나예요.');
        }
        if (in_array($status, ['needs_changes', 'rejected'], true) && trim((string) $note) === '') {
            throw new \InvalidArgumentException('보완 요청·반려는 --note로 사유를 적어주세요.');
        }
        if (trim($operator) === '') throw new \InvalidArgumentException('--operator로 처리자 이름을 적어주세요.');
        return $this->db()->transaction(function () use ($id, $status, $operator, $note) {
            $row = $this->db()->table('starttoo_artist_applications')->where('id', $id)->lockForUpdate()->first();
            if (!$row) throw new \InvalidArgumentException('신청서를 찾을 수 없어요.');
            if (!in_array($row->status, ['submitted', 'reviewing'], true)) {
                throw new \InvalidArgumentException("이미 결정된 신청서예요({$row->status}). 회원이 다시 제출하면 심사할 수 있어요.");
            }
            $this->db()->table('starttoo_artist_applications')->where('id', $id)->update([
                'status' => $status, 'review_note' => $note ? trim($note) : null,
                'reviewed_at' => $status === 'reviewing' ? $row->reviewed_at : now(), 'updated_at' => now(),
            ]);
            if ($status === 'approved') {
                $this->db()->table('starttoo_users')->where('id', $row->user_id)
                    ->update(['artist_status' => 'approved', 'artist_approved_at' => now(), 'artist_revoked_at' => null, 'updated_at' => now()]);
                // 승인과 함께 신청서 내용으로 상점을 만들어 둔다.
                app(Studios::class)->open((int) $row->user_id, $row);
                // 정산 계좌가 이미 확인돼 있으면 판매자 등록도 승인(결제 예약 견적 열림)
                app(Sellers::class)->refreshStatus((int) $row->user_id);
                // 자격 철회 뒤 다시 승인: 철회 때 숨긴 작품 · 도안만 다시 공개(작가가 직접 숨긴 것은 그대로)
                $this->db()->table('starttoo_artworks')->where('user_id', $row->user_id)->where('revoked_hidden', true)
                    ->update(['visibility' => 'public', 'revoked_hidden' => false, 'updated_at' => now()]);
            }
            $this->event($id, $status, $note ? trim($note) : null, 'operator:'.trim($operator), (int) $row->version);
            // 심사 단계마다 신청자에게 알림·푸시를 보낸다.
            app(Notifications::class)->notice((int) $row->user_id, 'artist_review', 'artist_app', (string) $id, $status);
            return ['id' => $id, 'user_id' => (int) $row->user_id, 'status' => $status];
        });
    }

    /** 소명 기간(작가 약관 제23조 제2항). 2026-12-11 결정: 예외 없이 소명 요청 → 7일 → 철회 */
    public const REVOKE_NOTICE_DAYS = 7;

    /**
     * 운영 콘솔 「자격 철회」 = 소명 요청. 바로 철회하지 않는다.
     * 작가에게 사유와 기한(7일)을 알리고, 기한이 지나면 타이머(artist_revoke)가 executeRevoke 로 철회한다.
     * 그 사이 운영자가 소명을 받아들이면 cancelRevoke 로 거둔다. 소명은 1:1 문의로 받는다.
     * @return array{due_at: string}
     */
    public function requestRevoke(int $applicationId, string $operator, string $reason, int $adminId): array
    {
        $reason = trim($reason);
        if ($reason === '') throw new \InvalidArgumentException('철회 사유를 적어주세요.');
        if (trim($operator) === '') throw new \InvalidArgumentException('처리자 이름이 없어요.');
        $due = now()->addDays(self::REVOKE_NOTICE_DAYS);
        $row = $this->db()->transaction(function () use ($applicationId, $operator, $reason, $adminId, $due) {
            $row = $this->db()->table('starttoo_artist_applications')->where('id', $applicationId)->lockForUpdate()->first();
            if (!$row) throw new \InvalidArgumentException('신청서를 찾을 수 없어요.');
            $user = $this->db()->table('starttoo_users')->where('id', $row->user_id)->lockForUpdate()->first(['id', 'artist_status']);
            if (($user->artist_status ?? null) !== 'approved') throw new \InvalidArgumentException('승인된 아티스트만 자격을 철회할 수 있어요.');
            if ($row->revoke_requested_at) throw new \InvalidArgumentException('이미 소명 요청 중이에요. 기한이 지나면 자동으로 철회돼요.');
            $this->db()->table('starttoo_artist_applications')->where('id', $row->id)->update([
                'revoke_requested_at' => now(), 'revoke_due_at' => $due, 'revoke_reason' => $reason,
                'revoke_operator' => mb_substr(trim($operator), 0, 60), 'revoke_admin_id' => $adminId, 'updated_at' => now(),
            ]);
            app(Timers::class)->schedule('artist_revoke', 'artist_app', (int) $row->id, $due, [], (string) now()->timestamp);
            $this->event((int) $row->id, 'revoke_requested', $reason, 'operator:'.trim($operator), (int) $row->version);
            return $row;
        });
        try {
            app(Notifications::class)->notice((int) $row->user_id, 'artist_review', 'artist_app', (string) $applicationId, 'revoke_requested');
        } catch (\Throwable $e) {
            report($e);
        }
        return ['due_at' => $due->toIso8601String()];
    }

    /** 소명을 받아들여 철회 요청을 거둔다 */
    public function cancelRevoke(int $applicationId, string $operator, string $note): void
    {
        if (trim($note) === '') throw new \InvalidArgumentException('거두는 사유(소명 내용)를 적어주세요.');
        $row = $this->db()->transaction(function () use ($applicationId, $operator, $note) {
            $row = $this->db()->table('starttoo_artist_applications')->where('id', $applicationId)->lockForUpdate()->first();
            if (!$row || !$row->revoke_requested_at) throw new \InvalidArgumentException('소명 요청 중인 건이 아니에요.');
            $this->db()->table('starttoo_artist_applications')->where('id', $row->id)->update([
                'revoke_requested_at' => null, 'revoke_due_at' => null, 'revoke_reason' => null,
                'revoke_operator' => null, 'revoke_admin_id' => null, 'updated_at' => now(),
            ]);
            app(Timers::class)->cancel('artist_revoke', 'artist_app', (int) $row->id);
            $this->event((int) $row->id, 'revoke_cancelled', trim($note), 'operator:'.trim($operator), (int) $row->version);
            return $row;
        });
        try {
            app(Notifications::class)->notice((int) $row->user_id, 'artist_review', 'artist_app', (string) $applicationId, 'revoke_cancelled');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * 소명 기간 중인 작가인지(작가 약관 제23조 제2항). 이 기간에는 새 견적 발송과 고객 결제를 막고,
     * 확정된 예약 · 작품 노출 · 상담 채팅 · 광고는 철회가 확정되기 전까지 그대로 둔다.
     */
    public function revokePending(int $userId): bool
    {
        return $this->db()->table('starttoo_artist_applications')->where('user_id', $userId)->whereNotNull('revoke_requested_at')->exists();
    }

    /** 운영자 「철회 확정」: 소명을 받아들이지 않기로 했으면 기한 전이라도 바로 철회한다 */
    public function confirmRevoke(int $applicationId, string $operator, string $note, int $adminId): array
    {
        $note = trim($note);
        if ($note === '') throw new \InvalidArgumentException('확정 사유(소명을 받아들이지 않는 이유)를 적어주세요.');
        $row = $this->db()->table('starttoo_artist_applications')->where('id', $applicationId)->first();
        if (!$row || !$row->revoke_requested_at) throw new \InvalidArgumentException('소명 요청 중인 건이 아니에요.');
        $done = $this->revoke($applicationId, $operator, (string) $row->revoke_reason, $adminId);
        // 철회가 실제로 끝난 뒤에만 확정 이력을 남긴다
        $this->event((int) $row->id, 'revoke_confirmed', $note, 'operator:'.trim($operator), (int) $row->version);
        return $done;
    }

    /** 타이머(artist_revoke): 소명 기한이 지난 건을 철회한다. 이미 거뒀거나 처리됐으면 아무것도 하지 않는다(멱등) */
    public function executeRevoke(int $applicationId): ?array
    {
        $row = $this->db()->table('starttoo_artist_applications')->where('id', $applicationId)->first();
        if (!$row || !$row->revoke_requested_at || !$row->revoke_due_at || \Illuminate\Support\Carbon::parse($row->revoke_due_at)->isFuture()) return null;
        $status = $this->db()->table('starttoo_users')->where('id', $row->user_id)->value('artist_status');
        if ($status !== 'approved') return null;
        return $this->revoke($applicationId, (string) $row->revoke_operator, (string) $row->revoke_reason, (int) $row->revoke_admin_id);
    }

    /**
     * 자격 철회 실행(소명 기한이 지난 뒤 executeRevoke, 또는 운영자 「철회 확정」 confirmRevoke 에서만 부른다).
     * - 회원 artist_status = revoked → 작품 · 도안 등록, 상점, 상담, 예약, 광고 등 아티스트 기능이 닫힌다
     * - 공개 작품 · 도안을 숨긴다(revoked_hidden 표시, 다시 승인하면 되돌림). 무빙 피드 · 상점 · 검색에서도 빠진다
     * - 시술하지 않은 결제 예약 · 박스페이 작품은 전액 환불, 정산은 보류(작가 약관 제24조 제2항)
     * - 진행 중인 상담은 종료, 기존 방식 예약은 취소(고객에게 채팅 · 알림), 작가 광고는 게시 중지 · 심사 중이면 반려, 중고 글 숨김
     * - 신청서는 「반려」 + 철회 사유로 바꿔 둔다: 이전 버전 앱에서도 사유를 보고 다시 신청할 수 있다
     * @return array{artworks: int, consultations: int, bookings: int, ads: int, reservations: int, projects: int, held: int}
     */
    private function revoke(int $applicationId, string $operator, string $reason, int $adminId): array
    {
        $reason = trim($reason);
        if ($reason === '') throw new \InvalidArgumentException('철회 사유를 적어주세요.');
        $userId = $this->db()->transaction(function () use ($applicationId, $operator, $reason) {
            $row = $this->db()->table('starttoo_artist_applications')->where('id', $applicationId)->lockForUpdate()->first();
            if (!$row) throw new \InvalidArgumentException('신청서를 찾을 수 없어요.');
            $user = $this->db()->table('starttoo_users')->where('id', $row->user_id)->lockForUpdate()->first(['id', 'artist_status']);
            if (($user->artist_status ?? null) !== 'approved') throw new \InvalidArgumentException('승인된 아티스트만 자격을 철회할 수 있어요.');
            $this->db()->table('starttoo_users')->where('id', $row->user_id)
                ->update(['artist_status' => 'revoked', 'artist_revoked_at' => now(), 'updated_at' => now()]);
            $this->db()->table('starttoo_artist_applications')->where('id', $row->id)
                ->update(['status' => 'rejected', 'review_note' => $reason, 'reviewed_at' => now(),
                    'revoke_requested_at' => null, 'revoke_due_at' => null, 'updated_at' => now()]);
            // 운영자가 기한 전에 확정했으면 남은 타이머를 끈다
            app(Timers::class)->cancel('artist_revoke', 'artist_app', (int) $row->id);
            $this->db()->table('starttoo_artworks')->where('user_id', $row->user_id)->where('visibility', 'public')
                ->update(['visibility' => 'hidden', 'revoked_hidden' => true, 'updated_at' => now()]);
            $this->event((int) $row->id, 'revoked', $reason, 'operator:'.trim($operator), (int) $row->version);
            return (int) $row->user_id;
        });

        $artworks = (int) $this->db()->table('starttoo_artworks')->where('user_id', $userId)->where('revoked_hidden', true)->count();
        // 상담 · 예약 · 광고 정리는 하나가 실패해도 철회 자체는 유지하고 나머지를 계속한다
        $bookings = $consultations = $ads = $reservations = $projects = $held = 0;
        // 결제 예약(새 예약) · 박스페이: 전액 환불 + 정산 보류. 상담 종료보다 먼저(채팅 안내가 남도록)
        try {
            ['reservations' => $reservations, 'projects' => $projects, 'held' => $held]
                = app(ReservationActions::class)->cancelForRevokedArtist($userId, $adminId, $reason);
        } catch (\Throwable $e) { report($e); }
        try { $bookings = app(Bookings::class)->cancelForRevokedArtist($userId); } catch (\Throwable $e) { report($e); }
        try { $consultations = app(Consultations::class)->closeForRevokedArtist($userId); } catch (\Throwable $e) { report($e); }
        // 중고거래 판매 글은 숨김으로(다시 승인돼도 판매자가 직접 연다). 거래 채팅은 판매자 자격이 없으면 읽기 전용이 된다.
        try { app(UsedTrades::class)->hideForRevokedArtist($userId); } catch (\Throwable $e) { report($e); }
        $adService = app(ArtistAds::class);
        foreach ($this->db()->table('starttoo_ads')->where('artist_id', $userId)->whereNotNull('product')->get() as $ad) {
            try {
                $state = $adService->state($ad);
                if (in_array($state, ['running', 'scheduled', 'paused'], true)) {
                    $adService->suspend((int) $ad->id, '아티스트 자격이 철회되어 광고 게시를 중지했어요.');
                    $ads++;
                } elseif ($state === 'reviewing') {
                    $adService->reject((int) $ad->id, '아티스트 자격이 철회되어 광고를 진행할 수 없어요.', $adminId);
                    $ads++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        try {
            app(Notifications::class)->notice($userId, 'artist_review', 'artist_app', (string) $applicationId, 'revoked');
        } catch (\Throwable $e) {
            report($e);
        }
        return compact('artworks', 'consultations', 'bookings', 'ads', 'reservations', 'projects', 'held');
    }

    /** 서버 명령용 목록·상세(실명 포함). */
    public function operatorList(?string $status, int $limit): array
    {
        return $this->db()->table('starttoo_artist_applications as a')->join('starttoo_users as u', 'u.id', '=', 'a.user_id')
            ->when($status, fn ($q) => $q->where('a.status', $status))
            ->orderBy('a.submitted_at')->limit($limit)
            ->get(['a.id', 'a.user_id', 'u.nickname', 'a.activity_name', 'a.region', 'a.status', 'a.version', 'a.submitted_at'])
            ->map(fn ($r) => (array) $r)->all();
    }

    public function operatorDetail(int $id): ?array
    {
        $row = $this->db()->table('starttoo_artist_applications')->where('id', $id)->first();
        if (!$row) return null;
        return [...$this->view($row), 'user_id' => (int) $row->user_id,
            'real_name' => app(IdentityVerifications::class)->realName((int) $row->user_id),
            'license_number' => $row->license_number_enc ? Crypt::decryptString($row->license_number_enc) : null,
            'license_url' => $row->license_path ? app(MediaUrls::class)->url($row->license_path, 1080) : null];
    }

    private function view(object $row): array
    {
        $paths = json_decode($row->portfolio_paths, true, 512, JSON_THROW_ON_ERROR);
        return [
            'id' => (int) $row->id, 'status' => $row->status, 'version' => (int) $row->version,
            'activity_name' => $this->db()->table('starttoo_users')->where('id', $row->user_id)->value('nickname') ?? $row->activity_name,
            'region' => $row->region, 'bio' => $row->bio,
            'portfolio_link' => $row->portfolio_link,
            'photos' => array_map(fn ($p) => ['path' => $p, 'url' => app(MediaUrls::class)->url($p, 500)], $paths),
            'has_license' => $row->license_number_enc !== null,
            'review_note' => $row->review_note,
            'submitted_at' => $row->submitted_at, 'reviewed_at' => $row->reviewed_at,
            'events' => $this->db()->table('starttoo_artist_application_events')->where('application_id', $row->id)
                ->orderByDesc('id')->limit(30)->get(['status', 'note', 'version', 'created_at'])
                ->map(fn ($e) => ['status' => $e->status, 'note' => $e->note, 'version' => (int) $e->version, 'created_at' => $e->created_at])->all(),
        ];
    }

    private function event(int $id, string $status, ?string $note, string $actor, int $version): void
    {
        $this->db()->table('starttoo_artist_application_events')->insert([
            'application_id' => $id, 'status' => $status, 'note' => $note, 'actor' => $actor, 'version' => $version, 'created_at' => now(),
        ]);
    }

    private function fail(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status));
    }
}
