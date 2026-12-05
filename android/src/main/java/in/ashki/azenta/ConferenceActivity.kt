package `in`.ashki.azenta

import android.Manifest
import android.app.Activity
import android.content.pm.PackageManager
import android.graphics.Color
import android.graphics.Typeface
import android.os.Bundle
import android.view.Gravity
import android.widget.Button
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import io.livekit.android.LiveKit
import io.livekit.android.events.RoomEvent
import io.livekit.android.events.collect
import io.livekit.android.renderer.SurfaceViewRenderer
import io.livekit.android.room.Room
import io.livekit.android.room.track.VideoTrack
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.json.JSONObject
import java.io.IOException
import java.net.URLEncoder

class ConferenceActivity : Activity() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main)
    private val videoSurfaces = mutableMapOf<VideoTrack, SurfaceViewRenderer>()
    private lateinit var room: Room
    private lateinit var status: TextView
    private lateinit var videos: LinearLayout
    private lateinit var microphone: Button
    private lateinit var camera: Button
    private var connected = false
    private var micOn = false
    private var cameraOn = false
    private lateinit var manrope: Typeface

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val meeting = intent.getIntExtra("meeting", 0)
        val cookie = intent.getStringExtra("session")
        val csrf = intent.getStringExtra("csrf")
        if (meeting < 1 || cookie.isNullOrBlank() || csrf.isNullOrBlank()) {
            finish()
            return
        }
        manrope = resources.getFont(R.font.manrope)
        buildScreen(intent.getStringExtra("title").orEmpty())
        room = LiveKit.create(applicationContext)
        scope.launch {
            room.events.collect { event ->
                when (event) {
                    is RoomEvent.TrackSubscribed -> {
                        val video = event.track as? VideoTrack
                        if (video != null) attachVideo(video, event.participant.name.orEmpty())
                    }
                    is RoomEvent.TrackUnsubscribed -> (event.track as? VideoTrack)?.let(::detachVideo)
                    is RoomEvent.Reconnecting -> { setConnected(false); status.text = "Reconnecting…" }
                    is RoomEvent.Reconnected -> { setConnected(true); status.text = "In call" }
                    is RoomEvent.Disconnected -> { setConnected(false); status.text = "Call ended" }
                    else -> Unit
                }
            }
        }
        scope.launch {
            try {
                val grant = withContext(Dispatchers.IO) { requestGrant(meeting, cookie, csrf) }
                room.connect(grant.getString("serverUrl"), grant.getString("participantToken"))
                setConnected(true)
                status.text = "In call"
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                setConnected(false)
                status.text = "Could not join the call. Leave and try again."
            }
        }
    }

    private fun buildScreen(title: String) {
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(16), dp(16), dp(16), dp(16))
            setBackgroundColor(0xff123c36.toInt())
        }
        root.addView(TextView(this).apply {
            text = title.ifBlank { "Azenta call" }
            textSize = 29f
            setTypeface(manrope)
            setFontVariationSettings("'wght' 700")
            setTextColor(Color.WHITE)
        })
        status = TextView(this).apply {
            text = "Connecting…"
            setTypeface(manrope)
            setFontVariationSettings("'wght' 500")
            setTextColor(0xffd1e2db.toInt())
            setPadding(0, dp(8), 0, dp(12))
        }
        root.addView(status)
        videos = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        val scroll = ScrollView(this).apply { addView(videos) }
        root.addView(scroll, LinearLayout.LayoutParams(-1, 0, 1f))
        microphone = control("Unmute") { requestMedia(Manifest.permission.RECORD_AUDIO, 1) }
        camera = control("Start camera") { requestMedia(Manifest.permission.CAMERA, 2) }
        root.addView(microphone)
        root.addView(camera)
        root.addView(control("Leave call") { finish() })
        setConnected(false)
        setContentView(root)
    }

    private fun control(label: String, action: () -> Unit) = Button(this).apply {
        text = label
        setTypeface(manrope)
        setFontVariationSettings("'wght' 700")
        isAllCaps = false
        minHeight = dp(48)
        gravity = Gravity.CENTER
        setOnClickListener { action() }
    }

    private fun setConnected(value: Boolean) {
        connected = value
        microphone.isEnabled = value
        camera.isEnabled = value
    }

    private fun requestMedia(permission: String, request: Int) {
        if (!connected) return
        if (checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED) toggleMedia(request)
        else requestPermissions(arrayOf(permission), request)
    }

    override fun onRequestPermissionsResult(request: Int, permissions: Array<out String>, results: IntArray) {
        super.onRequestPermissionsResult(request, permissions, results)
        if (results.firstOrNull() == PackageManager.PERMISSION_GRANTED && connected) toggleMedia(request)
    }

    private fun toggleMedia(request: Int) {
        val control = if (request == 1) microphone else camera
        control.isEnabled = false
        scope.launch {
            try {
                if (request == 1 && room.localParticipant.setMicrophoneEnabled(!micOn)) {
                    micOn = !micOn
                    microphone.text = if (micOn) "Mute" else "Unmute"
                } else if (request == 2 && room.localParticipant.setCameraEnabled(!cameraOn)) {
                    cameraOn = !cameraOn
                    camera.text = if (cameraOn) "Stop camera" else "Start camera"
                }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                status.text = "Could not change your audio or video."
            } finally {
                control.isEnabled = connected
            }
        }
    }

    private fun attachVideo(video: VideoTrack, name: String) {
        if (videoSurfaces.containsKey(video)) return
        val tile = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        val renderer = SurfaceViewRenderer(this)
        room.initVideoRenderer(renderer)
        tile.addView(renderer, LinearLayout.LayoutParams(-1, dp(205)))
        tile.addView(TextView(this).apply {
            text = name.ifBlank { "Participant" }
            setTypeface(manrope)
            setFontVariationSettings("'wght' 600")
            setTextColor(Color.WHITE)
            setPadding(0, dp(5), 0, dp(12))
        })
        videos.addView(tile)
        video.addRenderer(renderer)
        videoSurfaces[video] = renderer
    }

    private fun detachVideo(video: VideoTrack) {
        val renderer = videoSurfaces.remove(video) ?: return
        video.removeRenderer(renderer)
        (renderer.parent as? LinearLayout)?.let(videos::removeView)
        renderer.release()
    }

    private fun requestGrant(meeting: Int, cookie: String, csrf: String): JSONObject {
        val connection = NativeAlerts.open("/", cookie)
        try {
            connection.requestMethod = "POST"
            connection.doOutput = true
            connection.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8")
            val body = "action=conference_token&meeting=$meeting&csrf=" + URLEncoder.encode(csrf, "UTF-8")
            connection.outputStream.use { it.write(body.toByteArray(Charsets.UTF_8)) }
            if (connection.responseCode != 200) throw IOException("Conference unavailable")
            return JSONObject(NativeAlerts.read(connection.inputStream))
        } finally {
            connection.disconnect()
        }
    }

    private fun dp(value: Int) = (value * resources.displayMetrics.density).toInt()

    override fun onStop() {
        super.onStop()
        if (::room.isInitialized && !isFinishing) finish()
    }

    override fun onDestroy() {
        scope.cancel()
        if (::room.isInitialized) {
            videoSurfaces.keys.toList().forEach(::detachVideo)
            room.disconnect()
            room.release()
        }
        super.onDestroy()
    }
}
