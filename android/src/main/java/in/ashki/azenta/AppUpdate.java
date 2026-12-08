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
import java.util.function.IntConsumer;
import org.json.JSONObject;

final class AppUpdate {
    private static final long MAX_APK_BYTES = 256L * 1024 * 1024;

    private AppUpdate() {}

    static JSONObject release() throws Exception {
        HttpURLConnection connection = NativeAlerts.open("/android/release.json", null);
        try {
            if (connection.getResponseCode() != 200) throw new IOException("Release information unavailable");
            return new JSONObject(NativeAlerts.read(connection.getInputStream()));
        } finally {
            connection.disconnect();
        }
    }

    @SuppressWarnings("deprecation")
    static int installedVersion(Context context) {
        try { return context.getPackageManager().getPackageInfo(context.getPackageName(), 0).versionCode; }
        catch (PackageManager.NameNotFoundException ignored) { return Integer.MAX_VALUE; }
    }

    @SuppressWarnings("deprecation")
    static Intent download(Context context, int version, String expectedHash, IntConsumer progress) throws Exception {
        PackageManager manager = context.getPackageManager();
        String packageName = context.getPackageName();
        PackageInfo installed = manager.getPackageInfo(packageName, PackageManager.GET_SIGNATURES);
        if (version <= installed.versionCode || !expectedHash.matches("[a-fA-F0-9]{64}")) {
            throw new IOException("Invalid update details");
        }
        File directory = new File(context.getCacheDir(), "updates");
        if (!directory.mkdirs() && !directory.isDirectory()) throw new IOException("Update storage unavailable");
        File[] obsolete = directory.listFiles((folder, name) -> name.endsWith(".apk"));
        if (obsolete != null) {
            long cutoff = System.currentTimeMillis() - 24 * 60 * 60 * 1000L;
            for (File previous : obsolete) if (previous.lastModified() < cutoff) previous.delete();
        }
        File apk = File.createTempFile("azenta-", ".apk", directory);
        boolean ready = false;
        try {
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            HttpURLConnection connection = NativeAlerts.open("/android/azenta-" + version + ".apk", null);
            try {
                if (connection.getResponseCode() != 200) throw new IOException("Update unavailable");
                long expectedSize = connection.getContentLengthLong();
                if (expectedSize > MAX_APK_BYTES) throw new IOException("Update is too large");
                int reported = -1;
                if (expectedSize > 0) progress.accept(0);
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
                        if (expectedSize > 0) {
                            int percent = (int) Math.min(100L, 100L * size / expectedSize);
                            if (percent != reported) {
                                progress.accept(percent);
                                reported = percent;
                            }
                        }
                    }
                }
            } finally {
                connection.disconnect();
            }
            progress.accept(100);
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
