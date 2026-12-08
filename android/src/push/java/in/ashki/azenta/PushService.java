package in.ashki.azenta;

import android.content.Context;
import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;

public final class PushService extends FirebaseMessagingService {
    @Override public void onNewToken(String token) {
        registerToken(this, token);
    }

    static void registerToken(Context context, String token) {
        context.getSharedPreferences("inbox", 0).edit().putString("token", token).apply();
        NativeAlerts.schedulePushSync(context);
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
