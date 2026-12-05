package in.ashki.azenta;
import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;

public final class PushService extends FirebaseMessagingService {
    @Override public void onNewToken(String token) {
        getSharedPreferences("inbox",0).edit().putString("token",token).apply();
        NativeAlerts.refreshAsync(this);
    }
    @Override public void onMessageReceived(RemoteMessage message) {
        NativeAlerts.schedule(this);
        NativeAlerts.refreshAsync(this);
    }
}

