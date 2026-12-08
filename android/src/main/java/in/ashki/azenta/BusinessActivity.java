package in.ashki.azenta;

import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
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
import android.widget.TextView;
import android.widget.Toast;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;
import java.io.ByteArrayInputStream;
import java.util.Arrays;
import java.util.HashSet;
import java.util.Set;

public final class BusinessActivity extends Activity {
    private static final int PICK_FILE = 701;
    private static final Set<String> PAGES = new HashSet<>(Arrays.asList(
            "business", "bills", "bill", "quotes", "quote", "quote_document", "quote_logo", "team",
            "catalog", "catalog_item", "imports", "import_template", "companies", "activity", "privacy",
            "privacy_cases", "privacy_case", "privacy_queue", "notifications", "operations", "platform"));
    private static final Set<String> NATIVE_DESTINATIONS = new HashSet<>(Arrays.asList(
            "chat", "objective", "task_discussion", "meetings", "app_update"));
    private WebView web;
    private View print;
    private ValueCallback<Uri[]> upload;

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
        bar.setPadding(dp(12), dp(8), dp(12), dp(8));
        bar.setMinimumHeight(dp(64));
        bar.addView(WorkspaceIcon.toolbarButton(this, "back", "Back", this::onBackPressed),
                new LinearLayout.LayoutParams(dp(48), dp(48)));
        TextView title = new TextView(this);
        title.setText("Azenta");
        title.setTextColor(Color.WHITE);
        title.setTextSize(19);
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
        print = WorkspaceIcon.toolbarButton(this, "print", "Print or save PDF", () -> {
            PrintManager manager = getSystemService(PrintManager.class);
            manager.print("Azenta quotation", web.createPrintDocumentAdapter("Azenta quotation"), null);
        });
        print.setVisibility(View.GONE);
        bar.addView(print, new LinearLayout.LayoutParams(dp(48), dp(48)));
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

            @Override public void onPageFinished(WebView view, String url) {
                Uri page = Uri.parse(url);
                boolean quote = sameOrigin(page) && "quote_document".equals(page.getQueryParameter("p"));
                print.setVisibility(quote ? View.VISIBLE : View.GONE);
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (upload != null) upload.onReceiveValue(null);
                upload = callback;
                try {
                    startActivityForResult(params.createIntent(), PICK_FILE);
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
            if (!isFinishing() && !isDestroyed()) web.loadUrl(NativeAlerts.ORIGIN + path);
        });
    }

    private int dp(int pixels) { return Math.round(pixels * getResources().getDisplayMetrics().density); }

    private static boolean sameOrigin(Uri url) {
        return "https".equals(url.getScheme()) && "azenta.ashki.in".equals(url.getHost())
                && isStandardHttpsAuthority(url);
    }

    private static boolean isStandardHttpsAuthority(Uri url) {
        return url.getUserInfo() == null && (url.getPort() == -1 || url.getPort() == 443);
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
    }

    @Override public void onBackPressed() {
        if (web != null && web.canGoBack()) web.goBack();
        else super.onBackPressed();
    }

    @Override protected void onDestroy() {
        if (upload != null) upload.onReceiveValue(null);
        if (web != null) web.destroy();
        super.onDestroy();
    }
}
