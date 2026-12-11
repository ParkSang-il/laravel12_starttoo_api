<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 상담 채팅 연락처 · 계좌 · 외부 메신저 감지(기획안 F08 「채팅 감지 로직」).
 * - 감지 기록에는 메시지 내용을 복사하지 않는다(채팅방 · 유형 · 시각 · 보낸 쪽만).
 * - 같은 채팅방에서 3회 이상 감지되면 운영 큐에 자동 건(cases)을 만든다.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('starttoo_chat_detections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('consultation_id');
            $t->unsignedBigInteger('message_id')->comment('감지된 메시지(내용은 복사하지 않음)');
            $t->unsignedBigInteger('sender_id');
            $t->string('sender_role', 10)->comment('customer · artist');
            $t->json('kinds')->comment('phone · account · messenger');
            $t->timestamp('created_at')->nullable();
            $t->index(['consultation_id', 'id'], 'chat_detect_room_idx');
        });
        Schema::create('starttoo_chat_detection_cases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('consultation_id')->unique('chat_detect_case_room_uq');
            $t->unsignedInteger('detections')->default(0);
            $t->string('status', 12)->default('pending')->comment('pending 처리 대기 · resolved 처리됨');
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('last_at')->nullable();
            $t->unsignedBigInteger('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('memo', 300)->nullable();
            $t->index(['status', 'last_at'], 'chat_detect_case_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starttoo_chat_detection_cases');
        Schema::dropIfExists('starttoo_chat_detections');
    }
};
