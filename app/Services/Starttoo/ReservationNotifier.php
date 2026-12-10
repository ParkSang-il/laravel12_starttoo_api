<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Facades\Log;

/**
 * 예약 · 결제 알림 공통 모듈(기획안 공통 규칙 「알림 채널」).
 * - 앱 푸시가 기본, 예약 · 결제 · 취소 · 환불은 알림톡을 함께, 약관 변경 등 필수 통지는 이메일을 함께.
 * - 모든 발송은 notify_logs 에 남긴다(발송 증빙).
 * - 알림톡 · 이메일은 발송 업체가 정해지기 전까지 「skipped」로 기록만 한다(인터페이스만, Phase 5 전 결정).
 */
class ReservationNotifier
{
    public const CHANNELS = ['push', 'alimtalk', 'email'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /**
     * @param  string[]  $channels
     * @param  array{title?:string, body?:string, kind?:string, target?:string}  $data
     */
    public function send(int $userId, string $template, array $channels, array $data = [], ?int $reservationId = null): void
    {
        foreach (array_unique($channels) as $channel) {
            if (!in_array($channel, self::CHANNELS, true)) continue;
            try {
                [$status, $messageId, $error] = match ($channel) {
                    'push' => $this->push($userId, $template, $data),
                    'alimtalk' => ['skipped', null, '알림톡 업체 연동 전'],
                    'email' => ['skipped', null, '이메일 발송 서버 결정 전'],
                };
            } catch (\Throwable $e) {
                [$status, $messageId, $error] = ['failed', null, $e->getMessage()];
                Log::warning('starttoo notify failed', ['user' => $userId, 'template' => $template, 'channel' => $channel, 'error' => $e->getMessage()]);
            }
            $this->db()->table('starttoo_notify_logs')->insert([
                'user_id' => $userId, 'channel' => $channel, 'template' => mb_substr($template, 0, 60),
                'payload' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, 'status' => $status,
                'provider_message_id' => $messageId, 'error' => $error ? mb_substr($error, 0, 500) : null,
                'reservation_id' => $reservationId, 'created_at' => now(),
            ]);
        }
    }

    /**
     * 앱 알림함 + 푸시는 기존 알림(Notifications::notice → 푸시 outbox)을 그대로 쓴다.
     * 예약 알림 종류(kind)는 Phase 1 에서 앱 알림 화면과 함께 등록한다. 그 전에는 기록만.
     */
    private function push(int $userId, string $template, array $data): array
    {
        if (empty($data['kind']) || empty($data['target'])) return ['skipped', null, '예약 알림 종류 등록 전'];
        app(Notifications::class)->notice($userId, $data['kind'], 'reservation', (string) $data['target'], $template);
        return ['queued', null, null];
    }
}
