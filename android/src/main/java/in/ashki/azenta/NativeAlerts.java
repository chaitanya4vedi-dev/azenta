package in.ashki.azenta;

import android.Manifest;
import android.app.*;
import android.app.job.*;
import android.content.*;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;

import org.json.*;
import java.net.*;
import java.io.*;
import java.nio.charset.StandardCharsets;
import java.util.HashSet;
import java.util.Collections;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.Executors;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.atomic.AtomicBoolean;

public final class NativeAlerts extends JobService {
    static final String ORIGIN = "https://azenta.ashki.in";

    private static int installedVersion(Context context) {
        try {
            return context.getPackageManager().getPackageInfo(context.getPackageName(), 0).versionCode;
        } catch (PackageManager.NameNotFoundException ignored) {
            return Integer.MAX_VALUE;
        }
    }
    private static final String WORK_CHANNEL = "workspace_work";
    private static final String CHAT_CHANNEL = "workspace_messages";
    private static final String MEETING_CHANNEL = "workspace_meetings";
    private static final String COLLECTIONS_CHANNEL = "workspace_collections";
    private static final String QUOTATIONS_CHANNEL = "workspace_quotations";
    private static final String PRIVACY_CHANNEL = "workspace_privacy";
    private static final String OPERATIONS_CHANNEL = "workspace_operations";
    private static final String UPDATES_CHANNEL = "workspace_updates";
    private static final String LICENSES_CHANNEL = "workspace_licenses";
    private static final int PERIODIC_JOB = 1204;
    private static final int RETRY_JOB = 1205;
    private static final ExecutorService worker = Executors.newSingleThreadExecutor();
    private static final AtomicBoolean queued = new AtomicBoolean();
    private static final Object notifications = new Object();
    static volatile Listener listener;

    interface Listener {
        void onActivity(long latest, int unread);
    }

    static void createChannels(Context ctx) {
        NotificationManager manager = ctx.getSystemService(NotificationManager.class);
        manager.createNotificationChannel(new NotificationChannel(WORK_CHANNEL, "Work updates", NotificationManager.IMPORTANCE_DEFAULT));
        manager.createNotificationChannel(new NotificationChannel(CHAT_CHANNEL, "Chat messages", NotificationManager.IMPORTANCE_HIGH));
        manager.createNotificationChannel(new NotificationChannel(MEETING_CHANNEL, "Meetings", NotificationManager.IMPORTANCE_DEFAULT));
        manager.createNotificationChannel(new NotificationChannel(COLLECTIONS_CHANNEL, "Outstanding bills", NotificationManager.IMPORTANCE_DEFAULT));
        manager.createNotificationChannel(new NotificationChannel(QUOTATIONS_CHANNEL, "Quotations", NotificationManager.IMPORTANCE_DEFAULT));
        manager.createNotificationChannel(new NotificationChannel(PRIVACY_CHANNEL, "Privacy & grievances", NotificationManager.IMPORTANCE_DEFAULT));
        manager.createNotificationChannel(new NotificationChannel(OPERATIONS_CHANNEL, "Platform operations", NotificationManager.IMPORTANCE_HIGH));
        manager.createNotificationChannel(new NotificationChannel(UPDATES_CHANNEL, "Android releases", NotificationManager.IMPORTANCE_HIGH));
        manager.createNotificationChannel(new NotificationChannel(LICENSES_CHANNEL, "Workspace license reminders", NotificationManager.IMPORTANCE_DEFAULT));
    }

    static void schedule(Context ctx) {
        createChannels(ctx);
        JobScheduler scheduler = ctx.getSystemService(JobScheduler.class);
        if (scheduler.getPendingJob(PERIODIC_JOB) == null) {
            scheduler.schedule(new JobInfo.Builder(PERIODIC_JOB, new ComponentName(ctx, NativeAlerts.class))
                    .setPeriodic(15 * 60 * 1000L).setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY).setPersisted(true).build());
        }
    }

    static void refreshAsync(Context ctx) {
        Context app = ctx.getApplicationContext();
        if (queued.compareAndSet(false, true)) {
            worker.execute(() -> {
                queued.set(false);
                sync(app);
            });
        }
    }

    static void schedulePushSync(Context ctx) {
        JobScheduler scheduler = ctx.getSystemService(JobScheduler.class);
        if (scheduler.getPendingJob(RETRY_JOB) != null) return;
        JobInfo.Builder job = new JobInfo.Builder(RETRY_JOB, new ComponentName(ctx, NativeAlerts.class))
                .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY);
        if (Build.VERSION.SDK_INT >= 31) {
            if (scheduler.schedule(job.setExpedited(true).build()) == JobScheduler.RESULT_SUCCESS) return;
            job.setExpedited(false);
        }
        scheduler.schedule(job.build());
    }

    @Override public boolean onStartJob(JobParameters params) {
        worker.execute(() -> jobFinished(params, !sync(this)));
        return true;
    }

    @Override public boolean onStopJob(JobParameters params) {
        return true;
    }

    private static SharedPreferences inbox(Context ctx) {
        return ctx.getSharedPreferences("inbox", 0);
    }

    private static String session(Context ctx) {
        return ctx.getSharedPreferences("session", 0).getString("cookie", null);
    }

    static void clearAccount(Context ctx) {
        synchronized (notifications) {
            inbox(ctx).edit().remove("user").remove("cursor").remove("bound").remove("posted_push")
                    .remove("last_release_posted").remove("reported_device_state").apply();
            ctx.getSystemService(NotificationManager.class).cancelAll();
        }
    }

    static void showPush(Context ctx, Map<String, String> data) {
        if (!"sync".equals(data.get("event")) || data.get("kind") == null || data.get("destination") == null) return;
        try {
            long user = Long.parseLong(data.get("user"));
            long id = Long.parseLong(data.get("alert"));
            synchronized (notifications) {
                SharedPreferences prefs = inbox(ctx);
                Set<String> posted = new HashSet<>(prefs.getStringSet("posted_push", Collections.emptySet()));
                if (session(ctx) != null && user == prefs.getLong("user", 0)
                        && id > prefs.getLong("cursor", 0) && !posted.contains(Long.toString(id))
                        && show(ctx, id, data.get("kind"), data.get("destination"), data.get("category"), data.get("detail"))) {
                    posted.add(Long.toString(id));
                    prefs.edit().putStringSet("posted_push", posted).apply();
                }
            }
        } catch (NumberFormatException ignored) {
            // An older server only sends the sync signal.
        }
    }

    private static boolean sync(Context ctx) {
        SharedPreferences prefs = inbox(ctx);
        String cookie = session(ctx);
        if (cookie == null) return true;
        try {
            long previous = prefs.getLong("user", 0);
            long cursor = prefs.getLong("cursor", 0);
            HttpURLConnection conn = open("/?p=native&user=" + previous + "&after=" + cursor, cookie);
            JSONObject feed;
            try {
                int status = conn.getResponseCode();
                if (status == 401) {
                    if (cookie.equals(session(ctx))) clearAccount(ctx);
                    return true;
                }
                if (status != 200) return false;
                feed = new JSONObject(read(conn.getInputStream()));
            } finally {
                conn.disconnect();
            }

            long user = feed.getLong("user");
            long latest = feed.getLong("latest");
            JSONArray events = feed.getJSONArray("events");
            synchronized (notifications) {
                if (!cookie.equals(session(ctx))) return true;
                SharedPreferences.Editor update = prefs.edit();
                if (user != previous) {
                    cursor = latest;
                    update.remove("posted_push").remove("bound").remove("last_release_posted").remove("reported_device_state");
                    ctx.getSystemService(NotificationManager.class).cancelAll();
                } else {
                    Set<String> posted = new HashSet<>(prefs.getStringSet("posted_push", Collections.emptySet()));
                    for (int i = 0; i < events.length(); i++) {
                        JSONObject event = events.getJSONObject(i);
                        cursor = event.getLong("id");
                        boolean alreadyShown = posted.remove(Long.toString(cursor));
                        if (!alreadyShown && event.isNull("read_at") && event.optInt("device_enabled", 1) != 0) {
                            show(ctx, cursor, event.getString("kind"), event.getString("destination"),
                                    event.optString("category"), event.optString("detail"));
                        }
                    }
                    update.putStringSet("posted_push", posted);
                }
                update.putLong("user", user).putLong("cursor", cursor).apply();
            }

            Listener observer = listener;
            if (observer != null) observer.onActivity(latest, feed.optInt("unread", -1));
            if (events.length() == 50) refreshAsync(ctx);
            String token = prefs.getString("token", "");
            long boundAt = prefs.getLong("bound_at", 0);
            boolean bound = prefs.getString("bound", "").equals(user + ":" + token);
            int appVersion = installedVersion(ctx);
            int releaseEnabled = releaseNotificationsEnabled(ctx) ? 1 : 0;
            long releaseAlert = prefs.getLong("last_release_posted", 0);
            String reported = appVersion + ":" + releaseEnabled + ":" + releaseAlert;
            boolean reportCurrent = reported.equals(prefs.getString("reported_device_state", ""));
            if (token.isEmpty() || (bound && reportCurrent && System.currentTimeMillis() - boundAt < 24 * 60 * 60 * 1000L)) return true;
            HttpURLConnection register = open("/", cookie);
            try {
                register.setRequestMethod("POST");
                register.setDoOutput(true);
                register.setRequestProperty("Content-Type", "application/x-www-form-urlencoded");
                String body = "action=device&csrf=" + feed.getString("csrf") + "&cursor=" + cursor
                        + "&token=" + URLEncoder.encode(token, "UTF-8") + "&app_version=" + appVersion
                        + "&release_channel=" + releaseEnabled + "&release_alert=" + releaseAlert;
                try (OutputStream out = register.getOutputStream()) {
                    out.write(body.getBytes(StandardCharsets.UTF_8));
                }
                if (register.getResponseCode() != 204) return false;
                synchronized (notifications) {
                    if (cookie.equals(session(ctx))) prefs.edit().putString("bound", user + ":" + token)
                            .putString("reported_device_state", reported).putLong("bound_at", System.currentTimeMillis()).apply();
                }
                return true;
            } finally {
                register.disconnect();
            }
        } catch (IOException | JSONException | SecurityException e) {
            return false;
        }
    }

    static HttpURLConnection open(String path, String cookie) throws IOException {
        HttpURLConnection conn = (HttpURLConnection) new URL(ORIGIN + path).openConnection();
        conn.setInstanceFollowRedirects(false);
        conn.setConnectTimeout(8000);
        conn.setReadTimeout(10000);
        if (cookie != null) conn.setRequestProperty("Cookie", cookie);
        return conn;
    }

    static String read(InputStream stream) throws IOException {
        if (stream == null) return "";
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(stream, StandardCharsets.UTF_8))) {
            StringBuilder result = new StringBuilder();
            String line;
            while ((line = reader.readLine()) != null) {
                if (result.length() + line.length() > 1048576) throw new IOException("Response too large");
                result.append(line);
            }
            return result.toString();
        }
    }

    static boolean releaseNotificationsEnabled(Context ctx) {
        if (Build.VERSION.SDK_INT >= 33 && ctx.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return false;
        NotificationManager manager = ctx.getSystemService(NotificationManager.class);
        NotificationChannel channel = manager.getNotificationChannel(UPDATES_CHANNEL);
        return manager.areNotificationsEnabled() && channel != null && channel.getImportance() != NotificationManager.IMPORTANCE_NONE;
    }

    static String releaseNotificationChannel() { return UPDATES_CHANNEL; }

    private static boolean show(Context ctx, long id, String kind, String destination, String category, String message) {
        if (Build.VERSION.SDK_INT >= 33 && ctx.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return false;
        NotificationManager manager = ctx.getSystemService(NotificationManager.class);
        if (!manager.areNotificationsEnabled()) return false;
        String normalized = kind.toLowerCase(java.util.Locale.ROOT);
        if (category == null || category.isEmpty()) {
            category = normalized.contains("chat") ? "chat" : normalized.contains("meeting") ? "meetings" : "work";
        }
        boolean chat = "chat".equals(category), meeting = "meetings".equals(category);
        if ("updates".equals(category)) {
            String code = Uri.parse(destination).getQueryParameter("id");
            try {
                if (code != null && Integer.parseInt(code) <= installedVersion(ctx)) return false;
            } catch (NumberFormatException ignored) { return false; }
        }
        String channel = switch (category) {
            case "chat" -> CHAT_CHANNEL;
            case "meetings" -> MEETING_CHANNEL;
            case "collections" -> COLLECTIONS_CHANNEL;
            case "quotations" -> QUOTATIONS_CHANNEL;
            case "privacy" -> PRIVACY_CHANNEL;
            case "operations" -> OPERATIONS_CHANNEL;
            case "updates" -> UPDATES_CHANNEL;
            case "licenses" -> LICENSES_CHANNEL;
            default -> WORK_CHANNEL;
        };
        NotificationChannel settings = manager.getNotificationChannel(channel);
        if (settings == null || settings.getImportance() == NotificationManager.IMPORTANCE_NONE) return false;
        Intent open = new Intent(ctx, WorkspaceActivity.class)
                .setFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .setData(Uri.parse("azenta://alert/" + id))
                .putExtra("destination", destination);
        PendingIntent intent = PendingIntent.getActivity(ctx, 0, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        String detail = (chat || meeting || "updates".equals(category) || "licenses".equals(category)
                || "team".equals(category) || "accounting".equals(category)) && message != null && !message.isEmpty() ? message
                : chat ? "A new message is waiting in your workspace."
                : meeting ? "A meeting update is ready to review." : "Open Azenta to view the update.";
        Notification notification = new Notification.Builder(ctx, channel)
                .setSmallIcon(R.drawable.notification_mark).setColor(ctx.getColor(R.color.azenta_brand_ink))
                .setContentTitle(kind).setContentText(detail)
                .setStyle(new Notification.BigTextStyle().bigText(detail))
                .setCategory(chat ? Notification.CATEGORY_MESSAGE : meeting ? Notification.CATEGORY_EVENT : Notification.CATEGORY_STATUS)
                .setContentIntent(intent).setOnlyAlertOnce(true)
                .setVisibility(Notification.VISIBILITY_PRIVATE).setAutoCancel(true).build();
        manager.notify("workspace-alert-" + id, 1, notification);
        if ("updates".equals(category)) {
            SharedPreferences prefs = inbox(ctx);
            if (id > prefs.getLong("last_release_posted", 0)) prefs.edit().putLong("last_release_posted", id).apply();
        }
        return true;
    }
}
