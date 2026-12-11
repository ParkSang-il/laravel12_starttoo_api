<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Facades\Storage;

/**
 * 베타 시작 직전 초기화(12/11 검토 결정: 회원과 회원 데이터 전체 삭제 · 저장소 파일 삭제, 회원은 다시 가입 · 인증).
 *
 * 남기는 것: 관리자 계정 · 운영 설정 · 약관 버전(과 운영자가 만든 사전 · 공지 · 가상 모델).
 * 그 밖의 starttoo_* 테이블은 모두 비운다(TRUNCATE, 번호도 1부터).
 * 저장소: 남기는 테이블이 가리키는 파일(*_path 열)만 두고 STARTTOO 경로의 나머지 파일을 지운다.
 *
 * 실행은 starttoo:beta-wipe 명령으로만 한다. 기본은 미리보기(지우지 않음).
 */
class BetaWipe
{
    /** 비우지 않는 테이블 */
    public const KEEP = [
        // 관리자 계정 · 콘솔 감사 로그(누가 언제 초기화했는지 남긴다)
        'starttoo_admins', 'starttoo_admin_audit_logs',
        // 운영 설정
        'starttoo_settings', 'starttoo_rule_values', 'starttoo_holidays',
        'starttoo_search_words', 'starttoo_tag_dictionary', 'starttoo_used_watch_words',
        // 약관 버전
        'starttoo_policy_versions', 'starttoo_policy_clauses', 'starttoo_policy_function_clauses',
        // 운영자가 만든 것: 가상 모델 사진 · 공지
        'starttoo_fit_models', 'starttoo_announcements',
    ];

    /** STARTTOO 가 쓰는 저장소 경로(버킷을 다른 서비스와 같이 쓰므로 이 아래만 지운다) */
    public const STORAGE_PREFIXES = ['artwork/starttoo', 'profile/starttoo', 'video/starttoo'];

    /** 로컬 디스크(광고 문의 · 계약 서류 · 광고 영상 원본) */
    public const LOCAL_DIRS = ['ad-inquiries', 'ad-contracts', 'ad-clips'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** @return array<string,int> 비울 테이블 => 현재 건수 */
    public function wipeTables(): array
    {
        $rows = $this->db()->select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'starttoo\\_%' AND table_type = 'BASE TABLE' ORDER BY table_name");
        $out = [];
        foreach ($rows as $r) {
            $t = (string) $r->t;
            if (in_array($t, self::KEEP, true)) continue;
            $out[$t] = (int) $this->db()->table($t)->count();
        }
        return $out;
    }

    /** 남기는 테이블이 가리키는 저장소 파일 */
    public function keepFiles(): array
    {
        $keep = [];
        foreach (self::KEEP as $t) {
            if (!$this->db()->getSchemaBuilder()->hasTable($t)) continue;
            foreach ($this->db()->getSchemaBuilder()->getColumnListing($t) as $col) {
                if ($col !== 'path' && !str_ends_with($col, '_path')) continue;
                foreach ($this->db()->table($t)->whereNotNull($col)->pluck($col) as $p) $keep[ltrim((string) $p, '/')] = true;
            }
        }
        return $keep;
    }

    /** @return array{delete: string[], keep: int} 지울 저장소 파일 */
    public function storagePlan(): array
    {
        $keep = $this->keepFiles();
        $delete = [];
        $kept = 0;
        foreach (self::STORAGE_PREFIXES as $prefix) {
            foreach (Storage::disk('starttoo')->allFiles($prefix) as $f) {
                if (isset($keep[$f])) { $kept++; continue; }
                $delete[] = $f;
            }
        }
        return ['delete' => $delete, 'keep' => $kept];
    }

    /** @return string[] 지울 로컬 파일 */
    public function localPlan(): array
    {
        $out = [];
        foreach (self::LOCAL_DIRS as $d) foreach (Storage::disk('local')->allFiles($d) as $f) $out[] = $f;
        return $out;
    }

    /**
     * 실제로 지운다. 반환: 테이블별 남은 건수(모두 0이어야 한다)와 남은 파일 수.
     */
    public function execute(callable $log): array
    {
        $tables = array_keys($this->wipeTables());
        $this->db()->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $t) { $this->db()->statement("TRUNCATE TABLE `{$t}`"); $log("비움: {$t}"); }
        } finally {
            $this->db()->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $plan = $this->storagePlan();
        foreach (array_chunk($plan['delete'], 500) as $chunk) Storage::disk('starttoo')->delete($chunk);
        $log('저장소 파일 삭제: '.count($plan['delete']).'개(남김 '.$plan['keep'].'개)');
        $local = $this->localPlan();
        Storage::disk('local')->delete($local);
        $log('로컬 파일 삭제: '.count($local).'개');

        $after = [];
        foreach ($tables as $t) $after[$t] = (int) $this->db()->table($t)->count();
        $left = count($this->storagePlan()['delete']) + count($this->localPlan());
        return ['tables' => $after, 'files_left' => $left];
    }
}
