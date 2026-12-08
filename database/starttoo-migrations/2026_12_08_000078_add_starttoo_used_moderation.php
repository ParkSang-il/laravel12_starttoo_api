<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 운영 콘솔 중고거래 관리: 게시물 · 작품 화면의 숨김 · 다시 노출 · 삭제(복구 가능한 숨김)를 중고거래 글 · 거래 채팅 메시지에도 쓴다.
 * 콘솔 처리(Moderation)는 moderation_removed_at 칸을 본다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_used_items', function (Blueprint $t) {
            $t->timestamp('moderation_removed_at')->nullable()->after('moderation_hidden')->comment('운영자 삭제(복구 가능한 숨김)');
        });
        Schema::table('starttoo_used_messages', function (Blueprint $t) {
            $t->timestamp('moderation_removed_at')->nullable()->after('moderation_hidden')->comment('운영자 삭제(복구 가능한 숨김)');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_used_messages', fn (Blueprint $t) => $t->dropColumn('moderation_removed_at'));
        Schema::table('starttoo_used_items', fn (Blueprint $t) => $t->dropColumn('moderation_removed_at'));
    }
};
