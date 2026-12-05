package in.ashki.azenta;

import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import androidx.core.content.FileProvider;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.security.MessageDigest;
import java.util.Arrays;
import java.util.HashSet;
import java.util.Locale;

final class AppUpdate {
    private static final long MAX_APK_BYTES = 256L * 1024 * 1024;

    private AppUpdate() {}

    @SuppressWarnings("deprecation")
    static Intent download(Context context, int version, String expectedHash) throws Exception {
        PackageManager manager = context.getPackageManager();
        String packageName = context.getPackageName();
        PackageInfo installed = manager.getPackageInfo(packageName, PackageManager.GET_SIGNATURES);
        if (version <= installed.versionCode || !expectedHash.matches("[a-fA-F0-9]{64}")) {
            throw new IOException("Invalid update details");
        }
        File directory = new File(context.getCacheDir(), "updates");
        if (!directory.mkdirs() && !directory.isDirectory()) throw new IOException("Update storage unavailable");
        File apk = File.createTempFile("azenta-", ".apk", directory);
        boolean ready = false;
        try {
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            HttpURLConnection connection = NativeAlerts.open("/android/azenta-" + version + ".apk", null);
            try {
                if (connection.getResponseCode() != 200) throw new IOException("Update unavailable");
                try (InputStream input = connection.getInputStream(); FileOutputStream output = new FileOutputStream(apk)) {
                    byte[] buffer = new byte[32768];
                    long size = 0;
                    for (int count; (count = input.read(buffer)) != -1; ) {
                        size += count;
                        if (size > MAX_APK_BYTES || Thread.currentThread().isInterrupted()) {
                            throw new IOException("Update download stopped");
                        }
                        digest.update(buffer, 0, count);
                        output.write(buffer, 0, count);
                    }
                }
            } finally {
                connection.disconnect();
            }
            StringBuilder actualHash = new StringBuilder(64);
            for (byte value : digest.digest()) actualHash.append(String.format(Locale.ROOT, "%02x", value & 255));
            if (!expectedHash.equalsIgnoreCase(actualHash.toString())) throw new IOException("Update checksum mismatch");
            PackageInfo candidate = manager.getPackageArchiveInfo(apk.getPath(), PackageManager.GET_SIGNATURES);
            if (candidate == null || !packageName.equals(candidate.packageName)
                    || candidate.versionCode != version || candidate.signatures == null || installed.signatures == null
                    || !new HashSet<>(Arrays.asList(candidate.signatures)).equals(new HashSet<>(Arrays.asList(installed.signatures)))) {
                throw new IOException("Update package or signer mismatch");
            }
            Intent install = new Intent(Intent.ACTION_INSTALL_PACKAGE)
                    .setData(FileProvider.getUriForFile(context, packageName + ".updates", apk))
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            ready = true;
            return install;
        } finally {
            if (!ready) apk.delete();
        }
    }
}
