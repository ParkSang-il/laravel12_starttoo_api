<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F17 오픈견적(서비스 약관 제15조의2).
 * - 고객이 받고 싶은 타투를 올리면(본인인증 만 19세 · 동의 2개) 같은 상점 지역 작가가 직접 거래 견적을 보낸다.
 * - 고객이 「이 견적으로 예약」 · 「문의하기」로 반응할 때 대화방이 열리고, 그 견적이 방의 견적(starttoo_quotes)이 된다.
 * - 올린 날부터 14일 뒤 자동 마감(연장 · 직접 마감 · 다시 열기), 마감 30일 뒤 사진 삭제(채팅에 붙은 요청서는 보관).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('starttoo_open_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->index();
            $t->string('kind', 8)->comment('new 새 타투 · cover 커버업');
            $t->string('body_part', 30);
            $t->string('size', 2)->comment('S · M · L');
            $t->string('style', 30)->nullable()->comment('스타일 1개. null = 잘 모르겠어요(모든 스타일 필터에 보임)');
            $t->string('region', 40)->comment('시술 받을 지역(작가 상점 지역과 같은 값의 작가에게만 보임)');
            $t->unsignedInteger('budget_min')->nullable();
            $t->unsignedInteger('budget_max')->nullable();
            $t->string('timing', 12)->comment('this_month · in_2_months · later · any');
            $t->string('memo', 1000)->nullable();
            $t->json('ref_images')->nullable()->comment('참고 이미지 경로(EXIF 제거됨, 최대 5)');
            $t->json('body_images')->nullable()->comment('시술 부위 · 지금 있는 문신 사진(커버업 필수, 최대 3)');
            $t->string('status', 8)->default('open')->comment('open · closed');
            $t->string('close_reason', 8)->nullable()->comment('auto 기간 끝 · self 고객 · admin 운영');
            $t->timestamp('closes_at')->comment('자동 마감 시각');
            $t->timestamp('closed_at')->nullable();
            $t->unsignedTinyInteger('extend_count')->default(0);
            $t->timestamp('remind_sent_at')->nullable()->comment('마감 1일 전 알림을 보낸 시각(이번 마감 기준)');
            $t->timestamp('hidden_at')->nullable()->comment('운영 숨김');
            $t->string('hidden_reason', 300)->nullable();
            $t->string('cover_verdict', 8)->nullable()->comment('운영 커버업 판정: ok · reject');
            $t->timestamp('photos_deleted_at')->nullable();
            $t->json('consent')->nullable()->comment('동의 기록(시각 · 문구 버전 · 항목)');
            $t->string('age_check', 12)->nullable();
            $t->timestamp('age_checked_at')->nullable();
            $t->uuid('client_id');
            $t->timestamps();
            $t->unique(['customer_id', 'client_id']);
            $t->index(['status', 'region', 'created_at']);
            $t->index(['status', 'closes_at']);
        });

        Schema::create('starttoo_open_quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('artist_id')->index();
            $t->unsignedBigInteger('customer_id')->index();
            $t->unsignedSmallInteger('version')->default(1)->comment('고칠 때마다 +1(v2 …)');
            $t->string('status', 10)->default('sent')->comment('sent 보냄 · withdrawn 거둠 · reacted 고객 반응(잠금)');
            $t->string('subject', 100);
            $t->json('items');
            $t->unsignedInteger('total');
            $t->unsignedInteger('deposit');
            $t->string('duration', 40)->nullable();
            $t->string('cancel_terms', 500);
            $t->string('deposit_method', 10);
            $t->string('deposit_method_note', 100)->nullable();
            $t->unsignedTinyInteger('valid_days');
            $t->timestamp('valid_until');
            $t->string('message', 500)->nullable()->comment('고객에게 한마디');
            $t->json('artwork_ids')->nullable()->comment('비슷한 작업(내 포트폴리오, 최대 3)');
            $t->timestamp('sent_at');
            $t->string('reaction', 8)->nullable()->comment('book 이 견적으로 예약 · ask 문의하기');
            $t->timestamp('reacted_at')->nullable();
            $t->unsignedBigInteger('quote_id')->nullable()->comment('반응할 때 대화방에 만든 견적(starttoo_quotes)');
            $t->unsignedBigInteger('consultation_id')->nullable();
            $t->timestamp('hidden_at')->nullable()->comment('운영 숨김 · 작가 활동 종료 · 정지로 내림');
            $t->string('hidden_reason', 300)->nullable();
            $t->timestamps();
            // 같은 오픈견적 안에서 작가당 견적 1개(고치면 버전만 오른다)
            $t->unique(['request_id', 'artist_id']);
            $t->index(['request_id', 'status']);
        });

        // 작가 홈 피드 카드: 같은 요청 하루 1회 · 「그만 보기」
        Schema::create('starttoo_open_request_views', function (Blueprint $t) {
            $t->unsignedBigInteger('artist_id');
            $t->unsignedBigInteger('request_id');
            $t->date('card_on')->nullable()->comment('홈 카드로 마지막 보인 날');
            $t->timestamp('hidden_at')->nullable()->comment('홈 카드 「그만 보기」');
            $t->primary(['artist_id', 'request_id']);
        });

        Schema::table('starttoo_consultation_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('open_request_id')->nullable()->comment('오픈견적에서 반응해 붙인 요청서');
        });

        Schema::table('starttoo_user_preferences', function (Blueprint $t) {
            $t->boolean('openQuote')->default(true)->comment('오픈견적(받은 견적 · 마감 안내)');
            $t->boolean('openRequestNew')->default(true)->comment('작가: 내 지역 새 오픈견적 요청');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_user_preferences', fn (Blueprint $t) => $t->dropColumn(['openQuote', 'openRequestNew']));
        Schema::table('starttoo_consultation_requests', fn (Blueprint $t) => $t->dropColumn('open_request_id'));
        Schema::dropIfExists('starttoo_open_request_views');
        Schema::dropIfExists('starttoo_open_quotes');
        Schema::dropIfExists('starttoo_open_requests');
    }
};
