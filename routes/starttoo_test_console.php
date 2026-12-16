<?php

use App\Services\ProjectDatabase;
use App\Services\Starttoo\TestSeeds;
use Illuminate\Support\Facades\Artisan;

/*
| 기기 테스트용 더미 데이터(2026-12-16 사용자 결정: 운영 서버에 넣고 테스트 뒤 삭제). 설명은 App\Services\Starttoo\TestSeeds.
| 넣기:  docker exec -it -w /var/www/html starttoo_app php artisan starttoo:seed-test --customer=A --artist=B
| 지우기: docker exec -it -w /var/www/html starttoo_app php artisan starttoo:seed-test --purge
| 다시 넣으면 살아 있는 이전 실행을 먼저 지운다(쌓이지 않게). 지우기 전 개수를 보여 주고 확인을 묻는다(--force 면 묻지 않음).
*/
Artisan::command('starttoo:seed-test {--customer= : 테스트 고객 A 회원 번호} {--artist= : 테스트 작가 B 회원 번호} {--purge : 만든 더미 데이터 지우기} {--force : 확인 묻지 않음}', function () {
    return app(ProjectDatabase::class)->run('starttoo', function () {
        $this->warn('A · B 는 테스트 전용 계정이어야 해요(정리할 때 실행 뒤 생긴 A · B 제한 · 제재도 지우고, B 캘린더에 가짜 예약이 들어가요).');
        $this->warn('000097 마이그레이션 직후라면 2분 지나서 실행해 주세요(앱 서버가 추적 표를 알아보는 데 최대 1~2분).');
        $seeds = app(TestSeeds::class);
        $runs = $seeds->liveRuns();

        $purge = function () use ($seeds, $runs): bool {
            if ($runs->isEmpty()) { $this->line('지울 더미 데이터가 없어요.'); return true; }
            $this->line('지울 실행: '.$runs->map(fn ($r) => "#{$r->id}(A U-{$r->customer_id} · B U-{$r->artist_id})")->implode(', '));
            $rows = [];
            foreach ($seeds->purgePlan($runs) as [$name, $q]) {
                if ($name !== '@kept' && ($n = (clone $q)->count()) > 0) $rows[] = [$name, $n];
            }
            $this->table(['표', '지울 행'], $rows);
            if (!$this->option('force') && !$this->confirm('위 행을 지울까요? A · B 계정과 원래 있던 데이터는 남아요.')) return false;
            $done = $seeds->purge($runs);
            $this->table(['표', '처리'], array_map(fn ($k, $v) => [$k, $v], array_keys($done), $done));
            $this->info('정리를 마쳤어요.');
            return true;
        };

        if ($this->option('purge')) return $purge() ? 0 : 1;

        $a = filter_var($this->option('customer'), FILTER_VALIDATE_INT);
        $b = filter_var($this->option('artist'), FILTER_VALIDATE_INT);
        if (!$a || !$b) { $this->error('--customer=고객A번호 --artist=작가B번호 를 적어주세요.'); return 1; }
        if ($problem = $seeds->check($a, $b)) { $this->error($problem); return 1; }
        if ($runs->isNotEmpty()) {
            $this->warn('이전 더미 데이터가 남아 있어 먼저 지워요.');
            if (!$purge()) return 1;
        }
        $made = $seeds->seed($a, $b);
        $this->table(['항목', '번호', '용도'], $made);
        $this->line('예약 B-번호 · 오픈견적 요청 OQ-번호 · 견적 Q-번호 · 회원 U-번호. 테스트가 끝나면 --purge 로 지워주세요.');
        return 0;
    });
})->purpose('기기 테스트용 더미 데이터 넣기 · 지우기(운영 DB, 추적 표 기준)');
