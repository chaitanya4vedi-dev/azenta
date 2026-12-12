package in.ashki.azenta;

import android.content.ClipData;
import android.content.Context;
import android.content.Intent;
import android.net.Uri;

import androidx.core.content.FileProvider;

import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.nio.charset.StandardCharsets;
import java.util.Arrays;
import java.util.Locale;
import java.util.UUID;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

final class QuotationExport {
    enum Document {
        QUOTATION("quote_pdf", "Azenta-Quotation-AZ-"),
        INVOICE("invoice_file", "Azenta-Invoice-"),
        INVOICE_COPY("invoice_preview", "Azenta-Invoice-Copy-");

        final String route;
        final String filenamePrefix;

        Document(String route, String filenamePrefix) {
            this.route = route;
            this.filenamePrefix = filenamePrefix;
        }
    }
    private static final String MIME = "application/pdf";
    private static final long MAX_PDF_BYTES = 25L * 1024 * 1024;
    private static final long CACHE_LIFETIME = 24L * 60 * 60 * 1000;
    private static final byte[] PDF_HEADER = "%PDF-".getBytes(StandardCharsets.US_ASCII);
    private static final Pattern FILENAME = Pattern.compile(
            "(?:^|;)\\s*filename\\s*=\\s*\"?([A-Za-z0-9][A-Za-z0-9._-]{0,95}\\.pdf)\"?(?:\\s*;|\\s*$)",
            Pattern.CASE_INSENSITIVE);

    private QuotationExport() {}

    static File download(Context context, Document document, long id, String session) throws IOException {
        File cache = cacheDirectory(context);
        if (!cache.mkdirs() && !cache.isDirectory()) throw new IOException("PDF cache unavailable");
        prune(cache);
        HttpURLConnection connection = NativeAlerts.open("/?p=" + document.route + "&id=" + id, session);
        File pdf = null;
        boolean complete = false;
        try {
            connection.setRequestProperty("Accept", MIME);
            connection.setRequestProperty("Accept-Encoding", "identity");
            int status = connection.getResponseCode();
            String type = connection.getContentType();
            long size = connection.getContentLengthLong();
            if (status != HttpURLConnection.HTTP_OK || type == null
                    || !MIME.equalsIgnoreCase(type.split(";", 2)[0].trim()) || size > MAX_PDF_BYTES) {
                throw new IOException("PDF unavailable");
            }
            File folder = new File(cache, UUID.randomUUID().toString());
            if (!folder.mkdir()) throw new IOException("PDF cache unavailable");
            pdf = new File(folder, filename(connection.getHeaderField("Content-Disposition"), document, id));
            try (InputStream input = connection.getInputStream(); OutputStream output = new FileOutputStream(pdf)) {
                byte[] header = new byte[PDF_HEADER.length];
                int offset = 0;
                while (offset < header.length) {
                    int count = input.read(header, offset, header.length - offset);
                    if (count < 0) break;
                    offset += count;
                }
                if (!Arrays.equals(header, PDF_HEADER)) throw new IOException("Invalid PDF");
                output.write(header);
                long length = header.length + copy(input, output, MAX_PDF_BYTES - header.length);
                if (size >= 0 && length != size) throw new IOException("Incomplete PDF");
            }
            complete = true;
            return pdf;
        } finally {
            connection.disconnect();
            if (!complete) discard(pdf);
        }
    }

    static Intent share(Context context, File pdf) {
        Uri uri = FileProvider.getUriForFile(context, context.getPackageName() + ".updates", pdf);
        Intent send = new Intent(Intent.ACTION_SEND)
                .setType(MIME)
                .putExtra(Intent.EXTRA_STREAM, uri)
                .putExtra(Intent.EXTRA_SUBJECT, "Azenta quotation")
                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        send.setClipData(ClipData.newUri(context.getContentResolver(), pdf.getName(), uri));
        return Intent.createChooser(send, "Share quotation PDF");
    }

    static void save(Context context, File pdf, Uri destination) throws IOException {
        if (!"content".equals(destination.getScheme())) throw new IOException("Invalid save destination");
        try (InputStream input = new FileInputStream(pdf);
             OutputStream output = context.getContentResolver().openOutputStream(destination, "wt")) {
            if (output == null) throw new IOException("Save destination unavailable");
            copy(input, output, MAX_PDF_BYTES);
        }
    }

    static File restore(Context context, String path) {
        if (path == null) return null;
        try {
            File pdf = new File(path).getCanonicalFile();
            File parent = pdf.getParentFile();
            return parent != null && cacheDirectory(context).getCanonicalFile().equals(parent.getParentFile())
                    && pdf.isFile() && pdf.getName().toLowerCase(Locale.ROOT).endsWith(".pdf") ? pdf : null;
        } catch (IOException invalid) {
            return null;
        }
    }

    static void discard(File pdf) {
        if (pdf == null) return;
        pdf.delete();
        pdf.getParentFile().delete();
    }

    private static File cacheDirectory(Context context) {
        return new File(context.getCacheDir(), "quotation-exports");
    }

    private static void prune(File cache) {
        File[] directories = cache.listFiles();
        if (directories == null) return;
        long cutoff = System.currentTimeMillis() - CACHE_LIFETIME;
        for (File folder : directories) {
            if (folder.lastModified() >= cutoff) continue;
            File[] files = folder.listFiles();
            if (files != null) for (File pdf : files) pdf.delete();
            folder.delete();
        }
    }

    private static String filename(String disposition, Document document, long id) {
        if (disposition != null) {
            Matcher match = FILENAME.matcher(disposition);
            if (match.find()) return match.group(1);
        }
        return document.filenamePrefix + String.format(Locale.ROOT, "%06d.pdf", id);
    }

    private static long copy(InputStream input, OutputStream output, long limit) throws IOException {
        byte[] buffer = new byte[32768];
        long size = 0;
        for (int count; (count = input.read(buffer)) != -1; ) {
            size += count;
            if (size > limit || Thread.currentThread().isInterrupted()) throw new IOException("PDF transfer stopped");
            output.write(buffer, 0, count);
        }
        return size;
    }
}
