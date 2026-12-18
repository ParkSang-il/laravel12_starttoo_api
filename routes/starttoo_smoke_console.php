<?php

use App\Services\ProjectDatabase;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
| 배포 뒤 점검(2026-12-16, 회원 상세 500 재발 방지): 관리자 GET 화면 전체 + 앱 API GET 을 내부 요청으로 부르고 500 을 찾는다.
| - 운영 데이터를 바꾸지 않는다: 스타투 DB 트랜잭션 하나 안에서 (회원 토큰 발급 → 요청 전부) 하고 끝에 되돌린다.
|   관리자 세션 파일 하나만 만들었다가 지운다. 내려받기(엑셀 · 파일 · 사업자등록증)는 감사 기록 · 파일 전송이라 부르지 않는다.
| - 관리자: 첫 운영자 계정(사용 중지 안 된 가장 작은 번호)으로 가장. 앱: 트랜잭션 안에서 만든 점검용 작가 · 고객으로(실제 회원 행 잠금 없음).
| - 되돌린 뒤 감사 기록(접속)에 실행 한 줄을 남긴다. Ctrl+C · 종료 신호에도 되돌리고 세션을 지운다.
| - 파라미터가 필요한 관리자 화면은 표마다 최신 행 하나로. 앱 API 는 파라미터 없는 GET 만(목록 · 내 정보 등).
| - 결과: 500(과 그 밖의 5xx)만 실패. 401 · 403 · 404 · 422 · 429 는 그 화면의 정상 응답으로 본다.
| 실행: docker exec -w /var/www/html starttoo_app php artisan starttoo:smoke
*/
Artisan::command('starttoo:smoke {--only= : admin 또는 api 만} {--show-pass : 통과한 주소도 출력}', function () {
    $kernel = app(HttpKernel::class);
    $projects = app(ProjectDatabase::class);
    $conn = $projects->configuredConnection('starttoo');
    $db = \Illuminate\Support\Facades\DB::connection($conn);
    $only = (string) $this->option('only');
    $pass = 0;
    $fail = [];

    // 접속 IP 제한이 켜져 있으면 허용 목록의 첫 주소에서 온 것으로 부른다
    $allowed = array_values(array_filter(array_map('trim', explode(',', (string) config('starttoo.admin_allowed_ips')))));
    $ip = $allowed ? explode('/', $allowed[0])[0] : '127.0.0.1';

    $call = function (string $label, string $uri, array $headers = [], array $cookies = []) use ($kernel, $ip, &$pass, &$fail) {
        $server = ['REMOTE_ADDR' => $ip, 'HTTPS' => 'on', 'HTTP_ACCEPT' => 'text/html,application/json'];
        foreach ($headers as $k => $v) $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        $request = Request::create(url($uri), 'GET', [], $cookies, [], $server);
        try {
            $response = $kernel->handle($request);
            $status = $response->getStatusCode();
            $error = $response->exception ?? null;
        } catch (\Throwable $e) {
            $status = 500;
            $error = $e;
        }
        if ($status >= 500) {
            $where = $error ? get_class($error) . ': ' . $error->getMessage() . ' @ ' . str_replace(base_path() . '/', '', $error->getFile()) . ':' . $error->getLine() : '';
            $fail[] = [$label, $uri, $status, mb_strimwidth($where, 0, 400, '…')];
            $this->line("<error>실패 {$status}</error> {$label} {$uri}" . ($where !== '' ? "\n    {$where}" : ''));
        } else {
            $pass++;
            if ($this->option('show-pass')) $this->line("<info>통과 {$status}</info> {$label} {$uri}");
        }
    };

    $sessionId = null;
    $adminId = null;
    $counts = ['admin' => 0, 'api' => 0];
    // 운영 데이터 되돌리기 · 만든 콘솔 세션 지우기. 정상 종료 · 예외 · Ctrl+C · 종료 신호 어느 쪽이든 한 번은 돈다
    $cleanup = function () use ($db, &$sessionId) {
        while ($db->transactionLevel() > 0) $db->rollBack();
        if ($sessionId) app('session')->driver()->getHandler()->destroy($sessionId);
        $sessionId = null;
    };
    if (extension_loaded('pcntl')) {
        $this->trap([SIGINT, SIGTERM], function () use ($cleanup) {
            $cleanup();
            $this->warn('중단: 데이터를 되돌리고 콘솔 세션을 지웠어요');
            exit(130);
        });
    }
    $db->beginTransaction();
    try {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RouteItem $r) => in_array('GET', $r->methods(), true));

        // ── 관리자 화면 ──
        if ($only === '' || $only === 'admin') {
            $admin = $projects->run('starttoo', fn () => $db->table('starttoo_admins')->whereNull('disabled_at')->orderBy('id')->first(['id', 'email']));
            if (!$admin) {
                $this->warn('운영자 계정이 없어 관리자 화면은 건너뜀');
            } else {
                // 콘솔 로그인 세션(파일 세션)을 하나 만들고 쿠키로 보낸다(EncryptCookies 가 푸는 형식)
                $store = app('session')->driver();
                $store->setId(null);
                $store->start();
                $adminId = (int) $admin->id;
                $store->put(['admin_id' => $adminId, 'admin_seen_at' => time()]);
                $store->save();
                $sessionId = $store->getId();
                $name = config('session.cookie');
                $cookie = [$name => app('encrypter')->encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()) . $sessionId, false)];

                // 파라미터가 필요한 화면: 표마다 최신 행 하나(uuid 번호인 표는 만든 시각 순)
                $latest = fn (string $table, string $order = 'id', ?callable $where = null) => $projects->run('starttoo', function () use ($db, $table, $order, $where) {
                    $q = $db->table($table);
                    if ($where) $where($q);
                    return $q->orderByDesc($order)->value('id');
                });
                $params = [
                    'admin.members.show' => fn () => ($id = $latest('starttoo_users')) ? ['id' => $id] : null,
                    'admin.payments.show' => fn () => ($id = $latest('starttoo_rsv_reservations')) ? ['id' => $id] : null,
                    'admin.videos.play' => fn () => ($id = $latest('starttoo_videos', 'created_at', fn ($q) => $q->whereNotNull('hls_path'))) ? ['id' => $id] : null,
                ];
                $skip = ['admin.login', 'admin.ad-sales.file', 'admin.ad-sales.cert'];
                foreach ($routes as $r) {
                    $name = (string) $r->getName();
                    if (!str_starts_with($name, 'admin.') || in_array($name, $skip, true) || str_ends_with($name, '.export')) continue;
                    if ($name === 'admin.contents.show') {
                        foreach (\App\Services\Starttoo\Moderation::TYPES as $type => $def) {
                            if (!in_array($type, ['artwork', 'post', 'review', 'community', 'used'], true)) continue;
                            $id = $latest($def['table'], $def['uuid'] ? 'created_at' : 'id');
                            if ($id) $call($name, route($name, ['type' => $type, 'id' => $id], false), [], $cookie);
                        }
                        continue;
                    }
                    if ($r->parameterNames()) {
                        $p = isset($params[$name]) ? $params[$name]() : null;
                        if (!$p) { $this->line("<comment>건너뜀</comment> {$name} (파라미터 값 없음)"); continue; }
                        $call($name, route($name, $p, false), [], $cookie);
                        continue;
                    }
                    $call($name, route($name, [], false), [], $cookie);
                }
            }
        }

        $counts['admin'] = $pass + count($fail);

        // ── 앱 API(파라미터 없는 GET) : 점검용 작가 · 고객 회원으로 ──
        // 실제 회원으로 로그인하면 login() 의 회원 행 잠금이 이 트랜잭션 끝까지 남아 그 회원의 쓰기가 막힌다.
        // 그래서 트랜잭션 안에서 점검용 회원을 새로 만들어 쓴다(끝에 되돌리므로 남지 않는다). 실제 회원 행은 읽지도 잠그지도 않는다.
        if ($only === '' || $only === 'api') {
            // 스타투 앱 경로만. api/v1/projects/{projectCode}/… (me · support-messages · groups · broadcasting/auth)는
            // 다른 앱(공용 projects 표가 있는 DB)용이라 스타투 앱은 부르지 않는다(스타투는 auth/me · realtime/auth 를 쓴다).
            $api = $routes->filter(fn (RouteItem $r) => str_starts_with($r->uri(), 'api/v1/projects/starttoo/')
                && $r->parameterNames() === []);
            foreach (['작가' => true, '고객' => false] as $role => $artist) {
                $tokens = $projects->run('starttoo', function () use ($db, $artist) {
                    $tokens = app(\App\Services\Starttoo\AuthSessions::class)->login('smoke', (string) \Illuminate\Support\Str::uuid());
                    $id = (int) $tokens['account']['id'];
                    $db->table('starttoo_users')->where('id', $id)->update([
                        'nickname' => 'smoke' . $id, 'display_name' => 'smoke' . $id,
                        'terms_version' => config('starttoo.terms_version'), 'profile_completed_at' => now(),
                        'artist_status' => $artist ? 'approved' : null, 'artist_approved_at' => $artist ? now() : null,
                    ]);
                    if ($artist) {
                        $db->table('starttoo_shops')->insert(['user_id' => $id, 'activity_name' => 'smoke' . $id,
                            'region' => app(\App\Services\Starttoo\Profiles::class)->options()['regions'][0]['id'] ?? '',
                            'bio' => '', 'consult_status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
                    }
                    return $tokens;
                });
                $bearer = ['Authorization' => 'Bearer ' . $tokens['access_token']];
                foreach ($api as $r) {
                    $call("{$role}(점검용)", '/' . str_replace('{projectCode}', 'starttoo', $r->uri()), $bearer);
                }
            }
        }
        $counts['api'] = $pass + count($fail) - $counts['admin'];
    } finally {
        $cleanup();
    }

    // 되돌린 뒤(트랜잭션 밖) 감사 기록 한 줄: 화면 열람(개인정보 포함) 흔적은 되돌려지므로 실행 사실을 따로 남긴다
    $projects->run('starttoo', function () use ($db, $adminId, $counts, $fail) {
        $admin = $adminId ? $db->table('starttoo_admins')->where('id', $adminId)->first() : null;
        app(\App\Services\Starttoo\AdminAudit::class)->record($admin, '접속',
            'starttoo:smoke 실행 · 가장한 운영자 #' . ($adminId ?? '-') . " · 관리자 {$counts['admin']} · API {$counts['api']} · 실패 " . count($fail),
            '-', '127.0.0.1');
    });

    $this->newLine();
    $this->line(($fail ? '<error>' : '<info>') . '통과 ' . $pass . ' / 실패 ' . count($fail) . ($fail ? '</error>' : '</info>'));
    return $fail ? 1 : 0;
})->purpose('배포 뒤 관리자 화면 · 앱 API GET 의 500 점검(데이터 변경 없음)');
