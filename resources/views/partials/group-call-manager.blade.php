<!-- ══════════════════════════════════════════════════════════════ -->
<!-- GROUP CALL MANAGER (MULTI-PARTY WEBRTC MESH + SCREEN + REC)   -->
<!-- ══════════════════════════════════════════════════════════════ -->
<script>
function groupCallManagerComponent() {
    return {
        currentUserId: {{ auth()->id() ?? 'null' }},
        currentUserName: "{{ addslashes(auth()->user()->name ?? '') }}",
        isDebug: {{ config('app.debug') ? 'true' : 'false' }},
        _initialized: false,

        // Group call state: 'idle' | 'ringing' | 'connected'
        callState: 'idle',
        callType: 'audio', // 'audio' | 'video'
        roomId: null,
        roomName: '',
        callId: null,
        startedByName: '',
        incomingCall: null, // { callId, roomId, roomName, callType, startedById, startedByName, participantCount }

        // Window UI state
        isMinimized: false,
        isFullScreen: false,
        isMuted: false,
        isCameraOn: false,
        hasLocalCamera: false,
        isScreenSharing: false,
        isJoining: false,
        durationSeconds: 0,
        timerInterval: null,

        // Multi-party peers & connections
        peers: [], // [{ id, name, cameraOn, isScreenSharing, connected, hasVideo, audioStream, videoStream }]
        peerConnections: {}, // { [peerId]: RTCPeerConnection }
        iceCandidateQueues: {}, // { [peerId]: RTCIceCandidateInit[] }
        localStream: null,
        screenStream: null,
        screenSenders: {}, // { [peerId]: RTCRtpSender }
        processedSignalIds: new Set(),

        // Ringtone
        audioContext: null,
        ringtoneInterval: null,

        // Group Recording (Video + Screen + All Participants' Audio → Upload to Group Chat)
        isRecording: false,
        isUploadingRecording: false,
        remoteRecordingBy: '',
        recordingSeconds: 0,
        recordingTimerInterval: null,
        mediaRecorder: null,
        recordedChunks: [],
        recordingMimeType: 'video/webm',
        recordingAudioCtx: null,
        recordingAudioDest: null,
        recordingLocalSource: null,
        recordingRemoteSources: {}, // { [peerId]: { trackId, node } }
        recordingCanvas: null,
        recordingDrawInterval: null,
        recordingStream: null,

        rtcConfig: {
            iceServers: [
                { urls: 'stun:stun.l.google.com:19302' },
                { urls: 'stun:stun1.l.google.com:19302' },
                { urls: 'stun:stun2.l.google.com:19302' },
                { urls: 'stun:stun.cloudflare.com:3478' },
                {
                    urls: 'turn:openrelay.metered.ca:80',
                    username: 'openrelayproject',
                    credential: 'openrelayproject'
                },
                {
                    urls: 'turn:openrelay.metered.ca:443',
                    username: 'openrelayproject',
                    credential: 'openrelayproject'
                },
                {
                    urls: 'turn:openrelay.metered.ca:443?transport=tcp',
                    username: 'openrelayproject',
                    credential: 'openrelayproject'
                },
                {
                    urls: 'turns:openrelay.metered.ca:443?transport=tcp',
                    username: 'openrelayproject',
                    credential: 'openrelayproject'
                },
                ...(window.__ICE_SERVERS__ || [])
            ],
            iceCandidatePoolSize: 2
        },

        get formattedDuration() {
            const mins = Math.floor(this.durationSeconds / 60);
            const secs = this.durationSeconds % 60;
            return `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
        },

        get formattedRecordingDuration() {
            const mins = Math.floor(this.recordingSeconds / 60);
            const secs = this.recordingSeconds % 60;
            return `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
        },

        get participantCount() {
            return this.peers.length + (this.callState === 'connected' ? 1 : 0);
        },

        get activeScreenPeer() {
            return this.peers.find(p => p.isScreenSharing) || null;
        },

        get hasSpotlightScreen() {
            return this.isScreenSharing || !!this.activeScreenPeer;
        },

        get gridColumnsStyle() {
            const total = this.peers.length + 1;
            if (total <= 1) return 'grid-template-columns: 1fr;';
            if (total <= 4) return 'grid-template-columns: repeat(2, minmax(0, 1fr));';
            return 'grid-template-columns: repeat(3, minmax(0, 1fr));';
        },

        debugLog(...args) {
            if (this.isDebug) {
                console.log('[GroupCall]', ...args);
            }
        },

        debugWarn(...args) {
            if (this.isDebug) {
                console.warn('[GroupCall]', ...args);
            }
        },

        getAvatarColor(userId) {
            const colors = ['#3b82f6', '#8b5cf6', '#ec4899', '#10b981', '#f59e0b', '#f43f5e', '#06b6d4'];
            return colors[Math.abs(parseInt(userId || 0)) % colors.length];
        },

        getInitials(name) {
            if (!name) return 'U';
            return name.trim().split(/\s+/).map(n => n[0]).slice(0, 2).join('').toUpperCase();
        },

        normalizeSdp(descInput, defaultType = 'offer') {
            let type = defaultType;
            let sdp = '';
            if (typeof descInput === 'object' && descInput !== null) {
                type = descInput.type || defaultType;
                sdp = descInput.sdp || '';
            } else if (typeof descInput === 'string') {
                sdp = descInput;
            }
            sdp = sdp.replace(/\r?\n/g, '\r\n').trim() + '\r\n';
            return { type, sdp };
        },

        waitForIceGathering(pc, timeoutMs = 300) {
            if (!pc || pc.iceGatheringState === 'complete') {
                return Promise.resolve();
            }
            return new Promise((resolve) => {
                let done = false;
                const finish = () => {
                    if (done) return;
                    done = true;
                    clearTimeout(timer);
                    try { pc.removeEventListener('icegatheringstatechange', onChange); } catch (e) {}
                    resolve();
                };
                const onChange = () => {
                    if (!pc || pc.iceGatheringState === 'complete') finish();
                };
                const timer = setTimeout(finish, timeoutMs);
                pc.addEventListener('icegatheringstatechange', onChange);
            });
        },

        init() {
            if (!this.currentUserId || this._initialized) return;
            this._initialized = true;
            this.processedSignalIds = new Set();

            // Cross-tab stop ringing when answered/dismissed in another tab
            window.addEventListener('storage', (event) => {
                if (event.key === 'crm_group_call_stop_ringing') {
                    this.stopRingTone(false);
                    if (this.callState === 'ringing') {
                        this.callState = 'idle';
                        this.incomingCall = null;
                    }
                }
            });

            // Sync native browser fullscreen exit (Esc)
            document.addEventListener('fullscreenchange', () => {
                if (!document.fullscreenElement && this.isFullScreen) {
                    this.isFullScreen = false;
                }
            });

            // Cleanly leave group call if user closes or refreshes tab
            window.addEventListener('beforeunload', () => {
                this.stopRingTone(false);
                if (this.callState === 'connected' && this.roomId) {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                    const leaveUrl = `{{ url('/call/group') }}/${this.roomId}/leave`;
                    try {
                        fetch(leaveUrl, {
                            method: 'POST',
                            keepalive: true,
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': csrfToken,
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: JSON.stringify({})
                        }).catch(() => {});
                    } catch (e) {}
                }
            });

            // Listen for group call signals on user's private Echo channel
            this.waitForEcho(() => {
                const userChannel = window.Echo.private(`App.Models.User.${this.currentUserId}`);
                userChannel.listen('.CallSignal', (data) => {
                    if (data && typeof data.type === 'string' && data.type.startsWith('group-')) {
                        this.handleGroupSignal(data);
                    }
                });
            });

            window.__groupCallManager = this;
        },

        waitForEcho(callback, attempts = 0) {
            if (window.Echo) {
                callback();
            } else if (attempts < 25) {
                setTimeout(() => this.waitForEcho(callback, attempts + 1), 400);
            }
        },

        dispatchBannerUpdate(roomId, active, callData = null) {
            window.dispatchEvent(new CustomEvent('group-call-state-changed', {
                detail: { roomId: parseInt(roomId), active, call: callData }
            }));
        },

        async getLocalUserMedia(requestedType = 'audio') {
            const audioConstraints = {
                echoCancellation: true,
                noiseSuppression: true,
                autoGainControl: true
            };

            if (requestedType !== 'video') {
                this.isCameraOn = false;
                this.hasLocalCamera = false;
                try {
                    return await navigator.mediaDevices.getUserMedia({ audio: audioConstraints, video: false });
                } catch (e) {
                    return await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
                }
            }

            const attempts = [
                { audio: audioConstraints, video: { width: { ideal: 960 }, height: { ideal: 540 }, facingMode: 'user' } },
                { audio: audioConstraints, video: { width: { ideal: 640 }, height: { ideal: 480 } } },
                { audio: true, video: true }
            ];

            for (const constraints of attempts) {
                try {
                    const stream = await navigator.mediaDevices.getUserMedia(constraints);
                    const hasVideo = stream.getVideoTracks().length > 0;
                    this.isCameraOn = hasVideo;
                    this.hasLocalCamera = hasVideo;
                    return stream;
                } catch (err) {
                    this.debugWarn('Camera attempt failed, trying fallback:', err.name);
                }
            }

            // Fallback to mic only so user can still join the group video call
            this.isCameraOn = false;
            this.hasLocalCamera = false;
            try {
                return await navigator.mediaDevices.getUserMedia({ audio: audioConstraints, video: false });
            } catch (e) {
                return await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
            }
        },

        // ══════════════════════════════════════════════════════════════
        // START OR JOIN GROUP CALL
        // ══════════════════════════════════════════════════════════════
        async startGroupCall(detail) {
            if (!detail || !detail.roomId) return;

            if (window.__callManager && window.__callManager.callState !== 'idle') {
                alert('Please end your active 1-on-1 call before starting a group call.');
                return;
            }
            if (this.callState === 'connected') {
                if (parseInt(this.roomId) === parseInt(detail.roomId)) {
                    this.isMinimized = false;
                    return;
                }
                alert('You are already in another group call.');
                return;
            }
            if (this.isJoining) return;
            this.isJoining = true;

            this.stopRingTone(true);
            this.incomingCall = null;
            this.roomId = parseInt(detail.roomId);
            this.roomName = detail.roomName || 'Group Chat';
            this.callType = detail.callType || 'audio';

            try {
                this.localStream = await this.getLocalUserMedia(this.callType);

                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                const res = await axios.post(`{{ url('/call/group') }}/${this.roomId}/start`, {
                    call_type: this.callType,
                    camera_on: this.isCameraOn
                }, {
                    headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' }
                });

                const callData = res.data.call;
                this.callId = callData.call_id;
                this.callType = callData.call_type || this.callType;
                this.roomName = callData.room_name || this.roomName;
                this.startedByName = callData.started_by_name || this.currentUserName;
                this.callState = 'connected';
                this.isMinimized = false;
                this.startTimer();
                this.attachLocalVideos();

                this.dispatchBannerUpdate(this.roomId, true, callData);

                // If the call was already running and we joined it, connect to existing participants
                const existing = res.data.existing_participants || [];
                for (const p of existing) {
                    await this.connectToPeer(p.id, p.name, !!p.camera_on, !!p.screen_sharing, true);
                }
            } catch (err) {
                console.error('[GroupCall] Failed to start group call:', err);
                alert(err.response?.data?.error || 'Could not start group call. Please allow microphone/camera permissions.');
                this.resetGroupCallState();
            } finally {
                this.isJoining = false;
            }
        },

        async joinGroupCall(detail = null) {
            const targetRoomId = detail?.roomId || this.incomingCall?.roomId;
            const targetRoomName = detail?.roomName || this.incomingCall?.roomName || 'Group Chat';
            const targetCallType = detail?.callType || this.incomingCall?.callType || 'audio';

            if (!targetRoomId) return;

            if (window.__callManager && window.__callManager.callState !== 'idle') {
                alert('Please end your active 1-on-1 call before joining a group call.');
                return;
            }
            if (this.callState === 'connected') {
                if (parseInt(this.roomId) === parseInt(targetRoomId)) {
                    this.isMinimized = false;
                    return;
                }
                alert('You are already in another group call.');
                return;
            }
            if (this.isJoining) return;
            this.isJoining = true;

            this.stopRingTone(true);
            this.incomingCall = null;
            this.roomId = parseInt(targetRoomId);
            this.roomName = targetRoomName;
            this.callType = targetCallType;

            try {
                this.localStream = await this.getLocalUserMedia(this.callType);

                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                const res = await axios.post(`{{ url('/call/group') }}/${this.roomId}/join`, {
                    camera_on: this.isCameraOn
                }, {
                    headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' }
                });

                const callData = res.data.call;
                this.callId = callData.call_id;
                this.callType = callData.call_type || this.callType;
                this.roomName = callData.room_name || this.roomName;
                this.startedByName = callData.started_by_name || '';
                this.callState = 'connected';
                this.isMinimized = false;
                this.startTimer();
                this.attachLocalVideos();

                this.dispatchBannerUpdate(this.roomId, true, callData);

                // Joiner initiates WebRTC Offer to every existing participant (glare-free mesh)
                const existing = res.data.existing_participants || [];
                for (const p of existing) {
                    await this.connectToPeer(p.id, p.name, !!p.camera_on, !!p.screen_sharing, true);
                }
            } catch (err) {
                console.error('[GroupCall] Failed to join group call:', err);
                if (err.response?.status === 404) {
                    alert('This group call has already ended.');
                    this.dispatchBannerUpdate(this.roomId, false, null);
                } else {
                    alert('Could not join group call. Please allow microphone/camera permissions.');
                }
                this.resetGroupCallState();
            } finally {
                this.isJoining = false;
            }
        },

        dismissIncomingGroupCall() {
            this.stopRingTone(true);
            this.incomingCall = null;
            if (this.callState === 'ringing') {
                this.callState = 'idle';
            }
        },

        async leaveGroupCall() {
            if (this.isRecording) {
                await this.stopRecording(true);
            }

            const leavingRoomId = this.roomId;
            if (leavingRoomId) {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                try {
                    const res = await axios.post(`{{ url('/call/group') }}/${leavingRoomId}/leave`, {}, {
                        headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' }
                    });
                    if (res.data?.ended) {
                        this.dispatchBannerUpdate(leavingRoomId, false, null);
                    }
                } catch (e) {
                    this.debugWarn('leaveGroupCall POST error:', e);
                }
            }

            this.resetGroupCallState();
        },

        // ══════════════════════════════════════════════════════════════
        // GROUP WEBRTC MESH SIGNALING HANDLER
        // ══════════════════════════════════════════════════════════════
        async handleGroupSignal(data) {
            if (!data) return;
            if (data.senderId && parseInt(data.senderId) === parseInt(this.currentUserId)) return;
            if (data.targetUserId && parseInt(data.targetUserId) !== parseInt(this.currentUserId)) return;

            const type = data.type;
            const senderId = parseInt(data.senderId);
            const senderName = data.senderName || 'Member';
            const payload = data.payload || {};

            // Ignore empty ICE end-of-candidates
            if (type === 'group-webrtc-ice-candidate') {
                const cand = payload?.candidate;
                const candStr = typeof cand === 'string' ? cand : cand?.candidate;
                if (!cand || !candStr) return;
            }

            // Deduplicate signals
            const sigId = data.signalId || `${type}_${senderId}_${Date.now()}_${Math.random()}`;
            if (this.processedSignalIds.has(sigId)) return;
            this.processedSignalIds.add(sigId);
            setTimeout(() => this.processedSignalIds.delete(sigId), 8000);

            this.debugLog(`✅ Signal [${type}] from ${senderName} (#${senderId})`);

            switch (type) {
                case 'group-call-started': {
                    const sentAt = Number(payload.sentAt || data.sentAt || 0);
                    if (sentAt > 0 && Math.abs(Date.now() - sentAt) > 20000) return;

                    this.dispatchBannerUpdate(payload.roomId || data.roomId, true, {
                        call_id: payload.callId,
                        room_id: payload.roomId || data.roomId,
                        room_name: payload.roomName || 'Group Chat',
                        call_type: payload.callType || 'audio',
                        started_by_name: payload.startedByName || senderName,
                        participant_count: payload.participantCount || 1
                    });

                    // Show incoming group call popup if idle
                    if (this.callState === 'idle') {
                        this.incomingCall = {
                            callId: payload.callId,
                            roomId: parseInt(payload.roomId || data.roomId),
                            roomName: payload.roomName || 'Group Chat',
                            callType: payload.callType || 'audio',
                            startedById: senderId,
                            startedByName: payload.startedByName || senderName,
                            participantCount: payload.participantCount || 1
                        };
                        this.callState = 'ringing';
                        this.startRingTone();
                    }
                    break;
                }

                case 'group-peer-joined': {
                    const rId = parseInt(payload.roomId || data.roomId);
                    this.dispatchBannerUpdate(rId, true, {
                        call_id: payload.callId,
                        room_id: rId,
                        participant_count: payload.participantCount
                    });

                    if (this.callState === 'connected' && parseInt(this.roomId) === rId) {
                        this.ensurePeerRecord(senderId, payload.userName || senderName, !!payload.cameraOn, false);
                    }
                    break;
                }

                case 'group-peer-left': {
                    const rId = parseInt(payload.roomId || data.roomId);
                    if (this.callState === 'connected' && parseInt(this.roomId) === rId) {
                        this.removePeer(senderId);
                    }
                    this.dispatchBannerUpdate(rId, (payload.participantCount || 0) > 0, {
                        call_id: payload.callId,
                        room_id: rId,
                        participant_count: payload.participantCount || 0
                    });
                    break;
                }

                case 'group-call-ended': {
                    const rId = parseInt(payload.roomId || data.roomId);
                    this.dispatchBannerUpdate(rId, false, null);
                    if (this.callState === 'ringing' && this.incomingCall && parseInt(this.incomingCall.roomId) === rId) {
                        this.dismissIncomingGroupCall();
                    }
                    break;
                }

                case 'group-webrtc-offer': {
                    if (this.callState !== 'connected' || parseInt(data.roomId) !== parseInt(this.roomId)) return;
                    const peer = this.ensurePeerRecord(
                        senderId,
                        senderName,
                        typeof payload.cameraOn === 'boolean' ? payload.cameraOn : (this.callType === 'video'),
                        !!payload.sharing
                    );
                    if (typeof payload.cameraOn === 'boolean') peer.cameraOn = payload.cameraOn;
                    if (typeof payload.sharing === 'boolean') peer.isScreenSharing = payload.sharing;

                    const pc = this.getOrCreatePeerConnection(senderId, senderName);
                    try {
                        const desc = this.normalizeSdp(payload.sdp, 'offer');
                        if (pc.signalingState !== 'stable') {
                            try { await pc.setLocalDescription({ type: 'rollback' }); } catch (e) {}
                        }
                        await pc.setRemoteDescription(new RTCSessionDescription(desc));
                        await this.drainPeerIceCandidates(senderId);

                        const answer = await pc.createAnswer();
                        await pc.setLocalDescription(answer);
                        await this.waitForIceGathering(pc, 250);
                        const localAnswer = pc.localDescription || answer;
                        await this.sendPeerSignal(senderId, 'group-webrtc-answer', {
                            sdp: { type: localAnswer.type, sdp: localAnswer.sdp },
                            cameraOn: this.isCameraOn,
                            sharing: this.isScreenSharing
                        });
                    } catch (err) {
                        console.error(`[GroupCall] Offer handling error from #${senderId}:`, err);
                    }
                    break;
                }

                case 'group-webrtc-answer': {
                    if (this.callState !== 'connected' || parseInt(data.roomId) !== parseInt(this.roomId)) return;
                    const pc = this.peerConnections[senderId];
                    if (!pc) return;

                    const peer = this.peers.find(p => p.id === senderId);
                    if (peer) {
                        if (typeof payload.cameraOn === 'boolean') peer.cameraOn = payload.cameraOn;
                        if (typeof payload.sharing === 'boolean') peer.isScreenSharing = payload.sharing;
                    }

                    try {
                        if (pc.signalingState === 'have-local-offer') {
                            const desc = this.normalizeSdp(payload.sdp, 'answer');
                            await pc.setRemoteDescription(new RTCSessionDescription(desc));
                            await this.drainPeerIceCandidates(senderId);
                        }
                    } catch (err) {
                        console.error(`[GroupCall] Answer handling error from #${senderId}:`, err);
                    }
                    break;
                }

                case 'group-webrtc-ice-candidate': {
                    if (this.callState !== 'connected' || parseInt(data.roomId) !== parseInt(this.roomId)) return;
                    const candidate = payload.candidate;
                    const pc = this.peerConnections[senderId];
                    if (pc && pc.remoteDescription && pc.remoteDescription.type) {
                        try {
                            await pc.addIceCandidate(new RTCIceCandidate(candidate));
                        } catch (e) {
                            this.debugWarn(`ICE add error for #${senderId}:`, e.message);
                        }
                    } else {
                        if (!this.iceCandidateQueues[senderId]) this.iceCandidateQueues[senderId] = [];
                        this.iceCandidateQueues[senderId].push(candidate);
                    }
                    break;
                }

                case 'group-camera-status': {
                    if (this.callState !== 'connected' || parseInt(data.roomId) !== parseInt(this.roomId)) return;
                    const peer = this.peers.find(p => p.id === senderId);
                    if (peer) {
                        peer.cameraOn = !!payload.cameraOn;
                        if (peer.cameraOn) {
                            this.bindPeerMediaElements(senderId);
                        }
                    }
                    break;
                }

                case 'group-screen-share-status': {
                    if (this.callState !== 'connected' || parseInt(data.roomId) !== parseInt(this.roomId)) return;
                    const peer = this.peers.find(p => p.id === senderId);
                    if (peer) {
                        peer.isScreenSharing = !!payload.sharing;
                        this.bindPeerMediaElements(senderId);
                    }
                    break;
                }

                case 'group-recording-status': {
                    if (this.callState !== 'connected' || parseInt(data.roomId) !== parseInt(this.roomId)) return;
                    this.remoteRecordingBy = payload.recording ? (payload.byName || senderName) : '';
                    break;
                }
            }
        },

        // ══════════════════════════════════════════════════════════════
        // PER-PEER WEBRTC CONNECTION MANAGEMENT
        // ══════════════════════════════════════════════════════════════
        ensurePeerRecord(peerId, peerName, cameraOn = false, isScreenSharing = false) {
            peerId = parseInt(peerId);
            let peer = this.peers.find(p => p.id === peerId);
            if (!peer) {
                peer = {
                    id: peerId,
                    name: peerName || 'Member',
                    cameraOn: !!cameraOn,
                    isScreenSharing: !!isScreenSharing,
                    connected: false,
                    hasVideo: false,
                    audioStream: null,
                    videoStream: null
                };
                this.peers.push(peer);
            } else if (peerName) {
                peer.name = peerName;
            }
            return peer;
        },

        async connectToPeer(peerId, peerName, cameraOn = false, isScreenSharing = false, initiateOffer = true) {
            peerId = parseInt(peerId);
            if (peerId === parseInt(this.currentUserId)) return;

            this.ensurePeerRecord(peerId, peerName, cameraOn, isScreenSharing);
            const pc = this.getOrCreatePeerConnection(peerId, peerName);

            if (initiateOffer) {
                try {
                    const offer = await pc.createOffer({
                        offerToReceiveAudio: true,
                        offerToReceiveVideo: true
                    });
                    await pc.setLocalDescription(offer);
                    await this.waitForIceGathering(pc, 300);
                    const localOffer = pc.localDescription || offer;
                    await this.sendPeerSignal(peerId, 'group-webrtc-offer', {
                        sdp: { type: localOffer.type, sdp: localOffer.sdp },
                        cameraOn: this.isCameraOn,
                        sharing: this.isScreenSharing
                    });
                } catch (err) {
                    console.error(`[GroupCall] Failed to send offer to #${peerId}:`, err);
                }
            }
        },

        getOrCreatePeerConnection(peerId, peerName) {
            peerId = parseInt(peerId);
            if (this.peerConnections[peerId]) {
                return this.peerConnections[peerId];
            }

            const pc = new RTCPeerConnection(this.rtcConfig);
            this.peerConnections[peerId] = pc;
            if (!this.iceCandidateQueues[peerId]) {
                this.iceCandidateQueues[peerId] = [];
            }

            // Add local audio & active video/screen tracks
            if (this.localStream) {
                this.localStream.getAudioTracks().forEach(track => {
                    track.enabled = !this.isMuted;
                    pc.addTrack(track, this.localStream);
                });

                if (this.isScreenSharing && this.screenStream && this.screenStream.getVideoTracks().length > 0) {
                    const screenTrack = this.screenStream.getVideoTracks()[0];
                    this.screenSenders[peerId] = pc.addTrack(screenTrack, this.screenStream);
                } else {
                    const camTrack = this.localStream.getVideoTracks().find(t => t.readyState === 'live');
                    if (camTrack) {
                        camTrack.enabled = this.isCameraOn;
                        pc.addTrack(camTrack, this.localStream);
                    }
                }
            }

            pc.onicecandidate = (event) => {
                if (event.candidate && event.candidate.candidate) {
                    const c = event.candidate.toJSON ? event.candidate.toJSON() : {
                        candidate: event.candidate.candidate,
                        sdpMid: event.candidate.sdpMid,
                        sdpMLineIndex: event.candidate.sdpMLineIndex,
                        usernameFragment: event.candidate.usernameFragment
                    };
                    this.sendPeerSignal(peerId, 'group-webrtc-ice-candidate', { candidate: c });
                }
            };

            pc.ontrack = (event) => {
                const track = event.track;
                const peer = this.ensurePeerRecord(peerId, peerName);

                track.onunmute = () => {
                    peer.connected = true;
                    if (track.kind === 'video') peer.hasVideo = true;
                    this.bindPeerMediaElements(peerId);
                    if (this.isRecording) this.refreshRecordingAudioSources();
                };

                if (track.kind === 'audio') {
                    peer.audioStream = new MediaStream([track]);
                    this.bindPeerMediaElements(peerId);
                    if (this.isRecording) this.refreshRecordingAudioSources();
                } else if (track.kind === 'video') {
                    peer.videoStream = new MediaStream([track]);
                    peer.hasVideo = true;
                    this.bindPeerMediaElements(peerId);
                }
            };

            pc.oniceconnectionstatechange = () => {
                const state = pc.iceConnectionState;
                const peer = this.peers.find(p => p.id === peerId);
                if (peer) {
                    if (state === 'connected' || state === 'completed') {
                        peer.connected = true;
                        this.bindPeerMediaElements(peerId);
                    } else if (state === 'failed') {
                        if (pc.restartIce) pc.restartIce();
                    }
                }
            };

            return pc;
        },

        async drainPeerIceCandidates(peerId) {
            const pc = this.peerConnections[peerId];
            const queue = this.iceCandidateQueues[peerId];
            if (!pc || !pc.remoteDescription || !queue) return;

            while (queue.length > 0) {
                const cand = queue.shift();
                if (!cand || !cand.candidate) continue;
                try {
                    await pc.addIceCandidate(new RTCIceCandidate(cand));
                } catch (e) {
                    this.debugWarn(`Queued ICE error for #${peerId}:`, e.message);
                }
            }
        },

        removePeer(peerId) {
            peerId = parseInt(peerId);
            const pc = this.peerConnections[peerId];
            if (pc) {
                try { pc.close(); } catch (e) {}
                delete this.peerConnections[peerId];
            }
            delete this.iceCandidateQueues[peerId];
            delete this.screenSenders[peerId];

            if (this.recordingRemoteSources[peerId]) {
                try { this.recordingRemoteSources[peerId].node.disconnect(); } catch (e) {}
                delete this.recordingRemoteSources[peerId];
            }

            const audioEl = document.getElementById(`groupRemoteAudio-${peerId}`);
            if (audioEl) {
                audioEl.srcObject = null;
                audioEl.pause();
            }

            this.peers = this.peers.filter(p => p.id !== peerId);
        },

        bindPeerMediaElements(peerId) {
            const bind = () => {
                const peer = this.peers.find(p => p.id === parseInt(peerId));
                if (!peer) return;

                // Dedicated audio element (always unmuted)
                const audioEl = document.getElementById(`groupRemoteAudio-${peer.id}`);
                if (audioEl && peer.audioStream) {
                    if (audioEl.srcObject !== peer.audioStream) {
                        audioEl.srcObject = peer.audioStream;
                    }
                    audioEl.muted = false;
                    audioEl.volume = 1.0;
                    const ap = audioEl.play();
                    if (ap !== undefined) ap.catch(() => {});
                }

                // Grid tile video element (muted to avoid echo)
                const videoEl = document.getElementById(`groupPeerVideo-${peer.id}`);
                if (videoEl && peer.videoStream) {
                    if (videoEl.srcObject !== peer.videoStream) {
                        videoEl.srcObject = peer.videoStream;
                    }
                    videoEl.muted = true;
                    const vp = videoEl.play();
                    if (vp !== undefined) vp.catch(() => {});
                }

                // Spotlight screen element if this peer is screen sharing
                if (peer.isScreenSharing && peer.videoStream) {
                    const spotEl = document.getElementById('groupSpotlightVideo');
                    if (spotEl) {
                        if (spotEl.srcObject !== peer.videoStream) {
                            spotEl.srcObject = peer.videoStream;
                        }
                        spotEl.muted = true;
                        const sp = spotEl.play();
                        if (sp !== undefined) sp.catch(() => {});
                    }
                }
            };
            bind();
            this.$nextTick(bind);
            setTimeout(bind, 120);
        },

        attachLocalVideos() {
            const bind = () => {
                const activeStream = this.isScreenSharing ? this.screenStream : this.localStream;
                const localTile = document.getElementById('groupLocalVideo');
                if (localTile && activeStream) {
                    if (localTile.srcObject !== activeStream) {
                        localTile.srcObject = activeStream;
                    }
                    localTile.muted = true;
                    const p = localTile.play();
                    if (p !== undefined) p.catch(() => {});
                }
                if (this.isScreenSharing && this.screenStream) {
                    const spotEl = document.getElementById('groupSpotlightVideo');
                    if (spotEl) {
                        if (spotEl.srcObject !== this.screenStream) {
                            spotEl.srcObject = this.screenStream;
                        }
                        spotEl.muted = true;
                        const sp = spotEl.play();
                        if (sp !== undefined) sp.catch(() => {});
                    }
                }
            };
            bind();
            this.$nextTick(bind);
            setTimeout(bind, 120);
        },

        async sendPeerSignal(targetUserId, type, payload = {}) {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
            try {
                await axios.post('{{ route('call.signal') }}', {
                    target_user_id: parseInt(targetUserId),
                    room_id: this.roomId,
                    type: type,
                    payload: payload
                }, {
                    headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' }
                });
            } catch (err) {
                this.debugWarn(`Signal [${type}] to #${targetUserId} failed:`, err.message);
            }
        },

        broadcastToAllPeers(type, payload = {}) {
            this.peers.forEach(peer => {
                this.sendPeerSignal(peer.id, type, payload);
            });
        },

        async renegotiatePeer(peerId, extraPayload = {}) {
            const pc = this.peerConnections[peerId];
            if (!pc) return;
            try {
                const offer = await pc.createOffer({ offerToReceiveAudio: true, offerToReceiveVideo: true });
                await pc.setLocalDescription(offer);
                await this.waitForIceGathering(pc, 250);
                const localOffer = pc.localDescription || offer;
                await this.sendPeerSignal(peerId, 'group-webrtc-offer', {
                    sdp: { type: localOffer.type, sdp: localOffer.sdp },
                    cameraOn: this.isCameraOn,
                    sharing: this.isScreenSharing,
                    ...extraPayload
                });
            } catch (err) {
                this.debugWarn(`Renegotiate error with #${peerId}:`, err.message);
            }
        },

        // ══════════════════════════════════════════════════════════════
        // GROUP CALL CONTROLS (MUTE, CAMERA, SCREEN SHARE, FULLSCREEN)
        // ══════════════════════════════════════════════════════════════
        toggleMute() {
            if (!this.localStream) return;
            const audioTracks = this.localStream.getAudioTracks();
            if (audioTracks.length > 0) {
                this.isMuted = !this.isMuted;
                audioTracks[0].enabled = !this.isMuted;
            }
        },

        async toggleCamera() {
            if (!this.localStream) return;
            const videoTracks = this.localStream.getVideoTracks().filter(t => t.readyState === 'live');

            if (videoTracks.length > 0) {
                this.isCameraOn = !this.isCameraOn;
                videoTracks[0].enabled = this.isCameraOn;
                if (this.isCameraOn && !this.isScreenSharing) {
                    this.attachLocalVideos();
                }
                this.broadcastToAllPeers('group-camera-status', { cameraOn: this.isCameraOn });
                return;
            }

            // Upgrade audio group call to video mid-call
            try {
                let camStream;
                try {
                    camStream = await navigator.mediaDevices.getUserMedia({
                        video: { width: { ideal: 960 }, height: { ideal: 540 }, facingMode: 'user' },
                        audio: false
                    });
                } catch (e) {
                    camStream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                }

                const camTrack = camStream.getVideoTracks()[0];
                if (!camTrack) {
                    alert('No camera found on this device.');
                    return;
                }

                this.localStream.addTrack(camTrack);
                this.isCameraOn = true;
                this.hasLocalCamera = true;
                this.attachLocalVideos();

                if (!this.isScreenSharing) {
                    for (const peer of this.peers) {
                        const pc = this.peerConnections[peer.id];
                        if (!pc) continue;
                        const sender = pc.getSenders().find(s => s.track && s.track.kind === 'video');
                        if (sender) {
                            await sender.replaceTrack(camTrack);
                        } else {
                            pc.addTrack(camTrack, this.localStream);
                            await this.renegotiatePeer(peer.id, { cameraOn: true });
                        }
                    }
                }

                this.broadcastToAllPeers('group-camera-status', { cameraOn: true });
            } catch (err) {
                alert('Unable to access camera. Please check browser permissions.');
            }
        },

        async toggleScreenShare() {
            if (!this.isScreenSharing) {
                try {
                    if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
                        alert('Screen sharing is not supported on this browser/device.');
                        return;
                    }
                    this.screenStream = await navigator.mediaDevices.getDisplayMedia({
                        video: { cursor: 'always' },
                        audio: false
                    });
                    const screenTrack = this.screenStream.getVideoTracks()[0];
                    if (!screenTrack) throw new Error('No screen track found');

                    this.isScreenSharing = true;
                    screenTrack.onended = () => this.stopScreenShare();

                    this.attachLocalVideos();
                    this.broadcastToAllPeers('group-screen-share-status', { sharing: true });

                    for (const peer of this.peers) {
                        const pc = this.peerConnections[peer.id];
                        if (!pc) continue;
                        const sender = pc.getSenders().find(s => s.track && s.track.kind === 'video');
                        if (sender) {
                            await sender.replaceTrack(screenTrack);
                        } else {
                            this.screenSenders[peer.id] = pc.addTrack(screenTrack, this.screenStream);
                            await this.renegotiatePeer(peer.id, { sharing: true });
                        }
                    }
                } catch (err) {
                    this.debugWarn('Group screen share cancelled/failed:', err.message);
                    await this.stopScreenShare();
                }
            } else {
                await this.stopScreenShare();
            }
        },

        async stopScreenShare() {
            const wasSharing = this.isScreenSharing;
            this.isScreenSharing = false;

            if (this.screenStream) {
                this.screenStream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
                this.screenStream = null;
            }

            const camTrack = this.localStream ? this.localStream.getVideoTracks().find(t => t.readyState === 'live') : null;

            for (const peer of this.peers) {
                const pc = this.peerConnections[peer.id];
                if (!pc) continue;

                if (this.screenSenders[peer.id]) {
                    try { pc.removeTrack(this.screenSenders[peer.id]); } catch (e) {}
                    delete this.screenSenders[peer.id];
                    await this.renegotiatePeer(peer.id, { sharing: false, cameraOn: this.isCameraOn });
                } else if (camTrack) {
                    const sender = pc.getSenders().find(s => s.track && s.track.kind === 'video');
                    if (sender) {
                        camTrack.enabled = this.isCameraOn;
                        await sender.replaceTrack(camTrack);
                    }
                }
            }

            this.attachLocalVideos();
            if (wasSharing) {
                this.broadcastToAllPeers('group-screen-share-status', { sharing: false });
            }
        },

        toggleFullScreen() {
            const container = document.getElementById('crmGroupCallContainer');
            if (!this.isFullScreen) {
                this.isMinimized = false;
                this.isFullScreen = true;
                if (container && container.requestFullscreen) {
                    container.requestFullscreen().catch(() => {});
                }
            } else {
                this.isFullScreen = false;
                if (document.fullscreenElement && document.exitFullscreen) {
                    document.exitFullscreen().catch(() => {});
                }
            }
        },

        toggleMinimize() {
            if (this.isFullScreen) {
                this.isFullScreen = false;
                if (document.fullscreenElement && document.exitFullscreen) {
                    document.exitFullscreen().catch(() => {});
                }
            }
            this.isMinimized = !this.isMinimized;
        },

        // ══════════════════════════════════════════════════════════════
        // GROUP CALL RECORDING (ALL PARTICIPANTS + SCREEN → POST IN CHAT)
        // ══════════════════════════════════════════════════════════════
        async toggleRecording() {
            if (!this.isRecording) {
                await this.startRecording();
            } else {
                await this.stopRecording(true);
            }
        },

        refreshRecordingAudioSources() {
            if (!this.recordingAudioCtx || !this.recordingAudioDest) return;
            try {
                if (this.recordingAudioCtx.state === 'suspended') {
                    this.recordingAudioCtx.resume().catch(() => {});
                }

                // Local microphone
                if (!this.recordingLocalSource && this.localStream && this.localStream.getAudioTracks().length > 0) {
                    const localAudio = new MediaStream(this.localStream.getAudioTracks());
                    this.recordingLocalSource = this.recordingAudioCtx.createMediaStreamSource(localAudio);
                    this.recordingLocalSource.connect(this.recordingAudioDest);
                }

                // Every remote participant's audio stream
                this.peers.forEach(peer => {
                    if (peer.audioStream && peer.audioStream.getAudioTracks().length > 0) {
                        const track = peer.audioStream.getAudioTracks()[0];
                        const existing = this.recordingRemoteSources[peer.id];
                        if (!existing || existing.trackId !== track.id) {
                            if (existing) {
                                try { existing.node.disconnect(); } catch (e) {}
                            }
                            const node = this.recordingAudioCtx.createMediaStreamSource(peer.audioStream);
                            node.connect(this.recordingAudioDest);
                            this.recordingRemoteSources[peer.id] = { trackId: track.id, node };
                        }
                    }
                });
            } catch (e) {
                this.debugWarn('Group recording mixer error:', e);
            }
        },

        drawVideoContain(ctx, videoEl, x, y, w, h, mirror = false) {
            const vw = videoEl.videoWidth;
            const vh = videoEl.videoHeight;
            if (!vw || !vh) return;
            const scale = Math.min(w / vw, h / vh);
            const dw = vw * scale;
            const dh = vh * scale;
            const dx = x + (w - dw) / 2;
            const dy = y + (h - dh) / 2;
            ctx.save();
            if (mirror) {
                ctx.translate(dx + dw, dy);
                ctx.scale(-1, 1);
                ctx.drawImage(videoEl, 0, 0, dw, dh);
            } else {
                ctx.drawImage(videoEl, dx, dy, dw, dh);
            }
            ctx.restore();
        },

        drawParticipantTile(ctx, x, y, w, h, name, userId, videoEl, mirror = false) {
            ctx.save();
            ctx.fillStyle = '#0f172a';
            ctx.fillRect(x, y, w, h);

            if (videoEl && videoEl.readyState >= 2 && videoEl.videoWidth > 0) {
                this.drawVideoContain(ctx, videoEl, x, y, w, h, mirror);
            } else {
                const cx = x + w / 2;
                const cy = y + h / 2 - 12;
                const r = Math.min(w, h) * 0.17;
                ctx.beginPath();
                ctx.arc(cx, cy, r, 0, Math.PI * 2);
                ctx.fillStyle = this.getAvatarColor(userId);
                ctx.fill();

                ctx.fillStyle = '#ffffff';
                ctx.font = `bold ${Math.max(18, Math.round(r * 0.85))}px sans-serif`;
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(this.getInitials(name), cx, cy + 1);
            }

            ctx.strokeStyle = '#334155';
            ctx.lineWidth = 2;
            ctx.strokeRect(x, y, w, h);

            // Name tag
            const label = name || 'Member';
            ctx.font = 'bold 13px sans-serif';
            const tw = ctx.measureText(label).width;
            ctx.fillStyle = 'rgba(0, 0, 0, 0.7)';
            ctx.fillRect(x + 10, y + h - 30, tw + 16, 22);
            ctx.fillStyle = '#ffffff';
            ctx.textAlign = 'left';
            ctx.textBaseline = 'middle';
            ctx.fillText(label, x + 18, y + h - 19);
            ctx.restore();
        },

        drawGroupRecordingFrame(ctx, w, h) {
            ctx.fillStyle = '#020617';
            ctx.fillRect(0, 0, w, h);

            const spotEl = document.getElementById('groupSpotlightVideo');
            if (this.hasSpotlightScreen && spotEl && spotEl.readyState >= 2 && spotEl.videoWidth > 0) {
                // Record full shared screen (contain, zero cropping)
                this.drawVideoContain(ctx, spotEl, 0, 0, w, h, false);
            } else {
                // Draw multi-participant grid
                const tiles = [
                    {
                        id: this.currentUserId,
                        name: this.currentUserName + ' (You)',
                        videoEl: this.isCameraOn ? document.getElementById('groupLocalVideo') : null,
                        mirror: true
                    },
                    ...this.peers.map(p => ({
                        id: p.id,
                        name: p.name,
                        videoEl: p.cameraOn ? document.getElementById(`groupPeerVideo-${p.id}`) : null,
                        mirror: false
                    }))
                ];

                const count = tiles.length;
                const cols = count <= 1 ? 1 : (count <= 4 ? 2 : 3);
                const rows = Math.ceil(count / cols);
                const pad = 12;
                const tileW = (w - pad * (cols + 1)) / cols;
                const tileH = (h - pad * (rows + 1)) / rows;

                tiles.forEach((tile, idx) => {
                    const col = idx % cols;
                    const row = Math.floor(idx / cols);
                    const x = pad + col * (tileW + pad);
                    const y = pad + row * (tileH + pad);
                    this.drawParticipantTile(ctx, x, y, tileW, tileH, tile.name, tile.id, tile.videoEl, tile.mirror);
                });
            }

            // Top-left live recording overlay badge
            ctx.save();
            const badgeText = `REC ${this.formattedRecordingDuration}  |  #${this.roomName} (${this.participantCount})`;
            ctx.font = 'bold 13px monospace';
            const textW = ctx.measureText(badgeText).width;
            ctx.fillStyle = 'rgba(15, 23, 42, 0.8)';
            ctx.fillRect(16, 16, textW + 34, 30);
            ctx.beginPath();
            ctx.arc(30, 31, 5, 0, Math.PI * 2);
            ctx.fillStyle = '#ef4444';
            ctx.fill();
            ctx.fillStyle = '#f8fafc';
            ctx.textAlign = 'left';
            ctx.textBaseline = 'middle';
            ctx.fillText(badgeText, 42, 31);
            ctx.restore();
        },

        async startRecording() {
            if (this.isRecording || this.callState !== 'connected') return;
            if (typeof MediaRecorder === 'undefined') {
                alert('Call recording is not supported in this browser.');
                return;
            }

            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                this.recordingAudioCtx = new AudioCtx();
                if (this.recordingAudioCtx.state === 'suspended') {
                    await this.recordingAudioCtx.resume();
                }
                this.recordingAudioDest = this.recordingAudioCtx.createMediaStreamDestination();
                this.recordingLocalSource = null;
                this.recordingRemoteSources = {};

                // Continuous near-silent carrier so WebM audio timestamps stay synced
                const osc = this.recordingAudioCtx.createOscillator();
                const gain = this.recordingAudioCtx.createGain();
                gain.gain.value = 0.00001;
                osc.connect(gain);
                gain.connect(this.recordingAudioDest);
                osc.start();

                this.refreshRecordingAudioSources();

                const canvas = document.createElement('canvas');
                canvas.width = 1280;
                canvas.height = 720;
                this.recordingCanvas = canvas;
                const ctx = canvas.getContext('2d');

                this.isRecording = true;
                this.recordingSeconds = 0;
                this.recordedChunks = [];

                this.drawGroupRecordingFrame(ctx, canvas.width, canvas.height);
                this.recordingDrawInterval = setInterval(() => {
                    if (!this.isRecording) return;
                    this.drawGroupRecordingFrame(ctx, canvas.width, canvas.height);
                }, 40);

                const canvasStream = canvas.captureStream(25);
                this.recordingStream = new MediaStream([
                    ...canvasStream.getVideoTracks(),
                    ...this.recordingAudioDest.stream.getAudioTracks()
                ]);

                const mimeCandidates = ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];
                let selectedMime = '';
                for (const m of mimeCandidates) {
                    if (MediaRecorder.isTypeSupported(m)) { selectedMime = m; break; }
                }
                this.recordingMimeType = selectedMime || 'video/webm';

                const opts = selectedMime
                    ? { mimeType: selectedMime, videoBitsPerSecond: 2000000, audioBitsPerSecond: 128000 }
                    : { videoBitsPerSecond: 2000000, audioBitsPerSecond: 128000 };

                this.mediaRecorder = new MediaRecorder(this.recordingStream, opts);
                this.mediaRecorder.ondataavailable = (e) => {
                    if (e.data && e.data.size > 0) this.recordedChunks.push(e.data);
                };
                this.mediaRecorder.start(1000);

                this.recordingTimerInterval = setInterval(() => {
                    this.recordingSeconds++;
                }, 1000);

                this.broadcastToAllPeers('group-recording-status', {
                    recording: true,
                    byName: this.currentUserName
                });
            } catch (err) {
                console.error('[GroupCall] Recording start failed:', err);
                alert('Could not start group call recording: ' + err.message);
                this.cleanupRecordingResources();
            }
        },

        stopRecording(notifyPeers = true) {
            if (!this.isRecording && !this.mediaRecorder) return Promise.resolve();

            const targetRoomId = this.roomId;
            const targetRoomLabel = (this.roomName || 'group').replace(/[^a-zA-Z0-9_-]+/g, '_');
            const recDuration = this.recordingSeconds;
            const recCallType = this.callType;
            const mimeType = this.recordingMimeType || 'video/webm';

            this.isRecording = false;
            if (this.recordingTimerInterval) {
                clearInterval(this.recordingTimerInterval);
                this.recordingTimerInterval = null;
            }

            if (notifyPeers) {
                this.broadcastToAllPeers('group-recording-status', { recording: false, byName: '' });
            }

            return new Promise((resolve) => {
                const recorder = this.mediaRecorder;
                const finalize = async () => {
                    const chunks = [...this.recordedChunks];
                    this.cleanupRecordingResources();
                    if (chunks.length > 0) {
                        const blob = new Blob(chunks, { type: mimeType });
                        await this.publishRecordingToGroupChat(blob, targetRoomId, targetRoomLabel, recDuration, recCallType);
                    }
                    resolve();
                };

                if (!recorder || recorder.state === 'inactive') {
                    finalize();
                    return;
                }

                recorder.onstop = finalize;
                try {
                    recorder.stop();
                } catch (e) {
                    finalize();
                }
            });
        },

        async publishRecordingToGroupChat(blob, roomId, roomLabel, durationSeconds, callType) {
            const now = new Date();
            const pad = (n) => String(n).padStart(2, '0');
            const stamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}_${pad(now.getHours())}-${pad(now.getMinutes())}-${pad(now.getSeconds())}`;
            const filename = `group-recording_${roomLabel}_${stamp}.webm`;

            // Upload recording directly into the group chat so ALL members (including those who missed the call) receive it!
            if (roomId) {
                this.isUploadingRecording = true;
                try {
                    const formData = new FormData();
                    formData.append('recording', blob, filename);
                    formData.append('duration_seconds', String(durationSeconds || 0));
                    formData.append('call_type', callType || 'video');

                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                    await axios.post(`{{ url('/call/group') }}/${roomId}/recording`, formData, {
                        headers: {
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                    this.debugLog('☁️ Group recording shared to chat successfully:', filename);
                    return;
                } catch (err) {
                    console.error('[GroupCall] Failed to upload recording to chat, downloading locally instead:', err);
                    alert('Could not upload the recording to chat (file may exceed server upload limit). Saving a copy to your computer instead.');
                } finally {
                    this.isUploadingRecording = false;
                }
            }

            // Fallback local download if upload failed
            try {
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.style.display = 'none';
                a.href = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                setTimeout(() => {
                    document.body.removeChild(a);
                    URL.revokeObjectURL(url);
                }, 2000);
            } catch (e) {}
        },

        cleanupRecordingResources() {
            this.isRecording = false;
            this.recordingSeconds = 0;
            if (this.recordingTimerInterval) {
                clearInterval(this.recordingTimerInterval);
                this.recordingTimerInterval = null;
            }
            if (this.recordingDrawInterval) {
                clearInterval(this.recordingDrawInterval);
                this.recordingDrawInterval = null;
            }
            if (this.recordingStream) {
                this.recordingStream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
                this.recordingStream = null;
            }
            if (this.recordingAudioCtx) {
                try { if (this.recordingAudioCtx.state !== 'closed') this.recordingAudioCtx.close(); } catch (e) {}
                this.recordingAudioCtx = null;
            }
            this.recordingAudioDest = null;
            this.recordingLocalSource = null;
            this.recordingRemoteSources = {};
            this.recordingCanvas = null;
            this.mediaRecorder = null;
            this.recordedChunks = [];
        },

        resetGroupCallState() {
            this.stopTimer();
            this.stopRingTone(false);
            this.cleanupRecordingResources();

            Object.keys(this.peerConnections).forEach(pid => {
                try { this.peerConnections[pid].close(); } catch (e) {}
            });
            this.peerConnections = {};
            this.iceCandidateQueues = {};
            this.screenSenders = {};
            this.peers = [];

            if (this.localStream) {
                this.localStream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
                this.localStream = null;
            }
            if (this.screenStream) {
                this.screenStream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
                this.screenStream = null;
            }

            const localEl = document.getElementById('groupLocalVideo');
            if (localEl) localEl.srcObject = null;
            const spotEl = document.getElementById('groupSpotlightVideo');
            if (spotEl) spotEl.srcObject = null;

            if (document.fullscreenElement) {
                try { document.exitFullscreen().catch(() => {}); } catch (e) {}
            }

            this.callState = 'idle';
            this.roomId = null;
            this.roomName = '';
            this.callId = null;
            this.incomingCall = null;
            this.isMinimized = false;
            this.isFullScreen = false;
            this.isMuted = false;
            this.isCameraOn = false;
            this.hasLocalCamera = false;
            this.isScreenSharing = false;
            this.remoteRecordingBy = '';
            this.durationSeconds = 0;
        },

        startTimer() {
            this.stopTimer();
            this.durationSeconds = 0;
            this.timerInterval = setInterval(() => {
                this.durationSeconds++;
            }, 1000);
        },

        stopTimer() {
            if (this.timerInterval) {
                clearInterval(this.timerInterval);
                this.timerInterval = null;
            }
        },

        startRingTone() {
            this.stopRingTone(false);
            if (this.callState !== 'ringing') return;
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                const ctx = new AudioCtx();
                this.audioContext = ctx;

                const playTone = () => {
                    if (!this.audioContext || this.callState !== 'ringing') {
                        this.stopRingTone(false);
                        return;
                    }
                    const osc1 = this.audioContext.createOscillator();
                    const osc2 = this.audioContext.createOscillator();
                    const gain = this.audioContext.createGain();
                    osc1.connect(gain);
                    osc2.connect(gain);
                    gain.connect(this.audioContext.destination);
                    osc1.frequency.setValueAtTime(523.25, this.audioContext.currentTime);
                    osc2.frequency.setValueAtTime(659.25, this.audioContext.currentTime);
                    gain.gain.setValueAtTime(0.1, this.audioContext.currentTime);
                    gain.gain.exponentialRampToValueAtTime(0.001, this.audioContext.currentTime + 1.0);
                    osc1.start();
                    osc2.start();
                    osc1.stop(this.audioContext.currentTime + 1.0);
                    osc2.stop(this.audioContext.currentTime + 1.0);
                };

                playTone();
                this.ringtoneInterval = setInterval(playTone, 2600);
            } catch (e) {}
        },

        stopRingTone(broadcastToTabs = true) {
            if (this.ringtoneInterval) {
                clearInterval(this.ringtoneInterval);
                this.ringtoneInterval = null;
            }
            if (this.audioContext) {
                try { this.audioContext.close(); } catch (e) {}
                this.audioContext = null;
            }
            if (broadcastToTabs) {
                try { localStorage.setItem('crm_group_call_stop_ringing', Date.now().toString()); } catch (e) {}
            }
        }
    };
}

window.groupCallManagerComponent = groupCallManagerComponent;
if (window.Alpine) {
    window.Alpine.data('groupCallManagerComponent', groupCallManagerComponent);
}
document.addEventListener('alpine:init', () => {
    Alpine.data('groupCallManagerComponent', groupCallManagerComponent);
});
</script>

<style>
.crm-grp-container {
    position: fixed !important;
    top: 50% !important;
    left: 50% !important;
    transform: translate(-50%, -50%) !important;
    z-index: 2147483647 !important;
    width: 980px !important;
    max-width: 95vw !important;
    height: 650px !important;
    max-height: 88vh !important;
    font-family: inherit !important;
    transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1) !important;
    box-sizing: border-box !important;
}

.crm-grp-container.crm-fullscreen {
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    transform: none !important;
    width: 100vw !important;
    max-width: 100vw !important;
    height: 100vh !important;
    max-height: 100vh !important;
}

.crm-grp-container.crm-fullscreen .crm-connected-window {
    border-radius: 0 !important;
    border: none !important;
}

.crm-grp-container.crm-minimized {
    top: auto !important;
    left: auto !important;
    bottom: 24px !important;
    right: 24px !important;
    transform: none !important;
    width: 340px !important;
    max-width: 92vw !important;
    height: auto !important;
    max-height: none !important;
}

.crm-grp-stage {
    flex: 1 !important;
    min-height: 0 !important;
    background: #020617 !important;
    display: flex;
    flex-direction: column !important;
    overflow: hidden !important;
    padding: 12px !important;
    gap: 10px !important;
}

.crm-grp-spotlight {
    flex: 1 !important;
    min-height: 0 !important;
    position: relative !important;
    background: #000000 !important;
    border-radius: 14px !important;
    overflow: hidden !important;
    border: 1px solid #334155 !important;
}

.crm-grp-spotlight-label {
    position: absolute !important;
    top: 10px !important;
    left: 12px !important;
    background: rgba(15, 23, 42, 0.82) !important;
    color: #e2e8f0 !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    padding: 4px 10px !important;
    border-radius: 8px !important;
    border: 1px solid rgba(148, 163, 184, 0.25) !important;
    z-index: 5 !important;
}

.crm-grp-grid {
    flex: 1 !important;
    min-height: 0 !important;
    display: grid;
    gap: 12px !important;
    width: 100% !important;
    height: 100% !important;
}

.crm-grp-strip {
    height: 118px !important;
    flex-shrink: 0 !important;
    display: flex;
    gap: 10px !important;
    overflow-x: auto !important;
    padding-bottom: 2px !important;
}

.crm-grp-tile {
    position: relative !important;
    background: #0f172a !important;
    border: 1px solid #334155 !important;
    border-radius: 16px !important;
    overflow: hidden !important;
    display: flex;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    min-height: 0 !important;
}

.crm-grp-strip .crm-grp-tile {
    width: 175px !important;
    flex-shrink: 0 !important;
    border-radius: 12px !important;
}

.crm-grp-tile-video {
    width: 100% !important;
    height: 100% !important;
    object-fit: cover !important;
    display: block;
}

.crm-grp-tile-avatar {
    width: 68px !important;
    height: 68px !important;
    border-radius: 50% !important;
    display: flex;
    align-items: center !important;
    justify-content: center !important;
    font-size: 24px !important;
    font-weight: 800 !important;
    color: #ffffff !important;
    box-shadow: 0 10px 20px rgba(0, 0, 0, 0.35) !important;
}

.crm-grp-strip .crm-grp-tile-avatar {
    width: 44px !important;
    height: 44px !important;
    font-size: 16px !important;
}

.crm-grp-tile-name {
    position: absolute !important;
    bottom: 8px !important;
    left: 10px !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    color: #ffffff !important;
    background: rgba(0, 0, 0, 0.72) !important;
    padding: 3px 8px !important;
    border-radius: 6px !important;
    display: inline-flex;
    align-items: center !important;
    gap: 6px !important;
    z-index: 4 !important;
}

.crm-grp-uploading-banner {
    background: #4f46e5 !important;
    color: #ffffff !important;
    padding: 8px 14px !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    text-align: center !important;
    display: flex;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
}
</style>

<!-- ══════════════════════════════════════════════════════════════ -->
<!-- GROUP CALL OVERLAYS                                            -->
<!-- ══════════════════════════════════════════════════════════════ -->
<div x-data="groupCallManagerComponent()"
     @start-group-call.window="startGroupCall($event.detail)"
     @join-group-call.window="joinGroupCall($event.detail)"
     class="crm-call-root">

    <!-- Dedicated unmuted audio elements for every remote peer in the group call -->
    <template x-for="peer in peers" :key="'audio-' + peer.id">
        <audio :id="'groupRemoteAudio-' + peer.id" autoplay playsinline style="position: fixed; top: -9999px; left: -9999px; width: 1px; height: 1px; opacity: 0.01; pointer-events: none;"></audio>
    </template>

    <!-- 1. INCOMING GROUP CALL POPUP -->
    <div x-cloak
         style="display: none;"
         x-show="callState === 'ringing' && incomingCall"
         class="crm-incoming-dialog">
        <div class="crm-incoming-header">
            <div class="crm-avatar-ring">
                <div class="crm-avatar">
                    <span x-text="incomingCall ? getInitials(incomingCall.roomName) : 'G'"></span>
                </div>
                <div class="crm-pulse-circle"></div>
            </div>
            <div class="crm-incoming-info">
                <div class="crm-badge" :class="incomingCall?.callType === 'video' ? 'crm-badge-video' : 'crm-badge-audio'">
                    <span x-text="incomingCall?.callType === 'video' ? '📹 Group Video Call' : '📞 Group Voice Call'"></span>
                </div>
                <h3 class="crm-caller-name" x-text="'#' + (incomingCall?.roomName || 'Group')"></h3>
                <p class="crm-caller-status" x-text="(incomingCall?.startedByName || 'A member') + ' started a group call...'"></p>
            </div>
        </div>
        <div class="crm-incoming-actions">
            <button type="button" @click="dismissIncomingGroupCall()" class="crm-btn crm-btn-decline">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/>
                </svg>
                <span>Dismiss</span>
            </button>
            <button type="button" @click="joinGroupCall()" class="crm-btn crm-btn-accept">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>
                </svg>
                <span>Join Call</span>
            </button>
        </div>
    </div>

    <!-- 2. ACTIVE GROUP CALL WINDOW -->
    <div id="crmGroupCallContainer"
         x-cloak
         style="display: none;"
         x-show="callState === 'connected'"
         class="crm-grp-container"
         :class="{
             'crm-minimized': isMinimized,
             'crm-fullscreen': isFullScreen && !isMinimized
         }">

        <div class="crm-connected-window">
            <!-- Header Bar -->
            <div class="crm-header-bar">
                <div class="crm-header-left">
                    <span class="crm-live-dot" style="background: #10b981; box-shadow: 0 0 8px #10b981;"></span>
                    <span class="crm-header-name" x-text="'#' + roomName"></span>
                    <span class="crm-header-timer" x-text="participantCount + (participantCount === 1 ? ' member' : ' members')"></span>
                    <span class="crm-header-timer" x-text="formattedDuration"></span>
                    <span x-cloak x-show="isRecording" class="crm-rec-pill" title="Recording group call (will be shared in group chat)">
                        <span class="crm-rec-dot"></span>
                        <span x-text="'REC ' + formattedRecordingDuration"></span>
                    </span>
                    <span x-cloak x-show="!isRecording && remoteRecordingBy" class="crm-rec-pill">
                        <span class="crm-rec-dot"></span>
                        <span x-text="remoteRecordingBy + ' is recording'"></span>
                    </span>
                </div>
                <div class="crm-header-right">
                    <!-- Full Screen -->
                    <button type="button" @click="toggleFullScreen()" class="crm-icon-btn" :title="isFullScreen ? 'Exit Full Screen' : 'Full Screen'">
                        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="!isFullScreen">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4h4M20 8V4h-4M4 16v4h4M20 16v4h-4"/>
                        </svg>
                        <svg x-cloak width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="isFullScreen">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/>
                        </svg>
                    </button>
                    <!-- Minimize -->
                    <button type="button" @click="toggleMinimize()" class="crm-icon-btn" :title="isMinimized ? 'Restore Window' : 'Minimize Window'">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="!isMinimized">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                        </svg>
                        <svg x-cloak width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="isMinimized">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Uploading Recording Banner -->
            <div x-cloak x-show="isUploadingRecording" class="crm-grp-uploading-banner">
                <span>☁️ Saving group call recording to chat so all members can watch...</span>
            </div>

            <!-- Main Group Stage -->
            <div class="crm-grp-stage" x-show="!isMinimized">

                <!-- Screen Share Spotlight Stage (visible whenever ANY member shares their screen) -->
                <div x-cloak
                     x-show="hasSpotlightScreen"
                     class="crm-grp-spotlight"
                     @dblclick="toggleFullScreen()"
                     title="Double-click to toggle full screen">
                    <span class="crm-grp-spotlight-label"
                          x-text="isScreenSharing ? '🖥 You are sharing your screen' : ('🖥 ' + (activeScreenPeer?.name || 'Member') + '\'s Screen')"></span>
                    <video id="groupSpotlightVideo" autoplay playsinline muted style="width: 100%; height: 100%; object-fit: contain; background: #000; display: block;"></video>
                </div>

                <!-- Participant Tiles (Full Grid normally, Bottom Strip during Screen Share) -->
                <div :class="hasSpotlightScreen ? 'crm-grp-strip' : 'crm-grp-grid'"
                     :style="hasSpotlightScreen ? '' : gridColumnsStyle">

                    <!-- Self Tile ("You") -->
                    <div class="crm-grp-tile">
                        <video id="groupLocalVideo"
                               autoplay
                               playsinline
                               muted
                               x-show="isCameraOn || isScreenSharing"
                               class="crm-grp-tile-video"
                               :style="isScreenSharing ? 'object-fit: contain; transform: none;' : 'object-fit: cover; transform: scaleX(-1);'"></video>
                        <div x-cloak
                             x-show="!isCameraOn && !isScreenSharing"
                             class="crm-grp-tile-avatar"
                             :style="'background: ' + getAvatarColor(currentUserId)">
                            <span x-text="getInitials(currentUserName)"></span>
                        </div>
                        <span class="crm-grp-tile-name">
                            <span style="width: 7px; height: 7px; border-radius: 50%; background: #10b981;"></span>
                            <span x-text="currentUserName + ' (You)'"></span>
                            <span x-cloak x-show="isMuted" style="color: #f87171;">🔇</span>
                        </span>
                    </div>

                    <!-- Remote Participant Tiles -->
                    <template x-for="peer in peers" :key="'tile-' + peer.id">
                        <div class="crm-grp-tile">
                            <video :id="'groupPeerVideo-' + peer.id"
                                   autoplay
                                   playsinline
                                   muted
                                   x-show="peer.hasVideo && (peer.cameraOn || peer.isScreenSharing)"
                                   class="crm-grp-tile-video"
                                   :style="peer.isScreenSharing ? 'object-fit: contain;' : 'object-fit: cover;'"></video>
                            <div x-cloak
                                 x-show="!(peer.hasVideo && (peer.cameraOn || peer.isScreenSharing))"
                                 class="crm-grp-tile-avatar"
                                 :style="'background: ' + getAvatarColor(peer.id)">
                                <span x-text="getInitials(peer.name)"></span>
                            </div>
                            <span class="crm-grp-tile-name">
                                <span :style="peer.connected ? 'width: 7px; height: 7px; border-radius: 50%; background: #10b981;' : 'width: 7px; height: 7px; border-radius: 50%; background: #f59e0b;'"></span>
                                <span x-text="peer.name"></span>
                            </span>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Controls Footer -->
            <div class="crm-footer-bar">
                <!-- Mute Mic -->
                <button type="button" @click="toggleMute()"
                        class="crm-ctrl-btn"
                        :class="isMuted ? 'crm-ctrl-btn-active' : ''"
                        :title="isMuted ? 'Unmute Mic' : 'Mute Mic'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="!isMuted">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z"/>
                    </svg>
                    <svg x-cloak width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="isMuted">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z M17 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2"/>
                    </svg>
                </button>

                <!-- Camera Toggle -->
                <button type="button" @click="toggleCamera()"
                        class="crm-ctrl-btn"
                        :class="callType === 'video' && !isCameraOn ? 'crm-ctrl-btn-active' : ''"
                        :title="isCameraOn ? 'Turn Off Camera' : 'Turn On Camera'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="isCameraOn">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                    </svg>
                    <svg x-cloak width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="!isCameraOn">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636"/>
                    </svg>
                </button>

                <!-- Screen Share -->
                <button type="button" @click="toggleScreenShare()"
                        class="crm-ctrl-btn"
                        :class="isScreenSharing ? 'crm-ctrl-btn-active' : ''"
                        :title="isScreenSharing ? 'Stop Screen Share' : 'Share Screen'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                    </svg>
                </button>

                <!-- Record Group Call (Saves & Posts directly into Group Chat!) -->
                <button type="button" @click="toggleRecording()"
                        class="crm-ctrl-btn"
                        :class="isRecording ? 'crm-ctrl-btn-recording' : ''"
                        :disabled="isUploadingRecording"
                        :title="isRecording ? 'Stop Recording & Share in Group Chat' : 'Record Group Call & Share in Chat'">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" x-show="!isRecording">
                        <circle cx="12" cy="12" r="9" stroke-width="2"></circle>
                        <circle cx="12" cy="12" r="4.5" fill="#ef4444" stroke="none"></circle>
                    </svg>
                    <svg x-cloak width="18" height="18" viewBox="0 0 24 24" fill="currentColor" x-show="isRecording">
                        <rect x="6" y="6" width="12" height="12" rx="2"></rect>
                    </svg>
                </button>

                <!-- Leave Group Call -->
                <button type="button" @click="leaveGroupCall()" class="crm-btn crm-btn-hangup" style="padding: 10px 22px;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M16 8l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2M5 3a2 2 0 00-2 2v1c0 8.284 6.716 15 15 15h1a2 2 0 002-2v-3.28a1 1 0 00-.684-.948l-4.493-1.498a1 1 0 00-1.21.502l-1.13 2.257a11.042 11.042 0 01-5.516-5.517l2.257-1.128a1 1 0 00.502-1.21L9.228 3.683A1 1 0 008.279 3H5z"/>
                    </svg>
                    <span>Leave Call</span>
                </button>
            </div>
        </div>
    </div>
</div>
