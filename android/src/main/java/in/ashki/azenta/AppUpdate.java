package in.ashki.azenta;

import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import androidx.core.content.FileProvider;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.security.MessageDigest;
import java.util.Arrays;
import java.util.HashSet;
import java.util.Locale;
import java.util.function.Consumer;
import java.util.regex.Matcher;
import java.util.regex.Pattern;
import org.json.JSONObject;

final class AppUpdate {
    private static final long MAX_APK_BYTES = 256L * 1024 * 1024;
    enum Stage { CONNECTING, TRANSFERRING, RECONNECTING, VERIFYING }
    record Progress(Stage stage, long bytes, long total, long resumedFrom) {
        int percent() {
            if (stage == Stage.VERIFYING) return 100;
            return total > 0 ? (int) Math.min(99, 100L * bytes / total) : -1;
        }
    }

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

    static long partialBytes(Context context, int version, String hash) {
        if (!hash.matches("[a-fA-F0-9]{64}")) return 0;
        long size = updateFile(context, version, hash, ".part").length();
        return size <= MAX_APK_BYTES ? size : 0;
    }

    private static File updateFile(Context context, int version, String hash, String suffix) {
        return new File(new File(context.getCacheDir(), "updates"),
                "azenta-" + version + "-" + hash.toLowerCase(Locale.ROOT) + suffix);
    }

    @SuppressWarnings("deprecation")
    static synchronized Intent download(Context context, int version, String expectedHash, long releaseBytes,
                                        Consumer<Progress> progress) throws Exception {
        PackageManager manager = context.getPackageManager();
        String packageName = context.getPackageName();
        PackageInfo installed = manager.getPackageInfo(packageName, PackageManager.GET_SIGNATURES);
        if (version <= installed.versionCode || !expectedHash.matches("[a-fA-F0-9]{64}")) {
            throw new IOException("Invalid update details");
        }
        File apk = updateFile(context, version, expectedHash, ".apk");
        File partial = updateFile(context, version, expectedHash, ".part");
        File directory = apk.getParentFile();
        if (!directory.mkdirs() && !directory.isDirectory()) throw new IOException("Update storage unavailable");
        File[] obsolete = directory.listFiles((folder, name) -> name.endsWith(".apk") || name.endsWith(".part"));
        if (obsolete != null) {
            long cutoff = System.currentTimeMillis() - 24 * 60 * 60 * 1000L;
            for (File previous : obsolete) {
                if (!previous.equals(partial) && !previous.equals(apk) && previous.lastModified() < cutoff) previous.delete();
            }
        }
        if (!apk.isFile()) {
            for (int attempt = 0; ; attempt++) {
                try {
                    fetch(version, partial, releaseBytes, progress);
                    break;
                } catch (IOException interruption) {
                    if (attempt == 2 || Thread.currentThread().isInterrupted()) throw interruption;
                    long saved = partialBytes(context, version, expectedHash);
                    progress.accept(new Progress(Stage.RECONNECTING, saved, releaseBytes, saved));
                    Thread.sleep(600L * (attempt + 1));
                }
            }
        }
        File downloaded = apk.isFile() ? apk : partial;
        try {
            progress.accept(new Progress(Stage.VERIFYING, downloaded.length(), downloaded.length(), 0));
            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            if (downloaded.length() == 0 || downloaded.length() > MAX_APK_BYTES) throw new IOException("Invalid APK size");
            try (InputStream input = new FileInputStream(downloaded)) {
                byte[] buffer = new byte[65536];
                for (int count; (count = input.read(buffer)) != -1; ) digest.update(buffer, 0, count);
            }
            StringBuilder actualHash = new StringBuilder(64);
            for (byte value : digest.digest()) actualHash.append(String.format(Locale.ROOT, "%02x", value & 255));
            if (!expectedHash.equalsIgnoreCase(actualHash.toString())) throw new IOException("Update checksum mismatch");
            if (!downloaded.equals(apk) && !downloaded.renameTo(apk)) throw new IOException("Could not prepare update");
            PackageInfo candidate = manager.getPackageArchiveInfo(apk.getPath(), PackageManager.GET_SIGNATURES);
            if (candidate == null || !packageName.equals(candidate.packageName)
                    || candidate.versionCode != version || candidate.signatures == null || installed.signatures == null
                    || !new HashSet<>(Arrays.asList(candidate.signatures)).equals(new HashSet<>(Arrays.asList(installed.signatures)))) {
                throw new IOException("Update package or signer mismatch");
            }
            return new Intent(Intent.ACTION_INSTALL_PACKAGE)
                    .setData(FileProvider.getUriForFile(context, packageName + ".updates", apk))
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        } catch (Exception invalid) {
            apk.delete();
            partial.delete();
            throw invalid;
        }
    }

    private static void fetch(int version, File partial, long releaseBytes, Consumer<Progress> progress) throws IOException {
        long offset = partial.length();
        if (offset > MAX_APK_BYTES && !partial.delete()) throw new IOException("Could not reset update");
        offset = partial.length();
        HttpURLConnection connection = NativeAlerts.open("/?p=android_download&v=" + version, null);
        if (offset > 0) connection.setRequestProperty("Range", "bytes=" + offset + "-");
        connection.setRequestProperty("Accept-Encoding", "identity");
        try {
            int status = connection.getResponseCode();
            String range = connection.getHeaderField("Content-Range");
            long total = connection.getContentLengthLong();
            if (status == 416 && offset > 0) {
                if (("bytes */" + offset).equals(range)) return;
                if (!partial.delete()) throw new IOException("Could not reset update");
                throw new IOException("Retrying update from the start");
            }
            if (status == 206) {
                Matcher match = Pattern.compile("bytes ([0-9]{1,12})-([0-9]{1,12})/([0-9]{1,12})")
                        .matcher(range == null ? "" : range);
                if (!match.matches() || Long.parseLong(match.group(1)) != offset) {
                    throw new IOException("Invalid update range");
                }
                total = Long.parseLong(match.group(3));
                if (Long.parseLong(match.group(2)) != total - 1 || total <= offset) {
                    throw new IOException("Incomplete update range");
                }
            } else if (status == 200) {
                offset = 0;
            } else {
                throw new IOException("Update unavailable");
            }
            if (total == 0 || total > MAX_APK_BYTES) throw new IOException("Invalid update size");
            if (total > 0 && releaseBytes > 0 && total != releaseBytes) throw new IOException("Unexpected update size");
            if (total < 0 && releaseBytes > 0) total = releaseBytes;
            long size = offset;
            int reported = -1;
            long lastReported = size;
            progress.accept(new Progress(Stage.TRANSFERRING, size, total, offset));
            try (InputStream input = connection.getInputStream(); FileOutputStream output = new FileOutputStream(partial, offset > 0)) {
                byte[] buffer = new byte[65536];
                for (int count; (count = input.read(buffer)) != -1; ) {
                    size += count;
                    if (size > MAX_APK_BYTES || (total > 0 && size > total)) throw new IOException("Invalid update length");
                    if (Thread.currentThread().isInterrupted()) throw new IOException("Update download stopped");
                    output.write(buffer, 0, count);
                    int percent = total > 0 ? (int) Math.min(99, 100L * size / total) : -1;
                    if ((total > 0 && percent != reported) || (total < 0 && size - lastReported >= 524288)) {
                        progress.accept(new Progress(Stage.TRANSFERRING, size, total, offset));
                        reported = percent;
                        lastReported = size;
                    }
                }
            }
            if (total > 0 && size != total) throw new IOException("Update download interrupted");
        } finally {
            connection.disconnect();
        }
    }
}
