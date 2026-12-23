<?php

namespace App\Http\Controllers;

use App\Events\CallSignalEvent;
use App\Events\ChatMessageSent;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CallController extends Controller
{
    /**
     * Relay WebRTC signaling events between peers via Pusher.
     */
    public function signal(Request $request)
    {
        $data = $request->validate([
            'target_user_id' => 'required|integer',
            'room_id'        => 'nullable|integer',
            'type'           => 'required|string',
            'payload'        => 'nullable',
        ]);

        $currentUser = auth()->user();

        $targetUser = User::find($data['target_user_id']);
        if (!$targetUser || (!$currentUser->canAccessOffice($targetUser->office_id) && !$targetUser->isSuperAdmin())) {
            return response()->json(['error' => 'Unauthorized cross-office call signal.'], 403);
        }

        if (!empty($data['room_id'])) {
            $room = ChatRoom::find($data['room_id']);
            if (!$room || !$currentUser->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $currentUser->id)->exists()) {
                return response()->json(['error' => 'Unauthorized room call signal.'], 403);
            }
        }

        if (config('app.debug')) {
            \Illuminate\Support\Facades\Log::debug('[CallController@signal] Relaying signal:', [
                'sender_id'      => $currentUser->id,
                'target_user_id' => $data['target_user_id'],
                'room_id'        => $data['room_id'] ?? null,
                'type'           => $data['type'],
            ]);
        }

        $signalEvent = new CallSignalEvent(
            $currentUser->id,
            $currentUser->name,
            $data['target_user_id'],
            $data['room_id'] ?? null,
            $data['type'],
            $data['payload'] ?? null
        );

        event($signalEvent);

        return response()->json(['success' => true]);
    }

    /**
     * Record completed/missed call into the chat message history.
     */
    public function logCall(Request $request)
    {
        $data = $request->validate([
            'room_id'          => 'required|integer|exists:chat_rooms,id',
            'call_type'        => 'required|string|in:audio,video',
            'duration_seconds' => 'nullable|integer|min:0',
            'status'           => 'required|string|in:completed,missed,declined,busy',
        ]);

        $user = auth()->user();
        $room = ChatRoom::findOrFail($data['room_id']);

        // Only members of the room in the same office can log messages
        if (!$user->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $callTypeLabel = ucfirst($data['call_type']);
        $icon = $data['call_type'] === 'video' ? '📹' : '📞';

        if ($data['status'] === 'completed') {
            $duration = (int) ($data['duration_seconds'] ?? 0);
            $mins = floor($duration / 60);
            $secs = $duration % 60;
            $durationFormatted = ($mins > 0 ? "{$mins}m " : "") . "{$secs}s";
            $messageText = "{$icon} {$callTypeLabel} call • {$durationFormatted}";
        } elseif ($data['status'] === 'missed') {
            $messageText = "{$icon} Missed {$data['call_type']} call";
        } elseif ($data['status'] === 'declined') {
            $messageText = "{$icon} Declined {$data['call_type']} call";
        } else {
            $messageText = "{$icon} {$callTypeLabel} call unavailable";
        }

        $chatMessage = ChatMessage::create([
            'chat_room_id' => $room->id,
            'user_id'      => $user->id,
            'message'      => $messageText,
        ]);

        // Broadcast to chat room so thread updates in real-time
        broadcast(new ChatMessageSent($chatMessage->load('user')))->toOthers();

        return response()->json(['success' => true, 'message' => $chatMessage]);
    }

    /**
     * Cache key helper for an active group call in a room.
     */
    protected function groupCallCacheKey(int $roomId): string
    {
        return "group_call_room_{$roomId}";
    }

    /**
     * Get the current active group call status for a group room.
     */
    public function groupCallStatus(ChatRoom $room)
    {
        $user = auth()->user();
        if (!$user->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $call = Cache::get($this->groupCallCacheKey($room->id));

        return response()->json([
            'active' => !empty($call) && !empty($call['participants']),
            'call'   => $call ?: null,
        ]);
    }

    /**
     * Start a new group call (or join if one is already active in this room).
     */
    public function startGroupCall(Request $request, ChatRoom $room)
    {
        $user = auth()->user();
        if (!$room->is_group || !$user->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'call_type' => 'required|string|in:audio,video',
            'camera_on' => 'nullable|boolean',
        ]);

        $cacheKey = $this->groupCallCacheKey($room->id);
        $existing = Cache::get($cacheKey);

        // If a group call is already active, treat this as joining that active call
        if (!empty($existing) && !empty($existing['participants'])) {
            return $this->joinGroupCall($request, $room);
        }

        $callId = 'grp_' . $room->id . '_' . uniqid();
        $callType = $data['call_type'];
        $cameraOn = array_key_exists('camera_on', $data) ? (bool) $data['camera_on'] : ($callType === 'video');

        $callState = [
            'call_id'         => $callId,
            'room_id'         => $room->id,
            'room_name'       => $room->name ?: 'Group Chat',
            'call_type'       => $callType,
            'started_by_id'   => $user->id,
            'started_by_name' => $user->name,
            'started_at'      => time(),
            'participants'    => [
                (string) $user->id => [
                    'id'             => $user->id,
                    'name'           => $user->name,
                    'joined_at'      => time(),
                    'camera_on'      => $cameraOn,
                    'screen_sharing' => false,
                ],
            ],
            'all_attendees'   => [
                (string) $user->id => $user->name,
            ],
        ];

        Cache::put($cacheKey, $callState, now()->addHours(4));

        // 1. Post chat notification so all members (including those who miss it) see the call started
        $icon = $callType === 'video' ? '📹' : '📞';
        $typeLabel = $callType === 'video' ? 'video' : 'voice';
        $chatMessage = ChatMessage::create([
            'chat_room_id' => $room->id,
            'user_id'      => $user->id,
            'message'      => "{$icon} Started a group {$typeLabel} call in #{$callState['room_name']}",
        ]);
        $chatMessage->load(['user', 'room']);

        $otherMemberIds = $room->members()
            ->where('users.id', '!=', $user->id)
            ->pluck('users.id')
            ->toArray();

        // Broadcast chat message and incoming group call signals after returning HTTP response fast
        dispatch(function () use ($chatMessage, $room, $user, $otherMemberIds, $callState, $typeLabel) {
            try {
                broadcast(new ChatMessageSent($chatMessage));
            } catch (\Throwable $e) {
                Log::warning('Group call start chat broadcast error: ' . $e->getMessage());
            }

            foreach ($otherMemberIds as $memberId) {
                try {
                    event(new CallSignalEvent(
                        $user->id,
                        $user->name,
                        $memberId,
                        $room->id,
                        'group-call-started',
                        [
                            'callId'            => $callState['call_id'],
                            'roomId'            => $room->id,
                            'roomName'          => $callState['room_name'],
                            'callType'          => $callState['call_type'],
                            'startedById'       => $user->id,
                            'startedByName'     => $user->name,
                            'participantCount'  => count($callState['participants']),
                            'sentAt'            => (int) round(microtime(true) * 1000),
                        ]
                    ));
                } catch (\Throwable $e) {
                    Log::warning("Group call signal error for user {$memberId}: " . $e->getMessage());
                }
            }

            // Send FCM push notifications to other group members
            try {
                $otherMembers = $room->members()
                    ->with('fcmTokens')
                    ->where('users.id', '!=', $user->id)
                    ->get();

                $allTokens = [];
                foreach ($otherMembers as $member) {
                    $memberTokens = $member->fcmTokens->pluck('token')->filter()->toArray();
                    if (empty($memberTokens) && $member->fcm_token) {
                        $memberTokens = [$member->fcm_token];
                    }
                    $allTokens = array_merge($allTokens, $memberTokens);
                }

                $allTokens = array_values(array_unique($allTokens));
                if (!empty($allTokens)) {
                    \App\Services\FcmService::sendMultipleNotifications(
                        $allTokens,
                        "Group {$typeLabel} call in #{$callState['room_name']}",
                        "{$user->name} started a group {$typeLabel} call. Open chat to join.",
                        [
                            'room_id' => (string) $room->id,
                            'type'    => 'group_call',
                        ]
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('Group call FCM error: ' . $e->getMessage());
            }
        })->afterResponse();

        return response()->json([
            'success'               => true,
            'call'                  => $callState,
            'existing_participants' => [],
        ]);
    }

    /**
     * Join an active group call in a room.
     */
    public function joinGroupCall(Request $request, ChatRoom $room)
    {
        $user = auth()->user();
        if (!$room->is_group || !$user->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $cameraOn = (bool) $request->input('camera_on', false);
        $cacheKey = $this->groupCallCacheKey($room->id);
        $callState = Cache::get($cacheKey);

        if (empty($callState) || empty($callState['participants'])) {
            return response()->json(['error' => 'No active group call in this room.'], 404);
        }

        // Capture existing participants before adding self
        $existingParticipants = [];
        foreach ($callState['participants'] as $pid => $pInfo) {
            if ((int) $pid !== (int) $user->id) {
                $existingParticipants[] = $pInfo;
            }
        }

        $callState['participants'][(string) $user->id] = [
            'id'             => $user->id,
            'name'           => $user->name,
            'joined_at'      => time(),
            'camera_on'      => $cameraOn,
            'screen_sharing' => false,
        ];
        $callState['all_attendees'][(string) $user->id] = $user->name;

        Cache::put($cacheKey, $callState, now()->addHours(4));

        $allOtherMemberIds = $room->members()
            ->where('users.id', '!=', $user->id)
            ->pluck('users.id')
            ->toArray();

        $participantCount = count($callState['participants']);

        dispatch(function () use ($user, $room, $allOtherMemberIds, $callState, $cameraOn, $participantCount) {
            foreach ($allOtherMemberIds as $memberId) {
                try {
                    event(new CallSignalEvent(
                        $user->id,
                        $user->name,
                        $memberId,
                        $room->id,
                        'group-peer-joined',
                        [
                            'callId'           => $callState['call_id'],
                            'roomId'           => $room->id,
                            'userId'           => $user->id,
                            'userName'         => $user->name,
                            'cameraOn'         => $cameraOn,
                            'participantCount' => $participantCount,
                        ]
                    ));
                } catch (\Throwable $e) {
                    Log::warning("Group peer-joined signal error for user {$memberId}: " . $e->getMessage());
                }
            }
        })->afterResponse();

        return response()->json([
            'success'               => true,
            'call'                  => $callState,
            'existing_participants' => $existingParticipants,
        ]);
    }

    /**
     * Leave an active group call. If the last participant leaves, ends the call and posts a summary in chat.
     */
    public function leaveGroupCall(Request $request, ChatRoom $room)
    {
        $user = auth()->user();
        if (!$user->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $cacheKey = $this->groupCallCacheKey($room->id);
        $callState = Cache::get($cacheKey);

        if (empty($callState)) {
            return response()->json(['success' => true, 'ended' => true]);
        }

        unset($callState['participants'][(string) $user->id]);

        $allMembers = $room->members()->get(['users.id', 'users.name']);
        $otherMemberIds = $allMembers->where('id', '!=', $user->id)->pluck('id')->toArray();

        if (empty($callState['participants'])) {
            // Last participant left -> close group call & post attendance summary in chat
            Cache::forget($cacheKey);

            $duration = max(0, time() - (int) ($callState['started_at'] ?? time()));
            $mins = floor($duration / 60);
            $secs = $duration % 60;
            $durationFormatted = ($mins > 0 ? "{$mins}m " : "") . "{$secs}s";

            $attendedIds = array_map('intval', array_keys($callState['all_attendees'] ?? []));
            $attendedNames = array_values($callState['all_attendees'] ?? [$user->name]);
            $missedNames = $allMembers
                ->filter(fn ($m) => !in_array((int) $m->id, $attendedIds, true))
                ->pluck('name')
                ->values()
                ->toArray();

            $icon = ($callState['call_type'] ?? 'audio') === 'video' ? '📹' : '📞';
            $typeLabel = ($callState['call_type'] ?? 'audio') === 'video' ? 'video' : 'voice';

            $summary = "{$icon} Group {$typeLabel} call ended • {$durationFormatted}\n";
            $summary .= "✅ Attended (" . count($attendedNames) . "): " . implode(', ', $attendedNames);
            if (!empty($missedNames)) {
                $summary .= "\n🔕 Missed (" . count($missedNames) . "): " . implode(', ', $missedNames);
            }

            $chatMessage = ChatMessage::create([
                'chat_room_id' => $room->id,
                'user_id'      => $user->id,
                'message'      => $summary,
            ]);
            $chatMessage->load(['user', 'room']);

            dispatch(function () use ($chatMessage, $user, $room, $allMembers, $callState) {
                try {
                    broadcast(new ChatMessageSent($chatMessage));
                } catch (\Throwable $e) {
                    Log::warning('Group call end chat broadcast error: ' . $e->getMessage());
                }

                foreach ($allMembers as $member) {
                    try {
                        event(new CallSignalEvent(
                            $user->id,
                            $user->name,
                            $member->id,
                            $room->id,
                            'group-call-ended',
                            [
                                'callId' => $callState['call_id'] ?? null,
                                'roomId' => $room->id,
                            ]
                        ));
                    } catch (\Throwable $e) {
                        Log::warning("Group call-ended signal error for user {$member->id}: " . $e->getMessage());
                    }
                }
            })->afterResponse();

            return response()->json(['success' => true, 'ended' => true]);
        }

        // Other participants are still on the call
        Cache::put($cacheKey, $callState, now()->addHours(4));
        $remainingCount = count($callState['participants']);

        dispatch(function () use ($user, $room, $otherMemberIds, $callState, $remainingCount) {
            foreach ($otherMemberIds as $memberId) {
                try {
                    event(new CallSignalEvent(
                        $user->id,
                        $user->name,
                        $memberId,
                        $room->id,
                        'group-peer-left',
                        [
                            'callId'           => $callState['call_id'] ?? null,
                            'roomId'           => $room->id,
                            'userId'           => $user->id,
                            'userName'         => $user->name,
                            'participantCount' => $remainingCount,
                        ]
                    ));
                } catch (\Throwable $e) {
                    Log::warning("Group peer-left signal error for user {$memberId}: " . $e->getMessage());
                }
            }
        })->afterResponse();

        return response()->json([
            'success'          => true,
            'ended'            => false,
            'participantCount' => $remainingCount,
        ]);
    }

    /**
     * Upload a recorded group call video (.webm) and share it inside the group chat
     * so all members (including those who missed the call) can watch or download it.
     */
    public function uploadGroupRecording(Request $request, ChatRoom $room)
    {
        $user = auth()->user();
        if (!$user->canAccessOffice($room->office_id) || !$room->members()->where('user_id', $user->id)->exists()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'recording'        => 'required|file|max:102400', // up to 100MB
            'duration_seconds' => 'nullable|integer|min:0',
            'call_type'        => 'nullable|string|in:audio,video',
        ]);

        $file = $request->file('recording');
        $attachmentPath = null;

        $gdrive = GoogleDriveService::uploadFile($file, 'Chat');
        if ($gdrive && !empty($gdrive['file_id'])) {
            $attachmentPath = 'google:' . $gdrive['file_id'];
        } else {
            $attachmentPath = $file->store('chat-recordings', 'public');
        }

        $duration = (int) $request->input('duration_seconds', 0);
        $mins = floor($duration / 60);
        $secs = $duration % 60;
        $durationFormatted = ($mins > 0 ? "{$mins}m " : "") . "{$secs}s";

        $fileName = $file->getClientOriginalName() ?: ('group-call-recording_' . now()->format('Y-m-d_H-i-s') . '.webm');
        $mimeType = $file->getClientMimeType() ?: 'video/webm';

        $chatMessage = ChatMessage::create([
            'chat_room_id'         => $room->id,
            'user_id'              => $user->id,
            'message'              => "🎥 Group Call Recording • {$durationFormatted} (Recorded by {$user->name})",
            'attachment_path'      => $attachmentPath,
            'attachment_name'      => $fileName,
            'attachment_mime_type' => $mimeType,
        ]);
        $chatMessage->load(['user', 'room']);

        dispatch(function () use ($chatMessage, $room, $user, $durationFormatted) {
            try {
                broadcast(new ChatMessageSent($chatMessage));
            } catch (\Throwable $e) {
                Log::warning('Group recording broadcast error: ' . $e->getMessage());
            }

            try {
                $otherMembers = $room->members()
                    ->with('fcmTokens')
                    ->where('users.id', '!=', $user->id)
                    ->get();

                $allTokens = [];
                foreach ($otherMembers as $member) {
                    $memberTokens = $member->fcmTokens->pluck('token')->filter()->toArray();
                    if (empty($memberTokens) && $member->fcm_token) {
                        $memberTokens = [$member->fcm_token];
                    }
                    $allTokens = array_merge($allTokens, $memberTokens);
                }

                $allTokens = array_values(array_unique($allTokens));
                if (!empty($allTokens)) {
                    \App\Services\FcmService::sendMultipleNotifications(
                        $allTokens,
                        "Group Call Recording in #" . ($room->name ?: 'Group'),
                        "{$user->name} shared a call recording ({$durationFormatted}).",
                        [
                            'room_id' => (string) $room->id,
                            'type'    => 'chat',
                        ]
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('Group recording FCM error: ' . $e->getMessage());
            }
        })->afterResponse();

        return response()->json([
            'success' => true,
            'message' => $chatMessage,
        ]);
    }
}
