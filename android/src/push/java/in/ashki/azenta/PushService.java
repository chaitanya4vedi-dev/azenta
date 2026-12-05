package in.ashki.azenta;

import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;

public final class PushService extends FirebaseMessagingService {
    @Override public void onNewToken(String token) {
        getSharedPreferences("inbox", 0).edit().putString("token", token).apply();
        NativeAlerts.schedulePushSync(this);
    }

    @Override public void onMessageReceived(RemoteMessage message) {
        NativeAlerts.createChannels(this);
        NativeAlerts.showPush(this, message.getData());
        if (NativeAlerts.listener != null) NativeAlerts.refreshAsync(this);
        NativeAlerts.schedulePushSync(this);
    }

    @Override public void onDeletedMessages() {
        NativeAlerts.schedulePushSync(this);
    }
}
