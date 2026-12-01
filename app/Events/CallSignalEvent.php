<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CallSignalEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $signalId;
    public $senderId;
    public $senderName;
    public $targetUserId;
    public $roomId;
    public $type;
    public $payload;
    public $sentAt;

    /**
     * Create a new event instance.
     */
    public function __construct($senderId, $senderName, $targetUserId, $roomId, $type, $payload = null)
    {
        $this->signalId = uniqid('sig_', true);
        $this->senderId = $senderId;
        $this->senderName = $senderName;
        $this->targetUserId = $targetUserId;
        $this->roomId = $roomId;
        $this->type = $type;
        $this->payload = $payload;
        $this->sentAt = (int) round(microtime(true) * 1000);
    }

    /**
     * Broadcast strictly on the target user's private channel.
     * Prevents duplicate room broadcasts and keeps signaling peer-to-peer.
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('App.Models.User.' . $this->targetUserId),
        ];
    }

    /**
     * Event name for Echo listener.
     */
    public function broadcastAs(): string
    {
        return 'CallSignal';
    }

    /**
     * Get the data that should be broadcast with the event.
     */
    public function broadcastWith(): array
    {
        return [
            'signalId' => $this->signalId,
            'senderId' => $this->senderId,
            'senderName' => $this->senderName,
            'targetUserId' => $this->targetUserId,
            'roomId' => $this->roomId,
            'type' => $this->type,
            'payload' => $this->payload,
            'sentAt' => $this->sentAt,
        ];
    }
}
