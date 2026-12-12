package in.ashki.azenta;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
import android.print.PrintAttributes;
import android.print.PrintManager;
import android.text.TextUtils;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.LinearLayout;
import android.widget.PopupMenu;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;
import java.io.ByteArrayInputStream;
import java.io.File;
import java.io.IOException;
import java.util.Arrays;
import java.util.HashSet;
import java.util.Set;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;

public final class BusinessActivity extends Activity {
    private static final int PICK_FILE = 701;
    private static final int SAVE_QUOTATION = 702;
    private static final Set<String> PAGES = new HashSet<>(Arrays.asList(
            "business", "bills", "bill", "quotes", "quote", "quote_create", "quote_document", "quote_logo", "team",
            "business_search", "catalog", "catalog_item", "imports", "import_template", "companies", "activity", "privacy",
            "privacy_cases", "privacy_case", "privacy_queue", "notifications", "operations", "platform", "employee_profile",
            "chat_files", "chat_file", "invoice_file"));
    private static final Set<String> NATIVE_DESTINATIONS = new HashSet<>(Arrays.asList(
            "chat", "objective", "task_discussion", "meetings", "app_update"));
    private WebView web;
    private View quoteActions;
    private View refreshAction;
    private long quotationId;
    private final ExecutorService pdfWorker = Executors.newSingleThreadExecutor();
    private Future<?> pdfDownload;
    private AlertDialog pdfProgress;
    private File pendingPdf;
    private ValueCallback<Uri[]> upload;
    private enum PdfAction { PREVIEW, SHARE, SAVE }

    static boolean supports(String path) {
        if (path == null || !path.startsWith("/?")) return false;
        Uri url = Uri.parse(NativeAlerts.ORIGIN + path);
        String page = url.getQueryParameter("p");
        return page != null && PAGES.contains(page);
    }

    @Override protected void onCreate(Bundle saved) {
        super.onCreate(saved);
        String path = getIntent().getStringExtra("path");
        if (!supports(path)) { finish(); return; }
        String cookie = getSharedPreferences("session", 0).getString("cookie", null);
        if (cookie == null && !"/?p=privacy".equals(path)) { finish(); return; }
        if (saved != null) pendingPdf = QuotationExport.restore(this, saved.getString("pendingQuotation"));

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(getColor(R.color.azenta_header));
        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            androidx.core.graphics.Insets safe = insets.getInsets(
                    WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.ime());
            view.setPadding(safe.left, safe.top, safe.right, safe.bottom);
            return insets;
        });
        LinearLayout bar = new LinearLayout(this);
        bar.setGravity(android.view.Gravity.CENTER_VERTICAL);
        bar.setPadding(dp(12), dp(4), dp(12), dp(4));
        bar.setMinimumHeight(dp(56));
        bar.addView(WorkspaceIcon.toolbarButton(this, "back", "Back", this::onBackPressed),
                new LinearLayout.LayoutParams(dp(48), dp(48)));
        TextView title = new TextView(this);
        title.setText("Azenta");
        title.setTextColor(Color.WHITE);
        title.setTextSize(17);
        title.setSingleLine();
        title.setEllipsize(TextUtils.TruncateAt.END);
        title.setTypeface(getResources().getFont(R.font.manrope));
        title.setFontVariationSettings("'wght' 700");
        title.setPaddingRelative(dp(10), 0, dp(4), 0);
        var mark = getDrawable(R.drawable.icon);
        mark.setBounds(0, 0, dp(24), dp(24));
        title.setCompoundDrawablesRelative(mark, null, null, null);
        title.setCompoundDrawablePadding(dp(6));
        bar.addView(title, new LinearLayout.LayoutParams(0, -2, 1));
        refreshAction = WorkspaceIcon.toolbarButton(this, "refresh", "Refresh records", () ->
                web.evaluateJavascript("document.querySelector('[data-business-refresh-button]')?.click()", null));
        refreshAction.setVisibility(View.GONE);
        bar.addView(refreshAction, new LinearLayout.LayoutParams(dp(48), dp(48)));
        quoteActions = WorkspaceIcon.toolbarButton(this, "print", "Quotation PDF options", this::showQuotationActions);
        quoteActions.setVisibility(View.GONE);
        bar.addView(quoteActions, new LinearLayout.LayoutParams(dp(48), dp(48)));
        root.addView(bar);

        web = new WebView(this);
        web.setBackgroundColor(getColor(R.color.azenta_canvas));
        web.getSettings().setJavaScriptEnabled(true);
        web.getSettings().setAllowFileAccess(false);
        web.getSettings().setAllowContentAccess(false);
        web.getSettings().setUserAgentString(web.getSettings().getUserAgentString() + " AzentaBusiness/1");
        web.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri target = request.getUrl();
                String scheme = target.getScheme();
                if (request.isForMainFrame() && request.hasGesture() && ("tel".equals(scheme) || "mailto".equals(scheme))) {
                    try { startActivity(new Intent("tel".equals(scheme) ? Intent.ACTION_DIAL : Intent.ACTION_SENDTO, target)); }
                    catch (ActivityNotFoundException ignored) { Toast.makeText(BusinessActivity.this, "No app can open this contact.", Toast.LENGTH_SHORT).show(); }
                    return true;
                }
                boolean userNavigation = request.isForMainFrame() && request.hasGesture();
                if (userNavigation && "https".equals(scheme) && "wa.me".equals(target.getHost())
                        && isStandardHttpsAuthority(target)) {
                    try { startActivity(new Intent(Intent.ACTION_VIEW, target)); }
                    catch (ActivityNotFoundException ignored) {
                        Toast.makeText(BusinessActivity.this, "Copy the link to share it in another app.", Toast.LENGTH_SHORT).show();
                    }
                    return true;
                }
                if (!sameOrigin(target) || !"/".equals(target.getPath())) return true;
                String page = target.getQueryParameter("p");
                if ("quote_pdf".equals(page)) {
                    if (userNavigation && documentId(target) == quotationId) {
                        PdfAction action = "1".equals(target.getQueryParameter("preview")) ? PdfAction.PREVIEW
                                : "1".equals(target.getQueryParameter("share")) ? PdfAction.SHARE : PdfAction.SAVE;
                        exportQuotation(action);
                    }
                    return true;
                }
                if ("invoice_preview".equals(page) || ("invoice_file".equals(page) && "1".equals(target.getQueryParameter("preview")))) {
                    if (userNavigation && cookie != null) {
                        var document = "invoice_preview".equals(page)
                                ? QuotationExport.Document.INVOICE_COPY : QuotationExport.Document.INVOICE;
                        exportPdf(document, documentId(target), PdfAction.PREVIEW);
                    }
                    return true;
                }
                if ("quote_share_android".equals(page)) {
                    if (userNavigation && cookie != null) shareQuotation(target.getQueryParameter("key"));
                    return true;
                }
                if (page == null || !PAGES.contains(page)) {
                    if (request.isForMainFrame() && request.hasGesture()) {
                        if (page == null) finish();
                        else if (cookie != null && NATIVE_DESTINATIONS.contains(page)) {
                            startActivity(new Intent(BusinessActivity.this, WorkspaceActivity.class)
                                    .setFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP | Intent.FLAG_ACTIVITY_SINGLE_TOP)
                                    .putExtra("destination", "/?" + target.getEncodedQuery()));
                            finish();
                        }
                    }
                    return true;
                }
                if ("chat_file".equals(page) || "invoice_file".equals(page)) {
                    if (userNavigation && cookie != null) downloadWorkspaceFile(target, cookie);
                    return true;
                }
                if ("import_template".equals(page) && cookie != null) {
                    DownloadManager.Request download = new DownloadManager.Request(target)
                            .addRequestHeader("Cookie", cookie)
                            .setTitle("Azenta accounting import template")
                            .setDestinationInExternalFilesDir(BusinessActivity.this, Environment.DIRECTORY_DOWNLOADS, "azenta-accounting-template.csv")
                            .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                    try { getSystemService(DownloadManager.class).enqueue(download); }
                    catch (RuntimeException ignored) { Toast.makeText(BusinessActivity.this, "Template download is unavailable.", Toast.LENGTH_SHORT).show(); }
                    return true;
                }
                return false;
            }

            @Override public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
                Uri target = request.getUrl();
                if (sameOrigin(target)) {
                    if ("/fonts/Manrope.ttf".equals(target.getPath()) && "GET".equals(request.getMethod())) {
                        return new WebResourceResponse("font/ttf", null, getResources().openRawResource(R.font.manrope));
                    }
                    return null;
                }
                return new WebResourceResponse("text/plain", "UTF-8", new ByteArrayInputStream(new byte[0]));
            }

            @Override public void onPageStarted(WebView view, String url, android.graphics.Bitmap favicon) {
                cancelPdfDownload();
                quotationId = 0;
                quoteActions.setVisibility(View.GONE);
                refreshAction.setVisibility(View.GONE);
            }

            @Override public void onPageFinished(WebView view, String url) {
                if (!url.equals(view.getUrl())) return;
                Uri page = Uri.parse(url);
                quotationId = sameOrigin(page) && "/".equals(page.getPath()) && "quote_document".equals(page.getQueryParameter("p"))
                        ? documentId(page) : 0;
                quoteActions.setVisibility(quotationId > 0 ? View.VISIBLE : View.GONE);
                if (sameOrigin(page)) {
                    view.evaluateJavascript("Boolean(document.querySelector('[data-business-refresh-button]'))", available -> {
                        if (!isDestroyed() && url.equals(view.getUrl()) && "true".equals(available)) {
                            refreshAction.setVisibility(View.VISIBLE);
                            view.evaluateJavascript("document.documentElement.classList.add('native-business-toolbar')", null);
                        }
                    });
                }
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (upload != null) upload.onReceiveValue(null);
                upload = callback;
                try {
                    boolean accountingExport = false;
                    for (String type : params.getAcceptTypes()) {
                        if (type != null && (type.contains("application/xml") || type.contains("text/xml") || type.contains(".xml"))) {
                            accountingExport = true;
                            break;
                        }
                    }
                    Intent picker = accountingExport
                            ? new Intent(Intent.ACTION_OPEN_DOCUMENT).addCategory(Intent.CATEGORY_OPENABLE).setType("*/*")
                            : params.createIntent();
                    startActivityForResult(picker, PICK_FILE);
                    return true;
                } catch (ActivityNotFoundException ignored) {
                    upload = null;
                    return false;
                }
            }
        });
        CookieManager cookies = CookieManager.getInstance();
        cookies.setAcceptThirdPartyCookies(web, false);
        root.addView(web, new LinearLayout.LayoutParams(-1, 0, 1));
        setContentView(root);
        String session = cookie != null ? cookie : "azenta=; Max-Age=0";
        cookies.setCookie(NativeAlerts.ORIGIN, session + "; Path=/; Secure; HttpOnly; SameSite=Lax", accepted -> {
            if (!isFinishing() && !isDestroyed() && (saved == null || web.restoreState(saved) == null)) {
                web.loadUrl(NativeAlerts.ORIGIN + path);
            }
        });
    }

    private int dp(int pixels) { return Math.round(pixels * getResources().getDisplayMetrics().density); }

    private void downloadWorkspaceFile(Uri target, String cookie) {
        String name = target.getQueryParameter("name");
        if (name == null) name = "Azenta attachment";
        name = name.replaceAll("[^a-zA-Z0-9._ -]", "_");
        if (name.length() > 180) name = name.substring(name.length() - 180);
        if (name.trim().isEmpty() || ".".equals(name) || "..".equals(name)) name = "Azenta attachment";
        DownloadManager.Request download = new DownloadManager.Request(target)
                .addRequestHeader("Cookie", cookie)
                .setTitle(name)
                .setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS,
                        System.currentTimeMillis() + "-" + name)
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
        try {
            getSystemService(DownloadManager.class).enqueue(download);
        } catch (RuntimeException error) {
            Toast.makeText(this, "Attachment download is unavailable.", Toast.LENGTH_SHORT).show();
        }
    }

    private static boolean sameOrigin(Uri url) {
        return "https".equals(url.getScheme()) && "azenta.ashki.in".equals(url.getHost())
                && isStandardHttpsAuthority(url);
    }

    private static boolean isStandardHttpsAuthority(Uri url) {
        return url.getUserInfo() == null && (url.getPort() == -1 || url.getPort() == 443);
    }

    private static long documentId(Uri page) {
        try { return Math.max(0, Long.parseLong(page.getQueryParameter("id"))); }
        catch (NumberFormatException invalid) { return 0; }
    }

    private void showQuotationActions() {
        if (quotationId <= 0) return;
        PopupMenu menu = new PopupMenu(this, quoteActions);
        menu.getMenu().add("Preview A4 PDF").setOnMenuItemClickListener(item -> { exportQuotation(PdfAction.PREVIEW); return true; });
        menu.getMenu().add("Share PDF").setOnMenuItemClickListener(item -> { exportQuotation(PdfAction.SHARE); return true; });
        menu.getMenu().add("Save PDF").setOnMenuItemClickListener(item -> { exportQuotation(PdfAction.SAVE); return true; });
        menu.getMenu().add("Print").setOnMenuItemClickListener(item -> {
            PrintManager manager = getSystemService(PrintManager.class);
            if (manager != null) {
                PrintAttributes a4 = new PrintAttributes.Builder().setMediaSize(PrintAttributes.MediaSize.ISO_A4).build();
                manager.print("Azenta quotation", web.createPrintDocumentAdapter("Azenta quotation"), a4);
            }
            return true;
        });
        menu.show();
    }

    private void exportQuotation(PdfAction action) {
        exportPdf(QuotationExport.Document.QUOTATION, quotationId, action);
    }

    private void exportPdf(QuotationExport.Document document, long id, PdfAction action) {
        if (id <= 0 || pdfDownload != null || pendingPdf != null) return;
        String session = getSharedPreferences("session", 0).getString("cookie", null);
        if (session == null) { toast("Sign in to open this PDF."); return; }
        ProgressBar spinner = new ProgressBar(this);
        LinearLayout view = new LinearLayout(this);
        view.setGravity(android.view.Gravity.CENTER);
        view.setPadding(0, dp(16), 0, dp(16));
        view.addView(spinner, new LinearLayout.LayoutParams(dp(42), dp(42)));
        AlertDialog progress = new AlertDialog.Builder(this)
                .setTitle("Preparing PDF")
                .setView(view)
                .setNegativeButton("Cancel", (dialog, which) -> cancelPdfDownload())
                .setOnCancelListener(dialog -> cancelPdfDownload())
                .show();
        progress.setCanceledOnTouchOutside(false);
        pdfProgress = progress;
        pdfDownload = pdfWorker.submit(() -> {
            try {
                File pdf = QuotationExport.download(this, document, id, session);
                runOnUiThread(() -> finishPdfDownload(progress, pdf, action, session));
            } catch (IOException | RuntimeException failure) {
                runOnUiThread(() -> {
                    if (pdfProgress != progress) return;
                    cancelPdfDownload();
                    toast("Could not prepare the PDF. Check your connection and document access.");
                });
            }
        });
    }

    private void finishPdfDownload(AlertDialog progress, File pdf, PdfAction action, String session) {
        if (pdfProgress != progress || isFinishing() || isDestroyed()) {
            QuotationExport.discard(pdf);
            return;
        }
        pdfDownload = null;
        pdfProgress = null;
        progress.dismiss();
        if (!session.equals(getSharedPreferences("session", 0).getString("cookie", null))) {
            QuotationExport.discard(pdf);
            toast("Sign in again to open this PDF.");
            return;
        }
        try {
            if (action == PdfAction.PREVIEW) {
                startActivity(QuotationPreviewActivity.intent(this, pdf, session));
            } else if (action == PdfAction.SHARE) {
                startActivity(QuotationExport.share(this, pdf));
            } else {
                pendingPdf = pdf;
                Intent picker = new Intent(Intent.ACTION_CREATE_DOCUMENT)
                        .addCategory(Intent.CATEGORY_OPENABLE)
                        .setType("application/pdf")
                        .putExtra(Intent.EXTRA_TITLE, pdf.getName());
                startActivityForResult(picker, SAVE_QUOTATION);
            }
        } catch (ActivityNotFoundException | SecurityException | IllegalArgumentException unavailable) {
            pendingPdf = null;
            QuotationExport.discard(pdf);
            toast("Could not open the PDF action.");
        }
    }

    private void cancelPdfDownload() {
        if (pdfProgress == null) return;
        AlertDialog progress = pdfProgress;
        pdfProgress = null;
        if (pdfDownload != null) pdfDownload.cancel(true);
        pdfDownload = null;
        progress.dismiss();
    }

    private void toast(String message) {
        if (!isFinishing() && !isDestroyed()) Toast.makeText(this, message, Toast.LENGTH_SHORT).show();
    }

    private void shareQuotation(String key) {
        if (key == null || !key.matches("[0-9a-f]{64}")) return;
        Intent share = new Intent(Intent.ACTION_SEND).setType("text/plain")
                .putExtra(Intent.EXTRA_TEXT, NativeAlerts.ORIGIN + "/?p=quote_share&key=" + key)
                .putExtra(Intent.EXTRA_SUBJECT, "Azenta quotation");
        startActivity(Intent.createChooser(share, "Share quotation"));
    }

    @Override protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == PICK_FILE && upload != null) {
            upload.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data));
            upload = null;
        }
        if (requestCode == SAVE_QUOTATION && pendingPdf != null) {
            File pdf = pendingPdf;
            pendingPdf = null;
            Uri destination = resultCode == RESULT_OK && data != null ? data.getData() : null;
            if (destination == null) { QuotationExport.discard(pdf); return; }
            pdfWorker.execute(() -> {
                String message;
                try {
                    QuotationExport.save(this, pdf, destination);
                    message = "Quotation PDF saved.";
                } catch (IOException | RuntimeException failure) {
                    message = "Could not save the quotation PDF.";
                } finally {
                    QuotationExport.discard(pdf);
                }
                String result = message;
                runOnUiThread(() -> toast(result));
            });
        }
    }

    @Override protected void onResume() {
        super.onResume();
        String current = web == null ? null : web.getUrl();
        if (current != null && sameOrigin(Uri.parse(current))) {
            web.evaluateJavascript("document.dispatchEvent(new Event('azenta-business-resume'))", null);
        }
    }

    @Override protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        if (web != null) web.saveState(state);
        if (pendingPdf != null) state.putString("pendingQuotation", pendingPdf.getPath());
    }

    @Override public void onBackPressed() {
        if (web != null && web.canGoBack()) web.goBack();
        else super.onBackPressed();
    }

    @Override protected void onDestroy() {
        cancelPdfDownload();
        pdfWorker.shutdown();
        if (pendingPdf != null && !isChangingConfigurations()) QuotationExport.discard(pendingPdf);
        if (upload != null) upload.onReceiveValue(null);
        if (web != null) web.destroy();
        super.onDestroy();
    }
}
