<?php

use App\Models\Project;
use App\Services\ProjectDatabase;
use Illuminate\Support\Facades\Artisan;

Artisan::command('project:migrate {code=streetcat} {--pretend} {--force}', function () {
    $connection = app(ProjectDatabase::class)->configuredConnection($this->argument('code'));

    return $this->call('migrate', [
        '--database' => $connection,
        '--path' => 'database/project-migrations',
        '--pretend' => $this->option('pretend'),
        '--force' => $this->option('force'),
    ]);
})->purpose('Migrate only the allowlisted project database, without legacy tables');

Artisan::command('project:create {code=streetcat} {name?}', function () {
    $code = $this->argument('code');

    return app(ProjectDatabase::class)->run($code, function () use ($code) {
        $name = $this->argument('name') ?: config('platform.projects.'.$code.'.name');
        $project = Project::firstOrCreate(['code' => $code], ['name' => $name]);
        $this->info($project->wasRecentlyCreated ? '프로젝트를 등록했습니다.' : '이미 등록된 프로젝트입니다.');

        return 0;
    });
})->purpose('Register a project inside its own previously migrated database');

Artisan::command('project:seed-nicknames {code=streetcat}', function () {
    app(ProjectDatabase::class)->run($this->argument('code'), function () {
        app(\Database\Seeders\NicknameWordSeeder::class)->run();
    });
    $this->info('닉네임 단어를 등록했습니다.');
    return 0;
})->purpose('Seed nickname words only in the allowlisted project database');

Artisan::command('project:purge-group-media {code=streetcat} {--limit=500}', function () {
    $limit = max(1, min(1000, (int) $this->option('limit')));
    $count = app(ProjectDatabase::class)->run($this->argument('code'), fn () => app(\App\Services\GroupMediaService::class)->purge($limit));
    $this->info('Purged media count: '.$count);
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('project:purge-group-media streetcat')->hourly()->withoutOverlapping();

// 갱신 응답 복구 기한이 지난 암호문과 만료된 세션을 정리한다.
Artisan::command('starttoo:purge-auth', function () {
    app(ProjectDatabase::class)->run('starttoo', function () {
        $sessions = app(ProjectDatabase::class)->database()->table('starttoo_auth_sessions');
        (clone $sessions)->where('retry_until', '<=', now())->update(['previous_result' => null]);
        (clone $sessions)->where(function ($query) {
            $query->where('absolute_expires_at', '<=', now())->orWhere('idle_expires_at', '<=', now());
        })->delete();
    });
    $this->info('만료된 STARTTOO 인증 정보를 정리했습니다.');
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:purge-auth')->everyMinute()->withoutOverlapping();

// 무빙(동영상) 정리: 24시간 안에 다 못 올린 업로드 · 게시물이 지워진 영상 파일 · 보관 기간 지난 원본 · 준비 끝 7일 알림
Artisan::command('starttoo:videos-sweep', function () {
    $out = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\Videos::class)->sweep());
    $this->info(json_encode($out));
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:videos-sweep')->hourly()->withoutOverlapping(30);

// 앱이 꺼진 사이 조각이 다 올라간 무빙 업로드를 서버가 마무리(합치기 → 변환)
Artisan::command('starttoo:videos-complete', function () {
    $n = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\Videos::class)->completeUploaded());
    $this->info("completed {$n}");
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:videos-complete')->everyMinute()->withoutOverlapping(5);

// 홈 추천 기록 정리: 90일 지난 노출 · 체류 원본, 30일 지난 본 기록(docs/feed-ranking.md)
Artisan::command('starttoo:feed-events-prune', function () {
    $out = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\FeedEvents::class)->prune());
    $this->info(json_encode($out));
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:feed-events-prune')->dailyAt('04:30')->withoutOverlapping(60);

// 검색 · 태그 관리: 30일 지난 검색어 기록 정리(인기 검색어는 최근 24시간만 쓴다)
Artisan::command('starttoo:search-logs-prune', function () {
    $n = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\SearchWords::class)->prune());
    $this->info("deleted {$n}");
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:search-logs-prune')->dailyAt('04:40')->withoutOverlapping(30);

// 채팅 감지 기록: 3년 보관 후 삭제(처리방침 제2조 표 「채팅 감지 기록」 · 소비자 분쟁처리 기록 기준)
Artisan::command('starttoo:chat-detections-prune', function () {
    $n = app(ProjectDatabase::class)->run('starttoo', function () {
        $db = app(ProjectDatabase::class)->database();
        $cut = now()->subYears(3);
        $d = $db->table('starttoo_chat_detections')->where('created_at', '<', $cut)->delete();
        $c = $db->table('starttoo_chat_detection_cases')->where('status', 'resolved')->where('resolved_at', '<', $cut)->delete();
        return $d + $c;
    });
    $this->info("deleted {$n}");
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:chat-detections-prune')->dailyAt('04:50')->withoutOverlapping(30);

// 적립금 소멸 30일 전 알림(서비스 약관 제33조, 규칙값 points.expire_notice_days). 낮 시간에 보낸다
Artisan::command('starttoo:points-expire-notice', function () {
    $n = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\Points::class)->notifyExpiring());
    $this->info("notified {$n}");
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:points-expire-notice')->dailyAt('11:00')->withoutOverlapping(30);

// 한 번만: 이 수정 전에 시술 전 취소된 예약의 상담 건이 「예약 확정」으로 남은 것을 「상담 중」으로(ReservationStates::reopenCase 와 같은 규칙)
Artisan::command('starttoo:reopen-cancelled-cases {--execute}', function () {
    return app(ProjectDatabase::class)->run('starttoo', function () {
        $db = app(ProjectDatabase::class)->database();
        $rows = $db->table('starttoo_rsv_reservations as r')->join('starttoo_quotes as q', 'q.id', '=', 'r.quote_id')
            ->join('starttoo_consultation_cases as c', 'c.id', '=', 'q.case_id')
            ->whereIn('r.status', \App\Services\Starttoo\ReservationStates::CANCELLED)->where('c.status', 'booked')
            ->get(['r.id as rid', 'r.status', 'c.id as case_id', 'q.consultation_id']);
        // 같은 건에 더 최근의 살아 있는 예약이 있으면 건드리지 않는다
        $rows = $rows->filter(fn ($x) => !$db->table('starttoo_rsv_reservations as r')->join('starttoo_quotes as q', 'q.id', '=', 'r.quote_id')
            ->where('q.case_id', $x->case_id)->whereNotIn('r.status', \App\Services\Starttoo\ReservationStates::CANCELLED)->exists());
        $this->table(['예약', '상태', '상담 건', '상담방'], $rows->map(fn ($x) => [$x->rid, $x->status, $x->case_id, $x->consultation_id])->all());
        if (!$this->option('execute')) { $this->warn('미리보기예요. 바꾸려면 --execute'); return 0; }
        foreach ($rows->unique('case_id') as $x) {
            $db->table('starttoo_consultation_cases')->where('id', $x->case_id)->where('status', 'booked')->update(['status' => 'consulting', 'updated_at' => now()]);
            $db->table('starttoo_consultations')->where('id', $x->consultation_id)->where('current_case_id', $x->case_id)->update(['status' => 'consulting']);
        }
        $this->info('되돌림 '.$rows->unique('case_id')->count().'건');
        return 0;
    });
});

// 한 번만: 이 수정 전에 시술 뒤 끝난 예약(완료 · 노쇼 · 잔금 미결제)과 끝난 박스페이 작품(완성 · 해지)의 상담 건이
// 「예약 확정」으로 남은 것을 「완료」로(ReservationStates::completeCase 와 같은 규칙)
Artisan::command('starttoo:complete-finished-cases {--execute}', function () {
    return app(ProjectDatabase::class)->run('starttoo', function () {
        $db = app(ProjectDatabase::class)->database();
        $rows = $db->table('starttoo_rsv_reservations as r')->join('starttoo_quotes as q', 'q.id', '=', 'r.quote_id')
            ->join('starttoo_consultation_cases as c', 'c.id', '=', 'q.case_id')
            ->leftJoin('starttoo_rsv_projects as p', 'p.id', '=', 'r.project_id')
            ->where('c.status', 'booked')
            ->where(fn ($w) => $w->where(fn ($n) => $n->whereNull('r.project_id')->whereIn('r.status', \App\Services\Starttoo\ReservationStates::FINISHED))
                // 박스페이: 작품이 끝났을 때만(진행 중이면 그대로)
                ->orWhere(fn ($b) => $b->whereNotNull('r.project_id')->whereIn('p.status', ['finished', 'terminated'])))
            ->get(['r.id as rid', 'r.status', 'p.status as project', 'c.id as case_id', 'q.consultation_id']);
        // 같은 건에 아직 끝나지 않은 예약이 있으면 건드리지 않는다
        $rows = $rows->filter(fn ($x) => !$db->table('starttoo_rsv_reservations as r')->join('starttoo_quotes as q', 'q.id', '=', 'r.quote_id')
            ->leftJoin('starttoo_rsv_projects as p', 'p.id', '=', 'r.project_id')
            ->where('q.case_id', $x->case_id)
            ->where(fn ($w) => $w->whereNotIn('r.status', \App\Services\Starttoo\ReservationStates::TERMINAL)->orWhere('p.status', 'active'))->exists());
        $this->table(['예약', '상태', '작품', '상담 건', '상담방'], $rows->map(fn ($x) => [$x->rid, $x->status, $x->project ?? '-', $x->case_id, $x->consultation_id])->all());
        if (!$this->option('execute')) { $this->warn('미리보기예요. 바꾸려면 --execute'); return 0; }
        foreach ($rows->unique('case_id') as $x) {
            $db->table('starttoo_consultation_cases')->where('id', $x->case_id)->where('status', 'booked')->update(['status' => 'completed', 'updated_at' => now()]);
            $db->table('starttoo_consultations')->where('id', $x->consultation_id)->where('current_case_id', $x->case_id)->update(['status' => 'completed']);
        }
        $this->info('완료로 바꿈 '.$rows->unique('case_id')->count().'건');
        return 0;
    });
});

// 기기 실확인용(2026-12-11 결정 9-2): 테스트 고객 1명 = 본인인증 완료(만 19세 이상), 테스트 작가 1명 = 판매자 승인 · 계좌 확인 완료.
// 회원 번호 또는 닉네임. 기본은 미리보기, --execute 로 기록한다. 기록은 provider='test' 로 남고 베타 전체 삭제(starttoo:beta-wipe) 대상이다.
// 지급대행 셀러 번호는 가짜(test-작가번호)라 실제 지급은 되지 않는다(결제 · 잔금 · 노쇼 · 박스페이 해지 확인용).
Artisan::command('starttoo:device-test-accounts {customer} {artist} {--execute}', function () {
    return app(ProjectDatabase::class)->run('starttoo', function () {
        $db = app(ProjectDatabase::class)->database();
        $find = fn (string $key) => $db->table('starttoo_users')
            ->where(ctype_digit($key) ? 'id' : 'nickname', ctype_digit($key) ? (int) $key : $key)->first(['id', 'nickname', 'status', 'artist_status']);
        $customer = $find((string) $this->argument('customer'));
        $artist = $find((string) $this->argument('artist'));
        if (!$customer || !$artist) { $this->error('회원을 찾지 못했어요: '.(!$customer ? 'customer ' : '').(!$artist ? 'artist' : '')); return 1; }
        if ($customer->id === $artist->id) { $this->error('고객과 작가는 다른 계정이어야 해요.'); return 1; }
        if ($artist->artist_status !== 'approved') { $this->error("작가 #{$artist->id}({$artist->nickname})는 작가 승인 상태가 아니에요(artist_status={$artist->artist_status}). 콘솔에서 작가 승인부터 해 주세요."); return 1; }
        $this->table(['역할', '회원', '닉네임', '기록할 내용'], [
            ['고객', $customer->id, $customer->nickname, '본인인증(test) · 실명 테스트고객 · 생년월일 1990-01-01(만 19세 이상)'],
            ['작가', $artist->id, $artist->nickname, '본인인증(test) · 실명 테스트작가 / 판매자 개인 · 토스뱅크 테스트 계좌 · 예금주 확인 · 셀러 승인'],
        ]);
        if (!$this->option('execute')) { $this->warn('미리보기예요. 기록하려면 --execute 를 붙여 다시 실행하세요.'); return 0; }

        $pii = app(\App\Services\Starttoo\Pii::class);
        $identity = fn (int $id, string $name) => $db->table('starttoo_identity_verifications')->updateOrInsert(['user_id' => $id], [
            // person_hash 는 비워 둔다: 실제 본인인증과 겹쳐 IDENTITY_IN_USE 가 나지 않도록
            'provider' => 'test', 'person_hash' => null,
            'name_enc' => \Illuminate\Support\Facades\Crypt::encryptString($name), 'phone_enc' => null,
            // 저장 형식은 Y-m-d(IdentityVerifications::isAdult)
            'birth_enc' => \Illuminate\Support\Facades\Crypt::encryptString('1990-01-01'),
            'verified_at' => now(), 'created_at' => now(),
        ]);
        $db->transaction(function () use ($db, $pii, $identity, $customer, $artist) {
            $identity((int) $customer->id, '테스트고객');
            $identity((int) $artist->id, '테스트작가');
            $row = [
                'seller_type' => 'individual', 'partner_type' => 'WHT_PAYER',
                'provider' => app(\App\Services\Starttoo\PayoutProviders::class)->name(), 'provider_seller_id' => 'test-'.$artist->id, 'provider_synced_at' => now(),
                'bank_account' => $pii->encryptJson(['bank' => 'TOSS', 'number' => '100000000000', 'holder' => '테스트작가']),
                'bank_code' => 'TOSS', 'account_last4' => '0000', 'holder_name' => '테스트작가', 'holder_verified_at' => now(), 'kyc_status' => 'verified',
                'business_info' => $pii->encryptJson(['email' => 'device-test-'.$artist->id.'@starttoo.invalid']),
                'status' => 'approved', 'approved_at' => now(), 'last_error' => null, 'updated_at' => now(),
            ];
            if ($db->table('starttoo_seller_accounts')->where('artist_id', $artist->id)->exists()) {
                $db->table('starttoo_seller_accounts')->where('artist_id', $artist->id)->update($row);
            } else {
                $db->table('starttoo_seller_accounts')->insert($row + ['artist_id' => $artist->id, 'created_at' => now()]);
            }
        });
        $adult = app(\App\Services\Starttoo\IdentityVerifications::class)->isAdult((int) $customer->id);
        $this->info("기록 완료 · 고객 #{$customer->id} 성인 확인=".($adult ? '예' : '아니오').' · 작가 #'.$artist->id.' 셀러 '.$db->table('starttoo_seller_accounts')->where('artist_id', $artist->id)->value('status'));
        return 0;
    });
});

// 베타 직전 초기화(회원 · 회원 데이터 · 저장소 파일). 기본은 미리보기.
// 실행: --execute --backup=<백업 파일 경로> --confirm=BETA-WIPE 세 가지를 모두 줘야 지운다.
Artisan::command('starttoo:beta-wipe {--execute} {--backup=} {--confirm=}', function () {
    return app(ProjectDatabase::class)->run('starttoo', function () {
        $w = app(\App\Services\Starttoo\BetaWipe::class);
        $tables = $w->wipeTables();
        $this->info('남기는 테이블: '.implode(', ', \App\Services\Starttoo\BetaWipe::KEEP));
        $this->table(['비울 테이블', '현재 건수'], collect($tables)->map(fn ($n, $t) => [$t, $n])->values()->all());
        $this->info('비울 테이블 '.count($tables).'개, 지울 행 '.array_sum($tables).'건');
        $plan = $w->storagePlan();
        $local = $w->localPlan();
        $this->info('저장소: 지울 파일 '.count($plan['delete']).'개 · 남길 파일 '.$plan['keep'].'개('.implode(', ', \App\Services\Starttoo\BetaWipe::STORAGE_PREFIXES).') · 로컬 '.count($local).'개');

        if (!$this->option('execute')) { $this->warn('미리보기만 했어요. 지우지 않았습니다.'); return 0; }
        $backup = (string) $this->option('backup');
        if ($backup === '' || !is_file($backup) || filesize($backup) < 1024) { $this->error('--backup 에 DB 백업 파일 경로를 주세요(1KB 이상 파일이어야 해요).'); return 1; }
        if ($this->option('confirm') !== 'BETA-WIPE') { $this->error('--confirm=BETA-WIPE 를 함께 주세요.'); return 1; }

        $result = $w->execute(fn ($m) => $this->line($m));
        $bad = array_filter($result['tables'], fn ($n) => $n !== 0);
        $this->table(['테이블', '남은 건수'], collect($result['tables'])->map(fn ($n, $t) => [$t, $n])->values()->all());
        $this->info('남은 파일: '.$result['files_left'].'개');
        if ($bad || $result['files_left'] > 0) { $this->error('0건이 아닌 곳이 있어요: '.implode(', ', array_keys($bad))); return 1; }
        $this->info('모든 테이블 0건 · 파일 0개 확인');
        return 0;
    });
});

// 금칙어 목록 파일(resources/starttoo/banned-words.txt)을 다시 넣는다(이미 있는 단어는 건너뜀, 콘솔에서 지운 것도 다시 들어간다)
Artisan::command('starttoo:banned-words-import', function () {
    $lines = file(resource_path('starttoo/banned-words.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $n = app(ProjectDatabase::class)->run('starttoo', function () use ($lines) {
        $words = app(\App\Services\Starttoo\SearchWords::class);
        $added = 0;
        foreach ($lines as $w) {
            $w = trim($w);
            if ($w === '' || str_starts_with($w, '#')) continue;
            if ($words->add('ban', $w)) $added++;
        }
        return $added;
    });
    $this->info("added {$n}");
    return 0;
});

// 특집: 답 없는 제안 → 빠짐, 예약 → 게시(작가에게 알림), 기간 끝 → 종료
Artisan::command('starttoo:features-tick', function () {
    $out = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\Features::class)->tick());
    $this->info(json_encode($out));
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:features-tick')->everyTenMinutes()->withoutOverlapping(10);

// 특집 샘플 7개(주소 sample-…): 서버에 있는 승인 작가의 공개 작품 · 도안 · 무빙을 담고 동의는 「수락」으로 넣는다(알림 없음).
// 다시 실행하면 지우고 새로 만든다. --clear 는 샘플만 지운다(직접 만든 특집은 그대로).
Artisan::command('starttoo:features-sample {--clear}', function () {
    $samples = app(\App\Services\Starttoo\FeatureSamples::class);
    if ($this->option('clear')) {
        $n = app(ProjectDatabase::class)->run('starttoo', fn () => $samples->clear());
        $this->info("샘플 특집 {$n}개를 지웠어요.");
        return 0;
    }
    try {
        $made = app(ProjectDatabase::class)->run('starttoo', fn () => $samples->seed());
    } catch (\RuntimeException $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $label = ['live' => '게시 중', 'scheduled' => '예약', 'draft' => '섭외 중', 'ended' => '종료'];
    $this->table(['주소', '제목', '상태'], array_map(fn ($m) => [$m['slug'], $m['title'], $label[$m['status']] ?? $m['status']], $made));
    return 0;
});

// database 캐시는 만료된 줄을 읽을 때만 지운다: 다시 안 읽는 키(추천 세션 순서 등)가 쌓이지 않게 매일 정리
Artisan::command('cache:prune-database', function () {
    $store = config('cache.stores.'.config('cache.default'));
    if (($store['driver'] ?? null) !== 'database') { $this->info('database 캐시가 아님'); return 0; }
    $db = \Illuminate\Support\Facades\DB::connection($store['connection'] ?? null);
    $total = 0;
    foreach ([$store['table'] ?? 'cache', $store['lock_table'] ?? 'cache_locks'] as $table) {
        do {
            $n = $db->table($table)->where('expiration', '<', time())->limit(5000)->delete();
            $total += $n;
        } while ($n === 5000);
    }
    $this->info("만료 캐시 {$total}줄 삭제");
    return 0;
})->purpose('Delete expired rows from the database cache store');
\Illuminate\Support\Facades\Schedule::command('cache:prune-database')->dailyAt('04:40');
require __DIR__.'/starttoo_console.php';
require __DIR__.'/starttoo_push_console.php';
require __DIR__.'/starttoo_admin_console.php';
require __DIR__.'/starttoo_smoke_console.php';
require __DIR__.'/starttoo_test_console.php';

Artisan::command('starttoo:push-send', function () {
    app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\PushSender::class)->recover());
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:push-send')->everyMinute()->withoutOverlapping(10);

// 중고거래: 정지 기간이 끝난 회원 풀기(글 다시 보이기 · 「제한이 풀렸어요」 알림)
Artisan::command('starttoo:used-bans', function () {
    $n = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\UsedOperations::class)->liftExpired());
    $this->info("lifted {$n}");
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:used-bans')->everyMinute()->withoutOverlapping(5);

// 중고거래: 90일 넘게 판매 중인 글 상태 확인 알림 · 14일 뒤에도 그대로면 판매자 숨김
Artisan::command('starttoo:used-stale', function () {
    $out = app(ProjectDatabase::class)->run('starttoo', fn () => app(\App\Services\Starttoo\UsedOperations::class)->sweepStale());
    $this->info(json_encode($out));
    return 0;
});
\Illuminate\Support\Facades\Schedule::command('starttoo:used-stale')->dailyAt('10:00')->withoutOverlapping(30);
