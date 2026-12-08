<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 중고거래(작가 전용). 승인 작가끼리 작업 장비 · 용품을 사고판다. 앱 안 결제는 없다.
 * - 판매 글(가격 · 상태 · 거래 방법) · 관심 · 키워드 알림
 * - 거래 채팅: 글 하나 × 문의한 작가 한 명당 방 하나(상담 채팅과 따로)
 * 기획: 중고거래 기획안 — 작가 전용(2026-12-07)
 */
return new class extends Migration {
    public function up(): void
    {
        // 처음 실행이 인덱스 이름 길이로 실패하면서 빈 starttoo_used_items 만 남았다. 새 표라 지우고 다시 만든다.
        Schema::dropIfExists('starttoo_used_items');

        Schema::create('starttoo_used_items', function (Blueprint $t) {
            $t->id()->comment('판매 글 번호');
            $t->foreignId('user_id')->comment('판매자(승인 작가)')->constrained('starttoo_users')->cascadeOnDelete();
            $t->uuid('request_key')->comment('중복 등록 방지');
            $t->string('title', 60);
            $t->text('content')->nullable()->comment('설명(선택, 최대 2000자)');
            $t->json('images')->comment('사진 경로(1~10장)');
            $t->string('item_category', 20)->comment('machine 머신 · power 파워 · grip 그립·튜브 · furniture 가구·조명 · drawing 드로잉 도구 · etc 기타');
            $t->string('condition', 20)->comment('sealed 미개봉 · like_new 거의 새것 · used 사용감 있음 · broken 고장·부품용');
            $t->unsignedInteger('price')->comment('원. 0 = 나눔');
            $t->boolean('offer')->default(false)->comment('가격 제안 받기(나눔 글은 항상 꺼짐)');
            $t->string('trade_method', 10)->comment('direct 직거래 · delivery 택배 · both 둘 다');
            $t->string('region', 40)->nullable()->comment('직거래 지역 코드(프로필 지역 목록)');
            $t->string('status', 10)->default('selling')->comment('selling 판매 중 · reserved 예약 중 · sold 거래 완료');
            $t->unsignedInteger('like_count')->default(0)->comment('관심 수');
            $t->unsignedInteger('chat_count')->default(0)->comment('거래 채팅방 수');
            $t->unsignedInteger('view_count')->default(0);
            $t->unsignedInteger('bump_count')->default(0)->comment('끌어올린 횟수');
            $t->timestamp('bumped_at')->nullable()->comment('최신순 정렬 기준(등록 시각, 끌어올리면 지금으로)');
            $t->timestamp('reopened_at')->nullable()->comment('예약 중 → 판매 중으로 돌아온 시각(관심 목록 「다시 판매 중」)');
            $t->boolean('owner_hidden')->default(false)->comment('판매자가 숨김. 작가 승인 취소 때도 켜고, 다시 승인돼도 판매자가 직접 연다');
            $t->boolean('moderation_hidden')->default(false)->comment('운영자 숨김');
            $t->timestamps();
            $t->unique(['user_id', 'request_key']);
            // 자동 이름은 64자를 넘어 MySQL이 거부한다
            $t->index(['moderation_hidden', 'owner_hidden', 'bumped_at'], 'st_used_items_listing');
            $t->index(['user_id', 'status']);
        });

        Schema::create('starttoo_used_likes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('starttoo_used_items')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('starttoo_users')->cascadeOnDelete();
            $t->unsignedInteger('liked_price')->comment('관심 누를 때 가격(관심 목록 「가격 내림」)');
            $t->timestamp('created_at')->nullable();
            $t->unique(['item_id', 'user_id']);
            $t->index(['user_id', 'id']);
        });

        Schema::create('starttoo_used_keywords', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('starttoo_users')->cascadeOnDelete();
            $t->string('keyword', 20);
            $t->string('item_category', 20)->nullable()->comment('품목 지정(없으면 전체)');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['user_id', 'keyword', 'item_category']);
        });

        Schema::create('starttoo_used_rooms', function (Blueprint $t) {
            $t->id()->comment('거래 채팅방 번호');
            $t->foreignId('item_id')->constrained('starttoo_used_items')->cascadeOnDelete();
            $t->foreignId('seller_id')->constrained('starttoo_users')->cascadeOnDelete();
            $t->foreignId('buyer_id')->comment('문의한 작가')->constrained('starttoo_users')->cascadeOnDelete();
            $t->unsignedBigInteger('last_message_id')->nullable();
            $t->timestamp('last_message_at')->nullable();
            $t->unsignedBigInteger('seller_last_read_id')->default(0);
            $t->unsignedBigInteger('buyer_last_read_id')->default(0);
            $t->timestamps();
            $t->unique(['item_id', 'buyer_id']);
            $t->index(['seller_id', 'last_message_at']);
            $t->index(['buyer_id', 'last_message_at']);
        });

        Schema::create('starttoo_used_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('room_id')->constrained('starttoo_used_rooms')->cascadeOnDelete();
            $t->unsignedBigInteger('sender_id')->nullable()->comment('보낸 회원, 시스템 안내는 null');
            $t->char('client_id', 36)->nullable()->comment('앱이 만든 전송 키');
            $t->string('kind', 12)->comment('text · image · system');
            $t->text('body')->nullable();
            $t->json('payload')->nullable()->comment('사진 경로 등');
            $t->boolean('moderation_hidden')->default(false);
            $t->timestamp('created_at')->nullable();
            $t->unique(['room_id', 'sender_id', 'client_id']);
            $t->index(['room_id', 'id']);
        });

        Schema::table('starttoo_push_outbox', function (Blueprint $t) {
            $t->foreignId('used_message_id')->nullable()->unique()->after('message_id')
                ->comment('거래 채팅 메시지 번호(거래 채팅 푸시)')->constrained('starttoo_used_messages')->cascadeOnDelete();
        });

        Schema::table('starttoo_user_preferences', function (Blueprint $t) {
            $t->boolean('trade')->default(true)->comment('거래 채팅 푸시');
            $t->boolean('used')->default(true)->comment('중고거래 알림(키워드 · 관심 글 가격)');
        });

        Schema::table('starttoo_users', function (Blueprint $t) {
            $t->timestamp('used_banned_until')->nullable()->comment('중고거래 이용 정지 끝나는 시각');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_users', fn (Blueprint $t) => $t->dropColumn('used_banned_until'));
        Schema::table('starttoo_user_preferences', fn (Blueprint $t) => $t->dropColumn(['trade', 'used']));
        Schema::table('starttoo_push_outbox', fn (Blueprint $t) => $t->dropConstrainedForeignId('used_message_id'));
        Schema::dropIfExists('starttoo_used_messages');
        Schema::dropIfExists('starttoo_used_rooms');
        Schema::dropIfExists('starttoo_used_keywords');
        Schema::dropIfExists('starttoo_used_likes');
        Schema::dropIfExists('starttoo_used_items');
    }
};
