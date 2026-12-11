package `in`.ashki.azenta

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.pm.PackageManager
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Bundle
import android.view.Gravity
import android.view.View
import android.view.WindowManager
import android.widget.Button
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import io.livekit.android.LiveKit
import io.livekit.android.events.RoomEvent
import io.livekit.android.events.collect
import io.livekit.android.renderer.TextureViewRenderer
import io.livekit.android.room.Room
import io.livekit.android.room.participant.Participant
import io.livekit.android.room.track.Track
import io.livekit.android.room.track.VideoTrack
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.TimeoutCancellationException
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import org.json.JSONObject
import java.io.IOException
import java.net.URLEncoder

class ConferenceActivity : Activity() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main)
    private var room: Room? = null
    private var roomEvents: Job? = null
    private var connected = false
    private var joined = false
    private var microphoneBusy = false
    private var cameraBusy = false
    private val tiles = linkedMapOf<Participant, Tile>()
    private lateinit var status: TextView
    private lateinit var videos: LinearLayout
    private lateinit var microphone: Button
    private lateinit var camera: Button
    private lateinit var joinButton: Button
    private lateinit var leaveButton: Button
    private lateinit var audioOutput: Button
    private lateinit var lobby: TextView
    private lateinit var participants: ScrollView
    private lateinit var media: LinearLayout
    private lateinit var manrope: Typeface

    private class Tile(val root: LinearLayout, val stage: FrameLayout, val placeholder: TextView, val caption: TextView) {
        var track: VideoTrack? = null
        var renderer: TextureViewRenderer? = null
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (intent.getIntExtra("meeting", 0) < 1 || intent.getStringExtra("session").isNullOrBlank()
            || intent.getStringExtra("csrf").isNullOrBlank()
        ) {
            finish()
            return
        }
        manrope = resources.getFont(R.font.manrope)
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        buildScreen(intent.getStringExtra("title").orEmpty())
    }

    private fun join() {
        if (room != null) return
        status.text = "Joining call…"
        val candidate = LiveKit.create(applicationContext)
        room = candidate
        updateControls()
        roomEvents = scope.launch {
            candidate.events.collect { event ->
                if (room !== candidate) return@collect
                when (event) {
                    is RoomEvent.Reconnecting -> {
                        connected = false
                        updateControls()
                        status.text = "Reconnecting…"
                    }
                    is RoomEvent.Reconnected -> {
                        connected = true
                        updateControls()
                        updateParticipants(candidate)
                    }
                    is RoomEvent.Disconnected -> if (joined) endConnection("Connection lost. You can rejoin the call.")
                    is RoomEvent.ParticipantConnected, is RoomEvent.ParticipantDisconnected,
                    is RoomEvent.ParticipantNameChanged, is RoomEvent.TrackSubscribed,
                    is RoomEvent.TrackUnsubscribed, is RoomEvent.TrackPublished,
                    is RoomEvent.TrackUnpublished, is RoomEvent.TrackMuted, is RoomEvent.TrackUnmuted,
                    is RoomEvent.ActiveSpeakersChanged -> {
                        if (connected) updateParticipants(candidate)
                    }
                    else -> Unit
                }
            }
        }
        scope.launch {
            try {
                withTimeout(25000) {
                    val grant = withContext(Dispatchers.IO) { requestGrant() }
                    candidate.connect(grant.getString("serverUrl"), grant.getString("participantToken"))
                }
                if (room !== candidate) return@launch
                joined = true
                connected = true
                updateControls()
                updateParticipants(candidate)
            } catch (error: TimeoutCancellationException) {
                if (room === candidate) endConnection("The connection timed out. Try again.")
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (room === candidate) endConnection(error.message.takeIf { error is JoinError }
                    ?: "Could not connect to the call. Check your connection and retry.")
            }
        }
    }

    private fun buildScreen(title: String) {
        WindowCompat.setDecorFitsSystemWindows(window, false)
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(getColor(R.color.azenta_header))
        }
        ViewCompat.setOnApplyWindowInsetsListener(root) { view, insets ->
            val safe = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            view.setPadding(safe.left + dp(16), safe.top + dp(12), safe.right + dp(16), safe.bottom + dp(10))
            insets
        }
        val header = LinearLayout(this).apply { gravity = Gravity.CENTER_VERTICAL }
        header.addView(WorkspaceIcon.toolbarButton(this, "back", "Back") { finish() },
            LinearLayout.LayoutParams(dp(48), dp(48)).apply { marginEnd = dp(10) })
        header.addView(text(title.ifBlank { "Azenta call" }, 23, true).apply {
            maxLines = 2
            ellipsize = android.text.TextUtils.TruncateAt.END
            val mark = getDrawable(R.drawable.icon)?.apply { setBounds(0, 0, dp(28), dp(28)) }
            setCompoundDrawablesRelative(mark, null, null, null)
            compoundDrawablePadding = dp(8)
        }, LinearLayout.LayoutParams(0, -2, 1f))
        root.addView(header)
        status = text("Ready to join", 16, true).apply {
            setTextColor(0xffb9dcd0.toInt())
            setPadding(0, dp(5), 0, dp(13))
            accessibilityLiveRegion = View.ACCESSIBILITY_LIVE_REGION_POLITE
        }
        root.addView(status)
        lobby = text("Your microphone and camera are off. You can turn either on after joining. Keep this screen open during the call.", 15).apply {
            background = GradientDrawable().apply {
                setColor(this@ConferenceActivity.getColor(R.color.azenta_call_panel))
                cornerRadius = dp(18).toFloat()
            }
            setPadding(dp(16), dp(14), dp(16), dp(14))
        }
        root.addView(lobby, LinearLayout.LayoutParams(-1, -2))
        videos = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        participants = ScrollView(this).apply {
            addView(videos)
            isFillViewport = false
        }
        root.addView(participants, LinearLayout.LayoutParams(-1, 0, 1f))

        microphone = control("Unmute") { requestMedia(Manifest.permission.RECORD_AUDIO, 1) }
        camera = control("Turn camera on") { requestMedia(Manifest.permission.CAMERA, 2) }
        media = LinearLayout(this)
        media.addView(microphone, LinearLayout.LayoutParams(0, -2, 1f).apply { marginEnd = dp(8) })
        media.addView(camera, LinearLayout.LayoutParams(0, -2, 1f))
        root.addView(media)
        audioOutput = control("Audio output", getColor(R.color.azenta_call_panel)) { chooseAudioOutput() }
        root.addView(audioOutput)
        joinButton = control("Join call") { join() }
        root.addView(joinButton)
        leaveButton = control("Leave call", 0xff963b3d.toInt()) { finish() }
        root.addView(leaveButton)
        updateControls()
        setContentView(root)
        ViewCompat.requestApplyInsets(root)
    }

    private fun text(label: String, size: Int, bold: Boolean = false) = TextView(this).apply {
        text = label
        textSize = size.toFloat()
        typeface = manrope
        setFontVariationSettings(if (bold) "'wght' 700" else "'wght' 500")
        setTextColor(Color.WHITE)
    }

    private fun control(label: String, color: Int? = null, action: () -> Unit) = Button(this).apply {
        text = label
        if (color != null) {
            background = GradientDrawable().apply {
                setColor(color)
                cornerRadius = dp(13).toFloat()
            }
        }
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { topMargin = dp(8) }
        setOnClickListener { action() }
    }

    private fun updateControls() {
        val local = room?.localParticipant
        microphone.text = if (local?.isMicrophoneEnabled == true) "Mute" else "Unmute"
        camera.text = if (local?.isCameraEnabled == true) "Turn camera off" else "Turn camera on"
        microphone.isEnabled = connected && !microphoneBusy
        camera.isEnabled = connected && !cameraBusy
        microphone.alpha = if (microphone.isEnabled) 1f else .55f
        camera.alpha = if (camera.isEnabled) 1f else .55f
        lobby.visibility = if (room == null) View.VISIBLE else View.GONE
        joinButton.visibility = if (room == null) View.VISIBLE else View.GONE
        media.visibility = if (joined) View.VISIBLE else View.GONE
        audioOutput.visibility = if (joined && room?.audioSwitchHandler != null) View.VISIBLE else View.GONE
        audioOutput.isEnabled = connected
        leaveButton.visibility = if (room != null) View.VISIBLE else View.GONE
        leaveButton.text = if (joined) "Leave call" else "Cancel joining"
    }

    private fun chooseAudioOutput() {
        val handler = room?.audioSwitchHandler ?: return
        val devices = handler.availableAudioDevices
        if (devices.isEmpty()) {
            status.text = "Android is managing audio output."
            return
        }
        AlertDialog.Builder(this).setTitle("Audio output")
            .setSingleChoiceItems(devices.map { it.name }.toTypedArray(), devices.indexOf(handler.selectedAudioDevice)) { dialog, index ->
                runCatching { handler.selectDevice(devices[index]) }.onFailure {
                    status.text = "This audio output is unavailable."
                }
                dialog.dismiss()
            }.setNegativeButton("Cancel", null).show()
    }

    private fun requestMedia(permission: String, request: Int) {
        if (!connected) return
        if (checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED) toggleMedia(request)
        else requestPermissions(arrayOf(permission), request)
    }

    override fun onRequestPermissionsResult(request: Int, permissions: Array<out String>, results: IntArray) {
        super.onRequestPermissionsResult(request, permissions, results)
        if (!connected) return
        if (results.firstOrNull() == PackageManager.PERMISSION_GRANTED) toggleMedia(request)
        else status.text = if (request == 1) "Allow microphone access in Android Settings to unmute."
            else "Allow camera access in Android Settings to start video."
    }

    private fun toggleMedia(request: Int) {
        val candidate = room ?: return
        val audio = request == 1
        if (audio) microphoneBusy = true else cameraBusy = true
        updateControls()
        scope.launch {
            try {
                val local = candidate.localParticipant
                val changed = if (audio) local.setMicrophoneEnabled(!local.isMicrophoneEnabled)
                    else local.setCameraEnabled(!local.isCameraEnabled)
                if (room === candidate) {
                    if (changed) updateParticipants(candidate)
                    else status.text = if (audio) "Could not change your microphone." else "Could not change your camera."
                }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (room === candidate) status.text = if (audio) "Microphone unavailable. Check Android permissions."
                    else "Camera unavailable. Check Android permissions."
            } finally {
                if (room === candidate) {
                    if (audio) microphoneBusy = false else cameraBusy = false
                    updateControls()
                }
            }
        }
    }

    private fun updateParticipants(candidate: Room) {
        val participants = listOf(candidate.localParticipant) + candidate.remoteParticipants.values
        tiles.keys.filterNot(participants::contains).forEach { participant ->
            val tile = tiles.remove(participant) ?: return@forEach
            detachVideo(tile)
            videos.removeView(tile.root)
        }
        for (participant in participants) {
            val local = participant === candidate.localParticipant
            val name = if (local) "You" else participant.name.orEmpty().ifBlank { "Participant" }
            val tile = tiles.getOrPut(participant, ::createTile)
            val publication = participant.getTrackPublication(Track.Source.CAMERA)
            val track = if (publication?.muted == false) publication.track as? VideoTrack else null
            if (tile.track !== track) {
                detachVideo(tile)
                if (track != null) {
                    val renderer = TextureViewRenderer(this)
                    candidate.initVideoRenderer(renderer)
                    renderer.setMirror(local)
                    tile.stage.addView(renderer, FrameLayout.LayoutParams(-1, -1))
                    tile.renderer = renderer
                    tile.track = track
                    track.addRenderer(renderer)
                }
            }
            tile.placeholder.text = if (participant.isCameraEnabled) "Connecting video…" else "Camera off"
            tile.stage.visibility = if (track != null || participant.isCameraEnabled) View.VISIBLE else View.GONE
            tile.placeholder.visibility = if (track == null) View.VISIBLE else View.GONE
            val microphone = when {
                !participant.isMicrophoneEnabled -> "Muted"
                candidate.activeSpeakers.contains(participant) -> "Speaking"
                else -> "Mic on"
            }
            tile.caption.text = "$name · $microphone"
        }
        updateControls()
        val description = if (participants.size == 1) "In call · Waiting for others"
            else "In call · ${participants.size} participants"
        if (status.text.toString() != description) status.text = description
    }

    private fun createTile(): Tile {
        val tile = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            background = GradientDrawable().apply {
                setColor(this@ConferenceActivity.getColor(R.color.azenta_call_panel))
                cornerRadius = dp(18).toFloat()
            }
            clipToOutline = true
        }
        val stage = FrameLayout(this)
        val placeholder = text("Camera off", 15).apply { gravity = Gravity.CENTER }
        stage.addView(placeholder, FrameLayout.LayoutParams(-1, -1))
        tile.addView(stage, LinearLayout.LayoutParams(-1, dp(170)))
        val caption = text("", 14, true).apply { setPadding(dp(14), dp(12), dp(14), dp(12)) }
        tile.addView(caption)
        videos.addView(tile, LinearLayout.LayoutParams(-1, -2).apply { bottomMargin = dp(10) })
        return Tile(tile, stage, placeholder, caption)
    }

    private fun detachVideo(tile: Tile) {
        val renderer = tile.renderer ?: return
        tile.track?.removeRenderer(renderer)
        tile.stage.removeView(renderer)
        renderer.release()
        tile.renderer = null
        tile.track = null
    }

    private fun endConnection(message: String) {
        closeRoom()
        updateControls()
        status.text = message
        joinButton.text = "Retry connection"
    }

    private fun closeRoom() {
        roomEvents?.cancel()
        connected = false
        joined = false
        microphoneBusy = false
        cameraBusy = false
        tiles.values.forEach(::detachVideo)
        tiles.clear()
        videos.removeAllViews()
        val candidate = room
        room = null
        candidate?.disconnect()
        candidate?.release()
    }

    private class JoinError(message: String) : IOException(message)

    private fun requestGrant(): JSONObject {
        val connection = NativeAlerts.open("/", intent.getStringExtra("session"))
        try {
            connection.requestMethod = "POST"
            connection.doOutput = true
            connection.setRequestProperty("Accept", "application/json")
            connection.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8")
            val csrf = URLEncoder.encode(intent.getStringExtra("csrf").orEmpty(), "UTF-8")
            val meeting = intent.getIntExtra("meeting", 0)
            val body = "action=conference_token&meeting=$meeting&csrf=$csrf"
            connection.outputStream.use { it.write(body.toByteArray(Charsets.UTF_8)) }
            val status = connection.responseCode
            if (status != 200) {
                val message = runCatching { JSONObject(NativeAlerts.read(connection.errorStream)).optString("error") }.getOrNull()
                throw JoinError(message?.takeIf(String::isNotBlank) ?: "Unable to join this meeting. Try again.")
            }
            return JSONObject(NativeAlerts.read(connection.inputStream))
        } finally {
            connection.disconnect()
        }
    }

    private fun dp(value: Int) = (value * resources.displayMetrics.density).toInt()

    override fun onStop() {
        super.onStop()
        if (room != null && !isFinishing && !isChangingConfigurations) finish()
    }

    override fun onDestroy() {
        scope.cancel()
        if (::videos.isInitialized) closeRoom()
        super.onDestroy()
    }
}
