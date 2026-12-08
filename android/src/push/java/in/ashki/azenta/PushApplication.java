package in.ashki.azenta;

import android.app.Application;
import android.util.Log;
import com.google.firebase.FirebaseApp;
import com.google.firebase.messaging.FirebaseMessaging;

public final class PushApplication extends Application {
    @Override public void onCreate() {
        super.onCreate();
        if (FirebaseApp.getApps(this).isEmpty()) {
            Log.w("Azenta", "Firebase is unavailable in this build");
            return;
        }
        // Firebase can already have a cached token even if Azenta has never stored it.
        FirebaseMessaging.getInstance().getToken().addOnCompleteListener(result -> {
            if (result.isSuccessful()) PushService.registerToken(this, result.getResult());
            else Log.w("Azenta", "Could not retrieve the Android push token");
        });
    }
}
