<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F17 오픈견적: 마감 N일 뒤 사진과 함께 요청 원문(메모 · 예산 · 부위 · 지역 · 스타일 등)도 지운다(2026-12-15 결정 D4).
 * text_purged_at = 원문까지 지운 시각(운영 사진 삭제만 한 건은 photos_deleted_at 만 있다). */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('starttoo_open_requests', function (Blueprint $t) {
            $t->timestamp('text_purged_at')->nullable()->after('photos_deleted_at')->comment('보관 기간이 지나 요청 원문까지 지운 시각');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_open_requests', fn (Blueprint $t) => $t->dropColumn('text_purged_at'));
    }
};
