package in.ashki.azenta;

import android.Manifest;
import android.app.*;
import android.app.job.*;
import android.content.*;
import android.content.pm.PackageManager;
import android.os.Build;

import org.json.*;
import java.net.*;
import java.io.*;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.Executors;
import java.util.concurrent.ExecutorService;

public final class NativeAlerts extends JobService {
    static final String ORIGIN = "https://azenta.ashki.in";
    private static final String WORK_CHANNEL = "workspace_work";
    private static final String CHAT_CHANNEL = "workspace_messages";
    private static final String MEETING_CHANNEL = "workspace_meetings";
    private static final ExecutorService worker = Executors.newSingleThreadExecutor();
    static void schedule(Context ctx) {
        NotificationManager manager=ctx.getSystemService(NotificationManager.class);
        manager.createNotificationChannel(new NotificationChannel(WORK_CHANNEL,"Work updates",NotificationManager.IMPORTANCE_DEFAULT));
        manager.createNotificationChannel(new NotificationChannel(CHAT_CHANNEL,"Chat messages",NotificationManager.IMPORTANCE_HIGH));
        manager.createNotificationChannel(new NotificationChannel(MEETING_CHANNEL,"Meetings",NotificationManager.IMPORTANCE_DEFAULT));
        JobScheduler scheduler=ctx.getSystemService(JobScheduler.class);
        if (scheduler.getPendingJob(1204)==null) scheduler.schedule(new JobInfo.Builder(1204,new ComponentName(ctx,NativeAlerts.class))
            .setPeriodic(15*60*1000L).setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY).setPersisted(true).build());
    }
    static void refreshAsync(Context ctx) {
        Context app=ctx.getApplicationContext();
        worker.execute(() -> sync(app));
    }
    @Override public boolean onStartJob(JobParameters params) {
        worker.execute(() -> jobFinished(params,!sync(this))); return true;
    }
    @Override public boolean onStopJob(JobParameters params) { return true; }

    static synchronized boolean sync(Context ctx) {
        SharedPreferences prefs=ctx.getSharedPreferences("inbox",0);
        String cookie=ctx.getSharedPreferences("session",0).getString("cookie",null);
        if (cookie==null) return true;
        try {
            long previous=prefs.getLong("user",0), cursor=prefs.getLong("cursor",0);
            HttpURLConnection conn=open("/?p=native&user="+previous+"&after="+cursor,cookie);
            JSONObject feed;
            try {
                if (conn.getResponseCode()==401) { prefs.edit().remove("user").remove("cursor").apply(); return true; }
                if (conn.getResponseCode()!=200) return false;
                feed=new JSONObject(read(conn.getInputStream()));
            } finally { conn.disconnect(); }
            if (!cookie.equals(ctx.getSharedPreferences("session",0).getString("cookie",null))) return true;
            long user=feed.getLong("user");
            String token=prefs.getString("token","");
            if (!token.isEmpty() && !prefs.getString("bound","").equals(user+":"+token)) {
                HttpURLConnection register=open("/",cookie);
                try {
                    register.setRequestMethod("POST"); register.setDoOutput(true);
                    register.setRequestProperty("Content-Type","application/x-www-form-urlencoded");
                    String body="action=device&csrf="+feed.getString("csrf")+"&token="+URLEncoder.encode(token,"UTF-8");
                    try(OutputStream out=register.getOutputStream()){ out.write(body.getBytes(StandardCharsets.UTF_8)); }
                    if (register.getResponseCode()==204) prefs.edit().putString("bound",user+":"+token).apply();
                } finally {register.disconnect();}
            }
            if (user!=previous) cursor=feed.getLong("latest");
            JSONArray events=feed.getJSONArray("events");
            for(int i=0;i<events.length();i++){
                JSONObject event=events.getJSONObject(i);
                show(ctx,event); cursor=event.getLong("id");
            }
            prefs.edit().putLong("user",user).putLong("cursor",cursor).apply();
            if (events.length()==50) refreshAsync(ctx);
            return true;
        } catch(Exception e){ return false; }
    }
    static HttpURLConnection open(String path,String cookie) throws IOException {
        HttpURLConnection conn=(HttpURLConnection)new URL(ORIGIN+path).openConnection();
        conn.setInstanceFollowRedirects(false); conn.setConnectTimeout(8000); conn.setReadTimeout(10000);
        if(cookie!=null) conn.setRequestProperty("Cookie",cookie);
        return conn;
    }
    static String read(InputStream stream) throws IOException {
        try(BufferedReader r=new BufferedReader(new InputStreamReader(stream,StandardCharsets.UTF_8))){
            StringBuilder s=new StringBuilder(); String line;
            while((line=r.readLine())!=null){ if(s.length()>1048576)throw new IOException("Response too large"); s.append(line); }
            return s.toString();
        }
    }
    private static void show(Context ctx,JSONObject event) throws JSONException {
        if(Build.VERSION.SDK_INT>=33 && ctx.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS)!=PackageManager.PERMISSION_GRANTED)return;
        int id=event.getInt("id");
        String kind=event.optString("kind","Workspace update");
        String channel=kind.toLowerCase(java.util.Locale.ROOT).contains("chat")?CHAT_CHANNEL:kind.toLowerCase(java.util.Locale.ROOT).contains("meeting")?MEETING_CHANNEL:WORK_CHANNEL;
        Intent open=new Intent(ctx,WorkspaceActivity.class).putExtra("destination",event.getString("destination"));
        PendingIntent intent=PendingIntent.getActivity(ctx,id,open,PendingIntent.FLAG_UPDATE_CURRENT|PendingIntent.FLAG_IMMUTABLE);
        boolean chat=channel.equals(CHAT_CHANNEL), meeting=channel.equals(MEETING_CHANNEL);
        String detail=chat?"A new message is waiting in your workspace.":meeting?"A meeting update is ready to review.":"A work assignment or progress update is ready.";
        Notification notification=new Notification.Builder(ctx,channel).setSmallIcon(R.drawable.notification_mark).setColor(0xff14645c)
            .setContentTitle(kind).setContentText("Open Azenta to view the update")
            .setStyle(new Notification.BigTextStyle().bigText(detail))
            .setCategory(chat?Notification.CATEGORY_MESSAGE:meeting?Notification.CATEGORY_EVENT:Notification.CATEGORY_STATUS)
            .setGroup("azenta_workspace_updates").setContentIntent(intent)
            .setVisibility(Notification.VISIBILITY_PRIVATE).setAutoCancel(true).build();
        ctx.getSystemService(NotificationManager.class).notify(id,notification);
    }
}

