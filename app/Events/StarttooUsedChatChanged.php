<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * 거래 채팅방 변경 알림(새 메시지 · 읽음 · 판매 글 상태). 번호만 보낸다.
 * 앱은 받으면 after 커서로 메시지를 조회하고 목록 · 배지 · 상단 카드를 갱신한다.
 * type: message · read · item
 */
class StarttooUsedChatChanged implements ShouldBroadcast
{
    public $connection = 'database';
    public $queue = 'chat-realtime';

    /** @param int[] $userIds 받을 회원(두 참여자) */
    public function __construct(
        private array $userIds,
        private int $roomId,
        private string $type,
        private int $messageId = 0,
        private ?int $readerId = null,
    ) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($id) => new PrivateChannel("starttoo.user.{$id}"), array_values(array_unique($this->userIds)));
    }

    public function broadcastAs(): string { return 'used_chat.changed'; }

    public function broadcastWith(): array
    {
        return ['room_id' => $this->roomId, 'type' => $this->type, 'message_id' => $this->messageId, 'reader_id' => $this->readerId];
    }
}
