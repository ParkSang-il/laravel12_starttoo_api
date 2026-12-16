<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 기기 테스트용 더미 데이터(starttoo:seed-test, 2026-12-16): 운영 DB 에 넣고 테스트 뒤 --purge 로 지운다.
 * - starttoo_test_seed_runs: 실행 한 번(테스트 고객 A · 승인 작가 B). purged_at 이 없으면 살아 있는 실행.
 * - starttoo_test_seeds: 그 실행이 만든 행 전부(표 이름 + 번호 또는 uuid). 지울 때 이 표만 기준으로 찾는다.
 * 더미 회원의 오픈견적 요청은 살아 있는 실행의 작가 B 에게만 보인다(OpenRequests::artistScope).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('starttoo_test_seed_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->comment('테스트 고객 A(실제 계정, 지우지 않음)');
            $t->unsignedBigInteger('artist_id')->index()->comment('테스트 작가 B(실제 계정, 지우지 않음)');
            $t->timestamp('purged_at')->nullable()->comment('--purge 로 지운 시각');
            $t->timestamps();
        });
        Schema::create('starttoo_test_seeds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('run_id')->index();
            $t->string('table_name', 64)->comment('만든 행의 표');
            $t->unsignedBigInteger('row_id')->comment('만든 행 번호');
            $t->string('label', 120)->nullable()->comment('요약표 문구(어느 테스트용인지)');
            $t->index(['table_name', 'row_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_test_seeds');
        Schema::dropIfExists('starttoo_test_seed_runs');
    }
};
