(() => {
    const panel = document.querySelector(".conference");
    if (!panel) return;
    const status = document.getElementById("call-state");
    const join = document.getElementById("call-join");
    const mic = document.getElementById("call-mic");
    const camera = document.getElementById("call-camera");
    const leave = document.getElementById("call-leave");
    const playAudio = document.getElementById("call-play-audio");
    const videos = document.getElementById("call-videos");
    const audio = document.getElementById("call-audio");
    const sdk = window.LivekitClient;
    const tiles = new Map();
    const audioTracks = new Map();
    let room;
    let joining;
    let online = false;

    function controls() {
        join.hidden = Boolean(room || joining);
        mic.disabled = !online || mic.dataset.busy === "true";
        camera.disabled = !online || camera.dataset.busy === "true";
        leave.disabled = !room && !joining;
        playAudio.hidden = !online || room.canPlaybackAudio;
        mic.textContent = room?.localParticipant.isMicrophoneEnabled ? "Mute" : "Unmute";
        camera.textContent = room?.localParticipant.isCameraEnabled ? "Turn camera off" : "Turn camera on";
    }

    function detach(track, media) {
        track.detach(media);
        media.remove();
    }

    function renderRoom(candidate) {
        const local = candidate.localParticipant;
        const participants = [local, ...candidate.remoteParticipants.values()];
        const activeAudio = new Set();
        for (const [participant, tile] of tiles) {
            if (participants.includes(participant)) continue;
            if (tile.track) detach(tile.track, tile.media);
            tile.figure.remove();
            tiles.delete(participant);
        }

        for (const participant of participants) {
            let tile = tiles.get(participant);
            if (!tile) {
                const figure = document.createElement("figure");
                const placeholder = document.createElement("div");
                const caption = document.createElement("figcaption");
                placeholder.className = "call-placeholder";
                figure.append(placeholder, caption);
                videos.append(figure);
                tile = { figure, placeholder, caption };
                tiles.set(participant, tile);
            }
            const publication = participant.getTrackPublication(sdk.Track.Source.Camera);
            const track = publication?.isMuted ? undefined : publication?.videoTrack;
            if (tile.track !== track) {
                if (tile.track) detach(tile.track, tile.media);
                tile.track = track;
                if (track) {
                    const media = document.createElement("video");
                    media.autoplay = true;
                    media.playsInline = true;
                    media.muted = true;
                    if (participant === local) media.className = "call-self";
                    tile.media = track.attach(media);
                    tile.figure.prepend(tile.media);
                }
            }
            tile.placeholder.hidden = Boolean(track);
            tile.figure.classList.toggle("call-voice-only", !track && !participant.isCameraEnabled);
            tile.placeholder.textContent = participant.isCameraEnabled ? "Connecting video…" : "Camera off";
            const name = participant === local ? "You" : participant.name || "Participant";
            tile.caption.textContent = name + (participant.isMicrophoneEnabled ? " · Mic on" : " · Muted");

            if (participant === local) continue;
            const remoteAudio = participant.getTrackPublication(sdk.Track.Source.Microphone)?.audioTrack;
            if (remoteAudio) {
                activeAudio.add(remoteAudio);
                if (!audioTracks.has(remoteAudio)) {
                    const media = remoteAudio.attach();
                    audio.append(media);
                    audioTracks.set(remoteAudio, media);
                }
            }
        }
        for (const [track, media] of audioTracks) {
            if (activeAudio.has(track)) continue;
            detach(track, media);
            audioTracks.delete(track);
        }
        controls();
        status.textContent = participants.length === 1 ? "In call · Waiting for others" : "In call · " + participants.length + " participants";
    }

    function reset(message) {
        joining?.abort();
        joining = undefined;
        const candidate = room;
        room = undefined;
        online = false;
        for (const tile of tiles.values()) {
            if (tile.track) detach(tile.track, tile.media);
            tile.figure.remove();
        }
        tiles.clear();
        for (const [track, media] of audioTracks) detach(track, media);
        audioTracks.clear();
        delete mic.dataset.busy;
        delete camera.dataset.busy;
        if (candidate) void candidate.disconnect().catch(() => {});
        controls();
        status.textContent = message;
    }

    join.addEventListener("click", async () => {
        if (joining || room) return;
        const attempt = new AbortController();
        joining = attempt;
        const timeout = window.setTimeout(() => {
            if (joining === attempt) reset("The connection timed out. Try again.");
        }, 25000);
        controls();
        status.textContent = "Joining call…";
        join.textContent = "Retry connection";
        let candidate;
        try {
            if (!sdk) throw Error("Calling is unavailable. Reload and try again.");
            const response = await fetch("/", {
                method: "POST",
                headers: { Accept: "application/json" },
                signal: attempt.signal,
                body: new URLSearchParams({
                    action: "conference_token",
                    meeting: panel.dataset.meeting,
                    csrf: panel.dataset.csrf
                })
            });
            const grant = await response.json();
            if (joining !== attempt) return;
            if (!response.ok) throw Error(grant.error || "Unable to join this meeting.");
            candidate = new sdk.Room();
            room = candidate;
            const refresh = () => { if (room === candidate && online) renderRoom(candidate); };
            for (const event of [
                sdk.RoomEvent.ParticipantConnected, sdk.RoomEvent.ParticipantDisconnected,
                sdk.RoomEvent.ParticipantNameChanged, sdk.RoomEvent.TrackSubscribed, sdk.RoomEvent.TrackUnsubscribed,
                sdk.RoomEvent.TrackMuted, sdk.RoomEvent.TrackUnmuted, sdk.RoomEvent.LocalTrackPublished,
                sdk.RoomEvent.LocalTrackUnpublished
            ]) candidate.on(event, refresh);
            candidate.on(sdk.RoomEvent.AudioPlaybackStatusChanged, () => { if (room === candidate) controls(); });
            candidate.on(sdk.RoomEvent.Reconnecting, () => {
                if (room !== candidate) return;
                online = false;
                status.textContent = "Reconnecting…";
                controls();
            });
            candidate.on(sdk.RoomEvent.Reconnected, () => { if (room === candidate) { online = true; refresh(); } });
            candidate.on(sdk.RoomEvent.Disconnected, () => {
                if (room === candidate && !joining) reset("Connection lost. You can rejoin the call.");
            });
            await candidate.connect(grant.serverUrl, grant.participantToken);
            if (room !== candidate) return;
            joining = undefined;
            online = true;
            refresh();
        } catch (error) {
            if (joining === attempt) reset(candidate ? "Could not connect to the call. Check your connection and retry." : error.message);
        } finally {
            window.clearTimeout(timeout);
        }
    });

    async function toggle(button, kind) {
        const candidate = room;
        if (!candidate || !online) return;
        button.dataset.busy = "true";
        controls();
        try {
            const local = candidate.localParticipant;
            if (kind === "mic") await local.setMicrophoneEnabled(!local.isMicrophoneEnabled);
            else await local.setCameraEnabled(!local.isCameraEnabled);
            if (room === candidate && online) renderRoom(candidate);
        } catch {
            if (room === candidate) status.textContent = kind === "mic"
                ? "Microphone unavailable. Check your browser permissions."
                : "Camera unavailable. Check your browser permissions.";
        } finally {
            if (room === candidate) {
                delete button.dataset.busy;
                controls();
            }
        }
    }

    mic.addEventListener("click", () => toggle(mic, "mic"));
    camera.addEventListener("click", () => toggle(camera, "camera"));
    playAudio.addEventListener("click", async () => {
        const candidate = room;
        try {
            await candidate?.startAudio();
        } catch {
            if (room === candidate) status.textContent = "The browser blocked audio. Try enabling it again.";
        }
    });
    leave.addEventListener("click", () => { join.textContent = "Join call"; reset("You left the call."); });
    window.addEventListener("pagehide", () => reset("You left the call."));
})();
