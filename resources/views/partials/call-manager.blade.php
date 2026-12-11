<!-- ══════════════════════════════════════════════════════════════ -->
<!-- CALL MANAGER CONTROLLER (ALPINE & WEBRTC LOGIC)               -->
<!-- Defined at top so Alpine finds it immediately upon parsing    -->
<!-- ══════════════════════════════════════════════════════════════ -->
<script>
    function callManagerComponent() {
        return {
            currentUserId: {{ auth()->id() ?? 'null' }},
            currentUserName: "{{ addslashes(auth()->user()->name ?? '') }}",
            isDebug: {{ config('app.debug') ? 'true' : 'false' }},
            _initialized: false,
            callSessionId: null,
            callState: 'idle', // 'idle', 'calling', 'ringing', 'connected'
            callType: 'audio', // 'audio' or 'video'
            roomId: null,
            targetUserId: null,
            callerId: null,
            callerName: '',
            remoteUserName: '',
            isMinimized: false,
            isFullScreen: false,
            isMuted: false,
            isCameraOn: true,
            hasLocalCamera: false,
            isScreenSharing: false,
            isAccepting: false,
            remoteHasVideo: false,
            remoteCameraOn: true,
            remoteIsScreenSharing: false,
            mediaConnected: false,
            audioPlaybackBlocked: false,
            screenSender: null,
            isRecording: false,
            remoteIsRecording: false,
            recordingSeconds: 0,
            recordingTimerInterval: null,
            mediaRecorder: null,
            recordedChunks: [],
            recordingMimeType: 'video/webm',
            recordingAudioCtx: null,
            recordingAudioDest: null,
            recordingLocalAudioSource: null,
            recordingRemoteAudioSource: null,
            recordingRemoteTrackId: null,
            recordingCanvas: null,
            recordingDrawInterval: null,
            recordingStream: null,
            durationSeconds: 0,
            timerInterval: null,
            callTimeout: null,
            audioContext: null,
            playbackAudioContext: null,
            remoteAudioSourceNode: null,
            ringtoneInterval: null,
            rtpStatsInterval: null,
            peerConnection: null,
            localStream: null,
            remoteStream: null,
            remoteAudioStream: null,
            screenStream: null,
            iceCandidateQueue: [],
            processedSignalIds: new Set(),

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

            normalizeSdp(descInput, defaultType = 'offer') {
                let type = defaultType;
                let sdp = '';
                if (typeof descInput === 'object' && descInput !== null) {
                    type = descInput.type || defaultType;
                    sdp = descInput.sdp || '';
                } else if (typeof descInput === 'string') {
                    sdp = descInput;
                }
                // Restore standard CRLF line endings and mandatory trailing \r\n stripped by Laravel TrimStrings middleware
                sdp = sdp.replace(/\r?\n/g, '\r\n').trim() + '\r\n';
                return { type, sdp };
            },

            waitForIceGathering(timeoutMs = 350) {
                if (!this.peerConnection || this.peerConnection.iceGatheringState === 'complete') {
                    return Promise.resolve();
                }
                return new Promise((resolve) => {
                    let done = false;
                    const finish = () => {
                        if (done) return;
                        done = true;
                        clearTimeout(timer);
                        if (this.peerConnection) {
                            this.peerConnection.removeEventListener('icegatheringstatechange', checkState);
                        }
                        resolve();
                    };
                    const checkState = () => {
                        if (!this.peerConnection || this.peerConnection.iceGatheringState === 'complete') {
                            finish();
                        }
                    };
                    const timer = setTimeout(finish, timeoutMs);
                    this.peerConnection.addEventListener('icegatheringstatechange', checkState);
                });
            },

            debugLog(...args) {
                if (this.isDebug) {
                    console.log('[WebRTC Debug]', ...args);
                }
            },

            debugWarn(...args) {
                if (this.isDebug) {
                    console.warn('[WebRTC Debug]', ...args);
                }
            },

            logAudioTracks(stream, label = 'Stream') {
                if (!this.isDebug) return;
                if (!stream) {
                    this.debugWarn(`${label}: stream is null`);
                    return;
                }
                const audioTracks = stream.getAudioTracks();
                this.debugLog(`🎤 ${label} Audio Tracks (${audioTracks.length}):`, audioTracks.map(t => ({
                    id: t.id,
                    label: t.label,
                    enabled: t.enabled,
                    muted: t.muted,
                    readyState: t.readyState,
                    settings: t.getSettings ? t.getSettings() : {}
                })));
            },

            logSdpAudioSection(sdpObj, label = 'SDP') {
                if (!this.isDebug || !sdpObj) return;
                const sdpStr = typeof sdpObj === 'string' ? sdpObj : (sdpObj.sdp || '');
                const lines = sdpStr.split(/\r?\n/);
                let inAudio = false;
                const audioLines = [];
                for (const line of lines) {
                    if (line.startsWith('m=audio')) {
                        inAudio = true;
                        audioLines.push(line);
                    } else if (line.startsWith('m=')) {
                        inAudio = false;
                    } else if (inAudio && (
                        line.startsWith('a=sendrecv') ||
                        line.startsWith('a=sendonly') ||
                        line.startsWith('a=recvonly') ||
                        line.startsWith('a=inactive') ||
                        line.startsWith('a=mid:') ||
                        line.startsWith('a=rtpmap:111') ||
                        line.startsWith('a=ssrc:') ||
                        line.startsWith('a=setup:')
                    )) {
                        audioLines.push(line);
                    }
                }
                this.debugLog(`📄 ${label} Audio Section Summary:`, {
                    hasAudioSection: audioLines.some(l => l.startsWith('m=audio')),
                    direction: audioLines.find(l => /^a=(sendrecv|sendonly|recvonly|inactive)/.test(l)) || 'unknown',
                    hasAudioSsrc: audioLines.some(l => l.startsWith('a=ssrc:')),
                    lines: audioLines
                });
            },

            unlockRemoteAudio() {
                try {
                    const AudioCtx = window.AudioContext || window.webkitAudioContext;
                    if (AudioCtx) {
                        if (!this.playbackAudioContext || this.playbackAudioContext.state === 'closed') {
                            this.playbackAudioContext = new AudioCtx();
                        }
                        if (this.playbackAudioContext.state === 'suspended') {
                            this.playbackAudioContext.resume().catch(() => { });
                        }

                        // Prime <audio id="remoteAudio"> with a real silent MediaStream during the user click gesture
                        const remoteAudio = document.getElementById('remoteAudio');
                        if (remoteAudio && !this.remoteAudioStream) {
                            const dest = this.playbackAudioContext.createMediaStreamDestination();
                            const osc = this.playbackAudioContext.createOscillator();
                            const gain = this.playbackAudioContext.createGain();
                            gain.gain.value = 0.0001;
                            osc.connect(gain);
                            gain.connect(dest);
                            osc.start();
                            osc.stop(this.playbackAudioContext.currentTime + 0.05);

                            remoteAudio.srcObject = dest.stream;
                            remoteAudio.muted = false;
                            remoteAudio.volume = 1.0;
                            remoteAudio.play().then(() => {
                                this.debugLog('🔊 remoteAudio element unlocked via user gesture');
                            }).catch(err => {
                                this.debugWarn('remoteAudio gesture prime play() rejected:', err.message);
                            });
                        }
                    }
                } catch (e) {
                    this.debugWarn('unlockRemoteAudio error:', e);
                }
            },

            attachAndPlayRemoteAudio() {
                const remoteAudio = document.getElementById('remoteAudio');
                if (!remoteAudio || !this.remoteAudioStream) return;

                this.logAudioTracks(this.remoteAudioStream, 'RemoteAudioStream');

                if (remoteAudio.srcObject !== this.remoteAudioStream) {
                    remoteAudio.srcObject = this.remoteAudioStream;
                }
                remoteAudio.muted = false;
                remoteAudio.volume = 1.0;

                const playPromise = remoteAudio.play();
                if (playPromise !== undefined) {
                    playPromise.then(() => {
                        this.audioPlaybackBlocked = false;
                        this.debugLog('🔊 Remote audio playback active on #remoteAudio (paused=' + remoteAudio.paused + ', volume=' + remoteAudio.volume + ')');
                    }).catch(err => {
                        this.debugWarn('❌ Remote audio playback blocked or failed on #remoteAudio:', err.name, err.message);
                        this.audioPlaybackBlocked = true;
                        this.connectWebAudioFallback();
                    });
                }
            },

            connectWebAudioFallback() {
                try {
                    if (!this.remoteAudioStream || this.remoteAudioStream.getAudioTracks().length === 0) return;
                    const AudioCtx = window.AudioContext || window.webkitAudioContext;
                    if (!AudioCtx) return;

                    if (!this.playbackAudioContext || this.playbackAudioContext.state === 'closed') {
                        this.playbackAudioContext = new AudioCtx();
                    }
                    if (this.playbackAudioContext.state === 'suspended') {
                        this.playbackAudioContext.resume().catch(() => { });
                    }
                    if (this.remoteAudioSourceNode) {
                        try { this.remoteAudioSourceNode.disconnect(); } catch (e) { }
                    }
                    this.remoteAudioSourceNode = this.playbackAudioContext.createMediaStreamSource(this.remoteAudioStream);
                    this.remoteAudioSourceNode.connect(this.playbackAudioContext.destination);
                    this.debugLog('🔊 Connected remoteAudioStream through Web Audio API destination (state=' + this.playbackAudioContext.state + ')');
                } catch (e) {
                    this.debugWarn('Web Audio fallback error:', e);
                }
            },

            resumeBlockedAudio() {
                this.unlockRemoteAudio();
                if (this.playbackAudioContext && this.playbackAudioContext.state === 'suspended') {
                    this.playbackAudioContext.resume().catch(() => { });
                }
                this.attachAndPlayRemoteAudio();
            },

            attachAndPlayRemoteVideo() {
                const bindVideo = () => {
                    const remoteVideo = document.getElementById('remoteVideo');
                    if (remoteVideo && this.remoteStream) {
                        if (remoteVideo.srcObject !== this.remoteStream) {
                            remoteVideo.srcObject = this.remoteStream;
                        }
                        remoteVideo.muted = true;
                        const vp = remoteVideo.play();
                        if (vp !== undefined) {
                            vp.catch(e => this.debugWarn('remoteVideo play blocked:', e.message));
                        }
                    }
                };
                bindVideo();
                this.$nextTick(bindVideo);
                setTimeout(bindVideo, 100);
            },

            startRtpStatsMonitor() {
                this.stopRtpStatsMonitor();
                if (!this.isDebug) return;

                this.rtpStatsInterval = setInterval(async () => {
                    if (!this.peerConnection || this.callState !== 'connected') return;
                    try {
                        const stats = await this.peerConnection.getStats();
                        let outboundAudio = null;
                        let inboundAudio = null;
                        let activePair = null;

                        stats.forEach(report => {
                            if (report.type === 'outbound-rtp' && (report.kind === 'audio' || report.mediaType === 'audio')) {
                                outboundAudio = {
                                    packetsSent: report.packetsSent,
                                    bytesSent: report.bytesSent
                                };
                            } else if (report.type === 'inbound-rtp' && (report.kind === 'audio' || report.mediaType === 'audio')) {
                                inboundAudio = {
                                    packetsReceived: report.packetsReceived,
                                    bytesReceived: report.bytesReceived,
                                    packetsLost: report.packetsLost,
                                    jitter: report.jitter,
                                    audioLevel: report.audioLevel
                                };
                            } else if (report.type === 'candidate-pair' && (report.state === 'succeeded' || report.nominated)) {
                                activePair = {
                                    state: report.state,
                                    nominated: report.nominated,
                                    rtt: report.currentRoundTripTime,
                                    bytesSent: report.bytesSent,
                                    bytesReceived: report.bytesReceived
                                };
                            }
                        });

                        this.debugLog('📊 Audio RTP Stats:', {
                            iceState: this.peerConnection.iceConnectionState,
                            pcState: this.peerConnection.connectionState,
                            signalingState: this.peerConnection.signalingState,
                            outboundAudio,
                            inboundAudio,
                            activePair
                        });
                    } catch (e) {
                        this.debugWarn('Failed to read RTP stats:', e);
                    }
                }, 3000);
            },

            stopRtpStatsMonitor() {
                if (this.rtpStatsInterval) {
                    clearInterval(this.rtpStatsInterval);
                    this.rtpStatsInterval = null;
                }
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

            init() {
                if (!this.currentUserId || this._initialized) return;
                this._initialized = true;
                console.log('[WebRTC CallManager] Initialized for user:', this.currentUserId, '(' + this.currentUserName + ')');

                this.processedSignalIds = new Set();

                // 1. Listen for signals forwarded from custom events
                window.addEventListener('call-signal-received', (event) => {
                    console.log('[WebRTC CallManager] Received signal via window CustomEvent:', event.detail);
                    this.handleIncomingSignal(event.detail);
                });

                // 2. Cross-tab synchronization: stop ringing in all tabs when answered/declined/ended in any tab
                window.addEventListener('storage', (event) => {
                    if (event.key === 'crm_call_stop_ringing') {
                        this.stopRingTone(false);
                        if (this.callState === 'ringing') {
                            this.resetCallState(false);
                        }
                    }
                });

                // Sync native browser fullscreen exit (e.g. pressing Esc)
                document.addEventListener('fullscreenchange', () => {
                    if (!document.fullscreenElement && this.isFullScreen) {
                        this.isFullScreen = false;
                    }
                });

                // 3. Auto-cancel active/dialing calls if user refreshes or closes the tab
                window.addEventListener('beforeunload', () => {
                    this.stopRingTone(false);
                    if (this.callState !== 'idle' && (this.targetUserId || this.callerId)) {
                        const targetId = this.targetUserId || this.callerId;
                        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                        try {
                            fetch('{{ route('call.signal') }}', {
                                method: 'POST',
                                keepalive: true,
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-TOKEN': csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: JSON.stringify({
                                    target_user_id: targetId,
                                    room_id: this.roomId,
                                    type: 'call-ended',
                                    payload: { reason: 'page-unload' }
                                })
                            }).catch(() => { });
                        } catch (e) { }
                    }
                });

                // 4. Attach Echo signaling listener directly to target user's private channel
                this.waitForEcho(() => {
                    const userChannelName = `App.Models.User.${this.currentUserId}`;
                    const userChannel = window.Echo.private(userChannelName);
                    this.bindSignalListeners(userChannel, userChannelName);
                });

                // Make available globally for testing / debugging
                window.__callManager = this;
                window.__testIncomingCall = (callerName = 'Admin', callType = 'audio') => {
                    this.callerId = 1;
                    this.callerName = callerName;
                    this.remoteUserName = callerName;
                    this.callType = callType;
                    this.roomId = null;
                    this.callState = 'ringing';
                    this.startRingTone('incoming');
                    console.log('[WebRTC CallManager] Test incoming call triggered!');
                };
            },

            bindSignalListeners(channel, channelName) {
                console.log('[WebRTC CallManager] Subscribing to CallSignal on channel:', channelName);

                const handler = (data) => {
                    console.log(`[WebRTC CallManager] Received CallSignal on [${channelName}]:`, data);
                    this.handleIncomingSignal(data);
                };

                channel.listen('.CallSignal', handler);
            },

            waitForEcho(callback, attempts = 0) {
                if (window.Echo) {
                    callback();
                } else if (attempts < 25) {
                    setTimeout(() => this.waitForEcho(callback, attempts + 1), 400);
                } else {
                    console.warn('[WebRTC CallManager] Echo not detected after 10s.');
                }
            },

            async getLocalUserMedia() {
                const audioConstraints = {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true
                };

                if (this.callType !== 'video') {
                    this.isCameraOn = false;
                    this.hasLocalCamera = false;
                    try {
                        return await navigator.mediaDevices.getUserMedia({ audio: audioConstraints, video: false });
                    } catch (err) {
                        return await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
                    }
                }

                // Video call: try HD 720p -> SD 480p -> basic video -> audio-only fallback (keeping callType = 'video')
                const videoAttempts = [
                    { audio: audioConstraints, video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' } },
                    { audio: audioConstraints, video: { width: { ideal: 640 }, height: { ideal: 480 } } },
                    { audio: true, video: true }
                ];

                for (const constraints of videoAttempts) {
                    try {
                        const stream = await navigator.mediaDevices.getUserMedia(constraints);
                        const hasVideo = stream.getVideoTracks().length > 0;
                        this.isCameraOn = hasVideo;
                        this.hasLocalCamera = hasVideo;
                        return stream;
                    } catch (err) {
                        this.debugWarn('getUserMedia attempt failed, trying fallback:', err.name, err.message);
                    }
                }

                // Camera unavailable or busy (e.g. desktop without webcam): keep callType='video' so user can still see remote video
                console.warn('[WebRTC CallManager] Camera unavailable, joining video call with microphone only.');
                this.isCameraOn = false;
                this.hasLocalCamera = false;
                try {
                    return await navigator.mediaDevices.getUserMedia({ audio: audioConstraints, video: false });
                } catch (e) {
                    return await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
                }
            },

            // ══════════════════════════════════════════════════════════════
            // CALL INITIATION (CALLER SIDE)
            // ══════════════════════════════════════════════════════════════
            async startCall(detail) {
                this.debugLog('startCall triggered:', detail);
                if (this.callState !== 'idle') {
                    alert('You are already on an active call.');
                    return;
                }

                // Genuinely unlock remoteAudio element and Web Audio context on user click gesture
                this.unlockRemoteAudio();

                this.targetUserId = detail.targetUserId;
                this.remoteUserName = detail.targetUserName || 'User';
                this.callType = detail.callType || 'audio';
                this.roomId = detail.roomId || null;
                this.callSessionId = 'cs_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
                this.callState = 'calling';
                this.isMinimized = false;
                this.durationSeconds = 0;

                try {
                    // Request user media with echo cancellation and noise suppression
                    this.localStream = await this.getLocalUserMedia();
                    this.logAudioTracks(this.localStream, 'Caller LocalStream');

                    if (this.callState !== 'calling') {
                        return;
                    }

                    this.attachLocalVideo();
                    this.startRingTone('outgoing');

                    // Send call request signal to target user with session ID and timestamp
                    await this.sendSignal('incoming-call', {
                        callType: this.callType,
                        roomId: this.roomId,
                        callSessionId: this.callSessionId,
                        sentAt: Date.now()
                    });

                    // Auto-timeout after 40 seconds if no answer
                    this.callTimeout = setTimeout(() => {
                        if (this.callState === 'calling') {
                            this.logCallStatus('missed');
                            this.endCall(true);
                            alert(`${this.remoteUserName} is not answering.`);
                        }
                    }, 40000);

                } catch (err) {
                    console.error('[WebRTC CallManager] Error accessing media devices:', err);
                    alert('Microphone / Camera access was denied. Please allow permissions in your browser to make calls.');
                    this.resetCallState();
                }
            },

            // ══════════════════════════════════════════════════════════════
            // INCOMING SIGNALS (PUSHER)
            // ══════════════════════════════════════════════════════════════
            async handleIncomingSignal(raw) {
                if (!raw) return;

                let data = raw;
                if (typeof data === 'string') {
                    try { data = JSON.parse(data); } catch (e) { }
                }
                if (data && data.data) {
                    if (typeof data.data === 'string') {
                        try { Object.assign(data, JSON.parse(data.data)); } catch (e) { }
                    } else if (typeof data.data === 'object') {
                        Object.assign(data, data.data);
                    }
                }

                // Ignore signals sent by myself
                if (data.senderId && parseInt(data.senderId) === parseInt(this.currentUserId)) {
                    return;
                }

                // If signal targets a specific user and it is not me, ignore
                if (data.targetUserId && parseInt(data.targetUserId) !== parseInt(this.currentUserId)) {
                    return;
                }

                const type = data.type;
                const senderId = data.senderId;
                const payload = data.payload || {};

                // Ignore empty end-of-candidates signals that Laravel converted from "" to null
                if (type === 'webrtc-ice-candidate') {
                    const cand = payload?.candidate;
                    const candStr = typeof cand === 'string' ? cand : cand?.candidate;
                    if (!cand || !candStr) {
                        this.debugLog('⏭ Ignoring empty end-of-candidates ICE signal');
                        return;
                    }
                }

                // Robust deduplication: prevent candidate collisions while dropping true duplicate signals
                let signalId = data.signalId;
                if (!signalId) {
                    if (type === 'webrtc-ice-candidate' && payload && payload.candidate) {
                        const c = payload.candidate;
                        const cStr = typeof c === 'string' ? c : (c.candidate || '');
                        const mid = c.sdpMid || '';
                        const mLine = c.sdpMLineIndex ?? '';
                        signalId = `ice_${senderId}_${cStr}_${mid}_${mLine}`;
                    } else if (type === 'incoming-call') {
                        signalId = `call_${senderId}_${data.roomId || ''}_${data.callType || payload.callType || ''}`;
                    } else if (['call-accepted', 'call-declined', 'call-busy', 'call-ended'].includes(type)) {
                        signalId = `${type}_${senderId}_${Date.now()}`;
                    } else {
                        signalId = `${type}_${senderId}_${typeof payload === 'object' ? JSON.stringify(payload) : payload}`;
                    }
                }
                if (!this.processedSignalIds) {
                    this.processedSignalIds = new Set();
                }
                if (this.processedSignalIds.has(signalId)) {
                    this.debugLog(`⏭ Duplicate signal [${type}] from sender ${senderId} ignored.`);
                    return;
                }
                this.processedSignalIds.add(signalId);
                setTimeout(() => {
                    if (this.processedSignalIds) this.processedSignalIds.delete(signalId);
                }, 8000);

                this.debugLog(`✅ Handling valid signal [${type}] from sender ${senderId}`);

                switch (type) {
                    case 'incoming-call':
                        // Reject stale/delayed incoming-call signals older than 15 seconds
                        const signalTimestamp = Number(payload.sentAt || data.sentAt || 0);
                        if (signalTimestamp > 0 && Math.abs(Date.now() - signalTimestamp) > 15000) {
                            this.debugWarn('⏭ Ignoring stale incoming-call signal (age ms):', Date.now() - signalTimestamp);
                            return;
                        }

                        if (this.callState !== 'idle') {
                            const currentPeerId = this.callerId || this.targetUserId;
                            if (currentPeerId && parseInt(currentPeerId) === parseInt(senderId)) {
                                this.debugLog('Duplicate incoming-call from existing peer', senderId, '- ignoring.');
                                return;
                            }
                            this.debugLog('Busy: incoming call from', senderId, 'while currently in state', this.callState, 'with', currentPeerId);
                            this.sendSignal('call-busy', {}, senderId);
                            return;
                        }
                        this.callerId = senderId;
                        this.callerName = data.senderName || 'Colleague';
                        this.remoteUserName = this.callerName;
                        this.callType = payload.callType || 'audio';
                        this.roomId = data.roomId || payload.roomId || null;
                        this.callSessionId = payload.callSessionId || null;
                        this.callState = 'ringing';

                        // Verify with caller that they are genuinely in 'calling' state right now
                        this.sendSignal('call-ringing-verify', {
                            callSessionId: this.callSessionId
                        }, senderId);

                        // Delay audible ring slightly so any phantom-call auto-cancel resolves silently
                        setTimeout(() => {
                            if (this.callState === 'ringing' && parseInt(this.callerId) === parseInt(senderId)) {
                                this.startRingTone('incoming');
                            }
                        }, 250);
                        break;

                    case 'call-ringing-verify':
                        // If receiver says they are ringing from us, but we are NOT actively calling them, cancel phantom call immediately
                        if (this.callState !== 'calling' || parseInt(this.targetUserId) !== parseInt(senderId)) {
                            this.debugWarn('Phantom call detected via call-ringing-verify — cancelling on peer:', senderId);
                            this.sendSignal('call-ended', { reason: 'caller-not-calling' }, senderId);
                        }
                        break;

                    case 'call-accepted':
                        if (this.callState === 'calling') {
                            if (this.callTimeout) clearTimeout(this.callTimeout);
                            this.stopRingTone();
                            this.callState = 'connected';
                            this.remoteCameraOn = (payload && typeof payload.cameraOn === 'boolean')
                                ? payload.cameraOn
                                : (this.callType === 'video');
                            this.startTimer();
                            this.attachLocalVideo();
                            await this.setupPeerConnection();

                            // Create WebRTC Offer with audio & video ready
                            const offer = await this.peerConnection.createOffer({
                                offerToReceiveAudio: true,
                                offerToReceiveVideo: true
                            });
                            await this.peerConnection.setLocalDescription(offer);
                            await this.waitForIceGathering(350);
                            const localOffer = this.peerConnection.localDescription || offer;
                            this.logSdpAudioSection(localOffer, 'Caller Outgoing Offer');
                            await this.sendSignal('webrtc-offer', {
                                sdp: { type: localOffer.type, sdp: localOffer.sdp },
                                cameraOn: this.isCameraOn
                            });
                        }
                        break;

                    case 'call-declined':
                        if (this.callState === 'calling') {
                            if (this.callTimeout) clearTimeout(this.callTimeout);
                            this.stopRingTone();
                            alert(`${this.remoteUserName} declined the call.`);
                            this.logCallStatus('declined');
                            this.resetCallState();
                        }
                        break;

                    case 'call-busy':
                        if (this.callState === 'calling') {
                            if (this.callTimeout) clearTimeout(this.callTimeout);
                            this.stopRingTone();
                            alert(`${this.remoteUserName} is currently on another call.`);
                            this.resetCallState();
                        }
                        break;

                    case 'webrtc-offer':
                        if (this.callState === 'connected' && this.peerConnection) {
                            this.stopRingTone();
                            try {
                                const desc = this.normalizeSdp(payload.sdp, 'offer');
                                this.logSdpAudioSection(desc, 'Incoming Offer');

                                if (typeof payload.cameraOn === 'boolean') {
                                    this.remoteCameraOn = payload.cameraOn;
                                    if (payload.cameraOn) {
                                        this.remoteHasVideo = true;
                                    }
                                }
                                if (typeof payload.sharing === 'boolean') {
                                    this.remoteIsScreenSharing = payload.sharing;
                                    if (payload.sharing) {
                                        this.remoteHasVideo = true;
                                    }
                                }

                                if (this.peerConnection.signalingState !== 'stable') {
                                    try {
                                        await this.peerConnection.setLocalDescription({ type: 'rollback' });
                                    } catch (rbErr) {
                                        this.debugWarn('Rollback skipped or handled implicitly:', rbErr.message);
                                    }
                                }
                                await this.peerConnection.setRemoteDescription(new RTCSessionDescription(desc));

                                await this.drainIceCandidates();
                                const answer = await this.peerConnection.createAnswer();
                                await this.peerConnection.setLocalDescription(answer);
                                await this.waitForIceGathering(250);
                                const localAnswer = this.peerConnection.localDescription || answer;
                                this.logSdpAudioSection(localAnswer, 'Outgoing Answer');
                                await this.sendSignal('webrtc-answer', {
                                    sdp: { type: localAnswer.type, sdp: localAnswer.sdp }
                                });
                            } catch (err) {
                                console.error('[WebRTC CallManager] Error handling offer:', err);
                            }
                        }
                        break;

                    case 'webrtc-answer':
                        if (this.callState === 'connected' && this.peerConnection) {
                            this.stopRingTone();
                            try {
                                if (this.peerConnection.signalingState === 'have-local-offer') {
                                    const desc = this.normalizeSdp(payload.sdp, 'answer');
                                    this.logSdpAudioSection(desc, 'Incoming Answer');
                                    await this.peerConnection.setRemoteDescription(new RTCSessionDescription(desc));
                                    await this.drainIceCandidates();
                                }
                            } catch (err) {
                                console.error('[WebRTC CallManager] Error handling answer:', err);
                            }
                        }
                        break;

                    case 'webrtc-ice-candidate':
                        if (payload && payload.candidate && payload.candidate.candidate) {
                            const candidate = payload.candidate;
                            if (this.peerConnection && this.peerConnection.remoteDescription && this.peerConnection.remoteDescription.type) {
                                try {
                                    await this.peerConnection.addIceCandidate(new RTCIceCandidate(candidate));
                                    this.debugLog('🧊 Added remote ICE candidate:', candidate.candidate);
                                } catch (e) {
                                    this.debugWarn('Error adding ICE candidate:', e.message);
                                }
                            } else {
                                this.debugLog('🧊 Queued remote ICE candidate (awaiting remoteDescription):', candidate.candidate);
                                this.iceCandidateQueue.push(candidate);
                            }
                        }
                        break;

                    case 'camera-status':
                        this.debugLog('Received camera-status:', payload);
                        this.remoteCameraOn = !!payload.cameraOn;
                        if (this.remoteCameraOn) {
                            this.remoteHasVideo = true;
                            this.attachAndPlayRemoteVideo();
                        } else if (!this.remoteIsScreenSharing && this.callType !== 'video') {
                            this.remoteHasVideo = false;
                        }
                        break;

                    case 'screen-share-status':
                        this.debugLog('Received screen-share-status:', payload);
                        this.remoteIsScreenSharing = !!payload.sharing;
                        this.remoteHasVideo = this.remoteIsScreenSharing || (this.callType === 'video') || this.remoteCameraOn;
                        this.attachAndPlayRemoteVideo();
                        break;

                    case 'recording-status':
                        this.debugLog('Received recording-status:', payload);
                        this.remoteIsRecording = !!payload.recording;
                        break;

                    case 'call-ended':
                        if (this.callTimeout) clearTimeout(this.callTimeout);
                        this.stopRingTone();
                        if (this.isRecording) {
                            await this.stopRecording(false);
                        }
                        this.resetCallState();
                        break;
                }
            },

            // ══════════════════════════════════════════════════════════════
            // INCOMING CALL ACTIONS (RECEIVER SIDE)
            // ══════════════════════════════════════════════════════════════
            async acceptCall() {
                if (this.isAccepting) return;
                this.isAccepting = true;

                // Genuinely unlock remoteAudio element and Web Audio context on user click gesture
                this.unlockRemoteAudio();

                this.stopRingTone();
                this.callState = 'connected';
                this.remoteCameraOn = (this.callType === 'video');
                this.startTimer();

                try {
                    // Get media stream with echo cancellation and noise suppression
                    this.localStream = await this.getLocalUserMedia();
                    this.logAudioTracks(this.localStream, 'Receiver LocalStream');

                    this.attachLocalVideo();
                    await this.setupPeerConnection();

                    // Signal to caller that call is accepted along with local camera state
                    this.targetUserId = this.callerId;
                    await this.sendSignal('call-accepted', {
                        cameraOn: this.isCameraOn
                    });

                } catch (err) {
                    console.error('[WebRTC CallManager] Error accessing media on accept:', err);
                    alert('Microphone / Camera access is required to accept this call.');
                    this.declineCall();
                } finally {
                    this.isAccepting = false;
                }
            },

            declineCall() {
                this.stopRingTone();
                this.sendSignal('call-declined', {}, this.callerId);
                this.logCallStatus('declined');
                this.resetCallState();
            },

            // ══════════════════════════════════════════════════════════════
            // WEBRTC CONNECTION HANDLING
            // ══════════════════════════════════════════════════════════════
            async drainIceCandidates() {
                if (!this.peerConnection || !this.peerConnection.remoteDescription) return;
                while (this.iceCandidateQueue.length > 0) {
                    const cand = this.iceCandidateQueue.shift();
                    if (!cand || !cand.candidate) continue;
                    try {
                        await this.peerConnection.addIceCandidate(new RTCIceCandidate(cand));
                        this.debugLog('🧊 Drained queued remote ICE candidate:', cand.candidate);
                    } catch (e) {
                        this.debugWarn('Error adding queued ICE candidate:', e.message);
                    }
                }
            },

            async setupPeerConnection() {
                this.peerConnection = new RTCPeerConnection(this.rtcConfig);

                // Add local tracks to peer connection
                if (this.localStream) {
                    this.localStream.getTracks().forEach(track => {
                        track.enabled = track.kind === 'audio' ? !this.isMuted : this.isCameraOn;
                        this.peerConnection.addTrack(track, this.localStream);
                        this.debugLog(`➕ Added local ${track.kind} track to PeerConnection (id=${track.id}, enabled=${track.enabled})`);
                    });
                }

                // Handle ICE Candidates (filter out empty end-of-candidates strings)
                this.peerConnection.onicecandidate = (event) => {
                    if (event.candidate && event.candidate.candidate) {
                        const c = event.candidate.toJSON ? event.candidate.toJSON() : {
                            candidate: event.candidate.candidate,
                            sdpMid: event.candidate.sdpMid,
                            sdpMLineIndex: event.candidate.sdpMLineIndex,
                            usernameFragment: event.candidate.usernameFragment
                        };
                        this.debugLog('🧊 Local ICE candidate gathered:', c.candidate);
                        this.sendSignal('webrtc-ice-candidate', { candidate: c });
                    }
                };

                // Handle Remote Stream Arrival
                this.peerConnection.ontrack = (event) => {
                    const track = event.track;
                    this.debugLog(`🎙 Remote track arrived: kind=${track.kind}, id=${track.id}, enabled=${track.enabled}, muted=${track.muted}, readyState=${track.readyState}`);

                    track.onunmute = () => {
                        this.debugLog(`🔊 Remote ${track.kind} track unmuted (RTP packets flowing): id=${track.id}`);
                        this.mediaConnected = true;
                        this.stopRingTone();
                        if (track.kind === 'audio') {
                            this.attachAndPlayRemoteAudio();
                        } else if (track.kind === 'video') {
                            this.remoteHasVideo = true;
                            this.attachAndPlayRemoteVideo();
                        }
                    };

                    track.onmute = () => {
                        this.debugLog(`🔇 Remote ${track.kind} track muted: id=${track.id}`);
                    };

                    track.onended = () => {
                        this.debugLog(`⏹ Remote ${track.kind} track ended: id=${track.id}`);
                    };

                    if (track.kind === 'audio') {
                        // Use a dedicated audio-only MediaStream for <audio id="remoteAudio">
                        this.remoteAudioStream = new MediaStream([track]);
                        this.attachAndPlayRemoteAudio();
                        if (this.isRecording) {
                            this.refreshRecordingAudioSources();
                        }
                    }

                    if (track.kind === 'video') {
                        // Use a dedicated video MediaStream for <video id="remoteVideo">
                        this.remoteStream = new MediaStream([track]);
                        if (this.callType === 'video' || !track.muted) {
                            this.remoteHasVideo = true;
                        }
                        this.attachAndPlayRemoteVideo();
                    }
                };

                this.peerConnection.onsignalingstatechange = () => {
                    if (!this.peerConnection) return;
                    this.debugLog('📡 Signaling state changed:', this.peerConnection.signalingState);
                };

                this.peerConnection.oniceconnectionstatechange = () => {
                    const iceState = this.peerConnection ? this.peerConnection.iceConnectionState : 'closed';
                    this.debugLog('🧊 ICE connection state:', iceState);
                    if (iceState === 'connected' || iceState === 'completed') {
                        this.mediaConnected = true;
                        this.stopRingTone();
                        this.attachAndPlayRemoteAudio();
                        this.startRtpStatsMonitor();
                    } else if (iceState === 'failed') {
                        this.debugWarn('ICE connection failed, restarting ICE if supported...');
                        if (this.peerConnection && this.peerConnection.restartIce) {
                            this.peerConnection.restartIce();
                        }
                    }
                };

                this.peerConnection.onconnectionstatechange = () => {
                    const state = this.peerConnection ? this.peerConnection.connectionState : 'closed';
                    this.debugLog('🔗 PeerConnection state changed:', state);
                    if (state === 'connected') {
                        this.mediaConnected = true;
                        this.attachAndPlayRemoteAudio();
                        this.startRtpStatsMonitor();
                    } else if (state === 'failed') {
                        this.debugWarn('PeerConnection failed.');
                    }
                };
            },

            async renegotiate(extraPayload = {}) {
                if (!this.peerConnection) return;
                try {
                    this.debugLog('🔄 Starting SDP renegotiation...');
                    const offer = await this.peerConnection.createOffer({
                        offerToReceiveAudio: true,
                        offerToReceiveVideo: true
                    });
                    await this.peerConnection.setLocalDescription(offer);
                    await this.waitForIceGathering(250);
                    const localOffer = this.peerConnection.localDescription || offer;
                    this.logSdpAudioSection(localOffer, 'Renegotiation Offer');
                    await this.sendSignal('webrtc-offer', {
                        sdp: { type: localOffer.type, sdp: localOffer.sdp },
                        renegotiation: true,
                        ...extraPayload
                    });
                } catch (err) {
                    console.error('[WebRTC CallManager] Renegotiation error:', err);
                }
            },

            attachLocalVideo() {
                const bindLocal = () => {
                    const activeLocalStream = this.isScreenSharing ? this.screenStream : this.localStream;
                    const localVideo = document.getElementById('localVideo');
                    if (localVideo && activeLocalStream) {
                        if (localVideo.srcObject !== activeLocalStream) {
                            localVideo.srcObject = activeLocalStream;
                        }
                        localVideo.muted = true;
                        const p = localVideo.play();
                        if (p !== undefined) p.catch(() => { });
                    }
                    const outgoingLocalVideo = document.getElementById('outgoingLocalVideo');
                    if (outgoingLocalVideo && this.localStream) {
                        if (outgoingLocalVideo.srcObject !== this.localStream) {
                            outgoingLocalVideo.srcObject = this.localStream;
                        }
                        outgoingLocalVideo.muted = true;
                        const p2 = outgoingLocalVideo.play();
                        if (p2 !== undefined) p2.catch(() => { });
                    }
                };
                bindLocal();
                this.$nextTick(bindLocal);
                setTimeout(bindLocal, 120);
            },

            // ══════════════════════════════════════════════════════════════
            // CONTROLS (MUTE, CAMERA, SCREEN SHARE, HANGUP)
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
                        this.attachLocalVideo();
                    }
                    await this.sendSignal('camera-status', { cameraOn: this.isCameraOn });
                    return;
                }

                // No active camera track yet (audio call upgraded mid-call, or started without camera)
                try {
                    let camStream;
                    try {
                        camStream = await navigator.mediaDevices.getUserMedia({
                            video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' },
                            audio: false
                        });
                    } catch (e) {
                        camStream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                    }

                    const camTrack = camStream.getVideoTracks()[0];
                    if (!camTrack) {
                        alert('No camera was found on this device.');
                        return;
                    }

                    this.localStream.addTrack(camTrack);
                    this.callType = 'video';
                    this.isCameraOn = true;
                    this.hasLocalCamera = true;

                    if (!this.isScreenSharing && this.peerConnection) {
                        const existingVideoSender = this.peerConnection.getSenders().find(s => s.track && s.track.kind === 'video');
                        if (existingVideoSender) {
                            await existingVideoSender.replaceTrack(camTrack);
                        } else {
                            this.peerConnection.addTrack(camTrack, this.localStream);
                            await this.renegotiate({ cameraOn: true });
                        }
                    }

                    this.attachLocalVideo();
                    await this.sendSignal('camera-status', { cameraOn: true });
                } catch (err) {
                    console.error('[WebRTC CallManager] Unable to enable camera:', err);
                    alert('Unable to access camera. Please check browser permissions or make sure another app is not using it.');
                }
            },

            async toggleScreenShare() {
                if (!this.isScreenSharing) {
                    try {
                        if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
                            alert('Screen sharing is not supported by your browser or on this device.');
                            return;
                        }

                        this.screenStream = await navigator.mediaDevices.getDisplayMedia({
                            video: {
                                cursor: "always"
                            },
                            audio: false
                        });

                        const screenTrack = this.screenStream.getVideoTracks()[0];
                        if (!screenTrack) {
                            throw new Error('No screen video track found');
                        }

                        this.isScreenSharing = true;

                        // Handle browser native stop sharing button
                        screenTrack.onended = () => {
                            this.debugLog('Screen share ended via browser controls');
                            this.stopScreenShare();
                        };

                        // Update local PIP preview immediately
                        this.attachLocalVideo();

                        // Notify peer first so their video viewport switches to screen share mode
                        await this.sendSignal('screen-share-status', { sharing: true });

                        if (this.peerConnection) {
                            const videoSender = this.peerConnection.getSenders().find(s => s.track && s.track.kind === 'video');
                            if (videoSender) {
                                this.debugLog('Replacing existing camera track with screen track (seamless swap)');
                                await videoSender.replaceTrack(screenTrack);
                            } else {
                                this.debugLog('Adding new screen track to peer connection');
                                this.screenSender = this.peerConnection.addTrack(screenTrack, this.screenStream);
                                await this.renegotiate({ sharing: true });
                            }
                        }

                    } catch (err) {
                        console.error('[WebRTC CallManager] Screen share error / cancelled:', err);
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
                    this.screenStream.getTracks().forEach(t => {
                        try { t.stop(); } catch (e) { }
                    });
                    this.screenStream = null;
                }

                if (this.peerConnection) {
                    if (this.screenSender) {
                        try {
                            this.peerConnection.removeTrack(this.screenSender);
                        } catch (e) {
                            this.debugWarn('Error removing screen track:', e);
                        }
                        this.screenSender = null;
                        await this.renegotiate({ sharing: false, cameraOn: this.isCameraOn });
                    } else if (this.localStream) {
                        const videoTrack = this.localStream.getVideoTracks().find(t => t.readyState === 'live');
                        const videoSender = this.peerConnection.getSenders().find(s => s.track && s.track.kind === 'video');
                        if (videoSender && videoTrack) {
                            videoTrack.enabled = this.isCameraOn;
                            await videoSender.replaceTrack(videoTrack);
                        }
                    }
                }

                // Re-attach local camera stream if available
                if (this.localStream && this.localStream.getVideoTracks().length > 0) {
                    this.attachLocalVideo();
                } else {
                    this.$nextTick(() => {
                        const localVideo = document.getElementById('localVideo');
                        if (localVideo) localVideo.srcObject = null;
                    });
                }

                if (wasSharing) {
                    await this.sendSignal('screen-share-status', { sharing: false });
                }
            },

            // ══════════════════════════════════════════════════════════════
            // CALL RECORDING (VIDEO + SCREEN + BOTH-SIDES AUDIO → .WEBM)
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
                        this.recordingAudioCtx.resume().catch(() => { });
                    }

                    // 1. Connect local microphone stream (once)
                    if (!this.recordingLocalAudioSource && this.localStream && this.localStream.getAudioTracks().length > 0) {
                        const localAudioOnly = new MediaStream(this.localStream.getAudioTracks());
                        this.recordingLocalAudioSource = this.recordingAudioCtx.createMediaStreamSource(localAudioOnly);
                        this.recordingLocalAudioSource.connect(this.recordingAudioDest);
                        this.debugLog('🎙 Connected local mic to recording mixer');
                    }

                    // 2. Connect remote peer audio stream (or re-connect if track changed)
                    if (this.remoteAudioStream && this.remoteAudioStream.getAudioTracks().length > 0) {
                        const remoteTrack = this.remoteAudioStream.getAudioTracks()[0];
                        if (remoteTrack && remoteTrack.id !== this.recordingRemoteTrackId) {
                            if (this.recordingRemoteAudioSource) {
                                try { this.recordingRemoteAudioSource.disconnect(); } catch (e) { }
                            }
                            this.recordingRemoteAudioSource = this.recordingAudioCtx.createMediaStreamSource(this.remoteAudioStream);
                            this.recordingRemoteAudioSource.connect(this.recordingAudioDest);
                            this.recordingRemoteTrackId = remoteTrack.id;
                            this.debugLog('🎙 Connected remote audio to recording mixer (track=' + remoteTrack.id + ')');
                        }
                    }
                } catch (e) {
                    this.debugWarn('refreshRecordingAudioSources error:', e);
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

            drawRecordingFrame(ctx, w, h) {
                // Base dark canvas background
                ctx.fillStyle = '#020617';
                ctx.fillRect(0, 0, w, h);

                const remoteVideo = document.getElementById('remoteVideo');
                const localVideo = document.getElementById('localVideo');

                const hasLiveRemoteVideo = !!(
                    remoteVideo &&
                    remoteVideo.readyState >= 2 &&
                    remoteVideo.videoWidth > 0 &&
                    (this.remoteIsScreenSharing || (this.remoteHasVideo && this.remoteCameraOn))
                );
                const hasLiveLocalVideo = !!(
                    localVideo &&
                    localVideo.readyState >= 2 &&
                    localVideo.videoWidth > 0 &&
                    (this.isScreenSharing || this.isCameraOn)
                );

                if (hasLiveRemoteVideo) {
                    // Draw remote screen share or webcam full-size (contain so nothing is cropped)
                    this.drawVideoContain(ctx, remoteVideo, 0, 0, w, h, false);

                    // Draw local PIP in bottom-right corner if local camera or screen share is active
                    if (hasLiveLocalVideo) {
                        const pipW = 256;
                        const pipH = 152;
                        const pipX = w - pipW - 24;
                        const pipY = h - pipH - 24;

                        ctx.save();
                        ctx.fillStyle = '#0f172a';
                        ctx.fillRect(pipX, pipY, pipW, pipH);
                        this.drawVideoContain(ctx, localVideo, pipX, pipY, pipW, pipH, !this.isScreenSharing);
                        ctx.strokeStyle = '#475569';
                        ctx.lineWidth = 3;
                        ctx.strokeRect(pipX, pipY, pipW, pipH);

                        // PIP label
                        const pipLabel = this.isScreenSharing ? 'Your Screen' : 'You';
                        ctx.fillStyle = 'rgba(0, 0, 0, 0.72)';
                        ctx.fillRect(pipX + 8, pipY + pipH - 26, pipLabel.length * 7.5 + 14, 20);
                        ctx.fillStyle = '#ffffff';
                        ctx.font = 'bold 12px sans-serif';
                        ctx.textAlign = 'left';
                        ctx.textBaseline = 'middle';
                        ctx.fillText(pipLabel, pipX + 15, pipY + pipH - 16);
                        ctx.restore();
                    }
                } else if (this.isScreenSharing && hasLiveLocalVideo) {
                    // Local user is sharing their screen — record their shared screen full-size 720p
                    this.drawVideoContain(ctx, localVideo, 0, 0, w, h, false);
                } else {
                    // Audio-only call (or remote camera off) — render clean dark call card on canvas
                    const cx = w / 2;
                    const cy = h / 2 - 28;
                    const radius = 64;

                    const grad = ctx.createLinearGradient(cx - radius, cy - radius, cx + radius, cy + radius);
                    grad.addColorStop(0, '#6366f1');
                    grad.addColorStop(1, '#8b5cf6');
                    ctx.beginPath();
                    ctx.arc(cx, cy, radius, 0, Math.PI * 2);
                    ctx.fillStyle = grad;
                    ctx.fill();

                    const initial = (this.remoteUserName || 'U').charAt(0).toUpperCase();
                    ctx.fillStyle = '#ffffff';
                    ctx.font = 'bold 48px sans-serif';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    ctx.fillText(initial, cx, cy + 2);

                    ctx.fillStyle = '#f8fafc';
                    ctx.font = 'bold 28px sans-serif';
                    ctx.fillText(this.remoteUserName || 'Call', cx, cy + radius + 36);

                    ctx.fillStyle = '#34d399';
                    ctx.font = '600 16px sans-serif';
                    const statusLabel = this.callType === 'video' ? 'Video Call (Camera Off)' : 'Voice Call';
                    ctx.fillText(`${statusLabel}  •  ${this.formattedDuration}`, cx, cy + radius + 68);

                    // If local camera is on while remote camera is off, draw local PIP in bottom-right
                    if (hasLiveLocalVideo) {
                        const pipW = 256;
                        const pipH = 152;
                        const pipX = w - pipW - 24;
                        const pipY = h - pipH - 24;

                        ctx.save();
                        ctx.fillStyle = '#0f172a';
                        ctx.fillRect(pipX, pipY, pipW, pipH);
                        this.drawVideoContain(ctx, localVideo, pipX, pipY, pipW, pipH, true);
                        ctx.strokeStyle = '#475569';
                        ctx.lineWidth = 3;
                        ctx.strokeRect(pipX, pipY, pipW, pipH);
                        ctx.restore();
                    }
                }

                // Subtle top-left badge with live recording duration & participant name
                ctx.save();
                const badgeText = `REC ${this.formattedRecordingDuration}  |  ${this.remoteUserName || 'Call'}`;
                ctx.font = 'bold 13px monospace';
                const textW = ctx.measureText(badgeText).width;
                ctx.fillStyle = 'rgba(15, 23, 42, 0.78)';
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
                    // 1. Setup Web Audio mixer for local mic + remote peer audio
                    const AudioCtx = window.AudioContext || window.webkitAudioContext;
                    this.recordingAudioCtx = new AudioCtx();
                    if (this.recordingAudioCtx.state === 'suspended') {
                        await this.recordingAudioCtx.resume();
                    }
                    this.recordingAudioDest = this.recordingAudioCtx.createMediaStreamDestination();
                    this.recordingLocalAudioSource = null;
                    this.recordingRemoteAudioSource = null;
                    this.recordingRemoteTrackId = null;

                    // Keep continuous silent carrier so audio timestamps stay synced even during silence/mute
                    const keepAliveOsc = this.recordingAudioCtx.createOscillator();
                    const keepAliveGain = this.recordingAudioCtx.createGain();
                    keepAliveGain.gain.value = 0.00001;
                    keepAliveOsc.connect(keepAliveGain);
                    keepAliveGain.connect(this.recordingAudioDest);
                    keepAliveOsc.start();

                    this.refreshRecordingAudioSources();

                    // 2. Setup 1280x720 offscreen canvas compositor (always video+audio so mid-call screen share works seamlessly)
                    const canvas = document.createElement('canvas');
                    canvas.width = 1280;
                    canvas.height = 720;
                    this.recordingCanvas = canvas;
                    const ctx = canvas.getContext('2d');

                    this.isRecording = true;
                    this.recordingSeconds = 0;
                    this.recordedChunks = [];

                    // Draw first frame immediately and keep drawing at 25 FPS via setInterval (works even in background tabs)
                    this.drawRecordingFrame(ctx, canvas.width, canvas.height);
                    this.recordingDrawInterval = setInterval(() => {
                        if (!this.isRecording) return;
                        this.drawRecordingFrame(ctx, canvas.width, canvas.height);
                    }, 40);

                    const canvasStream = canvas.captureStream(25);
                    const mixedTracks = [
                        ...canvasStream.getVideoTracks(),
                        ...this.recordingAudioDest.stream.getAudioTracks()
                    ];
                    this.recordingStream = new MediaStream(mixedTracks);

                    // 3. Pick best supported WebM video+audio codec
                    const mimeCandidates = [
                        'video/webm;codecs=vp9,opus',
                        'video/webm;codecs=vp8,opus',
                        'video/webm'
                    ];
                    let selectedMime = '';
                    for (const mime of mimeCandidates) {
                        if (MediaRecorder.isTypeSupported(mime)) {
                            selectedMime = mime;
                            break;
                        }
                    }
                    this.recordingMimeType = selectedMime || 'video/webm';

                    const recorderOptions = selectedMime
                        ? { mimeType: selectedMime, videoBitsPerSecond: 2500000, audioBitsPerSecond: 128000 }
                        : { videoBitsPerSecond: 2500000, audioBitsPerSecond: 128000 };

                    this.mediaRecorder = new MediaRecorder(this.recordingStream, recorderOptions);
                    this.mediaRecorder.ondataavailable = (event) => {
                        if (event.data && event.data.size > 0) {
                            this.recordedChunks.push(event.data);
                        }
                    };

                    this.mediaRecorder.start(1000);

                    this.recordingTimerInterval = setInterval(() => {
                        this.recordingSeconds++;
                    }, 1000);

                    // Notify peer so they see a live recording indicator
                    this.sendSignal('recording-status', { recording: true });
                    this.debugLog('🔴 Call recording started (' + this.recordingMimeType + ')');
                } catch (err) {
                    console.error('[WebRTC CallManager] Failed to start recording:', err);
                    alert('Could not start call recording: ' + err.message);
                    this.cleanupRecordingResources();
                }
            },

            stopRecording(notifyPeer = true) {
                if (!this.isRecording && !this.mediaRecorder) {
                    return Promise.resolve();
                }

                const remoteLabel = (this.remoteUserName || 'call').replace(/[^a-zA-Z0-9_-]+/g, '_');
                const mimeType = this.recordingMimeType || 'video/webm';

                this.isRecording = false;
                if (this.recordingTimerInterval) {
                    clearInterval(this.recordingTimerInterval);
                    this.recordingTimerInterval = null;
                }

                if (notifyPeer && (this.targetUserId || this.callerId)) {
                    this.sendSignal('recording-status', { recording: false });
                }

                return new Promise((resolve) => {
                    const recorder = this.mediaRecorder;
                    if (!recorder || recorder.state === 'inactive') {
                        this.downloadRecordedBlob(remoteLabel, mimeType);
                        this.cleanupRecordingResources();
                        resolve();
                        return;
                    }

                    recorder.onstop = () => {
                        this.downloadRecordedBlob(remoteLabel, mimeType);
                        this.cleanupRecordingResources();
                        resolve();
                    };

                    try {
                        recorder.stop();
                    } catch (e) {
                        this.downloadRecordedBlob(remoteLabel, mimeType);
                        this.cleanupRecordingResources();
                        resolve();
                    }
                });
            },

            downloadRecordedBlob(remoteLabel, mimeType) {
                if (!this.recordedChunks || this.recordedChunks.length === 0) return;

                try {
                    const blob = new Blob(this.recordedChunks, { type: mimeType });
                    const url = URL.createObjectURL(blob);
                    const now = new Date();
                    const pad = (n) => String(n).padStart(2, '0');
                    const stamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}_${pad(now.getHours())}-${pad(now.getMinutes())}-${pad(now.getSeconds())}`;
                    const filename = `call-recording_${remoteLabel}_${stamp}.webm`;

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

                    this.debugLog('💾 Call recording downloaded:', filename, '(' + Math.round(blob.size / 1024) + ' KB)');
                } catch (e) {
                    console.error('[WebRTC CallManager] Failed to download recording:', e);
                }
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
                    this.recordingStream.getTracks().forEach(t => {
                        try { t.stop(); } catch (e) { }
                    });
                    this.recordingStream = null;
                }
                if (this.recordingAudioCtx) {
                    try {
                        if (this.recordingAudioCtx.state !== 'closed') {
                            this.recordingAudioCtx.close();
                        }
                    } catch (e) { }
                    this.recordingAudioCtx = null;
                }
                this.recordingAudioDest = null;
                this.recordingLocalAudioSource = null;
                this.recordingRemoteAudioSource = null;
                this.recordingRemoteTrackId = null;
                this.recordingCanvas = null;
                this.mediaRecorder = null;
                this.recordedChunks = [];
            },

            async endCall(notifyOtherPeer = true) {
                if (this.callTimeout) clearTimeout(this.callTimeout);
                this.stopRingTone();

                if (this.isRecording) {
                    await this.stopRecording(false);
                }

                if (notifyOtherPeer && (this.targetUserId || this.callerId)) {
                    this.sendSignal('call-ended', {});
                }

                if (notifyOtherPeer && this.callState === 'connected') {
                    this.logCallStatus('completed');
                }

                this.resetCallState();
            },

            resetCallState(broadcastToTabs = true) {
                if (this.callTimeout) clearTimeout(this.callTimeout);
                this.stopTimer();
                this.stopRingTone(broadcastToTabs);
                this.stopRtpStatsMonitor();
                this.cleanupRecordingResources();
                this.isAccepting = false;
                this.callSessionId = null;
                this.remoteIsRecording = false;

                // Disconnect Web Audio fallback source if connected
                if (this.remoteAudioSourceNode) {
                    try { this.remoteAudioSourceNode.disconnect(); } catch (e) { }
                    this.remoteAudioSourceNode = null;
                }

                // Stop local media tracks
                if (this.localStream) {
                    this.localStream.getTracks().forEach(t => {
                        try { t.stop(); } catch (e) { }
                    });
                    this.localStream = null;
                }

                if (this.screenStream) {
                    this.screenStream.getTracks().forEach(t => {
                        try { t.stop(); } catch (e) { }
                    });
                    this.screenStream = null;
                }

                // Close peer connection
                if (this.peerConnection) {
                    try {
                        this.peerConnection.close();
                    } catch (e) { }
                    this.peerConnection = null;
                }

                // Clear video & audio elements
                const localVideo = document.getElementById('localVideo');
                if (localVideo) localVideo.srcObject = null;
                const outgoingLocalVideo = document.getElementById('outgoingLocalVideo');
                if (outgoingLocalVideo) outgoingLocalVideo.srcObject = null;
                const remoteVideo = document.getElementById('remoteVideo');
                if (remoteVideo) remoteVideo.srcObject = null;
                const remoteAudio = document.getElementById('remoteAudio');
                if (remoteAudio) {
                    remoteAudio.srcObject = null;
                    remoteAudio.pause();
                }

                if (document.fullscreenElement) {
                    try { document.exitFullscreen().catch(() => { }); } catch (e) { }
                }

                this.callState = 'idle';
                this.targetUserId = null;
                this.callerId = null;
                this.remoteStream = null;
                this.remoteAudioStream = null;
                this.screenSender = null;
                this.remoteHasVideo = false;
                this.remoteCameraOn = true;
                this.remoteIsScreenSharing = false;
                this.mediaConnected = false;
                this.audioPlaybackBlocked = false;
                this.iceCandidateQueue = [];
                this.isMinimized = false;
                this.isFullScreen = false;
                this.isMuted = false;
                this.isCameraOn = true;
                this.hasLocalCamera = false;
                this.isScreenSharing = false;
                this.durationSeconds = 0;
            },

            toggleFullScreen() {
                const container = document.getElementById('crmConnectedCallContainer');
                if (!this.isFullScreen) {
                    this.isMinimized = false;
                    this.isFullScreen = true;
                    if (container && container.requestFullscreen) {
                        container.requestFullscreen().catch(() => { });
                    }
                } else {
                    this.isFullScreen = false;
                    if (document.fullscreenElement && document.exitFullscreen) {
                        document.exitFullscreen().catch(() => { });
                    }
                }
            },

            toggleMinimize() {
                if (this.isFullScreen) {
                    this.isFullScreen = false;
                    if (document.fullscreenElement && document.exitFullscreen) {
                        document.exitFullscreen().catch(() => { });
                    }
                }
                this.isMinimized = !this.isMinimized;
            },

            // ══════════════════════════════════════════════════════════════
            // SIGNALING RELAY POST
            // ══════════════════════════════════════════════════════════════
            async sendSignal(type, payload = {}, specificTargetId = null) {
                const targetId = specificTargetId || this.targetUserId || this.callerId;
                if (!targetId) {
                    this.debugWarn('No targetId found for signal:', type);
                    return;
                }

                const roomId = this.roomId;
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';

                this.debugLog(`📤 Sending signal [${type}] to target: ${targetId}`);
                try {
                    const res = await axios.post('{{ route('call.signal') }}', {
                        target_user_id: targetId,
                        room_id: roomId,
                        type: type,
                        payload: payload
                    }, {
                        headers: {
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                    this.debugLog(`✅ Signal [${type}] sent successfully`);
                    return res.data;
                } catch (err) {
                    console.error('[WebRTC CallManager] Signaling send error:', err);
                    if (type === 'incoming-call') {
                        alert('Could not send call signal: ' + (err.response?.data?.message || err.message));
                        this.resetCallState();
                    }
                }
            },

            async logCallStatus(status) {
                if (!this.roomId) return;
                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                    await axios.post('{{ route('call.log') }}', {
                        room_id: this.roomId,
                        call_type: this.callType,
                        duration_seconds: this.durationSeconds,
                        status: status,
                    }, {
                        headers: {
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                } catch (err) {
                    console.error('[WebRTC CallManager] Call logging error:', err);
                }
            },

            // ══════════════════════════════════════════════════════════════
            // CALL TIMER
            // ══════════════════════════════════════════════════════════════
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

            // ══════════════════════════════════════════════════════════════
            // WEB AUDIO SYNTHESIZED RINGTONES (No external mp3 required)
            // ══════════════════════════════════════════════════════════════
            startRingTone(mode = 'incoming') {
                this.stopRingTone(false);
                if (this.callState !== 'calling' && this.callState !== 'ringing') {
                    return;
                }
                try {
                    const AudioCtx = window.AudioContext || window.webkitAudioContext;
                    const ctx = new AudioCtx();
                    this.audioContext = ctx;

                    window.__crmRingtoneContexts = window.__crmRingtoneContexts || [];
                    window.__crmRingtoneContexts.push(ctx);

                    const playTone = () => {
                        // Self-terminate immediately if call is already connected or idle
                        if (!this.audioContext || (this.callState !== 'calling' && this.callState !== 'ringing') || this.mediaConnected) {
                            this.stopRingTone(false);
                            return;
                        }
                        const osc1 = this.audioContext.createOscillator();
                        const osc2 = this.audioContext.createOscillator();
                        const gain = this.audioContext.createGain();

                        osc1.connect(gain);
                        osc2.connect(gain);
                        gain.connect(this.audioContext.destination);

                        if (mode === 'incoming') {
                            // UK / European double ring: 440Hz + 480Hz
                            osc1.frequency.setValueAtTime(440, this.audioContext.currentTime);
                            osc2.frequency.setValueAtTime(480, this.audioContext.currentTime);
                            gain.gain.setValueAtTime(0.12, this.audioContext.currentTime);
                            gain.gain.exponentialRampToValueAtTime(0.001, this.audioContext.currentTime + 1.2);
                            osc1.start();
                            osc2.start();
                            osc1.stop(this.audioContext.currentTime + 1.2);
                            osc2.stop(this.audioContext.currentTime + 1.2);
                        } else {
                            // Outgoing soft ringing tone: 440Hz + 480Hz
                            osc1.frequency.setValueAtTime(440, this.audioContext.currentTime);
                            osc2.frequency.setValueAtTime(480, this.audioContext.currentTime);
                            gain.gain.setValueAtTime(0.07, this.audioContext.currentTime);
                            gain.gain.exponentialRampToValueAtTime(0.001, this.audioContext.currentTime + 1.5);
                            osc1.start();
                            osc2.start();
                            osc1.stop(this.audioContext.currentTime + 1.5);
                            osc2.stop(this.audioContext.currentTime + 1.5);
                        }
                    };

                    playTone();
                    const intervalId = setInterval(playTone, mode === 'incoming' ? 2500 : 3500);
                    this.ringtoneInterval = intervalId;

                    window.__crmRingtoneIntervals = window.__crmRingtoneIntervals || [];
                    window.__crmRingtoneIntervals.push(intervalId);

                } catch (e) {
                    console.warn('[WebAudio] Synthesizer not allowed before user gesture:', e);
                }
            },

            stopRingTone(broadcastToTabs = true) {
                if (this.ringtoneInterval) {
                    clearInterval(this.ringtoneInterval);
                    this.ringtoneInterval = null;
                }
                if (Array.isArray(window.__crmRingtoneIntervals)) {
                    window.__crmRingtoneIntervals.forEach(id => {
                        try { clearInterval(id); } catch (e) { }
                    });
                    window.__crmRingtoneIntervals = [];
                }
                if (this.audioContext) {
                    try {
                        this.audioContext.close();
                    } catch (e) { }
                    this.audioContext = null;
                }
                if (Array.isArray(window.__crmRingtoneContexts)) {
                    window.__crmRingtoneContexts.forEach(ctx => {
                        try { if (ctx && ctx.state !== 'closed') ctx.close(); } catch (e) { }
                    });
                    window.__crmRingtoneContexts = [];
                }
                if (broadcastToTabs) {
                    try {
                        localStorage.setItem('crm_call_stop_ringing', Date.now().toString());
                    } catch (e) { }
                }
            }
        };
    }

    // Register globally and with Alpine
    window.callManagerComponent = callManagerComponent;
    if (window.Alpine) {
        window.Alpine.data('callManagerComponent', callManagerComponent);
    }
    document.addEventListener('alpine:init', () => {
        Alpine.data('callManagerComponent', callManagerComponent);
    });
</script>

<!-- ══════════════════════════════════════════════════════════════ -->
<!-- DEDICATED STYLES FOR THE CALL SYSTEM (BULLET-PROOF CSS)        -->
<!-- ══════════════════════════════════════════════════════════════ -->
<style>
    [x-cloak] {
        display: none !important;
    }

    .crm-call-root {
        position: relative;
        z-index: 2147483640;
    }

    /* 1. Incoming Call Dialog */
    .crm-incoming-dialog {
        position: fixed !important;
        top: 24px !important;
        right: 24px !important;
        z-index: 2147483647 !important;
        width: 390px !important;
        max-width: calc(100vw - 32px) !important;
        background: #0f172a !important;
        border: 1px solid rgba(100, 116, 139, 0.4) !important;
        border-radius: 24px !important;
        padding: 22px !important;
        box-shadow: 0 25px 60px -15px rgba(0, 0, 0, 0.8), 0 0 0 1px rgba(255, 255, 255, 0.05) !important;
        color: #ffffff !important;
        font-family: inherit !important;
        box-sizing: border-box !important;
        animation: crmSlideIn 0.3s cubic-bezier(0.16, 1, 0.3, 1);
    }

    .crm-incoming-header {
        display: flex !important;
        align-items: center !important;
        gap: 16px !important;
        margin-bottom: 20px !important;
    }

    .crm-avatar-ring {
        position: relative !important;
        width: 58px !important;
        height: 58px !important;
        flex-shrink: 0 !important;
    }

    .crm-avatar {
        width: 58px !important;
        height: 58px !important;
        border-radius: 18px !important;
        background: linear-gradient(135deg, #6366f1, #8b5cf6) !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        font-size: 22px !important;
        font-weight: 700 !important;
        color: #ffffff !important;
        box-shadow: 0 10px 20px -5px rgba(99, 102, 241, 0.5) !important;
    }

    .crm-pulse-circle {
        position: absolute !important;
        inset: -4px !important;
        border-radius: 22px !important;
        border: 2px solid rgba(99, 102, 241, 0.6) !important;
        animation: crmPing 1.6s cubic-bezier(0, 0, 0.2, 1) infinite !important;
        pointer-events: none !important;
    }

    .crm-incoming-info {
        min-width: 0 !important;
        flex: 1 !important;
    }

    .crm-badge {
        display: inline-block !important;
        font-size: 11px !important;
        font-weight: 700 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.5px !important;
        padding: 3px 10px !important;
        border-radius: 9999px !important;
        margin-bottom: 6px !important;
    }

    .crm-badge-audio {
        background: rgba(16, 185, 129, 0.15) !important;
        color: #34d399 !important;
        border: 1px solid rgba(16, 185, 129, 0.3) !important;
    }

    .crm-badge-video {
        background: rgba(99, 102, 241, 0.15) !important;
        color: #a5b4fc !important;
        border: 1px solid rgba(99, 102, 241, 0.3) !important;
    }

    .crm-caller-name {
        font-size: 17px !important;
        font-weight: 700 !important;
        color: #ffffff !important;
        margin: 0 !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
    }

    .crm-caller-status {
        font-size: 12px !important;
        color: #94a3b8 !important;
        margin: 3px 0 0 0 !important;
    }

    .crm-incoming-actions {
        display: flex !important;
        align-items: center !important;
        gap: 12px !important;
    }

    /* Buttons */
    .crm-btn {
        border: none !important;
        border-radius: 14px !important;
        padding: 12px 18px !important;
        font-size: 13px !important;
        font-weight: 700 !important;
        cursor: pointer !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 8px !important;
        transition: transform 0.15s ease, background-color 0.15s ease !important;
        box-sizing: border-box !important;
    }

    .crm-btn:active {
        transform: scale(0.97) !important;
    }

    .crm-btn-decline {
        flex: 1 !important;
        background: rgba(239, 68, 68, 0.15) !important;
        color: #fca5a5 !important;
        border: 1px solid rgba(239, 68, 68, 0.4) !important;
    }

    .crm-btn-decline:hover {
        background: rgba(239, 68, 68, 0.25) !important;
    }

    .crm-btn-accept {
        flex: 1 !important;
        background: #10b981 !important;
        color: #ffffff !important;
        box-shadow: 0 10px 20px -5px rgba(16, 185, 129, 0.5) !important;
        animation: crmPulseGlow 1.5s infinite !important;
    }

    .crm-btn-accept:hover {
        background: #059669 !important;
    }

    .crm-btn-hangup {
        background: #ef4444 !important;
        color: #ffffff !important;
        box-shadow: 0 10px 20px -5px rgba(239, 68, 68, 0.5) !important;
    }

    .crm-btn-hangup:hover {
        background: #dc2626 !important;
    }

    /* 2. Outgoing Calling Modal */
    .crm-calling-window {
        position: fixed !important;
        top: 50% !important;
        left: 50% !important;
        transform: translate(-50%, -50%) !important;
        z-index: 2147483647 !important;
        width: 420px !important;
        max-width: 92vw !important;
        font-family: inherit !important;
        box-sizing: border-box !important;
        animation: crmFadeScale 0.25s ease-out;
    }

    .crm-calling-card {
        background: #0f172a !important;
        border: 1px solid rgba(100, 116, 139, 0.4) !important;
        border-radius: 28px !important;
        padding: 32px 24px !important;
        text-align: center !important;
        box-shadow: 0 25px 60px -10px rgba(0, 0, 0, 0.85) !important;
        color: #ffffff !important;
    }

    .crm-avatar-calling {
        width: 100px !important;
        height: 100px !important;
        border-radius: 50% !important;
        background: linear-gradient(135deg, #6366f1, #8b5cf6) !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        font-size: 38px !important;
        font-weight: 800 !important;
        margin: 0 auto !important;
        position: relative !important;
        box-shadow: 0 15px 30px rgba(99, 102, 241, 0.4) !important;
    }

    .crm-local-preview-box {
        width: 120px !important;
        height: 120px !important;
        border-radius: 24px !important;
        overflow: hidden !important;
        border: 2px solid #6366f1 !important;
        background: #000 !important;
        margin: 0 auto !important;
    }

    .crm-calling-target {
        font-size: 20px !important;
        font-weight: 700 !important;
        color: #ffffff !important;
        margin: 10px 0 4px 0 !important;
    }

    .crm-calling-subtext {
        font-size: 13px !important;
        color: #818cf8 !important;
        margin: 0 0 24px 0 !important;
        animation: crmPulseText 1.5s infinite !important;
    }

    .crm-calling-controls {
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 12px !important;
    }

    /* 3. Connected Window */
    .crm-connected-container {
        position: fixed !important;
        top: 50% !important;
        left: 50% !important;
        transform: translate(-50%, -50%) !important;
        z-index: 2147483647 !important;
        width: 680px !important;
        max-width: 95vw !important;
        height: 520px !important;
        max-height: 85vh !important;
        font-family: inherit !important;
        transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1) !important;
        box-sizing: border-box !important;
    }

    .crm-connected-container.crm-screen-active {
        width: 1000px !important;
        max-width: 94vw !important;
        height: 680px !important;
        max-height: 88vh !important;
    }

    .crm-connected-container.crm-fullscreen {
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

    .crm-connected-container.crm-fullscreen .crm-connected-window {
        border-radius: 0 !important;
        border: none !important;
    }

    .crm-connected-container.crm-minimized {
        top: auto !important;
        left: auto !important;
        bottom: 24px !important;
        right: 24px !important;
        transform: none !important;
        width: 320px !important;
        max-width: 92vw !important;
        height: auto !important;
        max-height: none !important;
    }

    .crm-connected-window {
        background: #0f172a !important;
        border: 1px solid rgba(100, 116, 139, 0.4) !important;
        border-radius: 24px !important;
        overflow: hidden !important;
        display: flex !important;
        flex-direction: column !important;
        height: 100% !important;
        box-shadow: 0 25px 60px -15px rgba(0, 0, 0, 0.9) !important;
        color: #ffffff !important;
    }

    .crm-header-bar {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        padding: 12px 20px !important;
        background: #1e293b !important;
        border-bottom: 1px solid rgba(51, 65, 85, 0.6) !important;
        flex-shrink: 0 !important;
    }

    .crm-header-left {
        display: flex !important;
        align-items: center !important;
        gap: 10px !important;
    }

    .crm-header-right {
        display: flex !important;
        align-items: center !important;
        gap: 6px !important;
    }

    .crm-live-dot {
        width: 8px !important;
        height: 8px !important;
        border-radius: 50% !important;
        background: #10b981;
        box-shadow: 0 0 8px #10b981;
    }

    .crm-header-name {
        font-size: 13px !important;
        font-weight: 700 !important;
        color: #f1f5f9 !important;
    }

    .crm-header-timer {
        font-size: 11px !important;
        font-family: monospace !important;
        color: #94a3b8 !important;
        background: rgba(0, 0, 0, 0.3) !important;
        padding: 2px 6px !important;
        border-radius: 6px !important;
    }

    .crm-icon-btn {
        background: transparent !important;
        border: none !important;
        color: #94a3b8 !important;
        padding: 6px !important;
        border-radius: 8px !important;
        cursor: pointer !important;
        display: flex;
        align-items: center !important;
        justify-content: center !important;
        transition: color 0.15s ease, background-color 0.15s ease !important;
    }

    .crm-icon-btn:hover {
        color: #ffffff !important;
        background: rgba(255, 255, 255, 0.1) !important;
    }

    .crm-media-body {
        flex: 1 !important;
        min-height: 0 !important;
        position: relative !important;
        background: #020617 !important;
        overflow: hidden !important;
        display: flex;
        align-items: center !important;
        justify-content: center !important;
    }

    .crm-video-viewport {
        width: 100% !important;
        height: 100% !important;
        position: relative !important;
        background: #000000 !important;
    }

    .crm-video-feed {
        width: 100% !important;
        height: 100% !important;
        object-fit: contain;
        display: block;
    }

    .crm-pip-box {
        position: absolute !important;
        bottom: 16px !important;
        right: 16px !important;
        width: 160px !important;
        height: 108px !important;
        border-radius: 14px !important;
        overflow: hidden !important;
        border: 2px solid #475569 !important;
        background: #0f172a !important;
        box-shadow: 0 10px 25px rgba(0, 0, 0, 0.6) !important;
        z-index: 10 !important;
    }

    .crm-pip-label {
        position: absolute !important;
        bottom: 4px !important;
        left: 6px !important;
        font-size: 10px !important;
        font-weight: 700 !important;
        color: #ffffff !important;
        background: rgba(0, 0, 0, 0.7) !important;
        padding: 1px 6px !important;
        border-radius: 4px !important;
    }

    .crm-audio-viewport {
        width: 100% !important;
        height: 100% !important;
        display: flex;
        flex-direction: column !important;
        align-items: center !important;
        justify-content: center !important;
        padding: 24px !important;
    }

    .crm-remote-camera-off {
        position: absolute !important;
        inset: 0 !important;
        background: #020617 !important;
        display: flex;
        flex-direction: column !important;
        align-items: center !important;
        justify-content: center !important;
        text-align: center !important;
        padding: 24px !important;
        z-index: 5 !important;
        pointer-events: none !important;
    }

    .crm-pip-camera-off {
        width: 100% !important;
        height: 100% !important;
        display: flex;
        flex-direction: column !important;
        align-items: center !important;
        justify-content: center !important;
        background: #1e293b !important;
        color: #94a3b8 !important;
        gap: 4px !important;
    }

    .crm-autoplay-banner {
        background: #f59e0b !important;
        color: #0f172a !important;
        padding: 8px 14px !important;
        font-size: 12px !important;
        font-weight: 700 !important;
        text-align: center !important;
        cursor: pointer !important;
        display: flex;
        align-items: center !important;
        justify-content: center !important;
        gap: 8px !important;
    }

    .crm-avatar-audio-box {
        position: relative !important;
        width: 90px !important;
        height: 90px !important;
    }

    .crm-avatar-audio {
        width: 90px !important;
        height: 90px !important;
        border-radius: 50% !important;
        background: linear-gradient(135deg, #6366f1, #8b5cf6) !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        font-size: 34px !important;
        font-weight: 800 !important;
        color: #ffffff !important;
    }

    .crm-duration-pill {
        font-size: 13px !important;
        font-family: monospace !important;
        font-weight: 700 !important;
        color: #34d399 !important;
        background: rgba(16, 185, 129, 0.15) !important;
        border: 1px solid rgba(16, 185, 129, 0.3) !important;
        padding: 4px 14px !important;
        border-radius: 9999px !important;
        margin-top: 12px !important;
    }

    .crm-footer-bar {
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 12px !important;
        padding: 14px 20px !important;
        background: #0f172a !important;
        border-top: 1px solid rgba(51, 65, 85, 0.6) !important;
        flex-shrink: 0 !important;
    }

    .crm-ctrl-btn {
        width: 44px !important;
        height: 44px !important;
        border-radius: 12px !important;
        background: #1e293b !important;
        border: 1px solid #334155 !important;
        color: #f1f5f9 !important;
        cursor: pointer !important;
        display: flex;
        align-items: center !important;
        justify-content: center !important;
        transition: all 0.15s ease !important;
    }

    .crm-ctrl-btn:hover {
        background: #334155 !important;
    }

    .crm-ctrl-btn.crm-ctrl-btn-active {
        background: #ef4444 !important;
        border-color: #ef4444 !important;
        color: #ffffff !important;
    }

    .crm-ctrl-btn.crm-ctrl-btn-recording {
        background: #dc2626 !important;
        border-color: #f87171 !important;
        color: #ffffff !important;
        animation: crmRecPulse 1.4s ease-in-out infinite !important;
    }

    .crm-rec-pill {
        display: inline-flex;
        align-items: center !important;
        gap: 6px !important;
        font-size: 11px !important;
        font-family: monospace !important;
        font-weight: 700 !important;
        color: #fecaca !important;
        background: rgba(239, 68, 68, 0.2) !important;
        border: 1px solid rgba(239, 68, 68, 0.45) !important;
        padding: 2px 8px !important;
        border-radius: 9999px !important;
    }

    .crm-rec-dot {
        width: 7px !important;
        height: 7px !important;
        border-radius: 50% !important;
        background: #ef4444 !important;
        animation: crmPulseText 1s infinite !important;
    }

    @keyframes crmRecPulse {

        0%,
        100% {
            box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.55);
        }

        50% {
            box-shadow: 0 0 0 6px rgba(239, 68, 68, 0);
        }
    }

    @keyframes crmSlideIn {
        from {
            opacity: 0;
            transform: translateY(-16px) scale(0.95);
        }

        to {
            opacity: 1;
            transform: translateY(0) scale(1);
        }
    }

    @keyframes crmFadeScale {
        from {
            opacity: 0;
            transform: translate(-50%, -50%) scale(0.92);
        }

        to {
            opacity: 1;
            transform: translate(-50%, -50%) scale(1);
        }
    }

    @keyframes crmPing {
        0% {
            transform: scale(1);
            opacity: 0.8;
        }

        80%,
        100% {
            transform: scale(1.4);
            opacity: 0;
        }
    }

    @keyframes crmPulseGlow {

        0%,
        100% {
            box-shadow: 0 10px 20px -5px rgba(16, 185, 129, 0.5);
        }

        50% {
            box-shadow: 0 10px 25px 2px rgba(16, 185, 129, 0.8);
        }
    }

    @keyframes crmPulseText {

        0%,
        100% {
            opacity: 1;
        }

        50% {
            opacity: 0.5;
        }
    }
</style>

<!-- ══════════════════════════════════════════════════════════════ -->
<!-- HTML MARKUP FOR CALL OVERLAYS                                 -->
<!-- ══════════════════════════════════════════════════════════════ -->
<div x-data="callManagerComponent()" @start-call.window="startCall($event.detail)" class="crm-call-root">

    <!-- Dedicated audio element for remote stream playback -->
    <audio id="remoteAudio" autoplay playsinline
        style="position: fixed; top: -9999px; left: -9999px; width: 1px; height: 1px; opacity: 0.01; pointer-events: none;"></audio>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- 1. INCOMING CALL MODAL (RECEIVER SIDE)                      -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div x-cloak style="display: none;" x-show="callState === 'ringing'" class="crm-incoming-dialog">

        <div class="crm-incoming-header">
            <div class="crm-avatar-ring">
                <div class="crm-avatar">
                    <span x-text="callerName ? callerName.charAt(0).toUpperCase() : 'U'"></span>
                </div>
                <div class="crm-pulse-circle"></div>
            </div>

            <div class="crm-incoming-info">
                <div class="crm-badge" :class="callType === 'video' ? 'crm-badge-video' : 'crm-badge-audio'">
                    <span x-text="callType === 'video' ? '📹 Incoming Video Call' : '📞 Incoming Voice Call'"></span>
                </div>
                <h3 class="crm-caller-name" x-text="callerName || 'Colleague'"></h3>
                <p class="crm-caller-status">Calling you...</p>
            </div>
        </div>

        <div class="crm-incoming-actions">
            <!-- Decline Button -->
            <button type="button" @click="declineCall()" class="crm-btn crm-btn-decline">
                <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12" />
                </svg>
                <span>Decline</span>
            </button>

            <!-- Accept Button -->
            <button type="button" @click="acceptCall()" class="crm-btn crm-btn-accept">
                <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                        d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z" />
                </svg>
                <span>Accept</span>
            </button>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- 2. OUTGOING CALL WINDOW (CALLER SIDE)                       -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div x-cloak style="display: none;" x-show="callState === 'calling'" class="crm-calling-window">

        <div class="crm-calling-card">
            <!-- Top info badge -->
            <div class="crm-badge" :class="callType === 'video' ? 'crm-badge-video' : 'crm-badge-audio'"
                style="margin: 0 auto 16px auto;">
                <span x-text="callType === 'video' ? '📹 Outgoing Video Call' : '📞 Outgoing Voice Call'"></span>
            </div>

            <!-- Avatar or local video preview -->
            <div style="position: relative; width: 120px; height: 120px; margin: 0 auto 18px auto;">
                <template x-if="callType === 'video'">
                    <div class="crm-local-preview-box">
                        <video id="outgoingLocalVideo" autoplay playsinline muted class="crm-video-feed"
                            style="transform: scaleX(-1);"></video>
                    </div>
                </template>
                <template x-if="callType === 'audio'">
                    <div class="crm-avatar-calling">
                        <span x-text="remoteUserName ? remoteUserName.charAt(0).toUpperCase() : 'U'"></span>
                        <div class="crm-pulse-circle"></div>
                    </div>
                </template>
            </div>

            <h3 class="crm-calling-target" x-text="remoteUserName || 'Calling...'"></h3>
            <p class="crm-calling-subtext">Ringing...</p>

            <!-- Caller controls -->
            <div class="crm-calling-controls">
                <!-- Mute Toggle -->
                <button type="button" @click="toggleMute()" class="crm-ctrl-btn"
                    :class="isMuted ? 'crm-ctrl-btn-active' : ''" :title="isMuted ? 'Unmute' : 'Mute'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="!isMuted">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z" />
                    </svg>
                    <svg x-cloak width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        x-show="isMuted">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z M17 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2" />
                    </svg>
                </button>

                <!-- Cancel / End Call Button -->
                <button type="button" @click="endCall(true)" class="crm-btn crm-btn-hangup" style="flex: 1;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                            d="M16 8l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2M5 3a2 2 0 00-2 2v1c0 8.284 6.716 15 15 15h1a2 2 0 002-2v-3.28a1 1 0 00-.684-.948l-4.493-1.498a1 1 0 00-1.21.502l-1.13 2.257a11.042 11.042 0 01-5.516-5.517l2.257-1.128a1 1 0 00.502-1.21L9.228 3.683A1 1 0 008.279 3H5z" />
                    </svg>
                    <span>Cancel Call</span>
                </button>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- 3. ACTIVE CONNECTED CALL WINDOW (BOTH PEERS)                -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div id="crmConnectedCallContainer" x-cloak style="display: none;" x-show="callState === 'connected'"
        class="crm-connected-container" :class="{
             'crm-minimized': isMinimized,
             'crm-fullscreen': isFullScreen && !isMinimized,
             'crm-screen-active': !isMinimized && !isFullScreen && (callType === 'video' || isScreenSharing || remoteHasVideo)
         }">

        <div class="crm-connected-window">

            <!-- Window Header -->
            <div class="crm-header-bar">
                <div class="crm-header-left">
                    <span class="crm-live-dot"
                        :style="mediaConnected ? 'background: #10b981; box-shadow: 0 0 8px #10b981;' : 'background: #f59e0b; box-shadow: 0 0 8px #f59e0b;'"></span>
                    <span class="crm-header-name" x-text="remoteUserName"></span>
                    <span class="crm-header-timer" x-text="mediaConnected ? formattedDuration : 'Connecting...'"></span>
                    <span x-cloak x-show="isRecording" class="crm-rec-pill" title="Recording call (video + audio)">
                        <span class="crm-rec-dot"></span>
                        <span x-text="'REC ' + formattedRecordingDuration"></span>
                    </span>
                    <span x-cloak x-show="!isRecording && remoteIsRecording" class="crm-rec-pill"
                        title="The other participant is recording this call">
                        <span class="crm-rec-dot"></span>
                        <span>Recording</span>
                    </span>
                </div>
                <div class="crm-header-right">
                    <!-- Full Screen / Exit Full Screen -->
                    <button type="button" @click="toggleFullScreen()" class="crm-icon-btn"
                        :title="isFullScreen ? 'Exit Full Screen' : 'Full Screen'">
                        <!-- Enter Full Screen Icon -->
                        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            x-show="!isFullScreen">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M4 8V4h4M20 8V4h-4M4 16v4h4M20 16v4h-4" />
                        </svg>
                        <!-- Exit Full Screen Icon -->
                        <svg x-cloak width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            x-show="isFullScreen">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5" />
                        </svg>
                    </button>

                    <!-- Minimize / Restore -->
                    <button type="button" @click="toggleMinimize()" class="crm-icon-btn"
                        :title="isMinimized ? 'Restore Window' : 'Minimize Window'">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            x-show="!isMinimized">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                        <svg x-cloak width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                            x-show="isMinimized">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7" />
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Autoplay Blocked Recovery Banner -->
            <div x-cloak x-show="audioPlaybackBlocked" @click="resumeBlockedAudio()" class="crm-autoplay-banner">
                <span>🔇 Browser blocked call audio — Click here to enable sound</span>
            </div>

            <!-- Main Viewport (Visible when not minimized) -->
            <div class="crm-media-body" x-show="!isMinimized">

                <!-- Video Call OR Screen Sharing Viewport (Always mounted via x-show so #remoteVideo is never null) -->
                <div class="crm-video-viewport" x-show="callType === 'video' || isScreenSharing || remoteHasVideo"
                    @dblclick="toggleFullScreen()" title="Double-click to toggle full screen">
                    <!-- Remote Video / Screen Feed -->
                    <video id="remoteVideo" autoplay playsinline muted class="crm-video-feed"
                        :style="remoteIsScreenSharing ? 'width: 100%; height: 100%; object-fit: contain; background: #000;' : 'width: 100%; height: 100%; object-fit: cover; background: #000;'"></video>

                    <!-- Remote Camera Off / Audio-Only Peer Placeholder -->
                    <div x-cloak x-show="!remoteIsScreenSharing && (!remoteHasVideo || !remoteCameraOn)"
                        class="crm-remote-camera-off">
                        <div class="crm-avatar-audio-box">
                            <div class="crm-avatar-audio">
                                <span x-text="remoteUserName ? remoteUserName.charAt(0).toUpperCase() : 'U'"></span>
                            </div>
                            <div class="crm-pulse-circle"></div>
                        </div>
                        <h3 class="crm-calling-target" style="margin-top: 16px;" x-text="remoteUserName"></h3>
                        <p class="crm-calling-subtext" style="margin-bottom: 0; color: #94a3b8;"
                            x-text="!mediaConnected ? 'Connecting video...' : 'Camera is off'"></p>
                    </div>

                    <!-- Local Video / Screen PIP -->
                    <div class="crm-pip-box" x-show="callType === 'video' || isScreenSharing">
                        <video id="localVideo" autoplay playsinline muted x-show="isScreenSharing || isCameraOn"
                            class="crm-video-feed"
                            :style="isScreenSharing ? 'object-fit: contain; transform: none;' : 'object-fit: cover; transform: scaleX(-1);'"></video>
                        <div x-cloak x-show="!isScreenSharing && !isCameraOn" class="crm-pip-camera-off">
                            <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                            </svg>
                            <span style="font-size: 10px; font-weight: 600;">Camera Off</span>
                        </div>
                        <span class="crm-pip-label" x-text="isScreenSharing ? 'Your Screen' : 'You'"></span>
                    </div>
                </div>

                <!-- Audio-Only Call Viewport (when neither side is sharing video or screen) -->
                <div class="crm-audio-viewport" x-show="!(callType === 'video' || isScreenSharing || remoteHasVideo)">
                    <div class="crm-avatar-audio-box">
                        <div class="crm-avatar-audio">
                            <span x-text="remoteUserName ? remoteUserName.charAt(0).toUpperCase() : 'U'"></span>
                        </div>
                        <div class="crm-pulse-circle"></div>
                    </div>
                    <h3 class="crm-calling-target" style="margin-top: 16px;" x-text="remoteUserName"></h3>
                    <p class="crm-calling-subtext" :style="mediaConnected ? 'color: #10b981;' : 'color: #f59e0b;'"
                        x-text="mediaConnected ? 'Connected' : 'Connecting...'"></p>
                    <div class="crm-duration-pill" x-text="formattedDuration"></div>
                </div>
            </div>

            <!-- Controls Footer Bar -->
            <div class="crm-footer-bar">

                <!-- Toggle Mute Button -->
                <button type="button" @click="toggleMute()" class="crm-ctrl-btn"
                    :class="isMuted ? 'crm-ctrl-btn-active' : ''" :title="isMuted ? 'Unmute Mic' : 'Mute Mic'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" x-show="!isMuted">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z" />
                    </svg>
                    <svg x-cloak width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        x-show="isMuted">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z M17 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2" />
                    </svg>
                </button>

                <!-- Toggle Camera Button (Works in Video Calls & upgrades Audio Calls to Video) -->
                <button type="button" @click="toggleCamera()" class="crm-ctrl-btn"
                    :class="callType === 'video' && !isCameraOn ? 'crm-ctrl-btn-active' : ''"
                    :title="isCameraOn ? 'Turn Off Camera' : 'Turn On Camera'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        x-show="isCameraOn">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z" />
                    </svg>
                    <svg x-cloak width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                        x-show="!isCameraOn">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                    </svg>
                </button>

                <!-- Screen Share (Available in both Audio and Video Calls) -->
                <button type="button" @click="toggleScreenShare()" class="crm-ctrl-btn"
                    :class="isScreenSharing ? 'crm-ctrl-btn-active' : ''"
                    :title="isScreenSharing ? 'Stop Screen Share' : 'Share Screen'">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                    </svg>
                </button>

                <!-- Record Call Button (Records Video/Screen + Both-Sides Audio → .webm Download) -->
                <button type="button" @click="toggleRecording()" class="crm-ctrl-btn"
                    :class="isRecording ? 'crm-ctrl-btn-recording' : ''"
                    :title="isRecording ? 'Stop Recording & Download' : 'Start Recording (Video + Audio)'">
                    <!-- Idle: Record Circle -->
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        x-show="!isRecording">
                        <circle cx="12" cy="12" r="9" stroke-width="2"></circle>
                        <circle cx="12" cy="12" r="4.5" fill="#ef4444" stroke="none"></circle>
                    </svg>
                    <!-- Recording: Stop Square -->
                    <svg x-cloak width="18" height="18" viewBox="0 0 24 24" fill="currentColor" x-show="isRecording">
                        <rect x="6" y="6" width="12" height="12" rx="2"></rect>
                    </svg>
                </button>

                <!-- End Call Button (Big Red) -->
                <button type="button" @click="endCall(true)" class="crm-btn crm-btn-hangup" style="padding: 10px 22px;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                            d="M16 8l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2M5 3a2 2 0 00-2 2v1c0 8.284 6.716 15 15 15h1a2 2 0 002-2v-3.28a1 1 0 00-.684-.948l-4.493-1.498a1 1 0 00-1.21.502l-1.13 2.257a11.042 11.042 0 01-5.516-5.517l2.257-1.128a1 1 0 00.502-1.21L9.228 3.683A1 1 0 008.279 3H5z" />
                    </svg>
                    <span>End Call</span>
                </button>
            </div>

        </div>
    </div>

</div>