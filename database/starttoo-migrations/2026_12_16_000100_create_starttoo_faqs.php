<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1-24 자주 묻는 질문(2026-12-16). 운영 콘솔 「공지 · 배너 · FAQ」 → FAQ 탭에서 쓰고, 앱 MY 「자주 묻는 질문」이 게시 중인 것만 읽는다.
 * 분류는 1:1 문의 분류(Inquiries::CATEGORIES)와 같은 값. 조회 수는 세지 않는다. 운영자 데이터라 전체 초기화(reset-all)에서 남긴다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('starttoo_faqs', function (Blueprint $t) {
            $t->id();
            $t->string('category', 20)->comment('Inquiries::CATEGORIES 키');
            $t->string('question', 200);
            $t->text('answer')->comment('줄바꿈 그대로 보여 준다');
            $t->unsignedInteger('sort')->default(0)->comment('작을수록 위(분류 안에서)');
            $t->boolean('active')->default(true)->comment('false = 숨김(앱에 안 보임)');
            $t->unsignedBigInteger('admin_id')->nullable()->comment('마지막으로 쓴 관리자');
            $t->timestamps();
            // 앱 목록: 게시 중 · 분류 · 순서
            $t->index(['active', 'category', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_faqs');
    }
};
