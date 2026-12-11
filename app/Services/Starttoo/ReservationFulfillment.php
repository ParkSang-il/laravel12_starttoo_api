<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;

/**
 * 이행 증빙 이벤트(개발 플랜 2026-12-10 개정, 작가 제12조 제7항): 신분증 확인 · 시술 완료 등 단계 · 시각 · 처리자.
 * 지급 게이트(Phase 4)와 차지백 대응 자료로 쓴다. 고치지 않는다.
 */
class ReservationFulfillment
{
    public function log(int $reservationId, string $step, string $actorType, ?int $actorId, array $meta = []): void
    {
        app(ProjectDatabase::class)->database()->table('starttoo_rsv_fulfillment')->insert([
            'reservation_id' => $reservationId, 'step' => mb_substr($step, 0, 30), 'actor_type' => $actorType, 'actor_id' => $actorId,
            'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null, 'occurred_at' => now(),
        ]);
    }
}
