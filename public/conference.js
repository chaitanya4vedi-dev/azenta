(() => {
    const panel = document.querySelector(".conference");
    if (!panel) return;
    const status = document.getElementById("call-state");
    const join = document.getElementById("call-join");
    const mic = document.getElementById("call-mic");
    const camera = document.getElementById("call-camera");
    const leave = document.getElementById("call-leave");
    const videos = document.getElementById("call-videos");
    const audio = document.getElementById("call-audio");
    const sdk = window.LivekitClient;
    let room;
    const tiles = new Map();

    function setConnected(connected) {
        join.disabled = connected;
        mic.disabled = !connected;
        camera.disabled = !connected;
        leave.disabled = !connected;
    }

    function attach(track, participant) {
        if (tiles.has(track)) return;
        const media = track.attach();
        if (track.kind === sdk.Track.Kind.Video) {
            const tile = document.createElement("figure");
            const caption = document.createElement("figcaption");
            caption.textContent = participant.name || "Participant";
            tile.append(media, caption);
            videos.append(tile);
            tiles.set(track, tile);
        } else {
            audio.append(media);
            tiles.set(track, media);
        }
    }

    function detach(track) {
        track.detach();
        tiles.get(track)?.remove();
        tiles.delete(track);
    }

    function reset(message) {
        room = undefined;
        for (const track of tiles.keys()) detach(track);
        mic.textContent = "Unmute";
        camera.textContent = "Start camera";
        setConnected(false);
        status.textContent = message;
    }

    join.addEventListener("click", async () => {
        join.disabled = true;
        status.textContent = "Connecting…";
        let candidate;
        try {
            const response = await fetch("/", {
                method: "POST",
                body: new URLSearchParams({
                    action: "conference_token",
                    meeting: panel.dataset.meeting,
                    csrf: panel.dataset.csrf
                })
            });
            if (!response.ok || !sdk) throw new Error("Calling unavailable");
            const grant = await response.json();
            candidate = new sdk.Room();
            room = candidate;
            candidate.on(sdk.RoomEvent.TrackSubscribed, (track, publication, participant) => attach(track, participant));
            candidate.on(sdk.RoomEvent.TrackUnsubscribed, detach);
            candidate.on(sdk.RoomEvent.Reconnecting, () => { status.textContent = "Reconnecting…"; });
            candidate.on(sdk.RoomEvent.Reconnected, () => { status.textContent = "In call"; });
            candidate.on(sdk.RoomEvent.Disconnected, () => { if (room === candidate) reset("Call ended."); });
            await candidate.connect(grant.serverUrl, grant.participantToken);
            if (room !== candidate) return;
            setConnected(true);
            status.textContent = "In call";
        } catch {
            if (candidate) await candidate.disconnect();
            reset("Could not join the call. Try again.");
        }
    });

    async function toggle(button, kind) {
        const candidate = room;
        if (!candidate) return;
        button.disabled = true;
        try {
            const participant = candidate.localParticipant;
            if (kind === "mic") {
                await participant.setMicrophoneEnabled(!participant.isMicrophoneEnabled);
                if (room === candidate) button.textContent = participant.isMicrophoneEnabled ? "Mute" : "Unmute";
            } else {
                await participant.setCameraEnabled(!participant.isCameraEnabled);
                if (room === candidate) button.textContent = participant.isCameraEnabled ? "Stop camera" : "Start camera";
            }
        } catch {
            if (room === candidate) status.textContent = "Check your browser’s camera and microphone permissions.";
        } finally {
            if (room === candidate) button.disabled = false;
        }
    }

    mic.addEventListener("click", () => toggle(mic, "mic"));
    camera.addEventListener("click", () => toggle(camera, "camera"));
    leave.addEventListener("click", () => room?.disconnect());
    window.addEventListener("pagehide", () => room?.disconnect());
})();
