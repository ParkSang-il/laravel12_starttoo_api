<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 운영 DB 전체 초기화(12-16 사용자 결정: 처음부터 실제 사용자처럼 가입 · 등록 · 예약을 다시 시험).
 * 12/11 베타 초기화(BetaWipe)를 넓혀 대신한다. 실행은 starttoo:reset-all 명령으로만, 기본은 미리보기.
 *
 * 범위(12-16 사용자 결정 2차): 운영자가 정한 것은 남기고, 회원 · 작가 · 외부 광고주가 만든 데이터만 지운다.
 * 남기는 것: 관리자 계정 · 감사 로그(초기화 기록 한 줄 추가) · 규칙값 · 휴일 · 콘솔 설정 전체(광고 상품 · 정책 · 앱 버전 등)
 *   · 공지/FAQ · 약관 · 태그 사전 · 추천/금칙어 · 중고 감시어 · 가상 모델.
 * 지우는 것: 회원에 딸린 모든 것 + 특집(작품이 지워지니 통째로) + 외부 광고주 · 모든 광고 · 계약 · 문의 · 통계 + 푸시 발송 기록 + 업로드 파일.
 * 지역 · 스타일 · 부위 코드표는 DB 가 아니라 resources/starttoo/profile-options.json 이라 초기화와 상관없다.
 *
 * 표 분류는 화이트리스트 두 개(KEEP · WIPE)로 한다.
 * starttoo_* 표 중 어디에도 없는 표가 있으면 「분류 안 됨」으로 멈춘다(새 설정 표를 실수로 지우지 않게).
 * starttoo 연결의 starttoo_* 표만 다룬다(migrations 등 다른 표 · 다른 프로젝트 DB 는 보지 않는다).
 * 예외: 큐 표(jobs · failed_jobs)에서 스타투 작업만 비운다(chat-push 큐를 다른 기능과 같이 써서 클래스 이름으로 고른다).
 * 실행 조건(12-17 검토): 오늘 만든 DB 덤프(끝까지 된 것) · 두 플랫폼 점검 모드 · 워커/스케줄러 중지(--workers-stopped)
 */
class StarttooReset
{
    /** 그대로 남기는 표 */
    public const KEEP = [
        // 관리자 계정 · 역할(role 열)
        'starttoo_admins',
        // 가상 모델(AI 피팅)
        'starttoo_fit_models',
        // 앱이 쓰는 기본 목록: 약관 버전 · 조항(가입 동의 화면) · 태그 사전 · 추천/금칙어 · 중고 감시어
        'starttoo_policy_versions', 'starttoo_policy_clauses', 'starttoo_policy_function_clauses',
        'starttoo_tag_dictionary', 'starttoo_search_words', 'starttoo_used_watch_words',
        // 운영자가 정한 값: 콘솔 설정 전체(광고 상품 · 광고 안내 · 광고 정책 · 외부 단가표 · 구글 광고 · 안전 설정 · AI 한도 · 앱 버전) · 규칙값 · 휴일
        'starttoo_settings', 'starttoo_rule_values', 'starttoo_holidays',
        // 공지 · FAQ(작성자는 관리자 번호) · 감사 로그(비우지 않고 초기화 기록 한 줄만 더한다)
        'starttoo_announcements', 'starttoo_faqs', 'starttoo_admin_audit_logs',
    ];

    /** 비우는 표(TRUNCATE, 번호도 1부터) */
    public const WIPE = [
        // 회원 · 로그인 · 본인인증 · 동의
        'starttoo_users', 'starttoo_auth_identities', 'starttoo_auth_sessions', 'starttoo_identity_verifications',
        'starttoo_consent_records', 'starttoo_consent_submissions', 'starttoo_marketing_choices', 'starttoo_user_preferences',
        'starttoo_preference_requests', 'starttoo_used_refresh_tokens',
        // 작가 신청 · 상점 · 판매자 계좌
        'starttoo_artist_applications', 'starttoo_artist_application_events', 'starttoo_shops', 'starttoo_shop_news',
        'starttoo_seller_accounts', 'starttoo_booking_settings', 'starttoo_booking_closures',
        // 작품 · 게시물 · 무빙 · 커뮤니티 · 반응
        'starttoo_artworks', 'starttoo_artwork_images', 'starttoo_artwork_uploads', 'starttoo_artwork_edits',
        'starttoo_artwork_comments', 'starttoo_artwork_interactions', 'starttoo_comment_likes', 'starttoo_comment_requests',
        'starttoo_interaction_requests', 'starttoo_hidden_artworks',
        'starttoo_posts', 'starttoo_post_images', 'starttoo_post_edits', 'starttoo_post_deletions', 'starttoo_post_comments',
        'starttoo_post_comment_likes', 'starttoo_post_comment_requests', 'starttoo_post_likes', 'starttoo_post_like_requests',
        'starttoo_post_saves', 'starttoo_hidden_posts',
        'starttoo_videos', 'starttoo_video_events', 'starttoo_video_views',
        'starttoo_community_posts', 'starttoo_community_comments', 'starttoo_community_likes',
        'starttoo_collections', 'starttoo_collection_items', 'starttoo_follows', 'starttoo_follow_requests',
        'starttoo_reviews', 'starttoo_review_helpfuls', 'starttoo_fit_results',
        'starttoo_feed_events', 'starttoo_feed_seen', 'starttoo_feed_stats', 'starttoo_search_logs',
        // 중고거래
        'starttoo_used_items', 'starttoo_used_keywords', 'starttoo_used_likes', 'starttoo_used_rooms', 'starttoo_used_messages',
        // 상담 · 채팅 · 견적 · 예약 · 확인 건 · 공개 견적
        'starttoo_consultations', 'starttoo_consultation_cases', 'starttoo_consultation_requests', 'starttoo_messages',
        'starttoo_chat_detections', 'starttoo_chat_detection_cases', 'starttoo_quotes',
        'starttoo_bookings', 'starttoo_booking_cases', 'starttoo_booking_restrictions',
        'starttoo_open_requests', 'starttoo_open_quotes', 'starttoo_open_request_views',
        // 결제 예약 · 결제 · 정산 · 포인트 · 타이머
        'starttoo_rsv_projects', 'starttoo_rsv_reservations', 'starttoo_rsv_events', 'starttoo_rsv_appeals', 'starttoo_rsv_fulfillment',
        'starttoo_pay_payments', 'starttoo_pay_refunds', 'starttoo_point_ledger',
        'starttoo_stl_batches', 'starttoo_stl_entries', 'starttoo_stl_company_entries', 'starttoo_stl_payouts', 'starttoo_stl_recon',
        'starttoo_stl_transfers', 'starttoo_timers',
        // 제재 · 신고 · 차단 · 안전 기록 · 예외 조치 기록(결제 예약에 건 조치라 대상과 함께 지운다)
        'starttoo_user_sanctions', 'starttoo_reports', 'starttoo_user_blocks', 'starttoo_safety_audits', 'starttoo_safety_requests',
        'starttoo_admin_actions',
        // 알림 · 푸시 기기 · 발송 기록(콘솔에서 보낸 푸시 캠페인도 회원 대상 발송 기록이라 지운다)
        'starttoo_notifications', 'starttoo_notification_fanouts', 'starttoo_notify_logs', 'starttoo_push_devices',
        'starttoo_push_logs', 'starttoo_push_outbox', 'starttoo_push_campaigns', 'starttoo_push_deliveries', 'starttoo_campaign_deliveries',
        // 광고(운영자 광고도 작가 · 앱 주소를 가리키므로 함께) · 외부 광고주 · 계약 · 광고 문의 · 광고 통계
        'starttoo_ads', 'starttoo_ad_clicks', 'starttoo_ad_views', 'starttoo_ad_daily', 'starttoo_ad_inquiries', 'starttoo_ad_contracts',
        'starttoo_advertisers', 'starttoo_advertiser_tokens',
        // 특집(작가 · 작품을 담으므로 통째로) · 1:1 문의
        'starttoo_features', 'starttoo_feature_blocks', 'starttoo_feature_items', 'starttoo_feature_invites', 'starttoo_feature_saves',
        'starttoo_feature_views', 'starttoo_feature_stats_daily',
        'starttoo_inquiries', 'starttoo_inquiry_messages',
        // 앱 실행 버전 통계(회원 기기) · 테스트 시드
        'starttoo_app_version_stats', 'starttoo_test_seeds', 'starttoo_test_seed_runs',
    ];

    /** STARTTOO 가 쓰는 오브젝트 저장소 경로(버킷을 같이 쓰므로 이 아래만 지운다): 작품 · 증빙 · 피팅 · 프로필 · 영상 */
    public const STORAGE_PREFIXES = ['artwork/starttoo', 'profile/starttoo', 'video/starttoo'];

    /** 로컬 디스크(광고 문의 · 계약 서류 · 광고 영상 원본) */
    public const LOCAL_DIRS = ['ad-inquiries', 'ad-contracts', 'ad-clips'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** starttoo 연결의 starttoo_* 기본 표 */
    private function tables(): array
    {
        return array_map(fn ($r) => (string) $r->t, $this->db()->select(
            "SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'starttoo\\_%' AND table_type = 'BASE TABLE' ORDER BY table_name"));
    }

    /**
     * 미리보기 계획.
     * keep_refs: 남기는 표가 외래 키로 지우는 표를 가리키는 곳(「남기는 표.열 → 지우는 표」). 있으면 실행하지 않는다.
     * @return array{wipe: array<string,int>, keep: array<string,int>, unclassified: string[], missing: string[], keep_refs: string[]}
     */
    public function plan(): array
    {
        $all = $this->tables();
        $keepRefs = [];
        foreach ($this->db()->select('SELECT table_name AS c, column_name AS col, referenced_table_name AS p FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL') as $r) {
            if (in_array($r->c, self::KEEP, true) && in_array($r->p, self::WIPE, true)) $keepRefs[] = "{$r->c}.{$r->col} → {$r->p}";
        }
        $plan = ['wipe' => [], 'keep' => [],
            'unclassified' => array_values(array_diff($all, self::KEEP, self::WIPE)),
            'missing' => array_values(array_diff(self::WIPE, $all)),
            'keep_refs' => $keepRefs];
        foreach ($this->wipeOrder(array_values(array_intersect(self::WIPE, $all))) as $t) $plan['wipe'][$t] = (int) $this->db()->table($t)->count();
        foreach (array_intersect(self::KEEP, $all) as $t) $plan['keep'][$t] = (int) $this->db()->table($t)->count();
        return $plan;
    }

    /**
     * 지우는 순서: 외래 키로 다른 표를 가리키는 표(자식)부터. 외래 키 정보는 information_schema 에서 한 번에 읽는다.
     * @param  string[]  $tables
     * @return string[]
     */
    private function wipeOrder(array $tables): array
    {
        $set = array_flip($tables);
        $parents = []; // 자식 => [부모...]
        foreach ($this->db()->select('SELECT table_name AS c, referenced_table_name AS p FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()') as $r) {
            if (isset($set[$r->c], $set[$r->p]) && $r->c !== $r->p) $parents[$r->c][] = (string) $r->p;
        }
        // 부모 → 자식 수(아직 남은 자식이 없는 표부터 내보낸다)
        $children = array_fill_keys($tables, 0);
        foreach ($parents as $c => $ps) foreach (array_unique($ps) as $p) $children[$p]++;
        $order = [];
        $ready = array_keys(array_filter($children, fn ($n) => $n === 0));
        while ($ready) {
            $t = array_shift($ready);
            $order[] = $t;
            foreach (array_unique($parents[$t] ?? []) as $p) if (--$children[$p] === 0) $ready[] = $p;
        }
        // 순환 참조가 있으면 남은 표를 뒤에 붙인다(외래 키 검사를 끄고 지우므로 막히지 않는다)
        return array_values(array_unique(array_merge($order, $tables)));
    }

    /** 남기는 표가 가리키는 저장소 파일(가상 모델 사진 등, *_path 열) */
    private function keepFiles(): array
    {
        $keep = [];
        $schema = $this->db()->getSchemaBuilder();
        foreach (self::KEEP as $t) {
            if (!$schema->hasTable($t)) continue;
            foreach ($schema->getColumnListing($t) as $col) {
                if ($col !== 'path' && !str_ends_with($col, '_path')) continue;
                foreach ($this->db()->table($t)->whereNotNull($col)->pluck($col) as $p) $keep[ltrim((string) $p, '/')] = true;
            }
        }
        return $keep;
    }

    /**
     * 지울 저장소 · 로컬 파일과 용량. 오브젝트 목록 조회(ListObjects)의 크기를 써서 파일마다 따로 묻지 않는다.
     * @return array{delete: string[], bytes: int, keep: int, local: string[], local_bytes: int}
     */
    public function filePlan(): array
    {
        $keep = $this->keepFiles();
        $delete = [];
        $bytes = 0;
        $kept = 0;
        foreach (self::STORAGE_PREFIXES as $prefix) {
            foreach (Storage::disk('starttoo')->getDriver()->listContents($prefix, true) as $item) {
                if (!$item->isFile()) continue;
                $path = $item->path();
                if (isset($keep[$path])) { $kept++; continue; }
                $delete[] = $path;
                $bytes += (int) ($item->fileSize() ?? 0);
            }
        }
        $local = [];
        $localBytes = 0;
        foreach (self::LOCAL_DIRS as $d) {
            foreach (Storage::disk('local')->allFiles($d) as $f) { $local[] = $f; $localBytes += (int) Storage::disk('local')->size($f); }
        }
        return ['delete' => $delete, 'bytes' => $bytes, 'keep' => $kept, 'local' => $local, 'local_bytes' => $localBytes];
    }

    /**
     * 실제로 지운다. 분류 안 된 표가 있으면 아무것도 하지 않고 예외.
     * $backedUp=false(--skip-backup)면 감사 로그 초기화 기록에 「백업 없음」을 남긴다.
     * @return array{tables: array<string,int>, files_left: int}
     */
    public function execute(callable $log, bool $backedUp = true): array
    {
        $plan = $this->plan();
        if ($plan['unclassified']) throw new \RuntimeException('분류 안 된 표: '.implode(', ', $plan['unclassified']));
        if ($plan['keep_refs']) throw new \RuntimeException('남기는 표가 지우는 표를 가리켜요: '.implode(', ', $plan['keep_refs']));
        $tables = array_keys($plan['wipe']);
        $files = $this->filePlan();
        // 지울 회원 번호 범위(회원 번호 캐시를 지우려고 비우기 전에 읽는다): 지금까지 쓴 가장 큰 번호 = AUTO_INCREMENT − 1.
        // 탈퇴로 지워진 번호도 들어가게 AUTO_INCREMENT 를 보고, 통계 캐시로 낡았을 수 있어 지금 최대 번호와 큰 쪽
        $ai = (int) ($this->db()->selectOne("SELECT AUTO_INCREMENT AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'starttoo_users'")->n ?? 1);
        $maxUserId = max($ai - 1, (int) ($this->db()->table('starttoo_users')->max('id') ?? 0));

        // TRUNCATE 는 DDL 이라 트랜잭션으로 묶이지 않는다. 자식 표부터, 외래 키 검사를 잠시 끈다(이 연결에서만)
        $this->db()->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $t) { $this->db()->statement("TRUNCATE TABLE `{$t}`"); $log("비움: {$t}"); }
        } finally {
            $this->db()->statement('SET FOREIGN_KEY_CHECKS=1');
        }
        // 남기는 공지가 가리키던 푸시 캠페인은 지웠으니 연결만 끊는다(공지 화면의 「보낸 푸시」 상태가 비게)
        if ($this->db()->getSchemaBuilder()->hasColumn('starttoo_announcements', 'push_campaign_id')) {
            $n = $this->db()->table('starttoo_announcements')->whereNotNull('push_campaign_id')->update(['push_campaign_id' => null]);
            $log("공지 푸시 연결 해제: {$n}건");
        }

        foreach (array_chunk($files['delete'], 500) as $chunk) Storage::disk('starttoo')->delete($chunk);
        $log('저장소 파일 삭제: '.count($files['delete']).'개(남김 '.$files['keep'].'개)');
        Storage::disk('local')->delete($files['local']);
        $log('로컬 파일 삭제: '.count($files['local']).'개');

        // 표를 직접 바꿨으니 설정 · 검색어 캐시를 비운다(규칙 값은 요청마다 다시 읽는다)
        app(Settings::class)->forgetCache();
        app(SearchWords::class)->flush();
        foreach (['starttoo:admin:feature-alerts', 'advertiser.slot_stats', 'advertiser.site_stats',
            // 콘솔 숫자 캐시(오늘 할 일 · 메뉴 배지 · 댓글 통계 · 푸시 받을 회원 수)
            'starttoo:admin:today', 'starttoo:admin:badges', 'starttoo:admin:comment-stats'] as $key) Cache::forget($key);
        foreach (['all', 'artist'] as $target) foreach ([':info', ':ad'] as $kind) Cache::forget("starttoo:admin:push-reach:{$target}{$kind}");
        // 번호가 1부터 다시 쓰이므로 지운 회원의 번호 캐시(가입 추천 닉네임 · 오늘/어제 피부 영역 찾기 횟수)가 새 회원에게 가지 않게
        $days = [today()->toDateString(), today()->subDay()->toDateString()];
        for ($id = 1; $id <= $maxUserId; $id++) {
            SignupProfileSeed::forget($id);
            foreach ($days as $day) Cache::forget(Fittings::skinCacheKey($id, $day));
        }
        $log("캐시 비움(회원 번호 1~{$maxUserId} 추천 닉네임 · 피부 영역 찾기 횟수 포함)");

        // 지운 회원 · 예약을 가리키는 스타투 큐 작업(대기 · 실패)
        $jobs = $this->clearStarttooJobs();
        $log("스타투 큐 작업 비움: 대기 {$jobs['jobs']}건 · 실패 {$jobs['failed']}건");

        // 감사 로그는 그대로 두고 초기화 기록 한 줄을 더한다
        $this->db()->table('starttoo_admin_audit_logs')->insert([
            'admin_id' => null, 'admin_name' => 'CLI', 'category' => '설정', 'action' => '전체 초기화(starttoo:reset-all'.($backedUp ? '' : ' · 백업 없음').')', 'target' => '-',
            'changes' => json_encode(['tables' => count($tables), 'rows' => array_sum($plan['wipe']),
                'files' => count($files['delete']) + count($files['local']), 'backup' => $backedUp ? '확인함' : '없음'], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        $after = [];
        foreach ($tables as $t) $after[$t] = (int) $this->db()->table($t)->count();
        $left = $this->filePlan();
        return ['tables' => $after, 'files_left' => count($left['delete']) + count($left['local'])];
    }

    /** 끝난 뒤 남은 것 요약 */
    public function summary(): array
    {
        $count = fn (string $t) => $this->db()->getSchemaBuilder()->hasTable($t) ? (int) $this->db()->table($t)->count() : 0;
        return [
            '관리자 계정' => $count('starttoo_admins'),
            '가상 모델' => $count('starttoo_fit_models'),
            '약관 버전 · 조항' => $count('starttoo_policy_versions').' · '.$count('starttoo_policy_clauses'),
            '태그 사전 · 추천/금칙어 · 중고 감시어' => $count('starttoo_tag_dictionary').' · '.$count('starttoo_search_words').' · '.$count('starttoo_used_watch_words'),
            '콘솔 설정 · 규칙값 · 휴일' => $count('starttoo_settings').' · '.$count('starttoo_rule_values').' · '.$count('starttoo_holidays'),
            '공지 · FAQ' => $count('starttoo_announcements').' · '.$count('starttoo_faqs'),
            '감사 로그(초기화 기록 포함)' => $count('starttoo_admin_audit_logs'),
        ];
    }

    /**
     * 백업을 두는 곳(프로젝트 폴더 기준). 호스트 /home/web/laravel12_starttoo_api 가 컨테이너 /var/www/html 에 그대로 붙어 있어
     * 호스트에서 만든 파일을 명령 안에서 확인할 수 있다. storage/ 는 컨테이너 볼륨(starttoo_storage)이라 호스트 파일이 안 보여 쓰지 않는다.
     */
    public const BACKUP_DIR = 'backups';

    /** 앱 컨테이너 · 큐 워커 · 스케줄러(docker-compose.yml · docker-compose.chat.yml) */
    public const APP_CONTAINER = 'starttoo_app';
    public const WORKER_CONTAINERS = ['starttoo_chat_queue_rt', 'starttoo_chat_queue_media', 'starttoo_chat_scheduler'];

    /** .env 에서 DB 비밀번호를 읽는 키(STARTTOO_DB_PASSWORD 가 없으면 DB_PASSWORD, config/database.php 와 같은 순서) */
    private function passwordKey(): string
    {
        $env = @file_get_contents(base_path('.env')) ?: '';
        return preg_match('/^STARTTOO_DB_PASSWORD=/m', $env) ? 'STARTTOO_DB_PASSWORD' : 'DB_PASSWORD';
    }

    /**
     * 백업 · 복원 명령(미리보기 출력용, 서버의 프로젝트 폴더 /home/web/laravel12_starttoo_api 에서 실행).
     * 비밀번호는 명령 줄 · 화면에 나오지 않게 컨테이너 안에서 .env 를 읽어 MYSQL_PWD 로만 넘긴다. 호스트명은 앱이 쓰는 값(컨테이너 안 이름).
     * @return array<string,string>
     */
    public function backupCommands(string $day): array
    {
        $c = config('database.connections.'.app(ProjectDatabase::class)->connectionName());
        $s3 = config('filesystems.disks.starttoo');
        $dir = self::BACKUP_DIR;
        $file = "{$dir}/starttoo-db-{$day}.sql";
        $key = $this->passwordKey();
        // 바깥이 작은따옴표(sh -c '…')라 안에서는 작은따옴표를 쓰지 않는다. 값을 감싼 큰따옴표 · 작은따옴표(\047) · CR 을 뗀다
        $pwd = 'MYSQL_PWD="$(grep -m1 "^'.$key.'=" .env | cut -d= -f2- | tr -d \"\\\\047\\\\r)"';
        $conn = sprintf('-h %s -P %s -u %s', $c['host'] ?? '127.0.0.1', $c['port'] ?? 3306, $c['username'] ?? 'root');
        // MariaDB 클라이언트에는 --set-gtid-purged 가 없어 있을 때만 붙인다
        $gtid = '$(mysqldump --help 2>/dev/null | grep -q set-gtid-purged && echo --set-gtid-purged=OFF)';
        // --routines 는 빼 둔다: 스타투 DB 에는 저장 프로시저가 없고, 계정에 권한이 없으면 덤프 전체가 실패한다
        $dump = "mysqldump {$conn} --single-transaction {$gtid} --default-character-set=utf8mb4 --no-tablespaces --triggers {$c['database']}";
        $app = self::APP_CONTAINER;
        // 로컬 파일은 컨테이너 볼륨 안에 있어 컨테이너 안에서 묶는다(없는 폴더는 뺀다)
        $localRoot = rtrim(Storage::disk('local')->path(''), '/');
        $localDirs = array_values(array_filter(self::LOCAL_DIRS, fn ($d) => is_dir("{$localRoot}/{$d}")));
        return [
            'DB 백업(앱 컨테이너의 mysqldump)' => "mkdir -p {$dir} && docker exec -i -w /var/www/html {$app} sh -c '{$pwd} {$dump}' > {$file}",
            'DB 백업(앱 컨테이너에 mysqldump 가 없으면: MySQL 컨테이너로)' => "mkdir -p {$dir} && {$pwd} docker exec -i -e MYSQL_PWD <MySQL 컨테이너 이름> sh -c '{$dump}' > {$file}"
                .'   # 이름은 docker ps --filter network=db_network 로 확인. 호스트명이 안 맞으면 -h 127.0.0.1',
            'DB 복원(문제가 생기면)' => "docker exec -i -w /var/www/html {$app} sh -c '{$pwd} mysql {$conn} --default-character-set=utf8mb4 {$c['database']}' < {$file}",
            '오브젝트 저장소(경로마다)' => sprintf('aws s3 sync s3://%s/<경로> %s/starttoo-storage-%s/<경로> --endpoint-url %s   # <경로> = %s',
                $s3['bucket'] ?? 'starttoo', $dir, $day, $s3['endpoint'] ?? '<엔드포인트>', implode(' · ', self::STORAGE_PREFIXES)),
            '로컬 파일(광고 문의 · 계약 · 광고 영상)' => $localDirs
                ? sprintf('mkdir -p %s && docker exec -w /var/www/html %s tar czf %s/starttoo-local-%s.tgz -C %s %s', $dir, $app, $dir, $day, $localRoot, implode(' ', $localDirs))
                : '없음(로컬 폴더가 비어 있어 건너뜀)',
        ];
    }

    /** 서버 시간대(Asia/Seoul) 기준 날짜 */
    private static function seoulDay(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, 'Asia/Seoul')->toDateString();
    }

    /** 덤프 파일(.sql · .sql.gz) 끝 1KB 에 「-- Dump completed」가 있는지. gz 는 풀어 가며 끝부분만 남긴다 */
    private function dumpCompleted(string $full): bool
    {
        if (str_ends_with($full, '.gz')) {
            $h = @gzopen($full, 'rb');
            if (!$h) return false;
            $tail = '';
            while (!gzeof($h)) {
                $chunk = gzread($h, 1 << 20);
                // 잘린 gz 는 gzeof 가 끝내 true 가 되지 않을 수 있다 → 더 못 읽으면 멈춘다
                if ($chunk === false || $chunk === '') break;
                $tail = substr($tail.$chunk, -1024);
            }
            gzclose($h);
        } else {
            $h = @fopen($full, 'rb');
            if (!$h) return false;
            fseek($h, max(0, filesize($full) - 1024));
            $tail = (string) stream_get_contents($h);
            fclose($h);
        }
        return str_contains($tail, '-- Dump completed');
    }

    /**
     * --require-backup 확인(모두 통과해야 실행).
     * - 경로는 컨테이너 안(/var/www/html 기준)에서 보여야 한다. 상대 경로는 프로젝트 폴더 기준
     * - 오늘(Asia/Seoul) 만든 것
     * - 최소 하나는 DB 덤프 파일(.sql · .sql.gz)이고, 끝 1KB 안에 「-- Dump completed」(덤프가 끝까지 됐다는 표시)
     * - 폴더는 안 파일 크기 합 > 0
     * @param  string[]  $paths
     * @return array{error: ?string, ok: string[]} ok = 확인한 경로(컨테이너 안 경로 · 크기)
     */
    public function checkBackups(array $paths): array
    {
        $ok = [];
        $dump = false;
        $today = now('Asia/Seoul')->toDateString();
        foreach ($paths as $path) {
            $full = str_starts_with($path, '/') ? $path : base_path($path);
            if (!file_exists($full)) {
                return ['error' => "컨테이너 안에서 안 보여요: {$full}. 호스트 프로젝트 폴더의 ".self::BACKUP_DIR.'/ 에 두세요'
                    .'(storage/ 는 컨테이너 볼륨이라 호스트에서 만든 파일이 안 보여요).', 'ok' => $ok];
            }
            if (self::seoulDay((int) filemtime($full)) !== $today) {
                return ['error' => "오늘 만든 백업이 아니에요: {$path}(".Carbon::createFromTimestamp((int) filemtime($full), 'Asia/Seoul')->format('Y-m-d H:i').')', 'ok' => $ok];
            }
            if (is_dir($full)) {
                $bytes = 0;
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS)) as $f) $bytes += $f->getSize();
                if ($bytes <= 0) return ['error' => "빈 폴더예요(파일 크기 합 0): {$path}", 'ok' => $ok];
                $ok[] = "{$full}(폴더 · ".number_format($bytes / 1048576, 1).'MB)';
                continue;
            }
            if (preg_match('/\.sql(\.gz)?$/', $full)) {
                if (!$this->dumpCompleted($full)) return ['error' => "DB 덤프가 끝까지 되지 않았어요(끝에 「-- Dump completed」 없음): {$path}", 'ok' => $ok];
                $dump = true;
            } elseif (filesize($full) <= 0) {
                return ['error' => "빈 파일이에요: {$path}", 'ok' => $ok];
            }
            $ok[] = "{$full}(".number_format(filesize($full) / 1048576, 1).'MB)';
        }
        if (!$dump) return ['error' => 'DB 덤프 파일(.sql · .sql.gz)이 --require-backup 에 하나는 있어야 해요(폴더만으로는 안 돼요).', 'ok' => $ok];
        return ['error' => null, 'ok' => $ok];
    }

    // ── 실행 중 다른 처리 막기(점검 모드 · 워커 · 스타투 큐) ────────────────

    /** 두 플랫폼 모두 점검 모드인지(앱 API 503, StarttooDatabase 미들웨어) */
    public function maintenanceOn(): bool
    {
        $v = app(AppVersions::class);
        foreach (array_keys(AppVersions::PLATFORMS) as $pf) if (!$v->policy($pf)['maintenance']) return false;
        return true;
    }

    /** 두 플랫폼 점검 모드 켜기 · 끄기(콘솔 「앱 버전」과 같은 저장) + 감사 로그 */
    public function setMaintenance(bool $on): void
    {
        $v = app(AppVersions::class);
        foreach (array_keys(AppVersions::PLATFORMS) as $pf) $v->save($pf, ['maintenance' => $on], null);
        app(AdminAudit::class)->record((object) ['id' => null, 'name' => 'CLI'], '설정', '앱 버전 정책 저장',
            'iOS · Android 점검 모드 '.($on ? '켜기' : '끄기').'(starttoo:maintenance)');
    }

    /**
     * 큐 표(jobs · failed_jobs)에서 스타투 작업만: 작업 클래스 이름(payload 의 displayName)에 Starttoo 가 든 것(App\Jobs\*Starttoo*).
     * chat-push 큐를 다른 기능(streetcat 등)과 같이 써서 본문이 아니라 클래스 이름만, 대소문자를 구분해 본다.
     */
    private function starttooJobs(bool $failed)
    {
        $conn = $failed ? config('queue.failed.database') : config('queue.connections.database.connection');
        $table = $failed ? config('queue.failed.table', 'failed_jobs') : config('queue.connections.database.table', 'jobs');
        return DB::connection($conn)->table($table)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.displayName')) LIKE BINARY ?", ['%Starttoo%']);
    }

    /** 이보다 오래 잡혀 있는 작업은 죽은 워커가 남긴 예약(큐 retry_after 가 지나 다른 워커가 다시 가져갈 수 있는 상태) */
    private function staleBefore(): int
    {
        return now()->getTimestamp() - (int) config('queue.connections.database.retry_after', 360);
    }

    /** @return array{waiting: int, running: int, stale: int, failed: int} */
    public function queueState(): array
    {
        $stale = $this->staleBefore();
        return [
            'waiting' => (clone $this->starttooJobs(false))->whereNull('reserved_at')->count(),
            // 워커가 지금 잡고 있는 작업: 있으면 워커가 아직 돌고 있다
            'running' => (clone $this->starttooJobs(false))->where('reserved_at', '>=', $stale)->count(),
            // 죽은 워커가 남긴 예약: 실행을 막지 않고 같이 비운다
            'stale' => (clone $this->starttooJobs(false))->where('reserved_at', '<', $stale)->count(),
            'failed' => $this->starttooJobs(true)->count(),
        ];
    }

    /** 스타투 대기 작업(죽은 워커가 남긴 예약 포함) · 실패 작업 비우기(지운 회원 · 예약을 가리키는 작업이 나중에 돌지 않게) */
    private function clearStarttooJobs(): array
    {
        return ['jobs' => $this->starttooJobs(false)->delete(), 'failed' => $this->starttooJobs(true)->delete()];
    }
}
